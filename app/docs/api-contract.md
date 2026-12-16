# Contrat de l'API interne (`app/routes/api.php`, route `/api`)

> **Référence figée — Phase 0 de la refonte initiale.**
> Ce document décrit le comportement **actuel** de `api.php` (branche `main`)
> avant le découplage front/back. Il sert de contrat de non-régression pendant le
> refactoring : toute évolution de l'API doit être confrontée à ce document.

## Généralités

- **Point d'entrée unique** : `/api?action=<action>`. Le verbe HTTP (`GET`/`POST`)
  sélectionne le groupe d'actions.
- **En-têtes de réponse** (toujours) :
  `Content-Type: application/json; charset=utf-8`,
  `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`.
- **Encodage JSON** : `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`.
- **Sécurité**. L'API applique la politique d'accès de l'instance avant de
  traiter l'action. Un jeton Bearer authentifié donne accès aux seules actions
  POST d'ingestion. Les autres POST exigent `Content-Type: application/json`,
  avec ou sans paramètres de type, y compris si l'action utilise un corps vide.

### Codes de statut

| Code | Cas |
|------|-----|
| 200  | Succès (les payloads « données » n'ont pas forcément de champ `ok`). |
| 400  | Action inconnue (`Unknown action` en GET, `Unknown POST action` en POST). |
| 405  | Verbe non géré (ni GET ni POST exploitable) → `Method not allowed`. |
| 415  | Type de contenu absent ou différent de `application/json` pour un POST hors Bearer authentifié. |
| 422  | Validation d'entrée (date invalide, year/month hors borne, valeur compteur invalide, champ requis manquant…). |
| 500  | Erreur interne, y compris une configuration HTTP Basic incomplète. Message `Internal server error`. |
| 503  | API indisponible pendant le chargement de la configuration, la connexion SQL ou la préparation de la requête. Message `Service unavailable`. |

### Conventions de réponse

- Les actions **« données »** (`today`, `monthly_delta`, `chart_data`,
  `*_monthly_series`, `tariffs`) renvoient directement l'objet/tableau métier,
  **sans** enveloppe `{ ok }`.
- Les actions **« historique paginé »** (`gas_history`, `water_history`,
  `electricity_history`) renvoient une page :
  `{ items, total, page, per_page }` (#257). `page` est celle réellement servie :
  une page au-delà du dernier relevé est ramenée à la dernière page non vide.
  Paramètres communs : `page` (défaut 1, minimum 1) et `per_page` (défaut 25,
  plafonné à 200). Un `per_page` inutilisable (absent, vide, non numérique, ≤ 0)
  retombe sur le défaut ; `per_page` est toujours répété dans la réponse, qui
  fait foi.
- Les actions **« estimation de coût »** (`month_cost`, `cost_estimate`,
  `gas_cost`, `gas_month_cost`) renvoient un objet avec `available: bool` ; si
  `false`, un champ `reason` explique pourquoi (voir `CostCalculationService`).
- Les actions **« mutation »** (POST) renvoient `{ "ok": true, … }` en succès et
  `{ "ok": false, "error": … }` en erreur.
- Les réponses **500 et 503** contiennent `{ "ok": false, "error": "<message public>", "request_id": "<référence>" }`.
  La référence permet de retrouver le diagnostic dans le journal du serveur.

---

## Actions GET

| `action` | Paramètres | Réponse (forme) |
|----------|-----------|-----------------|
| `today` | `meter_id?` | Index du jour d'UN compteur (`getTodayIndexValues`). Ce sont des odomètres : ils ne se somment pas. `meter_id` facultatif si le compte n'a qu'un compteur électrique (cf. § Compteurs). |
| `monthly_delta` | — | Deltas du mois courant (`getMonthlyDeltas`), **tous compteurs sommés**. N'accepte pas de `meter_id`. |
| `chart_data` | `days` (défaut 30) | Séries journalières pour le graphique (`getDailyDeltasForChart`), **tous compteurs sommés**. |
| `month_cost` | `year` (défaut année courante), `month` (défaut mois courant) | `estimateMonthElectricity(year, month)`. `422` si `year ∉ [2000,2100]` ou `month ∉ [1,12]`. |
| `gas_history` | `meter_id?`, `page`, `per_page` | Page de relevés gaz (`UtilityReadingRepository::getReadingsPage`) : `{ items:[{ id, reading_at, counter_m3, delta_m3:number\|null }], total, page, per_page }`, du plus récent au plus ancien. `delta_m3` de la dernière ligne tient compte du relevé précédent, hors page. |
| `water_history` | `meter_id?`, `page`, `per_page` | Page de relevés eau, même forme que `gas_history`. |
| `electricity_history` | `meter_id?`, `page`, `per_page` | Page d'index élec (`ElectricityReadingRepository::getHistoryPage`) : `{ items:[{ reading_at, import_t1, import_t2, export_t1, export_t2, production }], previous, total, page, per_page }`. Une page = `per_page` horodatages distincts ; `previous` est le relevé immédiatement plus ancien (ou `null`), fourni pour le calcul des deltas côté client. |
| `electricity_monthly_series` | `months` (défaut 12, borné 1–60) | Consommation mensuelle pour le graphique (`getMonthlyDeltaSeries`) : `[{ month:"YYYY-MM", import_t1, import_t2, export_t1, export_t2, solar:number\|null, partial:bool }]`. |
| `gas_monthly_series` | `months` (défaut 12, borné 1–60) | Volume gaz mensuel (`UtilityConsumptionSeriesService`) : `[{ month:"YYYY-MM", delta_m3, partial:bool }]`. |
| `water_monthly_series` | `months` (défaut 12, borné 1–60) | Volume eau mensuel, même forme que `gas_monthly_series`. |
| `cost_estimate` | — | `estimateCurrentMonthElectricity()`. |
| `gas_cost` | — | `estimateLastGasPeriod()`. |
| `gas_month_cost` | `year`, `month` (mêmes défauts/validations que `month_cost`) | `estimateMonthGas(year, month)`. |
| `annual_consumption` | `year` (défaut année courante UTC, de 2000 à 2100) | Rapport annuel avec `electricity`, `gas`, `water` et le récapitulatif TTC `expenses`. |
| `water_month_cost` | `year`, `month` (mêmes défauts/validations que `month_cost`) | `estimateMonthWater(year, month)` — **volume m³ uniquement** (pas de coût : aucun tarif eau). |
| `battery_history` | `battery_id?`, `page`, `per_page` | Page d'index d'UNE batterie (#26) : `{ items:[{ id, reading_at, charge:number\|null, discharge:number\|null, delta_charge:number\|null, delta_discharge:number\|null }], total, page, per_page }`, du plus récent au plus ancien. `battery_id` facultatif si le compte n'a qu'une batterie (cf. § Batteries). Un delta se prend contre le dernier relevé où **ce** compteur figurait, pas contre la ligne précédente. |
| `tariffs` | — | `{ electricity: [...], gas: [...] }` ; chaque grille : `{ id, name, valid_from (Y-m-d), valid_to (Y-m-d|null, **exclue**), lines, pricing_mode }`. |
| *(autre)* | — | `400 { ok:false, error:"Unknown action" }`. |

### Dépenses TTC du rapport annuel

`expenses.total` somme les estimations TTC disponibles de l’électricité, du gaz
et de l’eau, crédits d’injection déjà inclus dans le coût électrique. Le montant
est exprimé dans `expenses.currency`. `expenses.partial` indique qu’il manque
des montants ou que la couverture des relevés ou des tarifs est incomplète.
`expenses.total` et `expenses.currency` valent `null` lorsqu’aucun montant ne
peut être totalisé. `expenses.mixed_currencies` signale un conflit de devises
entre énergies ou entre grilles successives. Les estimations indiquent la devise
de chaque sous-période dans `tariff_segments` et signalent par `mixed_currencies`
les périodes dont les grilles utilisent plusieurs devises.

### Forme d'une estimation électricité (`cost_estimate`, `month_cost`)

```jsonc
{
  "available": true,
  "period_from": "…", "period_to": "…",
  "days": 30,
  "tariff_name": "…",
  "tariff_rates": { /* lignes du tarif */ },
  "deltas": { /* prelev_jour, prelev_nuit, injec_jour, injec_nuit, solar, from, to */ },
  "cost": { /* sortie de TariffCalculatorService::calculateElectricityCost */ }
}
// ou, si indisponible :
{ "available": false, "reason": "No data for current month" }
```

Si le décompte mensuel comporte une composante de prélèvement T2, `cost.net_cost_per_kwh_by_register`
contient les coûts moyens TTC par kWh pour `t1` (heures pleines) et `t2` (heures creuses).
Les frais fixes sont répartis au prorata des kWh prélevés sur le mois et les crédits
d'injection sont exclus. Une plage sans prélèvement vaut `null`.

### Forme d'une estimation gaz (`gas_cost`, `gas_month_cost`)

`available: true` avec `period_from/to`, `days`, `delta_m3`, `kwh`,
`pcs_coefficient`, `tariff_name`, `tariff_rates`, `cost` (sortie de
`calculateGasCost`). `gas_month_cost` ajoute `month_start/end`, `calendar_days`,
`is_projection` (true quand le mois en cours est projeté jusqu'à sa fin). Sinon
`{ available:false, reason }`.

La consommation mensuelle est **interpolée à minuit** le 1er du mois et le 1er du
mois suivant (cf. `MonthlyConsumptionInterpolator`) : le décalage horaire des
relevés manuels est récupéré par extrapolation aux bornes, et les relevés
intermédiaires servent d'ancrages. Même méthode pour l'électricité (`month_cost`)
et l'eau (`water_month_cost`).

### Forme d'une consommation eau (`water_month_cost`)

`available: true` avec `period_from/to`, `month_start/end`, `days`,
`calendar_days`, `is_projection`, `delta_m3` (**volume m³, sans coût** : l'eau n'a
pas de tarif). Sinon `{ available:false, reason }` (ex. « Relevé manquant : le
calcul se fera dès le prochain relevé. »).

---

## Actions POST

Corps **JSON** (`Content-Type: application/json`). Un corps illisible est traité
comme `{}`.

| `action` | Corps attendu | Réponse succès | Validations (→ 422) |
|----------|---------------|----------------|---------------------|
| `gas_entry` | `{ counter_m3: float>=0, reading_at?: date, meter_id?: int }` | `{ ok:true, saved_at (ISO), counter_m3 }` | `counter_m3` invalide/<0 ; date invalide ; compteur inconnu ou ambigu ; relevé déjà existant à cette date **sur ce compteur** ; `counter_m3` < relevé précédent ou > relevé suivant **du même compteur**. |
| `water_entry` | `{ counter_m3: float>=0, reading_at?: date, meter_id?: int }` | `{ ok:true, saved_at (ISO), counter_m3 }` | idem `gas_entry`. |
| `delete_electricity_all` | `{ meter_id?: int }` | `{ ok:true, deleted: int }` | compteur inconnu ou ambigu. Supprime uniquement les relevés du compteur visé ; `deleted` compte les lignes supprimées, tous registres confondus (pas les horodatages). |
| `delete_electricity_meter` | `{ meter_id?: int }` | `{ ok:true, deleted: 0\|1 }` | compteur inconnu ou ambigu. Supprime le compteur visé, ses registres et ses relevés en cascade ; `deleted` compte les compteurs supprimés. |
| `save_tariff` | `{ energy_type: "electricity"\|"gas"\|"water", name, valid_from: date, valid_to?: date (**exclue**), lines: object, pricing_mode?: string }` | `{ ok:true, id }` | champ requis manquant (`energy_type`, `name`, `valid_from`, `lines`) ; `energy_type` hors énum ; `valid_from`/`valid_to` invalides ; `valid_to` ≤ `valid_from` (plage vide, la borne de fin étant exclue) ; clé de ligne hors format ; montant de ligne illisible ; aucune ligne exploitable. |
| `battery_entry` | `{ battery_id?: int, charge?: float>=0, discharge?: float>=0, reading_at?: date }` | `{ ok:true, battery_id, saved_at (ISO), received, inserted }` | batterie inconnue ou ambiguë ; aucun des deux compteurs fourni ; valeur invalide/<0 ; ce **compteur** existe déjà à cet horodatage ; valeur < relevé précédent ou > relevé suivant **du même compteur** ; un autre relevé existe déjà dans le jour civil. |
| `ingest_battery` | `{ battery_id?: int, readings: [{ timestamp: date, charge?, discharge? }] }` ou une lecture unique à la racine | `{ ok:true, battery_id, received, inserted }` | batterie inconnue ou ambiguë ; `readings` non tableau ; batch > 1000 ; horodatage invalide ; aucun compteur sur une lecture ; valeur invalide/<0. Un jour déjà servi est **ignoré en silence**, pas refusé. |
| `delete_battery_reading` | `{ battery_id?: int, id: int }` | `{ ok:true, deleted: 0\|1 }` | batterie inconnue ou ambiguë ; `id` invalide. Un `id` appartenant à une autre batterie renvoie `deleted:0`. |
| `delete_battery_readings_all` | `{ battery_id?: int }` | `{ ok:true, deleted: int }` | batterie inconnue ou ambiguë. Ne vide que la batterie visée. |
| *(autre)* | — | — | `400 { ok:false, error:"Unknown POST action" }`. |

### Batteries (#26)

`ingest_battery` est la **seule** route batterie ouverte aux jetons Bearer, aux
côtés de `ingest_electricity` / `ingest_gas` / `ingest_water`. Les autres sont
réservées à la session navigateur.

`battery_id` est **facultatif quand le compte ne possède qu'une batterie** — le
cas de la grande majorité des installations, et l'exiger obligerait chaque agent à
connaître un identifiant de base de données. Dès qu'il y en a plusieurs,
l'ambiguïté est refusée en 422 avec la liste des identifiants
(`battery_id is required (several batteries: 3, 7)`) : deviner écrirait dans la
mauvaise batterie sans que rien ne le signale.

`charge` et `discharge` sont des **index cumulés en kWh** (comme les registres
élec), pas l'énergie d'une période. Les deux vivent sur une même ligne mais se
relèvent **indépendamment** : beaucoup d'onduleurs n'en exposent qu'un. Un
compteur encore vide à un horodatage est donc **complété** par une seconde
écriture — ce n'est ni un doublon, ni un second relevé du jour. Un compteur déjà
renseigné n'est jamais écrasé en silence.

**Plafond : un relevé par batterie et par jour civil**, délimité dans le fuseau de
l'utilisateur (`user_profiles.timezone`). La valorisation étant mensuelle, une
granularité plus fine n'ajouterait aucune précision au bilan. `battery_entry` le
refuse explicitement (422) ; `ingest_battery` ignore la lecture en silence, pour
qu'un agent poussant toutes les heures soit dédupliqué plutôt que mis en échec.

### Compteurs (#55)

Les deux actions de suppression électrique sont réservées aux sessions navigateur,
comme les autres suppressions ; elles ne sont pas ouvertes aux jetons Bearer.
Le bouton « Tout supprimer » de `/meter-readings` utilise `delete_electricity_all`
et conserve l'identifiant, le nom, les dates et les registres du compteur.
Un compteur vide ou absent renvoie `deleted:0` sans être créé.
`delete_electricity_meter` conserve son comportement destructif pour les appels
existants, mais n'est plus utilisé par ce bouton (#67).

Un foyer peut déclarer **plusieurs compteurs par énergie** (maison + atelier, ou
un compteur remplacé en cours d'année) sur la page `/meters`. Toutes les routes
d'ÉCRITURE et d'HISTORIQUE acceptent donc un `meter_id` optionnel :
`gas_entry`, `water_entry`, `electricity_entry`, `ingest_electricity`,
`ingest_gas`, `ingest_water`, les suppressions, et les GET `today`,
`gas_history`, `water_history`, `electricity_history`.

Mêmes règles que `battery_id`, pour la même raison :

- **facultatif quand le compte n'a qu'un compteur** de cette énergie — le cas de
  tout le parc existant, et l'exiger obligerait chaque agent à connaître un
  identifiant de base de données ;
- **absent sans aucun compteur** : le compteur est créé au premier relevé, comme
  avant le multi-compteur. Un compte neuf n'a donc rien à faire sur `/meters`
  avant de commencer ;
- **absent avec plusieurs compteurs** : refus en 422 avec la liste des
  identifiants (`meter_id is required (several gas meters: 4, 9)`). Deviner
  écrirait dans le mauvais compteur, et la validation de bornes lirait ce saut
  d'index comme une consommation légitime ;
- **identifiant inconnu, d'autrui, ou d'une autre énergie** : 422
  `Unknown meter_id`, sans distinguer les trois cas.

#### Compteur fermé

Un compteur peut porter une **date de fermeture** (`closed_on`, saisie sur
`/meters`). À partir de ce jour, toute écriture le visant est refusée en 422
(`Meter closed on 2026-06-15 — no reading accepted from that date on`), sur les
quatre chemins d'écriture : saisie manuelle, ingestion d'agent, import de fichier
et scripts CLI. Un import s'arrête à la **première ligne** datée du jour de
fermeture ou après, annule tout et rend un message — jamais N « erreurs
d'écriture » muettes. Un import dont toutes les lignes précèdent la fermeture
passe donc normalement.

Trois précisions qui décident du comportement observable :

- la règle porte sur **`reading_at`, pas sur l'horloge**. Un relevé daté d'avant
  la fermeture reste accepté longtemps après elle — carnet recopié, historique
  du fournisseur importé plus tard ;
- la date se lit **dans le fuseau de l'utilisateur** (`user_profiles.timezone`),
  pas en UTC : un foyer en UTC−5 doit pouvoir saisir un relevé du 14 à 20 h
  locales alors qu'il est déjà le 15 à Greenwich ;
- **les lectures ne sont jamais filtrées**. Tous les relevés d'un compteur fermé
  continuent de compter dans tous les rapports : la dépense a eu lieu, la
  fermeture ne la rétracte pas.

Borne de fin **exclue** (#1), comme partout ailleurs : `closed_on = 2026-06-15`
refuse dès le 15, le 14 reste ouvert. Rouvrir un compteur se fait en vidant le
champ.

La **date de mise en service** (`opened_on`, facultative sur `/meters`) est une
borne **incluse**, lue elle aussi dans le fuseau du foyer. Elle indique aux
rapports électriques qu'aucun relevé n'était attendu avant la pose : ajouter un
compteur neuf ne rend donc plus partiels les rapports antérieurs. Un premier
relevé tardif après cette date reste une lacune. `NULL` signifie « début inconnu »
et conserve le comportement des compteurs existants ; ni `created_at` ni le
premier relevé ne servent à deviner la mise en service.

Cette date concerne la couverture des rapports électriques : elle ne filtre pas
les relevés existants et n'ajoute pas de refus à l'ingestion. Elle est conservée
dans l'export de compte avec les autres données du compteur. La fermeture, si
elle est renseignée, doit être strictement postérieure à la mise en service.

`batteries.decommissioned_on` suit désormais exactement la même règle
(`ingest_battery`, `battery_entry`, et l'import de fichier — refusé lui aussi
avant sa première ligne).

En mode batch, `meter_id` se pose **à la racine du corps**, à côté de `readings`,
jamais par lecture : un import vise un compteur, et deux compteurs mêlés dans un
même envoi seraient indétectables ligne à ligne.

Les **RAPPORTS**, eux, n'acceptent aucun `meter_id` : `monthly_delta`,
`chart_data`, `*_monthly_series`, `*_cost`, `month_cost` somment tous les
compteurs de l'énergie. C'est la contrepartie du modèle : on relève un compteur,
on facture un foyer.

Un champ `date` (`reading_at`, `valid_from`, `valid_to`) doit porter une **date
calendaire réelle** : `2026-07-31`, `2026-07-31 12:00:00`, ISO 8601 avec offset ou
`Z`, fuseau nommé, `@timestamp`. Sont refusées en 422 les dates impossibles
(`2026-02-31`, `2026-02-29` hors année bissextile), que le parseur décalerait
sinon en silence, et les valeurs sans date qui se résoudraient sur l'horloge du
serveur (`2026`, `12:00`, `now`, `tomorrow`).

**Bornes de fin exclues** (#1) : `valid_to` désigne le premier jour **non** couvert
par la grille — une grille valable sur juin 2026 s'écrit
`valid_from: "2026-06-01", valid_to: "2026-07-01"`. Deux grilles successives se
recollent sur la même date. Une plage vide (`valid_to` ≤ `valid_from`, jour
calendaire comparé) est refusée en 422 : la grille ne serait active aucun jour.
Cf. [`date-bounds.md`](date-bounds.md).

`reading_at` absent ⇒ horodatage `now`. Un index de 0 est accepté (compteur
neuf) ; seule une valeur négative est refusée. L'insertion rétroactive est
permise : le relevé est encadré par `getReadingBefore()` / `getReadingAfter()`,
et son index doit rester compris entre celui du relevé précédent et celui du
relevé suivant. Un relevé au même horodatage qu'un existant est refusé (422),
y compris en cas de course avec l'`INSERT` (contrainte `uq_utility_readings`).

`save_tariff` accepte `lines` au format plat `clé => montant`, le `component_kind`
étant déduit du catalogue (clé inconnue ⇒ `per_kwh`). Deux clés paramètrent la
formule dynamique (#228) au lieu d'être facturées : `spot_coefficient`
(multiplicateur du prix spot) et `spot_offset` (€/kWh TTC). Elles sont typées comme
telles **quel que soit `energy_type`** : sur une grille gaz ou eau elles restent
inertes, alors que le repli `per_kwh` facturerait un coefficient 1,08 comme
1,08 €/kWh. Elles apparaissent en retour dans `lines` des grilles et dans le
`tariff_rates` des réponses de coût — clés additionnelles, non cassantes.

Les **clés** de `lines` suivent le même format que le formulaire web (#265) :
`^[a-z][a-z0-9_]{0,99}$` (minuscule initiale, puis minuscules, chiffres et
underscores, 100 caractères au plus). Toute autre clé est refusée en 422
`Invalid tariff line key: <clé>`, sans rien persister — ce qui inclut un `lines`
envoyé comme **liste JSON** (`[0.1, 0.2]`), dont les clés entières `0`, `1`
étaient jusqu'ici enregistrées telles quelles. Une clé hors format n'est reconnue
par aucun `component_kind` du catalogue : elle retombait sur `per_kwh` (`"Energy
T1"` facturé comme une taxe €/kWh au lieu de `energy_t1`) et rendait ensuite la
grille non réenregistrable depuis le formulaire web, qui refuse ces clés. La clé
est validée **avant** le montant : elle est refusée même si la ligne porte un
montant vide. Elle n'est ni trimée ni mise en minuscules au passage —
contrairement à la saisie du formulaire, une clé d'intégration mal formée est
signalée, pas rattrapée : `"Energy_T1"` et `"energy_t1\n"` sont refusés.

Les montants de `lines` suivent la même règle que le formulaire web (#262) : un
montant `null`, vide ou blanc vaut **ligne non renseignée** et est sauté sans
erreur ; un montant renseigné mais non numérique (`"0,08"`, `"0.08 €"`, typo) est
refusé en 422 `Invalid amount for tariff line: <clé>`, sans rien persister. Il
était auparavant sauté en silence : la grille partait amputée de cette ligne, en
200, et faussait les coûts sans le moindre signal. Une fois les lignes blanches
écartées, un `lines` sans aucune ligne exploitable est refusé en 422
`At least one valid tariff line is required`.

Contrairement à la saisie web, l'API ne rejette pas un coefficient hors bornes
(`]0 ; 5]`) : il est neutralisé à 1,0 au calcul (`SpotFormulaResolver`) et signalé
par `dynamic.formula.coefficient_rejected` dans les réponses de coût.

`pricing_mode` (#245) porte le mode du contrat de la grille : `fixed` (défaut,
comportement des intégrations existantes), `dynamic_hourly`, `dynamic_quarter` ou `indexed_monthly`.
Non validé côté API, comme le reste : une valeur hors énum retombe sur `fixed`, et
le champ est forcé à `fixed` hors électricité. Il apparaît en retour dans `tariffs`.

### Champs de mode dans les réponses de coût (#245)

`cost_estimate` et `month_cost` exposent, à la racine comme dans `dynamic` :

| Champ | Sens |
|-------|------|
| `pricing_mode` | Mode de la sous-période dynamique dominante, `fixed` si aucune. |
| `pricing_modes` | `[{from, to, days, mode}]` — mode **effectivement appliqué** à chaque sous-période. |
| `is_mixed` | La période mêle-t-elle plusieurs modes (bascule de contrat) ? |
| `dynamic_days` | Nombre de jours réellement facturés au prix de marché. |
| `dynamic_unavailable_reason` | Motif du repli sur le tarif fournisseur quand le calcul indexé est indisponible. |
| `dynamic_unavailable_reason_key` | Clé d’avertissement quand les cotations ou les relevés appariés T1/T2 sont insuffisants pour le calcul mensuel. Le coût affiché est provisoire. |
| `dynamic.is_simulation` | `true` pour une simulation de tarif fixe ou dès qu’une grille mensuelle est simulée au prix du créneau, même si les prix sont indisponibles. |

Pour ces deux actions et le dashboard, `dynamic` utilise
`estimateCurrentMonthElectricityComparison()` ou
`estimateMonthElectricityComparison(year, month)`. Une grille `indexed_monthly`
y est projetée en `dynamic_quarter`, sans modifier ses paramètres tarifaires.
Les grilles dynamiques gardent leur mode ; les grilles fixes sont simulées à
l'heure. Les anciens appels `estimate*ElectricityDynamic()` restent réservés au
calcul indexé respectant le mode mensuel, notamment pour le rapprochement facture.

| Métadonnée d’indexation | Sens |
|---|---|
| `resolution` | Résolution appliquée : `monthly`, `quarter` ou `hourly`. |
| `resolution_requested` | Résolution demandée avant repli. Le comparatif mensuel demande `quarter`. |
| `resolution_fallback` | `readings_not_quarter`, `no_quarter_prices` ou `null`. Les seuils existants de 80 % des kWh s’appliquent. |
| `load_weighting` | En mensuel : `standard_profile` (prioritaire), puis `actual_load` ou `baseload` (estimations). En multi-mois, le repli le plus éloigné du RLP reste exposé. `null` hors mensuel. |
| `monthly_partial` | Au moins un mois est provisoire. `false` hors mensuel. |
| `monthly_prices` | Liste par mois : `month`, `price_htva`, `weighting`, `profile_code`, `price_source`, `resolution_min`, `weight_coverage_pct`, `price_coverage_pct`, `partial`. Vide hors mensuel. |

Les métadonnées à la racine décrivent le coût contractuel ; celles de `dynamic`
décrivent le comparatif, jamais la pondération RLP du coût variable. Si le dynamique
est désactivé côté serveur, `dynamic` est omis. Sans prix utilisables, le coût
contractuel conserve son repli fournisseur et le comparatif est indisponible.

Clés additionnelles, non cassantes. Les sous-périodes sont rendues dans l'ordre
chronologique, et `dynamic_days` vaut toujours 0 quand `dynamic_prices.enabled` est
faux côté serveur.

---

## Couverture de tests (Phase 0)

La logique métier derrière les actions de coût est couverte par
`tests/Unit/Service/CostCalculationServiceTest.php` (via fakes des repositories)
et `tests/Unit/Service/TariffCalculatorServiceTest.php` (calculs purs).
Les tests **HTTP de bout en bout** de `api.php` (serveur + base) sont **reportés
en Phase 3**, après extraction des contrôleurs.
