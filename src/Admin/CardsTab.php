<?php

declare(strict_types=1);

namespace Fluko\Rewards\Admin;

use Fluko\Rewards\Domain\CardCode;
use Fluko\Rewards\Infrastructure\Cards\CardProduct;
use Fluko\Rewards\Infrastructure\Cards\Cards;
use Fluko\Rewards\Infrastructure\Ledger\Audit;
use Fluko\Rewards\Infrastructure\Mail\Mailer;
use Fluko\Rewards\Infrastructure\Orders\Money;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;
use Fluko\Rewards\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * Gift cards tab: the list with search and the screen of one card. The whole
 * code is never shown here, a lost email is sent again instead.
 *
 * @phpstan-import-type Card from Cards
 */
final class CardsTab implements Module
{
    public const TAB = 'cards';
    public const ACTION = 'fluko_rewards_card';
    public const PER_PAGE = 20;

    private const SEARCH_LIMIT = 100;
    private const HISTORY = 100;

    public function __construct(
        private readonly PluginInfo $info,
        private readonly Hooks $hooks,
        private readonly Cards $cards,
        private readonly Mailer $mailer,
        private readonly Audit $audit,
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

    /**
     * A shop without gift cards does not need the tab.
     */
    public function needed(): bool
    {
        return CardProduct::on() || $this->cards->totals()['count'] > 0;
    }

    private function handle(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked right below, per card.
        $id = isset($_POST['card']) ? absint(wp_unslash($_POST['card'])) : 0;
        check_admin_referer(self::ACTION . '_' . $id);

        if (! current_user_can($this->info->capability)) {
            wp_die(esc_html__('You are not allowed to change this card.', 'fluko-rewards-for-woocommerce'), '', ['response' => 403]);
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above.
        $result = $this->change(
            $id,
            isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : '',
            isset($_POST['email']) ? sanitize_text_field(wp_unslash($_POST['email'])) : '',
        );
        // phpcs:enable

        wp_safe_redirect(self::url(['card' => $id, 'result' => $result]));
        exit;
    }

    /**
     * @param string $do Either block, open, restore or send.
     *
     * @return string A key of messages().
     */
    public function change(int $id, string $do, string $email = ''): string
    {
        if ($this->cards->get($id) === null) {
            return 'gone';
        }

        if ($do === 'block' || $do === 'open') {
            $this->cards->block($id, $do === 'block');

            return $do;
        }

        if ($do === 'restore') {
            $this->cards->restore($id);

            return 'restored';
        }

        if (is_email($email) === false) {
            return 'email';
        }

        $this->cards->sendTo($id, $email);

        return $this->mailer->sendCard($id) ? 'sent' : 'unsent';
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    private static function messages(): array
    {
        return [
            'block' => ['success', __('The card is blocked. Nobody can pay with it until you unblock it.', 'fluko-rewards-for-woocommerce')],
            'open' => ['success', __('The card works again.', 'fluko-rewards-for-woocommerce')],
            'restored' => ['success', __('The balance matches the history again.', 'fluko-rewards-for-woocommerce')],
            'sent' => ['success', __('The email with the code is sent.', 'fluko-rewards-for-woocommerce')],
            'unsent' => ['error', __('The email was not sent. Check that the gift card email is turned on in WooCommerce and that the site can send emails.', 'fluko-rewards-for-woocommerce')],
            'email' => ['error', __('Nothing has changed: check the email address.', 'fluko-rewards-for-woocommerce')],
            'gone' => ['error', __('There is no such card.', 'fluko-rewards-for-woocommerce')],
        ];
    }

    public function render(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only, picks what to show.
        $id = isset($_GET['card']) ? absint(wp_unslash($_GET['card'])) : 0;
        $page = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
        $term = isset($_GET['s']) ? trim(sanitize_text_field(wp_unslash($_GET['s']))) : '';
        $result = isset($_GET['result']) ? sanitize_key(wp_unslash($_GET['result'])) : '';
        // phpcs:enable
        $message = self::messages()[$result] ?? null;

        if ($message !== null) {
            printf(
                '<div class="fluko-admin__message fluko-admin__message--%s" role="status"><p>%s</p></div>',
                esc_attr($message[0]),
                esc_html($message[1]),
            );
        }

        $card = $id > 0 ? $this->cards->get($id) : null;

        if ($card !== null) {
            $this->renderCard($card);
        } else {
            $this->renderDiffering();
            $this->renderList($term, $page);
        }
    }

    /**
     * Cards the daily check has found.
     */
    private function renderDiffering(): void
    {
        $cards = array_filter(array_map($this->cards->get(...), $this->audit->cards()));

        if ($cards === []) {
            return;
        }
        ?>
        <div class="fluko-admin__message fluko-admin__message--error" role="status">
            <p><?php esc_html_e('These balances do not match their history. Open a card to see the difference and correct it.', 'fluko-rewards-for-woocommerce'); ?></p>
            <ul>
                <?php foreach ($cards as $card) : ?>
                    <li><a href="<?php echo esc_url(self::url(['card' => $card['id']])); ?>"><?php echo esc_html(CardCode::mask($card['code'])); ?></a></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }

    private function renderList(string $term, int $page): void
    {
        $totals = $this->cards->totals();
        $found = $term === '' ? [] : $this->cards->search($term, self::SEARCH_LIMIT);
        $total = $term === '' ? $totals['count'] : count($found);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);
        $offset = ($page - 1) * self::PER_PAGE;
        $cards = $term === '' ? $this->cards->page(self::PER_PAGE, $offset) : array_slice($found, $offset, self::PER_PAGE);
        $sums = array_map(static fn(int $sum, string $currency): string => Money::text($sum, $currency), $totals['sums'], array_keys($totals['sums']));
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Gift cards', 'fluko-rewards-for-woocommerce'); ?></h2>
            <?php if ($sums !== []) : ?>
                <p class="fluko-admin__hint">
                    <?php
                    /* translators: %s: sum of money. */
                    echo esc_html(sprintf(__('Can still be spent in total: %s', 'fluko-rewards-for-woocommerce'), implode(', ', $sums)));
                ?>
                </p>
            <?php endif; ?>
            <form class="fluko-admin__filters" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" role="search">
                <input type="hidden" name="page" value="<?php echo esc_attr(SettingsPage::SLUG); ?>">
                <input type="hidden" name="tab" value="<?php echo esc_attr(self::TAB); ?>">
                <div class="fluko-admin__field fluko-rewards__search">
                    <label class="fluko-label" for="fluko-rewards-s"><?php esc_html_e('End of the code, email or order number', 'fluko-rewards-for-woocommerce'); ?></label>
                    <input class="fluko-field fluko-field--sm" type="search" id="fluko-rewards-s" name="s" value="<?php echo esc_attr($term); ?>" maxlength="100">
                </div>
                <button type="submit" class="fluko-btn fluko-btn--line fluko-btn--sm"><?php esc_html_e('Search', 'fluko-rewards-for-woocommerce'); ?></button>
                <?php if ($term !== '') : ?>
                    <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url(self::url()); ?>"><?php esc_html_e('Clear', 'fluko-rewards-for-woocommerce'); ?></a>
                <?php endif; ?>
            </form>
            <?php if ($cards === []) : ?>
                <p class="fluko-admin__empty">
                    <?php
                    echo $term === ''
                        ? esc_html__('No gift cards sold yet. To sell one, add a product and tick "Gift card" next to its type.', 'fluko-rewards-for-woocommerce')
                        : esc_html__('No such cards found.', 'fluko-rewards-for-woocommerce');
                ?>
                </p>
            <?php else : ?>
                <table class="fluko-table">
                    <thead>
                        <tr>
                            <th scope="col"><?php esc_html_e('Card', 'fluko-rewards-for-woocommerce'); ?></th>
                            <th scope="col"><?php esc_html_e('Recipient', 'fluko-rewards-for-woocommerce'); ?></th>
                            <th scope="col"><?php esc_html_e('Balance', 'fluko-rewards-for-woocommerce'); ?></th>
                            <th scope="col"><?php esc_html_e('Sold', 'fluko-rewards-for-woocommerce'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($cards as $card) : ?>
                            <tr>
                                <td data-label="<?php esc_attr_e('Card', 'fluko-rewards-for-woocommerce'); ?>">
                                    <span class="fluko-rewards__reason">
                                        <a href="<?php echo esc_url(self::url(['card' => $card['id']])); ?>"><?php echo esc_html(CardCode::mask($card['code'])); ?></a>
                                        <?php if ($card['blocked']) : ?>
                                            <span class="fluko-status fluko-status--warning"><?php esc_html_e('Blocked', 'fluko-rewards-for-woocommerce'); ?></span>
                                        <?php endif; ?>
                                    </span>
                                </td>
                                <td data-label="<?php esc_attr_e('Recipient', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html($card['recipient'] === '' ? '-' : $card['recipient']); ?></td>
                                <td data-label="<?php esc_attr_e('Balance', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(Money::text($card['balance'], $card['currency'])); ?></td>
                                <td data-label="<?php esc_attr_e('Sold', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(self::time($card['time'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php Pager::render($page, self::PER_PAGE, $total, static fn(int $to): string => self::url(($term === '' ? [] : ['s' => rawurlencode($term)]) + ($to > 1 ? ['paged' => $to] : [])), __('Previous', 'fluko-rewards-for-woocommerce'), __('Next', 'fluko-rewards-for-woocommerce')); ?>
            <?php endif; ?>
        </section>
        <?php
    }

    /**
     * @param Card $card
     */
    private function renderCard(array $card): void
    {
        $order = wc_get_order($card['order_id']);
        $history = $this->cards->history($card['id'], self::HISTORY);
        $sum = $this->cards->historySum($card['id']);
        ?>
        <p class="fluko-rewards__back"><a href="<?php echo esc_url(self::url()); ?>"><?php esc_html_e('All gift cards', 'fluko-rewards-for-woocommerce'); ?></a></p>
        <?php if ($card['balance'] !== $sum) : ?>
            <div class="fluko-admin__message fluko-admin__message--error" role="status">
                <p>
                    <?php
                    /* translators: 1: balance, 2: what the history adds up to. */
                    echo esc_html(sprintf(__('The balance is %1$s, but the history below adds up to %2$s. Something other than the plugin has changed the database, for example a backup restored in part.', 'fluko-rewards-for-woocommerce'), Money::text($card['balance'], $card['currency']), Money::text($sum, $card['currency'])));
            ?>
                </p>
                <?php $this->openForm($card['id']); ?>
                    <button type="submit" name="do" value="restore" class="fluko-btn fluko-btn--line fluko-btn--sm">
                        <?php
                /* translators: %s: sum of money. */
                echo esc_html(sprintf(__('Set the balance to %s', 'fluko-rewards-for-woocommerce'), Money::text($sum, $card['currency'])));
            ?>
                    </button>
                </form>
            </div>
        <?php endif; ?>
        <div class="fluko-admin__columns">
            <div class="fluko-admin__stack">
                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title">
                        <?php
                        /* translators: %s: end of the card code. */
                        echo esc_html(sprintf(__('Gift card %s', 'fluko-rewards-for-woocommerce'), CardCode::mask($card['code'])));
        ?>
                    </h2>
                    <dl class="fluko-facts">
                        <dt><?php esc_html_e('Balance', 'fluko-rewards-for-woocommerce'); ?></dt>
                        <dd class="fluko-rewards__balance"><?php echo esc_html(Money::text($card['balance'], $card['currency'])); ?></dd>
                        <dt><?php esc_html_e('Status', 'fluko-rewards-for-woocommerce'); ?></dt>
                        <dd>
                            <?php if ($card['blocked']) : ?>
                                <span class="fluko-status fluko-status--warning"><?php esc_html_e('Blocked', 'fluko-rewards-for-woocommerce'); ?></span>
                            <?php else : ?>
                                <span class="fluko-status fluko-status--ok"><?php esc_html_e('Works', 'fluko-rewards-for-woocommerce'); ?></span>
                            <?php endif; ?>
                        </dd>
                        <dt><?php esc_html_e('Recipient', 'fluko-rewards-for-woocommerce'); ?></dt>
                        <dd><?php echo esc_html($card['recipient'] === '' ? '-' : $card['recipient']); ?></dd>
                        <?php if ($card['message'] !== '') : ?>
                            <dt><?php esc_html_e('Message', 'fluko-rewards-for-woocommerce'); ?></dt>
                            <dd><?php echo esc_html($card['message']); ?></dd>
                        <?php endif; ?>
                        <dt><?php esc_html_e('Sold', 'fluko-rewards-for-woocommerce'); ?></dt>
                        <dd><?php echo esc_html(self::time($card['time'])); ?><?php echo $order instanceof \WC_Order ? ', ' . wp_kses_post(self::orderLink($order)) : ''; ?></dd>
                    </dl>
                    <?php if ($card['balance'] < 0) : ?>
                        <p class="fluko-admin__hint"><?php esc_html_e('The money for this card went back to the buyer, but the card had already paid for another order. Check that order, the store has lost this sum.', 'fluko-rewards-for-woocommerce'); ?></p>
                    <?php endif; ?>
                </section>
                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('History', 'fluko-rewards-for-woocommerce'); ?></h2>
                    <table class="fluko-table">
                        <thead>
                            <tr>
                                <th scope="col"><?php esc_html_e('Date', 'fluko-rewards-for-woocommerce'); ?></th>
                                <th scope="col"><?php esc_html_e('Reason', 'fluko-rewards-for-woocommerce'); ?></th>
                                <th scope="col"><?php esc_html_e('Amount', 'fluko-rewards-for-woocommerce'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($history as $row) : ?>
                                <?php $rowOrder = wc_get_order($row['order_id']); ?>
                                <tr>
                                    <td data-label="<?php esc_attr_e('Date', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(self::time($row['time'])); ?></td>
                                    <td data-label="<?php esc_attr_e('Reason', 'fluko-rewards-for-woocommerce'); ?>"><span class="fluko-rewards__reason"><?php echo esc_html(self::reason($row['kind'], $row['amount'])); ?><?php echo $rowOrder instanceof \WC_Order ? ', ' . wp_kses_post(self::orderLink($rowOrder)) : ''; ?></span></td>
                                    <td data-label="<?php esc_attr_e('Amount', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(($row['amount'] > 0 ? '+' : '') . Money::text($row['amount'], $card['currency'])); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </section>
            </div>
            <div class="fluko-admin__stack">
                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('Send the code again', 'fluko-rewards-for-woocommerce'); ?></h2>
                    <?php if ($card['balance'] > 0 && ! $card['blocked']) : ?>
                        <?php $this->openForm($card['id']); ?>
                            <div class="fluko-admin__fields">
                                <div class="fluko-admin__field">
                                    <label class="fluko-label" for="fluko-rewards-email"><?php esc_html_e('Email', 'fluko-rewards-for-woocommerce'); ?></label>
                                    <input class="fluko-field" type="email" required maxlength="190" autocomplete="off" id="fluko-rewards-email" name="email" value="<?php echo esc_attr($card['recipient']); ?>">
                                </div>
                            </div>
                            <div class="fluko-admin__actions">
                                <button type="submit" name="do" value="send" class="fluko-btn fluko-btn--accent"><?php esc_html_e('Send', 'fluko-rewards-for-woocommerce'); ?></button>
                            </div>
                        </form>
                    <?php else : ?>
                        <p class="fluko-admin__hint"><?php esc_html_e('Only a card that works and has money on it can be sent.', 'fluko-rewards-for-woocommerce'); ?></p>
                    <?php endif; ?>
                </section>
                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php $card['blocked'] ? esc_html_e('Unblock the card', 'fluko-rewards-for-woocommerce') : esc_html_e('Block the card', 'fluko-rewards-for-woocommerce'); ?></h2>
                    <p class="fluko-admin__hint"><?php $card['blocked'] ? esc_html_e('The balance is as it was, the customer can pay with the card again right away.', 'fluko-rewards-for-woocommerce') : esc_html_e('Block a card when its code was stolen. The money stays on it, and orders already paid with it do not change.', 'fluko-rewards-for-woocommerce'); ?></p>
                    <?php $this->openForm($card['id']); ?>
                        <div class="fluko-admin__actions">
                            <button type="submit" name="do" value="<?php echo $card['blocked'] ? 'open' : 'block'; ?>" class="fluko-btn fluko-btn--line"><?php $card['blocked'] ? esc_html_e('Unblock', 'fluko-rewards-for-woocommerce') : esc_html_e('Block', 'fluko-rewards-for-woocommerce'); ?></button>
                        </div>
                    </form>
                </section>
            </div>
        </div>
        <?php
    }

    private function openForm(int $id): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <input type="hidden" name="card" value="<?php echo esc_attr((string) $id); ?>">
            <?php wp_nonce_field(self::ACTION . '_' . $id); ?>
        <?php
    }

    private static function reason(string $kind, int $amount): string
    {
        return match (true) {
            $kind === Cards::ISSUE && $amount > 0 => __('Sold', 'fluko-rewards-for-woocommerce'),
            $kind === Cards::ISSUE => __('Card returned', 'fluko-rewards-for-woocommerce'),
            $amount < 0 => __('Paid for an order', 'fluko-rewards-for-woocommerce'),
            default => __('Came back from an order', 'fluko-rewards-for-woocommerce'),
        };
    }

    private static function orderLink(\WC_Order $order): string
    {
        return sprintf('<a href="%s">#%s</a>', esc_url($order->get_edit_order_url()), esc_html($order->get_order_number()));
    }

    private static function time(int $time): string
    {
        return (string) wp_date(wc_date_format() . ' ' . wc_time_format(), $time);
    }
}
