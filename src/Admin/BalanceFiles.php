<?php

declare(strict_types=1);

namespace Fluko\Rewards\Admin;

use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Domain\BalanceFile;
use Fluko\Rewards\Infrastructure\Cart\SpendOffer;
use Fluko\Rewards\Infrastructure\Ledger\Accounts;
use Fluko\Rewards\Infrastructure\Ledger\Import;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;
use Fluko\Rewards\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * Balances in a file: the shop downloads all of them or loads a list of
 * changes, looks at the check and only then applies it.
 *
 * @phpstan-import-type State from Import
 */
final class BalanceFiles implements Module
{
    public const EXPORT = 'fluko_rewards_export';
    public const IMPORT = 'fluko_rewards_import';

    private const MOST_BYTES = 2 * MB_IN_BYTES;
    private const PREVIEW = 20;
    private const EXPORT_PAGE = 500;

    public function __construct(
        private readonly PluginInfo $info,
        private readonly Hooks $hooks,
        private readonly Accounts $accounts,
        private readonly Import $import,
    ) {}

    public function register(): void
    {
        $this->hooks->action('admin_post_' . self::EXPORT, $this->export(...), 10, 0);
        $this->hooks->action('admin_post_' . self::IMPORT, $this->handle(...), 10, 0);
    }

    private function allow(string $action): void
    {
        check_admin_referer($action);

        if (! current_user_can($this->info->capability)) {
            wp_die(esc_html__('You are not allowed to change balances.', 'fluko-rewards-for-woocommerce'), '', ['response' => 403]);
        }
    }

    private function export(): void
    {
        $this->allow(self::EXPORT);
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="fluko-rewards-' . wp_date('Y-m-d') . '.csv"');
        // phpcs:disable WordPress.WP.AlternativeFunctions -- the answer itself, not a file.
        $out = fopen('php://output', 'w');

        if ($out !== false) {
            // Without this mark Excel spoils names that are not in English.
            fwrite($out, "\xEF\xBB\xBF");

            foreach ($this->table() as $row) {
                fputcsv($out, $row, ',', '"', '');
            }
        }
        // phpcs:enable

        exit;
    }

    /**
     * @return \Generator<int, array{0: string, 1: string, 2: string}>
     */
    public function table(): \Generator
    {
        yield ['email', 'balance', 'name'];
        $last = 0;

        do {
            $rows = $this->accounts->after($last, self::EXPORT_PAGE);
            cache_users(array_column($rows, 'user'));

            foreach ($rows as $row) {
                $last = $row['user'];
                $user = get_userdata($last);

                if ($user instanceof \WP_User) {
                    yield [
                        BalanceFile::cell($user->user_email),
                        number_format($row['balance'] / Amount::SCALE, wc_get_price_decimals(), '.', ''),
                        BalanceFile::cell(AccountsTab::name($user)),
                    ];
                }
            }
        } while (count($rows) === self::EXPORT_PAGE);
    }

    private function handle(): void
    {
        $this->allow(self::IMPORT);
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above.
        $do = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : '';
        $id = isset($_POST['check']) ? sanitize_text_field(wp_unslash($_POST['check'])) : '';
        $reason = isset($_POST['reason']) ? trim(mb_substr(sanitize_text_field(wp_unslash($_POST['reason'])), 0, AccountsTab::NOTE_LENGTH)) : '';
        // phpcs:enable

        if ($do === 'apply') {
            $result = $this->import->start($id) ? '' : 'stale';
        } elseif ($do === 'cancel') {
            $this->import->forget();
            wp_safe_redirect(AccountsTab::url());
            exit;
        } else {
            $content = self::uploaded();
            $result = match (true) {
                $content === null => 'upload',
                $reason === '' => 'reason',
                default => $this->import->check($content, $reason, get_current_user_id()),
            };
        }

        wp_safe_redirect(AccountsTab::url($result === '' ? ['file' => 1] : ['file' => 1, 'result' => $result]));
        exit;
    }

    private static function uploaded(): ?string
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- the nonce is checked before, the path comes from PHP and is only read.
        $file = $_FILES['balances'] ?? null;
        $path = is_array($file) && ($file['error'] ?? null) === UPLOAD_ERR_OK && is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        // phpcs:enable

        if ($path === '' || ! is_uploaded_file($path) || filesize($path) > self::MOST_BYTES) {
            return null;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file of this request.
        $content = file_get_contents($path);

        return $content === false ? null : $content;
    }

    private static function problem(string $result): string
    {
        return match ($result) {
            'upload' => __('The file did not arrive. Choose a CSV file up to 2 MB and try again.', 'fluko-rewards-for-woocommerce'),
            'reason' => __('Write a reason, the customers will see it.', 'fluko-rewards-for-woocommerce'),
            'format' => __('This is not a table the plugin can read. Save it as CSV with the columns email and balance.', 'fluko-rewards-for-woocommerce'),
            'empty' => __('There are no customers in this file.', 'fluko-rewards-for-woocommerce'),
            /* translators: %s: number of lines. */
            'long' => sprintf(__('The file is too long. Split it into parts of up to %s lines.', 'fluko-rewards-for-woocommerce'), number_format_i18n(Import::MOST_ROWS)),
            'running' => __('Another file is being applied right now. Wait until it is finished.', 'fluko-rewards-for-woocommerce'),
            'stale' => __('This check is out of date. Look at the current one or load the file again.', 'fluko-rewards-for-woocommerce'),
            default => '',
        };
    }

    private static function why(string $why): string
    {
        return match ($why) {
            'unknown' => __('No customer with this email', 'fluko-rewards-for-woocommerce'),
            'amount' => __('Not a number, or zero. Write a thousand as 1000', 'fluko-rewards-for-woocommerce'),
            'twice' => __('The customer is in the file twice, the first line counts', 'fluko-rewards-for-woocommerce'),
            'repeated' => __('Already applied earlier with the same reason', 'fluko-rewards-for-woocommerce'),
            default => __('The account holds less than you want to take off', 'fluko-rewards-for-woocommerce'),
        };
    }

    /**
     * The card under the list of accounts.
     */
    public function renderCard(): void
    {
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Balances in a file', 'fluko-rewards-for-woocommerce'); ?></h2>
            <p class="fluko-admin__hint"><?php esc_html_e('Download all balances as CSV for a spreadsheet, or move them to another shop.', 'fluko-rewards-for-woocommerce'); ?></p>
            <div class="fluko-admin__actions">
                <a class="fluko-btn fluko-btn--line" download href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=' . self::EXPORT), self::EXPORT)); ?>"><?php esc_html_e('Download', 'fluko-rewards-for-woocommerce'); ?></a>
                <a class="fluko-btn fluko-btn--line" href="<?php echo esc_url(AccountsTab::url(['file' => 1])); ?>"><?php esc_html_e('Load a file', 'fluko-rewards-for-woocommerce'); ?></a>
            </div>
        </section>
        <?php
    }

    public function renderScreen(string $result): void
    {
        $problem = self::problem($result);
        $state = $this->import->state();

        if ($problem !== '') {
            printf('<div class="fluko-admin__message fluko-admin__message--error" role="status"><p>%s</p></div>', esc_html($problem));
        }
        ?>
        <p class="fluko-rewards__back"><a href="<?php echo esc_url(AccountsTab::url()); ?>"><?php esc_html_e('All accounts', 'fluko-rewards-for-woocommerce'); ?></a></p>
        <?php
        if ($state !== null && $state['state'] === Import::CHECKED) {
            $this->renderCheck($state);

            return;
        }

        if ($state !== null) {
            self::renderProgress($state);
        }

        if ($state === null || $state['state'] === Import::FINISHED) {
            self::renderForm();
        }
    }

    private static function renderForm(): void
    {
        ?>
        <div class="fluko-admin__columns">
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Load a file', 'fluko-rewards-for-woocommerce'); ?></h2>
            <p class="fluko-admin__hint"><?php esc_html_e('The numbers are added to the balances, a number with a minus is taken off. You will see a check first, nothing changes before you confirm it. The same file loaded again with the same reason changes nothing.', 'fluko-rewards-for-woocommerce'); ?></p>
            <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::IMPORT); ?>">
                <?php wp_nonce_field(self::IMPORT); ?>
                <div class="fluko-admin__row fluko-rewards__file">
                    <div class="fluko-admin__field">
                        <label class="fluko-label" for="fluko-rewards-file"><?php esc_html_e('CSV file', 'fluko-rewards-for-woocommerce'); ?></label>
                        <input class="fluko-field fluko-field--file" type="file" required accept=".csv,.txt,text/csv" id="fluko-rewards-file" name="balances" aria-describedby="fluko-rewards-file-hint">
                        <p class="fluko-admin__field-hint" id="fluko-rewards-file-hint"><?php esc_html_e('Two columns: email and balance. Other columns are ignored. The customers must have accounts in the shop already.', 'fluko-rewards-for-woocommerce'); ?></p>
                    </div>
                    <div class="fluko-admin__field">
                        <label class="fluko-label" for="fluko-rewards-reason"><?php esc_html_e('Reason', 'fluko-rewards-for-woocommerce'); ?></label>
                        <input class="fluko-field" type="text" autocomplete="off" required maxlength="<?php echo esc_attr((string) AccountsTab::NOTE_LENGTH); ?>" id="fluko-rewards-reason" name="reason" aria-describedby="fluko-rewards-reason-hint">
                        <p class="fluko-admin__field-hint" id="fluko-rewards-reason-hint"><?php esc_html_e('The customers see it in the history, for example: Balance from the old shop. No emails are sent.', 'fluko-rewards-for-woocommerce'); ?></p>
                    </div>
                </div>
                <div class="fluko-admin__actions">
                    <button type="submit" name="do" value="check" class="fluko-btn fluko-btn--accent"><?php esc_html_e('Check the file', 'fluko-rewards-for-woocommerce'); ?></button>
                </div>
            </form>
        </section>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('How the file looks', 'fluko-rewards-for-woocommerce'); ?></h2>
            <table class="fluko-table">
                <thead><tr><th scope="col">email</th><th scope="col">balance</th></tr></thead>
                <tbody>
                    <tr><td data-label="email">olena@example.com</td><td data-label="balance">120.50</td></tr>
                    <tr><td data-label="email">james@example.com</td><td data-label="balance">-15</td></tr>
                </tbody>
            </table>
        </section>
        </div>
        <?php
    }

    /**
     * @param State $state
     */
    private function renderCheck(array $state): void
    {
        $changes = array_column($state['rows'], 1);
        $added = array_sum(array_filter($changes, static fn(int $units): bool => $units > 0));
        $taken = -array_sum(array_filter($changes, static fn(int $units): bool => $units < 0));
        ?>
        <div class="fluko-admin__stack">
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Check of the file', 'fluko-rewards-for-woocommerce'); ?></h2>
            <dl class="fluko-facts">
                <dt><?php esc_html_e('Customers', 'fluko-rewards-for-woocommerce'); ?></dt>
                <dd><?php echo esc_html(number_format_i18n($state['total'])); ?></dd>
                <dt><?php esc_html_e('Added in total', 'fluko-rewards-for-woocommerce'); ?></dt>
                <dd><?php echo esc_html(SpendOffer::format($added)); ?></dd>
                <?php if ($taken > 0) : ?>
                    <dt><?php esc_html_e('Taken off in total', 'fluko-rewards-for-woocommerce'); ?></dt>
                    <dd><?php echo esc_html(SpendOffer::format($taken)); ?></dd>
                <?php endif; ?>
                <dt><?php esc_html_e('Lines left out', 'fluko-rewards-for-woocommerce'); ?></dt>
                <dd><?php echo esc_html(number_format_i18n($state['skipped'])); ?></dd>
                <dt><?php esc_html_e('Reason', 'fluko-rewards-for-woocommerce'); ?></dt>
                <dd><?php echo esc_html($state['reason']); ?></dd>
            </dl>
            <form class="fluko-rewards__confirm" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::IMPORT); ?>">
                <input type="hidden" name="check" value="<?php echo esc_attr($state['id']); ?>">
                <?php wp_nonce_field(self::IMPORT); ?>
                <div class="fluko-admin__actions">
                    <?php if ($state['total'] > 0) : ?>
                        <button type="submit" name="do" value="apply" class="fluko-btn fluko-btn--accent"><?php esc_html_e('Change the balances', 'fluko-rewards-for-woocommerce'); ?></button>
                    <?php endif; ?>
                    <button type="submit" name="do" value="cancel" class="fluko-btn fluko-btn--line"><?php esc_html_e('Cancel', 'fluko-rewards-for-woocommerce'); ?></button>
                </div>
            </form>
        </section>
        <?php
        if ($state['rows'] !== []) {
            $this->renderChanges($state);
        }

        if ($state['problems'] !== []) {
            self::renderProblems($state);
        }

        echo '</div>';
    }

    /**
     * @param State $state
     */
    private function renderChanges(array $state): void
    {
        $preview = $this->import->preview($state, self::PREVIEW);
        cache_users(array_column($preview, 'user'));
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('What will change', 'fluko-rewards-for-woocommerce'); ?></h2>
            <table class="fluko-table">
                <thead>
                    <tr>
                        <th scope="col"><?php esc_html_e('Email', 'fluko-rewards-for-woocommerce'); ?></th>
                        <th scope="col"><?php esc_html_e('Now', 'fluko-rewards-for-woocommerce'); ?></th>
                        <th scope="col"><?php esc_html_e('Amount', 'fluko-rewards-for-woocommerce'); ?></th>
                        <th scope="col"><?php esc_html_e('Balance after', 'fluko-rewards-for-woocommerce'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($preview as $row) : ?>
                        <?php $user = get_userdata($row['user']); ?>
                        <tr>
                            <td data-label="<?php esc_attr_e('Email', 'fluko-rewards-for-woocommerce'); ?>"><a href="<?php echo esc_url(AccountsTab::url(['customer' => $row['user']])); ?>"><?php echo esc_html($user instanceof \WP_User ? $user->user_email : '#' . $row['user']); ?></a></td>
                            <td data-label="<?php esc_attr_e('Now', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(SpendOffer::format($row['now'])); ?></td>
                            <td data-label="<?php esc_attr_e('Amount', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(($row['change'] > 0 ? '+' : '') . SpendOffer::format($row['change'])); ?></td>
                            <td data-label="<?php esc_attr_e('Balance after', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(SpendOffer::format($row['now'] + $row['change'])); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php self::renderMore($state['total'] - count($preview)); ?>
        </section>
        <?php
    }

    /**
     * @param State $state
     */
    private static function renderProblems(array $state): void
    {
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Lines left out', 'fluko-rewards-for-woocommerce'); ?></h2>
            <table class="fluko-table">
                <thead>
                    <tr>
                        <th scope="col"><?php esc_html_e('Line', 'fluko-rewards-for-woocommerce'); ?></th>
                        <th scope="col"><?php esc_html_e('Email', 'fluko-rewards-for-woocommerce'); ?></th>
                        <th scope="col"><?php esc_html_e('Why', 'fluko-rewards-for-woocommerce'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($state['problems'] as $row) : ?>
                        <tr>
                            <td data-label="<?php esc_attr_e('Line', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html((string) $row['line']); ?></td>
                            <td data-label="<?php esc_attr_e('Email', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html($row['email']); ?></td>
                            <td data-label="<?php esc_attr_e('Why', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html(self::why($row['why'])); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php self::renderMore($state['skipped'] - count($state['problems'])); ?>
        </section>
        <?php
    }

    private static function renderMore(int $more): void
    {
        if ($more > 0) {
            /* translators: %s: number of lines. */
            printf('<p class="fluko-admin__hint">%s</p>', esc_html(sprintf(_n('And %s more line.', 'And %s more lines.', $more, 'fluko-rewards-for-woocommerce'), number_format_i18n($more))));
        }
    }

    /**
     * @param State $state
     */
    private static function renderProgress(array $state): void
    {
        $done = number_format_i18n($state['done']);

        if ($state['state'] === Import::RUNNING) {
            printf(
                '<div class="fluko-admin__message fluko-admin__message--warning" role="status"><p>%s <a href="%s">%s</a></p></div>',
                /* translators: 1: number of changed balances, 2: number of all. */
                esc_html(sprintf(__('%1$s of %2$s balances are changed, the rest goes on in the background. You can leave this page.', 'fluko-rewards-for-woocommerce'), $done, number_format_i18n($state['total']))),
                esc_url(AccountsTab::url(['file' => 1])),
                esc_html__('Refresh', 'fluko-rewards-for-woocommerce'),
            );

            return;
        }

        /* translators: %s: number of changed balances. */
        $text = sprintf(_n('The file is applied, %s balance is changed.', 'The file is applied, %s balances are changed.', $state['done'], 'fluko-rewards-for-woocommerce'), $done);

        if ($state['late'] > 0) {
            /* translators: %s: number of lines. */
            $text .= ' ' . sprintf(_n('%s line was not applied, the account had changed after the check. Load the same file again to see it.', '%s lines were not applied, the accounts had changed after the check. Load the same file again to see them.', $state['late'], 'fluko-rewards-for-woocommerce'), number_format_i18n($state['late']));
        }

        printf(
            '<div class="fluko-admin__message fluko-admin__message--%s" role="status"><p>%s</p></div>',
            $state['late'] > 0 ? 'warning' : 'success',
            esc_html($text),
        );
    }
}
