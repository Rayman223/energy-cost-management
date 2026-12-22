const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const vm = require('node:vm');

const root = resolve(__dirname, '../..');
const source = readFileSync(resolve(root, 'app/public/assets/js/dashboard.js'), 'utf8');
const catalog = JSON.parse(execFileSync('php', ['-r',
  'echo json_encode(require $argv[1]);', resolve(root, 'app/translations/fr.php')]));
const cost = total => ({ available: true, cost: { total, lines: [] }, days: 30 });
const tick = () => new Promise(setImmediate);

function dashboard({ year = 2026, month = 1, chart = 'ok', waterYear = year, initialCost = cost(0) } = {}) {
  const elements = new Map(), pending = [], timers = [], plots = [];
  let active, activate;
  function node(id = '') {
    const selectors = new Map();
    const el = {
      id, style: {}, dataset: {}, children: [], changes: [], offsetHeight: 200,
      className: '',
      classList: {
        add(name) { this.toggle(name, true); },
        remove(name) { this.toggle(name, false); },
        toggle(name, enabled) {
          const classes = new Set(el.className.split(' ').filter(Boolean));
          if (enabled) classes.add(name);
          else classes.delete(name);
          el.className = [...classes].join(' ');
        },
      },
      setAttribute(key, value) { this[key] = value; },
      getAttribute(key) { return this[key]; },
      addEventListener(type, handler) { this[type] = handler; },
      focus(options) { active = this; this.preventScroll = !!options?.preventScroll; },
      getContext() { return this; },
      appendChild(child) { this.children.push(child); return child; },
      replaceChildren(...children) { this.children = children; },
      set innerHTML(value) { this.html = value; this.children = []; },
      get innerHTML() { return this.html; },
      set textContent(value) {
        this.children = [];
        this.text = value;
        if (value) this.changes.push(value);
      },
      get textContent() { return this.text || ''; },
      createCaption() { return this.caption = node(); },
      createTHead() { return this.head = node(); },
      createTBody() { return this.body = node(); },
      insertRow() { return this.appendChild(node()); },
      insertCell() { return this.appendChild(node()); },
      querySelector(selector) {
        if (!selectors.has(selector)) selectors.set(selector, node());
        return selectors.get(selector);
      },
    };
    return el;
  }
  function get(id) {
    if (['annual-nav-label', 'annual-content', 'dashboard-data'].includes(id)) return null;
    if (!elements.has(id)) elements.set(id, node(id));
    return elements.get(id);
  }
  const context = {
    APP_LOCALE: 'fr', __I18N__: catalog, addEventListener() {},
    document: {
      body: node(), documentElement: { style: {}, clientHeight: 700 }, createElement: node,
      getElementById: get, querySelectorAll: () => [],
    },
    scrollY: 0,
    MutationObserver: class { observe() {} },
    getComputedStyle: () => ({ getPropertyValue: () => '#111' }),
    initTabs(_, onActivate) { activate = onActivate; return true; },
    afterPageUpdate(fn) { timers.push(fn); },
    fetch(url) {
      return new Promise((resolve, reject) => pending.push({
        url, reject, finish: (data, ok = true) => resolve({ ok, json: async () => data }),
      }));
    },
  };
  if (chart !== 'missing') {
    context.Chart = class {
      constructor(canvas, config) {
        if (chart === 'broken') throw new Error('test');
        plots.push({ canvas, ...config });
      }
      destroy() { plots.pop(); }
    };
  }
  for (const [kind, canvas] of [['electricity', 'energyChart'], ['gas', 'gasChart'], ['water', 'waterChart']]) {
    const prefix = kind === 'electricity' ? '' : kind.toUpperCase() + '_';
    context[`__INIT_${prefix}YEAR__`] = kind === 'water' ? waterYear : year;
    context[`__INIT_${prefix}MONTH__`] = month;
    context[`__INIT_${prefix}COST__`] = initialCost;
    get('dashboard-' + kind + '-title').textContent = catalog['meters.energy.' + kind];
    get(canvas).parentElement = node();
    get(canvas + '-description').className = 'sr-only';
    get(canvas + '-title').textContent = catalog['dash.history.' + kind];
  }
  context.window = context;
  vm.runInNewContext(source, context);
  return {
    get, pending, plots, context, active: () => active,
    activate(kind) {
      for (const energy of ['electricity', 'gas', 'water']) get('dashboard-' + energy).hidden = energy !== kind;
      activate(get('dashboard-' + kind));
    },
    flush: async () => { await tick(); timers.splice(0).forEach(fn => fn()); },
  };
}

for (const [kind, prefix, mode] of [
  ['electricity', '', 'setNavMode'], ['gas', 'gas-', 'setGasNavMode'], ['water', 'water-', 'setWaterNavMode'],
]) {
  test(`${kind}: December, January from cache, focus at bounds and late responses`, async () => {
    const { get, pending, active, flush } = dashboard();
    const prev = get(prefix + 'nav-prev'), next = get(prefix + 'nav-next');
    const status = get(prefix + 'cost-status');
    prev.click();
    assert.match(pending[0].url, /year=2025&month=12/);
    pending[0].finish(cost(27));
    await flush();
    assert.ok(status.textContent.startsWith(catalog['meters.energy.' + kind]));
    assert.match(status.textContent, /Décembre 2025.*27,00\s€/);
    next.focus();
    next.click();
    next.click();
    await flush();
    assert.equal(active(), next);
    assert.equal(pending.length, 1);
    assert.equal(next['aria-disabled'], 'true');
    assert.match(status.textContent, /Janvier 2026.*0,00\s€/);
    prev.click();
    prev.click();
    pending[2].finish({ available: false, reason_key: 'dash.reason.no_data_month' });
    await flush();
    pending[1].finish(cost(99));
    await flush();
    assert.equal(status.changes.length, 3);
    assert.match(status.textContent, /Novembre 2025/);
    assert.ok(status.textContent.includes(catalog['dash.reason.no_data_month']));
    assert.doesNotMatch(get(prefix + 'cost-content').innerHTML, /99,00/);
    prev.click();
    pending[3].finish({}, false);
    await flush();
    assert.ok(status.textContent.includes(catalog['dash.load_error']));
    prev.click();
    pending[4].reject(new Error());
    await flush();
    assert.ok(status.textContent.includes(catalog['dash.load_error']));
  });

  test(`${kind}: an initial server failure is retried and distinguished from unavailable data`, async () => {
    const { get, pending, flush, context } = dashboard({ initialCost: null });
    assert.ok(get(prefix + 'cost-content').innerHTML.includes(catalog['dash.load_error']));
    get(prefix + 'nav-prev').click();
    pending[0].finish(cost(1));
    await flush();
    get(prefix + 'nav-next').click();
    pending[1].finish(cost(12));
    await flush();
    assert.match(get(prefix + 'cost-status').textContent, /Janvier 2026.*12,00/);
    context[mode]('year');
    pending[2].finish({}, false);
    await flush();
    assert.match(get(prefix + 'cost-status').textContent, /2026.*0.*0.*1/);
  });

  test(`${kind}: the tariff currency takes precedence over the profile without conversion`, async () => {
    const { get, pending, flush } = dashboard();
    get(prefix + 'nav-prev').click();
    pending[0].finish({ ...cost(27), currency: 'GBP' });
    await flush();
    const amount = new Intl.NumberFormat('fr', { style: 'currency', currency: 'GBP' }).format(27);
    assert.ok(get(prefix + 'cost-status').textContent.includes(amount));
    assert.ok(get(prefix + 'cost-content').innerHTML.includes(amount));
    assert.doesNotMatch(get(prefix + 'cost-content').innerHTML, /€/);
  });

  test(`${kind}: a mixed currency total stays unavailable on the page and in the announcement`, async () => {
    const { get, pending, flush, context } = dashboard({ month: 2 });
    const mixed = {
      ...cost(97), mixed_currencies: true, currency: 'EUR',
      tariff_segments: [
        { name: 'A', currency: 'EUR', days: 15, total: 70 },
        { name: 'B', currency: 'GBP', days: 16, total: 27 },
      ],
    };
    const note = catalog['dash.annual.expenses_mixed'];
    get(prefix + 'nav-prev').click();
    pending[0].finish(mixed);
    await flush();
    assert.ok(get(prefix + 'cost-status').textContent.includes(note));
    assert.ok(get(prefix + 'cost-content').innerHTML.includes(note));
    assert.doesNotMatch(get(prefix + 'cost-content').innerHTML, /97,00/);
    const second = new Intl.NumberFormat('fr', { style: 'currency', currency: 'GBP' }).format(27);
    assert.ok(get(prefix + 'cost-content').innerHTML.includes(second));
    context[mode]('year');
    pending[1].finish(mixed);
    await flush();
    const card = get(prefix + 'year-overview-grid').children[0];
    assert.equal(card.querySelector('.ymc-cost').textContent, note);
  });

  test(`${kind}: returning to the current year selects the month that will reopen`, async () => {
    const { get, pending, context, flush } = dashboard({ month: 1 });
    const grid = get(prefix + 'year-overview-grid');
    get(prefix + 'nav-prev').click();
    pending[0].finish(cost(10));
    await flush();
    context[mode]('year');
    pending.slice(1).forEach(request => request.finish(cost(10)));
    await flush();
    assert.match(grid.children[11].className, /\bactive\b/);
    get(prefix + 'nav-next').click();
    await flush();
    assert.ok(grid.children[11].disabled);
    assert.deepEqual(grid.children.filter(card => /\bactive\b/.test(card.className)), [grid.children[0]]);
    context[mode]('month');
    await flush();
    assert.equal(get(prefix + 'nav-label').textContent, 'Janvier 2026');
  });

  test(`${kind}: announce results rendered after returning, never those rendered while away`, async () => {
    const { get, pending, activate, flush } = dashboard();
    const status = get(prefix + 'cost-status');
    activate(kind);
    pending[0].finish([]);
    get(prefix + 'nav-prev').click();
    activate('annual');
    activate(kind);
    pending[1].finish(cost(27));
    await flush();
    assert.match(status.textContent, /Décembre 2025.*27,00/);
    get(prefix + 'nav-prev').click();
    activate('annual');
    pending[2].finish(cost(31));
    await tick();
    activate(kind);
    await flush();
    assert.equal(status.textContent, '');
    assert.equal(status.changes.length, 1);
  });

  test(`${kind}: annual results arriving in month mode are cached without a stale announcement`, async () => {
    const { get, pending, context, flush } = dashboard({ month: 12 });
    const status = get(prefix + 'cost-status');
    context[mode]('year');
    assert.equal(pending.length, 11);
    context[mode]('month');
    pending.forEach(request => request.finish(cost(27)));
    await flush();
    assert.match(status.textContent, /Décembre 2026.*0,00/);
    assert.equal(status.changes.length, 1);
    context[mode]('year');
    await flush();
    assert.equal(pending.length, 11);
    assert.match(status.textContent, /2026.*12.*0.*0/);
    assert.equal(status.changes.length, 2);
    const january = get(prefix + 'year-overview-grid').children[0];
    assert.match(january.querySelector('.ymc-cost').textContent, /27,00/);
  });

  test(`${kind}: reopening the year shares pending requests and retries only failed months`, async () => {
    const { get, pending, context, flush } = dashboard({ month: 3 });
    context[mode]('year');
    context[mode]('month');
    context[mode]('year');
    assert.equal(pending.length, 2);
    pending[0].finish({ available: false });
    pending[1].reject(new Error());
    await flush();
    const status = get(prefix + 'cost-status');
    assert.equal(status.changes.length, 1);
    assert.match(status.textContent, /2026.*1.*1.*1/);
    context[mode]('month');
    context[mode]('year');
    assert.equal(pending.length, 3);
    assert.equal(pending[2].url, pending[1].url);
    pending[2].finish(cost(12));
    await flush();
    assert.match(status.textContent, /2026.*2.*1.*0/);
    assert.equal(status.changes.length, 2);
  });

  test(`${kind}: annual summary, future months, modes and inactive panels`, async () => {
    const { get, pending, context, flush, activate, active } = dashboard({ month: 3 });
    const status = get(prefix + 'cost-status');
    const grid = get(prefix + 'year-overview-grid');
    get(prefix + 'nav-prev').click();
    context[mode]('year');
    assert.equal(grid.children[3].disabled, true);
    pending[1].finish(cost(5));
    pending[2].finish({}, false);
    await flush();
    pending[0].finish(cost(99));
    await flush();
    assert.equal(status.changes.length, 1);
    assert.match(status.textContent, /2026.*2.*0.*1/);
    grid.children[0].click();
    assert.equal(active(), get(prefix + 'mode-month'));
    assert.equal(active().preventScroll, false);
    pending[3].finish(cost(17));
    await tick();
    activate('annual');
    await flush();
    assert.equal(status.changes.length, 1);
    assert.match(get(prefix + 'nav-label').textContent, /Janvier/);
    activate(kind);
    pending[4].finish([]); // Initial chart request.
    context[mode]('year');
    context[mode]('month');
    pending[5].finish(cost(99));
    pending[6].finish(cost(12));
    await flush();
    assert.match(status.textContent, /Janvier 2026.*12,00/);
    assert.equal(status.changes.length, 2);
  });
}

test('Annual totals count months without tariffs as unavailable even when readings exist', async () => {
  const { get, pending, context, flush } = dashboard({ month: 3 });
  context.setNavMode('year');
  pending[0].finish({ available: false, reason_key: 'dash.reason.no_tariff_electricity' });
  pending[1].finish({}, false);
  await flush();
  assert.match(get('cost-status').textContent, /Mois avec données : 1\. Mois indisponibles : 1\. Erreurs de chargement : 1\./);
});

test('A future water reading cannot open a future year or reuse its cached cost', async () => {
  const { get, pending, context, flush } = dashboard({ waterYear: 2027 });
  get('water-nav-next').click();
  assert.equal(pending.length, 1);
  assert.match(pending[0].url, /water_month_cost&year=2026&month=1$/);
  pending[0].finish(cost(11));
  await flush();
  assert.match(get('water-cost-content').innerHTML, /11,00/);
  assert.equal(get('water-cost-status').textContent, '');
  context.setWaterNavMode('year');
  assert.equal(get('water-nav-label').textContent, '2026');
  assert.equal(get('water-year-overview-grid').children[1].disabled, true);
  assert.equal(pending.length, 2);
  assert.match(pending[1].url, /water_month_cost&year=2026&month=1$/);
  pending[1].finish(cost(11));
  await flush();
  assert.match(get('water-cost-status').textContent, /2026.*1.*0.*0/);
});

test('Water without tariff announces the volume and the lower boundary stops navigation', async () => {
  const { get, pending, flush } = dashboard({ year: 2000, month: 2 });
  get('water-nav-prev').click();
  get('water-nav-prev').click();
  assert.equal(pending.length, 1);
  pending[0].finish({ available: true, delta_m3: 1.125, is_projection: true });
  await flush();
  assert.match(get('water-cost-status').textContent, /projection fin de mois.*1,125 m³.*sans tarif/);
});

const rows = [
  { day: '2026-01-02', import_t1: 0, import_t2: 1.25, export_t1: 1, export_t2: 3, solar: null },
  { day: '2026-01-03', import_t1: 2, import_t2: null, solar: 0 },
];
const cells = row => row.children.map(cell => cell.textContent);

for (const [kind, range, canvas, field, unit] of [
  ['electricity', 30, 'energyChart', 'import_t1', 'kWh'],
  ['electricity', 365, 'energyChart', 'import_t1', 'kWh'],
  ['gas', 12, 'gasChart', 'delta_m3', 'm³'],
  ['water', 12, 'waterChart', 'delta_m3', 'm³'],
]) {
  test(`${kind} (${range}): tooltip and table share localized precision down to thousandths`, async () => {
    const { context, get, pending, plots, flush } = dashboard();
    context.loadChart(kind, range);
    pending[0].finish([0.001, 0, 1.25, null].map((value, i) => ({
      month: `2025-0${i + 1}`, day: `2025-01-0${i + 1}`, [field]: value,
    })));
    await flush();
    const table = get(canvas + '-data').children[0];
    const dataset = plots[0].data.datasets[0];
    const tooltip = plots[0].options.plugins.tooltip.callbacks.label;
    for (const [i, expected] of ['0,001', '0', '1,25', 'Indisponible'].entries()) {
      assert.equal(cells(table.body.children[i])[1], expected);
      assert.equal(tooltip({ dataset, raw: dataset.data[i] }), ` ${dataset.label}: ${expected} ${unit}`);
    }
  });
}

for (const chart of ['ok', 'missing', 'broken']) {
  test(`Electricity table is independent of Chart.js (${chart}) and shares its series`, async () => {
    const { activate, get, pending, plots, flush } = dashboard({ chart });
    activate('electricity');
    assert.equal(pending.length, 1);
    assert.match(pending[0].url, /chart_data&days=30/);
    pending[0].finish(rows);
    await flush();
    const table = get('energyChart-data').children[0];
    assert.match(table.caption.textContent, /électricité.*30 jours/);
    assert.equal(table.head.children[0].children[1].scope, 'col');
    assert.match(cells(table.head.children[0])[1], /kWh/);
    assert.equal(table.body.children[0].children[0].scope, 'row');
    assert.deepEqual(cells(table.body.children[0]), ['2 janvier 2026', '0', '1,25', '4', 'Indisponible']);
    assert.deepEqual(cells(table.body.children[1]), ['3 janvier 2026', '2', 'Indisponible', 'Indisponible', '0']);
    assert.equal(get('energyChart').parentElement.hidden, chart !== 'ok');
    const description = get('energyChart-description');
    if (chart === 'ok') {
      assert.match(description.className, /\bsr-only\b/);
      assert.deepEqual(Array.from(plots[0].data.datasets, series => Array.from(series.data)),
        [[0, 2], [1.25, null], [4, null], [null, 0]]);
    } else {
      assert.doesNotMatch(description.className, /\bsr-only\b/);
      assert.ok(description.textContent.includes(catalog['dash.chart.fallback']));
    }
  });
}

test('Changing the range discards late results, stale values and empty series', async () => {
  const { context, get, pending, plots, flush } = dashboard();
  context.loadChart('electricity', 30);
  context.loadChart('electricity', 365);
  assert.match(pending[1].url, /electricity_monthly_series&months=12/);
  pending[1].finish([{ ...rows[0], month: '2026-01', partial: true }]);
  await flush();
  pending[0].finish(rows);
  await flush();
  const data = get('energyChart-data');
  assert.equal(get('btn-365')['aria-pressed'], 'true');
  assert.equal(get('btn-30')['aria-pressed'], 'false');
  assert.match(get('energyChart-description').textContent, /1 an/);
  assert.match(cells(data.children[0].body.children[0])[0], /janvier 2026 .*partiel/);
  assert.equal(plots[0].data.datasets.length, 3);
  context.loadChart('electricity', 30);
  assert.equal(data.children.length, 0);
  const description = get('energyChart-description');
  assert.doesNotMatch(description.className, /\bsr-only\b/);
  assert.ok(description.textContent.includes(catalog['common.loading']));
  assert.equal(plots.length, 0);
  pending[2].finish([]);
  await flush();
  assert.equal(data.textContent, catalog['dash.chart.empty']);
});

for (const kind of ['gas', 'water']) {
  test(`${kind}: cache a valid empty range and retry malformed responses`, async () => {
    const { context, get, pending, flush, activate } = dashboard();
    const data = get(kind + 'Chart-data');
    activate(kind);
    pending[0].finish([]);
    await flush();
    assert.equal(data.textContent, catalog['dash.chart.empty']);
    context.loadChart(kind, 24);
    pending[1].finish({});
    await flush();
    assert.equal(data.textContent, catalog['dash.load_error']);
    context.loadChart(kind, 12);
    assert.equal(pending.length, 2);
    assert.equal(data.textContent, catalog['dash.chart.empty']);
    context.loadChart(kind, 24);
    assert.equal(pending.length, 3);
    pending[2].finish([{ month: '2025-11', delta_m3: 1 }]);
    await flush();
    assert.equal(data.children[0].body.children.length, 1);
  });

  test(`${kind}: volumes, retry and cached ranges`, async () => {
    const { context, get, pending, plots, flush, activate } = dashboard();
    activate(kind);
    const data = get(kind + 'Chart-data');
    pending[0].finish([{ month: '2025-11', delta_m3: null }, { month: '2025-12', delta_m3: 0 }]);
    await flush();
    assert.match(cells(data.children[0].head.children[0])[1], /m³/);
    assert.equal(cells(data.children[0].body.children[0])[1], 'Indisponible');
    assert.deepEqual(Array.from(plots[0].data.datasets[0].data), [null, 0]);
    context.loadChart(kind, 24);
    pending[1].finish({}, false);
    await flush();
    assert.equal(data.textContent, catalog['dash.load_error']);
    context.loadChart(kind, 24);
    assert.ok(pending[2].url.endsWith(kind + '_monthly_series&months=24'));
    pending[2].finish([{ month: '2025-12', delta_m3: 2.123, partial: true }]);
    await flush();
    assert.equal(cells(data.children[0].body.children[0])[1], '2,123');
    context.loadChart(kind, 12);
    assert.equal(pending.length, 3);
    assert.equal(get(kind + '-btn-12')['aria-pressed'], 'true');
    assert.equal(data.children[0].body.children.length, 2);
  });
}

test('Delayed announcements avoid the header clock update', () => {
  const timers = [];
  let tickClock, now = 1000, announcements = 0;
  const header = readFileSync(resolve(root, 'app/public/assets/js/header.js'), 'utf8');
  const context = {
    document: { getElementById: () => ({ closest: () => null }) },
    Date: class extends Date { static now() { return now; } },
    setInterval(fn) { tickClock = fn; },
    setTimeout(fn, delay) { timers.push({ fn, delay }); },
  };
  vm.runInNewContext(header, context);
  context.afterPageUpdate(() => announcements++);
  assert.equal(announcements, 0);
  now += timers[0].delay;
  tickClock();
  timers.shift().fn();
  assert.equal(announcements, 0);
  assert.ok(timers[0].delay > 100);
  timers.shift().fn();
  assert.equal(announcements, 1);
});

test('A later cached volume selection wins over a delayed error', async () => {
  const { context, get, pending, plots, flush, activate } = dashboard();
  activate('gas');
  pending[0].finish([{ month: '2025-12', delta_m3: 1.125 }]);
  await flush();
  context.loadChart('gas', 24);
  context.loadChart('gas', 12);
  pending[1].reject(new Error());
  await flush();
  assert.equal(get('gas-btn-12')['aria-pressed'], 'true');
  assert.match(get('gasChart-description').textContent, /12 mois/);
  assert.equal(get('gasChart-data').children[0].body.children.length, 1);
  assert.equal(plots[0].data.datasets[0].data[0], 1.125);
});
