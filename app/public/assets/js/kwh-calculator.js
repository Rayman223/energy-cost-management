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

    function parseDecimal(value) {
        const input = value.trim();
        // Spaces may group thousands. Either a comma or a point marks decimals.
        const decimal = /^(?:(?:\d+|\d{1,3}(?:[ \u00a0\u202f]\d{3})+)(?:[.,]\d+)?|[.,]\d+)$/;
        if (!decimal.test(input)) return NaN;

        return Number(input.replace(/[ \u00a0\u202f]/g, '').replace(',', '.'));
    }

    function showFieldError(input, error, invalid) {
        error.hidden = !invalid;
        if (invalid) {
            input.setAttribute('aria-invalid', 'true');
        } else {
            input.removeAttribute('aria-invalid');
        }
    }

    function clearResult() {
        result.textContent = '';
        appLink.hidden = true;
    }

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        clearResult();

        const amount = parseDecimal(total.value);
        const kwh = parseDecimal(consumption.value);
        const invalidTotal = !Number.isFinite(amount);
        const invalidConsumption = !Number.isFinite(kwh) || kwh <= 0;
        showFieldError(total, totalError, invalidTotal);
        showFieldError(consumption, consumptionError, invalidConsumption);

        if (invalidTotal || invalidConsumption) {
            (invalidTotal ? total : consumption).focus();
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
