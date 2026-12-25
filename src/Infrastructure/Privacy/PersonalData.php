<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Privacy;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Domain\CardCode;
use Fluko\Rewards\Infrastructure\Cards\CardProduct;
use Fluko\Rewards\Infrastructure\Cards\Cards;
use Fluko\Rewards\Infrastructure\Cart\SpendOffer;
use Fluko\Rewards\Infrastructure\Ledger\Accounts;
use Fluko\Rewards\Infrastructure\Ledger\Expiry;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;
use Fluko\Rewards\Infrastructure\Ledger\LedgerBusy;
use Fluko\Rewards\Infrastructure\Orders\Money;
use Fluko\Rewards\Infrastructure\Orders\Statement;
use Fluko\Rewards\Kernel\DailyCron;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * What the plugin knows about people: the bonus account of a customer and
 * the addresses, names and messages of gift cards. It is exported and erased
 * with the WordPress tools, and goes when the user or the order data goes.
 *
 * A gift card without its addresses still works for whoever has the code.
 */
final class PersonalData implements Module
{
    public const BONUSES = 'fluko-rewards';
    public const CARDS = 'fluko-rewards-cards';

    private const PAGE = 100;

    public function __construct(
        private readonly Hooks $hooks,
        private readonly Ledger $ledger,
        private readonly Accounts $accounts,
        private readonly Expiry $expiry,
        private readonly Statement $statement,
        private readonly Cards $cards,
    ) {}

    public function register(): void
    {
        $this->hooks->filter('wp_privacy_personal_data_exporters', fn(array $all): array => $all + [
            self::BONUSES => ['exporter_friendly_name' => __('Bonuses', 'fluko-rewards-for-woocommerce'), 'callback' => $this->exportBonuses(...)],
            self::CARDS => ['exporter_friendly_name' => __('Gift cards', 'fluko-rewards-for-woocommerce'), 'callback' => $this->exportCards(...)],
        ]);
        // After WooCommerce: whether the orders are still there decides what
        // happens to the bonuses.
        $this->hooks->filter('wp_privacy_personal_data_erasers', fn(array $all): array => $all + [
            self::BONUSES => ['eraser_friendly_name' => __('Bonuses', 'fluko-rewards-for-woocommerce'), 'callback' => $this->eraseBonuses(...)],
            self::CARDS => ['eraser_friendly_name' => __('Gift cards', 'fluko-rewards-for-woocommerce'), 'callback' => $this->eraseCards(...)],
        ], 20);
        $this->hooks->filter('woocommerce_privacy_export_order_personal_data', $this->exportOrder(...), 10, 2);
        // Before WooCommerce replaces the address of the buyer.
        $this->hooks->action('woocommerce_privacy_before_remove_order_personal_data', $this->eraseOrder(...));
        $this->hooks->action('deleted_user', $this->ledger->forget(...));
        $this->hooks->action(DailyCron::HOOK, $this->sweep(...), 10, 0);
    }

    /**
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public function exportBonuses(string $email, int $page = 1): array
    {
        $user = get_user_by('email', trim($email));

        if (! $user instanceof \WP_User) {
            return ['data' => [], 'done' => true];
        }

        $page = max(1, $page);
        $rows = $this->statement->history($user->ID, self::PAGE, ($page - 1) * self::PAGE);
        $data = [];

        if ($page === 1 && $rows !== []) {
            $facts = [[__('Balance', 'fluko-rewards-for-woocommerce'), SpendOffer::format($this->ledger->balance($user->ID))]];

            foreach ($this->expiry->upcoming($user->ID) as $part) {
                $facts[] = [__('Expires', 'fluko-rewards-for-woocommerce'), sprintf(/* translators: 1: number, 2: date. */ __('%1$s after %2$s', 'fluko-rewards-for-woocommerce'), SpendOffer::format($part['amount']), Statement::lastDay($part['time']))];
            }

            $data[] = self::item(self::BONUSES, 'balance', $facts);
        }

        foreach ($rows as $i => $row) {
            $data[] = self::item(self::BONUSES, 'change-' . (($page - 1) * self::PAGE + $i + 1), [
                [__('Date', 'fluko-rewards-for-woocommerce'), Statement::date($row['time'])],
                [__('Reason', 'fluko-rewards-for-woocommerce'), $row['text']],
                [__('Amount', 'fluko-rewards-for-woocommerce'), ($row['amount'] > 0 ? '+' : '') . SpendOffer::format($row['amount'])],
            ]);
        }

        return ['data' => $data, 'done' => count($rows) < self::PAGE];
    }

    /**
     * Cards sent to this address. What the buyer has typed goes with the
     * order, see exportOrder().
     *
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public function exportCards(string $email, int $page = 1): array
    {
        $cards = $this->cards->sentTo(trim($email), self::PAGE, (max(1, $page) - 1) * self::PAGE);

        return [
            'data' => array_map(static fn(array $card): array => self::item(self::CARDS, 'card-' . $card['id'], [
                [__('Card', 'fluko-rewards-for-woocommerce'), CardCode::mask($card['code'])],
                [__('Balance', 'fluko-rewards-for-woocommerce'), Money::text($card['balance'], $card['currency'])],
                [__('Sold', 'fluko-rewards-for-woocommerce'), Statement::date($card['time'])],
                [__('Recipient', 'fluko-rewards-for-woocommerce'), $card['recipient']],
                [__('From', 'fluko-rewards-for-woocommerce'), $card['sender']],
                [__('Message', 'fluko-rewards-for-woocommerce'), $card['message']],
            ]), $cards),
            'done' => count($cards) < self::PAGE,
        ];
    }

    private function exportOrder(mixed $data, mixed $order): mixed
    {
        if (! is_array($data) || ! $order instanceof \WC_Order) {
            return $data;
        }

        foreach ($order->get_items() as $item) {
            foreach (CardProduct::labels() as $key => $label) {
                $value = (string) $item->get_meta($key);

                if ($value !== '') {
                    $data[] = ['name' => __('Gift card', 'fluko-rewards-for-woocommerce') . ': ' . $label, 'value' => $value];
                }
            }
        }

        return $data;
    }

    /**
     * While the shop keeps the orders of the customer, the account stays with
     * them: it is a part of what was paid, and a new change of an old order
     * would bring its bonuses for the second time.
     *
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public function eraseBonuses(string $email, int $page = 1): array
    {
        $user = get_user_by('email', trim($email));

        if (! $user instanceof \WP_User || $this->ledger->countRows($user->ID) === 0) {
            return self::erased(false);
        }

        if (self::hasOrders($user->ID)) {
            return self::erased(false, [__('The bonuses of the customer are kept together with the orders. They go when the user is deleted, or when the orders are erased as well, see WooCommerce, Settings, Accounts & Privacy.', 'fluko-rewards-for-woocommerce')]);
        }

        try {
            $this->ledger->forget($user->ID);
        } catch (LedgerBusy) {
            return self::erased(false, [__('The bonus account is in use right now. Try again in a minute.', 'fluko-rewards-for-woocommerce')]);
        }

        return self::erased(true);
    }

    /**
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public function eraseCards(string $email, int $page = 1): array
    {
        $email = trim($email);
        $removed = false;
        $kept = [];

        // Erased cards leave the list, the next ones come after the kept.
        while (($cards = $this->cards->sentTo($email, self::PAGE, count($kept))) !== []) {
            foreach ($cards as $card) {
                $order = wc_get_order($card['order_id']);

                if ($order instanceof \WC_Order && strcasecmp($order->get_billing_email(), $email) === 0) {
                    $kept[$card['id']] = $order->get_order_number();

                    continue;
                }

                $this->cards->forget($card['id'], true);
                $item = $order instanceof \WC_Order ? $order->get_item($card['item_id']) : false;

                if ($item instanceof \WC_Order_Item_Product) {
                    self::clear($item);
                }

                $removed = true;
            }
        }

        return self::erased($removed, array_map(
            /* translators: %s: order number. */
            static fn(string $number): string => sprintf(__('The address of the gift card from order #%s is kept with the order.', 'fluko-rewards-for-woocommerce'), $number),
            array_values(array_unique($kept)),
        ));
    }

    /**
     * WooCommerce erases an order: on request, or because it is old. The
     * address of somebody else stays while there is money on their card, so
     * the shop can still send them the code.
     */
    private function eraseOrder(mixed $order): void
    {
        if (! $order instanceof \WC_Order) {
            return;
        }

        foreach ($this->cards->bought($order->get_id()) as $card) {
            $own = strcasecmp($card['recipient'], $order->get_billing_email()) === 0;
            $this->cards->forget($card['id'], $own || $card['balance'] <= 0);
        }

        foreach ($order->get_items() as $item) {
            if ($item instanceof \WC_Order_Item_Product) {
                self::clear($item);
            }
        }
    }

    /**
     * Accounts of users who were deleted while the plugin was turned off, or
     * from another site of the network.
     */
    private function sweep(): void
    {
        foreach ($this->accounts->withoutUser(self::PAGE) as $userId) {
            $this->ledger->forget($userId);
        }
    }

    private static function clear(\WC_Order_Item_Product $item): void
    {
        $changed = false;

        foreach (array_keys(CardProduct::labels()) as $key) {
            if ($item->meta_exists($key)) {
                $item->delete_meta_data($key);
                $changed = true;
            }
        }

        if ($changed) {
            $item->save();
        }
    }

    private static function hasOrders(int $userId): bool
    {
        return wc_get_orders([
            'type' => 'shop_order',
            'customer_id' => $userId,
            'status' => [...array_keys(wc_get_order_statuses()), 'trash'],
            'limit' => 1,
            'return' => 'ids',
        ]) !== [];
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     *
     * @return array<string, mixed>
     */
    private static function item(string $group, string $id, array $pairs): array
    {
        $bonuses = $group === self::BONUSES;

        return [
            'group_id' => $group,
            'group_label' => $bonuses ? Settings::name() : __('Gift cards', 'fluko-rewards-for-woocommerce'),
            'group_description' => $bonuses
                ? __('The balance and every change of it.', 'fluko-rewards-for-woocommerce')
                : __('Gift cards sent to this address.', 'fluko-rewards-for-woocommerce'),
            'item_id' => $group . '-' . $id,
            'data' => array_values(array_map(
                static fn(array $pair): array => ['name' => $pair[0], 'value' => $pair[1]],
                array_filter($pairs, static fn(array $pair): bool => $pair[1] !== ''),
            )),
        ];
    }

    /**
     * @param list<string> $messages Why something is kept.
     *
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    private static function erased(bool $removed, array $messages = []): array
    {
        return ['items_removed' => $removed, 'items_retained' => $messages !== [], 'messages' => $messages, 'done' => true];
    }

    /**
     * Paragraphs for the suggested privacy policy.
     *
     * @return list<string>
     */
    public static function policy(): array
    {
        return [
            __('For customers with an account the store keeps a bonus balance and its history: the date, the amount and the reason of each change, with the number of the order or the name of the reviewed product. It is deleted together with the account.', 'fluko-rewards-for-woocommerce'),
            __('For a gift card the store keeps the email address of the recipient, the name of the buyer and the message, so it can send the code. They are removed on request or together with the personal data of the order. The card keeps working without them.', 'fluko-rewards-for-woocommerce'),
        ];
    }
}
