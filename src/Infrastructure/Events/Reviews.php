<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Events;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;
use Fluko\Rewards\Infrastructure\Ledger\LedgerBusy;
use Fluko\Rewards\Infrastructure\Orders\OrderBonuses;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- under the lock only the database knows the truth, and other plugins filter comment queries.

/**
 * Bonuses for a published review of a product the customer has received, once
 * per product. The rating never matters: paying for good ratings only is
 * forbidden in many countries.
 *
 * As with orders, every event works out what the journal should hold and
 * writes the difference, so a review hidden and published again counts once.
 */
final class Reviews implements Module
{
    /** Marks a review that brought bonuses, visitors are told about it. */
    public const META = '_fluko_rewards_rewarded';
    public const RETRY_ACTION = 'fluko_rewards_review_due';

    /** @var array<int, true> Products that are being deleted. */
    private array $deleted = [];

    public function __construct(
        private readonly Hooks $hooks,
        private readonly Ledger $ledger,
    ) {}

    public function register(): void
    {
        $this->hooks->action('wp_insert_comment', function (int $id, mixed $comment): void {
            if ($comment instanceof \WP_Comment && $comment->comment_approved === '1' && ! (defined('WP_IMPORTING') && WP_IMPORTING)) {
                $this->changed($comment);
            }
        }, 10, 2);
        $this->hooks->action('transition_comment_status', function (string $new, string $old, mixed $comment): void {
            if ($comment instanceof \WP_Comment && ($new === 'approved' || $old === 'approved')) {
                $this->changed($comment);
            }
        }, 10, 3);
        // A product that leaves the shop takes its reviews along, the
        // customers keep what they got for them.
        $this->hooks->action('before_delete_post', function (int $postId): void {
            $this->deleted[$postId] = true;
        });
        // The review may come before the shop marks the order as completed.
        $this->hooks->action('woocommerce_order_status_changed', $this->orderChanged(...), 20);
        $this->hooks->action(self::RETRY_ACTION, $this->settle(...), 10, 2);
    }

    /**
     * Whether a review by this customer would bring bonuses.
     */
    public function invites(int $userId, int $productId): bool
    {
        return $userId > 0
            && Settings::amount('review', $userId) > 0
            && $this->ledger->event($userId, Ledger::REVIEW, $productId)['first'] === 0
            && $this->reviews($userId, $productId, ['0', '1']) === []
            && $this->received($userId, $productId);
    }

    private function changed(\WP_Comment $review): void
    {
        $userId = (int) $review->user_id;
        $productId = (int) $review->comment_post_ID;

        // An answer under a review is not a review.
        if (
            $userId > 0
            && (int) $review->comment_parent === 0
            && in_array($review->comment_type, ['review', 'comment', ''], true)
            && ! isset($this->deleted[$productId])
            && get_post_type($productId) === 'product'
        ) {
            $this->settle($userId, $productId);
        }
    }

    private function orderChanged(int $orderId): void
    {
        $order = wc_get_order($orderId);

        if (! $order instanceof \WC_Order || $order->get_customer_id() === 0 || Settings::amount('review', $order->get_customer_id()) === 0 || ! OrderBonuses::finished($order)) {
            return;
        }

        $userId = $order->get_customer_id();
        $since = $order->get_date_created()?->getTimestamp() ?? time();

        foreach ($order->get_items() as $item) {
            // Older reviews were not written about this purchase.
            if ($item instanceof \WC_Order_Item_Product && $this->reviews($userId, $item->get_product_id(), ['1'], $since) !== []) {
                $this->settle($userId, $item->get_product_id());
            }
        }
    }

    private function settle(int $userId, int $productId): void
    {
        $before = $this->ledger->event($userId, Ledger::REVIEW, $productId);

        // Most reviews end here: nothing was given and nothing is due.
        if ($before['first'] === 0 && (Settings::amount('review', $userId) === 0 || ! $this->received($userId, $productId))) {
            return;
        }

        try {
            $rewarded = $this->ledger->locked($userId, function () use ($userId, $productId): array {
                $given = $this->ledger->event($userId, Ledger::REVIEW, $productId);
                $published = $this->reviews($userId, $productId, ['1']);
                // A review that comes back brings what it brought before.
                $due = $published === [] ? 0 : ($given['first'] > 0 ? $given['first'] : Settings::amount('review', $userId));
                $this->ledger->settle($userId, Ledger::REVIEW, $due, productId: $productId, note: mb_substr(wp_strip_all_tags(get_the_title($productId)), 0, 190));

                return $due > 0 ? $published : [];
            });
        } catch (LedgerBusy) {
            as_schedule_single_action(time() + MINUTE_IN_SECONDS, self::RETRY_ACTION, [$userId, $productId], 'fluko-rewards');

            return;
        }

        foreach ($rewarded as $reviewId) {
            update_comment_meta($reviewId, self::META, '1');
        }
    }

    /**
     * @param list<string> $statuses
     * @param int          $since    Written at this time or later.
     *
     * @return list<int>
     */
    private function reviews(int $userId, int $productId, array $statuses, int $since = 0): array
    {
        global $wpdb;

        $marks = implode(',', array_fill(0, count($statuses), '%s'));

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $marks holds placeholders only, one for each status.
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT comment_ID FROM %i WHERE comment_post_ID = %d AND user_id = %d AND comment_parent = 0 AND comment_type IN ('review', 'comment', '') AND comment_date_gmt >= %s AND comment_approved IN ({$marks})",
            $wpdb->comments,
            $productId,
            $userId,
            gmdate('Y-m-d H:i:s', $since),
            ...$statuses,
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

        return array_values(array_map('intval', $ids));
    }

    /**
     * Whether a completed order of the customer has the product.
     */
    private function received(int $userId, int $productId): bool
    {
        global $wpdb;

        $orders = array_map('intval', (array) wc_get_orders([
            'type' => 'shop_order',
            'customer_id' => $userId,
            'status' => OrderBonuses::finishedStatuses(),
            'date_completed' => '>1',
            'limit' => -1,
            'return' => 'ids',
        ]));

        if ($orders === []) {
            return false;
        }

        $marks = implode(',', array_fill(0, count($orders), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $marks holds placeholders only, one for each order.
        return $wpdb->get_var($wpdb->prepare(
            "SELECT i.order_item_id FROM %i i INNER JOIN %i m ON m.order_item_id = i.order_item_id WHERE m.meta_key = '_product_id' AND m.meta_value = %s AND i.order_id IN ({$marks}) LIMIT 1",
            $wpdb->prefix . 'woocommerce_order_items',
            $wpdb->prefix . 'woocommerce_order_itemmeta',
            (string) $productId,
            ...$orders,
        )) !== null;
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
    }
}
