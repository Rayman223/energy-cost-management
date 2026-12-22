const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const vm = require('node:vm');

const scripts = resolve(__dirname, '../../app/public/assets/js');
const timezoneSource = readFileSync(resolve(scripts, 'tz.js'), 'utf8');
const meterReadingsSource = readFileSync(resolve(scripts, 'meter-readings.js'), 'utf8');

async function submitReading(prefix, indexId, defaultReadingAtUtc, { date = '2026-10-25', time = '02:30' } = {}) {
    const feedback = {};
    const elements = {
        'meter-data': { textContent: JSON.stringify({ timezone: 'Europe/Brussels', defaultReadingAtUtc }) },
        [`${prefix}-date`]: { defaultValue: '2026-10-25', value: date, addEventListener() {} },
        [`${prefix}-time`]: { defaultValue: '02:30', value: time },
        [`${prefix}-btn`]: { textContent: 'Save', setAttribute() {}, removeAttribute() {}, addEventListener(type, fn) { this[type] = fn; } },
        [`${prefix}-feedback`]: feedback,
    };
    for (const id of [
        'electricity-import_t1', 'electricity-import_t2', 'electricity-export_t1',
        'electricity-export_t2', 'electricity-production', 'battery-charge', 'battery-discharge',
        indexId,
    ]) {
        elements[id] = { id, value: id === indexId ? '12' : '', addEventListener() {} };
    }
    const submitted = [];
    const context = vm.createContext({
        document: { getElementById: id => elements[id] ?? null, querySelector: () => null },
        window: {}, afterPageUpdate: fn => fn(), AbortController, setTimeout, clearTimeout,
        async fetch(url, options) {
            if (options?.method === 'POST') {
                submitted.push(JSON.parse(options.body).reading_at);
                return { ok: true, json: async () => ({ ok: true }) };
            }
            const items = submitted.map(at => ({ reading_at: at.replace('T', ' ').slice(0, -1) }));
            return { ok: true, json: async () => ({ items }) };
        },
    });
    vm.runInContext(timezoneSource, context);
    vm.runInContext(meterReadingsSource, context);

    await elements[`${prefix}-btn`].click();
    assert.equal(submitted.length, 1);
    assert.equal(feedback.textContent, '✓ Saved.');
    return submitted[0];
}

test('all reading forms preserve the prefilled instant during the repeated hour', async () => {
    for (const [prefix, indexId] of Object.entries({
        electricity: 'electricity-import_t1',
        gas: 'gas-value',
        water: 'water-value',
        battery: 'battery-charge',
    })) {
        assert.equal(await submitReading(prefix, indexId, '2026-10-25 00:30:00'), '2026-10-25T00:30:00Z');
        assert.equal(await submitReading(prefix, indexId, '2026-10-25 01:30:00'), '2026-10-25T01:30:00Z');
    }
});

test('editing the date or time converts the edited fields and sends explicit UTC', async () => {
    const defaultUtc = '2026-10-25 00:30:00';
    assert.equal(await submitReading('gas', 'gas-value', defaultUtc, { date: '2026-10-24' }), '2026-10-24T00:30:00Z');
    assert.equal(await submitReading('gas', 'gas-value', defaultUtc, { time: '03:15' }), '2026-10-25T02:15:00Z');
});
