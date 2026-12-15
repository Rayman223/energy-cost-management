-- ============================================================
-- schema.sql — Energy cost management
-- Schéma complet. À importer sur une DB vierge.
-- mysql -u <user> -p <database> < app/sql/schema.sql
-- ============================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- NB : les anciennes tables mono-tenant (Data_Dries, Data_Solaire, Data_Brusol,
-- Data_gaz, Data_eau) ne font plus partie du schéma. La migration multi-tenant
-- (rattachement au compte owner puis suppression de ces tables) est terminée.

-- ── Tarifs énergétiques (catalogue partagé + surcharges personnelles) ─────
CREATE TABLE IF NOT EXISTS tariff_grids (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id          BIGINT UNSIGNED NULL COMMENT 'NULL = grille du catalogue partagé (admin) ; sinon surcharge personnelle',
    energy_type      ENUM('electricity', 'gas', 'water') NOT NULL,
    -- Électricité : le contrat est fixe, dynamique ou indexé, et ce choix est VERSIONNÉ
    -- par valid_from/valid_to comme le reste de la grille (#245). Une bascule de contrat
    -- ne réécrit donc plus les périodes antérieures. Ignoré pour gaz/eau.
    --
    -- Le préfixe marque la famille : `dynamic_*` = prix propre à chaque créneau ;
    -- `indexed_*` = moyenne de marché, prix unitaire plat sur la période d'indexation
    -- (`indexed_monthly` = contrat belge à prix variable, X × Belpex_RLP_M + Y, #93).
    pricing_mode     ENUM('fixed', 'dynamic_hourly', 'dynamic_quarter', 'indexed_monthly') NOT NULL DEFAULT 'fixed'
                     COMMENT 'Electricite : mode de tarification du contrat (fixe / dynamique 1h / dynamique 15min / indexe mensuel)',
    -- Profil de pondération du tarif indexé mensuel (#93). Contractuel — le fournisseur
    -- référence « RLP » dans sa formule — donc versionné comme le mode et la TVA.
    load_profile_code VARCHAR(32) NULL
                     COMMENT 'Electricite indexee : code du profil de ponderation (NULL = courbe reelle, sinon baseload)',
    country          VARCHAR(2) NULL COMMENT 'ISO 3166-1 alpha-2 (NULL = générique)',
    currency         CHAR(3) NOT NULL DEFAULT 'EUR' COMMENT 'Devise ISO 4217 (pas de conversion automatique)',
    vat_rate         DECIMAL(5,2) NOT NULL DEFAULT 21.00 COMMENT 'Taux de TVA de la grille en % (montants saisis TTC)',
    name             VARCHAR(120) NOT NULL,
    valid_from       DATE NOT NULL,
    valid_to         DATE NULL COMMENT 'Fin EXCLUE : premier jour non couvert (#1) ; NULL = actif indéfiniment',
    pcs_coefficient  DECIMAL(8,4) NULL COMMENT 'Gaz uniquement : coefficient PCS m3->kWh.',
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tariff_grids_type_date (energy_type, valid_from),
    INDEX idx_tariff_grids_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tariff_grid_lines (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tariff_grid_id  BIGINT UNSIGNED NOT NULL,
    line_key        VARCHAR(100) NOT NULL COMMENT 'Cle tarifaire (energy_t1, distribution_fixed, prosumer_annual...)',
    component_kind  VARCHAR(30) NOT NULL DEFAULT 'per_kwh' COMMENT 'Type de composante (moteur generique) : energy_flat, per_kwh, per_m3, fixed_monthly, fixed_annual, injection_t1...',
    category        VARCHAR(30) NULL COMMENT 'Categorie d affichage choisie (NULL = derivee du component_kind)',
    label           VARCHAR(150) NULL COMMENT 'Libelle custom (NULL = libelle du catalogue deduit de line_key)',
    sort_order      SMALLINT NOT NULL DEFAULT 0,
    amount_per_kwh  DECIMAL(12,7) NOT NULL COMMENT 'Montant en EUR. Unite reelle selon le kind (EUR/kWh, EUR/m3, EUR/mois ou EUR/an)',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_tariff_grid_lines_grid
        FOREIGN KEY (tariff_grid_id) REFERENCES tariff_grids (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Templates de tarifs créés par l'utilisateur (structure réutilisable) ──
-- Pas de FK vers users (comme tariff_grids.user_id) : evite les contraintes
-- d'ordre de creation dans schema.sql ; le scoping par user_id est applicatif.
CREATE TABLE IF NOT EXISTS tariff_templates (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     BIGINT UNSIGNED NULL COMMENT 'Proprietaire (NULL = anonymise : compte supprime, template public conserve)',
    energy_type ENUM('electricity', 'gas', 'water') NOT NULL,
    country     VARCHAR(2) NULL COMMENT 'ISO 3166-1 alpha-2 (NULL = generique)',
    name        VARCHAR(120) NOT NULL,
    visibility  ENUM('private', 'public') NOT NULL DEFAULT 'private'
        COMMENT 'public = visible/importable par les autres comptes ; private = proprietaire seul',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tariff_templates_user (user_id),
    INDEX idx_tariff_templates_type_country (energy_type, country),
    INDEX idx_tariff_templates_visibility (visibility, energy_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tariff_template_fields (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    template_id    BIGINT UNSIGNED NOT NULL,
    line_key       VARCHAR(100) NOT NULL,
    component_kind VARCHAR(30) NOT NULL,
    category       VARCHAR(30) NULL COMMENT 'Categorie d affichage choisie (NULL = derivee du component_kind)',
    label          VARCHAR(150) NULL,
    sort_order     SMALLINT NOT NULL DEFAULT 0,
    CONSTRAINT fk_ttf_template
        FOREIGN KEY (template_id) REFERENCES tariff_templates (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Prix dynamiques day-ahead (marché spot, ex. ENTSO-E) ─────────────────
-- price_eur_kwh = prix spot BRUT HTVA (€/kWh) : l'index de marché, jamais le prix
-- facturé. La formule du contrat (coefficient × spot + marge, cf. App\Domain\SpotFormula)
-- et la TVA sont appliquées au moment du calcul, pas au stockage — les paramètres
-- vivent dans tariff_grid_lines (kinds spot_coefficient / spot_offset).
CREATE TABLE IF NOT EXISTS dynamic_prices (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    energy_type    ENUM('electricity') NOT NULL DEFAULT 'electricity',
    bidding_zone   VARCHAR(32) NOT NULL DEFAULT '10YBE----------2' COMMENT 'Zone de marché ENTSO-E',
    period_start   DATETIME NOT NULL COMMENT 'Début intervalle (UTC)',
    period_end     DATETIME NOT NULL,
    resolution_min SMALLINT UNSIGNED NOT NULL COMMENT '15 ou 60',
    price_eur_kwh  DECIMAL(12,7) NOT NULL COMMENT 'Prix spot day-ahead €/kWh (HTVA, hors marge)',
    source         VARCHAR(50) NOT NULL DEFAULT 'entsoe',
    fetched_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_dynamic_prices (energy_type, bidding_zone, resolution_min, period_start),
    INDEX idx_dynamic_prices_period (period_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Profils de charge (RLP Synergrid) — pondération du tarif indexé (#93) ──
-- Pour reproduire la facture d'un contrat à prix variable, il faut pondérer les
-- cotations par le profil que le FOURNISSEUR applique (le RLP), et non par la courbe
-- réelle du client — plus juste physiquement, mais différente de la facture.
--
-- SÉRIE MESURÉE, pas millésime figé : le RLP repose sur la consommation réellement
-- mesurée d'un groupe de clients (contrairement au SLP, synthétique et défini à
-- l'avance). Les coefficients du mois ne sont donc connus qu'APRÈS lui — d'où le fait
-- que Belpex_RLP_M ne soit publié qu'une fois le mois clos. La table se remplit au fil
-- de l'eau, comme dynamic_prices, et aucune colonne d'année n'est nécessaire :
-- slot_start porte déjà la date.
--
-- À ne pas confondre avec le fichier de POIDS MENSUELS du RLP (12 % par an et par
-- GRD) : celui-là répartit une consommation annuelle entre les mois, il ne pondère pas
-- des cotations intra-mensuelles.
CREATE TABLE IF NOT EXISTS load_profiles (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code           VARCHAR(32) NOT NULL COMMENT 'Code publié : RLP0N, RLP0E, SPP, ...',
    country        CHAR(2) NOT NULL DEFAULT 'BE' COMMENT 'ISO 3166-1 alpha-2 (profil réglementaire, donc national)',
    slot_start     DATETIME NOT NULL COMMENT 'Début du créneau (UTC), même convention que dynamic_prices.period_start',
    resolution_min SMALLINT UNSIGNED NOT NULL DEFAULT 15 COMMENT '15 ou 60',
    fraction       DECIMAL(14,12) NOT NULL COMMENT 'Poids du créneau ; seule la pondération relative compte',
    source         VARCHAR(40) NOT NULL DEFAULT 'synergrid',
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_load_profiles_slot (code, country, resolution_min, slot_start),
    INDEX idx_load_profiles_window (code, country, slot_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Comptes utilisateurs (identité OpenID Connect, sans mot de passe) ────
CREATE TABLE IF NOT EXISTS users (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    oidc_iss      VARCHAR(255) NOT NULL COMMENT 'Issuer OpenID (claim iss)',
    oidc_sub      VARCHAR(255) NOT NULL COMMENT 'Subject OpenID (claim sub)',
    provider      VARCHAR(60)  NOT NULL DEFAULT '' COMMENT 'Libellé court du fournisseur',
    display_name  VARCHAR(190) NOT NULL DEFAULT '' COMMENT 'Nom d''affichage (aucun e-mail)',
    role          ENUM('user', 'admin')     NOT NULL DEFAULT 'user',
    status        ENUM('active', 'blocked') NOT NULL DEFAULT 'active',
    terms_accepted_at DATETIME NULL COMMENT 'Acceptation CGU/confidentialité',
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login_at DATETIME NULL,
    UNIQUE KEY uq_users_oidc (oidc_iss, oidc_sub)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS remembered_logins (
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX idx_remembered_logins_expiry (expires_at),
    CONSTRAINT fk_remembered_logins_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Soutien volontaire et reçus Stripe (#120). Les ajustements peuvent arriver
-- avant le paiement ; ils sont rapprochés par payment_intent au calcul annuel.
CREATE TABLE IF NOT EXISTS support_donations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    checkout_session_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payment_intent VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    amount_cents BIGINT NOT NULL,
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    donation_year SMALLINT UNSIGNED NOT NULL,
    stripe_mode VARCHAR(4) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'live',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_support_session (stripe_mode, checkout_session_id), UNIQUE KEY uq_support_payment_intent (stripe_mode, payment_intent),
    INDEX idx_support_year (donation_year, currency), INDEX idx_support_user (user_id),
    CONSTRAINT fk_support_donation_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS support_adjustments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    event_created BIGINT UNSIGNED NOT NULL,
    payment_intent VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    adjustment_ref VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    adjustment_cents BIGINT NOT NULL, state VARCHAR(32) NOT NULL,
    stripe_mode VARCHAR(4) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'live',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_support_event (stripe_mode, event_id), UNIQUE KEY uq_support_adjustment (stripe_mode, adjustment_ref),
    INDEX idx_support_adjustment_payment (payment_intent)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS support_members (
    user_id BIGINT UNSIGNED NOT NULL,
    stripe_mode VARCHAR(4) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'live',
    PRIMARY KEY (user_id, stripe_mode),
    badge_enabled TINYINT(1) NOT NULL DEFAULT 0, public_opt_in TINYINT(1) NOT NULL DEFAULT 0,
    public_opted_in_at DATETIME NULL,
    manual_override TINYINT(1) NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_support_member_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Identités OIDC liées à un compte (source de vérité pour (iss, sub)) ──
-- Un compte peut avoir plusieurs identités (Google + Microsoft…). users.oidc_iss/
-- oidc_sub restent l'identité primaire et pointent toujours vers l'une de ces lignes.
CREATE TABLE IF NOT EXISTS user_identities (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    BIGINT UNSIGNED NOT NULL,
    oidc_iss   VARCHAR(255) NOT NULL COMMENT 'Issuer OpenID (claim iss)',
    oidc_sub   VARCHAR(255) NOT NULL COMMENT 'Subject OpenID (claim sub)',
    provider   VARCHAR(60)  NOT NULL DEFAULT '' COMMENT 'Libellé court du fournisseur',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_user_identities (oidc_iss, oidc_sub),
    INDEX idx_user_identities_user (user_id),
    CONSTRAINT fk_user_identities_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_profiles (
    user_id      BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    country      VARCHAR(2)  NULL COMMENT 'Code pays ISO 3166-1 alpha-2',
    timezone     VARCHAR(64) NOT NULL DEFAULT 'UTC' COMMENT 'Préférence d''affichage (IANA) ; UI pré-remplit le fuseau navigateur (#200)',
    currency     CHAR(3)     NOT NULL DEFAULT 'EUR' COMMENT 'Devise ISO 4217',
    bidding_zone VARCHAR(32) NULL COMMENT 'Zone de marché ENTSO-E',
    -- Ni vat_rate ni pricing_mode ici : source unique = tariff_grids, versionnee par
    -- valid_from/valid_to (#232, #245). supplier_markup_per_kwh subsiste comme REPLI
    -- lorsqu'aucune ligne spot_offset n'existe en grille (#228), et bidding_zone
    -- reste au profil : la zone de marche est geographique, pas contractuelle.
    supplier_markup_per_kwh DECIMAL(12,7) NOT NULL DEFAULT 0.0000000 COMMENT 'Marge fournisseur EUR/kWh ajoutee au prix spot TTC (repli sans ligne spot_offset)',
    locale       VARCHAR(8)  NOT NULL DEFAULT 'fr',
    -- Contribution aux statistiques publiques /stats (#8) : 0 = contribue
    -- (défaut), 1 = retiré. Le retrait ôte le foyer du numérateur ET du
    -- dénominateur du seuil de k-anonymat.
    stats_opt_out TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Retrait des statistiques agregees (#8) : 1 = foyer non compte',
    -- Période du bilan d'acomptes mémorisée (#241) : restituée telle quelle au
    -- retour de l'utilisateur, jusqu'à ce qu'il en choisisse une autre. NULL =
    -- aucune mémorisée, la page retombe sur son défaut.
    advances_period_from DATE NULL COMMENT 'Début du bilan d''acomptes mémorisé (#241)',
    advances_period_to   DATE NULL COMMENT 'Fin (exclue) du bilan d''acomptes mémorisé (#241)',
    CONSTRAINT fk_user_profiles_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Tables d'index multi-tenant (modèle à registres + gaz/eau unifiés) ───
CREATE TABLE IF NOT EXISTS meters (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     BIGINT UNSIGNED NOT NULL,
    energy_type ENUM('electricity', 'gas', 'water') NOT NULL DEFAULT 'electricity',
    label       VARCHAR(120) NOT NULL DEFAULT '' COMMENT 'Vide = libelle derive a l''affichage, dans la langue du lecteur',
    country     VARCHAR(2)  NULL,
    timezone    VARCHAR(64) NULL,
    opened_on   DATE NULL COMMENT 'Mise en service du compteur, borne INCLUSE ; NULL = debut inconnu (#81)',
    closed_on   DATE NULL COMMENT 'Fermeture du compteur, borne EXCLUE (#1) : aucune ecriture a partir de cette date',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_meters_user (user_id),
    INDEX idx_meters_user_energy (user_id, energy_type),
    CONSTRAINT fk_meters_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS meter_registers (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    meter_id     BIGINT UNSIGNED NOT NULL,
    register_key VARCHAR(40) NOT NULL,
    unit         VARCHAR(16) NOT NULL DEFAULT 'kWh',
    UNIQUE KEY uq_meter_registers (meter_id, register_key),
    CONSTRAINT fk_meter_registers_meter FOREIGN KEY (meter_id) REFERENCES meters (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS meter_readings (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    register_id BIGINT UNSIGNED NOT NULL,
    reading_at  DATETIME NOT NULL,
    index_value DECIMAL(12,3) NOT NULL,
    UNIQUE KEY uq_meter_readings (register_id, reading_at),
    CONSTRAINT fk_meter_readings_register FOREIGN KEY (register_id) REFERENCES meter_registers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS utility_readings (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     BIGINT UNSIGNED NOT NULL,
    meter_id    BIGINT UNSIGNED NOT NULL COMMENT 'Compteur porteur du releve (#55) ; user_id/energy_type sont denormalises',
    energy_type ENUM('gas', 'water') NOT NULL,
    reading_at  DATETIME NOT NULL,
    counter_m3  DECIMAL(12,3) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_utility_readings_meter (meter_id, reading_at),
    INDEX idx_utility_readings_user (user_id, energy_type, reading_at),
    CONSTRAINT fk_utility_readings_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_utility_readings_meter FOREIGN KEY (meter_id) REFERENCES meters (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Jetons API (authentification machine des agents) ─────────────────────
CREATE TABLE IF NOT EXISTS api_tokens (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id      BIGINT UNSIGNED NOT NULL,
    name         VARCHAR(120) NOT NULL DEFAULT '' COMMENT 'Libellé choisi par l''utilisateur',
    token_hash   CHAR(64) NOT NULL COMMENT 'SHA-256 hex du jeton complet',
    prefix       CHAR(12) NOT NULL COMMENT 'Préfixe non-secret pour identification dans l''UI',
    scopes       VARCHAR(255) NOT NULL DEFAULT 'ingest',
    last_used_at DATETIME NULL,
    window_start DATETIME NULL COMMENT 'Début de la fenêtre de rate-limit courante',
    window_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at   DATETIME NULL,
    UNIQUE KEY uq_api_tokens_hash (token_hash),
    INDEX idx_api_tokens_user (user_id),
    CONSTRAINT fk_api_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Utilisation des templates de tarifs (compteur de popularité) ─────────
-- Une ligne par (template, utilisateur) : COUNT(*) groupé = nb d'utilisateurs
-- distincts. template_ref est polymorphe ('builtin:<code>' | 'user:<id>') pour
-- couvrir les templates fournis (PHP) et perso (base) dans une seule table.
-- FK sur user_id → users : la clôture d'un compte purge ses usages (RGPD) ; les
-- usages d'AUTRES comptes sur un template public survivent.
CREATE TABLE IF NOT EXISTS tariff_template_usages (
    template_ref  VARCHAR(80) NOT NULL COMMENT 'builtin:<code> | user:<id>',
    user_id       BIGINT UNSIGNED NOT NULL COMMENT 'Utilisateur ayant utilisé le template',
    first_used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (template_ref, user_id),
    INDEX idx_tariff_template_usages_user (user_id),
    CONSTRAINT fk_ttu_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Factures énergie saisies (rapprochement facture #229) ────────────────
-- Part ÉNERGIE réellement facturée, mois par mois. Croisée avec le coût calculé,
-- elle permet de retrouver le couple (spot_coefficient, spot_offset) du contrat.
-- htva et ttc sont NULLABLE et non exclusifs : selon la facture, l'utilisateur
-- dispose de l'un, de l'autre ou des deux ; la conversion utilise le taux TVA de
-- la grille de la période (source unique #232) et n'est donc pas figée ici.
CREATE TABLE IF NOT EXISTS energy_bills (
    id                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id            BIGINT UNSIGNED NOT NULL,
    energy_type        VARCHAR(20) NOT NULL DEFAULT 'electricity',
    period_year        SMALLINT UNSIGNED NOT NULL COMMENT 'Année calendaire de la période facturée',
    period_month       TINYINT UNSIGNED NOT NULL COMMENT 'Mois calendaire 1-12',
    amount_energy_htva DECIMAL(12,4) NULL COMMENT 'Part énergie facturée HTVA (devise de la grille)',
    amount_energy_ttc  DECIMAL(12,4) NULL COMMENT 'Part énergie facturée TTC (devise de la grille)',
    note               VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Annotation libre (n° de facture, remarque)',
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_energy_bills_period (user_id, energy_type, period_year, period_month),
    INDEX idx_energy_bills_user (user_id),
    CONSTRAINT fk_energy_bills_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Barèmes d'acomptes mensuels (#241) ───────────────────────────────────
-- Ce que l'utilisateur PAIE chaque mois à son fournisseur, par énergie, avec sa
-- plage de validité — le pendant du coût calculé, pour dire en fin de cycle s'il
-- devra un complément ou recevra un remboursement.
-- On stocke le barème et non chaque prélèvement : un montant révisé une ou deux
-- fois par an tient en deux lignes. `due_day` est le jour du débit ; le total
-- payé sur une période se compte en échéances tombées, pas au prorata des jours,
-- pour correspondre au relevé bancaire.
-- Pas de clé unique : les barèmes se succèdent ; le non-chevauchement est validé
-- côté service.
CREATE TABLE IF NOT EXISTS energy_advances (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id        BIGINT UNSIGNED NOT NULL,
    energy_type    VARCHAR(20) NOT NULL DEFAULT 'electricity' COMMENT 'electricity | gas | water',
    amount_monthly DECIMAL(12,4) NOT NULL COMMENT 'Acompte mensuel TTC (devise de la grille)',
    valid_from     DATE NOT NULL COMMENT 'Premier mois où ce barème s applique',
    valid_to       DATE NULL COMMENT 'Fin EXCLUE : premier jour non couvert (#1) ; NULL = barème toujours en cours',
    due_day        TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Jour du prélèvement mensuel (1-31)',
    note           VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Annotation libre (contrat, remarque)',
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_energy_advances_user (user_id, energy_type, valid_from),
    CONSTRAINT fk_energy_advances_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Parc de batteries domestiques (#26) ──────────────────────────────────
-- Ce que la batterie a fait économiser ne se lit PAS sur le compteur : les index
-- import/export intègrent déjà son effet, l'énergie qu'elle a évité de prélever
-- n'y figure nulle part. Elle porte donc ses propres index.
--
-- Un parc plutôt qu'un compteur unique : chaque batterie a son matériel, son
-- investissement et ses hypothèses de calcul.
--
-- `pv_charge_share` et `discharge_profile` sont deux HYPOTHÈSES déclarées, non
-- des mesures : ni l'origine de l'énergie chargée (PV ou réseau), ni la
-- répartition jour/nuit de la décharge ne se déduisent des index de la batterie.
-- `decommissioned_on` est une fin EXCLUE, comme `valid_to` ailleurs (#1).
CREATE TABLE IF NOT EXISTS batteries (
    id                   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id              BIGINT UNSIGNED NOT NULL,
    brand                VARCHAR(80)  NOT NULL DEFAULT '' COMMENT 'Marque (libre)',
    model                VARCHAR(120) NOT NULL DEFAULT '' COMMENT 'Modele (libre)',
    capacity_kwh         DECIMAL(8,3) NOT NULL COMMENT 'Capacite nominale annoncee (kWh)',
    usable_capacity_kwh  DECIMAL(8,3) NULL COMMENT 'Capacite utile (profondeur de decharge) ; NULL = non renseignee',
    purchase_price       DECIMAL(10,2) NULL COMMENT 'Investissement TTC, primes deduites (devise du profil) ; NULL = amortissement non calculable',
    commissioned_on      DATE NOT NULL COMMENT 'Date de mise en service : origine de l amortissement',
    decommissioned_on    DATE NULL COMMENT 'Fin EXCLUE : premier jour hors service (#1) ; NULL = toujours en service',
    warranty_until       DATE NULL COMMENT 'Fin de garantie constructeur (informatif)',
    rated_cycles         SMALLINT UNSIGNED NULL COMMENT 'Nombre de cycles annonce par le constructeur (informatif)',
    pv_charge_share      TINYINT UNSIGNED NOT NULL DEFAULT 100
        COMMENT 'Hypothese : part de la charge venant du photovoltaique, en % (0-100). Le complement vient du reseau',
    discharge_profile    ENUM('import_mix', 't1', 't2', 'ratio') NOT NULL DEFAULT 'import_mix'
        COMMENT 'Hypothese de repartition jour/nuit de la decharge : mix reel des imports, tout T1, tout T2, ou ratio fixe',
    discharge_t1_share   TINYINT UNSIGNED NULL
        COMMENT 'Part T1 en % (0-100), utilisee UNIQUEMENT si discharge_profile = ratio',
    note                 VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Annotation libre (onduleur, installateur, remarque)',
    created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_batteries_user (user_id, commissioned_on),
    CONSTRAINT fk_batteries_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Index CUMULÉS d'entrée et de sortie. Les DEUX colonnes sont NULLABLES : beaucoup
-- d'onduleurs n'exposent qu'un seul des deux compteurs. Le delta d'une colonne se
-- prend entre relevés consécutifs NON NULS de CETTE colonne, indépendamment de
-- l'autre. `reading_at` est en UTC ; le plafond « un relevé par jour civil » se
-- calcule dans le fuseau de l'utilisateur, côté applicatif.
CREATE TABLE IF NOT EXISTS battery_readings (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    battery_id          BIGINT UNSIGNED NOT NULL,
    reading_at          DATETIME NOT NULL COMMENT 'Horodatage du releve (UTC)',
    charge_index_kwh    DECIMAL(12,3) NULL COMMENT 'Index CUMULE de l energie entree dans la batterie (kWh) ; NULL = non releve',
    discharge_index_kwh DECIMAL(12,3) NULL COMMENT 'Index CUMULE de l energie sortie de la batterie (kWh) ; NULL = non releve',
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_battery_readings (battery_id, reading_at),
    CONSTRAINT fk_battery_readings_battery FOREIGN KEY (battery_id) REFERENCES batteries (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- English Discord release receipts (#112), written only after delivery.
CREATE TABLE IF NOT EXISTS release_announcements (
    version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    lang VARCHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    sent_at DATETIME NOT NULL COMMENT 'Discord delivery time (UTC)',
    PRIMARY KEY (version, lang)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS statistics_publication_start (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    first_month DATE NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO statistics_publication_start (id, first_month)
VALUES (1, DATE_ADD(DATE_SUB(UTC_DATE(), INTERVAL (DAYOFMONTH(UTC_DATE()) - 1) DAY), INTERVAL 1 MONTH));

CREATE TABLE IF NOT EXISTS statistics_publications (
    month_start DATE NOT NULL PRIMARY KEY,
    published_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS statistics_publication_cells (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    month_start DATE NOT NULL,
    cell_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    group_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    member_count INT UNSIGNED NOT NULL,
    payload JSON NULL,
    UNIQUE KEY uniq_statistics_month_cell (month_start, cell_key),
    INDEX idx_statistics_cell_history (cell_key, month_start),
    INDEX idx_statistics_cell_group (month_start, group_key),
    CONSTRAINT fk_statistics_cell_month FOREIGN KEY (month_start) REFERENCES statistics_publications (month_start) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS statistics_subjects (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    subject_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    CONSTRAINT fk_statistics_subject_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS statistics_publication_members (
    cell_id BIGINT UNSIGNED NOT NULL,
    subject_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (cell_id, subject_key),
    INDEX idx_statistics_member_subject (subject_key, cell_id),
    CONSTRAINT fk_statistics_member_cell FOREIGN KEY (cell_id) REFERENCES statistics_publication_cells (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Suivi des migrations versionnées ─────────────────────────────────────
CREATE TABLE IF NOT EXISTS schema_migrations (
    version    VARCHAR(255) NOT NULL PRIMARY KEY,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Baseline « gelée » — ne baseline QUE les migrations NON rejouables.
-- ------------------------------------------------------------------------
-- Seules les migrations NON-idempotentes (sans garde IF [NOT] EXISTS : DROP
-- INDEX / ADD COLUMN nus) sont marquées appliquées ici : les rejouer
-- échouerait, on les fige donc au niveau de schema.sql (qui reflète leur
-- résultat final).
--
-- Les migrations IDEMPOTENTES (IF NOT EXISTS / IF EXISTS / MODIFY) ne sont
-- VOLONTAIREMENT PAS listées ici : migrate.php les applique sur toute base qui
-- ne les a pas encore enregistrées — UNE SEULE FOIS par base, puis elles sont
-- tracées dans schema_migrations et jamais rejouées. C'est ce qui répare les
-- bases existantes dont une table précède la migration (cas que schema.sql,
-- CREATE TABLE IF NOT EXISTS, ne couvre pas seul). Sur une base fraîche,
-- l'application est un no-op (schema.sql a déjà créé la structure finale).
--
-- ATTENTION migrations de DONNÉES (INSERT … SELECT de backfill) : elles restent
-- idempotentes mais NE DOIVENT PAS être purgées de schema_migrations puis
-- rejouées, car un rejeu ressuscite des lignes supprimées entre-temps. Ne jamais
-- faire de « DELETE FROM schema_migrations » en bloc pour les réappliquer :
-- réappliquer plutôt le fichier DDL précis en direct (ADD COLUMN IF NOT EXISTS).
--
-- Règle à tenir : toute NOUVELLE migration doit être idempotente et rester
-- HORS de ce seed. N'ajouter ici que : (a) des migrations historiques non
-- gardées (non-idempotentes), ou (b) EXCEPTION — une migration idempotente
-- dont une dépendance (table/colonne lue) est ensuite SUPPRIMÉE par une
-- migration ultérieure : la baseliner devient obligatoire, sinon migrate.php
-- la rejouerait sur base fraîche et échouerait (objet source absent). Une
-- telle entrée DOIT porter un commentaire justifiant l'exception (cf.
-- 2026-07-18 ci-dessous). Ne jamais la « nettoyer » sans rétablir l'objet.
-- La garde CI C1 vérifie que l'application converge (cf. .github/workflows/ci.yml).
INSERT IGNORE INTO schema_migrations (version) VALUES
    ('2026-06-26_drop_redundant_reading_indexes.sql'),
    ('2026-07-02_webhook_sync_state_user.sql'),
    ('2026-07-03_tariffs_eu.sql'),
    ('2026-07-05_account_energyid.sql'),
    ('2026-07-06_tariff_templates_water.sql'),
    -- Exception à la règle « idempotentes hors seed » : le backfill lit
    -- FROM energyid_integrations, table supprimée par #166. Déjà appliquée sur
    -- toutes les bases existantes (release #70) ; baselinée ici pour que
    -- migrate.php ne la rejoue plus sur base fraîche (sinon « table absente »).
    ('2026-07-18_user_integrations.sql');
