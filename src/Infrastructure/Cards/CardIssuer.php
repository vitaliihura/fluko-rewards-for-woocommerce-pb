<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Cards;

use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Domain\RefundShare;
use Fluko\Rewards\Extension\PublicHooks;
use Fluko\Rewards\Infrastructure\Ledger\LedgerBusy;
use Fluko\Rewards\Infrastructure\Mail\Mailer;
use Fluko\Rewards\Infrastructure\Orders\Refunds;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Creates the cards of a paid order and takes them back when the money goes
 * back. Like with bonuses, it always works out what the cards should hold
 * and writes the difference, so repeated events change nothing.
 */
final class CardIssuer implements Module
{
    public const DUE_ACTION = 'fluko_rewards_cards_due';

    private const LOST = ['cancelled', 'refunded', 'failed'];
    private const UNPAID = ['auto-draft', 'checkout-draft', 'pending', 'on-hold', 'trash', ...self::LOST];

    public function __construct(
        private readonly Hooks $hooks,
        private readonly Cards $cards,
    ) {}

    public function register(): void
    {
        $this->hooks->action('woocommerce_order_status_changed', $this->sync(...));
        $this->hooks->action('woocommerce_order_refunded', $this->sync(...));
        $this->hooks->action('woocommerce_refund_deleted', fn(int $refundId, int $orderId) => $this->sync($orderId), 10, 2);
        $this->hooks->action(self::DUE_ACTION, $this->sync(...));
    }

    public function sync(int $orderId): void
    {
        $order = wc_get_order($orderId);

        if (! $order instanceof \WC_Order) {
            return;
        }

        // Cash on delivery goes to "processing" without a payment date, and
        // a card must not be spent before it is paid.
        $paid = $order->get_date_paid() !== null && ! in_array($order->get_status(), self::UNPAID, true);
        $lost = in_array($order->get_status(), self::LOST, true);

        if (! $paid && ! $lost) {
            return;
        }

        try {
            foreach ($order->get_items() as $item) {
                if ($item instanceof \WC_Order_Item_Product && CardProduct::isLine($item, $order)) {
                    if ($paid) {
                        $this->create($order, $item);
                    }

                    $this->correct($order, $item, $lost);
                }
            }
        } catch (LedgerBusy) {
            as_schedule_single_action(time() + MINUTE_IN_SECONDS, self::DUE_ACTION, [$orderId], 'fluko-rewards');
        }
    }

    /**
     * A card holds what was paid for it, so the seller owes exactly the
     * money received.
     */
    private static function value(\WC_Order_Item_Product $item): int
    {
        $quantity = (int) $item->get_quantity();

        return $quantity < 1 ? 0 : Amount::floor(
            intdiv(Amount::fromDecimal((float) $item->get_total() + (float) $item->get_total_tax()), $quantity),
            wc_get_price_decimals(),
        );
    }

    private function create(\WC_Order $order, \WC_Order_Item_Product $item): void
    {
        $value = self::value($item);
        $quantity = (int) $item->get_quantity();

        // A returned card that was never created stays that way.
        if ($value === 0 || count($this->cards->bought($order->get_id(), $item->get_id())) >= $quantity || Refunds::of($order)->named($item) >= 1.0) {
            return;
        }

        $buyer = $order->get_billing_email();
        $to = is_email((string) $item->get_meta(CardProduct::TO));
        $to = $to === false ? $buyer : $to;

        for ($number = 1; $number <= $quantity; ++$number) {
            $id = $this->cards->issue(
                $order->get_id(),
                $item->get_id(),
                $number,
                $value,
                $order->get_currency(),
                $to,
                // Nobody gets a present from themselves.
                strcasecmp($to, $buyer) === 0 ? '' : trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                (string) $item->get_meta(CardProduct::MESSAGE),
            );

            if ($id > 0) {
                as_enqueue_async_action(Mailer::CARD_ACTION, [$id], 'fluko-rewards');
                PublicHooks::action(PublicHooks::CARD_ISSUED, $id, (string) ($this->cards->get($id)['code'] ?? ''), (float) ($value / Amount::SCALE), $order->get_currency(), $to, $order->get_id());
            }
        }
    }

    /**
     * Only a refund that names the line takes from the card. A sum given back
     * for something else must not spoil a present.
     */
    private function correct(\WC_Order $order, \WC_Order_Item_Product $item, bool $lost): void
    {
        $ids = array_column($this->cards->bought($order->get_id(), $item->get_id()), 'id');

        if ($ids === []) {
            return;
        }

        $this->cards->locked($ids, function () use ($order, $item, $lost): void {
            $value = self::value($item);
            $cards = $this->cards->bought($order->get_id(), $item->get_id());
            $given = array_intersect_key($this->cards->orderTotals($order->get_id(), Cards::ISSUE), array_flip(array_column($cards, 'id')));
            $wanted = $lost ? 0 : RefundShare::keep($value * count($cards), Refunds::of($order)->named($item), wc_get_price_decimals());
            $difference = $wanted - array_sum($given);

            if ($difference > 0) {
                foreach ($cards as $card) {
                    $part = min($difference, max(0, $value - ($given[$card['id']] ?? 0)));
                    $this->cards->post($card['id'], Cards::ISSUE, $part, $order->get_id());
                    $difference -= $part;
                }

                return;
            }

            // Unused cards go first. What is spent already is taken off as
            // well: the balance goes below zero, and if the order paid with
            // the card comes back later, nobody gets that money twice.
            usort($cards, static fn(array $a, array $b): int => $b['balance'] <=> $a['balance']);

            foreach ([false, true] as $spent) {
                foreach ($cards as $card) {
                    $left = $given[$card['id']] ?? 0;
                    $part = min(-$difference, $left, $spent ? $left : max(0, $card['balance']));
                    $this->cards->post($card['id'], Cards::ISSUE, -$part, $order->get_id());
                    $given[$card['id']] = $left - $part;
                    $difference += $part;
                }
            }
        });
    }
}
