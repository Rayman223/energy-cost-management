const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const vm = require('node:vm');

const root = resolve(__dirname, '../..');
// Exécuter l'initialisation et le rendu électricité, sans les autres widgets et leurs fetch.
const source = readFileSync(resolve(root, 'app/public/assets/js/dashboard.js'), 'utf8');
const boundary = source.indexOf('// ── Récapitulatif annuel');
assert.ok(boundary > 0);
const electricitySource = source.slice(0, boundary);

function runElectricityDashboard(locale, data, fetchMonth, currency = 'EUR') {
  const catalog = JSON.parse(execFileSync('php', ['-r',
    'echo json_encode(require $argv[1]);', resolve(root, `app/translations/${locale}.php`),
  ], { encoding: 'utf8' }));
  const nodes = new Map();
  for (const id of ['cost-content', 'nav-label', 'nav-prev', 'nav-next']) {
    nodes.set(id, { innerHTML: '', style: {}, addEventListener(event, listener) { this[event] = listener; } });
  }
  vm.runInNewContext(electricitySource, {
    document: { getElementById: id => nodes.get(id) || null },
    fetch: fetchMonth,
    window: {
      APP_LOCALE: locale, APP_CURRENCY: currency, __I18N__: catalog,
      __INIT_COST__: data, __INIT_YEAR__: 2026, __INIT_MONTH__: 6,
    },
  });
  return { nodes, catalog };
}

function render(locale, weighting = 'standard_profile', comparison = {}, energyAmount = 2.16, contractOverrides = {}) {
  const data = {
    available: true, days: 1, dynamic_days: 1, resolution: 'monthly',
    tariff_name: 'Belpex', load_weighting: weighting, monthly_partial: true,
    deltas: { prelev_jour: 4 },
    monthly_prices: [{
      month: '2026-06', weighting, partial: true,
      profile_code: weighting === 'standard_profile' ? 'RLP0N' : null,
    }],
    cost: {
      total: energyAmount, energy_total: energyAmount, htva: energyAmount / 1.06, vat_rate: 6,
      lines: [{ key: 'energy_dynamic', group: 'energy', kind: 'energy_flat', amount: energyAmount, quantity: 4, rate: energyAmount / 4 }],
    },
    dynamic: {
      available: true, is_simulation: true,
      resolution: 'quarter', resolution_requested: 'quarter',
      cost: { total: 1.31 }, energy_dynamic: 1.31, matched_kwh: 4, coverage_pct: 100,
      ...comparison,
    },
    ...contractOverrides,
  };
  const { nodes, catalog } = runElectricityDashboard(locale, data);
  const html = nodes.get('cost-content').innerHTML;
  const split = html.indexOf('<details class="dynamic-simulation');
  assert.ok(split > 0, 'Le comparatif doit être une simulation repliée');
  return { contract: html.slice(0, split), simulation: html.slice(split), catalog };
}

test('Les prix par plage suivent le mois affiché et conservent le prix global', async () => {
  const commonCost = { total: 32, net_cost_per_kwh: 0.32, lines: [] };
  const { nodes, catalog } = runElectricityDashboard('en', {
    available: true, days: 15,
    cost: { ...commonCost, net_cost_per_kwh_by_register: { t1: 0.32, t2: null }, register_costs_prorated: true },
  }, async url => {
    assert.equal(url, 'api?action=month_cost&year=2026&month=5');
    return { json: async () => ({ available: true, days: 31, cost: commonCost }) };
  }, 'CHF');
  const content = nodes.get('cost-content');
  const global = 'i.e. 0.3200 CHF/kWh all-in';
  const t1 = 'Peak (T1) · 0.3200 CHF/kWh';
  const t2 = 'Off-peak (T2) · —';
  assert.ok(content.innerHTML.includes(global));
  assert.ok(content.innerHTML.indexOf(t1) > content.innerHTML.indexOf(global));
  assert.ok(content.innerHTML.indexOf(t2) > content.innerHTML.indexOf(t1));
  assert.ok(content.innerHTML.includes(catalog['dash.total.register_rate_indexed_hint']));

  nodes.get('nav-prev').click();
  await new Promise(setImmediate);
  assert.ok(content.innerHTML.includes(global));
  assert.ok(!content.innerHTML.includes(t1));
  assert.ok(!content.innerHTML.includes(t2));

  nodes.get('nav-next').click();
  assert.ok(content.innerHTML.includes(t1));
  assert.ok(content.innerHTML.includes(t2));
});

for (const locale of ['fr', 'en', 'de', 'nl']) {
  test(`${locale}: RLP et mois provisoire auprès du variable, résolution auprès de la simulation`, () => {
    const { contract, simulation, catalog } = render(locale);
    assert.ok(contract.includes(catalog['dash.cost.energy_variable']));
    assert.ok(contract.includes(catalog['dash.dynamic.weighting_standard_profile']));
    assert.ok(contract.includes(catalog['dash.dynamic.monthly_provisional']));
    assert.ok(contract.includes('RLP0N'));
    assert.ok(!simulation.includes('RLP0N'));
    assert.ok(simulation.includes(catalog['dash.dynamic.resolution_quarter']));
    assert.ok(!contract.includes('energy_dynamic'));
    assert.ok(!contract.includes(catalog['dash.warn.monthly_prices_unavailable']));
    assert.doesNotMatch(simulation, /<details\b[^>]*\bopen(?:\s|=|>)/);
  });

  test(`${locale}: le total est signalé comme provisoire auprès du coût contractuel`, () => {
    const key = 'dash.warn.monthly_prices_unavailable';
    const { contract, simulation, catalog } = render(locale, null, { available: false }, 0, {
      resolution: null,
      dynamic_days: 0,
      dynamic_unavailable_reason: 'MISSING_MARKET_PRICES_TECHNICAL_REASON',
      dynamic_unavailable_reason_key: key,
      cost: {
        total: 15, htva: 14.15, vat_rate: 6, vat_included: 0.85,
        lines: [{
          key: 'distribution', group: 'distribution', kind: 'per_kwh', amount: 15, quantity: 150, rate: 0.1,
        }],
      },
    });
    assert.ok(catalog[key]);
    assert.ok(contract.includes(catalog[key]));
    assert.ok(contract.includes(catalog['dash.cost.total_incl_vat']));
    assert.ok(!contract.includes(catalog['dash.cost.energy_variable']));
    assert.ok(!contract.includes('MISSING_MARKET_PRICES_TECHNICAL_REASON'));
    assert.ok(!simulation.includes(catalog[key]));
  });

  for (const weighting of ['actual_load', 'baseload']) {
    test(`${locale}: repli mensuel ${weighting} explicitement estimé`, () => {
      const { contract, simulation, catalog } = render(locale, weighting);
      assert.ok(contract.includes(catalog[`dash.dynamic.weighting_${weighting}`]));
      assert.ok(contract.includes('cost-formula-note--fallback'));
      assert.ok(!simulation.includes(catalog[`dash.dynamic.weighting_${weighting}`]));
    });
  }

  for (const weighting of ['standard_profile', 'actual_load', 'baseload']) {
    test(`${locale}: informations mensuelles conservées avec une énergie nulle (${weighting})`, () => {
      const { contract, catalog } = render(locale, weighting, {}, 0);
      assert.ok(contract.includes(catalog['dash.cost.energy_variable']));
      assert.ok(contract.includes(catalog[`dash.dynamic.weighting_${weighting}`]));
      assert.ok(contract.includes(catalog['dash.dynamic.monthly_provisional']));
    });
  }

  for (const [reason, key] of [
    ['readings_not_quarter', 'dash.dynamic.resolution_fallback_readings'],
    ['no_quarter_prices', 'dash.dynamic.resolution_fallback_prices'],
  ]) {
    test(`${locale}: motif de repli horaire ${reason}`, () => {
      const { contract, simulation, catalog } = render(locale, 'standard_profile', {
        resolution: 'hourly', resolution_fallback: reason,
      });
      assert.ok(simulation.includes(catalog[key]));
      assert.ok(!contract.includes(catalog[key]));
    });
  }

  test(`${locale}: comparatif indisponible conservé comme simulation`, () => {
    const { simulation, catalog } = render(locale, 'standard_profile', {
      available: false, reason_key: 'dash.reason.dynamic_not_configured',
    });
    assert.ok(simulation.includes(catalog['dash.dynamic.simulation_title']));
    assert.ok(simulation.includes(catalog['dash.reason.dynamic_not_configured']));
    assert.ok(!simulation.includes('RLP0N'));
  });
}
