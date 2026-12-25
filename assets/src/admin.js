/**
 * Settings screen behaviour. Plain DOM, no dependencies.
 */
import './admin.scss';

// The purchase the hints count with, the same as in SettingsPage.php.
const EXAMPLE = 500;

/**
 * The unsaved changes counter in the save bar and the examples in the hints.
 *
 * @param {HTMLFormElement} form The settings form.
 */
function settingsForm(form) {
    const status = form.querySelector('[data-fluko-dirty]');
    const bar = form.querySelector('.fluko-admin__savebar');
    const fields = Array.from(form.elements).filter(
        (el) => el.name && el.type !== 'hidden'
    );
    const value = (el) =>
        el.type === 'checkbox' ? String(el.checked) : el.value;
    const initial = new Map(fields.map((el) => [el, value(el)]));

    const update = () => {
        const count = fields.filter(
            (el) => initial.get(el) !== value(el)
        ).length;

        bar.dataset.flukoState = count === 0 ? 'clean' : 'dirty';
        // One phrase for any number: Ukrainian and Russian plurals need more than two forms.
        status.textContent =
            count === 0
                ? status.dataset.clean
                : status.dataset.many.replace('%d', count);
        status.classList.toggle('fluko-status--ok', count === 0);
        status.classList.toggle('fluko-status--warning', count > 0);

        form.querySelectorAll('[data-fluko-rewards-example]').forEach((el) => {
            const percent = document.getElementById(el.htmlFor.value);

            if (percent.checkValidity()) {
                el.textContent = String(
                    Math.round(EXAMPLE * Number(percent.value)) / 100
                );
            }
        });
    };

    form.addEventListener('input', update);
    // The browser may bring back typed values after a reload.
    window.addEventListener('pageshow', update);
}

document
    .querySelectorAll('[data-fluko-rewards-settings]')
    .forEach(settingsForm);
