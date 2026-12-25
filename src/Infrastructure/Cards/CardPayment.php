<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Cards;

use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Domain\CardCode;
use Fluko\Rewards\Infrastructure\Cart\UnpaidOrder;
use Fluko\Rewards\Infrastructure\Orders\Money;
use Fluko\Rewards\Infrastructure\Orders\OrderCards;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Pays the cart with gift cards.
 *
 * A card is a payment, not a discount: prices, taxes and delivery stay as
 * they are, only the sum that is left for the payment method gets smaller.
 */
final class CardPayment implements Module
{
    private const SESSION = 'fluko_rewards_cards';
    private const MESSAGE = 'fluko_rewards_card_message';
    private const MOST = 10;

    /** @var list<array{id: int, mask: string, amount: int, left: int}>|null What each card pays, null before the first count. */
    private ?array $parts = null;

    public function __construct(
        private readonly Hooks $hooks,
        private readonly Cards $cards,
        private readonly UnpaidOrder $unpaid,
    ) {}

    public function register(): void
    {
        // After everybody else: a card pays what is really left. WooCommerce
        // Subscriptions adds the total up again at 1000.
        $this->hooks->filter('woocommerce_calculated_total', $this->pay(...), 10000, 2);
        $this->hooks->action('woocommerce_cart_emptied', $this->clear(...), 10, 0);
    }

    public function add(string $typed): void
    {
        $card = $this->cards->find(CardCode::read($typed));
        $ids = $this->ids();

        if ($card === null) {
            $this->say(__('There is no card with this code. Check it and try again.', 'fluko-rewards-for-woocommerce'));
        } elseif (in_array($card['id'], $ids, true)) {
            $this->say(__('This card is already used here.', 'fluko-rewards-for-woocommerce'));
        } elseif ($card['blocked'] || $card['currency'] !== get_woocommerce_currency()) {
            $this->say(__('This card cannot be used here. Please contact the store.', 'fluko-rewards-for-woocommerce'));
        } elseif ($this->available($card) === 0) {
            $this->say(__('Nothing is left on this card.', 'fluko-rewards-for-woocommerce'));
        } elseif (count($ids) >= self::MOST) {
            $this->say(__('No more cards can be added to one order.', 'fluko-rewards-for-woocommerce'));
        } else {
            $this->keep([...$ids, $card['id']]);
            $this->say(in_array($card['id'], array_column($this->parts(), 'id'), true)
                ? __('The card is applied.', 'fluko-rewards-for-woocommerce')
                : __('Your other cards already pay for everything a card can pay for.', 'fluko-rewards-for-woocommerce'));
            $this->keep(array_column($this->parts(), 'id'));
        }
    }

    public function remove(int $id): void
    {
        $this->keep(array_values(array_diff($this->ids(), [$id])));
        $this->say(__('The card is removed.', 'fluko-rewards-for-woocommerce'));
    }

    /**
     * What each card pays for the current cart.
     *
     * @return list<array{id: int, mask: string, amount: int, left: int}>
     */
    public function parts(): array
    {
        // The totals may come from the session without being counted.
        if ($this->parts === null && $this->ids() !== []) {
            WC()->cart?->calculate_totals();
        }

        return $this->parts ?? [];
    }

    /**
     * What the cart and the checkout show. Null when a card has nothing to
     * pay for, for example in a cart with gift cards only.
     *
     * @return array{cards: list<array{id: int, label: string, amount: string, left: string}>}|null
     */
    public function data(): ?array
    {
        $cart = WC()->cart;

        if ($cart === null || ! CardProduct::on()) {
            return null;
        }

        $parts = $this->parts();

        if ($parts === [] && Amount::fromDecimal((float) $cart->get_total('edit')) - self::sold($cart) <= 0) {
            return null;
        }

        return ['cards' => array_map(static fn(array $part): array => [
            'id' => $part['id'],
            'label' => OrderCards::label($part['mask']),
            'amount' => '-' . Money::text($part['amount']),
            'left' => $part['left'] > 0 ? Money::text($part['left']) : '',
        ], $parts)];
    }

    /**
     * Gift cards in the cart. Another card cannot pay for them.
     */
    private static function sold(\WC_Cart $cart): int
    {
        $sum = 0.0;

        foreach ($cart->get_cart() as $line) {
            if (CardProduct::is($line['data'] ?? null)) {
                $sum += (float) ($line['line_total'] ?? 0) + (float) ($line['line_tax'] ?? 0);
            }
        }

        return Amount::fromDecimal($sum);
    }

    /**
     * Counts again with the balances of this moment.
     */
    public function refresh(): void
    {
        WC()->cart?->calculate_totals();
        $this->keep(array_column($this->parts(), 'id'));
    }

    public function clear(): void
    {
        WC()->session?->set(self::SESSION, null);
        $this->parts = null;
    }

    public function say(string $message): void
    {
        WC()->session?->set(self::MESSAGE, $message);
    }

    /**
     * The answer to the last action, shown once.
     */
    public function message(): string
    {
        $message = WC()->session?->get(self::MESSAGE);
        WC()->session?->set(self::MESSAGE, null);

        return is_string($message) ? $message : '';
    }

    private function pay(mixed $total, mixed $cart): mixed
    {
        // Other plugins count carts of their own, for example the next
        // payment of a subscription.
        if (! $cart instanceof \WC_Cart || $cart !== WC()->cart) {
            return $total;
        }

        $this->parts = [];
        $ids = $this->ids();

        if ($ids === [] || ! CardProduct::on()) {
            return $total;
        }

        $left = Amount::fromDecimal((float) $total) - self::sold($cart);

        foreach ($ids as $id) {
            $card = $this->cards->get($id);

            if ($card === null || $card['blocked'] || $card['currency'] !== get_woocommerce_currency()) {
                continue;
            }

            $available = $this->available($card);
            $amount = min($available, max(0, $left));

            if ($amount > 0) {
                $left -= $amount;
                $this->parts[] = ['id' => $id, 'mask' => CardCode::mask($card['code']), 'amount' => $amount, 'left' => $available - $amount];
            }
        }

        return round((float) $total - array_sum(array_column($this->parts, 'amount')) / Amount::SCALE, wc_get_price_decimals());
    }

    /**
     * @param array{id: int, balance: int} $card
     */
    private function available(array $card): int
    {
        $held = $this->unpaid->sum(fn(int $orderId): int => -($this->cards->orderTotals($orderId, Cards::SPEND)[$card['id']] ?? 0));

        return Amount::floor(max(0, $card['balance'] + $held), wc_get_price_decimals());
    }

    /**
     * @return list<int>
     */
    private function ids(): array
    {
        $ids = WC()->session?->get(self::SESSION);

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    /**
     * @param list<int> $ids
     */
    private function keep(array $ids): void
    {
        if ($ids === $this->ids()) {
            return;
        }

        WC()->session?->set(self::SESSION, $ids === [] ? null : $ids);
        $this->parts = null;
        WC()->cart?->calculate_totals();
    }
}
