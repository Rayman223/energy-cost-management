<?php

declare(strict_types=1);

use App\Domain\User;

/**
 * Template « Mon compte ».
 *
 * @var string|null $error
 * @var string|null $success
 * @var string|null $freshToken
 * @var User|null   $user
 * @var list<array{id:int,provider:string,label:string,is_primary:bool,created_at:string}> $identities
 * @var list<array{key:string,label:string}> $linkableProviders
 * @var \App\Domain\UserProfile $profile
 * @var list<array{id:int,name:string,prefix:string,scopes:string,last_used_at:?string,created_at:string,revoked_at:?string}> $tokens
 * @var list<string> $available
 * @var \App\Service\Import\ImportReport|null $importReport
 * @var list<array{id:string,label:string}> $timezoneOptions
 * @var array<string,string> $countries
 * @var list<string> $currencies
 * @var ?string $discordUrl
 * @var ?string $donateUrl
 * @var ?string $adsenseClient Identifiant éditeur AdSense (#185), null si publicité désactivée.
 * @var array{badge:bool,public:bool}|null $supportMember
 */
$csrf = \App\Security\Csrf::field();
// action="#" conserve le chemin et la langue de la requête, mais remplace
// l’ancre de section par un retour en haut, où sont affichés les retours du POST.
?>
<!DOCTYPE html>
<html lang="<?= $this->e($this->locale()) ?>" data-confirm-title="<?= $this->e($this->t('common.confirm_title')) ?>" data-confirm-ok="<?= $this->e($this->t('common.confirm')) ?>" data-confirm-cancel="<?= $this->e($this->t('common.cancel')) ?>">
<head>
<?= $this->partial('_head', [
    'title' => $this->t('account.title') . ' — ' . $this->t('app.title'),
    'css'   => ['assets/css/app-header.css', 'assets/css/lang-switcher.css', 'assets/css/confirm.css', 'assets/css/backoffice.css', 'assets/css/account.css'],
    'adsenseClient' => $adsenseClient ?? null,
]) ?>
</head>
<body>
<div class="wrap">
  <?= $this->partial('_header', [
      'subtitle'    => ($user?->displayName ?? '') . ($user?->isAdmin() ? ' · ' . $this->t('account.admin') : ''),
      'current'     => 'account',
      'isAdmin'     => $user?->isAdmin() ?? false,
      'discordUrl'  => $discordUrl ?? null,
      'donateUrl'   => $donateUrl ?? null,
      'available'   => $available,
      'timezone'    => $profile->timezone,
  ]) ?>

<main class="account-page">
  <h1><?= $this->te('account.title') ?></h1>
  <?php if ($success !== null): ?><div class="banner ok" role="status"><?= $this->e($success) ?></div><?php endif; ?>
  <?php if ($error !== null): ?><div class="banner err" role="alert"><?= $this->e($error) ?></div><?php endif; ?>

  <?php if ($freshToken !== null): ?>
  <div class="card account-token-notice">
    <h2><?= $this->te('account.token_fresh_title') ?></h2>
    <p class="hint"><?= $this->te('account.token_fresh_hint') ?></p>
    <div class="token-secret"><code><?= $this->e($freshToken) ?></code></div>
  </div>
  <?php endif; ?>

  <div class="account-layout">
    <nav class="account-nav" aria-label="<?= $this->te('account.navigation') ?>">
      <ul>
        <li><a href="#account-preferences"><?= $this->te('account.profile') ?></a></li>
        <?php if (!empty($oidcEnabled)): ?>
        <li><a href="#account-connections"><?= $this->te('account.identities') ?></a></li>
        <?php endif; ?>
        <li><a href="#account-tokens"><?= $this->te('account.tokens') ?></a></li>
        <li><a href="#account-import"><?= $this->te('import.title') ?></a></li>
        <li><a href="#account-export"><?= $this->te('account.rgpd') ?></a></li>
        <li><a href="#account-delete"><?= $this->te('account.delete') ?></a></li>
      </ul>
    </nav>

<div class="account-sections">
  <?php if (($supportMember['badge'] ?? false) === true): ?>
  <div class="card"><h2><?= $this->te('support.badge') ?></h2>
    <p><?= $this->te('support.badge_description') ?><?php if ($donateUrl !== null): ?> · <a href="<?= $this->e($donateUrl) ?>"><?= $this->te('support.manage_visibility') ?></a><?php endif; ?></p>
  </div>
  <?php endif; ?>

  <section class="card" id="account-preferences" aria-labelledby="account-preferences-title" tabindex="-1">
    <h2 id="account-preferences-title"><?= $this->te('account.profile') ?></h2>
    <form method="post" action="#">
      <?= $csrf ?>
      <input type="hidden" name="action" value="save_profile">
      <?php
      // Devise stockée hors référentiel → on la conserve comme option pour ne
      // pas la perdre silencieusement au prochain enregistrement.
      $currencyOptions = $currencies;
      if ($profile->currency !== '' && !in_array($profile->currency, $currencyOptions, true)) {
          array_unshift($currencyOptions, $profile->currency);
      }
      // Idem pour un pays stocké hors référentiel (ex. ancien code libre) : on
      // l'ajoute comme option pour qu'il reste sélectionné, sinon le <select>
      // retomberait sur « Aucun » et l'effacerait au prochain save.
      $storedCountry = $profile->country ?? '';
      $countryIsListed = $storedCountry !== '' && array_key_exists($storedCountry, $countries);
      ?>
      <fieldset class="account-preferences-group">
        <legend><?= $this->te('account.region') ?></legend>
        <p class="hint"><?= $this->te('account.profile_hint') ?></p>
        <div class="row">
          <div>
            <label for="account-country"><?= $this->te('account.country') ?></label>
            <select id="account-country" name="country" data-country-select>
              <option value=""><?= $this->te('account.country_none') ?></option>
              <?php if ($storedCountry !== '' && !$countryIsListed): ?>
                <option value="<?= $this->e($storedCountry) ?>" selected><?= $this->e($storedCountry) ?></option>
              <?php endif; ?>
              <?php foreach ($countries as $iso => $cname): ?>
                <option value="<?= $this->e($iso) ?>"
                        data-currency="<?= $this->e((string) (\App\Domain\EuropeanCountries::currencyOf($iso) ?? '')) ?>"
                        <?= $profile->country === $iso ? 'selected' : '' ?>><?= $this->e($cname) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label for="account-currency"><?= $this->te('account.currency') ?></label>
            <select id="account-currency" name="currency" data-currency-select>
              <?php foreach ($currencyOptions as $cur): ?>
                <option value="<?= $this->e($cur) ?>"<?= $profile->currency === $cur ? ' selected' : '' ?>><?= $this->e($cur) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label for="account-timezone"><?= $this->te('account.timezone') ?></label>
            <select id="account-timezone" name="timezone">
              <?php foreach ($timezoneOptions as $timezoneOption): ?>
                <?php $tzId = $timezoneOption['id']; ?>
                <option value="<?= $this->e($tzId) ?>"<?= $tzId === $profile->timezone ? ' selected' : '' ?>><?= $this->e($timezoneOption['label']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label for="account-locale"><?= $this->te('account.locale') ?></label>
            <?php
            // Garantit que la locale courante reste sélectionnable même si elle
            // n'est plus dans la liste disponible, sinon le <select> retomberait
            // silencieusement sur la 1re option au prochain enregistrement.
            $localeOptions = $available;
            if (!in_array($profile->locale, $localeOptions, true)) {
                $localeOptions[] = $profile->locale;
            }
            ?>
            <select id="account-locale" name="locale">
              <?php foreach ($localeOptions as $loc): ?>
                <option value="<?= $this->e($loc) ?>"<?= $loc === $profile->locale ? ' selected' : '' ?>><?= $this->e(\App\I18n\Locale::displayName($loc)) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </fieldset>
      <fieldset class="account-preferences-group">
        <legend><?= $this->te('account.electricity_pricing') ?></legend>
        <?php if (!empty($dynamicEnabled)): ?>
        <label for="account-bidding-zone"><?= $this->te('account.bidding_zone') ?></label>
        <input id="account-bidding-zone" type="text" name="bidding_zone" value="<?= $this->e($profile->biddingZone ?? '') ?>" placeholder="10YBE----------2">
        <?php // Plus de sélecteur fixe/dynamique ici : le mode est porté par la grille
              // tarifaire, où il est versionné par période de validité (#245). ?>
        <p class="hint"><?= $this->te('account.pricing_mode_moved') ?></p>
        <?php
          // Format décimal fixe puis retrait des zéros de fin : évite la notation
          // scientifique du cast (string) d'un petit float (0.0000001 → "1.0E-7"),
          // invalide/illisible dans un input number.
          $num = static fn (float $v, int $d): string => rtrim(rtrim(number_format($v, $d, '.', ''), '0'), '.');
        ?>
        <?php // Pas de champ TVA ici : le taux se saisit sur la grille tarifaire, seule
              // source depuis #232 — l'y dupliquer laisserait deux valeurs divergentes. ?>
        <label for="account-supplier-markup"><?= $this->te('account.supplier_markup') ?></label>
        <input id="account-supplier-markup" type="number" name="supplier_markup_per_kwh" step="0.0000001" min="-1" max="1" value="<?= $this->e($num($profile->supplierMarkupPerKwh, 7)) ?>" aria-describedby="account-supplier-markup-hint">
        <p class="hint" id="account-supplier-markup-hint"><?= $this->te('account.supplier_markup_hint') ?></p>
        <?php else: ?>
        <?php // Zone de marché et marge fournisseur masquées et non soumises : la route
              // reconduit les valeurs en base (préservation), pas besoin de champ caché.
              // Deux raisons possibles de masquer, deux messages : le tarif dynamique est
              // coupé sur le serveur, ou l'utilisateur n'a aucune grille indexée au marché
              // — auquel cas ces réglages ne pèsent sur aucun calcul (#253). ?>
        <?php if (empty($dynamicServerEnabled)): ?>
        <p class="hint"><?= $this->te('account.pricing_mode_dynamic_disabled') ?></p>
        <?php else: ?>
        <p class="hint"><?= $this->te('account.no_dynamic_grid_hint') ?></p>
        <?php endif; ?>
        <?php endif; ?>
      </fieldset>
      <fieldset class="account-preferences-group">
        <legend><?= $this->te('account.statistics') ?></legend>
        <?php // Contribution aux statistiques agrégées de /stats (#8). Case COCHÉE par
              // défaut : le champ est nommé « contribuer », si bien qu'un POST sans lui
              // vaut retrait — cf. la note dans app/routes/account.php. ?>
        <label class="checkbox-row">
          <input type="checkbox" name="stats_contribute" value="1" aria-describedby="account-stats-hint"<?= $profile->statsOptOut ? '' : ' checked' ?>>
          <?= $this->te('account.stats_contribute') ?>
        </label>
        <p class="hint" id="account-stats-hint"><?= $this->te('account.stats_contribute_hint', ['k' => \App\Repository\Contract\StatisticsRepositoryInterface::MIN_HOUSEHOLDS]) ?></p>
      </fieldset>
      <button type="submit"><?= $this->te('account.save_profile') ?></button>
    </form>
  </section>

  <?php if (!empty($oidcEnabled)): ?>
  <section class="card" id="account-connections" aria-labelledby="account-connections-title" tabindex="-1">
    <h2 id="account-connections-title"><?= $this->te('account.identities') ?></h2>
    <p class="hint"><?= $this->te('account.identities_hint') ?></p>
    <div class="account-table" role="region" aria-label="<?= $this->te('account.linked_providers') ?>" tabindex="0">
      <table>
        <tr><th scope="col"><?= $this->te('account.identity_provider') ?></th><th scope="col"><?= $this->te('account.identity_since') ?></th><th scope="col"><?= $this->te('account.actions') ?></th></tr>
        <?php foreach ($identities as $idn): ?>
        <tr>
          <th scope="row" id="account-provider-<?= $idn['id'] ?>"><?= $this->partial('oidc-provider-icon', ['key' => $idn['provider']]) ?> <?= $this->e($idn['label']) ?><?= $idn['is_primary'] ? ' <span class="identity-primary">· ' . $this->te('account.identity_primary') . '</span>' : '' ?></th>
          <td class="muted"><?= $this->localDateTime($idn['created_at'] ?? null, $profile->timezone) ?></td>
          <td><?php if (count($identities) > 1): ?>
            <form method="post" action="#" data-confirm="<?= $this->e($this->t('account.identity_unlink_confirm', ['provider' => $idn['label']])) ?>" data-confirm-ok="<?= $this->e($this->t('account.identity_unlink')) ?>" data-confirm-danger>
              <?= $csrf ?>
              <input type="hidden" name="action" value="unlink_provider">
              <input type="hidden" name="identity_id" value="<?= $idn['id'] ?>">
              <button type="submit" class="ghost btn-compact" aria-describedby="account-provider-<?= $idn['id'] ?>"><?= $this->te('account.identity_unlink') ?></button>
            </form>
          <?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
      </table>
    </div>
    <?php if ($linkableProviders !== []): ?>
      <p class="hint mt-12"><?= $this->te('account.identity_link_hint') ?></p>
      <?php foreach ($linkableProviders as $lp): ?>
        <a class="btn-provider" href="<?= $this->e($this->url('auth/login') . '?provider=' . rawurlencode($lp['key']) . '&link=1') ?>">
          <?= $this->partial('oidc-provider-icon', ['key' => $lp['key']]) ?>
          <span><?= $this->te('account.identity_link_with', ['provider' => $lp['label']]) ?></span>
        </a>
      <?php endforeach; ?>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <section class="card" id="account-tokens" aria-labelledby="account-tokens-title" tabindex="-1">
    <h2 id="account-tokens-title"><?= $this->te('account.tokens') ?></h2>
    <p class="hint"><?= $this->te('account.tokens_hint') ?></p>
    <?php if ($tokens === []): ?>
      <p class="muted"><?= $this->te('account.tokens_none') ?></p>
    <?php else: ?>
      <div class="account-table" role="region" aria-label="<?= $this->te('account.token_list') ?>" tabindex="0">
        <table>
          <tr><th scope="col"><?= $this->te('account.token_name') ?></th><th scope="col"><?= $this->te('account.token_prefix') ?></th><th scope="col"><?= $this->te('account.token_last') ?></th><th scope="col"><?= $this->te('account.token_status') ?></th><th scope="col"><?= $this->te('account.actions') ?></th></tr>
          <?php foreach ($tokens as $t): ?>
          <tr>
            <th scope="row" id="account-token-<?= $t['id'] ?>"><?= $this->e($t['name']) ?></th>
            <td><code><?= $this->e($t['prefix']) ?>…</code></td>
            <td class="muted"><?= $this->localDateTime($t['last_used_at'] ?? null, $profile->timezone) ?></td>
            <td><?= $t['revoked_at'] !== null ? '<span class="muted">' . $this->te('account.token_revoked') . '</span>' : $this->te('account.token_active') ?></td>
            <td><?php if ($t['revoked_at'] === null): ?>
              <form method="post" action="#" data-confirm="<?= $this->e($this->t('account.token_revoke_confirm')) ?>" data-confirm-ok="<?= $this->e($this->t('account.token_revoke')) ?>" data-confirm-danger>
                <?= $csrf ?>
                <input type="hidden" name="action" value="token_revoke">
                <input type="hidden" name="token_id" value="<?= $t['id'] ?>">
                <button type="submit" class="ghost btn-compact" aria-describedby="account-token-<?= $t['id'] ?>"><?= $this->te('account.token_revoke') ?></button>
              </form>
            <?php endif; ?></td>
          </tr>
          <?php endforeach; ?>
        </table>
      </div>
    <?php endif; ?>
    <form method="post" action="#">
      <?= $csrf ?>
      <input type="hidden" name="action" value="token_create">
      <label for="account-token-name"><?= $this->te('account.token_new') ?></label>
      <input id="account-token-name" type="text" name="token_name" placeholder="HomeWizard" required>
      <button type="submit"><?= $this->te('account.token_create') ?></button>
    </form>
    <p class="hint mt-12"><?= $this->te('account.tokens_usage') ?>
       <a href="<?= $this->url('api-guide') ?>"><?= $this->te('account.tokens_usage_link') ?></a></p>
  </section>

  <section class="card" id="account-import" aria-labelledby="account-import-title" tabindex="-1">
    <h2 id="account-import-title"><?= $this->te('import.title') ?></h2>
    <p class="hint"><?= $this->te('import.hint') ?></p>

    <?= $this->partial('_import_report', ['importReport' => $importReport]) ?>

    <form method="post" action="#" enctype="multipart/form-data">
      <?= $csrf ?>
      <input type="hidden" name="action" value="import">
      <div class="row">
        <div>
          <label for="energy_type"><?= $this->te('import.energy_type') ?></label>
          <select id="energy_type" name="energy_type">
            <option value="electricity"><?= $this->te('import.type_electricity') ?></option>
            <option value="gas"><?= $this->te('import.type_gas') ?></option>
            <option value="water"><?= $this->te('import.type_water') ?></option>
            <?php // Proposé seulement si le compte a déclaré au moins une batterie :
                  // un import sans cible échouerait, et un sélecteur vide n'aiderait
                  // pas à comprendre pourquoi (#26).
                  if (($batteries ?? []) !== []): ?>
            <option value="battery"><?= $this->te('import.type_battery') ?></option>
            <?php endif; ?>
          </select>
        </div>
        <div>
          <label for="unit"><?= $this->te('import.unit') ?></label>
          <select id="unit" name="unit">
            <?php foreach (\App\Service\Import\ImportMapping::UNITS['electricity'] as $u): ?>
              <option value="<?= $this->e($u) ?>"><?= $this->te('import.unit_' . $u) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <label for="import_file"><?= $this->te('import.file') ?></label>
      <input id="import_file" type="file" name="import_file" accept=".csv,.json" required>
      <div class="row">
        <div>
          <label for="ts_col"><?= $this->te('import.ts_col') ?></label>
          <input id="ts_col" type="text" name="ts_col" list="import-columns" placeholder="timestamp">
        </div>
        <div id="import-value-col">
          <label for="value_col"><?= $this->te('import.value_col') ?></label>
          <input id="value_col" type="text" name="value_col" list="import-columns" placeholder="value">
        </div>
      </div>

      <!-- Mapping colonne → index, électricité (#134). Un champ par registre :
           plusieurs index d'un même fichier s'importent donc en une passe. Masqué
           pour gaz/eau par import.js ; sans JS, tout reste visible et le serveur
           ignore les champs hors sujet. -->
      <fieldset id="import-registers" class="import-registers">
        <legend><?= $this->te('import.columns_title') ?></legend>
        <p class="hint"><?= $this->te('import.columns_hint') ?></p>
        <div class="row">
          <?php foreach (\App\Infrastructure\MeterTopology::ELECTRICITY_REGISTERS as $register): ?>
            <div>
              <label for="reg_<?= $this->e($register) ?>"><?= $this->te('import.reg_' . $register) ?></label>
              <input id="reg_<?= $this->e($register) ?>" type="text" name="registers[<?= $this->e($register) ?>]"
                     list="import-columns" placeholder="<?= $this->e($register) ?>">
            </div>
          <?php endforeach; ?>
        </div>
      </fieldset>

      <!-- Mapping colonne → compteur de batterie (#26). Même mécanique que les
           registres élec, jeu de clés différent : `charge` et `discharge`. La
           batterie visée est choisie ici et non déduite du fichier — deux
           batteries mêlées dans un même CSV seraient indétectables ligne à ligne.
           Masqué hors type « batterie » par import.js ; sans JS tout reste visible
           et le serveur ignore les champs hors sujet. -->
      <?php if (($batteries ?? []) !== []): ?>
      <fieldset id="import-battery" class="import-registers">
        <legend><?= $this->te('import.battery_title') ?></legend>
        <p class="hint"><?= $this->te('import.battery_hint') ?></p>
        <div class="row">
          <div>
            <label for="battery_id"><?= $this->te('import.battery_target') ?></label>
            <select id="battery_id" name="battery_id">
              <?php foreach ($batteries as $battery): ?>
              <option value="<?= $this->e((string) $battery->id) ?>"><?= $this->e($battery->label()) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <?php foreach (\App\Repository\Contract\BatteryIngestionInterface::KINDS as $kind): ?>
          <div>
            <label for="reg_<?= $this->e($kind) ?>"><?= $this->te('import.reg_' . $kind) ?></label>
            <input id="reg_<?= $this->e($kind) ?>" type="text" name="registers[<?= $this->e($kind) ?>]"
                   list="import-columns" placeholder="<?= $this->e($kind) ?>">
          </div>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <?php endif; ?>

      <!-- Compteur visé par l'import (#55). Même raison que pour la batterie :
           un import alimente UN compteur, et deux compteurs mêlés dans un même
           fichier seraient indétectables ligne à ligne. Toutes les énergies sont
           listées dans un seul <select>, groupées ; import.js n'affiche que les
           options de l'énergie choisie.

           « Compteur par défaut » n'est proposé que si l'énergie choisie compte au
           plus UN compteur : au-delà, il n'existe pas de défaut, et le serveur
           refuse l'ambiguïté plutôt que d'écrire dans le plus ancien. C'est
           import.js qui le montre ou le cache, la liste étant partagée par les
           trois énergies. -->
      <?php if (($metersByEnergy ?? []) !== []): ?>
      <fieldset id="import-meter" class="import-registers">
        <legend><?= $this->te('import.meter_title') ?></legend>
        <p class="hint"><?= $this->te('import.meter_hint') ?></p>
        <div class="row">
          <div>
            <label for="meter_id"><?= $this->te('import.meter_target') ?></label>
            <select id="meter_id" name="meter_id">
              <option value="" data-energy="" data-default="1"><?= $this->te('import.meter_default') ?></option>
              <?php foreach ($metersByEnergy as $energy => $meters): ?>
                <?php foreach ($meters as $meter): ?>
                <option value="<?= $this->e((string) $meter->id) ?>" data-energy="<?= $this->e($energy) ?>">
                  <?= $meter->isNamed() ? $this->e($meter->label) : $this->te($meter->defaultLabelKey()) ?>
                </option>
                <?php endforeach; ?>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </fieldset>
      <?php endif; ?>

      <!-- Colonnes du fichier choisi, injectées par import.js (autocomplétion). -->
      <datalist id="import-columns"></datalist>

      <label class="mt-12"><input type="checkbox" name="dry_run" value="1" checked> <?= $this->te('import.dry_run') ?></label>
      <label class="mt-12"><input type="checkbox" name="overwrite" value="1"> <?= $this->te('import.overwrite') ?></label>
      <p class="hint"><?= $this->te('import.overwrite_hint') ?></p>
      <p class="hint" id="import-overwrite-warning" role="alert" hidden>⚠ <?= $this->te('import.overwrite_dryrun_warning') ?></p>
      <button type="submit"><?= $this->te('import.submit') ?></button>
    </form>
  </section>

  <section class="card" id="account-export" aria-labelledby="account-export-title" tabindex="-1">
    <h2 id="account-export-title"><?= $this->te('account.rgpd') ?></h2>
    <a class="account-export" href="<?= $this->url('account') ?>?export=1"><?= $this->te('account.export') ?></a>
    <ul class="account-legal-links">
      <li><a href="<?= $this->url('terms') ?>"><?= $this->te('legal.terms') ?></a></li>
      <li><a href="<?= $this->url('privacy') ?>"><?= $this->te('legal.privacy') ?></a></li>
      <li><a href="<?= $this->url('cookies') ?>"><?= $this->te('legal.cookies') ?></a></li>
      <li><a href="<?= $this->url('legal-notice') ?>"><?= $this->te('legal.notice') ?></a></li>
    </ul>
  </section>

  <section class="card account-danger" id="account-delete" aria-labelledby="account-delete-title" tabindex="-1">
    <h2 id="account-delete-title"><?= $this->te('account.delete') ?></h2>
    <p><?= $this->te('account.delete_warning') ?></p>
    <p class="hint" id="account-delete-hint"><?= $this->te('account.delete_public_templates_kept') ?></p>
    <form method="post" action="#" data-confirm="<?= $this->e($this->t('account.delete_js_confirm')) ?>" data-confirm-ok="<?= $this->e($this->t('account.delete')) ?>" data-confirm-danger>
      <?= $csrf ?>
      <input type="hidden" name="action" value="delete_account">
      <label for="account-delete-confirm"><?= $this->te('account.delete_confirm_label', ['keyword' => $this->t('account.delete_keyword')]) ?></label>
      <input id="account-delete-confirm" type="text" name="confirm" aria-describedby="account-delete-hint">
      <button type="submit" class="danger"><?= $this->te('account.delete') ?></button>
    </form>
  </section>
</div>
  </div>
</main>
</div>
<?php
// Options d'unité par type d'énergie (valeur => libellé traduit), pour la
// bascule côté client. Bloc de données JSON (jamais exécuté) : hors script-src,
// compatible avec la CSP durcie (sans nonce). Cf. dashboard.php / #98.
$unitOptions = [];
foreach (\App\Service\Import\ImportMapping::UNITS as $type => $units) {
    foreach ($units as $u) {
        $unitOptions[$type][] = [$u, $this->t('import.unit_' . $u)];
    }
}
?>
<script type="application/json" id="import-units"><?= json_encode($unitOptions, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/header.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/lang-switcher.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/import.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/confirm.js') ?>"></script>
<script defer src="<?= \App\Support\Assets::url('assets/js/account.js') ?>"></script>
</body>
</html>
