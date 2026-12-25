<?php

declare(strict_types=1);

namespace Fluko\Rewards\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Frontend\AccountPage;
use Fluko\Rewards\Infrastructure\Cart\SpendOffer;
use Fluko\Rewards\Infrastructure\Ledger\Accounts;
use Fluko\Rewards\Infrastructure\Ledger\Audit;
use Fluko\Rewards\Infrastructure\Ledger\Expiry;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;
use Fluko\Rewards\Infrastructure\Orders\Statement;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;
use Fluko\Rewards\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * Accounts tab: the list of customers with search and the screen of one
 * customer, where the shop reads the history and changes the balance.
 */
final class AccountsTab implements Module
{
    public const TAB = 'accounts';
    public const ACTION = 'fluko_rewards_change';
    public const PER_PAGE = 20;
    public const NOTE_LENGTH = 190;

    private const SEARCH_LIMIT = 100;

    public function __construct(
        private readonly PluginInfo $info,
        private readonly Hooks $hooks,
        private readonly Ledger $ledger,
        private readonly Accounts $accounts,
        private readonly Statement $statement,
        private readonly Expiry $expiry,
        private readonly Audit $audit,
        private readonly BalanceFiles $files,
    ) {}

    public function register(): void
    {
        $this->hooks->action('admin_post_' . self::ACTION, $this->handle(...), 10, 0);
    }

    /**
     * @param array<string, string|int> $args
     */
    public static function url(array $args = []): string
    {
        return add_query_arg(['page' => SettingsPage::SLUG, 'tab' => self::TAB] + $args, admin_url('admin.php'));
    }

    private function handle(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked right below, per customer.
        $userId = isset($_POST['customer']) ? absint(wp_unslash($_POST['customer'])) : 0;
        check_admin_referer(self::ACTION . '_' . $userId);

        if (! current_user_can($this->info->capability)) {
            wp_die(esc_html__('You are not allowed to change this balance.', 'fluko-rewards-for-woocommerce'), '', ['response' => 403]);
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above.
        $do = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : '';
        $result = $do === 'restore' ? $this->restore($userId) : $this->change(
            $userId,
            $do === 'take',
            isset($_POST['amount']) ? sanitize_text_field(wp_unslash($_POST['amount'])) : '',
            isset($_POST['note']) ? sanitize_text_field(wp_unslash($_POST['note'])) : '',
            isset($_POST['seen']) ? absint(wp_unslash($_POST['seen'])) : 0,
        );
        // phpcs:enable

        wp_safe_redirect(self::url(['customer' => $userId, 'result' => $result]));
        exit;
    }

    /**
     * @return string A key of messages().
     */
    public function restore(int $userId): string
    {
        if (get_userdata($userId) === false) {
            return 'gone';
        }

        $this->ledger->restore($userId);

        return 'restored';
    }

    /**
     * @param int $seen The last journal row the shop saw. It stops a second
     *                  click and a decision made on an old balance.
     *
     * @return string A key of messages().
     */
    public function change(int $userId, bool $take, string $amount, string $note, int $seen): string
    {
        $units = Amount::fromInput($amount);
        $units = $units === null ? 0 : Amount::floor($units, wc_get_price_decimals());
        $note = trim(mb_substr($note, 0, self::NOTE_LENGTH));

        return match (true) {
            get_userdata($userId) === false => 'gone',
            $units <= 0 => 'amount',
            $note === '' => 'note',
            default => $this->ledger->locked($userId, function () use ($userId, $take, $units, $note, $seen): string {
                if ($this->ledger->lastRow($userId) !== $seen) {
                    return 'changed';
                }

                if ($take && $units > $this->ledger->balance($userId)) {
                    return 'short';
                }

                $this->ledger->post($userId, Ledger::MANUAL, $take ? -$units : $units, 0, $note, get_current_user_id());

                return $take ? 'taken' : 'added';
            }),
        };
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    private static function messages(): array
    {
        return [
            'added' => ['success', __('The bonuses are added. The customer sees them in the account.', 'fluko-rewards-for-woocommerce')],
            'taken' => ['success', __('The bonuses are taken off.', 'fluko-rewards-for-woocommerce')],
            'restored' => ['success', __('The balance matches the history again.', 'fluko-rewards-for-woocommerce')],
            'amount' => ['error', __('Nothing has changed: enter an amount above zero, for example 5.', 'fluko-rewards-for-woocommerce')],
            'note' => ['error', __('Nothing has changed: write a reason, the customer will see it.', 'fluko-rewards-for-woocommerce')],
            'short' => ['error', __('Nothing has changed: the account holds less than you want to take off.', 'fluko-rewards-for-woocommerce')],
            'changed' => ['warning', __('The balance has changed since you opened this page. Look at the history and repeat the change if it is still needed.', 'fluko-rewards-for-woocommerce')],
            'gone' => ['error', __('This customer does not exist any more.', 'fluko-rewards-for-woocommerce')],
        ];
    }

    public function render(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only, picks what to show.
        $userId = isset($_GET['customer']) ? absint(wp_unslash($_GET['customer'])) : 0;
        $page = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
        $term = isset($_GET['s']) ? trim(sanitize_text_field(wp_unslash($_GET['s']))) : '';
        $result = isset($_GET['result']) ? sanitize_key(wp_unslash($_GET['result'])) : '';
        $file = isset($_GET['file']);
        // phpcs:enable

        if ($file) {
            $this->files->renderScreen($result);

            return;
        }

        $message = self::messages()[$result] ?? null;

        if ($message !== null) {
            printf(
                '<div class="fluko-admin__message fluko-admin__message--%s" role="status"><p>%s</p></div>',
                esc_attr($message[0]),
                esc_html($message[1]),
            );
        }

        $user = $userId > 0 ? get_userdata($userId) : false;

        if ($user instanceof \WP_User) {
            $this->renderAccount($user, $page);
        } else {
            $this->renderDiffering();
            echo '<div class="fluko-admin__columns">';
            $this->renderList($term, $page);
            $this->files->renderCard();
            echo '</div>';
        }
    }

    /**
     * Accounts the daily check has found.
     */
    private function renderDiffering(): void
    {
        $ids = $this->audit->accounts();

        if ($ids === []) {
            return;
        }

        cache_users($ids);
        ?>
        <div class="fluko-admin__message fluko-admin__message--error" role="status">
            <p><?php esc_html_e('These balances do not match their history. Open an account to see the difference and correct it.', 'fluko-rewards-for-woocommerce'); ?></p>
            <ul>
                <?php foreach ($ids as $id) : ?>
                    <?php $user = get_userdata($id); ?>
                    <?php if ($user instanceof \WP_User) : ?>
                        <li><a href="<?php echo esc_url(self::url(['customer' => $id])); ?>"><?php echo esc_html(self::name($user)); ?></a></li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }

    private function renderList(string $term, int $page): void
    {
        $totals = $this->accounts->totals();
        $found = $term === '' ? [] : $this->accounts->search($term, self::SEARCH_LIMIT);
        $total = $term === '' ? $totals['count'] : count($found);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);
        $offset = ($page - 1) * self::PER_PAGE;
        $ids = $term === '' ? $this->accounts->page(self::PER_PAGE, $offset) : array_slice($found, $offset, self::PER_PAGE);
        $details = $this->accounts->details($ids);
        cache_users($ids);
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Accounts', 'fluko-rewards-for-woocommerce'); ?></h2>
            <p class="fluko-admin__hint">
                <?php
                /* translators: %s: number of bonuses. */
                echo esc_html(sprintf(__('Customers can still use %s in total. To add bonuses to somebody who has none yet, find them with the search.', 'fluko-rewards-for-woocommerce'), SpendOffer::format($totals['sum'])));
        ?>
            </p>
            <form class="fluko-admin__filters" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" role="search">
                <input type="hidden" name="page" value="<?php echo esc_attr(SettingsPage::SLUG); ?>">
                <input type="hidden" name="tab" value="<?php echo esc_attr(self::TAB); ?>">
                <div class="fluko-admin__field fluko-rewards__search">
                    <label class="fluko-label" for="fluko-rewards-s"><?php esc_html_e('Name, email or order number', 'fluko-rewards-for-woocommerce'); ?></label>
                    <input class="fluko-field fluko-field--sm" type="search" id="fluko-rewards-s" name="s" value="<?php echo esc_attr($term); ?>" maxlength="100">
                </div>
                <button type="submit" class="fluko-btn fluko-btn--line fluko-btn--sm"><?php esc_html_e('Search', 'fluko-rewards-for-woocommerce'); ?></button>
                <?php if ($term !== '') : ?>
                    <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url(self::url()); ?>"><?php esc_html_e('Clear', 'fluko-rewards-for-woocommerce'); ?></a>
                <?php endif; ?>
            </form>
            <?php if ($ids === []) : ?>
                <p class="fluko-admin__empty">
                    <?php
            echo $term === ''
                ? esc_html__('No accounts yet. The first one appears when a customer completes an order.', 'fluko-rewards-for-woocommerce')
                : esc_html__('Nobody found. Guests have no account, so an order of a guest is not found either.', 'fluko-rewards-for-woocommerce');
                ?>
                </p>
            <?php else : ?>
                <table class="fluko-table">
                    <thead>
                        <tr>
                            <th scope="col"><?php esc_html_e('Customer', 'fluko-rewards-for-woocommerce'); ?></th>
                            <th scope="col"><?php esc_html_e('Email', 'fluko-rewards-for-woocommerce'); ?></th>
                            <th scope="col"><?php esc_html_e('Balance', 'fluko-rewards-for-woocommerce'); ?></th>
                            <th scope="col"><?php esc_html_e('Last change', 'fluko-rewards-for-woocommerce'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ids as $id) : ?>
                            <?php $user = get_userdata($id); ?>
                            <?php if ($user instanceof \WP_User) : ?>
                                <tr>
                                    <td data-label="<?php esc_attr_e('Customer', 'fluko-rewards-for-woocommerce'); ?>"><a href="<?php echo esc_url(self::url(['customer' => $id])); ?>"><?php echo esc_html(self::name($user)); ?></a></td>
                                    <td data-label="<?php esc_attr_e('Email', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html($user->user_email); ?></td>
                                    <td data-label="<?php esc_attr_e('Balance', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(SpendOffer::format($details[$id]['balance'] ?? 0)); ?></td>
                                    <td data-label="<?php esc_attr_e('Last change', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(($details[$id]['time'] ?? 0) > 0 ? self::time($details[$id]['time']) : __('No changes yet', 'fluko-rewards-for-woocommerce')); ?></td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php Pager::render($page, self::PER_PAGE, $total, static fn(int $to): string => self::url(($term === '' ? [] : ['s' => rawurlencode($term)]) + ($to > 1 ? ['paged' => $to] : [])), __('Previous', 'fluko-rewards-for-woocommerce'), __('Next', 'fluko-rewards-for-woocommerce')); ?>
                <?php if (count($found) === self::SEARCH_LIMIT) : ?>
                    <p class="fluko-admin__hint">
                        <?php
                /* translators: %d: number of customers. */
                echo esc_html(sprintf(__('Only the first %d customers are shown. Type more to narrow the search.', 'fluko-rewards-for-woocommerce'), self::SEARCH_LIMIT));
                    ?>
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    }

    private function renderAccount(\WP_User $user, int $page): void
    {
        $balance = $this->ledger->balance($user->ID);
        $history = $this->ledger->historySum($user->ID);
        $total = $this->ledger->countRows($user->ID);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);
        $offset = ($page - 1) * self::PER_PAGE;
        $pending = $this->statement->pending($user->ID);
        $upcoming = array_slice($this->expiry->upcoming($user->ID), 0, AccountPage::DATES);
        $after = $history - $this->ledger->sumOfNewest($user->ID, $offset);
        ?>
        <p class="fluko-rewards__back"><a href="<?php echo esc_url(self::url()); ?>"><?php esc_html_e('All accounts', 'fluko-rewards-for-woocommerce'); ?></a></p>
        <?php if ($balance !== $history) : ?>
            <div class="fluko-admin__message fluko-admin__message--error" role="status">
                <p>
                    <?php
                    /* translators: 1: balance, 2: what the history adds up to. */
                    echo esc_html(sprintf(__('The balance is %1$s, but the history below adds up to %2$s. Something other than the plugin has changed the database, for example a backup restored in part.', 'fluko-rewards-for-woocommerce'), SpendOffer::format($balance), SpendOffer::format($history)));
            ?>
                </p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                    <input type="hidden" name="customer" value="<?php echo esc_attr((string) $user->ID); ?>">
                    <?php wp_nonce_field(self::ACTION . '_' . $user->ID); ?>
                    <button type="submit" name="do" value="restore" class="fluko-btn fluko-btn--line fluko-btn--sm">
                        <?php
                /* translators: %s: number of bonuses. */
                echo esc_html(sprintf(__('Set the balance to %s', 'fluko-rewards-for-woocommerce'), SpendOffer::format($history)));
            ?>
                    </button>
                </form>
            </div>
        <?php endif; ?>
        <div class="fluko-admin__columns">
            <div class="fluko-admin__stack">
                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php echo esc_html(self::name($user)); ?></h2>
                    <dl class="fluko-facts">
                        <dt><?php esc_html_e('Balance', 'fluko-rewards-for-woocommerce'); ?></dt>
                        <dd class="fluko-rewards__balance"><?php echo esc_html(SpendOffer::format($balance)); ?></dd>
                        <?php if ($upcoming !== []) : ?>
                            <dt><?php esc_html_e('Expires', 'fluko-rewards-for-woocommerce'); ?></dt>
                            <dd>
                                <?php foreach ($upcoming as $part) : ?>
                                    <span class="fluko-rewards__reason"><?php echo esc_html(sprintf(/* translators: 1: number, 2: date. */ __('%1$s after %2$s', 'fluko-rewards-for-woocommerce'), SpendOffer::format($part['amount']), Statement::lastDay($part['time']))); ?></span>
                                <?php endforeach; ?>
                            </dd>
                        <?php endif; ?>
                        <dt><?php esc_html_e('Email', 'fluko-rewards-for-woocommerce'); ?></dt>
                        <dd><?php echo esc_html($user->user_email); ?></dd>
                    </dl>
                    <?php if ($balance < 0) : ?>
                        <p class="fluko-admin__hint"><?php esc_html_e('The customer had already used the bonuses when they were taken back, for example after a return. The next purchases will cover it, no money is owed.', 'fluko-rewards-for-woocommerce'); ?></p>
                    <?php endif; ?>
                    <div class="fluko-admin__actions">
                        <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url(self::ordersUrl($user->ID)); ?>"><?php esc_html_e('Orders', 'fluko-rewards-for-woocommerce'); ?></a>
                        <?php if (current_user_can('edit_user', $user->ID)) : ?>
                            <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url(get_edit_user_link($user->ID)); ?>"><?php esc_html_e('Profile', 'fluko-rewards-for-woocommerce'); ?></a>
                        <?php endif; ?>
                    </div>
                </section>

                <?php if ($pending !== []) : ?>
                    <section class="fluko-admin__card">
                        <h2 class="fluko-admin__card-title"><?php esc_html_e('On the way', 'fluko-rewards-for-woocommerce'); ?></h2>
                        <table class="fluko-table">
                            <thead>
                                <tr>
                                    <th scope="col"><?php esc_html_e('Order', 'fluko-rewards-for-woocommerce'); ?></th>
                                    <th scope="col"><?php esc_html_e('Available', 'fluko-rewards-for-woocommerce'); ?></th>
                                    <th scope="col"><?php esc_html_e('Amount', 'fluko-rewards-for-woocommerce'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pending as $row) : ?>
                                    <tr>
                                        <td data-label="<?php esc_attr_e('Order', 'fluko-rewards-for-woocommerce'); ?>"><a href="<?php echo esc_url($row['order']->get_edit_order_url()); ?>">#<?php echo esc_html($row['order']->get_order_number()); ?></a></td>
                                        <td data-label="<?php esc_attr_e('Available', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html($row['when']); ?></td>
                                        <td data-label="<?php esc_attr_e('Amount', 'fluko-rewards-for-woocommerce'); ?>">+<?php echo esc_html(SpendOffer::format($row['amount'])); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </section>
                <?php endif; ?>

                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('History', 'fluko-rewards-for-woocommerce'); ?></h2>
                    <?php if ($total === 0) : ?>
                        <p class="fluko-admin__empty"><?php esc_html_e('No changes yet.', 'fluko-rewards-for-woocommerce'); ?></p>
                    <?php else : ?>
                        <table class="fluko-table">
                            <thead>
                                <tr>
                                    <th scope="col"><?php esc_html_e('Date', 'fluko-rewards-for-woocommerce'); ?></th>
                                    <th scope="col"><?php esc_html_e('Reason', 'fluko-rewards-for-woocommerce'); ?></th>
                                    <th scope="col"><?php esc_html_e('Amount', 'fluko-rewards-for-woocommerce'); ?></th>
                                    <th scope="col"><?php esc_html_e('Balance after', 'fluko-rewards-for-woocommerce'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($this->statement->history($user->ID, self::PER_PAGE, $offset) as $row) : ?>
                                    <tr>
                                        <td data-label="<?php esc_attr_e('Date', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(self::time($row['time'])); ?></td>
                                        <td data-label="<?php esc_attr_e('Reason', 'fluko-rewards-for-woocommerce'); ?>">
                                            <span class="fluko-rewards__reason">
                                                <?php if ($row['order'] !== null) : ?>
                                                    <a href="<?php echo esc_url($row['order']->get_edit_order_url()); ?>"><?php echo esc_html($row['text']); ?></a>
                                                <?php else : ?>
                                                    <?php echo esc_html($row['text']); ?>
                                                <?php endif; ?>
                                                <?php if ($row['manual'] && $row['author'] > 0) : ?>
                                                    <span class="fluko-rewards__author"><?php echo esc_html(self::author($row['author'])); ?></span>
                                                <?php endif; ?>
                                            </span>
                                        </td>
                                        <td data-label="<?php esc_attr_e('Amount', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(($row['amount'] > 0 ? '+' : '') . SpendOffer::format($row['amount'])); ?></td>
                                        <td data-label="<?php esc_attr_e('Balance after', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(SpendOffer::format($after)); ?></td>
                                    </tr>
                                    <?php $after -= $row['amount']; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php Pager::render($page, self::PER_PAGE, $total, static fn(int $to): string => self::url(['customer' => $user->ID] + ($to > 1 ? ['paged' => $to] : [])), __('Newer', 'fluko-rewards-for-woocommerce'), __('Older', 'fluko-rewards-for-woocommerce')); ?>
                    <?php endif; ?>
                </section>
            </div>
            <?php $this->renderForm($user->ID); ?>
        </div>
        <?php
    }

    private function renderForm(int $userId): void
    {
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Change the balance', 'fluko-rewards-for-woocommerce'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <input type="hidden" name="customer" value="<?php echo esc_attr((string) $userId); ?>">
                <input type="hidden" name="seen" value="<?php echo esc_attr((string) $this->ledger->lastRow($userId)); ?>">
                <?php wp_nonce_field(self::ACTION . '_' . $userId); ?>
                <div class="fluko-admin__fields">
                    <div class="fluko-segment fluko-segment--sm fluko-segment--fill" role="radiogroup" aria-label="<?php esc_attr_e('What to do', 'fluko-rewards-for-woocommerce'); ?>">
                        <label><input type="radio" name="do" value="add" checked><span><?php esc_html_e('Add', 'fluko-rewards-for-woocommerce'); ?></span></label>
                        <label><input type="radio" name="do" value="take"><span><?php esc_html_e('Take off', 'fluko-rewards-for-woocommerce'); ?></span></label>
                    </div>
                    <div class="fluko-admin__field">
                        <label class="fluko-label" for="fluko-rewards-amount"><?php esc_html_e('Amount', 'fluko-rewards-for-woocommerce'); ?></label>
                        <input class="fluko-field fluko-rewards__number" type="text" inputmode="decimal" autocomplete="off" required id="fluko-rewards-amount" name="amount">
                    </div>
                    <div class="fluko-admin__field">
                        <label class="fluko-label" for="fluko-rewards-note"><?php esc_html_e('Reason', 'fluko-rewards-for-woocommerce'); ?></label>
                        <input class="fluko-field" type="text" autocomplete="off" required maxlength="<?php echo esc_attr((string) self::NOTE_LENGTH); ?>" id="fluko-rewards-note" name="note" aria-describedby="fluko-rewards-note-hint">
                        <p class="fluko-admin__field-hint" id="fluko-rewards-note-hint"><?php esc_html_e('The customer sees it in the history, for example: Sorry for the late delivery.', 'fluko-rewards-for-woocommerce'); ?></p>
                    </div>
                </div>
                <div class="fluko-admin__actions">
                    <button type="submit" class="fluko-btn fluko-btn--accent"><?php esc_html_e('Save', 'fluko-rewards-for-woocommerce'); ?></button>
                </div>
            </form>
        </section>
        <?php
    }

    public static function name(\WP_User $user): string
    {
        $name = trim($user->first_name . ' ' . $user->last_name);

        return $name !== '' ? $name : $user->display_name;
    }

    private static function author(int $id): string
    {
        $user = get_userdata($id);

        return $user instanceof \WP_User ? $user->display_name : __('Deleted user', 'fluko-rewards-for-woocommerce');
    }

    private static function time(int $time): string
    {
        return (string) wp_date(wc_date_format() . ' ' . wc_time_format(), $time);
    }

    private static function ordersUrl(int $userId): string
    {
        return OrderUtil::custom_orders_table_usage_is_enabled()
            ? admin_url('admin.php?page=wc-orders&_customer_user=' . $userId)
            : admin_url('edit.php?post_type=shop_order&_customer_user=' . $userId);
    }
}
