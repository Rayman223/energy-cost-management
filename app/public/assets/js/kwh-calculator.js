'use strict';

(() => {
    const form = document.getElementById('kwh-calculator');
    if (!form) return;

    const total = document.getElementById('kwh-bill-total');
    const consumption = document.getElementById('kwh-consumption');
    const totalError = document.getElementById('kwh-total-error');
    const consumptionError = document.getElementById('kwh-consumption-error');
    const result = document.getElementById('kwh-result');
    const appLink = document.getElementById('kwh-app-link');
    const locale = document.documentElement.lang;
    const priceFormat = new Intl.NumberFormat(locale, {
        minimumFractionDigits: 3,
        maximumFractionDigits: 3,
    });
    const separators = priceFormat.formatToParts(12345.6);
    const groupSeparator = separators.find(part => part.type === 'group')?.value;
    const decimalSeparator = separators.find(part => part.type === 'decimal').value;

    function parseDecimal(input) {
        // Spaces may group thousands. Either a comma or a point marks decimals.
        const decimal = /^(?:(?:\d+|\d{1,3}(?:[ \u00a0\u202f]\d{3})+)(?:[.,]\d+)?|[.,]\d+)$/;
        if (!decimal.test(input)) return NaN;

        return Number(input.replace(/[ \u00a0\u202f]/g, '').replace(',', '.'));
    }

    function showFieldError(input, error, invalid) {
        error.hidden = !invalid;
        if (invalid) {
            input.setAttribute('aria-invalid', 'true');
            input.setAttribute('aria-describedby', 'kwh-number-format ' + error.id);
        } else {
            input.removeAttribute('aria-invalid');
            input.setAttribute('aria-describedby', 'kwh-number-format');
        }
    }

    function readField(input, error, allowZero) {
        const raw = input.value.trim();
        // A single punctuation mark with three trailing digits can also group thousands.
        const ambiguous = /^[1-9]\d{0,2}[.,]\d{3}$/.test(raw) && raw[raw.length - 4] === groupSeparator;
        const value = parseDecimal(raw);
        const invalid = ambiguous || !Number.isFinite(value) || (!allowZero && value === 0);
        error.textContent = ambiguous
            ? form.dataset.ambiguousError.replace('{decimal}', decimalSeparator)
            : error.dataset.invalidError;
        showFieldError(input, error, invalid);

        return invalid ? NaN : value;
    }

    function clearResult() {
        result.textContent = '';
        appLink.hidden = true;
    }

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        clearResult();

        const amount = readField(total, totalError, true);
        const kwh = readField(consumption, consumptionError, false);

        if (Number.isNaN(amount) || Number.isNaN(kwh)) {
            (Number.isNaN(amount) ? total : consumption).focus();
            return;
        }

        const price = amount / kwh;
        if (!Number.isFinite(price)) {
            result.textContent = result.dataset.error;
            return;
        }

        result.textContent = result.dataset.result.replace('{price}', priceFormat.format(price));
        appLink.hidden = false;
    });

    form.addEventListener('input', (event) => {
        clearResult();
        if (event.target === total) showFieldError(total, totalError, false);
        if (event.target === consumption) showFieldError(consumption, consumptionError, false);
    });

    document.getElementById('kwh-load-example').addEventListener('click', () => {
        // Use the ungrouped integers so the example also works in comma-grouping locales.
        total.value = total.dataset.example;
        consumption.value = consumption.dataset.example;
        form.requestSubmit();
    });

    form.hidden = false;
})();
