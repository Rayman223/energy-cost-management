const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const vm = require('node:vm');

const root = resolve(__dirname, '../..');
// Exécuter les trois blocs de navigation des coûts sans les autres widgets et leurs fetch.
const source = readFileSync(resolve(root, 'app/public/assets/js/dashboard.js'), 'utf8');
const annualStart = source.indexOf('// ── Récapitulatif annuel');
const gasStart = source.indexOf('// ── Gas cost navigation');
const clockStart = source.indexOf('// ── Horloge');
assert.ok(annualStart > 0 && gasStart > annualStart && clockStart > gasStart);
const costNavigationSource = source.slice(0, annualStart) + source.slice(gasStart, clockStart);
const energyPrefixes = ['', 'gas-', 'water-'];

function makeNode() {
  const childrenBySelector = new Map();
  return {
    setAttribute(key, value) { this[key] = value; },
    getAttribute(key) { return this[key]; },
    innerHTML: '', textContent: '', offsetHeight: 320, style: {}, dataset: {}, children: [],
    classList: { toggle() {}, remove() {} },
    addEventListener(event, listener) { this[event] = listener; },
    appendChild(child) { this.children.push(child); },
    querySelector(selector) {
      if (!childrenBySelector.has(selector)) childrenBySelector.set(selector, { textContent: '', classList: this.classList });
      return childrenBySelector.get(selector);
    },
  };
}

test('Le rapport annuel partage une requête en cours quand on revient à la même année', async () => {
  const nodes = new Map([
    'annual-content', 'annual-nav-label', 'annual-nav-prev', 'annual-nav-next',
    'dashboard-annual-amount', 'dashboard-annual-note',
  ].map(id => [id, makeNode()]));
  const pending = [];
  const money = new Intl.NumberFormat('fr', { style: 'currency', currency: 'EUR' });
  const moneySource = source.slice(source.indexOf('const expenseFormats'), source.indexOf('// Prix unitaire'));
  vm.runInNewContext(moneySource + source.slice(annualStart, gasStart), {
    document: { getElementById: id => nodes.get(id) },
    fetch: url => new Promise(resolve => pending.push({ url, resolve })),
    window: { __INIT_YEAR__: 2026 },
    APP_LOCALE: 'fr', APP_CURRENCY: 'EUR',
    tr: key => key, escapeHtml: value => value, reasonHtml: () => '',
  });
  nodes.get('annual-nav-prev').click();
  nodes.get('annual-nav-next').click();
  assert.deepEqual(pending.map(({ url }) => url), [
    'api?action=annual_consumption&year=2026',
    'api?action=annual_consumption&year=2025',
  ]);
  const report = total => ({ ok: true, json: async () => ({ expenses: { total, currency: 'EUR' } }) });
  pending[1].resolve(report(111));
  await new Promise(setImmediate);
  assert.doesNotMatch(nodes.get('annual-content').innerHTML, /111/);
  pending[0].resolve(report(222));
  await new Promise(setImmediate);
  assert.match(nodes.get('annual-content').innerHTML, /222/);
  assert.equal(nodes.get('dashboard-annual-amount').textContent, money.format(222));

  nodes.get('annual-nav-prev').click();
  await new Promise(setImmediate);
  assert.equal(pending.length, 2);
  assert.match(nodes.get('annual-content').innerHTML, /111/);
  assert.equal(nodes.get('dashboard-annual-amount').textContent, money.format(222));

  nodes.get('annual-nav-prev').click();
  pending[2].resolve({ ok: false, status: 503 });
  await new Promise(setImmediate);
  assert.match(nodes.get('annual-content').innerHTML, /dash\.load_error/);

  nodes.get('annual-nav-next').click();
  nodes.get('annual-nav-prev').click();
  assert.equal(pending.length, 4);
  pending[3].resolve(report(333));
  await new Promise(setImmediate);
  assert.match(nodes.get('annual-content').innerHTML, /333/);
});

function runCostDashboard(locale, data, fetchMonth, currency = 'EUR', month = 6) {
  const catalog = JSON.parse(execFileSync('php', ['-r',
    'echo json_encode(require $argv[1]);', resolve(root, `app/translations/${locale}.php`),
  ], { encoding: 'utf8' }));
  const nodes = new Map();
  for (const prefix of energyPrefixes) {
    const panel = 'dashboard-' + (prefix.slice(0, -1) || 'electricity');
    nodes.set(panel, makeNode());
    nodes.set(panel + '-title', { textContent: catalog['meters.energy.' + panel.slice(10)] });
    for (const id of ['cost-status', 'cost-content', 'nav-label', 'nav-prev', 'nav-next', 'mode-month', 'mode-year', 'year-overview-wrap', 'year-overview-grid']) {
      nodes.set(prefix + id, makeNode());
    }
  }
  const window = {
    APP_LOCALE: locale, APP_CURRENCY: currency, __I18N__: catalog,
    __INIT_COST__: data, __INIT_YEAR__: 2026, __INIT_MONTH__: month,
    __INIT_GAS_YEAR__: 2026, __INIT_GAS_MONTH__: month,
    __INIT_WATER_YEAR__: 2026, __INIT_WATER_MONTH__: month,
    scrollY: 0,
    addEventListener(event, listener) { this[event] = listener; },
  };
  const document = {
    documentElement: { clientHeight: 800, style: { overflowAnchor: '' } },
    body: makeNode(),
    getElementById: id => nodes.get(id) || null,
    createElement: makeNode,
  };
  document.body.querySelector('.wrap').offsetHeight = 2400;
  vm.runInNewContext(costNavigationSource, {
    document,
    fetch: fetchMonth, afterPageUpdate: fn => fn(),
    window,
  });
  return { nodes, catalog, window, document };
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
  const { nodes, catalog } = runCostDashboard(locale, data);
  const html = nodes.get('cost-content').innerHTML;
  const split = html.indexOf('<details class="dynamic-simulation');
  assert.ok(split > 0, 'Le comparatif doit être une simulation repliée');
  return { contract: html.slice(0, split), simulation: html.slice(split), catalog };
}

test('Les prix par plage suivent le mois affiché et conservent le prix global', async () => {
  const commonCost = { total: 32, net_cost_per_kwh: 0.32, lines: [] };
  const { nodes, catalog } = runCostDashboard('en', {
    available: true, days: 15,
    cost: { ...commonCost, net_cost_per_kwh_by_register: { t1: 0.32, t2: null }, register_costs_prorated: true },
  }, async url => {
    assert.equal(url, 'api?action=month_cost&year=2026&month=5');
    return { ok: true, json: async () => ({ available: true, days: 31, cost: commonCost }) };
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

for (const [prefix, energy] of [['', 'electricity'], ['gas-', 'gas'], ['water-', 'water']]) {
  test(`La hauteur du détail reste stable pendant le chargement du mois (${energy})`, async () => {
    const requests = new Map();
    const { nodes, catalog } = runCostDashboard('en', { available: false }, url => new Promise(resolve => {
      const month = new URLSearchParams(url.split('?')[1]).get('month');
      requests.set(month, resolve);
    }));
    const panel = nodes.get(`${prefix}cost-content`);
    const prev = nodes.get(`${prefix}nav-prev`);
    const unavailable = { ok: true, json: async () => ({ available: false }) };

    prev.click();
    assert.equal(panel.style.minHeight, '320px');
    assert.ok(panel.innerHTML.includes(catalog['common.loading']));

    panel.offsetHeight = 75;
    prev.click();
    requests.get('5')(unavailable);
    await new Promise(setImmediate);
    assert.equal(panel.style.minHeight, '320px');
    assert.ok(panel.innerHTML.includes(catalog['common.loading']));

    requests.get('4')(unavailable);
    await new Promise(setImmediate);
    assert.equal(panel.style.minHeight, '');
    assert.ok(panel.innerHTML.includes(catalog[`dash.empty.${energy}`]));
  });
}

test('Un mois sans dépenses laisse la vue en place en bas du dashboard', async () => {
  let finishRequest;
  const { nodes, document, window } = runCostDashboard('en', { available: false }, () => new Promise(resolve => {
    finishRequest = resolve;
  }));
  window.scrollY = 1500;
  nodes.get('water-nav-prev').click();
  assert.equal(document.body.style.minHeight, '');

  document.body.querySelector('.wrap').offsetHeight = 2100;
  finishRequest({ ok: true, json: async () => ({ available: false }) });
  await new Promise(setImmediate);
  assert.equal(document.body.style.minHeight, '2300px');
  assert.equal(document.documentElement.style.overflowAnchor, '');

  window.scrollY = 1400;
  window.scroll();
  assert.equal(document.body.style.minHeight, '2200px');
  window.scrollY = 1200;
  window.scroll();
  assert.equal(document.body.style.minHeight, '');
});

test('Le motif de novembre est visible dans le détail et dans la vue annuelle', async () => {
  const key = 'dash.warn.monthly_readings_unavailable';
  const valid = { available: true, days: 31, cost: { total: 32, lines: [] } };
  const provisional = { ...valid, deltas: { prelev_jour: 150 }, dynamic_unavailable_reason_key: key };
  const { nodes, catalog, window } = runCostDashboard('fr', valid, async url => {
    const month = Number(new URLSearchParams(url.split('?')[1]).get('month'));
    return {
      ok: true,
      json: async () => month === 11 ? provisional : month === 9
        ? { available: false, reason_key: 'dash.reason.no_data_month' }
        : valid,
    };
  }, 'EUR', 12);

  nodes.get('nav-prev').click();
  await new Promise(setImmediate);
  const html = nodes.get('cost-content').innerHTML;
  assert.ok(html.includes(catalog[key]));
  assert.ok(html.indexOf(catalog[key]) < html.indexOf('<div class="cost-wrap">'));

  window.setNavMode('year');
  await new Promise(setImmediate);
  const cards = nodes.get('year-overview-grid').children;
  assert.equal(cards[10].querySelector('.ymc-status').textContent, catalog[key]);
  assert.equal(cards[10].querySelector('.ymc-kwh').textContent, '150.0 kWh');
  assert.equal(cards[9].querySelector('.ymc-status').textContent, '');
  assert.equal(cards[8].querySelector('.ymc-status').textContent, catalog['dash.reason.no_data_month']);
});

test('Une réponse tardive ne masque pas l’erreur du mois sélectionné', async () => {
  const valid = { available: true, days: 31, cost: { total: 32, lines: [] } };
  let finishNovember;
  const { nodes, catalog } = runCostDashboard('fr', valid, url => {
    if (url.endsWith('month=11')) return new Promise(resolve => { finishNovember = resolve; });
    return Promise.resolve({
      ok: false,
      json: async () => ({ ok: false, error: 'PRIVATE_DIAGNOSTIC', request_id: 'incident-2' }),
    });
  }, 'EUR', 12);

  nodes.get('nav-prev').click();
  nodes.get('nav-prev').click();
  await new Promise(setImmediate);
  finishNovember({ ok: true, json: async () => valid });
  await new Promise(setImmediate);

  const html = nodes.get('cost-content').innerHTML;
  assert.ok(html.includes(catalog['dash.load_error_reference'].replace('{reference}', 'incident-2')));
  assert.doesNotMatch(html, /PRIVATE_DIAGNOSTIC/);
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
