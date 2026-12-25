<?php

declare(strict_types=1);

namespace Fluko\Rewards\Frontend;

use Fluko\Rewards\Domain\CardCode;
use Fluko\Rewards\Infrastructure\Cards\Cards;
use Fluko\Rewards\Infrastructure\Orders\Money;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Shows the buyer the gift cards of an order. A card for somebody else is a
 * present: neither its code nor what is left on it is shown.
 */
final class BoughtCards implements Module
{
    public function __construct(
        private readonly Hooks $hooks,
        private readonly TemplateLoader $templates,
        private readonly Cards $cards,
    ) {}

    public function register(): void
    {
        $this->hooks->action('woocommerce_order_details_after_order_table', $this->show(...));
    }

    private function show(mixed $order): void
    {
        $cards = $order instanceof \WC_Order ? $this->cards->bought($order->get_id()) : [];

        if ($cards === [] || $order->has_status(['cancelled', 'refunded', 'failed'])) {
            return;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the template escapes its values.
        echo $this->templates->render('bought-cards', ['cards' => array_map(static function (array $card) use ($order): array {
            $own = strcasecmp($card['recipient'], $order->get_billing_email()) === 0;

            return [
                'code' => $own ? CardCode::show($card['code']) : CardCode::mask($card['code']),
                'own' => $own,
                'to' => $card['recipient'],
                'left' => $own ? Money::text(max(0, $card['balance']), $card['currency']) : '',
            ];
        }, $cards)]);
    }
}
