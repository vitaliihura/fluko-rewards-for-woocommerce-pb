<?php

declare(strict_types=1);

namespace Fluko\Rewards\Frontend;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;
use Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Infrastructure\Cards\CardPayment;
use Fluko\Rewards\Infrastructure\Cart\EarnOffer;
use Fluko\Rewards\Infrastructure\Cart\SpendOffer;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;
use Fluko\Rewards\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * The bonus field, the gift cards and the bonuses of the order in the Cart and Checkout
 * blocks. The data travels with the cart of the Store API.
 */
final class BlockSpendField implements Module, IntegrationInterface
{
    public const SPACE = 'fluko-rewards';

    private const HANDLE = 'fluko-rewards-blocks';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly Hooks $hooks,
        private readonly SpendOffer $offer,
        private readonly EarnOffer $earn,
        private readonly CardPayment $cards,
    ) {}

    public function register(): void
    {
        if (did_action('woocommerce_blocks_loaded') > 0) {
            $this->extendCart();
        } else {
            $this->hooks->action('woocommerce_blocks_loaded', $this->extendCart(...));
        }

        foreach (['cart', 'checkout'] as $block) {
            $this->hooks->action(
                'woocommerce_blocks_' . $block . '_block_registration',
                fn(IntegrationRegistry $registry) => $registry->register($this),
            );
        }
    }

    public function get_name(): string
    {
        return self::SPACE;
    }

    public function initialize(): void
    {
        $file = $this->info->dir() . 'assets/dist/blocks.asset.php';
        $asset = is_readable($file) ? require $file : [];
        $asset = is_array($asset) ? $asset : [];

        wp_register_script(
            self::HANDLE,
            $this->info->url() . 'assets/dist/blocks.js',
            is_array($asset['dependencies'] ?? null) ? $asset['dependencies'] : [],
            is_string($asset['version'] ?? null) ? $asset['version'] : $this->info->version,
            ['in_footer' => true],
        );
        wp_set_script_translations(self::HANDLE, 'fluko-rewards-for-woocommerce', $this->info->dir() . 'languages');
    }

    /**
     * @return list<string>
     */
    public function get_script_handles(): array
    {
        return Settings::all()['enabled'] ? [self::HANDLE] : [];
    }

    /**
     * @return list<string>
     */
    public function get_editor_script_handles(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function get_script_data(): array
    {
        return ['name' => Settings::name(), 'earnLabel' => EarnInfo::orderLabel(), 'hint' => EarnInfo::hint()];
    }

    private function earned(): string
    {
        $earn = $this->earn->forCart();

        return $earn > 0 ? SpendOffer::format($earn) : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function cardData(): array
    {
        $data = $this->cards->data();

        return ['cards_open' => $data !== null, 'cards' => $data['cards'] ?? [], 'cards_message' => $data === null ? '' : $this->cards->message()];
    }

    private function extendCart(): void
    {
        woocommerce_store_api_register_endpoint_data([
            'endpoint' => CartSchema::IDENTIFIER,
            'namespace' => self::SPACE,
            'data_callback' => fn(): array => ($this->offer->data() ?? ['balance' => '', 'allowed' => '', 'max' => '', 'used' => ''])
                + ['earn' => $this->earned(), 'message' => $this->offer->message()] + $this->cardData(),
            'schema_callback' => static fn(): array => array_map(
                static fn(string|array $field): array => (is_array($field) ? $field : ['description' => $field]) + [
                    'type' => 'string',
                    'context' => ['view', 'edit'],
                    'readonly' => true,
                ],
                [
                    'balance' => 'Bonuses on the account, empty when there is nothing to offer.',
                    'allowed' => 'The most bonuses this cart can take.',
                    'max' => 'The same sum without thousand separators.',
                    'used' => 'Bonuses spent in this cart.',
                    'earn' => 'Bonuses the order will bring, empty when none.',
                    'message' => 'The answer to the last change.',
                    'cards_open' => ['description' => 'Whether a gift card can pay for something here.', 'type' => 'boolean'],
                    'cards' => [
                        'description' => 'Gift cards that pay for this cart.',
                        'type' => 'array',
                        'items' => ['type' => 'object', 'properties' => [
                            'id' => ['type' => 'integer'],
                            'label' => ['type' => 'string'],
                            'amount' => ['type' => 'string'],
                            'left' => ['type' => 'string'],
                        ]],
                    ],
                    'cards_message' => 'The answer to the last change of the cards.',
                ],
            ),
            'schema_type' => ARRAY_A,
        ]);
        woocommerce_store_api_register_update_callback([
            'namespace' => self::SPACE,
            'callback' => function (mixed $data): void {
                $value = static fn(string $key): ?string => is_array($data) && is_scalar($data[$key] ?? null) ? sanitize_text_field((string) $data[$key]) : null;

                if ($value('card') !== null) {
                    $this->cards->add($value('card'));
                } elseif ($value('drop') !== null) {
                    $this->cards->remove((int) $value('drop'));
                } else {
                    $this->offer->apply($value('amount') ?? '');
                }
            },
        ]);
    }
}
