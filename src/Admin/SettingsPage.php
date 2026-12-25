<?php

declare(strict_types=1);

namespace Fluko\Rewards\Admin;

use Fluko\Rewards\Infrastructure\Currency;
use Fluko\Rewards\Kernel\Admin\AdminUi;
use Fluko\Rewards\Kernel\Admin\Diagnostics;
use Fluko\Rewards\Kernel\PluginInfo;
use Fluko\Rewards\Kernel\RunsInSafeMode;
use Fluko\Rewards\Kernel\SafeMode;

defined('ABSPATH') || exit;

/**
 * The screen of the plugin with its tabs: settings, accounts, diagnostics.
 *
 * Every translated string is produced on or after init: calling translation
 * functions earlier triggers the _load_textdomain_just_in_time notice.
 */
final class SettingsPage implements RunsInSafeMode
{
    public const SLUG = 'fluko-rewards';

    private const OPTION_GROUP = 'fluko_rewards_settings';

    /** The purchase the hints count with. */
    private const EXAMPLE = 500;

    private string $hook = '';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly AdminUi $adminUi,
        private readonly SafeMode $safeMode,
        private readonly Diagnostics $diagnostics,
        private readonly AccountsTab $accounts,
        private readonly CardsTab $cards,
    ) {}

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPage']);
        add_action('admin_init', [$this, 'registerSettings']);
        // options.php asks for manage_options by default, a shop manager saves
        // the settings with the right of the screen instead.
        add_filter('option_page_capability_' . self::OPTION_GROUP, fn(): string => $this->info->capability);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_filter('plugin_action_links_' . plugin_basename($this->info->file), [$this, 'addActionLink']);
    }

    public function addPage(): void
    {
        $hook = add_submenu_page(
            'woocommerce',
            'Fluko Rewards for WooCommerce',
            // Always "Fluko <Function>", as with the other Fluko plugins.
            'Fluko Rewards',
            $this->info->capability,
            self::SLUG,
            [$this, 'render'],
        );

        if (is_string($hook)) {
            $this->hook = $hook;
        }
    }

    /**
     * @param array<string, string> $links
     *
     * @return array<string, string>
     */
    public function addActionLink(array $links): array
    {
        $settings = sprintf('<a href="%s">%s</a>', esc_url($this->info->settingsUrl()), esc_html__('Settings', 'fluko-rewards-for-woocommerce'));

        return ['settings' => $settings] + $links;
    }

    public function registerSettings(): void
    {
        register_setting(
            self::OPTION_GROUP,
            Settings::OPTION,
            [
                'type' => 'array',
                'sanitize_callback' => [Settings::class, 'sanitize'],
                'default' => Settings::defaults(),
            ],
        );
    }

    /**
     * Assets load on this screen only. A plugin that enqueues globally slows
     * down every other admin page for no reason.
     */
    public function enqueueAssets(string $hook): void
    {
        if ($this->hook === '' || $hook !== $this->hook) {
            return;
        }

        $this->adminUi->enqueue();
        $asset = $this->asset('admin');

        wp_enqueue_style(
            'fluko-rewards-admin',
            $this->info->url() . 'assets/dist/admin.css',
            [AdminUi::HANDLE],
            $asset['version'],
        );
        wp_enqueue_script(
            'fluko-rewards-admin',
            $this->info->url() . 'assets/dist/admin.js',
            $asset['dependencies'],
            $asset['version'],
            ['in_footer' => true, 'strategy' => 'defer'],
        );
    }

    public function render(): void
    {
        if (! current_user_can($this->info->capability)) {
            wp_die(esc_html__('You are not allowed to open this page.', 'fluko-rewards-for-woocommerce'));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, picks the tab.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'general';
        $tabs = [
            'general' => __('Settings', 'fluko-rewards-for-woocommerce'),
            AccountsTab::TAB => __('Accounts', 'fluko-rewards-for-woocommerce'),
            CardsTab::TAB => __('Gift cards', 'fluko-rewards-for-woocommerce'),
            'diagnostics' => __('Diagnostics', 'fluko-rewards-for-woocommerce'),
        ];

        if (! $this->cards->needed()) {
            unset($tabs[CardsTab::TAB]);
        }

        $tab = isset($tabs[$tab]) ? $tab : 'general';
        ?>
        <div class="wrap fluko-admin fluko-rewards">
            <header class="fluko-admin__hero">
                <div class="fluko-admin__hero-text">
                    <span class="fluko-admin__brand">Fluko</span>
                    <h1 class="fluko-admin__title"><?php esc_html_e('Rewards', 'fluko-rewards-for-woocommerce'); ?></h1>
                    <p class="fluko-admin__lead"><?php esc_html_e('Bonuses for purchases that pay for the next order', 'fluko-rewards-for-woocommerce'); ?></p>
                </div>
                <div class="fluko-admin__hero-side">
                    <?php if ($this->safeMode->active()) : ?>
                        <span class="fluko-status fluko-status--warning"><?php esc_html_e('Safe mode', 'fluko-rewards-for-woocommerce'); ?></span>
                    <?php elseif (Settings::all()['enabled']) : ?>
                        <span class="fluko-status fluko-status--ok"><?php esc_html_e('Turned on', 'fluko-rewards-for-woocommerce'); ?></span>
                    <?php else : ?>
                        <span class="fluko-status"><?php esc_html_e('Turned off', 'fluko-rewards-for-woocommerce'); ?></span>
                    <?php endif; ?>
                </div>
            </header>
            <hr class="wp-header-end">

            <nav class="fluko-admin__tabs" aria-label="<?php esc_attr_e('Plugin sections', 'fluko-rewards-for-woocommerce'); ?>">
                <?php foreach ($tabs as $id => $label) : ?>
                    <a href="<?php echo esc_url($this->info->settingsUrl($id === 'general' ? '' : $id)); ?>"
                        <?php echo $id === $tab ? 'aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>

            <?php if ($tab === 'diagnostics') : ?>
                <?php $this->renderSaved('updated'); ?>
                <?php $this->diagnostics->render(); ?>
            <?php elseif ($tab === AccountsTab::TAB) : ?>
                <?php $this->accounts->render(); ?>
            <?php elseif ($tab === CardsTab::TAB) : ?>
                <?php $this->cards->render(); ?>
            <?php else : ?>
                <?php $this->renderSaved('settings-updated'); ?>
                <?php $this->renderSettings(); ?>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Forms come back with a flag: options.php with settings-updated, the
     * diagnostics ones with updated.
     */
    private function renderSaved(string $flag): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only flag set by the redirect.
        if (! isset($_GET[$flag])) {
            return;
        }

        printf(
            '<div class="fluko-admin__message fluko-admin__message--success" role="status"><p>%s</p></div>',
            esc_html__('Saved.', 'fluko-rewards-for-woocommerce'),
        );
    }

    private function renderSettings(): void
    {
        $days = __('days', 'fluko-rewards-for-woocommerce');
        ?>
        <form action="options.php" method="post" class="fluko-rewards__settings" data-fluko-rewards-settings>
            <?php settings_fields(self::OPTION_GROUP); ?>
            <div class="fluko-rewards__cards">
                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('General', 'fluko-rewards-for-woocommerce'); ?></h2>
                    <?php $this->toggle('enabled', __('Bonuses are on', 'fluko-rewards-for-woocommerce'), __('Customers get them for purchases and pay with them.', 'fluko-rewards-for-woocommerce')); ?>
                    <div class="fluko-admin__field fluko-rewards__name">
                        <label class="fluko-label" for="fluko-rewards-name"><?php esc_html_e('Name', 'fluko-rewards-for-woocommerce'); ?></label>
                        <input class="fluko-field" type="text" id="fluko-rewards-name" name="<?php echo esc_attr(Settings::OPTION . '[name]'); ?>" value="<?php echo esc_attr((string) Settings::all()['name']); ?>"
                            maxlength="<?php echo esc_attr((string) Settings::NAME_LENGTH); ?>" placeholder="<?php esc_attr_e('Bonuses', 'fluko-rewards-for-woocommerce'); ?>" aria-describedby="fluko-rewards-name-hint">
                        <p class="fluko-admin__field-hint" id="fluko-rewards-name-hint"><?php esc_html_e('What customers see: Points, Cashback, Coins.', 'fluko-rewards-for-woocommerce'); ?></p>
                    </div>
                </section>

                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('For a purchase', 'fluko-rewards-for-woocommerce'); ?></h2>
                    <?php
                    /* translators: %s: number of bonuses. */
                    $this->number('percent', __('Percent of the price paid', 'fluko-rewards-for-woocommerce'), '%', 100, 'any', __('A jacket for 500 brings %s. Delivery and discounts do not count. A product or a category can have its own rule.', 'fluko-rewards-for-woocommerce'));
        $this->number('delay', __('Wait after the order is completed', 'fluko-rewards-for-woocommerce'), $days, 365, '1', __('Covers the time for returns, for example 14. With 0 the bonuses come at once.', 'fluko-rewards-for-woocommerce'));
        ?>
                </section>

                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('Paying with bonuses', 'fluko-rewards-for-woocommerce'); ?></h2>
                    <?php
        /* translators: %s: number of bonuses. */
        $this->number('limit', __('Most of an order to pay with bonuses', 'fluko-rewards-for-woocommerce'), '%', 100, 'any', __('An order for 500 takes up to %s. Delivery is always paid with money.', 'fluko-rewards-for-woocommerce'));
        ?>
                    <p class="fluko-admin__hint">
                        <?php
            /* translators: %s: currency code, for example EUR. */
            printf(esc_html__('One bonus is worth 1 %s. Orders in other currencies neither bring nor take bonuses.', 'fluko-rewards-for-woocommerce'), esc_html(Currency::main()));
        ?>
                    </p>
                </section>

                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('Expiry', 'fluko-rewards-for-woocommerce'); ?></h2>
                    <?php
                    $this->number('expiry', __('Bonuses can be used for', 'fluko-rewards-for-woocommerce'), $days, 3650, '1', __('With 0 they do not expire. A change counts for new bonuses only.', 'fluko-rewards-for-woocommerce'));
        $this->number('remind', __('Remind the customer before the end', 'fluko-rewards-for-woocommerce'), $days, 365, '1', __('Never earlier than in the middle of the term. 0 sends no reminder.', 'fluko-rewards-for-woocommerce'));
        ?>
                    <p class="fluko-admin__hint">
                        <?php esc_html_e('The texts of the emails are in the WooCommerce settings.', 'fluko-rewards-for-woocommerce'); ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=wc-settings&tab=email')); ?>"><?php esc_html_e('Open the emails', 'fluko-rewards-for-woocommerce'); ?></a>
                    </p>
                </section>

                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('Without a purchase', 'fluko-rewards-for-woocommerce'); ?></h2>
                    <?php
        $this->number('register', __('For a new account', 'fluko-rewards-for-woocommerce'), '', Settings::MAX_AMOUNT, 'any', __('Once, when customers register themselves. 0 turns it off.', 'fluko-rewards-for-woocommerce'));
        $this->number('review', __('For a review', 'fluko-rewards-for-woocommerce'), '', Settings::MAX_AMOUNT, 'any', __('Once per bought product, whatever the rating. Visitors see a note that the review was rewarded, the law asks for it in many countries. 0 turns it off.', 'fluko-rewards-for-woocommerce'));
        ?>
                </section>

                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('Gift cards', 'fluko-rewards-for-woocommerce'); ?></h2>
                    <?php $this->toggle('cards', __('Sell gift cards and accept them as payment', 'fluko-rewards-for-woocommerce'), __('When this is off, cards already sold cannot be used.', 'fluko-rewards-for-woocommerce')); ?>
                    <p class="fluko-admin__hint"><?php esc_html_e('To sell a card, add a product and tick "Gift card" next to its type. The price is what the card holds. The recipient gets a code by email once the order is paid.', 'fluko-rewards-for-woocommerce'); ?></p>
                    <details class="fluko-rewards__more">
                        <summary><?php esc_html_e('Tax: ask your accountant before you turn this on', 'fluko-rewards-for-woocommerce'); ?></summary>
                        <p class="fluko-admin__hint"><?php esc_html_e('A card is sold without tax, and the order paid with it is taxed in full. This suits cards for products with different tax rates or for buyers in different countries. If everything you sell has one rate and stays in one country, the EU rules want the tax when the card is sold, and the plugin does not do that.', 'fluko-rewards-for-woocommerce'); ?></p>
                    </details>
                </section>

                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('Data', 'fluko-rewards-for-woocommerce'); ?></h2>
                    <?php $this->toggle('delete_data', __('Delete everything together with the plugin', 'fluko-rewards-for-woocommerce'), __('Accounts, gift cards, rules, settings and logs. While this is off, nothing your customers have earned is lost by mistake.', 'fluko-rewards-for-woocommerce')); ?>
                </section>
            </div>

            <div class="fluko-admin__savebar" data-fluko-state="clean">
                <span class="fluko-status fluko-status--ok" data-fluko-dirty role="status"
                    data-clean="<?php esc_attr_e('All changes saved', 'fluko-rewards-for-woocommerce'); ?>"
                    data-many="<?php /* translators: %d: number of changed fields. */ esc_attr_e('Unsaved changes: %d', 'fluko-rewards-for-woocommerce'); ?>"><?php esc_html_e('All changes saved', 'fluko-rewards-for-woocommerce'); ?></span>
                <button type="submit" class="fluko-btn fluko-btn--accent"><?php esc_html_e('Save changes', 'fluko-rewards-for-woocommerce'); ?></button>
            </div>
        </form>
        <?php
    }

    private function toggle(string $key, string $label, string $hint): void
    {
        ?>
        <label class="fluko-switch">
            <input type="checkbox" id="<?php echo esc_attr('fluko-rewards-' . $key); ?>" name="<?php echo esc_attr(Settings::OPTION . '[' . $key . ']'); ?>" value="1" <?php checked(Settings::all()[$key]); ?>>
            <span class="fluko-switch__text">
                <strong><?php echo esc_html($label); ?></strong>
                <small><?php echo esc_html($hint); ?></small>
            </span>
        </label>
        <?php
    }

    /**
     * A line with the number on the right. "%s" in the hint is the result for
     * a purchase of 500, the script keeps it up to date while the shop types.
     */
    private function number(string $key, string $label, string $unit, int $max, string $step, string $hint): void
    {
        $id = 'fluko-rewards-' . $key;
        $value = Settings::all()[$key];
        $example = sprintf('<output for="%s" data-fluko-rewards-example>%s</output>', esc_attr($id), esc_html((string) round(self::EXAMPLE * (float) $value / 100, 2)));
        ?>
        <div class="fluko-rewards__line">
            <label class="fluko-label" for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
            <div class="fluko-unit">
                <input class="fluko-field" type="number" min="0" max="<?php echo esc_attr((string) $max); ?>" step="<?php echo esc_attr($step); ?>" required
                    id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr(Settings::OPTION . '[' . $key . ']'); ?>"
                    value="<?php echo esc_attr((string) $value); ?>" aria-describedby="<?php echo esc_attr($id . '-hint'); ?>">
                <span><?php echo esc_html($unit); ?></span>
            </div>
            <p class="fluko-admin__field-hint" id="<?php echo esc_attr($id . '-hint'); ?>"><?php echo wp_kses(str_replace('%s', $example, esc_html($hint)), ['output' => ['for' => true, 'data-fluko-rewards-example' => true]]); ?></p>
        </div>
        <?php
    }

    /**
     * Version and dependencies written by the build next to each bundle.
     *
     * @return array{dependencies: list<non-empty-string>, version: string}
     */
    private function asset(string $name): array
    {
        $file = $this->info->dir() . 'assets/dist/' . $name . '.asset.php';
        $asset = is_readable($file) ? require $file : [];

        return [
            'dependencies' => is_array($asset) && isset($asset['dependencies']) ? array_values(array_filter((array) $asset['dependencies'], static fn($handle): bool => is_string($handle) && $handle !== '')) : [],
            'version' => is_array($asset) && isset($asset['version']) ? (string) $asset['version'] : $this->info->version,
        ];
    }
}
