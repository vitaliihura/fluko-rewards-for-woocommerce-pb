<?php

/**
 * Removes plugin data when the plugin is deleted, but only if the owner asked
 * for it in the settings. Deleting a plugin to reinstall it must not wipe
 * its configuration.
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

(static function (): void {
    $options = [
        'fluko_rewards_options',
        'fluko_rewards_schema_version',
        'fluko_rewards_safe_mode',
        'fluko_rewards_rewrite',
        'fluko_rewards_debug_until',
        'fluko_rewards_recent_errors',
        'fluko_rewards_digest',
        'fluko_rewards_digest_sent',
        'fluko_rewards_boot_failure',
        'fluko_rewards_audit',
        'fluko_rewards_import',
        'woocommerce_fluko_rewards_credited_settings',
        'woocommerce_fluko_rewards_expiring_settings',
        'woocommerce_fluko_rewards_card_settings',
    ];

    $cleanSite = static function () use ($options): void {
        $settings = get_option('fluko_rewards_options', []);

        if (! is_array($settings) || empty($settings['delete_data'])) {
            return;
        }

        foreach ($options as $option) {
            delete_option($option);
        }

        delete_metadata('post', 0, '_fluko_rewards_rule', '', true);
        delete_metadata('post', 0, '_fluko_rewards_card', '', true);
        delete_metadata('comment', 0, '_fluko_rewards_rewarded', '', true);
        delete_metadata('term', 0, 'fluko_rewards_rule', '', true);
        delete_transient('fluko_rewards_failures');
        delete_transient('fluko_rewards_migration_failed');
        wp_clear_scheduled_hook('fluko_rewards_daily');

        // The tasks need WooCommerce, which may be off or gone by now. Then
        // they find nobody to run them.
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], 'fluko-rewards');
        }

        global $wpdb;

        // Only the marks for the calculation. What was bought and how it was
        // paid stays with the orders, they are documents of the shop.
        foreach (['_fluko_rewards_earn', '_fluko_rewards_spend'] as $key) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- the owner asked to delete the data.
            $wpdb->delete($wpdb->prefix . 'woocommerce_order_itemmeta', ['meta_key' => $key]);
        }

        foreach (['accounts', 'journal', 'cards', 'card_journal'] as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the owner asked to delete the data.
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'fluko_rewards_' . $table));
        }

        // The plugin is not loaded here, so a moved log directory set through
        // the fluko_rewards_log_directory filter is not seen.
        $uploads = wp_upload_dir(null, false);
        $directory = $uploads['basedir'] . '/fluko-logs';
        $found = glob($directory . '/*.log');

        foreach ($found === false ? [] : $found as $file) {
            if (preg_match('/^fluko-rewards-for-woocommerce(?:\.\d+)?-\d{4}-\d{2}-\d{2}-[a-f0-9]{16}\.log$/', basename($file)) === 1) {
                wp_delete_file($file);
            }
        }

        // The directory itself stays: other Fluko plugins may log there, and
        // removing it needs rmdir, which the catalogue checks reject.
    };

    if (! is_multisite()) {
        $cleanSite();
    } else {
        // Options and uploads are per site, so each site is cleaned separately.
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
            switch_to_blog((int) $siteId);
            $cleanSite();
            restore_current_blog();
        }
    }

    delete_metadata('user', 0, 'fluko_rewards_errors_dismissed', '', true);
})();
