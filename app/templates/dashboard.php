<?php

declare(strict_types=1);

/**
 * Template du dashboard principal.
 *
 * @var bool                     $dashboardUnavailable
 * @var array<string,mixed>|null $deltas
 * @var list<array<string,mixed>> $cards
 * @var array<string,mixed>|null $cost
 * @var array<string,mixed>|null $gasCostData
 * @var array<string,mixed>|null $gasCurrentCost
 * @var array<string,mixed>|null $gasLatest
 * @var array<string,mixed>|null $waterLatest
 * @var array<string,mixed>|null $waterCostData
 * @var int                      $initYear
 * @var int                      $initMonth
 * @var int                      $gasInitYear
 * @var int                      $gasInitMonth
 * @var int                      $waterInitYear
 * @var int                      $waterInitMonth
 * @var list<string>             $available
 * @var bool                     $isAdmin
 * @var ?string                  $discordUrl
 * @var ?string                  $donateUrl
 * @var ?string                  $adsenseClient Identifiant éditeur AdSense (#185), null si publicité désactivée.
 */

// Helper de présentation : valeur numérique localisée via le Formatter (closure
// liée à $this = View, pour router le formatage par $this->num()).
$fmt = function (mixed $v, int $dec = 3, string $unit = 'kWh'): string {
    if ($v === null || $v === false) {
        return '<span class="nd">—</span>';
    }
    return '<span class="val">' . $this->num((float) $v, $dec) . '</span> <span class="unit">' . $this->e($unit) . '</span>';
};

// Badge de variation vs mois précédent (#215). Le sens « favorable » dépend de
// la nature de la card : baisse = bien pour une consommation, mal pour une
// production/injection.
$deltaBadge = function (?float $pct, bool $lowerIsBetter, bool $isNew = false, bool $isCapped = false): string {
    // Mois de référence connu mais à zéro : pas de pourcentage possible, on
    // signale quand même le démarrage de la consommation.
    if ($pct === null && $isNew) {
        return '<div class="card-delta card-delta--' . ($lowerIsBetter ? 'bad' : 'good') . '">'
            . '<span class="card-delta-val">▲</span> '
            . '<span class="card-delta-ref">' . $this->te('dash.card.new') . '</span></div>';
    }
    if ($pct === null) {
        return '';
    }
    if ($pct > 0.0) {
        $arrow = '▲';
        $tone  = $lowerIsBetter ? 'bad' : 'good';
    } elseif ($pct < 0.0) {
        $arrow = '▼';
        $tone  = $lowerIsBetter ? 'good' : 'bad';
    } else {
        $arrow = '=';
        $tone  = 'flat';
    }

    // Valeur et libellé dans deux spans distincts (#86) : dans une card étroite le
    // libellé doit pouvoir passer à la ligne, la valeur chiffrée rester insécable.
    return '<div class="card-delta card-delta--' . $tone . '">'
        . '<span class="card-delta-val">' . $arrow . ' '
        . ($isCapped ? ($pct > 0.0 ? '&gt; ' : '&lt; ') : '') . ($pct > 0.0 ? '+' : '')
        . $this->num($pct, $isCapped ? 0 : 1) . ' %</span> '
        . '<span class="card-delta-ref">' . $this->te('dash.card.vs_prev_period') . '</span></div>';
};

$energyLabels = [
    'electricity' => $this->t('meters.energy.electricity'),
    'gas' => $this->t('meters.energy.gas'),
    'water' => $this->t('meters.energy.water'),
];
$cardsByKey = array_column($cards, null, 'key');
$imports = array_filter([$cardsByKey['import_t1']['value'] ?? null, $cardsByKey['import_t2']['value'] ?? null], 'is_numeric');
$monthlyUsage = [
    'electricity' => $imports === [] ? null : array_sum($imports),
    'gas' => $cardsByKey['gas']['value'] ?? null,
    'water' => $cardsByKey['water']['value'] ?? null,
];
$monthlyCosts = ['electricity' => $cost ?? null, 'gas' => $gasCurrentCost ?? null];
?>
<!DOCTYPE html>
<html lang="<?= $this->e($this->locale()) ?>">
<head>
<?= $this->partial('_head', [
    'title'       => \App\Support\AppName::NAME,
    'css'         => ['assets/css/app-header.css', 'assets/css/lang-switcher.css', 'assets/css/dashboard.css', 'assets/css/dashboard-overview.css'],
    'preconnects' => ['https://cdn.jsdelivr.net'],
    'adsenseClient' => $adsenseClient ?? null,
]) ?>
<!-- defer : ne bloque pas le parsing du HTML ; s'exécute avant dashboard.js (aussi defer, ordre du document préservé). -->
<script defer src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
</head>
<body class="dashboard-page">
<div class="wrap">

  <!-- ── Header ─────────────────────────────────────────────────────────── -->
  <?= $this->partial('_header', [
      'subtitle'    => $this->t('dash.subtitle'),
      'current'     => 'dashboard',
      'isAdmin'     => $isAdmin ?? false,
      'discordUrl'  => $discordUrl ?? null,
      'donateUrl'   => $donateUrl ?? null,
      'available'   => $available,
      'timezone'    => $clockTimezone ?? null,
  ]) ?>

<main class="dashboard-main">
  <h1><?= $this->te('nav.dashboard') ?></h1>
  <?php if ($dashboardUnavailable): ?>
  <div class="error-banner">
    <strong>⚠ <?= $this->te('error.temporary') ?></strong>
  </div>
  <?php endif; ?>

  <h2 id="dashboard-overview-title"><?= $this->te('dash.overview.month') ?></h2>
  <div class="dashboard-tabs" id="dashboard-tabs" aria-labelledby="dashboard-overview-title">
    <?php foreach ($energyLabels as $energy => $label):
        $id = 'dashboard-' . $this->e($energy);
        $usage = $monthlyUsage[$energy];
        $estimate = $monthlyCosts[$energy] ?? null;
        $amount = $estimate['cost']['total'] ?? null;
        $displayCost = null;
        if (!empty($estimate['mixed_currencies'])) {
            $displayCost = $this->t('dash.annual.expenses_mixed');
        } elseif (($estimate['available'] ?? false) && is_numeric($amount)) {
            $money = ['cost' => $this->money((float) $amount, (string) ($estimate['currency'] ?? $currency ?? 'EUR'))];
            $displayCost = match (true) {
                !empty($estimate['tariff_gap']), isset($estimate['dynamic_unavailable_reason_key']) => $this->t('dash.overview.partial_cost', $money),
                !empty($estimate['is_projection']) => $this->t('dash.overview.projected_cost', $money),
                default => $this->t('dash.overview.estimated_cost', $money),
            };
        }
        $card = $cardsByKey[$energy] ?? null;
    ?>
    <a class="dashboard-tab" id="<?= $id ?>-tab" href="#<?= $id ?>" aria-controls="<?= $id ?>" aria-labelledby="<?= $id ?>-label" aria-describedby="<?= $id ?>-summary">
      <span class="dashboard-tab-label">
        <?= $this->partial('energy-tab-icon', ['energy' => $energy]) ?>
        <span id="<?= $id ?>-label"><?= $this->e($label) ?></span>
      </span>
      <div id="<?= $id ?>-summary">
        <?php if ($usage !== null): ?>
        <div class="dashboard-tab-value"><?= $fmt($usage, $energy === 'electricity' ? 1 : 3, $energy === 'electricity' ? 'kWh' : 'm³') ?></div>
        <?php if ($energy === 'electricity'): ?>
        <div class="dashboard-tab-meta"><?= $this->te('dash.overview.grid_import') ?></div>
        <?php endif; ?>
        <?php else: ?>
        <div class="dashboard-tab-meta"><?= $this->te('dash.overview.usage_unavailable') ?></div>
        <?php endif; ?>
        <?php if (array_key_exists($energy, $monthlyCosts)): ?>
        <div class="dashboard-tab-meta"><?= $displayCost !== null ? $this->e($displayCost) : $this->te('dash.overview.cost_unavailable') ?></div>
        <?php endif; ?>
        <?php if ($card !== null): ?>
        <?= $deltaBadge($card['delta_display_pct'], $card['lower_is_better'], $card['is_new'], $card['delta_is_capped']) ?>
        <?php endif; ?>
      </div>
    </a>
    <?php endforeach; ?>
    <a class="dashboard-tab" id="dashboard-annual-tab" href="#dashboard-annual" aria-controls="dashboard-annual" aria-labelledby="dashboard-annual-label" aria-describedby="dashboard-annual-summary" data-default-tab>
      <span class="dashboard-tab-label"><span aria-hidden="true">📊</span> <span id="dashboard-annual-label"><?= $this->te('dash.annual.title') ?></span></span>
      <div id="dashboard-annual-summary" role="status">
        <div class="dashboard-tab-value" id="dashboard-annual-amount">…</div>
        <div class="dashboard-tab-meta"><?= $this->te('dash.annual.expenses', ['year' => $initYear]) ?></div>
        <div class="dashboard-tab-meta" id="dashboard-annual-note"><?= $this->te('common.loading') ?></div>
      </div>
    </a>
  </div>

<section class="dashboard-panel" id="dashboard-annual" aria-labelledby="dashboard-annual-title">
  <!-- ── Consommation annuelle (#41) ───────────────────────────────────── -->
  <!-- Rendu côté client, comme les blocs de coûts : une estimation électricité
       sur 365 jours déclenche le découpage tarifaire et, sous contrat dynamique,
       la résolution d'une série de prix quart-horaire sur l'année. Trop lourd
       pour être calculé à CHAQUE chargement du dashboard — d'où l'appel
       paresseux à api?action=annual_consumption après le premier rendu. -->
  <div class="section-header">
    <h2 class="dashboard-panel-title" id="dashboard-annual-title"><?= $this->te('dash.annual.title') ?></h2>
    <span class="section-line"></span>
    <div class="month-nav">
      <button class="month-nav-btn" id="annual-nav-prev" title="<?= $this->te('dash.nav.prev_year') ?>">&#8592;</button>
      <span class="month-nav-current" id="annual-nav-label">…</span>
      <button class="month-nav-btn" id="annual-nav-next" title="<?= $this->te('dash.nav.next_year') ?>">&#8594;</button>
    </div>
  </div>

  <div id="annual-content">
    <div class="async-note"><?= $this->te('common.loading') ?></div>
  </div>

</section>

<section class="dashboard-panel" id="dashboard-electricity" aria-labelledby="dashboard-electricity-title">
  <h2 class="dashboard-panel-title" id="dashboard-electricity-title"><?= $this->e($energyLabels['electricity']) ?></h2>
  <!-- ── Monthly deltas ────────────────────────────────────────────────── -->
  <div class="section-header">
    <span class="section-title"><?= $this->te('dash.month') ?></span>
    <span class="section-line"></span>
    <?php if ($deltas): ?>
    <span class="deltas-range">
      <?= $this->e(substr($deltas['from'] ?? '', 0, 10)) ?>
      → <?= $this->e(substr($deltas['to'] ?? '', 0, 10)) ?>
    </span>
    <?php endif; ?>
  </div>

  <!-- Cards composées par DashboardCardsService : la card solaire est absente de
       $cards (et non masquée en CSS) quand aucune production n'est disponible. -->
  <div class="cards cards-auto">
    <?php foreach ($cards as $card):
        if (in_array($card['key'], ['gas', 'water'], true)) continue;
    ?>
    <div class="card <?= $this->e((string) $card['tone']) ?>">
      <div class="card-label"><span class="dot <?= $this->e((string) $card['dot']) ?>"></span><?= $this->te((string) $card['label_key']) ?></div>
      <div class="card-value"><?= $fmt($card['value'], (int) $card['decimals'], (string) $card['unit']) ?></div>
      <?php if (isset($card['note_key'])): ?>
      <div class="card-sub"><?= $this->te((string) $card['note_key']) ?></div>
      <?php endif; ?>
      <?php if (isset($card['warning_key'])): ?>
      <div class="card-sub"><?= $this->te((string) $card['warning_key']) ?></div>
      <?php endif; ?>
      <?= $deltaBadge(
          $card['delta_display_pct'] === null ? null : (float) $card['delta_display_pct'],
          (bool) $card['lower_is_better'],
          (bool) $card['is_new'],
          (bool) $card['delta_is_capped'],
      ) ?>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- ── Cost estimate ─────────────────────────────────────────────────── -->
  <div class="section-header">
    <span class="section-title"><?= $this->te('dash.cost.electricity') ?></span>
    <span class="section-line"></span>
    <div class="month-nav">
      <button class="month-nav-btn" id="nav-prev" title="<?= $this->te('dash.nav.prev_month') ?>">&#8592;</button>
      <span class="month-nav-current" id="nav-label">…</span>
      <button class="month-nav-btn" id="nav-next" title="<?= $this->te('dash.nav.next_month') ?>">&#8594;</button>
      <div class="month-nav-mode">
        <button id="mode-month" class="active" data-nav-mode="month"><?= $this->te('dash.nav.month') ?></button>
        <button id="mode-year"  data-nav-mode="year"><?= $this->te('dash.nav.year') ?></button>
      </div>
    </div>
  </div>

  <!-- Year overview (hidden by default) -->
  <div class="sr-only" id="cost-status" role="status" aria-atomic="true"></div>
  <div id="year-overview-wrap" class="is-hidden">
    <div class="year-overview" id="year-overview-grid"></div>
  </div>

  <!-- Dynamic cost content -->
  <div id="cost-content">
    <div class="async-note"><?= $this->te('common.loading') ?></div>
  </div>

  <?php
    // Libellés des composantes tarifaires (catalogue) + groupes, pour le rendu
    // générique du détail de coût (dashboard.js lit cost.lines par clé/groupe).
    $tariffLineLabels = [];
    foreach (['electricity', 'gas', 'water'] as $catEnergy) {
        foreach (\App\Domain\TariffLineCatalog::forType($catEnergy) as $catKey => $catDef) {
            $tariffLineLabels[$catKey] = $catDef['label'];
        }
    }
    $tariffGroupLabels = [
        'energy'       => $this->t('tariffs.group_energy'),
        'distribution' => $this->t('tariffs.group_distribution'),
        'fixed'        => $this->t('tariffs.group_fixed'),
        'taxes'        => $this->t('tariffs.group_taxes'),
        'injection'    => $this->t('tariffs.group_injection'),
    ];

    // État serveur initial transmis à dashboard.js via un data block JSON. Un
    // <script type="application/json"> n'est jamais exécuté → hors script-src,
    // donc compatible avec la CSP durcie (sans nonce). #98
    $dashboardData = [
        'locale'            => $this->locale(),
        'currency'          => $currency ?? 'EUR',
        'timezone'          => $timezone ?? 'UTC',
        'initCost'          => $cost ?? ['available' => false, 'reason' => 'No data'],
        'initYear'          => (int) $initYear,
        'initMonth'         => (int) $initMonth,
        'initGasCost'       => $gasCostData ?? ['available' => false, 'reason' => 'No data'],
        'initGasYear'       => (int) $gasInitYear,
        'initGasMonth'      => (int) $gasInitMonth,
        'initWaterCost'     => $waterCostData ?? ['available' => false, 'reason' => 'No data'],
        'initWaterYear'     => (int) $waterInitYear,
        'initWaterMonth'    => (int) $waterInitMonth,
        // Récapitulatif annuel (#41) : rien à amorcer ici, le contenu étant chargé
        // après coup et l'année de départ étant déjà `initYear` (cf. section
        // « Consommation annuelle »).
        'tariffLineLabels'  => $tariffLineLabels,
        'tariffGroupLabels' => $tariffGroupLabels,
        // Sous-catalogue des libellés rendus côté client (#223). Extrait par
        // préfixe : aucune clé à énumérer ici, donc pas de désynchronisation
        // possible entre dashboard.js et les catalogues. Les mêmes clés servent
        // au template et au script, sans doublon.
        'i18n'              => $this->translations('dash.', 'common.'),
    ];
  ?>
  <script type="application/json" id="dashboard-data"><?= json_encode($dashboardData, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?></script>

  <!-- ── Chart électricité ─────────────────────────────────────────────── -->
  <div class="section-header">
    <span class="section-title" id="energyChart-title"><?= $this->te('dash.history.electricity') ?></span>
    <span class="section-line"></span>
    <div class="btn-row">
      <button class="btn btn-ghost btn-xs" id="btn-30" aria-pressed="true" data-chart-days="30"><?= $this->te('dash.range.30d') ?></button>
      <button class="btn btn-ghost btn-xs" id="btn-365" aria-pressed="false" data-chart-days="365"><?= $this->te('dash.range.1y') ?></button>
    </div>
  </div>
  <div class="chart-card">
    <canvas id="energyChart" role="img" aria-labelledby="energyChart-title" aria-describedby="energyChart-description"></canvas>
  </div>
  <p class="sr-only" id="energyChart-description"></p>
  <details class="chart-details">
    <summary><?= $this->te('dash.chart.show') ?></summary>
    <div class="chart-scroll" id="energyChart-data" role="region" aria-labelledby="energyChart-title" tabindex="0"></div>
  </details>

</section>

<section class="dashboard-panel" id="dashboard-gas" aria-labelledby="dashboard-gas-title">
  <h2 class="dashboard-panel-title" id="dashboard-gas-title"><?= $this->e($energyLabels['gas']) ?></h2>
  <!-- ── Estimation coûts gaz ─────────────────────────────────────────── -->
  <div class="section-header">
    <span class="section-title"><?= $this->te('dash.cost.gas') ?></span>
    <span class="section-line"></span>
    <div class="month-nav">
      <button class="month-nav-btn" id="gas-nav-prev" title="<?= $this->te('dash.nav.prev_period') ?>">&#8592;</button>
      <span class="month-nav-current" id="gas-nav-label">…</span>
      <button class="month-nav-btn" id="gas-nav-next" title="<?= $this->te('dash.nav.next_period') ?>">&#8594;</button>
      <div class="month-nav-mode">
        <button id="gas-mode-month" class="active" data-gas-nav-mode="month"><?= $this->te('dash.nav.month') ?></button>
        <button id="gas-mode-year"  data-gas-nav-mode="year"><?= $this->te('dash.nav.year') ?></button>
      </div>
    </div>
  </div>

  <!-- Year overview gaz (hidden by default) -->
  <div class="sr-only" id="gas-cost-status" role="status" aria-atomic="true"></div>
  <div id="gas-year-overview-wrap" class="is-hidden">
    <div class="year-overview" id="gas-year-overview-grid"></div>
  </div>

  <!-- Dynamic gas cost content -->
  <div id="gas-cost-content">
    <div class="async-note"><?= $this->te('common.loading') ?></div>
  </div>

  <!-- ── Chart gaz ─────────────────────────────────────────────────────── -->
  <div class="section-header">
    <span class="section-title" id="gasChart-title"><?= $this->te('dash.history.gas') ?></span>
    <span class="section-line"></span>
    <div class="btn-row">
      <button class="btn btn-ghost btn-xs" id="gas-btn-12" aria-pressed="true" data-gas-chart-months="12"><?= $this->te('dash.range.12m') ?></button>
      <button class="btn btn-ghost btn-xs" id="gas-btn-24" aria-pressed="false" data-gas-chart-months="24"><?= $this->te('dash.range.24m') ?></button>
    </div>
  </div>
  <div class="chart-card">
    <canvas id="gasChart" role="img" aria-labelledby="gasChart-title" aria-describedby="gasChart-description"></canvas>
  </div>
  <p class="sr-only" id="gasChart-description"></p>
  <details class="chart-details">
    <summary><?= $this->te('dash.chart.show') ?></summary>
    <div class="chart-scroll" id="gasChart-data" role="region" aria-labelledby="gasChart-title" tabindex="0"></div>
  </details>

</section>

<section class="dashboard-panel" id="dashboard-water" aria-labelledby="dashboard-water-title">
  <h2 class="dashboard-panel-title" id="dashboard-water-title"><?= $this->e($energyLabels['water']) ?></h2>
  <!-- ── Consommation eau ─────────────────────────────────────────────── -->
  <div class="section-header">
    <span class="section-title"><?= $this->te('dash.consumption.water') ?></span>
    <span class="section-line"></span>
    <div class="month-nav">
      <button class="month-nav-btn" id="water-nav-prev" title="<?= $this->te('dash.nav.prev_month') ?>">&#8592;</button>
      <span class="month-nav-current" id="water-nav-label">…</span>
      <button class="month-nav-btn" id="water-nav-next" title="<?= $this->te('dash.nav.next_month') ?>">&#8594;</button>
      <div class="month-nav-mode">
        <button id="water-mode-month" class="active" data-water-nav-mode="month"><?= $this->te('dash.nav.month') ?></button>
        <button id="water-mode-year"  data-water-nav-mode="year"><?= $this->te('dash.nav.year') ?></button>
      </div>
    </div>
  </div>

  <!-- Year overview eau (hidden by default) -->
  <div class="sr-only" id="water-cost-status" role="status" aria-atomic="true"></div>
  <div id="water-year-overview-wrap" class="is-hidden">
    <div class="year-overview" id="water-year-overview-grid"></div>
  </div>

  <!-- Water consumption content (volume m³, pas de coût) -->
  <div id="water-cost-content">
    <div class="async-note"><?= $this->te('common.loading') ?></div>
  </div>

  <!-- ── Chart eau ─────────────────────────────────────────────────────── -->
  <div class="section-header">
    <span class="section-title" id="waterChart-title"><?= $this->te('dash.history.water') ?></span>
    <span class="section-line"></span>
    <div class="btn-row">
      <button class="btn btn-ghost btn-xs" id="water-btn-12" aria-pressed="true" data-water-chart-months="12"><?= $this->te('dash.range.12m') ?></button>
      <button class="btn btn-ghost btn-xs" id="water-btn-24" aria-pressed="false" data-water-chart-months="24"><?= $this->te('dash.range.24m') ?></button>
    </div>
  </div>
  <div class="chart-card">
    <canvas id="waterChart" role="img" aria-labelledby="waterChart-title" aria-describedby="waterChart-description"></canvas>
  </div>
  <p class="sr-only" id="waterChart-description"></p>
  <details class="chart-details">
    <summary><?= $this->te('dash.chart.show') ?></summary>
    <div class="chart-scroll" id="waterChart-data" role="region" aria-labelledby="waterChart-title" tabindex="0"></div>
  </details>

</section>

</main>

  <div class="page-footer">
    <span><?= $this->appName() ?></span>
  </div>

</div><!-- /wrap -->

<script defer src="<?= \App\Support\Assets::url('assets/js/header.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/lang-switcher.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/tz.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/tabs.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/dashboard.js') ?>"></script>
</body>
</html>
