/**
 * The bonus field, the gift cards and the bonuses of the order in the Cart
 * and Checkout blocks.
 */
import {
    ExperimentalDiscountsMeta,
    ExperimentalOrderMeta,
    extensionCartUpdate,
    registerCheckoutFilters,
} from '@woocommerce/blocks-checkout';
import { Button, TextInput } from '@woocommerce/blocks-components';
import { getSetting } from '@woocommerce/settings';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

const NAMESPACE = 'fluko-rewards';
const COUPON = 'fluko-rewards';
// The shop chooses how its bonuses are called.
const {
    name: NAME = '',
    earnLabel = '',
    hint,
} = getSetting(`${NAMESPACE}_data`, {});

/**
 * Sends a change of the cart and remembers whether it is on its way or lost.
 */
const useChange = () => {
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);

    const send = async (data) => {
        setBusy(true);
        setFailed(false);

        try {
            await extensionCartUpdate({ namespace: NAMESPACE, data });
        } catch {
            setFailed(true);
        } finally {
            setBusy(false);
        }
    };

    return { busy, failed, send };
};

const Message = ({ failed, children }) => (
    <p className="fluko-rewards-spend__message" role="status">
        {failed
            ? __(
                  'The change was not saved. Please try again.',
                  'fluko-rewards-for-woocommerce'
              )
            : children}
    </p>
);

const Spend = ({ extensions }) => {
    const {
        balance = '',
        allowed = '',
        max = '',
        used = '',
        message = '',
    } = extensions?.[NAMESPACE] || {};
    const [amount, setAmount] = useState(max);
    const { busy, failed, send } = useChange();

    // Another quantity or coupon changes the limit.
    useEffect(() => setAmount(max), [max]);

    if (!balance) {
        return null;
    }

    return (
        <div
            className="wc-block-components-totals-wrapper fluko-rewards-spend"
            data-fluko-style="theme"
        >
            <p className="fluko-rewards-spend__title">
                {sprintf(
                    /* translators: 1: the name of the bonuses, for example "Bonuses" or "Cashback", 2: number. */
                    __(
                        '%1$s on your account: %2$s',
                        'fluko-rewards-for-woocommerce'
                    ),
                    NAME,
                    balance
                )}
            </p>
            {used ? (
                <div className="fluko-rewards-spend__row">
                    <span className="fluko-rewards-spend__used">
                        {sprintf(
                            /* translators: %s: number of bonuses. */
                            __(
                                'Used on this order: %s',
                                'fluko-rewards-for-woocommerce'
                            ),
                            used
                        )}
                    </span>
                    <button
                        type="button"
                        className="fluko-rewards-spend__remove"
                        disabled={busy}
                        onClick={() => send({ amount: '0' })}
                    >
                        {__('Remove', 'fluko-rewards-for-woocommerce')}
                    </button>
                </div>
            ) : (
                <form
                    className="fluko-rewards-spend__row"
                    onSubmit={(event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        send({ amount });
                    }}
                >
                    <TextInput
                        id="fluko-rewards-amount"
                        className="fluko-rewards-spend__input"
                        inputMode="decimal"
                        autoComplete="off"
                        label={sprintf(
                            /* translators: %s: number of bonuses. */
                            __('Use up to %s', 'fluko-rewards-for-woocommerce'),
                            allowed
                        )}
                        value={amount}
                        onChange={setAmount}
                    />
                    <Button
                        type="submit"
                        variant="outlined"
                        className="fluko-rewards-spend__button"
                        disabled={busy}
                    >
                        {__('Apply', 'fluko-rewards-for-woocommerce')}
                    </Button>
                </form>
            )}
            <Message failed={failed}>{message}</Message>
        </div>
    );
};

const Cards = ({ extensions }) => {
    const {
        cards_open: open = false,
        cards = [],
        cards_message: message = '',
    } = extensions?.[NAMESPACE] || {};
    const [code, setCode] = useState('');
    const { busy, failed, send } = useChange();

    // The card is in the list now, the field is free for the next one.
    useEffect(() => setCode(''), [cards.length]);

    if (!open) {
        return null;
    }

    return (
        <div
            className="wc-block-components-totals-wrapper fluko-rewards-spend fluko-rewards-cards"
            data-fluko-style="theme"
        >
            {cards.map(({ id, label, amount, left }) => (
                <div
                    key={id}
                    className="fluko-rewards-spend__row fluko-rewards-cards__card"
                >
                    <span className="fluko-rewards-spend__used">
                        {label}: {amount}
                        {left && (
                            <small className="fluko-rewards-cards__left">
                                {sprintf(
                                    /* translators: %s: sum of money. */
                                    __(
                                        'Left on the card: %s',
                                        'fluko-rewards-for-woocommerce'
                                    ),
                                    left
                                )}
                            </small>
                        )}
                    </span>
                    <button
                        type="button"
                        className="fluko-rewards-spend__remove"
                        aria-label={sprintf(
                            /* translators: %s: name of the card. */
                            __('Remove: %s', 'fluko-rewards-for-woocommerce'),
                            label
                        )}
                        disabled={busy}
                        onClick={() => send({ drop: id })}
                    >
                        {__('Remove', 'fluko-rewards-for-woocommerce')}
                    </button>
                </div>
            ))}
            <details className="fluko-rewards-cards__more">
                <summary className="fluko-rewards-cards__summary">
                    {cards.length
                        ? __(
                              'Add another gift card',
                              'fluko-rewards-for-woocommerce'
                          )
                        : __(
                              'Have a gift card?',
                              'fluko-rewards-for-woocommerce'
                          )}
                </summary>
                <form
                    className="fluko-rewards-spend__row"
                    onSubmit={(event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        send({ card: code });
                    }}
                >
                    <TextInput
                        id="fluko-rewards-card"
                        className="fluko-rewards-spend__input"
                        autoComplete="off"
                        autoCapitalize="characters"
                        label={__(
                            'Code of the card',
                            'fluko-rewards-for-woocommerce'
                        )}
                        value={code}
                        onChange={setCode}
                    />
                    <Button
                        type="submit"
                        variant="outlined"
                        className="fluko-rewards-spend__button"
                        disabled={busy}
                    >
                        {__('Apply', 'fluko-rewards-for-woocommerce')}
                    </Button>
                </form>
            </details>
            <Message failed={failed}>{message}</Message>
        </div>
    );
};

const Earn = ({ extensions, context }) => {
    const { earn = '' } = extensions?.[NAMESPACE] || {};

    if (!earn) {
        return null;
    }

    return (
        <div
            className="wc-block-components-totals-wrapper fluko-rewards-earn-block"
            data-fluko-style="theme"
        >
            <div className="wc-block-components-totals-item">
                <span className="wc-block-components-totals-item__label">
                    {earnLabel}
                </span>
                <span className="wc-block-components-totals-item__value">
                    +{earn}
                </span>
            </div>
            {hint && (
                <p className="fluko-rewards-earn__hint">
                    {hint.text} {/* The checkout has a login of its own. */}
                    {context !== 'woocommerce/checkout' && (
                        <a href={hint.url}>{hint.link}</a>
                    )}
                </p>
            )}
        </div>
    );
};

registerPlugin('fluko-rewards', {
    render: () => (
        <>
            <ExperimentalDiscountsMeta>
                <Spend />
                <Cards />
            </ExperimentalDiscountsMeta>
            <ExperimentalOrderMeta>
                <Earn />
            </ExperimentalOrderMeta>
        </>
    ),
    scope: 'woocommerce-checkout',
});

registerCheckoutFilters(NAMESPACE, {
    // The totals list coupons by code, which means nothing to a customer.
    coupons: (coupons) =>
        coupons.map((coupon) =>
            coupon.code === COUPON
                ? {
                      ...coupon,
                      label: NAME,
                  }
                : coupon
        ),
    showRemoveCouponNotice: (show, extensions, args) =>
        args?.couponCode === COUPON ? false : show,
});
