# Fluko Rewards for WooCommerce

![Fluko Rewards for WooCommerce](.wordpress-org/banner-1544x500.png)

Give customers bonuses for purchases, let them pay part of the next order with
the balance, and sell gift cards.

The plugin is free, there is no paid version.

## What it does

<img src=".wordpress-org/screenshot-1.png" alt="The bonus section in My account" width="820">

- Bonuses for purchases: a percent of the price paid or a fixed number, for
  the whole store, a category, a product or a variation. Also for a new
  account and for an approved review, if you turn it on.
- One bonus is worth one unit of the store currency. Customers use the balance
  in the cart or at checkout, in the blocks and in the classic pages, up to
  the share of the order you allow.
- When a product is returned, its bonuses are taken back in proportion and the
  bonuses spent on it come back to the customer.
- Bonuses can expire after a term, with an email before that.
- Gift cards: an ordinary product with a tick. The recipient gets a code by
  email, the card pays for products and delivery, in parts as well.
- Accounts with the history of every change, corrections by hand, balances in
  a CSV file, a column in the list of WordPress users.
- Personal data export and erasure, a log of its own and a status in Site
  Health.

| The product page | The cart |
|---|---|
| ![The product page shows what the purchase brings](.wordpress-org/screenshot-2.png) | ![Paying a part with bonuses and a gift card](.wordpress-org/screenshot-3.png) |

| Settings | The account of a customer |
|---|---|
| ![Percent, limit, term and rewards without a purchase](.wordpress-org/screenshot-4.png) | ![The history and a correction by hand](.wordpress-org/screenshot-5.png) |

| All accounts | A gift card |
|---|---|
| ![All accounts with search and balances in a file](.wordpress-org/screenshot-6.png) | ![A gift card on the product page and the email with its code](.wordpress-org/screenshot-7.png) |

## Requirements

- WordPress 6.7 or newer
- WooCommerce 10.0 or newer
- PHP 8.1 or newer

## Installation

Download the archive from the release on this page and upload it on the
Plugins screen. Then open WooCommerce > Fluko Rewards, set the percent and
turn the bonuses on. Until then nothing changes in the store.

## Help

Questions and bug reports go to support@vitaliihura.com. Security issues go to
the same address with Security in the subject, see [SECURITY.md](SECURITY.md).

## For developers

The compiled scripts and styles in `assets/dist` are built from `assets/src`:

```bash
npm ci && npm run build
```

Every hook appeared in 1.0.0, signatures stay stable within a minor version and
a new argument is only ever added at the end.

| Hook | Type | What it is for |
|---|---|---|
| `fluko_rewards_loaded` | action | Runs after the plugin has built its modules, add-ons hook in here: `$plugin` |
| `fluko_rewards_balance_changed` | action | A change of a balance is saved: `$user_id`, `$amount`, `$kind`, `$order_id`, `$entry_id` |
| `fluko_rewards_card_issued` | action | A gift card is sold and paid: `$card_id`, `$code`, `$amount`, `$currency`, `$recipient`, `$order_id`. The code is as good as money, keep it out of logs |
| `fluko_rewards_customer_allowed` | filter | Whether a customer takes part: `$allowed`, `$user_id` |
| `fluko_rewards_spend_limit` | filter | How many bonuses an order can take: `$limit`, `$products`, `$user_id` |
| `fluko_rewards_earn_amount` | filter | How many bonuses a product brings: `$amount`, `$product`, `$paid`, `$quantity`, `$user_id` |
| `fluko_rewards_template` | filter | The file of a template: `$file`, `$name` |
| `fluko_rewards_log_directory` | filter | The folder of its own log files: `$directory` |
| `fluko_rewards_log_retention_days` | filter | How many days its own log files are kept: `$days` |

For example, twice as many bonuses on Fridays:

```php
add_filter( 'fluko_rewards_earn_amount', function ( float $amount ) {
    return wp_date( 'N' ) === '5' ? $amount * 2 : $amount;
} );
```

Two functions read and change a balance:

```php
$balance = fluko_rewards_get_balance( $user_id );

// The last argument is optional: a second call with the same key changes nothing.
$result = fluko_rewards_change_balance( $user_id, 5, 'Quiz winner', 'quiz-42' );
```

The second one returns `true`, `false` when the key was already used, or a
`WP_Error`. A negative number takes bonuses off.

The templates can be copied from `templates` to `yourtheme/fluko/rewards/`.
WooCommerce > Status warns about copies that are out of date.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE). The Inter and Unbounded fonts are
under the SIL Open Font License 1.1, see `licenses`.
