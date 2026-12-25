=== Fluko Rewards for WooCommerce ===
Contributors: vitaliihura
Tags: loyalty program, points and rewards, cashback, gift cards, store credit
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Give customers bonuses for purchases, let them pay part of the next order with the balance, and sell gift cards.

== Description ==

A customer buys a jacket for 100, gets 5 bonuses on the account and pays a part of the next order with them. One bonus is worth one unit of the store currency, so nobody has to count points. The bonuses stay inside the store: they are not money on a card and cannot be withdrawn. The plugin is free, there is no paid version.

= How customers get bonuses =

* For purchases: a percent of the price paid or a fixed number, for the whole store, a category, a product or a variation. Delivery, discounts and the part paid with bonuses do not count.
* For a new account and for an approved review of a bought product, if you turn it on. A rewarded review carries a note for the readers.
* By hand: the shop adds or takes off a sum with a reason the customer can see.

Bonuses arrive when the order is completed, at once or after the days you set, for example when the return period is over. When a product is returned, its bonuses are taken back in proportion, and the bonuses spent on it come back to the customer.

= How customers spend them =

A field in the cart and at checkout, in the blocks and in the classic pages, offers what the order can take. You decide how much of the products can be paid this way, 30% by default. It works together with coupons. Bonuses can expire after a term you choose, and customers get an email before that.

= What customers see =

The product page, the cart and the checkout show what the purchase brings. My account has a section with the balance, the dates, orders on the way and the history of every change. You can call the bonuses by a name of your own.

= Gift cards =

Tick Gift card on a product and sell it like any other, with variations for different sums if you like. The buyer can enter the email of the recipient and a message, the code goes out when the order is paid. A card pays for products and delivery, in parts as well, and several cards work in one order. The shop can send a code again or block a card.

= For the shop =

Everything lives in WooCommerce > Fluko Rewards.

* Accounts: all balances, the history of each customer, corrections by hand.
* Balances in a file: download them as CSV or bring them from another plugin. You see a check before anything changes.
* Gift cards: codes, balances and what each card paid for.
* The balance is also in the list of WordPress users, in the profile and next to the order.

Every balance is the sum of its history, kept in tables of its own, and two orders at the same moment cannot spend the same bonus twice.

= For developers =

Hooks change how much a product brings, who takes part and what an order may take from the account. Two functions read and change a balance. All of it is described in the `docs` folder of the repository.

= Logs and diagnostics =

The plugin keeps its own log of errors and warnings and reports problems in Tools > Site Health. WooCommerce > Fluko Rewards > Diagnostics shows recent errors, the log and a debug mode that switches itself off. No personal data, card numbers or API keys are written to the log.

= Privacy =

The plugin sends nothing to other services. Balances with their history and gift cards take part in Tools > Export Personal Data and Erase Personal Data, and the account goes together with the user. While the store keeps the orders of a customer, the bonuses are kept with them. A text for the privacy policy is in Settings > Privacy.

= Source code =

The full source, including the uncompressed JavaScript and SCSS in `assets/src`, is in this plugin and on GitHub: https://github.com/vitaliihura/fluko-rewards-for-woocommerce-pb. To build the assets run `npm ci && npm run build`.

= Fonts =

The settings screens use the Inter and Unbounded fonts, bundled with the plugin and loaded only on its own admin screens. Both are licensed under the SIL Open Font License 1.1: https://openfontlicense.org.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`.
2. Activate it through the Plugins screen.
3. Open WooCommerce > Fluko Rewards, set the percent and turn the bonuses on. Until then nothing changes in the store.

== Frequently Asked Questions ==

= What are the requirements? =

WordPress 6.7, WooCommerce 10.0 and PHP 8.1 or newer.

= Do orders made before the plugin bring bonuses? =

No. Bonuses count from the orders placed after you turn them on. To thank earlier customers, add a sum by hand or load a file.

= Can guests collect bonuses? =

Bonuses need an account, a guest sees a note about it with a link. Gift cards work for guests too.

= What if a customer returns a product after spending its bonuses? =

The balance can go below zero. The customer pays nothing, the next purchases cover the difference.

= Can I bring balances from another plugin? =

Yes. Prepare a CSV with two columns, email and balance, and load it in the Accounts tab. The customers must have accounts in the store already.

= Does it work with several currencies? =

Bonuses follow the main currency of the store. Orders in another currency neither bring nor take them.

= How are bonuses and gift cards taxed? =

A payment with bonuses is a discount on the products. A gift card is a way to pay, the order keeps its full price and tax. A card itself is sold without tax. The rules differ between countries, so ask your accountant before you sell gift cards.

= Can my theme change the storefront markup? =

Yes. Copy a file from the plugin `templates` folder to `yourtheme/fluko/rewards/` and edit the copy. WooCommerce > Status warns about copies that are out of date.

= What happens when I delete the plugin? =

Balances and cards stay in the database unless you tick Delete everything together with the plugin in the settings.

== Screenshots ==

1. The bonus section in My account: the balance, the dates and the history.
2. The product page shows what the purchase brings.
3. The cart: paying a part with bonuses and a gift card.
4. Settings: percent, limit, term and rewards without a purchase.
5. The account of a customer with the history and a correction by hand.
6. All accounts with search and balances in a file.
7. A gift card on the product page and the email with its code.

== Changelog ==

= 1.0.0 =
* First release.
