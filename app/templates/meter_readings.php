<?php
declare(strict_types=1);

use App\Support\Dates;

/**
 * @var string|null $dbError
 * @var array<string,mixed>|null $gasLatest
 * @var array<string,mixed>|null $waterLatest
 * @var list<\App\Domain\Battery> $batteries Parc déclaré (#26) ; vide ⇒ section masquée
 * @var array<string, list<\App\Domain\Meter>> $metersByEnergy Compteurs par énergie (#55)
 * @var list<string> $available
 * @var ?string $discordUrl
 * @var ?string $donateUrl
 * @var ?string $adsenseClient Identifiant éditeur AdSense (#185), null si publicité désactivée.
 */
$localNow = Dates::nowIn($timezone ?? 'UTC');
$today = $localNow->format('Y-m-d');
$now = $localNow->format('H:i');
$energyLabels = [
    'electricity' => $this->t('meters.energy.electricity'),
    'gas' => $this->t('meters.energy.gas'),
    'water' => $this->t('meters.energy.water'),
];

// Jour courant DANS LE FUSEAU DU FOYER, pour décider ce qui est déjà fermé (#55).
// La date de fermeture est une date, pas un instant : à 20 h le 14 à Montréal il
// est déjà le 15 à Greenwich, et grimer le compteur en « fermé » une soirée avant
// que le serveur ne refuse quoi que ce soit décalerait la fermeture d'un jour.
// Même construction que la page /meters, qui affiche le même état.
$closureToday = Dates::todayIn($timezone ?? 'UTC');

/**
 * Sélecteur du compteur visé par une saisie (#55).
 *
 * Toujours présent dans le DOM — c'est lui que meter-readings.js lit pour poser
 * `meter_id` — mais masqué tant qu'il n'y a qu'un compteur : choisir entre une
 * seule option n'apprend rien, et l'API accepte l'absence de cible dans ce cas.
 * Aucun compteur ⇒ aucune option ⇒ valeur vide, et le premier relevé crée le
 * compteur comme il l'a toujours fait.
 *
 * Un compteur FERMÉ reste listé et reste SÉLECTIONNABLE, suffixé « fermé le … »
 * pour que son état se voie — et « ferme le … » quand la date n'est pas encore
 * venue (#69). Le désactiver interdirait depuis le web ce que la
 * borne EXCLUE autorise justement : saisir le dernier relevé pris la veille de la
 * fermeture, ou rattraper un carnet plus ancien — le cas d'usage le plus fréquent
 * d'un compteur qu'on vient de fermer. C'est le serveur qui tranche, et il
 * tranche sur `reading_at`, pas sur l'état du compteur.
 *
 * Le libellé vide est dérivé à l'affichage, dans la langue du lecteur.
 */
$meterSelect = function (string $prefix, string $energyType) use ($metersByEnergy, $closureToday): string {
    $meters = $metersByEnergy[$energyType] ?? [];

    $hidden = count($meters) > 1 ? '' : ' bat-row-hidden';

    // Parc VIDE : le premier relevé créera le compteur à la volée — comportement
    // d'avant #55, conservé pour ne pas imposer un détour par /meters à un compte
    // neuf. Mais le DIRE : sans ce mot, l'utilisateur crée un compteur sans le
    // savoir, et ignore qu'il pourra le nommer. Le message vit HORS de la ligne du
    // sélecteur, qui est masquée tant qu'il y a moins de deux compteurs.
    // `card-sub` et `tool-link` viennent de dashboard.css, chargée par cette page —
    // `dates-hint` vit dans tariffs.css, qu'elle ne charge pas : le message serait
    // resté sans style. `card-sub` est déjà la classe du conseil batteries, plus
    // bas, et l'icône reprend celle de la barre de navigation : c'est là qu'il faut
    // aller, autant la montrer.
    $hint = '';
    if ($meters === []) {
        $hint = '<p class="card-sub" id="' . $this->e($prefix) . '-meter-hint">' . $this->te('meters.none_yet')
            . ' <a class="tool-link" href="' . $this->e($this->url('meters')) . '">📟 '
            . $this->te('nav.meters') . '</a></p>';
    }

    $options = '';
    foreach ($meters as $meter) {
        $closed = $meter->isClosedOn($closureToday);
        $label  = $meter->isNamed() ? $this->e($meter->label) : $this->te($meter->defaultLabelKey());

        // Le suffixe suit la DATE, pas l'état : une fermeture encore à venir se dit
        // au futur plutôt que de ne rien dire (#69). Le taire laissait choisir un
        // compteur sur le point de fermer sans que rien ne le signale, alors que la
        // saisie allait déjà être refusée pour les dates d'après la borne.
        if ($meter->closedOn !== null) {
            // Seule la CLÉ change entre les deux temps : la date, elle, est la même.
            // Elle sort donc du ternaire — mais les clés y restent LITTÉRALES, et en
            // première position : TemplateCatalogTest les extrait par regex, et une
            // clé passée en expression sortirait de son champ sans rien casser,
            // c'est-à-dire sans que rien ne signale la perte du garde-fou.
            $date = ['date' => $meter->closedOn->format('Y-m-d')];
            $label .= ' — ' . ($closed
                ? $this->te('meters.closed_on', $date)
                : $this->te('meters.closes_on', $date));
        }

        // La DATE de fermeture, et pas un simple drapeau : c'est elle que le JS
        // compare à la date saisie. La borne étant exclue, un relevé antérieur
        // reste légitime — seul celui daté du jour de fermeture ou après est
        // bloqué à l'écran, comme il le serait par le serveur.
        //
        // Portée DÈS QU'ELLE EXISTE, même si le jour n'est pas encore venu : une
        // fermeture PROGRAMMÉE refuse déjà les relevés datés d'après elle, et ne
        // pas la porter ici laisserait partir la saisie pour la voir revenir en
        // 422 — précisément ce que ce verrou évite. `data-closed-now` dit à part
        // si la fermeture a déjà pris effet, ce qui n'est pas la même question.
        $options .= '<option value="' . $this->e((string) $meter->id) . '"'
            . ($meter->closedOn !== null ? ' data-closed="' . $this->e($meter->closedOn->format('Y-m-d')) . '"' : '')
            . ($closed && $meter->closedOn !== null ? ' data-closed-now="1"' : '')
            . '>' . $label . '</option>';
    }

    return $hint
        . '<div class="form-row' . $hidden . '">'
        . '<label class="form-label" for="' . $this->e($prefix) . '-meter">' . $this->te('meters.col_meter') . '</label>'
        . '<select id="' . $this->e($prefix) . '-meter" class="form-input">' . $options . '</select>'
        . '</div>';
};
?>
<!DOCTYPE html>
<html lang="<?= $this->e($this->locale()) ?>" data-confirm-title="<?= $this->e($this->t('common.confirm_title')) ?>" data-confirm-ok="<?= $this->e($this->t('common.confirm')) ?>" data-confirm-cancel="<?= $this->e($this->t('common.cancel')) ?>">
<head>
<?= $this->partial('_head', [
    'title' => $this->t('meter.title') . ' — ' . \App\Support\AppName::NAME,
    // batteries.css : uniquement pour `.bat-row-hidden`, qui masque le sélecteur
    // de batterie quand le parc n'en compte qu'une (#26).
    'css'   => ['assets/css/app-header.css', 'assets/css/lang-switcher.css', 'assets/css/dashboard.css', 'assets/css/confirm.css', 'assets/css/batteries.css', 'assets/css/meter-readings.css'],
    'adsenseClient' => $adsenseClient ?? null,
]) ?>
</head>
<body class="readings-page">
<div class="wrap">
  <?= $this->partial('_header', [
      'subtitle'    => $this->t('meter.subtitle'),
      'current'     => 'meter-readings',
      'isAdmin'     => $isAdmin ?? false,
      'discordUrl'  => $discordUrl ?? null,
      'donateUrl'   => $donateUrl ?? null,
      'available'   => $available,
      'timezone'    => $clockTimezone ?? null,
  ]) ?>

<main class="readings">
  <h1 id="readings-title"><?= $this->te('meter.title') ?></h1>
  <?php if ($dbError): ?>
  <div class="error-banner"><strong>⚠ <?= $this->te('dash.db_offline') ?></strong><?= $this->e($dbError) ?></div>
  <?php endif; ?>

  <?php // Relais des confirmations qui arrivent après un changement d’onglet. ?>
  <?php foreach ($energyLabels + ['battery' => $this->t('battery.title')] as $prefix => $label): ?>
    <div class="sr-only" id="<?= $this->e($prefix) ?>-feedback-background" data-label="<?= $this->e($label) ?>" role="status" aria-atomic="true"></div>
  <?php endforeach; ?>

  <div class="readings-tabs" data-readings-tabs aria-labelledby="readings-title" hidden>
    <?php foreach ($energyLabels as $energy => $label): ?>
    <button type="button" id="readings-tab-<?= $this->e($energy) ?>" aria-controls="readings-<?= $this->e($energy) ?>">
      <?= $this->partial('energy-tab-icon', ['energy' => $energy]) ?>
      <span><?= $this->e($label) ?></span>
    </button>
    <?php endforeach; ?>
  </div>

  <section class="readings-panel" id="readings-electricity" aria-labelledby="readings-electricity-title">
    <h2 id="readings-electricity-title"><?= $this->e($energyLabels['electricity']) ?></h2>
    <div class="gas-form">
      <h3><?= $this->te('meter.new_reading') ?></h3>
      <?= $meterSelect('electricity', 'electricity') ?>
      <div class="cards cards-2">
        <div class="form-row">
          <label class="form-label" for="electricity-date"><?= $this->te('meter.reading_date') ?></label>
          <input id="electricity-date" type="date" class="form-input" value="<?= $this->e($today) ?>">
        </div>
        <div class="form-row">
          <label class="form-label" for="electricity-time"><?= $this->te('meter.reading_time') ?></label>
          <input id="electricity-time" type="time" class="form-input" value="<?= $this->e($now) ?>">
        </div>
      </div>
      <div class="cards cards-5">
        <?php foreach ([
          'import_t1' => 'meter.import_t1',
          'import_t2' => 'meter.import_t2',
          'export_t1' => 'meter.export_t1',
          'export_t2' => 'meter.export_t2',
          'production' => 'meter.production',
        ] as $key => $label): ?>
        <div class="form-row">
          <label class="form-label" for="electricity-<?= $this->e($key) ?>"><?= $this->te($label) ?></label>
          <input id="electricity-<?= $this->e($key) ?>" type="number" step="0.001" min="0" class="form-input" placeholder="kWh">
        </div>
        <?php endforeach; ?>
      </div>
      <div class="form-feedback" id="electricity-closure-state" hidden></div>
      <button type="button" class="btn btn-amber" id="electricity-btn"><?= $this->te('common.save') ?></button>
      <div class="form-feedback" id="electricity-feedback" role="status" aria-atomic="true"></div>
    </div>

    <div class="readings-history">
      <div class="readings-history-header">
        <h3 id="readings-electricity-history"><?= $this->te('meter.history') ?></h3>
        <button type="button" class="btn btn-red btn-sm" id="electricity-delete-all"><?= $this->te('meter.delete_all') ?></button>
      </div>
      <div class="gas-history" role="group" aria-labelledby="readings-electricity-title readings-electricity-history" tabindex="0">
        <table>
          <thead><tr>
            <th><?= $this->te('meter.date_time') ?></th>
            <th><?= $this->te('meter.import_t1') ?> (kWh)</th>
            <th><?= $this->te('meter.import_t2') ?> (kWh)</th>
            <th><?= $this->te('meter.export_t1') ?> (kWh)</th>
            <th><?= $this->te('meter.export_t2') ?> (kWh)</th>
            <th><?= $this->te('meter.production') ?> (kWh)</th>
            <th aria-label="<?= $this->e($this->t('meter.actions')) ?>"></th>
          </tr></thead>
          <tbody id="electricity-tbody"><tr><td colspan="7" class="td-empty">…</td></tr></tbody>
        </table>
      </div>
      <div class="form-feedback" id="electricity-del-feedback" role="status" aria-atomic="true"></div>
      <?= $this->partial('_pager', ['id' => 'electricity-pager']) ?>
    </div>

    <?php if (($batteries ?? []) !== []): ?>
    <section class="readings-battery" aria-labelledby="readings-battery-title">
      <h3 id="readings-battery-title"><?= $this->te('battery.title') ?></h3>
      <div class="readings-grid">
        <div class="gas-form">
          <h4><?= $this->te('meter.new_reading') ?></h4>
          <?php // Sélecteur masqué s'il n'y a qu'une batterie : le choix serait vide de
                // sens, mais le champ reste dans le DOM — le JS y lit toujours la cible.
                //
                // Une batterie HORS SERVICE reste listée et sélectionnable, suffixée de
                // sa date de fin de service — mêmes attributs, même raison que les
                // compteurs fermés (cf. $meterSelect) : `decommissioned_on` est une
                // borne EXCLUE, un relevé antérieur reste légitime, et c'est le serveur
                // qui tranche, sur `reading_at`. Sans ces attributs, un relevé daté de
                // la fin de service partait pour revenir en 422 — message anglais brut
                // du repository, affiché tel quel dans #battery-feedback (#68). ?>
          <div class="form-row<?= count($batteries) > 1 ? '' : ' bat-row-hidden' ?>">
            <label class="form-label" for="battery-target"><?= $this->te('battery.col_battery') ?></label>
            <select id="battery-target" class="form-input"><?php
              foreach ($batteries as $battery):
                  $outOfService = $battery->isDecommissionedOn($closureToday);
                  $label        = $this->e($battery->label());
                  if ($outOfService && $battery->decommissionedOn !== null) {
                      $label .= ' — ' . $this->te('battery.out_of_service_on', ['date' => $battery->decommissionedOn->format('Y-m-d')]);
                  }

                  // `data-closed` DÈS QUE la date existe, même à venir : une fin de
                  // service PROGRAMMÉE refuse déjà les relevés datés d'après elle.
                  // `data-closed-now` dit à part si elle a pris effet.
                  echo '<option value="' . $this->e((string) $battery->id) . '"'
                      . ($battery->decommissionedOn !== null ? ' data-closed="' . $this->e($battery->decommissionedOn->format('Y-m-d')) . '"' : '')
                      . ($outOfService ? ' data-closed-now="1"' : '')
                      . '>' . $label . '</option>';
              endforeach;
            ?></select>
          </div>
          <div class="cards cards-2">
            <div class="form-row">
              <label class="form-label" for="battery-date"><?= $this->te('meter.reading_date') ?></label>
              <input id="battery-date" type="date" class="form-input" value="<?= $this->e($today) ?>">
            </div>
            <div class="form-row">
              <label class="form-label" for="battery-time"><?= $this->te('meter.reading_time') ?></label>
              <input id="battery-time" type="time" class="form-input" value="<?= $this->e($now) ?>">
            </div>
          </div>
          <div class="cards cards-2">
            <div class="form-row"><label class="form-label" for="battery-charge"><?= $this->te('meter.battery_charge') ?></label><input id="battery-charge" type="number" step="0.001" min="0" class="form-input" placeholder="kWh"></div>
            <div class="form-row"><label class="form-label" for="battery-discharge"><?= $this->te('meter.battery_discharge') ?></label><input id="battery-discharge" type="number" step="0.001" min="0" class="form-input" placeholder="kWh"></div>
          </div>
          <p class="card-sub"><?= $this->te('meter.battery_hint') ?></p>
          <div class="form-feedback" id="battery-closure-state" hidden></div>
          <button type="button" class="btn btn-amber" id="battery-btn"><?= $this->te('common.save') ?></button>
          <div class="form-feedback" id="battery-feedback" role="status" aria-atomic="true"></div>
        </div>
        <div class="readings-history">
          <div class="readings-history-header">
            <h4 id="readings-battery-history"><?= $this->te('meter.history') ?></h4>
            <button type="button" class="btn btn-red btn-sm" id="battery-delete-all"><?= $this->te('meter.delete_all') ?></button>
          </div>
          <div class="gas-history" role="group" aria-labelledby="readings-battery-title readings-battery-history" tabindex="0">
            <table>
              <thead><tr>
                <th><?= $this->te('meter.date_time') ?></th>
                <th><?= $this->te('meter.battery_charge') ?></th>
                <th><?= $this->te('meter.battery_discharge') ?></th>
                <th aria-label="<?= $this->te('meter.actions') ?>"></th>
              </tr></thead>
              <tbody id="battery-tbody"><tr><td colspan="4" class="td-empty">…</td></tr></tbody>
            </table>
          </div>
          <div class="form-feedback" id="battery-del-feedback" role="status" aria-atomic="true"></div>
          <?= $this->partial('_pager', ['id' => 'battery-pager']) ?>
        </div>
      </div>
    </section>
    <?php endif; ?>
  </section>

  <?php foreach (['gas' => $gasLatest, 'water' => $waterLatest] as $energy => $latest):
      $id = $this->e($energy); ?>
  <section class="readings-panel" id="readings-<?= $id ?>" aria-labelledby="readings-<?= $id ?>-title">
    <h2 id="readings-<?= $id ?>-title"><?= $this->e($energyLabels[$energy]) ?></h2>
    <div class="readings-grid">
      <div class="gas-form">
        <h3><?= $this->te('meter.new_reading') ?></h3>
        <?= $meterSelect($energy, $energy) ?>
        <?php // L'historique met à jour le dernier index du compteur sélectionné. ?>
        <div class="card-sub" id="<?= $id ?>-latest"<?= $latest ? '' : ' hidden' ?>><?= $this->te('meter.latest') ?> : <strong id="<?= $id ?>-latest-value"><?= $latest ? $this->e($this->num((float) $latest['counter_m3'], 3)) : '' ?> m³</strong></div>
        <div class="cards cards-2">
          <div class="form-row">
            <label class="form-label" for="<?= $id ?>-date"><?= $this->te('meter.reading_date') ?></label>
            <input id="<?= $id ?>-date" type="date" class="form-input" value="<?= $this->e($today) ?>">
          </div>
          <div class="form-row">
            <label class="form-label" for="<?= $id ?>-time"><?= $this->te('meter.reading_time') ?></label>
            <input id="<?= $id ?>-time" type="time" class="form-input" value="<?= $this->e($now) ?>">
          </div>
        </div>
        <div class="form-row">
          <label class="form-label" for="<?= $id ?>-value"><?= $this->te('meter.counter_m3') ?></label>
          <input id="<?= $id ?>-value" type="number" step="0.001" min="0" class="form-input">
        </div>
        <div class="form-feedback" id="<?= $id ?>-closure-state" hidden></div>
        <button type="button" class="btn btn-amber" id="<?= $id ?>-btn"><?= $this->te('common.save') ?></button>
        <div class="form-feedback" id="<?= $id ?>-feedback" role="status" aria-atomic="true"></div>
      </div>

      <div class="readings-history">
        <div class="readings-history-header">
          <h3 id="readings-<?= $id ?>-history"><?= $this->te('meter.history') ?></h3>
          <button type="button" class="btn btn-red btn-sm" id="<?= $id ?>-delete-all"><?= $this->te('meter.delete_all') ?></button>
        </div>
        <div class="gas-history" role="group" aria-labelledby="readings-<?= $id ?>-title readings-<?= $id ?>-history" tabindex="0">
          <table>
            <thead><tr>
              <th><?= $this->te('meter.date_time') ?></th>
              <th><?= $this->te('meter.index_m3') ?></th>
              <th>Delta</th>
              <th aria-label="<?= $this->te('meter.actions') ?>"></th>
            </tr></thead>
            <tbody id="<?= $id ?>-tbody"><tr><td colspan="4" class="td-empty">…</td></tr></tbody>
          </table>
        </div>
        <div class="form-feedback" id="<?= $id ?>-del-feedback" role="status" aria-atomic="true"></div>
        <?= $this->partial('_pager', ['id' => $energy . '-pager']) ?>
      </div>
    </div>
  </section>
  <?php endforeach; ?>
</main>
</div>
<?php
    // État serveur transmis à meter-readings.js via un data block
    // JSON. Un <script type="application/json"> n'est jamais exécuté → hors
    // script-src, donc compatible avec la CSP durcie (sans nonce). #98
    $meterData = [
        // Fuseau d'affichage de l'utilisateur : les reading_at (UTC) sont
        // reconvertis vers ce fuseau côté client, et la saisie locale y est
        // interprétée avant conversion en UTC pour l'envoi.
        'timezone' => $timezone ?? 'UTC',
        'defaultReadingAtUtc' => $localNow->setTimezone(Dates::utc())->format('Y-m-d H:i:00'),
        'locale'   => $this->locale(),
        'i18n' => [
            'invalidUtility' => $this->t('meter.invalid_utility'),
            'invalidElectricity' => $this->t('meter.invalid_electricity'),
            'loading' => $this->t('common.loading'),
            'loadError' => $this->t('dash.load_error'),
            'sending' => $this->t('meter.sending'),
            'saved' => $this->t('meter.saved'),
            'unknownError' => $this->t('meter.unknown_error'),
            'networkError' => $this->t('meter.network_error'),
            'emptyGas' => $this->t('meter.empty_gas'),
            'emptyWater' => $this->t('meter.empty_water'),
            'emptyElectricity' => $this->t('meter.empty_electricity'),
            'emptyBattery' => $this->t('meter.empty_battery'),
            'invalidBattery' => $this->t('meter.battery_required'),
            'delete' => $this->t('meter.delete'),
            'deleteConfirm' => $this->t('meter.delete_confirm'),
            'deleteAll' => $this->t('meter.delete_all'),
            'deleteAllConfirm' => $this->t('meter.delete_all_confirm'),
            'deleted' => $this->t('meter.deleted'),
            'deleteNone' => $this->t('meter.delete_none'),
            'deleteError' => $this->t('meter.delete_error'),
            // Statut de pagination (#257) : jetons {page} / {pages} / {total}
            // substitués côté client, comme Translator::t() côté PHP.
            'pageStatus' => $this->t('meter.page_status'),
            'savedRefreshFailed' => $this->t('meter.saved_refresh_failed'),
            'savedElsewhere' => $this->t('meter.saved_elsewhere'),
            // Aucun compteur ouvert pour ce fluide (#55) : la saisie est bloquée
            // côté client plutôt que refusée en 422 après coup.
            'meterClosed' => $this->t('meters.entry_closed'),
            // Relevé daté du jour de fermeture ou après : la saisie est verrouillée
            // à l'écran, comme elle le serait par le serveur.
            'meterClosedOn' => $this->t('meters.entry_blocked'),
            // Mêmes deux états pour une batterie hors service (#68), en propre :
            // le vocabulaire des compteurs (« ce compteur est fermé ») ne se
            // transpose pas, et seul ce couple évite le refus serveur en anglais.
            'batteryDecommissioned' => $this->t('battery.entry_decommissioned'),
            'batteryDecommissionedOn' => $this->t('battery.entry_blocked'),
        ],
    ];
?>
<script type="application/json" id="meter-data"><?= json_encode($meterData, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/header.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/lang-switcher.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/tz.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/confirm.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/tabs.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/meter-readings.js') ?>"></script>
</body>
</html>
