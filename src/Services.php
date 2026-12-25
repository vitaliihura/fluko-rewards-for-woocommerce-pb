<?php

declare(strict_types=1);

namespace Fluko\Rewards;

use Fluko\Rewards\Kernel\Admin\AdminUi;
use Fluko\Rewards\Kernel\Admin\Diagnostics;
use Fluko\Rewards\Kernel\Container;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Kernel;
use Fluko\Rewards\Kernel\Log\DebugMode;
use Fluko\Rewards\Kernel\Log\Logger;
use Fluko\Rewards\Kernel\Module;
use Fluko\Rewards\Kernel\PluginInfo;
use Fluko\Rewards\Kernel\Privacy;
use Fluko\Rewards\Kernel\SafeMode;

defined('ABSPATH') || exit;

/**
 * Every service of the plugin and the order modules start in. Adding a
 * feature means one factory here and one line in modules().
 */
final class Services
{
    public static function container(string $file): Container
    {
        $info = new PluginInfo(
            file: $file,
            version: VERSION,
            slug: 'fluko-rewards-for-woocommerce',
            name: 'Fluko Rewards for WooCommerce',
            capability: 'manage_woocommerce',
            woo: true,
            settingsPage: Admin\SettingsPage::SLUG,
        );

        $c = new Container();

        Kernel::register($c, $info, logKeys: []);

        // The kernel text about the log, followed by what the plugin keeps.
        $c->set(Privacy::class, static fn() => new Privacy($info, Infrastructure\Privacy\PersonalData::policy(...)));
        $c->set(Infrastructure\Privacy\PersonalData::class, static fn(Container $c) => new Infrastructure\Privacy\PersonalData(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
            $c->get(Infrastructure\Ledger\Accounts::class),
            $c->get(Infrastructure\Ledger\Expiry::class),
            $c->get(Infrastructure\Orders\Statement::class),
            $c->get(Infrastructure\Cards\Cards::class),
        ));
        $c->set(Infrastructure\Schema\Migrator::class, static fn(Container $c) => new Infrastructure\Schema\Migrator(
            $c->get(Logger::class),
        ));
        $c->set(Admin\SettingsPage::class, static fn(Container $c) => new Admin\SettingsPage(
            $c->get(PluginInfo::class),
            $c->get(AdminUi::class),
            $c->get(SafeMode::class),
            $c->get(Diagnostics::class),
            $c->get(Admin\AccountsTab::class),
            $c->get(Admin\CardsTab::class),
        ));
        $c->set(Frontend\TemplateLoader::class, static fn(Container $c) => new Frontend\TemplateLoader(
            $c->get(PluginInfo::class),
        ));
        $c->set(Infrastructure\Cart\SpendOffer::class, static fn(Container $c) => new Infrastructure\Cart\SpendOffer(
            $c->get(Infrastructure\Cart\CartBonuses::class),
        ));
        $c->set(Infrastructure\Cart\EarnOffer::class, static fn(Container $c) => new Infrastructure\Cart\EarnOffer(
            $c->get(Infrastructure\Orders\Rules::class),
        ));
        $c->set(Frontend\TemplateCopies::class, static fn(Container $c) => new Frontend\TemplateCopies(
            $c->get(Hooks::class),
            $c->get(PluginInfo::class),
            $c->get(Frontend\TemplateLoader::class),
        ));
        $c->set(Frontend\EarnInfo::class, static fn(Container $c) => new Frontend\EarnInfo(
            $c->get(Hooks::class),
            $c->get(Frontend\TemplateLoader::class),
            $c->get(Infrastructure\Cart\EarnOffer::class),
        ));
        $c->set(Frontend\AccountPage::class, static fn(Container $c) => new Frontend\AccountPage(
            $c->get(PluginInfo::class),
            $c->get(Hooks::class),
            $c->get(Frontend\TemplateLoader::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
            $c->get(Infrastructure\Orders\Statement::class),
            $c->get(Infrastructure\Ledger\Expiry::class),
        ));
        $c->set(Infrastructure\Orders\Statement::class, static fn(Container $c) => new Infrastructure\Orders\Statement(
            $c->get(Infrastructure\Ledger\Ledger::class),
            $c->get(Infrastructure\Orders\OrderBonuses::class),
        ));
        $c->set(Infrastructure\Events\Registration::class, static fn(Container $c) => new Infrastructure\Events\Registration(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
        ));
        $c->set(Infrastructure\Events\Reviews::class, static fn(Container $c) => new Infrastructure\Events\Reviews(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
        ));
        $c->set(Frontend\EventInfo::class, static fn(Container $c) => new Frontend\EventInfo(
            $c->get(Hooks::class),
            $c->get(Frontend\TemplateLoader::class),
            $c->get(Infrastructure\Events\Reviews::class),
        ));
        $c->set(Infrastructure\Ledger\Expiry::class, static fn(Container $c) => new Infrastructure\Ledger\Expiry(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
        ));
        $c->set(Infrastructure\Mail\Mailer::class, static fn(Container $c) => new Infrastructure\Mail\Mailer(
            $c->get(PluginInfo::class),
            $c->get(Hooks::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
            $c->get(Infrastructure\Ledger\Expiry::class),
            $c->get(Infrastructure\Cards\Cards::class),
        ));
        $c->set(Infrastructure\Ledger\Accounts::class, static fn() => new Infrastructure\Ledger\Accounts());
        $c->set(Admin\AccountsTab::class, static fn(Container $c) => new Admin\AccountsTab(
            $c->get(PluginInfo::class),
            $c->get(Hooks::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
            $c->get(Infrastructure\Ledger\Accounts::class),
            $c->get(Infrastructure\Orders\Statement::class),
            $c->get(Infrastructure\Ledger\Expiry::class),
            $c->get(Infrastructure\Ledger\Audit::class),
            $c->get(Admin\BalanceFiles::class),
        ));
        $c->set(Admin\BalanceFiles::class, static fn(Container $c) => new Admin\BalanceFiles(
            $c->get(PluginInfo::class),
            $c->get(Hooks::class),
            $c->get(Infrastructure\Ledger\Accounts::class),
            $c->get(Infrastructure\Ledger\Import::class),
        ));
        $c->set(Infrastructure\Ledger\Changes::class, static fn(Container $c) => new Infrastructure\Ledger\Changes(
            $c->get(Infrastructure\Ledger\Ledger::class),
        ));
        $c->set(Infrastructure\Ledger\Import::class, static fn(Container $c) => new Infrastructure\Ledger\Import(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
            $c->get(Infrastructure\Ledger\Changes::class),
        ));
        $c->set(Infrastructure\Ledger\Audit::class, static fn(Container $c) => new Infrastructure\Ledger\Audit(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
            $c->get(Infrastructure\Cards\Cards::class),
            $c->get(Logger::class),
        ));
        $c->set(Admin\OrderBox::class, static fn(Container $c) => new Admin\OrderBox(
            $c->get(PluginInfo::class),
            $c->get(Hooks::class),
            $c->get(AdminUi::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
            $c->get(Infrastructure\Orders\OrderBonuses::class),
            $c->get(Infrastructure\Cards\Cards::class),
        ));
        $c->set(Admin\UserScreens::class, static fn(Container $c) => new Admin\UserScreens(
            $c->get(PluginInfo::class),
            $c->get(Hooks::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
            $c->get(Infrastructure\Ledger\Expiry::class),
        ));
        $c->set(Frontend\SpendField::class, static fn(Container $c) => new Frontend\SpendField(
            $c->get(PluginInfo::class),
            $c->get(Hooks::class),
            $c->get(Frontend\TemplateLoader::class),
            $c->get(Infrastructure\Cart\SpendOffer::class),
            $c->get(Infrastructure\Cards\CardPayment::class),
        ));
        $c->set(Frontend\BlockSpendField::class, static fn(Container $c) => new Frontend\BlockSpendField(
            $c->get(PluginInfo::class),
            $c->get(Hooks::class),
            $c->get(Infrastructure\Cart\SpendOffer::class),
            $c->get(Infrastructure\Cart\EarnOffer::class),
            $c->get(Infrastructure\Cards\CardPayment::class),
        ));
        $c->set(Api\StatusController::class, static fn(Container $c) => new Api\StatusController(
            $c->get(PluginInfo::class),
            $c->get(SafeMode::class),
            $c->get(DebugMode::class),
            $c->get(Logger::class),
        ));
        $c->set(Infrastructure\WooCommerce\Compatibility::class, static fn(Container $c) => new Infrastructure\WooCommerce\Compatibility(
            $c->get(PluginInfo::class),
        ));
        $c->set(Infrastructure\Ledger\Ledger::class, static fn() => new Infrastructure\Ledger\Ledger());
        $c->set(Admin\RuleFields::class, static fn(Container $c) => new Admin\RuleFields($c->get(Hooks::class)));
        $c->set(Infrastructure\Orders\OrderTotals::class, static fn(Container $c) => new Infrastructure\Orders\OrderTotals($c->get(Hooks::class)));
        $c->set(Infrastructure\Orders\ManualOrders::class, static fn(Container $c) => new Infrastructure\Orders\ManualOrders(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Cart\EarnOffer::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
        ));
        $c->set(Infrastructure\Orders\Subscriptions::class, static fn(Container $c) => new Infrastructure\Orders\Subscriptions(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Cart\EarnOffer::class),
        ));
        $c->set(Infrastructure\Orders\Rules::class, static fn() => new Infrastructure\Orders\Rules());
        $c->set(Infrastructure\Orders\OrderBonuses::class, static fn(Container $c) => new Infrastructure\Orders\OrderBonuses(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
        ));
        $c->set(Infrastructure\Cart\CartBonuses::class, static fn(Container $c) => new Infrastructure\Cart\CartBonuses(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Ledger\Ledger::class),
            $c->get(Infrastructure\Cart\UnpaidOrder::class),
        ));
        $c->set(Infrastructure\Cart\CouponSwitch::class, static fn(Container $c) => new Infrastructure\Cart\CouponSwitch(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Cart\CartBonuses::class),
        ));
        $c->set(Infrastructure\Cart\CheckoutBonuses::class, static fn(Container $c) => new Infrastructure\Cart\CheckoutBonuses(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Cart\CartBonuses::class),
            $c->get(Infrastructure\Orders\OrderBonuses::class),
            $c->get(Infrastructure\Cards\CardPayment::class),
            $c->get(Infrastructure\Orders\OrderCards::class),
            $c->get(Infrastructure\Cart\UnpaidOrder::class),
            $c->get(Infrastructure\Cart\EarnOffer::class),
            $c->get(Logger::class),
        ));
        $c->set(Infrastructure\Cart\UnpaidOrder::class, static fn() => new Infrastructure\Cart\UnpaidOrder());
        $c->set(Infrastructure\Cards\Cards::class, static fn() => new Infrastructure\Cards\Cards());
        $c->set(Infrastructure\Cards\CardProduct::class, static fn(Container $c) => new Infrastructure\Cards\CardProduct(
            $c->get(Hooks::class),
            $c->get(Frontend\TemplateLoader::class),
        ));
        $c->set(Infrastructure\Cards\CardIssuer::class, static fn(Container $c) => new Infrastructure\Cards\CardIssuer(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Cards\Cards::class),
        ));
        $c->set(Infrastructure\Cards\CardPayment::class, static fn(Container $c) => new Infrastructure\Cards\CardPayment(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Cards\Cards::class),
            $c->get(Infrastructure\Cart\UnpaidOrder::class),
        ));
        $c->set(Infrastructure\Orders\OrderCards::class, static fn(Container $c) => new Infrastructure\Orders\OrderCards(
            $c->get(Hooks::class),
            $c->get(Infrastructure\Cards\Cards::class),
        ));
        $c->set(Infrastructure\Orders\CardRefunds::class, static fn(Container $c) => new Infrastructure\Orders\CardRefunds(
            $c->get(Hooks::class),
        ));
        $c->set(Frontend\BoughtCards::class, static fn(Container $c) => new Frontend\BoughtCards(
            $c->get(Hooks::class),
            $c->get(Frontend\TemplateLoader::class),
            $c->get(Infrastructure\Cards\Cards::class),
        ));
        $c->set(Admin\CardsTab::class, static fn(Container $c) => new Admin\CardsTab(
            $c->get(PluginInfo::class),
            $c->get(Hooks::class),
            $c->get(Infrastructure\Cards\Cards::class),
            $c->get(Infrastructure\Mail\Mailer::class),
            $c->get(Infrastructure\Ledger\Audit::class),
        ));

        return $c;
    }

    /**
     * @return list<class-string<Module>>
     */
    public static function modules(PluginInfo $info): array
    {
        return [
            ...Kernel::modules($info),
            Infrastructure\Schema\Migrator::class,
            Infrastructure\WooCommerce\Compatibility::class,
            Infrastructure\Orders\OrderBonuses::class,
            Infrastructure\Orders\ManualOrders::class,
            Infrastructure\Orders\OrderTotals::class,
            Infrastructure\Orders\Subscriptions::class,
            Infrastructure\Ledger\Expiry::class,
            Infrastructure\Ledger\Audit::class,
            Infrastructure\Ledger\Import::class,
            Infrastructure\Mail\Mailer::class,
            Infrastructure\Privacy\PersonalData::class,
            Frontend\TemplateCopies::class,
            Infrastructure\Events\Registration::class,
            Infrastructure\Events\Reviews::class,
            Infrastructure\Cart\CartBonuses::class,
            Infrastructure\Cart\CouponSwitch::class,
            Infrastructure\Cards\CardProduct::class,
            Infrastructure\Cards\CardPayment::class,
            Infrastructure\Cards\CardIssuer::class,
            Infrastructure\Orders\OrderCards::class,
            Infrastructure\Orders\CardRefunds::class,
            Infrastructure\Cart\CheckoutBonuses::class,
            Admin\SettingsPage::class,
            Admin\RuleFields::class,
            Admin\AccountsTab::class,
            Admin\BalanceFiles::class,
            Admin\CardsTab::class,
            Admin\OrderBox::class,
            Admin\UserScreens::class,
            Api\StatusController::class,
            Frontend\SpendField::class,
            Frontend\BlockSpendField::class,
            Frontend\EarnInfo::class,
            Frontend\EventInfo::class,
            Frontend\AccountPage::class,
            Frontend\BoughtCards::class,
        ];
    }
}
