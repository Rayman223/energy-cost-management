# Recette d’isolation des comptes et des protections HTTP

Contrôles de l’[issue #170](https://github.com/Rayman223/energy-cost-management/issues/170), réalisés pour la version 1.3.24 sur une recette locale FrankenPHP 1.13.6, PHP 8.4.28 et MariaDB 11.8.9. Le proxy de recette termine TLS et appelle le backend en HTTP. Les deux comptes membres et le compte administrateur sont provisionnés avec un fournisseur OIDC local créé par le test. Le périmètre couvre cette topologie de recette.

## Matrice des contrôles

| Contrôle | Réponse attendue et observée | Vérification de l’état |
| --- | --- | --- |
| Historiques et saisies d’électricité, de gaz, d’eau et de batterie | `200` pour la cible du compte, `422` pour une cible appartenant à l’autre compte. | Les écritures augmentent les historiques visés. Les tests couvrent les suppressions par relevé, la purge par cible et la suppression d’un compteur électrique. Les refus préservent les exports. |
| Compteurs et batteries | Les pages propres s’affichent. Une édition ou une suppression hors compte rend un message de cible introuvable. Le fuseau du profil reste visible après l’enregistrement d’une batterie. | Le changement de libellé et la mise à jour de la batterie du compte apparaissent dans son export. Les données de l’autre compte restent identiques. |
| Tarifs | `GET /api?action=tariffs` contient la grille privée du compte. L’édition et la suppression d’une grille privée de l’autre compte la signalent comme introuvable. | La clôture de la grille du compte persiste. L’autre grille garde ses données et ses dates. |
| Profil, jetons et données de compte | L’export renvoie l’identité du compte de la session. Une révocation hors compte affiche le message de jeton introuvable. | Le pays enregistré change pour le compte actif. La révocation du jeton propre est visible dans son export. Le test [AccountRgpdDbTest](../../tests/Integration/AccountRgpdDbTest.php) couvre aussi un export avant et après l’effacement d’un autre compte. |
| Ingestion avec Bearer | Les quatre actions acceptent un relevé unitaire ou un lot. Un Bearer valide obtient `405` sur les GET et `400` sur les POST réservés à la session. Un jeton manquant, invalide ou révoqué renvoie `401`. Une cible appartenant à l’autre compte renvoie `422`. | Les relevés apparaissent dans les historiques du titulaire. Les refus préservent les données métier des deux comptes. L’utilisation du jeton peut mettre à jour ses métadonnées. |
| Formulaires avec session | Jeton CSRF absent ou associé à l’autre session. Le formulaire rend une erreur, la visibilité du soutien renvoie `403` et la déconnexion redirige avec `303`. | Les exports restent identiques et la session reste ouverte. Les actions autorisées testées sur le profil, les compteurs, les batteries, les tarifs, les acomptes, le rapprochement et la visibilité persistent. L’accès membre à l’administration renvoie `403`. |
| Écritures JSON de l’API par navigateur | Un type de contenu non JSON renvoie `415`. Les saisies JSON valides testées renvoient `200`. | Le rejet préserve l’export du compte. Les saisies valides apparaissent dans les historiques. |
| Proxy, HTTPS et cookies | Le frontal HTTP redirige en `308`. L’accueil de connexion servi par le proxy HTTPS annonce HSTS pour un an avec `includeSubDomains`. La réponse HTTP directe du backend omet HSTS. | En HTTPS, les cookies de session et de connexion mémorisée ont `Secure`, `HttpOnly`, `SameSite=Lax` et le chemin `/`. Le premier dure le temps de la session. Le second dure 30 jours sur option, restaure la session et est révoqué à la déconnexion. En HTTP direct, le cookie de session est émis sans `Secure`. |

Le test [security_http_smoke.py](../../tests/Deployment/security_http_smoke.py) exécute la matrice HTTP. Le test [ProxyRequestTest](../../tests/Unit/Security/ProxyRequestTest.php) couvre les adresses exactes de `trusted_proxies`, les en-têtes ignorés depuis une adresse non approuvée et le traitement de l’adresse transmise. [RequestTest](../../tests/Unit/Http/RequestTest.php) couvre la reconnaissance du type de contenu JSON.

### Inventaire des mutations web

| Entrée | Actions examinées | Protection et couverture |
| --- | --- | --- |
| `/account` | Profil, création et révocation de jetons, déliaison OIDC, import, effacement | Garde CSRF commun. Profil et révocation exercés en HTTP. |
| `/meters`, `/batteries`, `/tariffs`, `/advances`, `/reconciliation` | Création, modification, suppression, clôture ou gestion de modèles selon la page | Garde CSRF commun à chaque page. Contrôle HTTP sur le garde de chaque route, puis sur une mutation autorisée. |
| `/admin`, `/admin/load-profiles` | Rôle, statut, import de profils de charge | Rôle administrateur puis garde CSRF. Les deux gardes de formulaire sont contrôlés en HTTP. |
| `/login`, `/auth/login`, `/auth/logout` | Formulaire Basic, choix du fournisseur OIDC, liaison, déconnexion | L’initiation OIDC et la déconnexion vérifient le jeton CSRF. L’échange OIDC vérifie l’état, le nonce et PKCE. Un contrôle HTTP séparé en mode Basic a vérifié le rejet du formulaire sans CSRF, la connexion avec CSRF et le code `415` sur un POST API au type de contenu non accepté. |
| `/support/visibility`, `/stripe/webhook` | Visibilité, badge administrateur, événements Stripe | Garde CSRF pour la visibilité. Le webhook authentifie la signature Stripe et dispose de ses propres [tests d’intégration](../../tests/Integration/SupportStripeWebhookDbTest.php). |
| `/api` | Saisie, ingestion, tarifs et suppressions de relevés | Type de contenu JSON exigé pour les POST navigateur et actions limitées à l’ingestion pour le Bearer authentifié. |
| Sélecteur de langue | Préférence de navigation et, en session, locale du profil | `?lang=` accepte les locales configurées. La persistance est limitée à la préférence de langue du compte de la session. |

Traiter les constats sensibles suivant la [procédure de signalement privé](../../SECURITY.md).

## Rejouer la recette

Utiliser un checkout dédié, FrankenPHP, MariaDB, Python 3 et OpenSSL. Créer une base locale vide dont le nom se termine par `_http_test`, importer [le schéma](../sql/schema.sql) puis exécuter `php app/scripts/migrate.php` avec la configuration de recette. Installer les dépendances Composer verrouillées. Repartir d’une base fraîche à chaque exécution.

Dans le fichier ignoré `app/config/config.php`, configurer MariaDB sur `127.0.0.1`, activer OIDC et ajouter le fournisseur suivant. Activer aussi `dynamic_prices.enabled` et `support.enabled` avec `support.stripe_mode` à `test`. Le proxy approuvé dans `web_security.trusted_proxies` est `127.0.0.1`. Utiliser `https://127.0.0.1:18443` pour `seo.base_url` et rendre `en` disponible dans `i18n.available`.

```php
'oidc' => [
    'enabled' => true,
    'providers' => [
        'recipe' => [
            'issuer' => 'http://127.0.0.1:18091',
            'client_id' => 'recipe-client',
            'client_secret' => 'recipe-local-only',
            'redirect_uri' => 'https://127.0.0.1:18443/auth/login',
        ],
    ],
],
```

Créer un répertoire temporaire, un certificat limité à la boucle locale et un répertoire de sessions PHP.

```bash
export EC_RECIPE_DIR="$(mktemp -d)"
export EC_RECIPE_PUBLIC="$PWD/app/public"
mkdir "$EC_RECIPE_DIR/sessions"
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj '/CN=127.0.0.1' \
  -addext 'subjectAltName=IP:127.0.0.1' \
  -keyout "$EC_RECIPE_DIR/recipe.key" -out "$EC_RECIPE_DIR/recipe.crt"
```

Enregistrer ce Caddyfile dans `$EC_RECIPE_DIR/Caddyfile`.

```caddyfile
{
    admin off
    auto_https off
    default_bind 127.0.0.1
    frankenphp {
        php_ini session.save_path {$EC_RECIPE_DIR}/sessions
    }
}
http://127.0.0.1:18080 {
    redir https://127.0.0.1:18443{uri} 308
}
https://127.0.0.1:18443 {
    tls {$EC_RECIPE_DIR}/recipe.crt {$EC_RECIPE_DIR}/recipe.key
    reverse_proxy 127.0.0.1:18082 {
        header_up X-Forwarded-Proto https
        header_up X-Forwarded-For {remote_host}
    }
}
http://127.0.0.1:18082 {
    root * {$EC_RECIPE_PUBLIC}
    php_server
}
```

Lancer FrankenPHP avec ce fichier puis, depuis le même checkout, exécuter le test HTTP.

```bash
XDG_CONFIG_HOME="$EC_RECIPE_DIR/caddy-config" XDG_DATA_HOME="$EC_RECIPE_DIR/caddy-data" \
  frankenphp run --config "$EC_RECIPE_DIR/Caddyfile" --adapter caddyfile
```

```bash
PYTHONDONTWRITEBYTECODE=1 python3 tests/Deployment/security_http_smoke.py \
  --ca-cert "$EC_RECIPE_DIR/recipe.crt"
```
