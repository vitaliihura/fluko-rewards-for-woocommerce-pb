<?php

declare(strict_types=1);

namespace Fluko\Rewards\Frontend;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Infrastructure\Cart\SpendOffer;
use Fluko\Rewards\Infrastructure\Currency;
use Fluko\Rewards\Infrastructure\Ledger\Expiry;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;
use Fluko\Rewards\Infrastructure\Orders\Money;
use Fluko\Rewards\Infrastructure\Orders\Statement;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;
use Fluko\Rewards\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * The section in "My account": the balance, what is on its way and where
 * every bonus came from.
 */
final class AccountPage implements Module
{
    public const ENDPOINT = 'fluko-rewards';
    public const PER_PAGE = 20;
    /** How many dates of expiry are shown, the soonest ones. */
    public const DATES = 3;

    private const REWRITE = 'fluko_rewards_rewrite';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly Hooks $hooks,
        private readonly TemplateLoader $templates,
        private readonly Ledger $ledger,
        private readonly Statement $statement,
        private readonly Expiry $expiry,
    ) {}

    public function register(): void
    {
        // The address works also while the bonuses are off, only the menu
        // hides it. Otherwise every switch would need new rewrite rules.
        $this->hooks->filter('woocommerce_get_query_vars', static fn(array $vars): array => $vars + [self::ENDPOINT => self::ENDPOINT]);
        $this->hooks->filter('woocommerce_account_menu_items', $this->addToMenu(...));
        $this->hooks->filter('woocommerce_endpoint_' . self::ENDPOINT . '_title', static fn(): string => Settings::name());
        $this->hooks->action('woocommerce_account_' . self::ENDPOINT . '_endpoint', $this->show(...));
        $this->hooks->action('init', $this->flushOnce(...), 99);
    }

    /**
     * @param array<string, string> $items
     *
     * @return array<string, string>
     */
    private function addToMenu(array $items): array
    {
        if (! Settings::open(get_current_user_id())) {
            return $items;
        }

        $tab = [self::ENDPOINT => Settings::name()];
        $at = array_search('orders', array_keys($items), true);
        // Without orders in the menu it goes after the first item.
        $at = $at === false ? 1 : $at + 1;

        return array_slice($items, 0, $at, true) + $tab + array_slice($items, $at, null, true);
    }

    private function show(mixed $value): void
    {
        wp_enqueue_style(SpendField::HANDLE);

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the template escapes its values.
        echo $this->templates->render('account', $this->data(get_current_user_id(), is_scalar($value) ? (int) $value : 1));
    }

    /**
     * @return array{
     *     balance: string,
     *     negative: bool,
     *     worth: string,
     *     term: string,
     *     upcoming: list<string>,
     *     review: string,
     *     pending: list<array{number: string, url: string, amount: string, when: string}>,
     *     history: list<array{date: string, text: string, url: string, amount: string}>,
     *     previous: string,
     *     next: string,
     *     shop: string
     * }
     */
    public function data(int $userId, int $page = 1): array
    {
        $pages = max(1, (int) ceil($this->ledger->countRows($userId) / self::PER_PAGE));
        $page = max(1, min($pages, $page));
        $balance = $this->ledger->balance($userId);

        return [
            'balance' => SpendOffer::format($balance),
            'negative' => $balance < 0,
            'worth' => trim(self::worth() . ' ' . self::otherCurrency()),
            'term' => self::term(),
            'upcoming' => array_map(self::until(...), array_slice($this->expiry->upcoming($userId), 0, self::DATES)),
            'review' => self::review($userId),
            'pending' => $page === 1 ? $this->pending($userId) : [],
            'history' => $this->history($userId, $page),
            'previous' => $page > 1 ? self::url($page - 1) : '',
            'next' => $page < $pages ? self::url($page + 1) : '',
            'shop' => wc_get_page_permalink('shop'),
        ];
    }

    private static function worth(): string
    {
        $one = SpendOffer::format(Amount::SCALE);
        $coin = Money::text(Amount::SCALE, Currency::main());
        $limit = (float) Settings::all()['limit'];

        if ($limit >= 100) {
            /* translators: 1: number, for example "1.00", 2: the same in the shop currency, for example "$1.00". */
            return sprintf(__('%1$s on this balance pays for %2$s of the products in an order.', 'fluko-rewards-for-woocommerce'), $one, $coin);
        }

        return sprintf(
            /* translators: 1: number, for example "1.00", 2: the same in the shop currency, for example "$1.00", 3: percent, for example "30". */
            __('%1$s on this balance pays for %2$s. It can cover up to %3$s%% of the products in an order.', 'fluko-rewards-for-woocommerce'),
            $one,
            $coin,
            wc_format_localized_decimal((string) $limit),
        );
    }

    /**
     * Why the cart offers nothing while the balance is there.
     */
    private static function otherCurrency(): string
    {
        return Currency::fits() ? '' : sprintf(
            /* translators: %s: currency code, for example "EUR". */
            __('It works for orders in %s only.', 'fluko-rewards-for-woocommerce'),
            Currency::main(),
        );
    }

    private static function term(): string
    {
        $days = (int) Settings::all()['expiry'];

        /* translators: %d: number of days. */
        return Settings::expires() ? sprintf(_n('Every new sum can be used for %d day.', 'Every new sum can be used for %d days.', $days, 'fluko-rewards-for-woocommerce'), $days) : '';
    }

    /**
     * @param array{time: int, amount: int} $part
     */
    private static function until(array $part): string
    {
        /* translators: 1: number, 2: date. */
        return sprintf(__('Use %1$s until %2$s', 'fluko-rewards-for-woocommerce'), SpendOffer::format($part['amount']), Statement::lastDay($part['time']));
    }

    private static function review(int $userId): string
    {
        $amount = Settings::amount('review', $userId);

        return $amount === 0 ? '' : sprintf(
            /* translators: %s: number with a plus sign, for example "+2.00". */
            __('A review of a product you have received brings %s, whatever your rating is.', 'fluko-rewards-for-woocommerce'),
            '+' . SpendOffer::format($amount),
        );
    }

    /**
     * @return list<array{number: string, url: string, amount: string, when: string}>
     */
    private function pending(int $userId): array
    {
        return array_map(static fn(array $row): array => [
            'number' => $row['order']->get_order_number(),
            'url' => $row['order']->get_view_order_url(),
            'amount' => '+' . SpendOffer::format($row['amount']),
            'when' => $row['when'],
        ], $this->statement->pending($userId));
    }

    /**
     * @return list<array{date: string, text: string, url: string, amount: string}>
     */
    private function history(int $userId, int $page): array
    {
        return array_map(static fn(array $row): array => [
            'date' => Statement::date($row['time']),
            'text' => $row['text'],
            // The order may have been given to another customer since.
            'url' => $row['order'] !== null && $row['order']->get_customer_id() === $userId ? $row['order']->get_view_order_url() : '',
            'amount' => ($row['amount'] > 0 ? '+' : '') . SpendOffer::format($row['amount']),
        ], $this->statement->history($userId, self::PER_PAGE, ($page - 1) * self::PER_PAGE));
    }

    public static function url(int $page = 1): string
    {
        return wc_get_endpoint_url(self::ENDPOINT, $page > 1 ? (string) $page : '', wc_get_page_permalink('myaccount'));
    }

    /**
     * The section needs its rewrite rule once after the plugin starts or
     * updates. WooCommerce adds the endpoint from the query vars on init.
     */
    private function flushOnce(): void
    {
        if (get_option(self::REWRITE) === $this->info->version) {
            return;
        }

        flush_rewrite_rules(false);
        update_option(self::REWRITE, $this->info->version, false);
    }
}
