# Prix dynamiques ENTSO-E — configuration et cron quart-horaire

Guide pas-à-pas pour mettre en service la récupération automatique des prix
day-ahead du marché spot via **ENTSO-E Transparency Platform**, y compris les
valeurs **quart-horaires (15 min)**, et leur stockage en base.

À la fin de ce guide, un cron alimente chaque jour la table `dynamic_prices` avec
96 points par jour et par zone de marché, et le dashboard peut facturer au
quart-horaire.

---

## 1. Comment fonctionne la chaîne

```
cron_dynamic_prices.php     → orchestration : zones, fenêtre, boucle
  EntsoePriceClient         → appel HTTP de l'API ENTSO-E (documentType A44)
  EntsoePriceParser         → parsing XML, €/MWh → €/kWh, détection résolution
  DynamicPriceRepository    → upsert idempotent dans `dynamic_prices`
```

Le client sélectionne les prix day-ahead (`contract_MarketAgreement.type=A01`).
Le parseur écarte les séries d'un autre type de contrat avant l'écriture.

| Rôle | Fichier |
| --- | --- |
| Script CLI | [`app/scripts/cron_dynamic_prices.php`](../scripts/cron_dynamic_prices.php) |
| Client HTTP | [`app/src/Service/EntsoePriceClient.php`](../src/Service/EntsoePriceClient.php) |
| Parseur XML | [`app/src/Service/EntsoePriceParser.php`](../src/Service/EntsoePriceParser.php) |
| Persistance | [`app/src/Repository/DynamicPriceRepository.php`](../src/Repository/DynamicPriceRepository.php) |

> **Point essentiel — il n'y a rien à configurer pour obtenir du 15 min.**
> Le client demande le document `A44` **sans paramètre de résolution**. C'est
> ENTSO-E qui publie en `PT15M` sur les zones passées au MTU 15 minutes (la
> Belgique, notamment), et le parseur qui détecte la résolution reçue :
> `PT15M → 15`, `PT30M → 30`, `PT60M`/`PT1H → 60`. La valeur atterrit dans la
> colonne `resolution_min`. Aucune option de config, aucun argument CLI ne
> pilote ce choix.

Le seul réglage « 15 min » côté application est le **mode de tarification de la
grille tarifaire** (`tariff_grids.pricing_mode = dynamic_quarter`), qui décide si
le calcul de coût *utilise* ces points quart-horaires — voir l'étape 6.

---

## 2. Obtenir un token ENTSO-E

Le token est **gratuit** mais n'est pas délivré automatiquement.

1. Créer un compte sur <https://transparency.entsoe.eu/> (*Login → Register*).
2. Envoyer un e-mail à **transparency@entsoe.eu** :
   - objet : `Restful API access`
   - corps : indiquer l'adresse e-mail **exacte** du compte créé à l'étape 1.
3. Attendre la confirmation (généralement 1 à 3 jours ouvrés).
4. Une fois l'accès activé : se connecter, puis
   *My Account Settings* → **Web API Security Token** → *Generate a new token*.
5. Copier le token (chaîne de type UUID).

> Sans cette activation manuelle, l'API répond `HTTP 401` même avec un compte
> valide. C'est le cas de figure le plus fréquent lors d'une première mise en
> service.

---

## 3. Configurer `app/config/config.php`

Le fichier `app/config/config.php` est **hors dépôt** (`.gitignore`) et préservé
par le script de déploiement. S'il n'existe pas encore, le créer à partir de
[`app/config/config.example.php`](../config/config.example.php).

Renseigner la section `dynamic_prices` :

```php
'dynamic_prices' => [
    'enabled'        => true,                            // ← premier interrupteur (false par défaut)
    'provider'       => 'entsoe',
    'api_url'        => 'https://web-api.tp.entsoe.eu/api',
    'security_token' => 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx', // token de l'étape 2
    'bidding_zone'   => '10YBE----------2',              // zone par défaut du site
    'timeout'        => 30,                              // secondes
],
```

Zones de marché (codes EIC) les plus courantes :

| Pays / zone | Code EIC |
| --- | --- |
| Belgique | `10YBE----------2` |
| France | `10YFR-RTE------C` |
| Pays-Bas | `10YNL----------L` |
| Allemagne – Luxembourg | `10Y1001A1001A82H` |

> **La zone n'est pas globale au site — elle dépend de l'utilisateur.**
> `dynamic_prices.bidding_zone` n'est que le **défaut**, appliqué aux profils qui
> n'en déclarent pas. Chaque utilisateur peut choisir la sienne sur son profil
> (étape 6) : un utilisateur français saisit `10YFR-RTE------C` et le cron
> récupérera les prix français **en plus** des belges, dans la même exécution.
> Il n'y a donc rien à changer ici pour desservir plusieurs pays ; il suffit que
> les profils soient renseignés. Seuls le **token** et l'`api_url` sont réellement
> globaux au site.
>
> À l'inverse, une zone déclarée sur un profil mais que le cron ne récupère pas
> (parce qu'il n'a pas tourné depuis) laisse cet utilisateur sans prix : ajouter
> un profil dans un nouveau pays justifie une exécution manuelle du cron
> (étape 7) pour ne pas attendre la passe du lendemain.

Vérifier la config :

```bash
php app/scripts/config_check.php
```

Codes de sortie : `0` = OK, `1` = au moins une erreur, `2` = au moins un
avertissement (avec `--strict`). Un `security_token` resté à `change_me` est
signalé comme sentinelle non remplacée.

---

## 4. Préparer la base de données

```bash
# Tables (CREATE TABLE IF NOT EXISTS — sans effet si déjà présentes)
mariadb -u <user> -p <base> < app/sql/schema.sql

# Migrations versionnées (voir d'abord ce qui serait appliqué)
php app/scripts/migrate.php --dry-run
php app/scripts/migrate.php
```

Table cible, [`app/sql/schema.sql`](../sql/schema.sql) :

```sql
CREATE TABLE IF NOT EXISTS dynamic_prices (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    energy_type    ENUM('electricity') NOT NULL DEFAULT 'electricity',
    bidding_zone   VARCHAR(32) NOT NULL DEFAULT '10YBE----------2',
    period_start   DATETIME NOT NULL COMMENT 'Début intervalle (UTC)',
    period_end     DATETIME NOT NULL,
    resolution_min SMALLINT UNSIGNED NOT NULL COMMENT '15 ou 60',
    price_eur_kwh  DECIMAL(12,7) NOT NULL COMMENT 'Prix spot day-ahead €/kWh (HTVA, hors marge)',
    source         VARCHAR(50) NOT NULL DEFAULT 'entsoe',
    fetched_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_dynamic_prices (energy_type, bidding_zone, resolution_min, period_start),
    INDEX idx_dynamic_prices_period (period_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

Trois points à retenir :

- La clé unique inclut **`bidding_zone`** : les prix belges, français, néerlandais…
  cohabitent dans la même table et sont lus par zone. Rien à cloisonner
  manuellement pour un site multi-pays.
- La clé unique inclut **`resolution_min`** (migration
  `2026-07-11_pricing_mode_and_native_hourly.sql`). Les séries horaires et
  quart-horaires coexistent donc sans s'écraser, et l'insertion est **idempotente**
  (`INSERT … ON DUPLICATE KEY UPDATE`) : relancer le cron ne crée pas de doublon.
- `period_start` / `period_end` sont stockés en **UTC**. L'affichage est reconverti
  vers le fuseau du profil (`user_profiles.timezone`). Ne pas comparer ces colonnes
  à une heure locale dans vos requêtes de contrôle.

---

## 5. Fuseaux horaires : ce qui est converti, et où

Tout est stocké en **UTC**, et les conversions nécessaires sont déjà faites par le
code. **Il n'y a aucun réglage de fuseau à ajouter pour ENTSO-E.** Cette section
explique pourquoi, parce que le sujet est une source d'erreurs classique.

| Étape | Fuseau | Qui s'en charge |
| --- | --- | --- |
| Fenêtre demandée par le cron sans argument | journées de marché en `Europe/Brussels` (CET/CEST), bornes **converties en UTC** pour la requête | `cron_dynamic_prices.php` et `EntsoePriceClient` |
| Fenêtre d'un rattrapage (`--from`, `--to`) | minuits **UTC** | `DynamicPriceBackfill` |
| Horodatages du XML reçu | **déjà en UTC**, suffixés `Z` (ex. `2026-07-27T22:00Z`) | ENTSO-E |
| Instants écrits en base | **UTC** | `EntsoePriceParser` : `->setTimezone(new DateTimeZone('UTC'))` |
| Heures affichées à l'écran | fuseau de l'utilisateur | `user_profiles.timezone` |

### Le réglage CET/CEST de votre compte ENTSO-E n'a aucun effet ici

Le fuseau choisi dans *My Account Settings* sur transparency.entsoe.eu ne
s'applique qu'à l'**interface web** et aux exports CSV téléchargés depuis le site.
L'**API REST**, elle, renvoie toujours des horodatages UTC explicitement suffixés
`Z` dans le XML — quel que soit le réglage du compte. Rien n'est donc à
convertir manuellement, et laisser son compte en CET/CEST est sans conséquence
sur les données enregistrées.

Deux conséquences pratiques :

- `new DateTimeImmutable('2026-07-27T22:00Z')` construit l'instant à partir du
  suffixe `Z`, **pas** du fuseau PHP courant : le résultat est identique que PHP
  tourne en `UTC`, `Europe/Brussels` ou `America/New_York`.
- En été (CEST, UTC+2), une journée belge du 28/07 00:00 → 29/07 00:00 correspond
  en base à `2026-07-27 22:00` → `2026-07-28 22:00`. Ce décalage apparent de deux
  heures dans les requêtes SQL est donc **normal** : c'est bien la même journée.

### Fuseau du serveur

- **`config.timezone`** doit valoir `'UTC'` sur tous les environnements (voir
  [`config.example.php`](../config/config.example.php)) : c'est le fuseau appliqué
  par `bootstrap.php` via `date_default_timezone_set()`.
- L'heure de déclenchement suit le fuseau du **cron système** sur une
  installation classique, ou `EC_SCHEDULER_TZ` dans le conteneur Unraid.
  Voir l'étape 9 pour les horaires de planification.

---

## 6. Régler la grille tarifaire et le profil

Deux réglages, à deux endroits **différents depuis #245** :

**Page /tariffs — sur la grille électricité concernée :**

- **Tarif de cette grille** → *Tarif dynamique — quart-horaire (15 min)*
  (`tariff_grids.pricing_mode = dynamic_quarter`). Les autres valeurs sont `fixed`,
  `dynamic_hourly` et `indexed_monthly`.

> **Contrat à prix VARIABLE : choisir `indexed_monthly`, pas un mode dynamique.**
>
> Un contrat belge à prix variable est facturé `X × Belpex_RLP_M + Y`, avec **un
> seul prix unitaire pour tout le mois** — `Belpex_RLP_M` étant la moyenne des
> cotations day-ahead du mois **pondérée par un profil de consommation** (profil
> RLP de Synergrid), et non la moyenne arithmétique. C'est ce que couvre
> `indexed_monthly` (#93) ; `dynamic_hourly` et `dynamic_quarter`, eux, facturent
> chaque créneau à son propre prix. Le préfixe marque la famille : `dynamic_*` =
> prix du créneau, `indexed_*` = moyenne de marché plate sur la période.
>
> `X` et `Y` se saisissent **à la main**, depuis votre fiche tarifaire, dans les
> lignes `spot_coefficient` et `spot_offset` de la grille — exactement comme en
> dynamique. Attention à l'unité : les fiches belges expriment le plus souvent `Y`
> en **€/MWh** (`+ 1,5 €/MWh`) alors que `spot_offset` est en **€/kWh TTC**, soit
> un facteur 1000.
>
> La pondération suit une cascade, annoncée auprès du coût variable au dashboard :
> **profil du contrat (RLP)** en priorité ; sans profil exploitable, **courbe réelle**
> si au moins 80 % de la consommation est mesurée à une cadence compatible avec
> les cotations retenues (15 ou 60 min) ; sinon **moyenne simple**. Ces deux replis
> sont explicitement estimés. Des relevés horaires conviennent aux prix horaires,
> mais pas aux prix 15 min ; les relevés journaliers restent estimés. Les règles
> de couverture des cotations restent inchangées (80 % du calendrier du mois).
> Chaque mois expose sa pondération et son éventuel caractère provisoire.
> Un mois non clos est signalé comme provisoire, `Belpex_RLP_M` n'étant publié
> qu'en fin de mois.
>
> Le comparatif « et si j'étais en dynamique ? » d'un contrat mensuel est une
> **simulation distincte** : il valorise la consommation à 15 minutes si au moins
> 80 % des kWh sont mesurés à ce pas et couverts par des prix 15 minutes. Sinon il
> revient à l'heure, avec le motif affiché (mesures ou prix insuffisants).
> Coefficient, marge, TVA, distribution, taxes et injection restent ceux de chaque
> grille active ; il ne sélectionne pas une autre offre fournisseur. Une égalité
> des montants reste possible, notamment en repli sur la courbe réelle.
> Les contrats dynamiques gardent leur résolution et la simulation d'un tarif fixe
> reste horaire. Le rapprochement de facture conserve le mode du contrat.
>
> Pour **reproduire la facture**, c'est le profil standard qu'il faut : le
> fournisseur pondère avec le RLP, pas avec votre courbe. Le champ **Profil de
> pondération** n'apparaît sur `/tariffs` qu'une fois un profil importé (§6 bis),
> et il appartient à la grille, donc à la période de validité du contrat.
>
> Pousser ses index au pas de 15 min est donc utile même sans tarif dynamique, et
> c'est désormais toujours autorisé (#93).

Pour vérifier les calculs du comparatif sans base de données :
`vendor/bin/phpunit tests/Unit/Service/BelpexDynamicComparisonTest.php`.
Le rendu électricité et ses messages dans les quatre langues sont couverts par
`node --test tests/JavaScript/dashboard-monthly-comparison.test.cjs`
(Node.js 18+ et PHP CLI, sans dépendance npm).

Le mode appartient à la grille, donc au contrat, et vaut pour **sa seule période
de validité**. Pour dater une bascule fixe → dynamique, on ne modifie pas la
grille en cours : on en crée une nouvelle démarrant à la date de bascule. Les mois
antérieurs restent alors calculés au tarif qui était réellement le vôtre, et un
mois à cheval est facturé en deux moitiés — le tarif fournisseur avant, le prix de
marché après.

**Page /account :**

- **Zone de marché ENTSO-E** → le code EIC **du pays de l'utilisateur** (tableau de
  l'étape 3). Un utilisateur en France saisit `10YFR-RTE------C`, un utilisateur
  en Belgique `10YBE----------2`. Laisser vide revient à utiliser la zone par
  défaut du site.

La zone reste au profil : elle est géographique, pas contractuelle. C'est ce champ,
et non la config, qui détermine les prix appliqués à un utilisateur donné. Cascade
de repli : profil → `config.dynamic_prices.bidding_zone` →
`DynamicPriceRepository::DEFAULT_ZONE` (`10YBE----------2`).

Côté récupération, le cron lit `SELECT DISTINCT bidding_zone FROM user_profiles`
et fusionne le résultat avec la zone de la config : **une seule exécution couvre
tous les utilisateurs**, quel que soit leur pays. Un site avec des profils belges
et français interroge donc ENTSO-E deux fois par passe et remplit les deux séries
de prix — sans configuration supplémentaire.

> Le prix ENTSO-E est un **index brut** : aucun fournisseur ne le facture tel
> quel. La formule contractuelle (`spot × coefficient × (1 + TVA) + offset`) se
> saisit dans la grille tarifaire sous **/tariffs**, via les lignes
> `spot_coefficient` et `spot_offset`. Voir
> [`architecture.md`](architecture.md).

---

## 6 bis. Importer un profil de charge (RLP)

Nécessaire seulement pour le tarif `indexed_monthly`, et seulement si vous voulez
**reproduire la facture** de votre fournisseur plutôt que calculer votre coût réel.

Synergrid ne publie **aucune API** : les profils sont des fichiers diffusés par les
GRD ([page de téléchargement](https://www.synergrid.be/fr/centre-de-documentation/statistiques-et-donnees/profils-slp-spp-rlp)).
Convertissez la feuille en CSV à deux colonnes — le délimiteur, le BOM et la
virgule décimale sont détectés automatiquement, comme pour l'import de relevés :

```csv
timestamp;fraction
2026-01-01 00:00;0.000021
2026-01-01 00:15;0.000020
```

Deux voies d'import, même lecture du fichier :

- **Page `/admin/load-profiles`** (comptes admin, lien depuis *Administration*) :
  formulaire d'envoi avec case *Simulation* cochée par défaut, et tableau des mois
  exigés par les grilles indexées — complets, partiels ou manquants. C'est la page
  vers laquelle pointe la notification Unraid (§ 6 ter).
- **Script CLI**, pour un import en lot ou scripté :

```bash
# Validation seule : aucune écriture, résumé affiché
php app/scripts/import_load_profile.php --file=rlp0n-2026.csv

# Import effectif
php app/scripts/import_load_profile.php --file=rlp0n-2026.csv --execute
```

| Option | Défaut | Rôle |
| --- | --- | --- |
| `--file` | *(requis)* | CSV à importer |
| `--code` | `RLP0N` | Code du profil, tel qu'il sera proposé sur `/tariffs` |
| `--country` | `BE` | Pays (ISO 3166-1 alpha-2) |
| `--resolution` | `15` | Pas des points : `15` ou `60` uniquement |
| `--timezone` | `Europe/Brussels` | Fuseau des horodatages **nus** ; converti en UTC |
| `--ts-col` / `--value-col` | `timestamp` / `fraction` | Noms de colonnes |
| `--source` | `synergrid` | Provenance notée en base |
| `--execute` | *(absent)* | Sans ce drapeau, rien n'est écrit |

Points à connaître :

- **L'échelle des valeurs est indifférente.** Le calcul fait une moyenne pondérée,
  qui divise par la somme des poids : fractions normalisées à 1, pourcentages ou kWh
  bruts donnent le même prix. Rien n'est renormalisé à l'import.
- **Les lignes d'un même créneau se somment.** C'est ce qui permet d'importer un
  fichier quart-horaire en `--resolution=60` : les quatre quarts forment le poids de
  l'heure. Le script annonce le nombre d'agrégations.
- **Réimporter le même fichier corrige les valeurs**, il ne les duplique pas (clé
  unique `code + pays + résolution + instant`).
- **Le pas de 15 min est préférable** : il s'agrège vers l'heure si les cotations
  retenues sont horaires, alors que l'inverse est impossible. Le calcul demande 15
  min d'abord, puis se rabat sur 60.
- **Un horodatage portant un offset** (`2026-01-01T00:00:00+01:00`) est respecté tel
  quel. À l'heure répétée du retour à l'heure d'hiver, un horodatage local nu est
  ambigu et PHP retient la première occurrence — fournir l'offset lève le doute.

> **Le RLP est un profil MESURÉ**, et c'est ce qui le distingue du SLP, synthétique
> et défini à l'avance. Les coefficients d'un mois ne sont donc connus qu'**après**
> ce mois — raison pour laquelle `Belpex_RLP_M` n'est publié qu'une fois le mois
> clos. La table se remplit au fil de l'eau, comme `dynamic_prices` ; charger
> « l'année à venir » est impossible par construction.

> **Ne pas confondre** avec le fichier de **poids mensuels** du RLP (12 pourcentages
> par an et par GRD). Ceux-là répartissent une consommation *annuelle* entre les
> mois ; ils ne pondèrent pas des cotations intra-mensuelles, et les importer ici
> donnerait un prix faux et silencieusement plausible.

---

## 6 ter. Rappel mensuel : vérification et notification Unraid

Un mois de profil oublié ne se voit nulle part : le calcul retombe **sans bruit**
sur la moyenne simple des cotations, et `/reconciliation` écarte le mois. Le script
`app/scripts/cron_load_profile_check.php` le détecte ; il n'importe rien.

```bash
php app/scripts/cron_load_profile_check.php                  # code 0 = à jour, 2 = mois manquant, 1 = erreur
php app/scripts/cron_load_profile_check.php --grace-days=10  # attendre 10 jours après la clôture
```

Il ne vérifie que les profils que des grilles **`indexed_monthly`** désignent, sur
leur période de validité. Un mois est exigé **5 jours** après sa clôture
(`--grace-days`, Synergrid publiant après coup sans calendrier fixe) et compte comme
complet à partir de **80 %** de ses créneaux. Seuls les **12** derniers mois
exigibles sont examinés (`--lookback`). Sortie, une ligne par mois :

```
[OK] RLP0N BE 2026-08 100.0
[MISSING] RLP0N BE 2026-09 0.0
[UPLOAD_URL] https://energie.example.tld/admin/load-profiles
[DOWNLOAD_URL] https://www.synergrid.be/fr/centre-de-documentation/...
```

`[UPLOAD_URL]` n'apparaît que si `seo.base_url` est configurée : en CLI, il n'y a
pas de requête HTTP dont déduire l'adresse publique.

### Notification Unraid

Dans le conteneur PRD, le scheduler vérifie les profils tous les jours à 9 h
dans le fuseau `EC_SCHEDULER_TZ`. Il conserve les cinq jours de grâce et douze mois
de recherche. Les mois déjà signalés restent dédupliqués, y compris après
recréation du conteneur ; un mois complet puis à nouveau manquant sera signalé.

Le relais hôte `deploy/notify-unraid.sh` tourne toutes les minutes via User Scripts.
Il délivre les alertes persistantes avec un lien vers `/admin/load-profiles`
(affichage détaillé Unraid), puis accuse réception. Un échec d’envoi garde
l’alerte en attente. Ce relais n’exécute aucune vérification métier.

Installation, reprise de l’ancien état, journaux et fuseau :
[guide Unraid PRD](unraid-containers.md#3-crons-notifications-et-démarrage-de-larray).
Ne pas conserver l’ancienne planification User Scripts des profils.

## 7. Première exécution manuelle

Sur l'hôte (installation classique) :

```bash
php /var/www/energy-cost-management/app/scripts/cron_dynamic_prices.php
```

Dans le conteneur PRD autonome :

```bash
docker exec -w /app energy-cost-prd php app/scripts/cron_dynamic_prices.php
```

Sortie attendue — **une ligne par zone rencontrée**, ici un site avec des profils
belges et français :

```
[OK] 10YBE----------2 : 192 prix enregistrés (2026-07-27 → 2026-07-29).
[OK] 10YFR-RTE------C : 192 prix enregistrés (2026-07-27 → 2026-07-29).
```

Sans argument, le script traite toutes les zones (config + profils) de
**aujourd'hui 00:00 inclus à après-demain 00:00 exclu**, dans le fuseau du marché
`Europe/Brussels` (CET/CEST). La fenêtre couvre les deux journées de livraison
et ses bornes sont converties en UTC pour la requête.

Préfixes de sortie et codes de retour :

| Sortie | Signification | Code |
| --- | --- | --- |
| `[OK] <zone> : N prix enregistrés (…)` | succès | `0` |
| `[SKIP] Tarif dynamique désactivé…` | `enabled` est à `false` | `0` |
| `[WARN] <zone> : aucun prix retourné…` | requête acceptée, aucune donnée | `0` |
| `[SKIP] Import des prix interrompu…` | pause constatée au démarrage ou pendant l'import | `75` |
| `[WARN] <zone> : … la fenêtre est déjà intégralement couverte en base.` | échec transitoire après les reprises, prix complets en base | `75` |
| `[ERROR] Token ENTSO-E manquant…` | token vide ou `change_me` | `1` |
| `[ERROR] Provider non supporté: …` | `provider` ≠ `entsoe` | `1` |
| `[ERROR] <zone> : <message>` | échec de l'import ou de la vérification de couverture sur une zone | `1` |

En fin de parcours, le code `1` est prioritaire si **au moins une** zone est en
erreur. Le code `75` signale un repli sur les prix en base lorsque toutes les zones
se terminent avec un succès ou un avertissement.

### Rattraper une période passée

Vérifier d'abord la couverture de la zone du contrat en utilisant la requête
ci-dessous. Si des cotations manquent, lancer l'import avec les trois options
`--from`, `--to` et `--zone`. Les dates désignent des minuits UTC, début inclus
et fin exclue. Utiliser le code EIC d'une zone configurée sur l'instance.

Exemple pour novembre 2026 et la zone belge sur Unraid.

```bash
docker exec -w /app energy-cost-prd php app/scripts/run_scheduled_task.php dynamic-prices \
  --from=2026-11-01 --to=2026-12-01 --zone=10YBE----------2
```

Sur une installation classique, passer les mêmes options directement à
`php app/scripts/cron_dynamic_prices.php`. L'import peut être relancé sans
doublons et met à jour les cotations déjà présentes dans cette fenêtre. Un
rattrapage sans cotations dans la fenêtre ou en échec renvoie le code `1`.
Le code `75` signale un rattrapage suspendu. Sur Unraid, le rattrapage partage le
verrou et le journal privé de la tâche `dynamic-prices`. Le code `75` indique
aussi que le verrou est déjà occupé. La ligne « backfill » du journal donne le
résultat de la commande.

---

## 8. Vérifier en base

**Couverture à comparer avant et après le rattrapage** pour novembre 2026 en
Belgique. Adapter les bornes et la zone au contrat.

```sql
SELECT resolution_min, COUNT(*) AS points,
       MIN(period_start) AS debut_utc, MAX(period_end) AS fin_utc
FROM dynamic_prices
WHERE energy_type = 'electricity'
  AND bidding_zone = '10YBE----------2'
  AND period_start >= '2026-11-01 00:00:00'
  AND period_start <  '2026-12-01 00:00:00'
GROUP BY resolution_min;
```

Une série complète au quart d'heure compte 2 880 points pour ces 30 jours UTC.
Recharger le mois sur le tableau de bord et vérifier que la ligne d'énergie
variable et la pondération du contrat s'affichent.

**Inventaire de la journée UTC en cours** — le filtre de date est indispensable :
sans lui, `COUNT(*)` totalise tout l'historique et grossit à chaque jour écoulé,
ce qui n'a rien d'anormal.

```sql
SELECT bidding_zone,
       resolution_min,
       COUNT(*)          AS points,
       MIN(period_start) AS debut_utc,
       MAX(period_end)   AS fin_utc
FROM dynamic_prices
WHERE period_start >= UTC_DATE()
  AND period_start <  UTC_DATE() + INTERVAL 1 DAY
GROUP BY bidding_zone, resolution_min;
```

Chaque zone en MTU 15 min doit afficher une ligne `resolution_min = 15` avec
exactement **96 points** (24 h × 4). Une ligne `resolution_min = 60` peut
subsister : ce sont des données antérieures à la bascule MTU15, elles ne gênent
pas.

**Fraîcheur par zone.** Les prix du lendemain doivent être disponibles à
**18 h 45** dans le fuseau `EC_SCHEDULER_TZ`, après le rattrapage de 18 h 30.
Le contrôle Unraid s’exécute à la minute 45 de chaque heure. Avant l’échéance,
il contrôle la journée en cours. À partir de l’échéance, il contrôle celle du
lendemain. Les bornes de livraison suivent le calendrier du marché CET/CEST,
y compris lorsque le scheduler tourne en UTC. Le journal donne le nombre de
secondes manquantes pour chaque zone, y compris lorsque des prix plus récents
sont déjà présents après un trou.
[Fuseau des réponses ENTSO-E](https://transparencyplatform.zendesk.com/hc/en-us/articles/12786431986964-Response-Time-Zone)
· [Exercice Unraid](unraid-containers.md#exercice-de-fraîcheur-des-prix).

---

## 9. Planifier le cron

Les prix day-ahead sont publiés autour de **13h heure de marché** (CET l'hiver,
CEST l'été). La planification retenue est **13:30 + une passe de rattrapage à
18:30** : l'insertion étant idempotente, la seconde exécution ne coûte qu'un appel
API et rattrape les publications en retard.

Sur une installation classique, le **fuseau du serveur** détermine les heures
de déclenchement dans la crontab. Les fenêtres de prix suivent les journées de
marché décrites à l'étape 5.

| Fuseau du serveur | Expression cron | Correspond à |
| --- | --- | --- |
| `Europe/Brussels` (ou autre fuseau CET/CEST) | `30 13,18 * * *` | 13:30 et 18:30 heure de marché, toute l'année |
| `UTC` | `30 12,17 * * *` | 13:30/18:30 en hiver, 14:30/19:30 en été — après publication dans les deux cas |

### Crontab classique

```cron
# Prix dynamiques day-ahead ENTSO-E — passe principale + rattrapage
# (serveur en CET/CEST ; en UTC, préférer « 30 12,17 * * * »)
30 13,18 * * * /usr/bin/php /path/app/scripts/cron_dynamic_prices.php >> /var/log/energy-dynamic.log 2>&1
```

### Unraid : scheduler dans le conteneur PRD

Les deux passages sont internes, à **13 h 30 et 18 h 30**, selon le fuseau IANA
`EC_SCHEDULER_TZ` relevé lors de la migration. Le backend reste UTC. Les créneaux
manqués ne sont pas rejoués et les verrous empêchent le chevauchement d’une même
tâche ; un contrôle de profils lent ne bloque pas les prix.

Les anciens User Scripts métier doivent être désactivés. Pour un passage manuel :

```bash
docker exec energy-cost-prd php app/scripts/run_scheduled_task.php dynamic-prices
docker exec energy-cost-prd php app/scripts/run_scheduled_task.php load-profiles
tail -f /mnt/user/www/energy-cost/data/logs/dynamic-prices.log
```

La commande renvoie `0` en cas de succès et `1` en cas d'erreur gérée.
`load-profiles` renvoie `2` pour des profils manquants. Le code `75` indique
une tâche déjà active ou suspendue, ou un repli de l'import de prix sur une
couverture complète en base (étape 7).
Le relais de notifications reste sur l’hôte. Voir le [guide Unraid](unraid-containers.md).
Les crontabs classiques ci-dessus concernent uniquement les hébergements sans
scheduler interne.

## 10. Dépannage

En cas d’erreur temporaire d’ENTSO-E (par exemple une réponse tronquée, un HTTP
599 ou un HTTP 400 avec `connect timeout error occurred`), l’import retente la
même requête après 5 puis 15 secondes, avec le `timeout` configuré pour chaque
appel. Le journal privé indique les nouvelles tentatives avec `[RETRY]`.
Après épuisement des tentatives sur une erreur temporaire, la tâche planifiée
consigne un avertissement si les prix en base couvrent déjà intégralement
aujourd’hui et demain, en heure de marché (CET/CEST), pour la zone concernée.
Si toutes les zones se terminent avec un succès ou un avertissement, ce repli
renvoie le code `75` et conserve l’état des alertes pour cette exécution.
Une lacune ou une vérification de couverture indisponible après une erreur
temporaire, ou une erreur non temporaire, laisse la tâche en échec et peut
déclencher la notification Unraid. Le rattrapage manuel applique les mêmes
tentatives et renvoie son code de sortie à l’opérateur.
Une pause du scheduler arrête l’import avant la prochaine requête et conserve
l’état des alertes.

| Symptôme | Cause probable | Action |
| --- | --- | --- |
| `[SKIP] Tarif dynamique désactivé` | `dynamic_prices.enabled` encore à `false` | Étape 3 |
| `[ERROR] Token ENTSO-E manquant` | token vide ou resté à `change_me` | Étape 3 |
| `Erreur API ENTSO-E (HTTP 401)` | token généré mais accès API non activé | Étape 2 (e-mail à transparency@entsoe.eu) |
| `Erreur API ENTSO-E (HTTP 400)` | fenêtre ou paramètres refusés | Vérifier l'horloge du serveur et le code EIC |
| Message issu d'un `Acknowledgement_MarketDocument` | zone EIC inexistante, ou aucune publication sur la fenêtre | Corriger `bidding_zone` ; retenter après 13h |
| `[WARN] aucun prix retourné` | zone sans marché day-ahead, ou publication non encore faite | Laisser la passe de 18:30 rattraper |
| Erreur cURL / timeout | `curl` absent du conteneur, ou sortie réseau bloquée | Installer l'extension PHP `curl` ; augmenter `timeout` |
| Le dashboard affiche du horaire alors que la base contient bien du `resolution_min = 15` | seuils de couverture non atteints | Voir ci-dessous |
| Prix dynamique indisponible ou total mensuel provisoire faute de cotations | prix absents ou insuffisants sur la période affichée | Vérifier la couverture (étape 8) puis rattraper la période (étape 7) |
| Les `period_start` en base semblent décalés de 1 à 2 h par rapport à l'heure belge | comportement normal : stockage en UTC | Étape 5 — rien à corriger |
| Une zone de profil n'a aucun prix alors que les autres en ont | zone ajoutée après la dernière passe du cron, ou code EIC invalide | Relancer le cron (étape 7) ; vérifier le code EIC |

### Repli automatique vers l'horaire

[`CostCalculationService`](../src/Service/CostCalculationService.php) n'applique le
calcul quart-horaire natif que si **deux seuils de 80 %** sont satisfaits sur la
période :

- `QUARTER_READINGS_MIN_PCT` — au moins 80 % de la consommation est portée par des
  créneaux **mesurés au pas 15 min** ;
- `PRICE_COVERAGE_MIN_PCT` — au moins 80 % de la consommation est portée par des
  créneaux **disposant d'un prix** 15 min.

> Ces pourcentages sont **pondérés par les kWh consommés**, pas par le nombre de
> créneaux : ce sont les kilowattheures qui sont facturés, pas les cases du
> calendrier. Un trou de prix sur une nuit creuse pèse donc beaucoup moins qu'un
> trou en pointe du soir. (Sur une période sans consommation, le ratio en kWh
> n'ayant pas de sens, le calcul retombe sur la proportion de créneaux.)

Sinon le calcul se rabat, dans l'ordre : `readings_not_quarter` →
`no_quarter_prices` → `native_hourly` → `avg_hourly`. Un mois affiché en horaire
alors que la base contient du 15 min signale donc le plus souvent un **trou de
prix aux heures fortement consommées** (cron non exécuté certains jours) ou des
**relevés horaires**, pas un problème de configuration ENTSO-E.

---

## Voir aussi

- [`architecture.md`](architecture.md) — tarif dynamique, formule spot, replis de calcul
- [`installation.md`](installation.md) — installation de production sur Unraid
- [`README.md`](../../README.md) — section *Cron jobs*
