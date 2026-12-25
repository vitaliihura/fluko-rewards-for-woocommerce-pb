<?php

declare(strict_types=1);

namespace Fluko\Rewards\Admin;

use Fluko\Rewards\Infrastructure\Cart\SpendOffer;
use Fluko\Rewards\Infrastructure\Ledger\Expiry;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;
use Fluko\Rewards\Infrastructure\Orders\Statement;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;
use Fluko\Rewards\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * The balance on the user screens of WordPress: a column in the list and a
 * line in the profile. Both lead to the account, where the shop changes it.
 */
final class UserScreens implements Module
{
    private const COLUMN = 'fluko_rewards';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly Hooks $hooks,
        private readonly Ledger $ledger,
        private readonly Expiry $expiry,
    ) {}

    public function register(): void
    {
        $this->hooks->filter('manage_users_columns', $this->addColumn(...));
        $this->hooks->filter('manage_users_custom_column', $this->column(...), 10, 3);
        $this->hooks->action('show_user_profile', $this->profile(...));
        $this->hooks->action('edit_user_profile', $this->profile(...));
    }

    /**
     * Customers with access to their own profile read the balance in the shop.
     */
    private function visible(): bool
    {
        return Settings::all()['enabled'] && current_user_can($this->info->capability);
    }

    private function addColumn(mixed $columns): mixed
    {
        return is_array($columns) && $this->visible() ? $columns + [self::COLUMN => esc_html(Settings::name())] : $columns;
    }

    private function column(mixed $output, mixed $column, mixed $userId): mixed
    {
        if ($column !== self::COLUMN || ! is_numeric($userId) || ! $this->visible()) {
            return $output;
        }

        return sprintf(
            '<a href="%s">%s</a>',
            esc_url(AccountsTab::url(['customer' => (int) $userId])),
            esc_html(SpendOffer::format($this->ledger->balance((int) $userId))),
        );
    }

    private function profile(mixed $user): void
    {
        if (! $user instanceof \WP_User || ! $this->visible()) {
            return;
        }

        $next = $this->expiry->upcoming($user->ID)[0] ?? null;
        ?>
        <h2><?php echo esc_html(Settings::name()); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Balance', 'fluko-rewards-for-woocommerce'); ?></th>
                <td>
                    <p><strong><?php echo esc_html(SpendOffer::format($this->ledger->balance($user->ID))); ?></strong></p>
                    <?php if ($next !== null) : ?>
                        <p class="description"><?php echo esc_html(sprintf(/* translators: 1: number, 2: date. */ __('Expires: %1$s after %2$s', 'fluko-rewards-for-woocommerce'), SpendOffer::format($next['amount']), Statement::lastDay($next['time']))); ?></p>
                    <?php endif; ?>
                    <p><a href="<?php echo esc_url(AccountsTab::url(['customer' => $user->ID])); ?>"><?php esc_html_e('See the history or change the balance', 'fluko-rewards-for-woocommerce'); ?></a></p>
                </td>
            </tr>
        </table>
        <?php
    }
}
