/**
 * The bonus and the gift card fields on the classic cart and checkout pages.
 * The server draws them; the script sends the change and asks WooCommerce to
 * redraw. On the
 * page of a variable product it shows the bonuses of the chosen variation.
 */
import './storefront.scss';

const { url, nonce } = window.flukoRewards || {};
const $ = window.jQuery;
const FIELDS = '[data-fluko-rewards-spend], [data-fluko-rewards-cards]';
let sent = '';

const send = async (field, change) => {
    if (field.getAttribute('aria-busy') === 'true') {
        return;
    }

    field.setAttribute('aria-busy', 'true');

    try {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            body: new URLSearchParams({ nonce, ...change }),
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        sent = field.matches('[data-fluko-rewards-cards]')
            ? '[data-fluko-rewards-cards]'
            : '[data-fluko-rewards-spend]';
        const onCheckout = field.closest('form.checkout') !== null;
        $(document.body).trigger(
            onCheckout ? 'update_checkout' : 'wc_update_cart'
        );
    } catch {
        // The page still shows the old state, so a reload is the way out.
        window.location.reload();
    }
};

document.addEventListener('click', (event) => {
    const button = event.target.closest(
        '[data-fluko-rewards-apply], [data-fluko-rewards-remove], [data-fluko-rewards-add], [data-fluko-rewards-drop]'
    );

    if (!button) {
        return;
    }

    const field = button.closest(FIELDS);
    const value = (selector) => field.querySelector(selector)?.value;

    if (button.matches('[data-fluko-rewards-drop]')) {
        send(field, { drop: button.dataset.flukoRewardsDrop });
    } else if (button.matches('[data-fluko-rewards-add]')) {
        send(field, { card: value('[data-fluko-rewards-code]') });
    } else {
        send(field, { amount: value('[data-fluko-rewards-amount]') ?? '0' });
    }
});

document.addEventListener('keydown', (event) => {
    const input = event.target;

    if (event.key !== 'Enter' || !input.closest?.(FIELDS)) {
        return;
    }

    const isCode = input.matches('[data-fluko-rewards-code]');

    if (isCode || input.matches('[data-fluko-rewards-amount]')) {
        // Enter would place the order: the field is inside the checkout form.
        event.preventDefault();
        send(
            input.closest(FIELDS),
            isCode ? { card: input.value } : { amount: input.value }
        );
    }
});

// WooCommerce has replaced the field, so the focus goes to what can be used next.
$(document.body).on('updated_checkout updated_cart_totals', () => {
    if (sent) {
        const field = document.querySelector(sent);
        sent = '';
        (
            field?.querySelector('details[open] input') ||
            field?.querySelector('button, summary')
        )?.focus({ preventScroll: true });
    }
});

const initial = new WeakMap();

const showEarn = (form, text) => {
    const line = form.querySelector('[data-fluko-rewards-earn]');
    const target = line?.querySelector('[data-fluko-rewards-earn-text]');

    if (!target) {
        return;
    }

    if (!initial.has(line)) {
        initial.set(line, target.textContent);
    }

    // Without a chosen variation the line goes back to the best offer.
    target.textContent = text ?? initial.get(line);
    line.hidden = target.textContent === '';
};

$(document.body)
    .on('found_variation', '.variations_form', (event, variation) =>
        showEarn(event.currentTarget, variation.fluko_rewards_earn || '')
    )
    .on('reset_data', '.variations_form', (event) =>
        showEarn(event.currentTarget)
    );

// The newer add to cart block sends no event, it only keeps the id of the
// chosen variation in a hidden field.
document.querySelectorAll('[data-fluko-rewards-variations]').forEach((line) => {
    const form = line.closest('form[data-wp-interactive]');
    const chosen = form?.querySelector('input[name="variation_id"]');

    if (chosen) {
        const texts = JSON.parse(line.dataset.flukoRewardsVariations);
        new window.MutationObserver(() =>
            showEarn(form, texts[chosen.value])
        ).observe(chosen, { attributeFilter: ['value'] });
    }
});
