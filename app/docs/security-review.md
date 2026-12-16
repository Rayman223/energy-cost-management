# Revue de sécurité — ouverture publique (P7)

Checklist de posture de sécurité avant exposition publique de la plateforme
communautaire (#47), mise à jour pour l'audit #133. `✅` en place · `🟡` partiel /
suivi · `⬜` non applicable en l'état.

## Authentification & sessions
- ✅ **OIDC générique** (Authorization Code + PKCE, `state`, `nonce`, validation
  `id_token` JWKS/RS256, `iss`/`aud`/`exp`/`nonce`). Aucune crypto maison de JWT.
- ✅ **Aucun secret utilisateur stocké** : ni mot de passe ni e-mail — identité =
  `issuer`+`subject`+nom d'affichage.
- ✅ **Cookies de session durcis** (`App\Security\Session`) : `HttpOnly`,
  `SameSite=Lax`, `Secure` en HTTPS, `use_strict_mode`, `use_only_cookies`.
- ✅ **Fixation de session** : `session_regenerate_id(true)` à la connexion et à
  la déconnexion (`App\Security\AuthSession`).
- ✅ **Blocage de compte** : `AuthGuard` met en cache le dernier statut actif
  pendant 60 s pour éviter une requête SQL à chaque accès protégé. À la première
  vérification réussie après expiration, un compte bloqué ou supprimé perd sa
  session. La connexion contrôle le statut et invalide ce cache.
- 🟡 **Panne lors de la vérification du statut** : le garde conserve la session
  existante pour éviter de déconnecter les membres pendant une panne SQL. Le
  cache n'est pas renouvelé et chaque requête protégée retente le contrôle.
  La révocation d'une session peut donc être retardée jusqu'au rétablissement
  de la vérification. Les opérations qui requièrent SQL peuvent échouer pendant
  la panne.
- ✅ **Allowlist IP** conservée (`WebAccessGuard::enforceIp`) en complément.

## API (accès machine)
- ✅ **Jetons aléatoires haute entropie** hachés en base (SHA-256), jamais
  stockés en clair ; affichés une seule fois à la création.
- ✅ **Révocables** + **rate-limit** à fenêtre fixe (`api_tokens.window_*`),
  `429` au dépassement.
- ✅ **Scope restreint** : un Bearer n'ouvre que les routes d'ingestion
  (`ingest_*`) ; tout le reste exige une session navigateur.
- ✅ **Comptes bloqués rejetés** : `authenticate()` joint `users.status = active`.
- 🟡 **Anti-bruteforce sur l'échange** : non pertinent pour des jetons aléatoires
  (non devinables) ni pour OIDC (pas de mot de passe). Surface d'attaque par
  devinette ≈ nulle ; pas de compteur d'échecs nécessaire.

## Web (formulaires & en-têtes)
- ✅ **CSRF** sur tous les formulaires mutants (`App\Security\Csrf`), y compris
  les actions admin (rôle/statut). Les POST par navigateur vers l'API exigent un
  type de contenu JSON avant le dispatch. Le sélecteur `?lang=` mémorise une
  préférence de langue lors de la navigation.
- ✅ **En-têtes de sécurité** (`App\Http\SecurityHeaders`) : `X-Content-Type-
  Options`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy`,
  `Cross-Origin-Opener-Policy`, `HSTS` (HTTPS).
- ✅ **CSP appliquée** via l'en-tête `Content-Security-Policy`. Par défaut,
  `script-src` et `style-src` excluent les scripts et styles inline, et
  `img-src` se limite à `'self'` et `data:`.
- 🟡 **CSP avec AdSense** : quand la publicité est activée et l'identifiant
  éditeur valide, les pages concernées autorisent les origines Google
  nécessaires aux annonces et au consentement. Les styles injectés par Auto ads
  et le CMP nécessitent `style-src 'unsafe-inline'`. Les images publicitaires
  peuvent provenir de domaines annonceurs HTTPS non connus à l'avance, d'où
  `https:` dans `img-src`. Les scripts inline restent interdits. Une réduction
  de ces autorisations doit être validée avec Auto ads et le CMP dans un navigateur.
- ✅ **Échappement de sortie centralisé** (`View::e()` / `te()`) sur les données
  dynamiques des templates.

## Autorisation & multi-tenant
- ✅ **Cloisonnement** : repositories scopés par `user_id` (`UserContext`),
  `UNIQUE` composites.
- ✅ **Espace admin** réservé à `role = admin` (403 sinon) ; garde-fou
  **anti-verrouillage** : un admin ne peut ni se rétrograder ni se bloquer.
- ✅ **Idempotence d'ingestion** via `UNIQUE` composites (déduplication).

## RGPD & données
- ✅ **Export** (JSON, paginé/streamé) et **suppression de compte en cascade**
  (`AccountEraser`), depuis la page compte.
- ✅ **Pages légales** (CGU/confidentialité) traduites + consentement à
  l'inscription.
- ✅ **Minimisation** : aucune transmission de données personnelles à un tiers
  (l'intégration EnergyID a été retirée, #53).

## Secrets & déploiement
- ✅ **Secrets hors dépôt** : `app/config/config.php` (`.gitignore`), conservé au
  déploiement (`git clean` sans `-x`) ; source de vérité unique.
- ✅ **Migrations versionnées** appliquées automatiquement au déploiement
  (`migrate.php`, tracé dans `schema_migrations`).
- ✅ **Contrôle config OIDC** non-bloquant au déploiement (signale champs
  manquants).

## CI / qualité
- ✅ Lint PHP `8.4`, PHPStan **niveau 6**, PHPUnit (unit + intégration
  BDD MariaDB).
- ✅ **Contrôle de syntaxe JS** (`node --check`) — comble l'absence de lint JS
  (un `\!==` parasite avait échappé à la CI en P6).

## Suivi
- La [recette HTTP](security-http-recipe.md) détaille les contrôles d'isolation
  des comptes, du périmètre Bearer et des protections HTTP.
- 🟡 Éventuel audit de pénétration externe avant ouverture réelle.
