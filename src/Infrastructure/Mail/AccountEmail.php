<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Mail;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Frontend\AccountPage;
use Fluko\Rewards\Infrastructure\Cart\SpendOffer;

defined('ABSPATH') || exit;

/**
 * An email about the account of a customer. The shop edits the subject, the
 * heading and the closing text or turns the email off where all emails of
 * WooCommerce are.
 */
abstract class AccountEmail extends \WC_Email
{
    /** @var string Where the settings list the email. WooCommerce 10.0 has no such property. */
    public $email_group = 'accounts';

    private string $customer = '';

    /** @var list<string> */
    private array $lines = [];

    /** @var list<array{amount: string, date: string}> */
    private array $dates = [];

    public function __construct(string $templates)
    {
        $this->customer_email = true;
        $this->template_base = $templates;
        $this->template_html = 'emails/fluko-rewards.php';
        $this->template_plain = 'emails/plain/fluko-rewards.php';
        // The preview in the settings shows an example.
        $this->placeholders = ['{bonuses}' => Settings::name()];
        $this->example();

        parent::__construct();
    }

    abstract protected function example(): void;

    /**
     * @param list<string>                             $lines
     * @param list<array{amount: string, date: string}> $dates Sums and the last day of each.
     * @param array<string, string>                    $placeholders
     */
    protected function fill(array $lines, array $dates, array $placeholders): void
    {
        $this->lines = $lines;
        $this->dates = $dates;
        $this->placeholders = array_merge($this->placeholders, ['{bonuses}' => Settings::name()], $placeholders);
    }

    /**
     * @param \Closure(): void $fill Prepares the texts, runs in the language of the email.
     */
    protected function sendTo(\WP_User $user, \Closure $fill): bool
    {
        $this->setup_locale();

        try {
            $this->object = $user;
            $this->recipient = $user->user_email;
            $this->customer = $user->first_name;

            if (! $this->is_enabled() || $this->get_recipient() === '') {
                return false;
            }

            $fill();

            return (bool) $this->send($this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments());
        } finally {
            $this->restore_locale();
        }
    }

    protected static function balance(int $units): string
    {
        /* translators: %s: number. */
        return sprintf(__('Your balance: %s', 'fluko-rewards-for-woocommerce'), SpendOffer::format($units));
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
        return [
            'customer' => $this->customer,
            'lines' => $this->lines,
            'dates' => $this->dates,
            'link' => AccountPage::url(),
            'email_heading' => $this->get_heading(),
            'additional_content' => $this->get_additional_content(),
            'sent_to_admin' => false,
            'plain_text' => $plain,
            'email' => $this,
        ];
    }
}
