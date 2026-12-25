<?php

declare(strict_types=1);

namespace Fluko\Rewards\Frontend;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Infrastructure\Cart\SpendOffer;
use Fluko\Rewards\Infrastructure\Events\Reviews;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Notes about bonuses that come without a purchase: in the registration form,
 * in the review form and under the reviews that brought them.
 */
final class EventInfo implements Module
{
    public function __construct(
        private readonly Hooks $hooks,
        private readonly TemplateLoader $templates,
        private readonly Reviews $reviews,
    ) {}

    public function register(): void
    {
        // After the fields, before the privacy text and the button.
        $this->hooks->action('woocommerce_register_form', $this->inRegisterForm(...), 15, 0);
        // The classic form and the block share this filter.
        $this->hooks->filter('woocommerce_product_review_comment_form_args', $this->inReviewForm(...));
        // After the paragraphs are made. The classic list and the block both
        // print a review through this filter.
        $this->hooks->filter('comment_text', $this->underReview(...), 50, 2);
        // The older review blocks draw the text of the Store API, which has no
        // filter of its own.
        $this->hooks->filter('rest_request_after_callbacks', $this->inStoreApi(...), 10, 3);
    }

    private function inRegisterForm(): void
    {
        $amount = Settings::amount('register', 0);

        if ($amount > 0) {
            /* translators: 1: the name of the bonuses, for example "Bonuses" or "Cashback", 2: number. */
            $html = $this->note(sprintf(__('%1$s for a new account: +%2$s', 'fluko-rewards-for-woocommerce'), Settings::name(), SpendOffer::format($amount)));

            echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the template.
        }
    }

    private function inReviewForm(mixed $form): mixed
    {
        $productId = (int) get_the_ID();

        if (is_array($form) && $productId > 0 && $this->reviews->invites(get_current_user_id(), $productId)) {
            $form['logged_in_as'] = ($form['logged_in_as'] ?? '') . $this->note(sprintf(
                /* translators: 1: the name of the bonuses, for example "Bonuses" or "Cashback", 2: number. */
                __('%1$s for your review: +%2$s. Any rating counts, good or bad. You get them when the review is published.', 'fluko-rewards-for-woocommerce'),
                Settings::name(),
                SpendOffer::format(Settings::amount('review', get_current_user_id())),
            ));
        }

        return $form;
    }

    /**
     * Readers have to know that the author got something for the review.
     */
    private function underReview(mixed $text, mixed $comment = null): mixed
    {
        if (
            ! is_string($text)
            || ! $comment instanceof \WP_Comment
            || is_admin()
            || is_feed()
            || get_comment_meta((int) $comment->comment_ID, Reviews::META, true) !== '1'
        ) {
            return $text;
        }

        return $text . $this->note(__('The store gave the author bonuses for this review. They do not depend on the rating.', 'fluko-rewards-for-woocommerce'));
    }

    private function inStoreApi(mixed $response, mixed $handler, \WP_REST_Request $request): mixed
    {
        if (
            ! $response instanceof \WP_REST_Response
            || preg_match('#^/wc/store(/v1)?/products/reviews$#', $request->get_route()) !== 1
        ) {
            return $response;
        }

        $reviews = $response->get_data();

        foreach (is_array($reviews) ? $reviews : [] as $key => $review) {
            if (is_array($review) && isset($review['id'], $review['review'])) {
                $reviews[$key]['review'] = $this->underReview($review['review'], get_comment((int) $review['id']));
            }
        }

        $response->set_data($reviews);

        return $response;
    }

    private function note(string $text): string
    {
        return $this->templates->render('note', ['text' => $text]);
    }
}
