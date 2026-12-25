<?php

declare(strict_types=1);

namespace Fluko\Rewards\Frontend;

use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;
use Fluko\Rewards\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * Templates the theme has replaced. WooCommerce checks only its own ones, so
 * an old copy of ours is listed on the same page: WooCommerce > Status.
 */
final class TemplateCopies implements Module
{
    public function __construct(
        private readonly Hooks $hooks,
        private readonly PluginInfo $info,
        private readonly TemplateLoader $templates,
    ) {}

    public function register(): void
    {
        $this->hooks->action('woocommerce_system_status_report', $this->report(...));
    }

    /**
     * @return list<array{file: string, version: string, current: string, old: bool}>
     */
    public function all(): array
    {
        $copies = [];

        foreach (['*.php', 'emails/*.php', 'emails/plain/*.php'] as $pattern) {
            foreach (glob($this->info->dir() . 'templates/' . $pattern) ?: [] as $own) {
                $name = substr($own, strlen($this->info->dir() . 'templates/'));
                $used = str_starts_with($name, 'emails/')
                    ? wc_locate_template($name, '', $this->info->dir() . 'templates/')
                    : $this->templates->locate(basename($name, '.php'));

                if ($used === '' || realpath($used) === realpath($own)) {
                    continue;
                }

                $version = self::version($used);
                $current = self::version($own);
                $copies[] = [
                    'file' => str_replace(wp_normalize_path(WP_CONTENT_DIR) . '/', '', wp_normalize_path($used)),
                    'version' => $version,
                    'current' => $current,
                    'old' => $version === '' || version_compare($version, $current, '<'),
                ];
            }
        }

        return $copies;
    }

    private function report(): void
    {
        $copies = $this->all();

        if ($copies === []) {
            return;
        }
        ?>
        <table class="wc_status_table widefat" cellspacing="0">
            <thead>
                <tr>
                    <th colspan="3" data-export-label="<?php echo esc_attr($this->info->name); ?> templates">
                        <?php /* translators: %s: plugin name. */ ?>
                        <h2><?php echo esc_html(sprintf(__('%s: templates from the theme', 'fluko-rewards-for-woocommerce'), $this->info->name)); ?></h2>
                    </th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($copies as $copy) : ?>
                    <tr>
                        <td data-export-label="<?php echo esc_attr($copy['file']); ?>"><?php echo esc_html($copy['file']); ?></td>
                        <td class="help">&nbsp;</td>
                        <td>
                            <?php if ($copy['old']) : ?>
                                <mark class="error"><span class="dashicons dashicons-warning"></span>
                                    <?php
                                    echo esc_html(sprintf(
                                        /* translators: 1: version of the copy, 2: version of the plugin template. */
                                        __('Version %1$s is out of date, the plugin has %2$s. Copy the template again and repeat your changes.', 'fluko-rewards-for-woocommerce'),
                                        $copy['version'] === '' ? '-' : $copy['version'],
                                        $copy['current'],
                                    ));
                                ?>
                                </mark>
                            <?php else : ?>
                                <mark class="yes"><span class="dashicons dashicons-yes"></span> <?php echo esc_html($copy['version']); ?></mark>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    private static function version(string $file): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the head of a local file.
        $head = (string) file_get_contents($file, false, null, 0, 8 * KB_IN_BYTES);

        return preg_match('/@version\s+(\S+)/', $head, $found) === 1 ? $found[1] : '';
    }
}
