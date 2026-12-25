<?php

declare(strict_types=1);

namespace Fluko\Rewards\Api;

use Fluko\Rewards\Kernel\Log\DebugMode;
use Fluko\Rewards\Kernel\Log\Logger;
use Fluko\Rewards\Kernel\PluginInfo;
use Fluko\Rewards\Kernel\RunsInSafeMode;
use Fluko\Rewards\Kernel\SafeMode;

defined('ABSPATH') || exit;

/**
 * Example REST route: GET /wp-json/fluko-rewards/v1/status for administrators.
 */
final class StatusController implements RunsInSafeMode
{
    public const NAMESPACE = 'fluko-rewards/v1';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly SafeMode $safeMode,
        private readonly DebugMode $debugMode,
        private readonly Logger $logger,
    ) {}

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::NAMESPACE, '/status', [
            'methods' => \WP_REST_Server::READABLE,
            'callback' => [$this, 'status'],
            'permission_callback' => fn(): bool => current_user_can($this->info->capability),
        ]);
    }

    public function status(): \WP_REST_Response|\WP_Error
    {
        try {
            return new \WP_REST_Response([
                'version' => $this->info->version,
                'safe_mode' => $this->safeMode->active(),
                'debug' => $this->debugMode->enabled(),
            ]);
        } catch (\Throwable $error) {
            $this->logger->error('Status request failed.', ['hook' => 'rest:status', 'exception' => $error]);

            return new \WP_Error('fluko_rewards_status_failed', __('The status could not be read.', 'fluko-rewards-for-woocommerce'), ['status' => 500]);
        }
    }
}
