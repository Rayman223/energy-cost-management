// ── Bootstrap : état serveur initial injecté par le template via un data block
// JSON (#dashboard-data, non exécutable → compatible CSP sans nonce). Ré-expose
// les globales window.__* attendues par le reste du fichier. dashboard.js est
// `defer` : le DOM (donc le data block) est déjà parsé à l'exécution. #98
(function () {
  var el = document.getElementById('dashboard-data');
  if (!el) return;
  var d;
  try { d = JSON.parse(el.textContent); } catch (e) { return; }
  window.APP_LOCALE = d.locale;
  window.APP_CURRENCY = d.currency;
  window.APP_TIMEZONE = d.timezone;
  window.__INIT_COST__ = d.initCost;
  window.__INIT_YEAR__ = d.initYear;
  window.__INIT_MONTH__ = d.initMonth;
  window.__INIT_GAS_COST__ = d.initGasCost;
  window.__INIT_GAS_YEAR__ = d.initGasYear;
  window.__INIT_GAS_MONTH__ = d.initGasMonth;
  window.__INIT_WATER_COST__ = d.initWaterCost;
  window.__INIT_WATER_YEAR__ = d.initWaterYear;
  window.__INIT_WATER_MONTH__ = d.initWaterMonth;
  window.__TARIFF_LINE_LABELS__ = d.tariffLineLabels;
  window.__TARIFF_GROUP_LABELS__ = d.tariffGroupLabels;
  window.__I18N__ = d.i18n;
})();

// ── Traduction des libellés rendus côté client (#223) ───────────────────────
// Le serveur sérialise le sous-catalogue `dash.*` / `common.*` dans le data
// block. Même convention de paramètres que Translator::t() côté PHP : `{name}`.
// Nommée `tr` et non `t` : plusieurs fonctions du fichier utilisent déjà `t`
// comme variable locale (total, delta), qui masquerait la fonction globale.
//
// La valeur retournée est interpolée telle quelle dans des templates `innerHTML` :
// aucune valeur de catalogue ne doit contenir de HTML, et toute donnée utilisateur
// passée en paramètre doit l'être via escapeHtml().
const I18N = (typeof window !== 'undefined' && window.__I18N__) || {};
function tr(key, params) {
  const message = Object.prototype.hasOwnProperty.call(I18N, key) ? I18N[key] : key;
  if (!params) return message;

  // Passe unique : une valeur substituée qui contiendrait « {autre} » (un nom de
  // grille saisi par l'utilisateur, p. ex.) ne doit pas être resubstituée ensuite.
  return message.replace(/\{(\w+)\}/g, (placeholder, name) => (
    Object.prototype.hasOwnProperty.call(params, name) ? String(params[name]) : placeholder
  ));
}

// Devise de la grille tarifaire, avec repli sur le profil si elle est absente.
// Aucun montant n’est converti.
const APP_LOCALE   = (typeof window !== 'undefined' && window.APP_LOCALE)   ? window.APP_LOCALE   : 'fr';
const APP_CURRENCY = (typeof window !== 'undefined' && window.APP_CURRENCY) ? window.APP_CURRENCY : 'EUR';
const expenseFormats = new Map();
function moneyFormat(currency) {
  if (typeof currency !== 'string' || !/^[A-Z]{3}$/.test(currency)) currency = APP_CURRENCY;
  if (!expenseFormats.has(currency)) {
    expenseFormats.set(currency, new Intl.NumberFormat(APP_LOCALE, { style: 'currency', currency }));
  }
  return expenseFormats.get(currency);
}
function formatMoney(v, currency) {
  return moneyFormat(currency).format(Number(v) || 0);
}
function currencySymbol(currency) {
  return moneyFormat(currency).formatToParts(0).find(p => p.type === 'currency').value;
}
// Prix unitaire du kWh : 2 décimales (le format monétaire) noieraient l'écart entre
// deux tarifs, d'où les 4 décimales — les séparateurs restent ceux de la locale.
const _rateFmt = new Intl.NumberFormat(APP_LOCALE, { minimumFractionDigits: 4, maximumFractionDigits: 4 });
function formatRate(v, currency) {
  return `${_rateFmt.format(Number(v) || 0)} ${currencySymbol(currency)}/kWh`;
}

// Le catalogue est plat (pas de pluralisation intégrée côté Translator) : on
// choisit la forme via Intl.PluralRules, qui applique les règles de la locale
// (le français range 0 et 1 dans « one », l'anglais seulement 1).
const _pluralRules = new Intl.PluralRules(APP_LOCALE);
function daysLabel(days) {
  const n = Number(days) || 0;
  const form = _pluralRules.select(n) === 'one' ? 'one' : 'other';
  return tr('dash.meta.days_' + form, { days: n });
}
// Divergence assumée entre les blocs : gaz et eau affichent la plage `from → to`
// juste avant le compteur, qui se suffit alors à lui-même (« 31 jours »). Le bloc
// électricité n'affiche pas de plage, d'où le préfixe `dash.meta.period`
// (« Période : 31 jours ») qui porte seul le contexte temporel.

// ── Rendu générique du détail de coût (piloté par cost.lines / kinds) ───────
// Le moteur de calcul renvoie une liste de lignes typées {key,kind,group,label,
// quantity,unit,rate,amount}. On les regroupe par nature — indépendant du pays.
const COST_GROUP_LABELS = (typeof window !== 'undefined' && window.__TARIFF_GROUP_LABELS__) || {};
const COST_LINE_LABELS = (typeof window !== 'undefined' && window.__TARIFF_LINE_LABELS__) || {};
const COST_GROUP_ORDER = ['energy', 'distribution', 'fixed', 'taxes', 'injection'];
// Un crédit se reconnaît à son kind (injection), indépendamment de la catégorie
// d'affichage désormais choisie librement par l'utilisateur.
const CREDIT_KINDS = ['injection_t1', 'injection_t2'];
function isCreditLine(ln) {
  return CREDIT_KINDS.indexOf(ln.kind) !== -1;
}

function costLineLabel(ln) {
  return ln.label || COST_LINE_LABELS[ln.key]
    || (ln.key === 'energy_dynamic' ? tr('dash.dynamic.energy_dynamic') : ln.key);
}
function costLineDetail(ln, currency) {
  const rate = ln.rate;
  if (rate == null || Number(rate) === 0) return '';
  const q = Number(ln.quantity) || 0;
  if (ln.kind === 'fixed_annual') {
    return tr('dash.detail.fixed_annual', { days: q, rate: (Number(rate) / 365).toFixed(5), cur: currencySymbol(currency) })
      + ` <span class="t-dim">${tr('dash.detail.fixed_annual_note', { rate: Number(rate).toFixed(2), cur: currencySymbol(currency) })}</span>`;
  }
  // La quantité de mois peut être fractionnaire quand la période est répartie
  // entre plusieurs grilles successives (proration multi-grilles).
  if (ln.kind === 'fixed_monthly') {
    return tr('dash.detail.fixed_monthly', {
      months: Number.isInteger(q) ? q : q.toFixed(2),
      rate: Number(rate).toFixed(2),
      cur: currencySymbol(currency),
    });
  }
  return `${q.toFixed(2)} × ${Number(rate).toFixed(7)} ${ln.unit || ''}`;
}
function costRow(currency) {
  return (label, detail, amount, cls = '') => `<div class="cost-line ${cls}">
    <span class="cl-label">${label}</span>
    <span class="cl-detail">${detail}</span>
    <span class="cl-amount">${amount == null ? '<span class="t-muted">—</span>' : formatMoney(amount, currency)}</span>
  </div>`;
}

// Génère les lignes groupées à partir de cost.lines, avec la fonction `row` locale.
function costLinesHtml(data, row, options = {}) {
  // Seuls les sous-totaux par grille restent interprétables sans conversion.
  if (data.mixed_currencies) return `<div class="cost-total-meta">${tariffSegmentsMeta(data)}</div>`;
  const c = data.cost;
  let html = '';
  COST_GROUP_ORDER.forEach((g) => {
    // Le prix mensuel et sa pondération restent informatifs même si l'énergie vaut zéro.
    const lines = (c.lines || []).filter((l) => l.group === g && (
      Number(l.amount) || Number(l.rate) || (l.key === 'energy_dynamic' && options.energyNote)
    ));
    if (!lines.length) return;
    const allCredit = lines.every(isCreditLine);
    html += `<div class="cost-group-label ${allCredit ? 'cost-group-label--credit' : ''}">${COST_GROUP_LABELS[g] || g}</div>`;
    lines.forEach((l) => {
      const label = l.key === 'energy_dynamic' && options.energyLabel ? options.energyLabel : costLineLabel(l);
      html += row(label, costLineDetail(l, data.currency), l.amount, isCreditLine(l) ? 'credit' : '');
    });
    if (g === 'energy') html += options.energyNote || '';
  });
  return html;
}
// Lignes Total / HTVA / TVA à partir du taux de la grille (cost.vat_rate).
// vat_rate est null quand la période couvre plusieurs grilles de taux différents :
// le détail HTVA reste la somme exacte des sous-périodes, mais aucun taux unique
// n'est affichable.
function costVatRows(data, row) {
  if (data.mixed_currencies) return '';
  const c = data.cost;
  const mixedVat = (c.vat_rate == null);
  const vr       = mixedVat ? null : c.vat_rate;
  const factor   = mixedVat ? '' : `÷ ${(1 + vr / 100).toFixed(2)}`;
  return row(tr('dash.cost.total_incl_vat'), '', c.total, 'total')
    + row(tr('dash.cost.of_which_excl_vat'), factor, c.htva, 'vat')
    + row(mixedVat ? tr('dash.cost.of_which_vat') : tr('dash.cost.of_which_vat_rate', { rate: vr }),
          `${formatMoney(Math.abs(c.total), data.currency)} − ${formatMoney(Math.abs(c.htva), data.currency)}`,
          c.vat_included, 'vat vat-highlight');
}

// Échappement HTML des valeurs interpolées dans les templates `innerHTML`.
// Les noms de grilles sont saisis par l'utilisateur, et ceux du catalogue partagé
// (user_id NULL) sont diffusés à tous les comptes : jamais injectés bruts.
function escapeHtml(v) {
  return String(v ?? '').replace(/[&<>"']/g, (ch) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
  })[ch]);
}

// Lignes « meta » détaillant les sous-périodes tarifaires d'une période couverte
// par plusieurs grilles successives. Vide quand une seule grille s'applique.
function tariffSegmentsMeta(data) {
  const segs = data.tariff_segments || [];
  if (segs.length < 2) return '';
  const _d = (iso) => String(iso).slice(8, 10) + '/' + String(iso).slice(5, 7);
  return segs.map((s) => `<span>${tr('dash.meta.segment', {
    name: escapeHtml(s.name),
    from: _d(s.from),
    to: _d(s.to),
    days: s.days,
    total: formatMoney(s.total, s.currency ?? data.currency),
  })}</span>`).join('');
}

// Motif d'indisponibilité : `reason_key` est une clé de catalogue posée par le
// serveur (traduite ici), `reason` le texte technique historique.
// `fallbackKey` couvre les réponses sans motif.
function reasonText(data, fallbackKey) {
  if (data && data.reason_key) return tr(data.reason_key);
  if (data && data.reason) return data.reason;
  return tr(fallbackKey);
}

function reasonHtml(data, fallbackKey) {
  return escapeHtml(reasonText(data, fallbackKey));
}

// Avertissement de couverture tarifaire incomplète (#6) : le montant affiché
// prolonge la dernière grille connue sur les jours qu'aucune grille ne couvre.
// Vide — donc invisible — dès que la période est entièrement tarifée.
function tariffGapHtml(data) {
  const gap = data && data.tariff_gap;
  if (!gap) return '';

  const _d = (iso) => String(iso).slice(8, 10) + '/' + String(iso).slice(5, 7);
  const message = gap.days >= gap.total_days
    ? tr('dash.warn.no_tariff')
    : tr('dash.warn.tariff_gap', { days: daysLabel(gap.days), from: _d(gap.from), to: _d(gap.to) });

  return `<div class="tariff-warn">⚠ ${message} ${tr('dash.warn.tariff_gap_hint')}</div>`;
}

function releaseMonthlyScrollSpace() {
  const page = document.body;
  if (!page.style.minHeight) return;

  const visibleBottom = window.scrollY + document.documentElement.clientHeight;
  const dashboardHeight = page.querySelector('.wrap').offsetHeight;
  page.style.minHeight = dashboardHeight < visibleBottom ? `${visibleBottom}px` : '';
}

window.addEventListener('scroll', releaseMonthlyScrollSpace, { passive: true });
window.addEventListener('resize', releaseMonthlyScrollSpace);

function updateMonthlyLayout(update) {
  const rootStyle = document.documentElement.style;
  const overflowAnchor = rootStyle.overflowAnchor;
  // Réserver la place visible avant de remplacer le détail, même en bas de page.
  document.body.style.minHeight = `${window.scrollY + document.documentElement.clientHeight}px`;
  rootStyle.overflowAnchor = 'none';
  try {
    update();
  } finally {
    releaseMonthlyScrollSpace();
    rootStyle.overflowAnchor = overflowAnchor;
  }
}

const NOW_YEAR = window.__INIT_YEAR__;
const NOW_MONTH = window.__INIT_MONTH__;
const monthNames = format => Array.from({ length: 12 }, (_, i) => {
  const name = new Date(2000, i, 1).toLocaleDateString(APP_LOCALE, { month: format });
  return name.charAt(0).toUpperCase() + name.slice(1);
});
const MONTHS_SHORT = monthNames('short');
const MONTH_NAMES = monthNames('long');
let panelGeneration = 0;

async function fetchMonthCost(action, year, month) {
  try {
    const response = await fetch(`api?action=${action}&year=${year}&month=${month}`);
    const data = await response.json();
    const volumeOnly = action === 'water_month_cost' && !data?.cost && Number.isFinite(data?.delta_m3);
    const validResult = data?.available === true && (Number.isFinite(data.cost?.total) || volumeOnly);
    if (response.ok && (data?.available === false || validResult)) return data;
    if (typeof data?.request_id === 'string' && data.request_id) {
      return { loadError: tr('dash.load_error_reference', { reference: data.request_id }) };
    }
  } catch {
    // Une panne réseau ou une réponse non JSON produit le même message public.
  }
  return { loadError: tr('dash.load_error') };
}

// Comme sur les onglets, ne pas présenter une somme de devises différentes
// comme un montant dans la devise du profil.
function monthTotal(data) {
  if (data.mixed_currencies) return tr('dash.annual.expenses_mixed');
  return data.cost?.total == null ? '—' : formatMoney(data.cost.total, data.currency);
}

function monthTotalHtml(data) {
  const cls = data.mixed_currencies ? 'cost-total-unit' : 'cost-total-amount';
  return `<div class="${cls}">${escapeHtml(monthTotal(data))}</div>`;
}

function monthResult(kind, data) {
  if (data.loadError) return data.loadError;
  if (!data.available) return reasonText(data, `dash.empty.${kind}_reason`);
  if (!data.cost && kind === 'water') {
    const volume = tr('dash.status.volume', { volume: Number(data.delta_m3).toLocaleString(APP_LOCALE, { maximumFractionDigits: 3 }) });
    return data.is_projection ? tr('dash.water.projection') + ' ' + volume : volume;
  }
  if (data.cost?.total == null) return tr('dash.overview.cost_unavailable');
  const cost = monthTotal(data);
  if (data.mixed_currencies) return cost;
  if (data.tariff_gap || data.dynamic_unavailable_reason_key) return tr('dash.overview.partial_cost', { cost: cost });
  if (data.is_projection) return tr('dash.overview.projected_cost', { cost: cost });
  return tr('dash.overview.estimated_cost', { cost: cost });
}

// Un seul numéro de demande par énergie couvre les deux modes, cache compris.
// Le contenu d’un panneau masqué peut finir de charger, sans annonce tardive.
function initCostNavigation(kind, initialYear, initialMonth, initialCost, render, renderCard) {
  const prefix = kind === 'electricity' ? '' : kind + '-';
  const action = kind === 'electricity' ? 'month_cost' : kind + '_month_cost';
  const get = id => document.getElementById(prefix + id);
  const content = get('cost-content');
  const status = get('cost-status');
  const panel = document.getElementById('dashboard-' + kind);
  const energy = document.getElementById(`dashboard-${kind}-title`).textContent.trim();
  const prev = get('nav-prev');
  const next = get('nav-next');
  const yearCache = new Map();
  let year = initialYear, month = initialMonth, mode = 'month';
  let latestRequest = 0;

  function updateNav() {
    const annual = mode === 'year';
    const period = annual ? String(year) : MONTH_NAMES[month - 1] + ' ' + year;
    get('nav-label').textContent = period;
    prev.setAttribute('aria-disabled', String(year <= 2000 && (annual || month === 1)));
    next.setAttribute('aria-disabled', String(year >= NOW_YEAR && (annual || month >= NOW_MONTH)));
    prev.title = annual ? tr('dash.nav.prev_year') : tr('dash.nav.prev_month');
    next.title = annual ? tr('dash.nav.next_year') : tr('dash.nav.next_month');
    prev.setAttribute('aria-label', prev.title);
    next.setAttribute('aria-label', next.title);
    for (const value of ['month', 'year']) {
      const button = get('mode-' + value);
      button.classList.toggle('active', mode === value);
      button.setAttribute('aria-pressed', String(mode === value));
    }
    get('year-overview-wrap').classList.toggle('is-hidden', !annual);
    content.classList.toggle('is-hidden', annual);
    return period;
  }

  function cached(y, m) {
    return y === initialYear && m === initialMonth ? initialCost : null;
  }

  function yearCardCost(y, m) {
    const key = `${y}-${m}`;
    // Partager la requête même si l’on quitte puis rouvre la grille avant
    // sa réponse. Seules les erreurs nécessitent une nouvelle tentative.
    if (!yearCache.has(key)) {
      const result = cached(y, m) || fetchMonthCost(action, y, m);
      yearCache.set(key, Promise.resolve(result).then(data => {
        if (data.loadError) yearCache.delete(key);
        return data;
      }));
    }
    return yearCache.get(key);
  }

  async function loadYear(y, selected, request) {
    const grid = get('year-overview-grid');
    grid.innerHTML = '';
    const pending = [];
    for (let m = 1; m <= 12; m++) {
      const future = y === NOW_YEAR && m > NOW_MONTH;
      const card = document.createElement('button');
      card.type = 'button';
      card.disabled = future;
      card.className = 'year-month-card' + (m === selected ? ' active' : '');
      card.dataset.month = m;
      card.innerHTML = `<span class="ymc-label">${MONTH_NAMES[m-1]}</span>
        <span class="ymc-cost ymc-loading">${future ? '—' : '…'}</span>
        <span class="ymc-kwh"></span>
        <span class="ymc-savings"></span>
        <span class="ymc-status ymc-nd"></span>`;
      grid.appendChild(card);
      if (future) continue;
      card.addEventListener('click', () => {
        if (request !== latestRequest) return;
        month = m;
        setMode('month');
        // La commande peut être hors écran après les dernières cartes sur mobile.
        get('mode-month').focus();
      });
      pending.push(yearCardCost(y, m).then(data => {
        if (request === latestRequest) {
          renderCard(card, data);
          if (data.loadError) card.querySelector('.ymc-status').textContent = data.loadError;
        }
        return data;
      }));
    }
    const results = await Promise.all(pending);
    const errors = results.filter(data => data.loadError).length;
    const available = results.filter(data => data.available).length;
    return tr('dash.status.year', { available: available, missing: results.length - available - errors, errors: errors });
  }

  async function load(announce = true) {
    const request = ++latestRequest;
    // La carte active doit correspondre au mois qu’ouvrira le mode mensuel.
    if (year === NOW_YEAR) month = Math.min(month, NOW_MONTH);
    const y = year, m = month;
    const period = updateNav();
    status.textContent = '';
    let result;
    if (mode === 'year') {
      result = await loadYear(y, m, request);
    } else {
      let data = cached(y, m);
      if (!data) {
        updateMonthlyLayout(() => {
          if (!content.style.minHeight) content.style.minHeight = `${content.offsetHeight}px`;
          content.innerHTML = `<div class="async-note">${tr('common.loading')}</div>`;
        });
        data = await fetchMonthCost(action, y, m);
      }
      if (request !== latestRequest) return;
      updateMonthlyLayout(() => {
        content.style.minHeight = '';
        if (data.loadError) {
          content.innerHTML = `<div class="async-note async-note--error">${escapeHtml(data.loadError)}</div>`;
        } else {
          render(data, y, m);
        }
      });
      result = monthResult(kind, data);
    }
    // Le panneau a pu être rouvert avant le rendu. Seul un changement
    // d’onglet entre ce rendu et l’annonce rend celle-ci obsolète.
    if (!announce || panel.hidden || request !== latestRequest) return;
    const generation = panelGeneration;
    afterPageUpdate(() => {
      if (request === latestRequest && generation === panelGeneration && !panel.hidden) {
        status.textContent = tr('dash.status.result', { energy: energy, period: period, result: result });
      }
    });
  }

  function setMode(value) {
    if (mode === value) return;
    mode = value;
    updateMonthlyLayout(load);
  }

  for (const [button, step] of [[prev, -1], [next, 1]]) {
    button.addEventListener('click', () => {
      if (button.getAttribute('aria-disabled') === 'true') return;
      if (mode === 'year') year += step;
      else {
        month += step;
        if (month < 1) { month = 12; year--; }
        if (month > 12) { month = 1; year++; }
      }
      load();
    });
  }
  // Le mois initial du gaz et de l’eau dépend des relevés. Un index daté
  // hors des bornes ne doit ni ouvrir ces périodes ni fournir leur coût.
  if (year < 2000 || year > NOW_YEAR || (year === NOW_YEAR && month > NOW_MONTH)) {
    year = NOW_YEAR;
    month = NOW_MONTH;
    load(false);
  } else {
    updateNav();
    if (initialCost) render(initialCost, year, month);
    // En mode dégradé le serveur n’a pas pu charger cette période. Ne pas
    // mettre en cache une absence de données fictive : la navigation réessaie.
    else content.innerHTML = `<div class="async-note async-note--error">${tr('dash.load_error')}</div>`;
  }
  return setMode;
}

// ── Electricity cost navigation ────────────────────────────────────────────
(function () {
  function renderCostContent(data, navYear, navMonth) {
    const el = document.getElementById('cost-content');
    if (!data || !data.available) {
      el.innerHTML = `<div class="no-tariff">
        <strong>${tr('dash.empty.electricity')}</strong>
        ${reasonHtml(data, 'dash.empty.electricity_reason')}
      </div>`;
      return;
    }
    const c = data.cost;
    const d = data.deltas || {};
    const t1 = +(d.prelev_jour ?? 0);
    const t2 = +(d.prelev_nuit ?? 0);
    const e1 = +(d.injec_jour  ?? 0);
    const e2 = +(d.injec_nuit  ?? 0);

    const row = costRow(data.currency);
    // Informational row displaying a kWh value (no € amount column)
    function solarKwhRow(label, kwhVal) {
      const kwhStr = kwhVal != null ? Number(kwhVal).toFixed(2) + ' kWh' : '—';
      return `<div class="cost-line">
        <span class="cl-label">${label}</span>
        <span class="cl-detail"></span>
        <span class="cl-amount t-green">${kwhStr}</span>
      </div>`;
    }

    const isCurrentMonth = (navYear === NOW_YEAR && navMonth === NOW_MONTH);
    const periodLabel    = isCurrentMonth ? tr('dash.period.current_month') : `${MONTHS_SHORT[navMonth-1]} ${navYear}`;
    const costWarning = data.dynamic_unavailable_reason_key
      ? `<div class="tariff-warn">${escapeHtml(tr(data.dynamic_unavailable_reason_key))}</div>`
      : '';
    const registerRates = data.mixed_currencies ? null : c.net_cost_per_kwh_by_register;
    const registerRateHint = registerRates
      ? tr('dash.total.register_rate_hint') + (c.register_costs_prorated ? ' ' + tr('dash.total.register_rate_indexed_hint') : '')
      : '';

    el.innerHTML = tariffGapHtml(data) + costWarning + `<div class="cost-wrap">
      <div class="cost-lines">
        ${costLinesHtml(data, row, {
          energyLabel: data.resolution === 'monthly' ? tr('dash.cost.energy_variable') : null,
          energyNote: monthlyPriceNote(data),
        })}

        ${c.solar_produced != null ? `
        <div class="cost-group-label cost-group-label--solar">☀ ${tr('dash.solar.group')}</div>
        ${solarKwhRow(tr('dash.solar.produced'), c.solar_produced)}
        ${solarKwhRow(
            c.self_consumption_pct != null
              ? tr('dash.solar.self_consumed_pct', { pct: Number(c.self_consumption_pct).toFixed(1) })
              : tr('dash.solar.self_consumed'),
            c.solar_consumed
        )}
        ${data.mixed_currencies ? '' : row(tr('dash.solar.savings'),
              tr('dash.solar.savings_detail', {
                kwh: Number(c.solar_consumed).toFixed(2),
                rate: Number(c.solar_savings_rate).toFixed(6),
                cur: currencySymbol(data.currency),
              }),
              c.solar_savings, 'credit')}
        ` : ''}

        <div class="cost-group-sep"></div>
        ${costVatRows(data, row)}
      </div>
      <div class="cost-total-card">
        <div>
          <div class="cost-total-label">${periodLabel}</div>
          ${monthTotalHtml(data)}
          ${!data.mixed_currencies && c.net_cost_per_kwh != null ? `
          <div class="cost-total-unit" title="${escapeHtml(tr('dash.total.net_per_kwh_hint'))}">${tr('dash.total.net_per_kwh', { rate: formatRate(c.net_cost_per_kwh, data.currency) })}</div>
          ` : ''}
          ${registerRates ? `
          <div class="cost-total-unit" title="${escapeHtml(registerRateHint)}">
            <div>${tr('dash.total.register_rate_t1', { rate: registerRates.t1 == null ? '—' : formatRate(registerRates.t1, data.currency) })}</div>
            <div>${tr('dash.total.register_rate_t2', { rate: registerRates.t2 == null ? '—' : formatRate(registerRates.t2, data.currency) })}</div>
          </div>
          ` : ''}
        </div>
        <div class="cost-total-meta">
          <span>${tr('dash.meta.tariff', { name: escapeHtml(data.tariff_name ?? '—') })}</span>
          ${data.mixed_currencies ? '' : tariffSegmentsMeta(data)}
          <span>${tr('dash.meta.import_t1', { kwh: t1.toFixed(2) })}</span>
          <span>${tr('dash.meta.import_t2', { kwh: t2.toFixed(2) })}</span>
          <span>${tr('dash.meta.export_t1', { kwh: e1.toFixed(2) })}</span>
          <span>${tr('dash.meta.export_t2', { kwh: e2.toFixed(2) })}</span>
          ${c.solar_produced != null ? `
          <span class="t-green">☀ ${tr('dash.meta.solar_produced', { kwh: Number(c.solar_produced).toFixed(2) })}</span>
          <span class="t-green">${tr('dash.meta.self_consumed', { kwh: Number(c.solar_consumed).toFixed(2) })}${c.self_consumption_pct != null ? ` (${Number(c.self_consumption_pct).toFixed(1)} %)` : ''}</span>
          ${data.mixed_currencies ? '' : `<span class="t-green">${tr('dash.meta.savings', { amount: formatMoney(c.solar_savings, data.currency) })}</span>`}
          ` : (d.solar != null ? `<span>${tr('dash.meta.solar', { kwh: Number(d.solar).toFixed(2) })}</span>` : '')}
          <span>${tr('dash.meta.period', { days: daysLabel(data.days) })}</span>
        </div>
      </div>
    </div>`;

    // ── Tarif dynamique (day-ahead) ───────────────────────────────────────
    if (data.dynamic && !data.mixed_currencies) {
      el.innerHTML += renderDynamicSection(data.dynamic, c, data);
    }
  }

  // Les informations mensuelles appartiennent au coût variable, indépendamment
  // de la résolution de la simulation dynamique affichée plus bas.
  function monthlyPriceNote(data) {
    if (!data || data.resolution !== 'monthly') return '';
    const months = data.monthly_prices && data.monthly_prices.length
      ? data.monthly_prices
      : [{ weighting: data.load_weighting, partial: data.monthly_partial }];
    return months.map(price => {
      let key = 'dash.dynamic.weighting_baseload';
      if (price.weighting === 'standard_profile') key = 'dash.dynamic.weighting_standard_profile';
      else if (price.weighting === 'actual_load') key = 'dash.dynamic.weighting_actual_load';
      const estimated = price.weighting !== 'standard_profile' || price.partial === true;
      const month = price.month ? `${escapeHtml(price.month)} — ` : '';
      const profile = price.profile_code ? ` (${escapeHtml(price.profile_code)})` : '';
      const provisional = price.partial === true ? ` ${tr('dash.dynamic.monthly_provisional')}` : '';
      return `<div class="cost-formula-note${estimated ? ' cost-formula-note--fallback' : ''}">${
        month}${tr('dash.dynamic.resolution_monthly')} ${tr(key)}${profile}${provisional}</div>`;
    }).join('');
  }

  // `main` est la réponse de facturation : elle dit quelles sous-périodes du mois
  // sont RÉELLEMENT indexées (#245), là où `dyn` est toujours une projection
  // tout-dynamique. Sans aucun jour indexé, la section devient un comparatif
  // « et si ? » — informatif, donc replié plutôt qu'affiché comme un coût dû.
  function renderDynamicSection(dyn, classic, main) {
    const dynamicDays = main ? (main.dynamic_days || 0) : 0;
    const simulated = dyn ? (dyn.is_simulation === true || (!dyn.available && dynamicDays === 0)) : true;
    const head = simulated ? '' : `<div class="cost-group-label cost-group-label--solar mt-8">⚡ ${tr('dash.dynamic.group')}</div>`;

    // Mois à cheval sur un changement de contrat : dire combien de jours ont été
    // facturés au prix de marché, sinon l'écart avec le total classique paraît faux.
    const mixedNote = (main && main.is_mixed && dynamicDays > 0)
      ? `<div class="cost-formula-note">${tr('dash.dynamic.mixed_period', { dynamic: dynamicDays, total: main.days })}</div>`
      : '';

    const wrap = (inner) => {
      const body = `<div class="cost-wrap mt-18"><div class="cost-lines">${inner}</div></div>`;
      return simulated
        ? `<details class="dynamic-simulation mt-18"><summary>⚡ ${tr('dash.dynamic.simulation_title')}</summary>${body}</details>`
        : body;
    };

    if (!dyn || !dyn.available) {
      return wrap(`${head}
        <div class="no-tariff mt-10">${reasonHtml(dyn, 'dash.dynamic.unavailable')}</div>`);
    }

    const currency = dyn.currency ?? main.currency;
    const dc            = dyn.cost || {};
    const classicTotal  = classic ? classic.total : null;
    const classicEnergy = classic ? (classic.energy_total || 0) : null;
    const dynTotal      = dc.total;
    const diff          = (classicTotal != null && dynTotal != null) ? (dynTotal - classicTotal) : null;
    const diffPct       = (diff != null && classicTotal) ? (diff / Math.abs(classicTotal) * 100) : null;

    const eur = (v) => {
      if (v == null) return '<span class="t-muted">—</span>';
      return formatMoney(v, currency);
    };
    const line = (label, detailStr, amount, cls = '') => `<div class="cost-line ${cls}">
        <span class="cl-label">${label}</span>
        <span class="cl-detail">${detailStr}</span>
        <span class="cl-amount">${eur(amount)}</span>
      </div>`;

    let dailyRows = '';
    (dyn.daily || []).forEach(d => {
      dailyRows += `<tr>
        <td>${d.day}</td>
        <td>${Number(d.import_kwh).toFixed(2)} kWh</td>
        <td>${formatMoney(d.energy_dynamic, currency)}</td></tr>`;
    });
    const dailyTable = dailyRows ? `<div class="cost-group-label">${tr('dash.dynamic.daily_title')}</div>
      <div class="daily-scroll">
        <table class="daily-table">
          <thead><tr>
            <th>${tr('dash.dynamic.col_day')}</th>
            <th>${tr('dash.dynamic.col_import')}</th>
            <th>${tr('dash.dynamic.col_energy', { cur: currencySymbol(currency) })}</th>
          </tr></thead>
          <tbody>${dailyRows}</tbody>
        </table>
      </div>` : '';

    const diffLabel = diff == null ? '' : (diff <= 0 ? tr('dash.dynamic.saving_vs') : tr('dash.dynamic.extra_vs'));

    // Formule d'indexation réellement appliquée au prix de marché (#228). Le prix spot
    // n'est pas ce que facture un fournisseur : rendre coefficient et marge visibles
    // évite de croire à un écart de calcul. Deux cas méritent un avertissement plutôt
    // qu'une note neutre — un coefficient rejeté (la formule ne correspond à rien de
    // saisi) et une marge reprise du profil faute de ligne en grille.
    // Résolution effective du calcul (#230) : en mode 15 min, l'utilisateur doit
    // pouvoir distinguer un calcul réellement quart-horaire d'un repli à l'heure, et
    // savoir ce qui a manqué. En mode horaire assumé, pas de note — rien à signaler.
    let resolutionNote = '';
    if (dyn.resolution === 'monthly') {
      resolutionNote = monthlyPriceNote(dyn);
    } else if (dyn.resolution === 'quarter') {
      resolutionNote = `<div class="cost-formula-note">${tr('dash.dynamic.resolution_quarter')}</div>`;
    } else if (dyn.resolution_requested === 'quarter') {
      resolutionNote = `<div class="cost-formula-note cost-formula-note--fallback">${
        dyn.resolution_fallback === 'no_quarter_prices'
          ? tr('dash.dynamic.resolution_fallback_prices')
          : tr('dash.dynamic.resolution_fallback_readings')}</div>`;
    }

    const f = dyn.formula;
    let formulaKey = 'dash.dynamic.formula';
    if (f && f.coefficient_rejected) formulaKey = 'dash.dynamic.formula_rejected';
    else if (f && f.offset_source === 'profile') formulaKey = 'dash.dynamic.formula_fallback';

    const formulaNote = f ? `<div class="cost-formula-note${formulaKey === 'dash.dynamic.formula' ? '' : ' cost-formula-note--fallback'}">${
      tr(formulaKey, {
        coef: Number(f.spot_coefficient ?? 1).toFixed(4),
        offset: Number(f.spot_offset_ttc ?? 0).toFixed(5),
        vat: Number(f.vat_rate ?? 0).toFixed(2),
        cur: currencySymbol(currency),
      })}</div>` : '';

    return wrap(`
      ${head}
      ${mixedNote}
      ${line(tr('dash.dynamic.energy_dynamic'),
            tr('dash.dynamic.energy_detail', {
              kwh: Number(dyn.matched_kwh ?? 0).toFixed(2),
              rate: dyn.avg_price_kwh != null ? Number(dyn.avg_price_kwh).toFixed(5) : '—',
              cur: currencySymbol(currency),
              coverage: Number(dyn.coverage_pct ?? 0).toFixed(0),
            }),
            dyn.energy_dynamic)}
      ${resolutionNote}
      ${formulaNote}
      ${line(tr('dash.dynamic.energy_classic'), '', classicEnergy)}
      <div class="cost-group-sep"></div>
      ${line(tr('dash.dynamic.total_dynamic'), '', dynTotal, 'total')}
      ${line(tr('dash.dynamic.total_classic'), '', classicTotal)}
      ${diff != null ? line(diffLabel, diffPct != null ? `${diffPct > 0 ? '+' : ''}${diffPct.toFixed(1)} %` : '', diff, diff <= 0 ? 'credit' : '') : ''}
      ${dailyTable}`);
  }

  function updateYearCard(card, data) {
    const costEl    = card.querySelector('.ymc-cost');
    const kwhEl     = card.querySelector('.ymc-kwh');
    const savingsEl = card.querySelector('.ymc-savings');
    const statusEl  = card.querySelector('.ymc-status');
    costEl.classList.remove('ymc-loading');
    if (!data || !data.available) {
      costEl.textContent = '—';
      statusEl.textContent = data?.loadError || reasonText(data, 'dash.empty.electricity_reason');
    } else {
      const savings = data.mixed_currencies ? null : data.cost?.solar_savings;
      const d       = data.deltas || {};
      const kwh     = (d.prelev_jour ?? 0) + (d.prelev_nuit ?? 0);
      costEl.textContent = monthTotal(data);
      kwhEl.textContent  = kwh ? kwh.toFixed(1) + ' kWh' : '';
      if (data.dynamic_unavailable_reason_key) {
        statusEl.textContent = tr(data.dynamic_unavailable_reason_key);
      }
      if (savingsEl) {
        savingsEl.textContent = savings != null && savings > 0 ? '☀ −' + formatMoney(savings, data.currency) : '';
      }
    }
  }

  window.setNavMode = initCostNavigation(
    'electricity', window.__INIT_YEAR__, window.__INIT_MONTH__, window.__INIT_COST__,
    renderCostContent, updateYearCard
  );
})();

// ── Récapitulatif annuel toutes énergies (#41) ─────────────────────────────
// Un tableau : registres électricité un par un, gaz en m³ ET en kWh, eau en m³,
// chaque énergie close par son coût annuel. Chargé APRÈS le rendu de la page
// (le serveur ne transmet que l'année amorcée) : l'estimation électricité sur
// 365 jours est trop lourde pour le chemin synchrone du dashboard.
(function () {
  const label   = document.getElementById('annual-nav-label');
  const content = document.getElementById('annual-content');
  const prevBtn = document.getElementById('annual-nav-prev');
  const nextBtn = document.getElementById('annual-nav-next');
  const currentAmount = document.getElementById('dashboard-annual-amount');
  const currentNote = document.getElementById('dashboard-annual-note');
  if (!label || !content || !prevBtn || !nextBtn) return;

  // Année amorcée par le serveur (année courante UTC), déjà transmise pour la
  // navigation des coûts : la redemander sous un second nom la ferait diverger.
  const NOW_YEAR = window.__INIT_YEAR__ || new Date().getUTCFullYear();
  // Plancher de navigation, aligné sur AnnualConsumptionService::MIN_YEAR : sans
  // lui, la flèche « ← » descend indéfiniment sur des requêtes vouées au 422.
  const MIN_YEAR = 2000;
  let annualYear = NOW_YEAR;

  // Volumes : deux décimales, séparateurs de la locale du profil — même exigence
  // que formatMoney(), les `toFixed()` bruts affichant un point décimal partout.
  const _qtyFmt = new Intl.NumberFormat(APP_LOCALE, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  // Partage aussi les requêtes en cours : revenir sur une année avant que le
  // premier appel aboutisse ne redemande pas trois estimations.
  const annualCache = new Map();

  // Libellés des registres en clés LITTÉRALES et non concaténées : une clé
  // construite (`'dash.annual.' + key`) échapperait à DashboardJsCatalogTest, qui
  // est le seul garde-fou contre une traduction manquante rendue à l'écran.
  const REGISTER_LABELS = {
    import_t1:  () => tr('dash.annual.import_t1'),
    import_t2:  () => tr('dash.annual.import_t2'),
    export_t1:  () => tr('dash.annual.export_t1'),
    export_t2:  () => tr('dash.annual.export_t2'),
    production: () => tr('dash.annual.production'),
  };

  // Une valeur absente se lit « — », jamais « 0 » : sans relevé, on ne sait pas
  // que la consommation était nulle.
  function qty(value, unit) {
    if (value === null || value === undefined) return '<span class="t-muted">—</span>';
    return `${_qtyFmt.format(Number(value))} ${unit}`;
  }

  function expenseAmount(value, currency) {
    if (!Number.isFinite(value) || typeof currency !== 'string' || !/^[A-Z]{3}$/.test(currency)) return '—';
    return formatMoney(value, currency);
  }

  function expenseNote(expenses) {
    if (expenses?.mixed_currencies) return tr('dash.annual.expenses_mixed');
    if (expenses?.total == null) return tr('dash.overview.cost_unavailable');
    return expenses.partial ? tr('dash.annual.expenses_partial') : '';
  }

  function updateCurrentExpenses(data) {
    if (currentAmount) currentAmount.textContent = expenseAmount(data?.expenses?.total, data?.expenses?.currency);
    if (currentNote) currentNote.textContent = expenseNote(data?.expenses);
  }

  function row(item, total, cost, cls) {
    return `<tr class="${cls || ''}">
      <td class="at-item">${item}</td>
      <td class="at-total">${total}</td>
      <td class="at-cost">${cost || ''}</td>
    </tr>`;
  }

  function groupRow(title) {
    return `<tr class="annual-group"><th colspan="3">${title}</th></tr>`;
  }

  function noteRow(note) {
    return `<tr><td colspan="3"><span class="at-note">${note}</span></td></tr>`;
  }

  /** Ligne « — » motivée, pour une énergie sans données ou sans tarif. */
  function unavailableRow(block) {
    return row(`<span class="t-muted">${reasonHtml(block, 'dash.annual.no_data')}</span>`, '', '');
  }

  function electricityRows(block) {
    let html = groupRow(tr('dash.annual.electricity'));
    if (!block || !block.available) return html + unavailableRow(block);
    const money = (value) => expenseAmount(value, block.currency);

    (block.registers || []).forEach((r) => {
      const labelFn = REGISTER_LABELS[r.key];
      html += row(labelFn ? labelFn() : escapeHtml(r.key), qty(r.kwh, 'kWh'), money(r.cost));
      if (r.key === 'import_t2') {
        html += row(tr('dash.annual.import_total'), qty(block.import_kwh, 'kWh'), money(block.import_cost), 'annual-volume-subtotal');
      } else if (r.key === 'export_t2') {
        html += row(tr('dash.annual.export_total'), qty(block.export_kwh, 'kWh'), money(block.export_cost), 'annual-volume-subtotal');
      }
    });

    const householdNote = block.household_kwh == null
      ? tr('dash.annual.household_missing_pv') : tr('dash.annual.household_formula');
    html += row(tr('dash.annual.household') + ` <span class="at-note">${householdNote}</span>`, qty(block.household_kwh, 'kWh'), '', 'annual-volume-subtotal');
    html += row(tr('dash.annual.other_cost'), '', money(block.other_cost));
    if (block.rounding_adjustment != null && block.rounding_adjustment !== 0) {
      html += row(tr('dash.annual.rounding_adjustment'), '', money(block.rounding_adjustment));
    }
    html += noteRow(tr('dash.annual.cost_note'));
    if (block.costs_prorated) {
      html += noteRow(tr('dash.annual.prorated_note'));
    }

    return html + row(tr('dash.annual.cost_total'), '', money(block.cost), 'annual-subtotal');
  }

  function gasRows(block) {
    let html = groupRow(tr('dash.gas'));
    if (!block || (!block.available && block.m3 == null)) return html + unavailableRow(block);

    html += row(tr('dash.annual.volume'), qty(block.m3, 'm³'), '');

    // kWh absent = aucune grille gaz sur l'année : le volume reste affiché, et le
    // motif porté par la réponse dit pourquoi la conversion manque.
    const pcs = block.pcs != null ? ` <span class="at-note">${tr('dash.annual.pcs', { value: _qtyFmt.format(Number(block.pcs)) })}</span>` : '';
    const cost = expenseAmount(block.cost, block.currency);
    html += row(tr('dash.annual.energy'), qty(block.kwh, 'kWh') + (block.kwh != null ? pcs : ''), cost);

    if (block.kwh == null && block.reason_key) {
      html += row(`<span class="t-muted">${tr(block.reason_key)}</span>`, '', '');
    }

    return html + row(tr('dash.annual.cost_total'), '', cost, 'annual-subtotal');
  }

  function waterRows(block) {
    let html = groupRow(tr('dash.water'));
    if (!block || !block.available) return html + unavailableRow(block);

    const cost = expenseAmount(block.cost, block.currency);
    return html
      + row(tr('dash.annual.volume'), qty(block.m3, 'm³'), cost)
      + row(tr('dash.annual.cost_total'), '', cost, 'annual-subtotal');
  }

  /**
   * Bandeau « année incomplète » : l'année en cours, mais aussi une année passée
   * dont le flux de relevés s'est arrêté avant le 31/12 — dans les deux cas les
   * totaux ne couvrent pas douze mois, ce que le tableau seul ne dirait pas.
   */
  function partialHtml(data) {
    if (!data.partial) return '';

    // Fin la PLUS PRÉCOCE, et non la première trouvée : le bandeau doit annoncer
    // la date jusqu'à laquelle TOUT le tableau est mesuré. Les bornes égales à la
    // fin d'année demandée ne disent rien — le gaz et l'eau y prolongent leur
    // dernière pente, donc leur `period_to` vaut toujours `data.to`.
    const ends = [data.electricity?.data_to, data.gas?.period_to, data.water?.period_to]
      .filter((e) => e)
      .map((e) => String(e).slice(0, 10))
      .filter((e) => e < data.to)
      .sort();

    // Aucune borne mesurée exploitable (gaz/eau seuls, tous deux extrapolés) :
    // le bandeau reste, sans date — l'annoncer au 31/12 serait un mensonge.
    if (ends.length === 0) return `<div class="annual-partial">${tr('dash.annual.partial_open')}</div>`;

    return `<div class="annual-partial">${tr('dash.annual.partial', { date: escapeHtml(ends[0]) })}</div>`;
  }

  function render(data) {
    if (!data) {
      content.innerHTML = `<div class="async-note async-note--error">${tr('dash.load_error')}</div>`;
      return;
    }

    const expenses = data.expenses;
    const expenseLabel = tr('dash.annual.expenses', { year: annualYear });
    const note = expenseNote(expenses);
    content.innerHTML = `<div class="annual-expenses">
      <strong class="dashboard-tab-value">${escapeHtml(expenseAmount(expenses?.total, expenses?.currency))}</strong>
      <span>${escapeHtml(expenseLabel)}</span>
      ${note ? `<span class="dashboard-tab-meta">${escapeHtml(note)}</span>` : ''}
    </div>` + partialHtml(data) + `<div class="annual-wrap">
      <table class="annual-table">
        <thead>
          <tr>
            <th class="at-item">${tr('dash.annual.col_item')}</th>
            <th class="at-total">${tr('dash.annual.col_total')}</th>
            <th class="at-cost">${tr('dash.annual.col_cost')}</th>
          </tr>
        </thead>
        <tbody>
          ${electricityRows(data.electricity)}
          ${gasRows(data.gas)}
          ${waterRows(data.water)}
        </tbody>
      </table>
    </div>`;
  }

  async function requestAnnualReport(year) {
    const res = await fetch(`api?action=annual_consumption&year=${year}`);
    // Un échec HTTP doit rester une erreur et permettre un nouvel essai.
    if (!res.ok) throw new Error(String(res.status));
    const data = await res.json();
    if (year === NOW_YEAR) updateCurrentExpenses(data);
    return data;
  }

  async function load(year) {
    updateNav();
    content.innerHTML = `<div class="async-note">${tr('common.loading')}</div>`;
    if (!annualCache.has(year)) {
      annualCache.set(year, requestAnnualReport(year).catch((error) => {
        annualCache.delete(year);
        if (year === NOW_YEAR) updateCurrentExpenses(null);
        throw error;
      }));
    }

    try {
      const data = await annualCache.get(year);
      if (year === annualYear) render(data);
    } catch (e) {
      if (year === annualYear) render(null);
    }
  }

  function updateNav() {
    label.textContent = String(annualYear);
    prevBtn.disabled = (annualYear <= MIN_YEAR);
    prevBtn.style.opacity = prevBtn.disabled ? '.3' : '';
    nextBtn.disabled = (annualYear >= NOW_YEAR);
    nextBtn.style.opacity = nextBtn.disabled ? '.3' : '';
  }

  prevBtn.addEventListener('click', () => {
    if (annualYear <= MIN_YEAR) return;
    annualYear -= 1;
    load(annualYear);
  });
  nextBtn.addEventListener('click', () => {
    if (annualYear >= NOW_YEAR) return;
    annualYear += 1;
    load(annualYear);
  });

  // Init
  load(annualYear);
})();

// ── Gas cost navigation ────────────────────────────────────────────────────
(function () {
  function renderGasCostContent(data, gasNavYear, gasNavMonth) {
    const el = document.getElementById('gas-cost-content');
    if (!el) return;
    if (!data || !data.available) {
      el.innerHTML = `<div class="no-tariff">
        <strong>${tr('dash.empty.gas')}</strong>
        ${reasonHtml(data, 'dash.empty.gas_reason')}
      </div>`;
      return;
    }

    const row = costRow(data.currency);
    const kwh         = +(data.kwh ?? 0);
    const _day        = (v) => window.TZ ? window.TZ.formatReadingAt(v).slice(0, 10) : v.slice(0, 10);
    const from        = data.period_from ? _day(data.period_from) : '—';
    const to          = data.period_to   ? _day(data.period_to)   : '—';

    const isCurrentPeriod = (gasNavYear === NOW_YEAR && gasNavMonth === NOW_MONTH);
    const periodLabel     = isCurrentPeriod ? tr('dash.period.current_period') : `${MONTHS_SHORT[gasNavMonth-1]} ${gasNavYear}`;

    el.innerHTML = tariffGapHtml(data) + `<div class="cost-wrap">
      <div class="cost-lines">
        ${costLinesHtml(data, row)}
        <div class="cost-group-sep"></div>
        ${costVatRows(data, row)}
      </div>
      <div class="cost-total-card">
        <div>
          <div class="cost-total-label">${periodLabel}</div>
          ${monthTotalHtml(data)}
        </div>
        <div class="cost-total-meta">
          <span>${tr('dash.meta.tariff', { name: escapeHtml(data.tariff_name ?? '—') })}</span>
          ${data.mixed_currencies ? '' : tariffSegmentsMeta(data)}
          <span>${from} → ${to}</span>
          <span>${daysLabel(data.days)}</span>
          <span>${Number(data.delta_m3).toFixed(3)} m³ → ${Number(kwh).toFixed(1)} kWh</span>
          <span>${tr('dash.meta.pcs', { value: data.pcs_coefficient })}</span>
        </div>
      </div>
    </div>`;
  }

  function updateGasYearCard(card, data) {
    const costEl = card.querySelector('.ymc-cost');
    const kwhEl  = card.querySelector('.ymc-kwh');
    costEl.classList.remove('ymc-loading');
    if (!data || !data.available) {
      costEl.innerHTML = '<span class="ymc-nd">—</span>';
    } else {
      costEl.textContent = monthTotal(data);
      kwhEl.textContent  = data.kwh ? Number(data.kwh).toFixed(1) + ' kWh' : '';
    }
  }

  window.setGasNavMode = initCostNavigation(
    'gas', window.__INIT_GAS_YEAR__, window.__INIT_GAS_MONTH__, window.__INIT_GAS_COST__,
    renderGasCostContent, updateGasYearCard
  );
})();

// ── Water consumption navigation (volume m³, sans coût) ────────────────────
(function () {
  function renderWaterContent(data, wNavYear, wNavMonth) {
    const el = document.getElementById('water-cost-content');
    if (!el) return;
    if (!data || !data.available) {
      el.innerHTML = `<div class="no-tariff">
        <strong>${tr('dash.empty.water')}</strong>
        ${reasonHtml(data, 'dash.empty.water_reason')}
      </div>`;
      return;
    }

    const _day = (v) => window.TZ ? window.TZ.formatReadingAt(v).slice(0, 10) : v.slice(0, 10);
    const from = data.period_from ? _day(data.period_from) : '—';
    const to   = data.period_to   ? _day(data.period_to)   : '—';
    const isCurrent = (wNavYear === NOW_YEAR && wNavMonth === NOW_MONTH);
    const label = isCurrent ? tr('dash.period.current_month') : `${MONTHS_SHORT[wNavMonth-1]} ${wNavYear}`;
    const projNote = data.is_projection ? ` <span class="t-dim">${tr('dash.water.projection')}</span>` : '';

    const c = data.cost;

    // Sans tarif eau configuré → volume seul (rétrocompat).
    if (!c) {
      el.innerHTML = tariffGapHtml(data) + `<div class="cost-total-card">
        <div>
          <div class="cost-total-label">${label}</div>
          <div class="cost-total-amount">${Number(data.delta_m3).toFixed(3)} m³</div>
        </div>
        <div class="cost-total-meta">
          <span>${from} → ${to}${projNote}</span>
          <span>${daysLabel(data.days)}</span>
        </div>
      </div>`;
      return;
    }

    // Avec tarif eau → détail de coût générique (piloté par cost.lines).
    const row = costRow(data.currency);
    el.innerHTML = tariffGapHtml(data) + `<div class="cost-wrap">
      <div class="cost-lines">
        ${costLinesHtml(data, row)}
        <div class="cost-group-sep"></div>
        ${costVatRows(data, row)}
      </div>
      <div class="cost-total-card">
        <div>
          <div class="cost-total-label">${label}</div>
          ${monthTotalHtml(data)}
        </div>
        <div class="cost-total-meta">
          <span>${tr('dash.meta.tariff', { name: escapeHtml(data.tariff_name ?? '—') })}</span>
          ${data.mixed_currencies ? '' : tariffSegmentsMeta(data)}
          <span>${from} → ${to}${projNote}</span>
          <span>${daysLabel(data.days)}</span>
          <span>${Number(data.delta_m3).toFixed(3)} m³</span>
        </div>
      </div>
    </div>`;
  }

  function updateWaterYearCard(card, data) {
    const costEl = card.querySelector('.ymc-cost');
    costEl.classList.remove('ymc-loading');
    if (!data || !data.available) {
      costEl.innerHTML = '<span class="ymc-nd">—</span>';
    } else if (data.cost) {
      costEl.textContent = monthTotal(data);
    } else {
      costEl.textContent = Number(data.delta_m3).toFixed(2) + ' m³';
    }
  }

  window.setWaterNavMode = initCostNavigation(
    'water', window.__INIT_WATER_YEAR__, window.__INIT_WATER_MONTH__, window.__INIT_WATER_COST__,
    renderWaterContent, updateWaterYearCard
  );
})();

// ── Horloge ─────────────────────────────────────────────────────────────────
// Déplacée dans assets/js/header.js (bandeau commun, #193), chargé sur toutes
// les pages app.

// ── Chart ──────────────────────────────────────────────────────────────────

// Libellé court pour l’axe du graphique. Le tableau conserve l’année complète.
function monthLabel(ym) {
  const [y, m] = String(ym).split('-').map(Number);
  if (!y || !m) return String(ym);
  const txt = new Date(y, m - 1, 1).toLocaleDateString(APP_LOCALE, { month: 'short', year: '2-digit' });
  return txt.charAt(0).toUpperCase() + txt.slice(1);
}

// Options Chart.js communes. Seuls l'unité
// affichée (kWh / m³), le nombre de décimales du tooltip et l'empilement de
// l'axe X varient d'un graphe à l'autre — factorisés ici pour éviter la
// divergence de thème entre le graphe électricité et les graphes volume.
function chartOptions(electricity) {
  const unit = electricity ? 'kWh' : 'm³';
  const decimals = electricity ? 2 : 3;
  const theme = getComputedStyle(document.documentElement);
  const text = theme.getPropertyValue('--text').trim();
  const grid = theme.getPropertyValue('--border').trim();
  return {
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    plugins: {
      legend: { labels: { color: text, font: { family: "'Space Mono'", size: 11 }, boxWidth: 12 } },
      tooltip: {
        backgroundColor: '#111318', borderColor: '#1f2530', borderWidth: 1,
        titleColor: '#c8d0dc', bodyColor: '#8899a8',
        callbacks: { label: ctx => ` ${ctx.dataset.label}: ${ctx.raw === null ? tr('dash.chart.missing') : ctx.raw.toFixed(decimals)} ${unit}` },
      },
    },
    scales: {
      x: { stacked: electricity, grid: { color: grid }, ticks: { color: text, font: { family: "'Space Mono'", size: 10 }, maxRotation: 45 } },
      y: { stacked: false, grid: { color: grid }, ticks: { color: text, font: { family: "'Space Mono'", size: 10 }, callback: v => v + ' ' + unit } },
    },
  };
}

const chartLoadSeq = { electricity: 0, gas: 0, water: 0 };
const charts = {};
const utilData = { gas: {}, water: {} };

// Chart.js dessine ses textes dans le canvas : un changement de thème CSS
// ne les recolore pas sans redessiner le tracé.
new MutationObserver(() => {
  for (const [kind, chart] of Object.entries(charts)) {
    if (!chart) continue;
    chart.options = chartOptions(kind === 'electricity');
    chart.update('none');
  }
}).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });

const chartMeta = {
  electricity: { canvas: 'energyChart', buttons: 'btn-', ranges: [30, 365] },
  gas: {
    canvas: 'gasChart', buttons: 'gas-btn-', ranges: [12, 24], label: tr('dash.chart.gas'),
    color: { fill: 'rgba(245,166,35,.55)', partial: 'rgba(245,166,35,.22)', line: 'rgba(245,166,35,.8)' },
  },
  water: {
    canvas: 'waterChart', buttons: 'water-btn-', ranges: [12, 24], label: tr('dash.chart.water'),
    color: { fill: 'rgba(65,179,245,.55)', partial: 'rgba(65,179,245,.22)', line: 'rgba(65,179,245,.8)' },
  },
};

// Le tableau et le tracé partagent les mêmes séries, y compris les lacunes.
// Le serveur agrège déjà les compteurs : conserver ses zéros explicites.
// Une composante absente ne permet pas de déduire une injection totale.
function chartDatasets(kind, rows) {
  const values = key => rows.map(row => Number.isFinite(row[key]) ? row[key] : null);
  const shade = (full, muted) => rows.map(row => row.partial ? muted : full);
  if (kind !== 'electricity') {
    const { label, color } = chartMeta[kind];
    return [{
      label, data: values('delta_m3'), backgroundColor: shade(color.fill, color.partial),
      borderColor: color.line, borderWidth: 1,
    }];
  }
  const injection = rows.map(row => Number.isFinite(row.export_t1) && Number.isFinite(row.export_t2)
    ? row.export_t1 + row.export_t2 : null);
  return [
    { label: tr('dash.chart.import_t1'), data: values('import_t1'), backgroundColor: shade('rgba(245,166,35,.7)', 'rgba(245,166,35,.28)'), borderColor: 'rgba(245,166,35,.9)', borderWidth: 1, stack: 'import' },
    { label: tr('dash.chart.import_t2'), data: values('import_t2'), backgroundColor: shade('rgba(245,166,35,.3)', 'rgba(245,166,35,.12)'), borderColor: 'rgba(245,166,35,.5)', borderWidth: 1, stack: 'import' },
    { label: tr('dash.chart.export'), data: injection, backgroundColor: shade('rgba(65,179,245,.55)', 'rgba(65,179,245,.22)'), borderColor: 'rgba(65,179,245,.8)', borderWidth: 1, stack: 'export' },
    { label: tr('dash.chart.solar'), data: values('solar'), type: 'line', borderColor: 'rgba(47,213,142,.8)', backgroundColor: 'rgba(47,213,142,.08)', fill: true, tension: .3, pointRadius: 2, borderWidth: 2 },
  ].filter(series => series.data.some(value => value !== null));
}

function chartTable(caption, rows, datasets, monthly, electricity) {
  const table = document.createElement('table');
  table.createCaption().textContent = caption;
  const header = table.createTHead().insertRow();
  const body = table.createTBody();
  const number = new Intl.NumberFormat(APP_LOCALE, { maximumFractionDigits: 3 });
  const date = new Intl.DateTimeFormat(APP_LOCALE, {
    month: 'long', year: 'numeric', day: monthly ? undefined : 'numeric', timeZone: 'UTC',
  });
  function heading(row, text, scope) {
    const th = document.createElement('th');
    th.scope = scope;
    th.textContent = text;
    row.appendChild(th);
  }
  heading(header, monthly ? tr('dash.nav.month') : tr('dash.chart.date'), 'col');
  for (const series of datasets) {
    heading(header, electricity ? series.label + ' (kWh)' : series.label, 'col');
  }
  rows.forEach((point, index) => {
    const row = body.insertRow();
    const label = date.format(new Date(monthly ? point.month + '-01' : point.day));
    heading(row, point.partial ? tr('dash.chart.partial', { date: label }) : label, 'row');
    for (const series of datasets) {
      const value = series.data[index];
      row.insertCell().textContent = value === null ? tr('dash.chart.missing') : number.format(value);
    }
  });
  return table;
}

async function loadChart(kind, range) {
  const seq = ++chartLoadSeq[kind];
  const meta = chartMeta[kind];
  const electricity = kind === 'electricity';
  const monthly = !electricity || range === 365;
  const canvas = document.getElementById(meta.canvas);
  const title = document.getElementById(meta.canvas + '-title').textContent;
  const description = document.getElementById(meta.canvas + '-description');
  const container = document.getElementById(meta.canvas + '-data');
  const period = electricity
    ? (monthly ? tr('dash.range.1y') : tr('dash.chart.days'))
    : (range === 12 ? tr('dash.range.12m') : tr('dash.range.24m'));
  const caption = title + ' — ' + period;
  for (const value of meta.ranges) {
    document.getElementById(meta.buttons + value).setAttribute('aria-pressed', String(range === value));
  }
  function showState(message, loading = false) {
    canvas.parentElement.hidden = true;
    description.className = loading ? 'chart-card chart-loading' : '';
    description.textContent = caption + ' — ' + message;
    container.textContent = message;
  }
  // Garder l’emplacement du tracé pendant le chargement pour éviter un saut
  // en bas de page. Son ancienne période ne doit plus être consultable.
  showState(tr('common.loading'), true);
  charts[kind]?.destroy();
  charts[kind] = null;

  let rows = utilData[kind]?.[range];
  let datasets;
  try {
    if (!rows) {
      const url = monthly ? `api?action=${kind}_monthly_series&months=${electricity ? 12 : range}`
        : 'api?action=chart_data&days=30';
      const response = await fetch(url);
      if (!response.ok) throw new Error();
      rows = await response.json();
    }
    if (seq !== chartLoadSeq[kind]) return;
    if (!Array.isArray(rows)) throw new Error();
    datasets = chartDatasets(kind, rows);
    if (!datasets.some(series => series.data.some(value => value !== null))) {
      // Une liste vide est une réponse valide. Les erreurs restent réessayables.
      if (!electricity && rows.length === 0) utilData[kind][range] = rows;
      showState(tr('dash.chart.empty'));
      return;
    }
    // Ne remplacer que le tableau : garder le détail ouvert et la zone de
    // défilement focalisée pendant un changement de période.
    container.replaceChildren(chartTable(caption, rows, datasets, monthly, electricity));
    if (!electricity) utilData[kind][range] = rows;
  } catch {
    if (seq === chartLoadSeq[kind]) showState(tr('dash.load_error'));
    return;
  }

  description.className = 'sr-only';
  description.textContent = caption + ' — ' + tr('dash.chart.hint');
  try {
    canvas.parentElement.hidden = false;
    const labels = rows.map(point => monthly ? monthLabel(point.month) : point.day);
    const context = canvas.getContext('2d');
    if (!context) throw new Error();
    charts[kind] = new Chart(context, {
      type: 'bar', data: { labels, datasets },
      options: chartOptions(electricity),
    });
  } catch {
    // Une indisponibilité de Chart.js ne prive jamais le lecteur du tableau.
    canvas.parentElement.hidden = true;
    description.className = '';
    description.textContent = caption + ' — ' + tr('dash.chart.fallback');
  }
}


// Attend la première ouverture du panneau pour créer le graphique dans un
// conteneur visible. La plage choisie reste en place aux ouvertures suivantes.
const chartLoaders = new Map([
  ['dashboard-electricity', () => loadChart('electricity', 30)],
  ['dashboard-gas', () => loadChart('gas', 12)],
  ['dashboard-water', () => loadChart('water', 12)],
]);

const tabbedDashboard = window.initTabs?.(document.getElementById('dashboard-tabs'), (panel) => {
  panelGeneration++;
  const load = chartLoaders.get(panel.id);
  if (!load) return;
  chartLoaders.delete(panel.id);
  load();
});
if (!tabbedDashboard) chartLoaders.forEach((load) => load());

// ── Câblage des interactions (ex-handlers inline, retirés pour la CSP enforced) ──
// Les attributs onclick ont été remplacés par des data-attributes + addEventListener
// (un attribut on* n'est pas couvert par le nonce CSP). Voir #73.
document.querySelectorAll('[data-nav-mode]').forEach(el =>
  el.addEventListener('click', () => setNavMode(el.dataset.navMode)));
document.querySelectorAll('[data-gas-nav-mode]').forEach(el =>
  el.addEventListener('click', () => setGasNavMode(el.dataset.gasNavMode)));
document.querySelectorAll('[data-water-nav-mode]').forEach(el =>
  el.addEventListener('click', () => setWaterNavMode(el.dataset.waterNavMode)));
document.querySelectorAll('[data-chart-days]').forEach(el =>
  el.addEventListener('click', () => loadChart('electricity', parseInt(el.dataset.chartDays, 10))));
document.querySelectorAll('[data-gas-chart-months]').forEach(el =>
  el.addEventListener('click', () => loadChart('gas', parseInt(el.dataset.gasChartMonths, 10))));
document.querySelectorAll('[data-water-chart-months]').forEach(el =>
  el.addEventListener('click', () => loadChart('water', parseInt(el.dataset.waterChartMonths, 10))));

// ── Relevés d'index gaz / eau ────────────────────────────────────────────────
// Retirés du dashboard (#194) : les index bruts sont consultables et éditables
// sur la page meter-readings. Le dashboard ne conserve que les blocs de coûts.
