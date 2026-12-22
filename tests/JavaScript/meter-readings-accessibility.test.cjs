const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const vm = require('node:vm');

const source = readFileSync(resolve(__dirname, '../../app/public/assets/js/meter-readings.js'), 'utf8');
const timezoneSource = readFileSync(resolve(__dirname, '../../app/public/assets/js/tz.js'), 'utf8');
const response = (data, ok = true) => ({ ok, json: async () => data });
const history = { page: 1, total: 77, per_page: 20, items: [{ reading_at: '2026-12-17 12:00:00' }] };

function form(prefix, field, afterPageUpdate = fn => fn(), { timezone, initialHistory = history, meterId = '1' } = {}) {
  const elements = {};
  const document = { getElementById: id => elements[id], activeElement: null };
  function element(id, value = '') {
    const attributes = new Map();
    return elements[id] = {
      id, value, textContent: '', disabled: false,
      addEventListener(type, handler) { this[type] = handler; },
      setAttribute(key, value) { attributes.set(key, value); },
      getAttribute(key) { return attributes.get(key); },
      hasAttribute(key) { return attributes.has(key); },
      removeAttribute(key) { attributes.delete(key); },
      focus() { document.activeElement = this; },
      closest() { return this; },
    };
  }
  const button = element(prefix + '-btn');
  button.textContent = 'Save';
  const date = element(prefix + '-date', '2026-12-17');
  element(prefix + '-time', '12:00');
  const input = element(prefix + '-' + field, '2700');
  const complement = prefix === 'battery' ? element('battery-discharge')
    : prefix === 'electricity' ? element('electricity-import_t2') : null;
  const select = element(prefix === 'battery' ? 'battery-target' : prefix + '-meter', meterId);
  select.selectedOptions = [element('option')];
  const feedback = element(prefix + '-feedback');
  const background = element(prefix + '-feedback-background');
  background.dataset = { label: prefix };
  const panel = { hidden: false, querySelectorAll: () => [feedback] };
  feedback.closest = () => panel;
  document.querySelector = () => ({});
  let activate;
  const deletion = element(prefix + '-del-feedback');
  const deleteAll = element(prefix + '-delete-all');
  const tbody = element(prefix + '-tbody');
  const latest = element(prefix + '-latest');
  element(prefix + '-latest-value');
  const pager = element(prefix + '-pager');
  pager.querySelector = selector => elements[selector];
  const next = element('[data-page-next]');
  next.setAttribute('data-page-next', '');
  element('[data-page-prev]');
  const page = element('[data-page-status]');
  const posts = [];
  const reloads = [];
  let started = false;
  function fetch(url, options) {
    if (!started) return Promise.resolve(response(initialHistory));
    const calls = options?.method === 'POST' ? posts : reloads;
    return new Promise((resolve, reject) => {
      const signal = options?.signal;
      signal?.addEventListener('abort', () => reject(signal.reason), { once: true });
      calls.push({ resolve, reject, url, signal, body: options?.body && JSON.parse(options.body) });
    });
  }
  const timers = new Map();
  const context = vm.createContext({
    document, window: { confirm: () => true, initTabs(_, onActivate) { activate = onActivate; } },
    fetch, afterPageUpdate, AbortController,
    setTimeout(fn, delay) { timers.set(fn, delay); return fn; },
    clearTimeout(fn) { timers.delete(fn); },
  });
  if (timezone) {
    context.window.APP_TIMEZONE = timezone;
    vm.runInContext(timezoneSource, context);
  }
  vm.runInContext(source, context);
  started = true;
  button.focus();
  return { button, input, complement, select, date, feedback, deletion, deleteAll, tbody, latest, pager, document, posts, reloads, page, timers,
    background, panel, reopen() { panel.hidden = false; activate(panel); },
    nextPage: () => pager.click({ target: next }) };
}

const tick = () => new Promise(setImmediate);
for (const [prefix, field] of Object.entries({
  electricity: 'import_t1', gas: 'value', water: 'value', battery: 'charge',
})) {
  test(`${prefix}: repeated activation saves once, keeps focus and only announces the save`, async () => {
    const f = form(prefix, field);
    const pending = f.button.click();
    assert.equal(f.button.disabled, false);
    assert.equal(f.button.getAttribute('aria-disabled'), 'true');
    assert.match(f.button.textContent, /Sending/);
    await f.button.click();
    assert.equal(f.posts.length, 1);
    assert.ok(f.posts[0].url.endsWith(prefix + '_entry'));
    assert.equal(f.posts[0].body[field === 'value' ? 'counter_m3' : field], 2700);
    f.posts[0].resolve(response({ ok: true }));
    await tick();
    await f.button.click();
    assert.equal(f.posts.length, 1);
    assert.equal(f.feedback.textContent, '');
    f.reloads[0].resolve(response(history));
    await pending;
    assert.equal(f.document.activeElement, f.button);
    assert.equal(f.button.textContent, 'Save');
    assert.equal(f.button.hasAttribute('aria-disabled'), false);
    assert.equal(f.feedback.textContent, '✓ Saved.');
    assert.equal(f.background.textContent, '');
    assert.equal(f.timers.size, 0);
    assert.equal(f.input.value, '');
    assert.match(f.page.textContent, /77/);
    assert.equal(f.page.getAttribute('aria-live'), 'off');
    const next = f.nextPage();
    f.reloads[1].resolve(response({ ...history, page: 2 }));
    await next;
    assert.equal(f.page.getAttribute('aria-live'), 'polite');
    assert.match(f.page.textContent, /Page 2/);
    assert.equal(f.feedback.textContent, '✓ Saved.');
  });

  test(`${prefix}: switching tabs during a save announces the result outside the hidden panel`, async () => {
    const f = form(prefix, field);
    const pending = f.button.click();
    f.posts[0].resolve(response({ ok: true }));
    await tick();
    f.panel.hidden = true;
    const otherTab = {};
    f.document.activeElement = otherTab;
    f.reloads[0].resolve(response(history));
    await pending;
    assert.equal(f.background.textContent, prefix + ' — ✓ Saved.');
    assert.equal(f.document.activeElement, otherTab);
    f.reopen();
    assert.equal(f.background.textContent, '');
    assert.equal(f.feedback.textContent, '✓ Saved.');
  });

  test(`${prefix}: holding Enter past the response cannot submit again or clear feedback`, async () => {
    for (const ok of [true, false]) {
      const f = form(prefix, field);
      function enter(repeat) {
        let prevented = false;
        f.button.keydown({ key: 'Enter', repeat, preventDefault() { prevented = true; } });
        if (!prevented) return f.button.click();
      }
      const pending = enter(false);
      f.posts[0].resolve(response({ ok, error: 'Rejected' }, ok));
      if (ok) {
        await tick();
        f.reloads[0].resolve(response(history));
      }
      await pending;
      enter(true);
      assert.equal(f.posts.length, 1);
      assert.equal(f.feedback.textContent, ok ? '✓ Saved.' : '✗ Rejected');
      f.input.value = '42';
      const retry = enter(false);
      assert.equal(f.posts.length, 2);
      f.posts[1].reject(new Error());
      await retry;
    }
  });

  test(`${prefix}: a stalled history cannot indefinitely delay a successful save`, async () => {
    for (const paginate of [false, true]) {
      const f = form(prefix, field);
      const pending = f.button.click();
      assert.equal(f.timers.size, 0);
      f.posts[0].resolve(response({ ok: true }));
      await tick();
      const [[expire, delay]] = f.timers;
      assert.equal(delay, 10000);
      const page = paginate ? f.nextPage() : null;
      await tick();
      f.input.value = '42';
      expire();
      await pending;
      assert.equal(f.timers.size, 0);
      assert.equal(f.reloads[0].signal.aborted, true);
      assert.equal(f.feedback.textContent, '✓ Saved. Could not refresh the history.');
      assert.equal(f.input.value, '42');
      assert.equal(f.document.activeElement, f.button);
      assert.equal(f.button.hasAttribute('aria-disabled'), false);
      assert.equal(f.button.textContent, 'Save');
      assert.equal(f.posts.length, 1);
      if (paginate) {
        assert.equal(f.reloads[1].signal.aborted, false);
        f.reloads[1].resolve(response({ ...history, page: 2 }));
        await page;
        assert.match(f.page.textContent, /Page 2/);
        assert.equal(f.feedback.textContent, '✓ Saved. Could not refresh the history.');
      }
    }
  });

  test(`${prefix}: invalid input and failed POST preserve the form`, async () => {
    const f = form(prefix, field);
    f.input.value = '-1';
    await f.button.click();
    assert.equal(f.posts.length, 0);
    assert.match(f.feedback.textContent, /valid/);
    f.input.value = '10';
    const pending = f.button.click();
    f.posts[0].resolve(response({ ok: false, error: 'Rejected' }, false));
    await pending;
    assert.match(f.feedback.textContent, /Rejected/);
    assert.equal(f.input.value, '10');
    assert.equal(f.reloads.length, 0);
    const retry = f.button.click();
    f.posts[1].reject(new Error());
    await retry;
    assert.match(f.feedback.textContent, /Network/);
    assert.equal(f.button.disabled, false);
    assert.equal(f.button.hasAttribute('aria-disabled'), false);
  });

  test(`${prefix}: off-page and refresh failure acknowledge the POST and preserve later edits`, async () => {
    for (const [result, expected] of [
      [response({ ...history, items: [] }), /outside/],
      [response({}, false), /refresh/],
      [response({}), /refresh/],
    ]) {
      const f = form(prefix, field);
      const pending = f.button.click();
      f.input.focus();
      f.input.value = '42';
      f.posts[0].resolve(response({ ok: true }));
      await tick();
      f.reloads[0].resolve(result);
      await pending;
      assert.match(f.feedback.textContent, /Saved/);
      assert.match(f.feedback.textContent, expected);
      assert.equal(f.input.value, '42');
      assert.equal(f.document.activeElement, f.input);
    }
  });

  test(`${prefix}: a failed page change replacing a save refresh never reports an outdated page`, async () => {
    for (const pageFailsFirst of [true, false]) {
      const f = form(prefix, field);
      await tick();
      f.date.value = '2026-12-18';
      const pending = f.button.click();
      f.posts[0].resolve(response({ ok: true }));
      await tick();
      const next = f.nextPage();
      if (pageFailsFirst) f.reloads[1].resolve(response({}, false));
      f.reloads[0].resolve(response(history));
      await tick();
      if (!pageFailsFirst) {
        assert.equal(f.feedback.textContent, '');
        f.reloads[1].reject(new Error());
      }
      await Promise.all([pending, next]);
      assert.equal(f.feedback.textContent, '✓ Saved. Could not refresh the history.');
      assert.equal(f.posts.length, 1);
      assert.equal(f.button.hasAttribute('aria-disabled'), false);
    }
  });

  test(`${prefix}: a failed target switch never leaves the previous meter's actions available`, async () => {
    const f = form(prefix, field);
    await tick();
    assert.match(f.tbody.innerHTML, /data-del/);
    f.select.value = '2';
    const loading = f.select.change();
    assert.doesNotMatch(f.tbody.innerHTML, /data-del/);
    assert.ok(f.pager.hidden && f.latest.hidden && f.deleteAll.disabled);
    f.reloads[0].resolve(response({ error: 'failed' }, false));
    await loading;
    assert.match(f.tbody.innerHTML, /Loading failed/);
    assert.doesNotMatch(f.tbody.innerHTML, /data-del/);
    assert.ok(f.pager.hidden && f.latest.hidden && f.deleteAll.disabled);
    f.select.value = '3';
    const stale = f.select.change();
    f.select.value = '1';
    const current = f.select.change();
    f.reloads[2].resolve(response(history));
    await current;
    f.reloads[1].reject(new Error());
    await stale;
    assert.match(f.tbody.innerHTML, /data-del/);
    assert.equal(f.pager.hidden, false);
    assert.equal(f.deleteAll.disabled, false);
  });

  test(`${prefix}: expiring a save refresh after a switch replaces loading with a recoverable error`, async () => {
    const f = form(prefix, field);
    await tick();
    f.select.value = '2';
    const switching = f.select.change();
    const pending = f.button.click();
    f.posts[0].resolve(response({ ok: true }));
    await switching;
    assert.ok(f.reloads[0].signal.aborted);
    assert.match(f.tbody.innerHTML, /Loading…/);
    const [expire] = f.timers.keys();
    expire();
    await pending;
    assert.ok(f.reloads[1].signal.aborted);
    assert.equal(f.feedback.textContent, '✓ Saved. Could not refresh the history.');
    assert.match(f.tbody.innerHTML, /Loading failed/);
    assert.doesNotMatch(f.tbody.innerHTML, /data-del/);
    assert.ok(f.deleteAll.disabled && f.pager.hidden);
    f.select.value = '1';
    const retry = f.select.change();
    f.reloads[2].resolve(response(history));
    await retry;
    assert.match(f.tbody.innerHTML, /data-del/);
    assert.equal(f.deleteAll.disabled, false);
  });

  test(`${prefix}: returning to the saved meter during the announcement delay distinguishes loading from failure`, async () => {
    for (const failed of [false, true]) {
      const timers = [];
      const f = form(prefix, field, fn => timers.push(fn));
      const pending = f.button.click();
      f.select.value = '2';
      const other = f.select.change();
      f.posts[0].resolve(response({ ok: true }));
      await tick();
      f.select.value = '1';
      const current = f.select.change();
      if (failed) f.reloads[1].resolve(response({}, false));
      await tick();
      timers.shift()();
      await pending;
      const expected = failed ? '✓ Saved. Could not refresh the history.' : '✓ Saved.';
      assert.equal(f.feedback.textContent, expected);
      if (!failed) f.reloads[1].resolve(response(history));
      await Promise.all([other, current]);
      assert.equal(f.feedback.textContent, expected);
    }
  });

  test(`${prefix}: switching targets clears only inherited values and identifies the submitted target`, async () => {
    for (const edited of [false, true]) {
      const f = form(prefix, field);
      f.select.length = 2;
      f.select.selectedOptions[0].label = 'A';
      const pending = f.button.click();
      f.select.value = '2';
      f.select.selectedOptions[0].label = 'B';
      const switched = f.select.change();
      if (edited) {
        f.input.value = '';
        f.input.input();
        f.input.value = '2700';
        f.input.input();
      }
      f.reloads[0].resolve(response(history));
      await switched;
      f.posts[0].resolve(response({ ok: true }));
      await pending;
      assert.equal(f.feedback.textContent, 'A — ✓ Saved.');
      assert.equal(f.input.value, edited ? '2700' : '');
      assert.equal(f.reloads.length, 1);
      if (!edited) {
        await f.button.click();
        assert.equal(f.posts.length, 1);
      }
    }
  });

  test(`${prefix}: real closure takes precedence during a save`, async () => {
    const f = form(prefix, field);
    const pending = f.button.click();
    f.select.value = '2';
    f.select.selectedOptions[0].setAttribute('data-closed', '2026-12-17');
    f.select.change();
    f.posts[0].resolve(response({ ok: true }));
    await pending;
    assert.equal(f.button.disabled, true);
    assert.equal(f.document.activeElement, f.date);
    assert.equal(f.input.value, '');
    assert.equal(f.reloads.length, 1);
    await f.button.click();
    assert.equal(f.posts.length, 1);
    f.date.value = '2026-12-16';
    f.date.input();
    assert.equal(f.button.disabled, false);
  });
}

test('A later page releases the save button without waiting for the obsolete response', async () => {
  const f = form('gas', 'value');
  const pending = f.button.click();
  f.posts[0].resolve(response({ ok: true }));
  await tick();
  const next = f.nextPage();
  f.reloads[1].resolve(response({ ...history, page: 2 }));
  await next;
  assert.equal(f.reloads[0].signal.aborted, true);
  await tick();
  assert.equal(f.button.hasAttribute('aria-disabled'), false);
  await pending;
  assert.equal(f.feedback.textContent, '✓ Saved.');
  assert.match(f.page.textContent, /Page 2/);
});

test('After a failed refresh, only a successful page change clears the warning before announcement', async () => {
  for (const recovered of [true, false]) {
    const timers = [];
    const f = form('gas', 'value', fn => timers.push(fn));
    const pending = f.button.click();
    f.posts[0].resolve(response({ ok: true }));
    await tick();
    f.reloads[0].resolve(response({}, false));
    await tick();
    const next = f.nextPage();
    if (recovered) {
      f.reloads[1].resolve(response({ ...history, page: 2 }));
      await next;
    }
    timers.shift()();
    await pending;
    assert.equal(f.feedback.textContent, recovered ? '✓ Saved.' : '✓ Saved. Could not refresh the history.');
    if (!recovered) f.reloads[1].reject(new Error());
    await next;
  }
});

test('A fast second activation cannot replace a pending confirmation with a validation error', async () => {
  const timers = [];
  const f = form('gas', 'value', fn => timers.push(fn));
  const pending = f.button.click();
  f.posts[0].resolve(response({ ok: true }));
  await tick();
  f.reloads[0].resolve(response(history));
  await tick();
  assert.equal(f.input.value, '');
  assert.equal(f.button.getAttribute('aria-disabled'), 'true');
  await f.button.click();
  assert.equal(f.feedback.textContent, '');
  assert.equal(f.posts.length, 1);
  timers.shift()();
  await pending;
  assert.equal(f.feedback.textContent, '✓ Saved.');
  assert.equal(f.button.hasAttribute('aria-disabled'), false);
});

test('A concurrent deletion never hides a failed save, regardless of response order', async () => {
  for (const saveFirst of [true, false]) {
    const f = form('gas', 'value');
    const pending = f.button.click();
    f.deleteAll.click();
    const rejectSave = () => f.posts[0].resolve(response({ ok: false, error: 'Rejected' }, false));
    if (saveFirst) {
      rejectSave();
      await pending;
    }
    f.posts[1].resolve(response({ ok: true, deleted: 77 }));
    await tick();
    f.reloads[0].resolve(response({ ...history, items: [], total: 0 }));
    if (!saveFirst) rejectSave();
    await pending;
    assert.match(f.feedback.textContent, /Rejected/);
    assert.equal(f.input.value, '2700');
    assert.equal(f.deletion.textContent, '✓ Deleted.');
  }
});

test('A later deletion failure cannot suppress a successful save', async () => {
  for (const saveFirst of [true, false]) {
    const f = form('gas', 'value');
    const pending = f.button.click();
    f.deleteAll.click();
    if (!saveFirst) f.posts[1].reject(new Error());
    f.posts[0].resolve(response({ ok: true }));
    await tick();
    f.reloads[0].resolve(response(history));
    await pending;
    if (saveFirst) f.posts[1].reject(new Error());
    await tick();
    assert.equal(f.feedback.textContent, '✓ Saved.');
    assert.match(f.deletion.textContent, /Deletion failed/);
  }
});

test('An earlier deletion failure remains visible alongside a newer validation error', async () => {
  const f = form('gas', 'value');
  f.deleteAll.click();
  f.input.value = '-1';
  await f.button.click();
  f.posts[0].reject(new Error());
  await tick();
  assert.match(f.deletion.textContent, /Deletion failed/);
  assert.match(f.feedback.textContent, /valid/);
  await f.button.click();
  assert.equal(f.deletion.textContent, '');
});

test('Deleting another row preserves the save result even when the shared refresh fails', async () => {
  for (const failed of [false, true]) {
    const f = form('gas', 'value');
    const pending = f.button.click();
    f.posts[0].resolve(response({ ok: true }));
    await tick();
    const row = { dataset: { id: '18', at: '2026-12-16 12:00:00' } };
    f.tbody.click({ target: { closest: () => row } });
    assert.equal(f.posts[1].body.id, 18);
    f.posts[1].resolve(response({ ok: true, deleted: 1 }));
    await tick();
    f.reloads[1].resolve(response(history, !failed));
    await pending;
    assert.equal(f.feedback.textContent, failed ? '✓ Saved. Could not refresh the history.' : '✓ Saved.');
    assert.equal(f.deletion.textContent, '✓ Deleted.');
  }
});

for (const timezone of ['UTC', 'Europe/Brussels']) {
  for (const [at, timestamp, neighbor] of [
    ['2026-12-20 14:44:00', '2026-12-20T14:44:00Z', '2026-12-20 13:44:00'],
    ['2026-07-20 14:44:00', '2026-07-20T14:44:00Z', '2026-07-20 12:44:00'],
    ['2026-10-25 00:30:00', '2026-10-25T00:30:00Z', '2026-10-25 01:30:00'],
    ['2026-10-25 01:30:00', '2026-10-25T01:30:00Z', '2026-10-25 00:30:00'],
  ]) {
    test(`Electricity deletion sends ${timestamp} with the selected meter in ${timezone}`, async () => {
      const items = [at, neighbor].sort().reverse().map(reading_at => ({ reading_at }));
      const initialHistory = { ...history, items, total: items.length };
      const f = form('electricity', 'import_t1', undefined, { timezone, initialHistory, meterId: '23' });
      await tick();
      const renderedAt = Array.from(f.tbody.innerHTML.matchAll(/data-at="([^"]+)"/g), match => match[1]);
      assert.deepEqual(renderedAt, items.map(row => row.reading_at));
      if (timezone === 'Europe/Brussels' && at.startsWith('2026-10-25')) {
        assert.equal(f.tbody.innerHTML.match(/<td>2026-10-25 02:30<\/td>/g)?.length, 2);
      }

      const selectedAt = renderedAt.find(value => value === at);
      f.tbody.click({ target: { closest: () => ({ dataset: { at: selectedAt } }) } });
      assert.equal(f.posts.length, 1);
      assert.equal(f.posts[0].url, 'api?action=delete_electricity_reading');
      assert.deepEqual(f.posts[0].body, { reading_at: timestamp, meter_id: '23' });
      f.posts[0].resolve(response({ ok: true, deleted: 2 }));
      await tick();
      assert.match(f.reloads[0].url, /&meter_id=23$/);
      f.reloads[0].resolve(response({ ...initialHistory, items: [{ reading_at: neighbor }], total: 1 }));
      await tick();
      assert.ok(!f.tbody.innerHTML.includes(`data-at="${at}"`));
      assert.ok(f.tbody.innerHTML.includes(`data-at="${neighbor}"`));
      assert.equal(f.deletion.textContent, '✓ Deleted.');
    });
  }
}

test('A missing electricity reading has distinct feedback and refreshes the history', async () => {
  const f = form('electricity', 'import_t1');
  await tick();
  f.tbody.click({ target: { closest: () => ({ dataset: { at: history.items[0].reading_at } }) } });
  f.posts[0].resolve(response({ ok: true, deleted: 0 }));
  await tick();
  f.reloads[0].resolve(response({ ...history, items: [], total: 0 }));
  await tick();
  assert.equal(f.deletion.textContent, 'No reading deleted.');
  assert.doesNotMatch(f.tbody.innerHTML, /data-at=/);
});

test('Deleting the newly saved row cancels only its own delayed confirmation', async () => {
  const timers = [];
  const f = form('electricity', 'import_t1', fn => timers.push(fn));
  const pending = f.button.click();
  f.posts[0].resolve(response({ ok: true }));
  await tick();
  f.reloads[0].resolve(response(history));
  await tick();
  const at = history.items[0].reading_at;
  assert.ok(f.tbody.innerHTML.includes(`data-at="${at}"`));
  f.tbody.click({ target: { closest: () => ({ dataset: { at } }) } });
  assert.equal(f.posts[1].body.reading_at, '2026-12-17T12:00:00Z');
  f.posts[1].resolve(response({ ok: true, deleted: 1 }));
  await tick();
  f.reloads[1].resolve(response({ ...history, items: [], total: 0 }));
  timers.shift()();
  await pending;
  assert.equal(f.feedback.textContent, '');
  assert.equal(f.deletion.textContent, '✓ Deleted.');
});

for (const [prefix, field] of [['battery', 'charge'], ['electricity', 'import_t1']]) {
  test(`${prefix}: deleting a row while completing its indexes checks the visible time range`, async () => {
    const at = history.items[0].reading_at;
    const older = { reading_at: '2026-12-16 12:00:00' };
    const newer = { reading_at: '2026-12-18 12:00:00' };
    const outside = '✓ Saved. The reading is outside the visible page.';
    for (const [page, total, items, expected] of [
      [1, 1, [older], ''],
      [1, 3, [newer, older], ''],
      [1, 2, [newer], outside],
      [2, 2, [older], outside],
      [1, 2, [newer, { reading_at: at }], '✓ Saved.'],
    ]) {
      const f = form(prefix, field);
      f.input.value = '';
      f.complement.value = '15';
      const pending = f.button.click();
      const row = { dataset: { id: '18', at } };
      f.tbody.click({ target: { closest: () => row } });
      f.posts[0].resolve(response({ ok: true }));
      await tick();
      f.posts[1].resolve(response({ ok: true, deleted: 1 }));
      await tick();
      assert.equal(f.reloads[0].signal.aborted, true);
      f.reloads[1].resolve(response({ items, page, total, per_page: items.length }));
      await pending;
      assert.equal(f.feedback.textContent, expected);
      assert.equal(f.deletion.textContent, '✓ Deleted.');
    }
  });
}

for (const deleteFirst of [true, false]) {
  test(`Overlapping save and delete-all use the final history (delete started first: ${deleteFirst})`, async () => {
    for (const saveFirst of [true, false]) {
      for (const remains of [true, false]) {
        const f = form('gas', 'value');
        if (deleteFirst) f.deleteAll.click();
        const pending = f.button.click();
        if (!deleteFirst) f.deleteAll.click();
        const save = () => f.posts[deleteFirst ? 1 : 0].resolve(response({ ok: true }));
        const remove = () => f.posts[deleteFirst ? 0 : 1].resolve(response({ ok: true, deleted: 77 }));
        if (saveFirst) save();
        else remove();
        await tick();
        if (saveFirst) remove();
        else save();
        await tick();
        assert.equal(f.reloads[0].signal.aborted, true);
        f.reloads[1].resolve(response(remains ? history : { ...history, items: [], total: 0 }));
        await pending;
        assert.equal(f.feedback.textContent, remains ? '✓ Saved.' : '');
        assert.equal(f.deletion.textContent, '✓ Deleted.');
      }
    }
  });
}

test('A pending delete-all can clear an already displayed confirmation only for the same target', async () => {
  for (const switchTarget of [true, false]) {
    const f = form('battery', 'charge');
    f.deleteAll.click();
    if (switchTarget) {
      f.select.value = '2';
      const next = f.select.change();
      f.reloads[0].resolve(response(history));
      await next;
    }
    const pending = f.button.click();
    f.posts[1].resolve(response({ ok: true }));
    await tick();
    f.reloads.at(-1).resolve(response(history));
    await pending;
    assert.equal(f.feedback.textContent, '✓ Saved.');
    f.posts[0].resolve(response({ ok: true, deleted: 77 }));
    await tick();
    const page = f.nextPage();
    f.reloads.at(-1).resolve(response({ ...history, items: [], total: 0 }));
    await page;
    assert.equal(f.feedback.textContent, switchTarget ? '✓ Saved.' : '');
    assert.equal(f.deletion.textContent, '✓ Deleted.');
  }
});

test('A delayed delete-all response respects an empty history even if its own refresh fails', async () => {
  const timers = [];
  const f = form('water', 'value', fn => timers.push(fn));
  f.deleteAll.click();
  const pending = f.button.click();
  f.posts[1].resolve(response({ ok: true }));
  await tick();
  f.reloads[0].resolve(response({ ...history, items: [], total: 0 }));
  await tick();
  f.posts[0].resolve(response({ ok: true, deleted: 77 }));
  await tick();
  f.reloads[1].reject(new Error());
  await tick();
  await f.button.click();
  assert.equal(f.posts.length, 2);
  timers.shift()();
  await pending;
  assert.equal(f.feedback.textContent, '');
  assert.equal(f.deletion.textContent, '✓ Deleted.');
  assert.equal(f.button.hasAttribute('aria-disabled'), false);
});

test('A late history refresh after saving cannot erase the result of a later deletion', async () => {
  const f = form('gas', 'value');
  const pending = f.button.click();
  f.posts[0].resolve(response({ ok: true }));
  await tick();
  f.deleteAll.click();
  f.posts[1].resolve(response({ ok: true, deleted: 77 }));
  await tick();
  f.reloads[1].resolve(response({ ...history, items: [], total: 0 }));
  await tick();
  f.reloads[0].resolve(response(history));
  await pending;
  assert.equal(f.feedback.textContent, '');
  assert.equal(f.deletion.textContent, '✓ Deleted.');
  assert.equal(f.button.hasAttribute('aria-disabled'), false);
});

for (const [prefix, first, second] of [['battery', 'charge', 'discharge'], ['electricity', 'import_t1', 'import_t2']]) {
  test(`${prefix}: an index added during the POST can complete the same reading`, async () => {
    const f = form(prefix, first);
    const pending = f.button.click();
    f.complement.value = '15';
    f.posts[0].resolve(response({ ok: true }));
    await tick();
    f.reloads[0].resolve(response(history));
    await pending;
    assert.equal(f.input.value, '');
    assert.equal(f.complement.value, '15');
    const complete = f.button.click();
    assert.equal(f.posts[1].body.reading_at, f.posts[0].body.reading_at);
    assert.equal(f.posts[1].body[first], undefined);
    assert.equal(f.posts[1].body[second], 15);
    f.posts[1].resolve(response({ ok: true }));
    await tick();
    f.reloads[1].resolve(response(history));
    await complete;
    assert.equal(f.complement.value, '');
  });
}

test('The delayed save announcement describes the page visible at announcement time', async () => {
  for (const found of [true, false]) {
    const timers = [];
    const f = form('gas', 'value', fn => timers.push(fn));
    const pending = f.button.click();
    f.posts[0].resolve(response({ ok: true }));
    await tick();
    f.reloads[0].resolve(response({ ...history, items: found ? [] : history.items }));
    await tick();
    const next = f.nextPage();
    f.reloads[1].resolve(response({ ...history, page: 2, items: found ? history.items : [] }));
    await next;
    timers.shift()();
    await pending;
    assert.equal(f.feedback.textContent.includes('outside'), !found);
    assert.match(f.feedback.textContent, /Saved/);
  }
});
