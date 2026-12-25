<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Mail;

use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Domain\CardCode;
use Fluko\Rewards\Infrastructure\Cards\Cards;
use Fluko\Rewards\Infrastructure\Orders\Money;

defined('ABSPATH') || exit;

/**
 * Brings the code of a gift card to the person it is for.
 *
 * @phpstan-import-type Card from Cards
 */
final class CardEmail extends \WC_Email
{
    /** @var string Where the settings list the email. WooCommerce 10.0 has no such property. */
    public $email_group = 'accounts';

    /** @var array{code: string, amount: string, sender: string, message: string} */
    private array $card;

    public function __construct(string $templates)
    {
        $this->id = 'fluko_rewards_card';
        $this->title = __('Gift card', 'fluko-rewards-for-woocommerce');
        $this->description = __('Brings the code of a gift card to its recipient once the order is paid.', 'fluko-rewards-for-woocommerce');
        $this->customer_email = true;
        $this->template_base = $templates;
        $this->template_html = 'emails/fluko-rewards-card.php';
        $this->template_plain = 'emails/plain/fluko-rewards-card.php';
        // The preview in the settings shows an example.
        $this->card = [
            'code' => 'ABCD-EFGH-JKLM-NPQR',
            'amount' => Money::text(50 * Amount::SCALE),
            'sender' => 'Anna',
            'message' => __('Happy birthday!', 'fluko-rewards-for-woocommerce'),
        ];
        $this->placeholders = ['{amount}' => $this->card['amount']];

        parent::__construct();
    }

    /**
     * @param Card $card
     */
    public function trigger(array $card): bool
    {
        $this->setup_locale();

        try {
            $this->recipient = $card['recipient'];
            $this->card = [
                'code' => CardCode::show($card['code']),
                'amount' => Money::text($card['balance'], $card['currency']),
                'sender' => $card['sender'],
                'message' => $card['message'],
            ];
            $this->placeholders['{amount}'] = $this->card['amount'];

            return $this->is_enabled()
                && $this->get_recipient() !== ''
                && $this->send($this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments());
        } finally {
            $this->restore_locale();
        }
    }

    public function get_default_subject(): string
    {
        return __('Your gift card at {site_title}: {amount}', 'fluko-rewards-for-woocommerce');
    }

    public function get_default_heading(): string
    {
        return __('Your gift card: {amount}', 'fluko-rewards-for-woocommerce');
    }

    public function get_default_additional_content(): string
    {
        return '';
    }

    public function get_content_html(): string
    {
        return wc_get_template_html($this->template_html, $this->args(false), '', $this->template_base);
    }

    public function get_content_plain(): string
    {
        return wc_get_template_html($this->template_plain, $this->args(true), '', $this->template_base);
    }

    /**
     * @return array<string, mixed>
     */
    private function args(bool $plain): array
    {
        return $this->card + [
            'link' => wc_get_page_permalink('shop'),
            'email_heading' => $this->get_heading(),
            'additional_content' => $this->get_additional_content(),
            'sent_to_admin' => false,
            'plain_text' => $plain,
            'email' => $this,
        ];
    }
}
