const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const vm = require('node:vm');

const source = readFileSync(resolve(__dirname, '../../app/public/assets/js/kwh-calculator.js'), 'utf8');

function element(id, dataset = {}) {
    const listeners = new Map();
    const attributes = new Map();
    return {
        id,
        dataset,
        value: '',
        textContent: '',
        hidden: true,
        focused: false,
        addEventListener(type, listener) { listeners.set(type, listener); },
        dispatch(type, data) { listeners.get(type)(data); },
        setAttribute(name, value) { attributes.set(name, value); },
        getAttribute(name) { return attributes.get(name); },
        removeAttribute(name) { attributes.delete(name); },
        focus() { this.focused = true; },
    };
}

function calculator(locale) {
    const form = element('kwh-calculator', { ambiguousError: 'Ambiguous number. Decimal separator: {decimal}' });
    const total = element('kwh-bill-total');
    const consumption = element('kwh-consumption');
    const totalError = element('kwh-total-error', { invalidError: 'Invalid total' });
    const consumptionError = element('kwh-consumption-error', { invalidError: 'Invalid consumption' });
    const result = element('kwh-result', { result: '{price} €/kWh' });
    const link = element('kwh-app-link');
    const example = element('kwh-load-example');
    const elements = new Map(
        [form, total, consumption, totalError, consumptionError, result, link, example].map(node => [node.id, node]),
    );

    vm.runInNewContext(source, {
        document: { documentElement: { lang: locale }, getElementById: id => elements.get(id) },
    });

    return {
        total,
        consumption,
        totalError,
        consumptionError,
        result,
        link,
        submit(amount, kwh) {
            total.value = amount;
            consumption.value = kwh;
            let prevented = false;
            form.dispatch('submit', { preventDefault() { prevented = true; } });
            assert.equal(prevented, true);
        },
        edit(input, value) {
            input.value = value;
            form.dispatch('input', { target: input });
        },
    };
}

test('a separator that can group thousands is flagged in Dutch and German bills', () => {
    for (const locale of ['nl', 'de']) {
        const { consumption, consumptionError, result, link, submit, edit } = calculator(locale);

        submit('1060', '3.500');
        assert.equal(result.textContent, '');
        assert.equal(link.hidden, true);
        assert.equal(consumption.focused, true);
        assert.equal(consumption.getAttribute('aria-invalid'), 'true');
        assert.equal(consumption.getAttribute('aria-describedby'), 'kwh-number-format kwh-consumption-error');
        assert.equal(consumptionError.textContent, 'Ambiguous number. Decimal separator: ,');
        assert.equal(consumptionError.hidden, false);

        edit(consumption, '3 500');
        assert.equal(consumptionError.hidden, true);
        assert.equal(consumption.getAttribute('aria-describedby'), 'kwh-number-format');
        assert.equal(consumption.getAttribute('aria-invalid'), undefined);
        submit('1060', '3 500');
        assert.equal(result.textContent, '0,303 €/kWh');
        assert.equal(link.hidden, false);
    }
});

test('English grouping is ambiguous, while native decimals and an unambiguous alternative still work', () => {
    const english = calculator('en');
    english.submit('1,060', '3500');
    assert.equal(english.totalError.textContent, 'Ambiguous number. Decimal separator: .');
    assert.equal(english.result.textContent, '');
    english.submit('1 060,50', '3 500.5');
    assert.equal(english.result.textContent, '0.303 €/kWh');

    const dutch = calculator('nl');
    dutch.submit('0,234', '0.001');
    assert.equal(dutch.result.textContent, '234,000 €/kWh');
});
