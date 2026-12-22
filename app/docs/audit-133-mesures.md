# Mesures de l’audit #133 du 7 décembre 2026

## SQL sur une base isolée

Mesures sous PHP 8.4.28 et MariaDB 11.8.9, sur le code `ee80870`. Le jeu
synthétique comporte 20 foyers (10 BE, 10 FR), un compteur électrique, un
registre `import_t1` et une grille fixe personnelle par foyer. Chaque registre
contient un index croissant par heure du 1er décembre 2025 à 00:00 UTC au
1er décembre 2026 à 00:00 UTC inclus, soit 175 220 relevés. Les autres énergies
sont vides. Les tables ont été analysées avec `ANALYZE TABLE`.

Une première exécution a servi à relever les requêtes de chaque opération
et leurs `EXPLAIN`. Les temps ci-dessous couvrent cinq exécutions suivantes,
sur la boucle locale, journal général désactivé et objets applicatifs recréés à
chaque passage. Le cache de MariaDB était chaud.

| Opération | Requêtes observées | Médiane | Min – max |
| --- | ---: | ---: | ---: |
| Historique, 25 premières lignes d’un foyer, `getHistoryPage(25, 0)` | 3 | 0,53 ms | 0,47 – 0,64 ms |
| Coût de novembre 2026 pour un foyer, `estimateMonthElectricity(2026, 11)` | 10 | 2,19 ms | 2,10 – 2,36 ms |
| Vue annuelle, `StatisticsService::publicOverview()`, bornes explicites du jeu | 7 | 256,80 ms | 252,80 – 262,73 ms |

Le calcul mensuel utilise `uq_meter_readings` pour la plage de novembre,
estimée à 720 lignes dans le plan. L’agrégation électrique de la vue annuelle
matérialise et trie des résultats intermédiaires. Pour évaluer une optimisation,
rejouer ces trois appels sur le même jeu, puis sur un volume et un mélange
de foyers, compteurs, grilles et énergies représentatifs de l’instance visée.
Le nombre de requêtes observé sur ce jeu ne permet pas de conclure sur sa
croissance avec le nombre d’objets.

Le [rejeu de l’issue #171](benchmark-sql-171.md) publie les mesures et les plans sur huit jeux synthétiques.

## Guide kWh servi en production

Chromium 156 sous Linux a chargé `/guides/kwh-price?lang=fr` trois fois par
taille de fenêtre, avec cache navigateur vidé avant chaque visite et sans
bridage CPU ou réseau. Le navigateur a atteint le sélecteur de langue par
tabulation et l’a ouvert avec Entrée dans les six passages. Son nom dans
l’arbre d’accessibilité était « Langue ».

| Fenêtre simulée | LCP médian | Somme des scores de déplacement¹ | Transfert des 10 ressources locales |
| --- | ---: | ---: | ---: |
| 1 440 × 900 | 76 ms | 0,0217 | 37 200 octets |
| 390 × 844 | 68 ms | 0 | 37 200 octets |

¹ L’observateur additionnait les scores de déplacement de mise en page dont
`hadRecentInput` était faux, jusqu’au relevé suivant le parcours clavier.
Les journaux conservent uniquement la somme. Le calcul du CLS exige les
horodatages pour regrouper les déplacements en fenêtres et retenir le score de
la fenêtre la plus élevée. Il reste à mesurer lors du prochain relevé.
[Définition du CLS](https://web.dev/articles/cls)

Le transfert correspond à la somme de `PerformanceResourceTiming.transferSize`
pour les entrées de même origine sous `/assets/`, en-têtes compris. Sur une
seconde visite avec le cache conservé, les dix ressources ont cumulé zéro octet
transféré. La feuille de style du guide et le script de thème contrôlés
portaient `Cache-Control: max-age=14400` et un ETag. La mesure porte sur cette
page et sur la révision effectivement servie. Refaire le relevé après
déploiement et sur le tableau de bord authentifié avant de modifier le pipeline.

Les interactions clavier enregistrées par Event Timing ont atteint 32 ms au
maximum, avec un seuil d’enregistrement de 16 ms. Le p75 utilisateur de l’INP
reste à relever. PageSpeed Insights a renvoyé HTTP 429 sur mobile et ordinateur.
Un parcours avec lecteur d’écran reste à effectuer.

## Vérifications complémentaires

- **SEO et HTTPS.** Le sitemap annoncé par `robots.txt` contenait 44 URL,
  dont le guide kWh en FR et NL. Sur l’accueil et ce guide, les variantes FR
  et NL avaient chacune leur propre canonique et cinq liens de langue
  (FR, NL, EN, DE, x-default). Une visite anonyme de `/account` a abouti
  à une connexion `noindex`. L’accueil HTTPS servait HSTS avec une durée
  d’un an et un cookie de session `Secure`, `HttpOnly`, `SameSite=Lax`.
  La configuration interne du proxy et la couverture de chaque action de
  modification demandent une vérification sur un déploiement de recette.
- **Statistiques publiques.** Dans une transaction MariaDB annulée, le nombre
  de foyers fictifs participants d’un même pays est passé de 6 à 5, puis à 4
  et à 5. À 4, sa catégorie et les dix points de sa série mensuelle ont été
  masqués. Les deux sont réapparus à 5. Cette expérience vérifie le seuil
  pour chaque publication. La protection entre deux publications reste une
  décision de produit. Une cadence fixe limite les mises à jour observables
  mais laisse subsister les changements d’un seul foyer entre deux dates.
  Évaluer sur données fictives une règle de variation minimale de la cohorte,
  ses effets sur les séries et catégories et la prise en compte des retraits.
- **ENTSO-E et API.** Avec un fournisseur HTTP local, un rattrapage a échoué
  sur un 503 puis sur une publication vide. Une publication ultérieure de deux
  demi-heures a donné deux lignes en base, y compris après rejeu. Avec un
  jeton d’ingestion fictif, l’API locale a accepté un relevé de gaz et refusé
  les actions de consultation des tarifs, de modification de tarif et de
  suppression de relevé.
- **Exploitation.** Les 28 tests de déploiement, avec Docker et notifications
  simulés, ont réussi. Une réponse vide du fournisseur lors d’une passe
  planifiée de prix a produit un avertissement et un code de sortie zéro.
  Définir l’échéance acceptable par zone et vérifier la réception effective
  d’une alerte si les prix sont encore absents après cette échéance. Restent
  à vérifier sur l’instance exploitée le digest de l’image, la rétention et
  la protection du stockage externe, une restauration d’archive réelle en
  environnement isolé et le retour arrière.

## Bilan de clôture du 13 décembre 2026

Le tableau reprend les 21 points de l’[audit #133](https://github.com/Rayman223/energy-cost-management/issues/133). Pour chaque point transféré, il précise les résultats déjà obtenus et le travail repris dans l’issue de suivi.

### Sécurité, authentification et confidentialité

| Point de l’audit | Statut | Vérification ou suite |
| --- | --- | --- |
| Réponses HTTP 500/503 de l’API | Corrigé | Réponse publique générique, référence d’erreur et journalisation côté serveur. Les tests couvrent notamment les erreurs du routeur et du contrôle Basic Auth. [PR #139](https://github.com/Rayman223/energy-cost-management/pull/139) |
| Erreurs techniques des pages publiques | Corrigé | Message générique sur `/stats` et les autres routes publiques concernées, avec tests de non-divulgation. [PR #139](https://github.com/Rayman223/energy-cost-management/pull/139) |
| Propagation du blocage d’un compte | Confirmé | Le contrôle des sessions actives peut utiliser le statut en cache jusqu’à 60 secondes. Les tests couvrent la relecture du statut à l’expiration du cache. [PR #144](https://github.com/Rayman223/energy-cost-management/pull/144) |
| Panne SQL pendant le contrôle du statut | Confirmé | Le maintien de la session active lors d’une erreur de vérification est documenté et testé. [PR #144](https://github.com/Rayman223/energy-cost-management/pull/144) |
| CSP avec et sans publicité | Confirmé | Les tests vérifient les en-têtes avec et sans publicité. La validation du rendu d’AdSense et du CMP en navigateur reste à faire avant tout resserrement de la politique. [PR #144](https://github.com/Rayman223/energy-cost-management/pull/144), [issue #170](https://github.com/Rayman223/energy-cost-management/issues/170) |
| Confidentialité entre publications de `/stats` | Transféré | Le seuil de cinq foyers a été vérifié sur des catégories et séries synthétiques. La [règle de publication](publication-statistiques.md) compare les cadences, la stabilité des cohortes et le traitement des retraits sur des données fictives. Le site applique cette règle à partir des instantanés mensuels. [Issue #168](https://github.com/Rayman223/energy-cost-management/issues/168) |
| Isolation des comptes et périmètre du jeton Bearer | Transféré | L’export RGPD et les opérations ciblées d’ingestion ont été vérifiés. La matrice HTTP couvrant les lectures et mutations entre deux comptes reste à compléter. [PR #148](https://github.com/Rayman223/energy-cost-management/pull/148), [issue #170](https://github.com/Rayman223/energy-cost-management/issues/170) |
| CSRF, HTTPS et proxy | Transféré | HSTS et les attributs du cookie de session ont été observés sur l’accueil HTTPS. Le parcours de connexion mémorisée a aussi été testé avec un fournisseur OIDC local. La couverture des actions mutantes et la configuration du proxy restent à vérifier en recette. [PR #166](https://github.com/Rayman223/energy-cost-management/pull/166), [issue #170](https://github.com/Rayman223/energy-cost-management/issues/170) |

### Calculs, disponibilité et qualité

| Point de l’audit | Statut | Vérification ou suite |
| --- | --- | --- |
| Calculs financiers de référence | Transféré | La TVA affichée est réconciliée avec les totaux HTVA et TTC arrondis. Les [cas de référence synthétiques](financial-reference-cases.md) documentent la règle d’arrondi et couvrent les prix spot négatifs, les bascules tarifaires, la TVA historique et les données manquantes. Le rapprochement avec des factures réelles anonymisées reste à réaliser. [PR #151](https://github.com/Rayman223/energy-cost-management/pull/151), [issue #169](https://github.com/Rayman223/energy-cost-management/issues/169) |
| Temps et import des prix ENTSO-E | Corrigé | Les tests couvrent les changements d’heure, les résolutions de 15, 30 et 60 minutes, l’isolation par zone et le rejeu. Les publications incomplètes sont rejetées et les échecs temporaires donnent lieu à de nouvelles tentatives. [PR #146](https://github.com/Rayman223/energy-cost-management/pull/146), [PR #165](https://github.com/Rayman223/energy-cost-management/pull/165), [tests MariaDB](../../tests/Integration/DynamicPriceRepositoryDbTest.php) |
| Surveillance des crons et des intégrations externes | Transféré | Les reprises et certains échecs ont été vérifiés avec des services simulés. L’échéance de fraîcheur par zone et la réception des alertes restent à valider en exploitation. [Issue #172](https://github.com/Rayman223/energy-cost-management/issues/172) |
| Core Web Vitals | Transféré | Le LCP a été mesuré en laboratoire sur le guide kWh public. Le CLS par fenêtres de session, les mesures de terrain et le relevé sur le tableau de bord restent à compléter. [Issue #173](https://github.com/Rayman223/energy-cost-management/issues/173) |
| Profilage SQL | Transféré | Les temps, les plans et le nombre de requêtes ont été relevés sur 175 220 relevés électriques fictifs. L’effet du volume et de la diversité des foyers et des énergies reste à mesurer. [PR #152](https://github.com/Rayman223/energy-cost-management/pull/152), [issue #171](https://github.com/Rayman223/energy-cost-management/issues/171) |
| Pipeline d’assets et cache navigateur | Transféré | Les visites à froid et à chaud du guide ont fourni une mesure de transfert et de cache. Le relevé du tableau de bord reste à effectuer avant toute optimisation. [Issue #173](https://github.com/Rayman223/energy-cost-management/issues/173) |
| Contrôles JavaScript en CI | Corrigé | La CI exécute les tests d’interaction du tableau de bord et du calculateur kWh avec Node.js, en complément des contrôles de syntaxe. [PR #147](https://github.com/Rayman223/energy-cost-management/pull/147) |
| Couverture PHPUnit | Confirmé | Le relevé du 7 décembre a mesuré 86,87 % des lignes exécutables sous `app/src` et identifié des scénarios à compléter. La suite MariaDB conserve `--fail-on-skipped`. [PR #148](https://github.com/Rayman223/energy-cost-management/pull/148), [guide de contribution](../../CONTRIBUTING.md#measuring-phpunit-coverage) |
| Audit des dépendances et des images | Transféré | La CI audite le verrou Composer et Dependabot suit les références du Dockerfile. Il reste à vérifier le digest en production et à auditer les composants de l’image déployée. [PR #149](https://github.com/Rayman223/energy-cost-management/pull/149), [issue #172](https://github.com/Rayman223/energy-cost-management/issues/172) |

### Exploitation et documentation

| Point de l’audit | Statut | Vérification ou suite |
| --- | --- | --- |
| Restauration des sauvegardes | Transféré | La CI restaure une archive dans une base MariaDB isolée et vérifie l’intégrité, les permissions et la rétention. L’exercice sur une archive réelle et la vérification du stockage externe restent à réaliser. [PR #150](https://github.com/Rayman223/energy-cost-management/pull/150), [issue #172](https://github.com/Rayman223/energy-cost-management/issues/172) |
| Observabilité, déploiement et retour arrière | Transféré | Les 28 tests d’exploitation du relevé s’appuient sur des services simulés. Les contrôles de l’instance exploitée et le retour arrière en recette restent à documenter. [Issue #172](https://github.com/Rayman223/energy-cost-management/issues/172) |
| Documentation de sécurité | Corrigé | La documentation décrit la CSP appliquée, le délai de relecture du statut et le comportement lors d’une panne SQL. [PR #144](https://github.com/Rayman223/energy-cost-management/pull/144), [revue de sécurité](security-review.md) |
| SEO et accessibilité du site servi | Transféré | Les contrôles publics ont couvert le sitemap, les canoniques et variantes de langue de l’accueil et du guide, le noindex de la connexion et un parcours clavier du guide. Les parcours critiques et le lecteur d’écran restent à vérifier. [Issue #173](https://github.com/Rayman223/energy-cost-management/issues/173) |

Les suites de non-régression des PR #139 et #144 couvrent les correctifs de
sécurité livrés. Les constats sensibles suivent la [procédure de signalement privé](../../SECURITY.md).
Les mesures SQL et web ci-dessus servent de références pour comparer toute
optimisation sur un périmètre et avec un protocole comparables. Les vérifications
qui nécessitent un déploiement de recette, l’instance exploitée ou des données
de terrain sont rattachées aux issues de suivi.

## Suivi web #173 du 16 décembre 2026

Les contrôles publics ont porté sur `https://energy-cost.eu`, à la révision
`103967407b2f0fd80d5cadca5e0a8cc4db6ad880` indiquée par
`X-Energy-Cost-Revision`.

### Guide kWh à froid et à chaud

Chromium 156.0.8078.79 sous Linux, en mode headless, a ouvert
`/guides/kwh-price?lang=fr` trois fois à froid puis à chaud pour chaque
fenêtre de test, sans bridage CPU ni réseau. La fenêtre mobile utilise
l’émulation d’écran à un facteur d’échelle de 1 et de saisie tactile sur le
même ordinateur. Avant chaque paire, vider le cache HTTP avec
`Network.clearBrowserCache`. Entre les deux visites, revenir à une page
blanche et rouvrir le guide sans vider le cache.

Installer les observateurs `PerformanceObserver` avant la navigation.
Attendre cinq secondes après le chargement, faire défiler jusqu’au bouton
« Essayer avec l’exemple », puis le cliquer sur ordinateur ou le toucher
en mode mobile. Contrôler que le résultat affiche 0,303 €/kWh TTC et
relever les mesures deux secondes après l’activation.

| Fenêtre | Cache | LCP en ms | CLS | Latences observées en ms (3 visites) | Transfert estimé des assets en octets | Plus longue durée d’un asset en ms |
| --- | --- | ---: | ---: | --- | ---: | ---: |
| 1 440 × 900 | Froid | 136 (92 à 220) | 0,0408 (0,0147 à 0,0457) | 24, 24, 24 | 39 064 | 53,0 (44,8 à 63,5) |
| 1 440 × 900 | Chaud | 76 (72 à 96) | 0,0408 à chaque visite | 24, 16, non mesurée | 0 | 21,2 (17,4 à 24,4) |
| 390 × 844 | Froid | 128 (116 à 172) | 0 | 32, 24, 24 | 39 064 | 33,8 (31,4 à 96,8) |
| 390 × 844 | Chaud | 100 (80 à 116) | 0 | 24, 32, 32 | 0 | 13,1 (12,2 à 13,8) |

Les valeurs agrégées donnent la médiane. Les bornes indiquent le minimum
et le maximum quand ils diffèrent.
Le LCP reprend le dernier `startTime` observé pour
`largest-contentful-paint`. Pour le CLS, ignorer les entrées `layout-shift`
avec `hadRecentInput`, regrouper les autres avec moins d’une seconde entre
deux entrées et moins de cinq secondes depuis le début de la fenêtre, puis
retenir la somme maximale. Pour chaque activation, retenir la durée maximale des événements
ayant le même `interactionId`. Le seuil d’Event Timing est de 16 ms. Sur
une visite à chaud, le navigateur comptait bien l’interaction sans exposer
d’entrée au seuil choisi. Ces latences décrivent une activation du
calculateur par visite. [Méthode CLS](https://web.dev/articles/cls) ·
[Méthode INP](https://web.dev/articles/inp)

Les onze ressources de même origine sous `/assets/` sont présentes à
chaque visite. Le transfert estimé additionne les valeurs de `transferSize`.
À froid, les corps de réponse encodés totalisent 35 764 octets. Chromium
ajoute un forfait de 300 octets par réponse pour représenter ses en-têtes,
soit 39 064 octets estimés. La durée par ressource est
`responseEnd - startTime`, y compris quand le cache sert la réponse.
Les onze ressources ont été servies depuis le cache à chaque visite à chaud.
[Définition de transferSize](https://w3c.github.io/resource-timing/#dom-performanceresourcetiming-transfersize)

| Ressource sous `/assets/` | Octets estimés à froid | Ordinateur froid / chaud en ms | Mobile froid / chaud en ms |
| --- | ---: | ---: | ---: |
| `css/guides.css` | 1 417 | 33,4 / 5,7 | 16,4 / 6,0 |
| `css/header-nav.css` | 1 862 | 16,5 / 4,5 | 15,4 / 3,8 |
| `css/lang-switcher.css` | 1 339 | 22,5 / 5,8 | 15,9 / 5,9 |
| `css/legal.css` | 701 | 20,4 / 5,6 | 15,7 / 5,2 |
| `css/page-standalone.css` | 609 | 21,3 / 4,8 | 14,5 / 4,9 |
| `css/tokens.css` | 2 288 | 15,9 / 4,3 | 13,6 / 3,7 |
| `img/icon-192.png` | 26 606 | 16,6 / 1,1 | 15,8 / 1,3 |
| `js/kwh-calculator.js` | 1 565 | 52,7 / 21,2 | 33,5 / 13,1 |
| `js/lang-switcher.js` | 815 | 48,1 / 16,0 | 33,8 / 11,1 |
| `js/theme-init.js` | 725 | 32,7 / 3,5 | 18,1 / 5,0 |
| `js/theme.js` | 1 137 | 53,0 / 15,2 | 32,5 / 10,8 |

Les durées par ressource sont les médianes de trois visites. Hors
`/assets/`, le manifeste et la feuille de style de `fonts.googleapis.com`
affichent un `transferSize` respectif de 559 et 997 octets à froid, puis
zéro à chaud.
Leurs durées médianes à froid et à chaud étaient de 48,5 et 1,0 ms sur
ordinateur, de 42,1 et 1,5 ms sur mobile pour le manifeste, et de 33,5 et
3,5 ms sur ordinateur, de 32,7 et 3,4 ms sur mobile pour la feuille de style.

L’API PageSpeed Insights a renvoyé HTTP 429 (quota journalier) pour le guide
et pour l’origine, sur les deux profils. Les p75 de terrain du LCP, du CLS et
de l’INP restent indisponibles pour ce relevé. La matrice du tableau de bord
authentifié reste à exécuter avec un compte de test.

### Référencement en production

- L’accueil et le guide ont renvoyé HTTP 200 pour chacune des variantes FR,
  NL, EN et DE. Chacune déclare son propre canonique et le même ensemble
  de liens `hreflang` réciproques. `x-default` pointe sur l’URL sans
  paramètre, qui sert le français à un visiteur anonyme sans préférence.
- `robots.txt` annonce `https://energy-cost.eu/sitemap.xml`. Le sitemap
  XML contient 44 URL HTTPS distinctes du domaine, dont les quatre variantes
  de l’accueil et du guide. Chacune répond HTTP 200, déclare son propre
  canonique et ne comporte pas de directive `noindex`. Les routes privées
  sont absentes du sitemap.
- En visite anonyme, le compte, les relevés, les compteurs, les tarifs,
  les régularisations, les acomptes et les batteries redirigent en HTTP 302
  vers `/login` en préservant la destination. La connexion répond HTTP 200
  avec `<meta name="robots" content="noindex, follow">`. Le `Disallow`
  sur `/login` empêche les robots qui le respectent de lire ce `noindex`.
  La vérification du HTML authentifié des relevés et du tableau de bord à
  la racine reste à faire.
  [Conditions d’application de noindex](https://developers.google.com/search/docs/crawling-indexing/block-indexing)

### Parcours clavier et lecteur d’écran

Parcours sur Firefox 153.7.0esr et Orca 48.1 sous Linux, à partir de
tabulations et activations au clavier et du journal de sortie vocale d’Orca.

| Parcours | Comportement observé ou contrôle restant |
| --- | --- |
| Guide kWh | Orca annonce les libellés, le caractère obligatoire des champs et l’instruction de format. Entrée sur « Essayer avec l’exemple » déclenche l’annonce du résultat, et Tab atteint le lien vers l’application. Après avoir vidé la consommation et relancé le calcul, le focus revient au champ et Orca annonce la consigne de correction. Avant toute validation, Orca annonce déjà les champs obligatoires vides comme des saisies non valables. Vérifier si cette annonce peut être différée jusqu’à la première validation. |
| Connexion | La tabulation atteint « Mémoriser la connexion » puis les boutons des fournisseurs. Orca annonce les deux états de la case lorsqu’on la bascule avec Espace et lit les noms des boutons Google et Discord. Entrée sur Google ouvre l’écran du fournisseur, où Orca annonce le champ d’identification. Le retour après authentification reste à vérifier. |
| Relevés | En attente d’un compte de test. Vérifier les libellés, les retours du formulaire et la lecture de l’historique, y compris la pagination. |
| Tableau de bord | En attente d’un compte de test. Vérifier les commandes de changement de période, la conservation du focus et l’annonce des résultats et graphiques. |

## Suivi authentifié #173 du 17 décembre 2026

Les parcours authentifiés ont été rejoués sur la révision `ddf4100` en recette
locale, avec FrankenPHP 1.13.6, PHP 8.4.28 et MariaDB 11.8.9. Les vérifications
authentifiées sur energy-cost.eu restent à faire avec un compte de test dédié.

Reprendre le frontal HTTPS de la [recette #170](security-http-recipe.md)
et créer le compte fictif `recipe-a` sur une base vide avec
[`security_fixture.php`](../../tests/Deployment/security_fixture.php).
Lancer le [fournisseur OIDC de test](../../tests/Deployment/security_oidc.py)
sur la boucle locale avec l'URL de retour HTTPS de la recette. Dans la copie
temporaire du fournisseur utilisée pour cet audit, la route `/authorize`
utilise `recipe-a` par défaut si l'en-tête `X-Recipe-Subject` est absent.
Le navigateur peut ainsi passer par le bouton de connexion et suivre le
retour OIDC. Sélectionner le français pour ce compte.

Importer les index fictifs dans ce compte à partir du 1er octobre 2026 à
12 h UTC. Le jeu comporte 76 index électriques quotidiens sur `import_t1`,
à partir de 2 000 kWh avec un pas de 9 kWh. Le gaz, l'eau et la batterie
ont chacun 11 index hebdomadaires. Les valeurs de départ et les pas sont
respectivement de 1 000 et 6 m³, 500 et 2 m³, et 250 et 3 kWh pour la charge.
La grille électrique de la fixture fournit une ligne énergie de 0,10 €/kWh.

### Tableau de bord à froid et à chaud

Chromium 156.0.8078.79 sous Linux, en mode headless, a ouvert le tableau de
bord en français. Comme pour le guide, mesurer trois paires froid/chaud
par fenêtre, sans bridage CPU ni réseau. La fenêtre mobile émule la saisie
tactile avec un facteur d'échelle de 1. Vider le cache HTTP avant chaque
paire, conserver la session et repasser par une page blanche avant la
visite à chaud.

Installer les observateurs avant la navigation et relever le LCP cinq
secondes après le chargement, avec le panneau annuel initial sélectionné.
Ouvrir ensuite le panneau Électricité depuis le script, centrer « Mois
précédent », attendre 350 ms et activer le bouton d'un clic ou d'un toucher.
Relever les mesures deux secondes après l'activation. Lors du relevé de
décembre 2026, le panneau a affiché novembre 2026 et 27,00 € pour l'énergie.
Pour une campagne ultérieure, décaler les dates du jeu de façon à couvrir
le mois courant et son précédent. Le CLS couvre les déplacements sans
saisie récente jusqu'à ce relevé et utilise la fenêtre de score maximal
selon la méthode du guide. Event Timing regroupe les événements par
`interactionId` avec un seuil de 16 ms. Les résultats d'interaction
couvrent une activation par visite. Ils décrivent sa latence dans le
navigateur. La vérification du montant est un contrôle distinct de la
réponse asynchrone.

| Fenêtre | Cache | LCP en ms | CLS | Latences observées en ms (3 visites) | Transfert estimé sous `/assets/` en octets | Plus longue durée d'un asset local en ms |
| --- | --- | ---: | ---: | --- | ---: | ---: |
| 1 440 × 900 | Froid | 92 (92 à 140) | 1,3976 | 24, 24, 24 | 152 772 | 21,3 (20,6 à 23,9) |
| 1 440 × 900 | Chaud | 88 (88 à 92) | 1,3976 | 32, 32, 24 | 152 772 | 22,6 (20,1 à 23,5) |
| 390 × 844 | Froid | 108 (104 à 120) | 0 | 64, 64, 64 | 152 772 | 21,1 (20,1 à 27,0) |
| 390 × 844 | Chaud | 84 | 0 | 64, 64, 64 | 152 772 | 19,5 (18,0 à 20,7) |

Les valeurs agrégées donnent la médiane et, quand elles diffèrent, les
bornes. Le CLS sur ordinateur provient de deux déplacements pendant le
chargement initial, avant l'ouverture du panneau Électricité. Les quinze
assets locaux ont eu un transfert estimé non nul à chaque visite, y compris
après conservation du cache. Le frontal de recette sert ces ressources avec
sa propre configuration. Le comportement du cache de production reste à
mesurer sur le tableau de bord authentifié.

| Ressource sous `/assets/` | Octets estimés, froid et chaud | Ordinateur froid / chaud en ms | Mobile froid / chaud en ms |
| --- | ---: | ---: | ---: |
| `css/app-header.css` | 2 057 | 6,8 / 4,6 | 7,6 / 4,7 |
| `css/dashboard-overview.css` | 2 457 | 5,5 / 4,5 | 6,7 / 6,3 |
| `css/dashboard.css` | 23 000 | 6,4 / 6,0 | 6,1 / 6,2 |
| `css/header-nav.css` | 5 758 | 5,8 / 5,6 | 6,6 / 5,9 |
| `css/lang-switcher.css` | 2 461 | 4,9 / 5,0 | 5,8 / 4,9 |
| `css/tokens.css` | 5 142 | 6,2 / 5,2 | 6,3 / 5,5 |
| `img/icon-192.png` | 26 606 | 2,4 / 2,0 | 2,9 / 2,2 |
| `js/dashboard.js` | 68 625 | 21,3 / 22,6 | 21,1 / 19,5 |
| `js/header-nav.js` | 3 087 | 20,0 / 20,0 | 20,1 / 18,0 |
| `js/header.js` | 2 755 | 20,2 / 21,5 | 18,2 / 19,0 |
| `js/lang-switcher.js` | 1 255 | 20,2 / 20,2 | 16,9 / 18,4 |
| `js/tabs.js` | 2 230 | 20,6 / 21,8 | 17,2 / 18,7 |
| `js/theme-init.js` | 987 | 6,1 / 5,9 | 6,6 / 6,2 |
| `js/theme.js` | 2 229 | 10,6 / 9,5 | 10,2 / 10,2 |
| `js/tz.js` | 4 123 | 18,7 / 20,8 | 19,4 / 18,6 |

Les tailles reprennent `transferSize` et les durées sont les médianes de
`responseEnd - startTime`. Le relevé des assets exclut les réponses JSON
des API du tableau de bord. Hors de `/assets/`, le manifeste a
transféré 943 octets par visite, avec des durées froid/chaud de 7,8 / 2,5 ms
sur ordinateur et 6,8 / 3,3 ms sur mobile. Chart.js depuis jsDelivr et la
feuille de style Google Fonts ont transféré respectivement 60 488 et 997
octets à froid et zéro à chaud. Leurs durées froid/chaud étaient de
24,7 / 11,1 ms et 17,4 / 4,1 ms sur ordinateur, et de 26,3 / 13,6 ms et
19,9 / 3,4 ms sur mobile.

### Données de terrain et référencement

- PageSpeed Insights a renvoyé HTTP 429 (`rateLimitExceeded`) pour le guide
  et l'origine sur les deux profils. Les p75 LCP, CLS et INP restent
  indisponibles pour ce relevé. Une mesure de terrain de la racine publique
  ou de l'origine ne permet pas d'isoler le tableau de bord authentifié.
  [Méthodologie CrUX](https://developer.chrome.com/docs/crux/methodology/)
- En production, la révision `1039674` servait toujours l'accueil et le
  guide relevés le 16 décembre. Leurs variantes FR, NL, EN et DE ont de
  nouveau renvoyé HTTP 200 avec leur canonique et leurs `hreflang`
  réciproques. Les 44 URL du sitemap étaient distinctes, accessibles et
  canoniques. Les chemins privés étaient absents. Hors session,
  `/meter-readings` redirigeait vers une page de connexion `noindex`
  en conservant la destination.
- En recette, `/` a renvoyé HTTP 200 avec un canonique public et
  `index, follow` hors session. En session, `/` et `/meter-readings`
  ont renvoyé HTTP 200 avec `noindex, follow` dans le HTML et aucun
  canonique. Hors session, `/meter-readings` a renvoyé HTTP 302 vers la
  connexion avec la destination d'origine. Le contrôle livré ici
  pour les pages en session porte sur la recette locale.

### Parcours clavier et lecteur d'écran en recette

Parcours en français avec Firefox 153.7.0esr et Orca 48.1 sous Linux.
Les observations de lecture viennent du journal de sortie vocale d'Orca.
Les contrôles publics du guide et de la connexion figurent dans le relevé
du 16 décembre.

| Parcours | Résultat observé |
| --- | --- |
| Retour de connexion | Depuis `/meter-readings` hors session, Tab a atteint « Mémoriser la connexion » puis le bouton du fournisseur de recette. Entrée a déclenché le flux OIDC et la session est revenue à la saisie des index. Orca a annoncé le titre et les points de repère de la page. Le focus était sur le document et la première tabulation a atteint le lien d'accueil. |
| Relevés, contrôle de saisie | Orca a lu « Import T1 » et les autres libellés d'index. Entrée sur « Enregistrer » sans index a annoncé la consigne de renseigner la date et au moins un index. Le bouton a conservé le focus. |
| Relevés, enregistrement réussi | Après saisie de 2 700 kWh dans « Import T1 », le formulaire a affiché « Enregistré. » et l'historique est passé à 77 lignes. Le focus est revenu au document. Orca a annoncé « Page 1 / 4 (77 relevés) » sans lire le message de confirmation dans ce passage. |
| Historique des relevés | Tab a atteint le groupe « Électricité Historique des relevés ». Orca a lu les en-têtes et les données de la première page, dont le nouvel index de 2 700 kWh. Après Entrée sur « Suivant », Orca a annoncé « Page 2 / 4 (77 relevés) » et le bouton a conservé le focus. |
| Tableau de bord, panneaux et période | Tab a atteint « Rapport annuel global ». Début a sélectionné le panneau « Électricité » et Orca a lu son résumé de consommation et de coût. Entrée sur « Mois précédent » a conservé le focus et affiché « Novembre 2026 » et 27,00 €. Orca n'a annoncé ni la nouvelle période ni le montant pendant la mise à jour. |
| Tableau de bord, graphique | Tab a atteint les boutons « 30J » et « 1 AN ». Après activation de « 1 AN », la lecture a poursuivi vers le bas de page sans restituer les valeurs du graphique. Le tracé électrique sur 30 jours était rendu dans un `canvas` sans nom accessible ni contenu de remplacement. |

Les obstacles relevés pour un correctif sont la perte de focus et
l'annonce manquante après une saisie réussie, la mise à jour silencieuse
de la période et du coût, et l'accès aux valeurs du graphique. Le retour
après connexion avec un fournisseur de production reste à vérifier.

## Contre-vérification de l’accessibilité #187 du 20 décembre 2026

Recette HTTPS locale avec le compte fictif et les données du 17 décembre
décrits ci-dessus. Firefox ESR 153.7.0 et Orca 48.1 sous Linux, en français.
Les citations proviennent du journal de sortie vocale d’Orca. Les contrôles
du focus utilisent également l’élément actif du navigateur.

| Parcours au clavier | Résultat observé |
| --- | --- |
| Saisir 2 700 kWh dans Import T1 puis activer Enregistrer avec Entrée | Le nombre de relevés passe de 76 à 77. Le focus reste sur Enregistrer. Orca annonce « ✓ Enregistré. » une fois, sans annonce de pagination concurrente. |
| Atteindre Suivant dans l’historique et appuyer sur Entrée | Orca annonce « Page 2 / 4 (77 relevés) ». Le focus reste sur Suivant. |
| Ouvrir le panneau Électricité et activer Mois précédent | Le focus reste sur la commande. Orca annonce « Électricité — Novembre 2026. Coût estimé · 27,00 € ». Deux allers-retours supplémentaires annoncent aussi décembre depuis le cache, puis novembre. |
| Choisir 1 an, atteindre Afficher les données du graphique, ouvrir avec Espace et lire le tableau | Orca lit les en-têtes en kWh, octobre comme mois partiel, 274,5 pour son import T1, puis novembre et 270 pour son import T1. Les zéros d’injection sont lus. |

Lors du premier essai, le journal indiquait qu’Orca filtrait des événements
d’insertion rapprochés pendant le rendu de l’historique ou des coûts.
L’actualisation de l’horloge pouvait aussi précéder immédiatement l’annonce.
La confirmation est donc différée après le rendu et tient compte du dernier
changement de seconde. La pagination n’annonce que les navigations explicites.
Si une fermeture réelle désactive le bouton encore focalisé, la date reçoit
le focus pour permettre de choisir un relevé antérieur à la fermeture.

Les tableaux conservent les zéros numériques agrégés par le serveur. Pour
les imports et injections, un zéro agrégé ne garantit pas qu’un index a été
relevé ce jour-là. Le client ne transforme plus les volumes manquants ou
les composantes d’injection absentes en zéro. Une valeur indisponible reste
distincte d’une mesure nulle dans les séries et le tableau.

### Vérifications complémentaires et limites

Chromium a exercé les quatre formulaires et les trois panneaux de coût
en français, anglais, néerlandais et allemand, dans les deux thèmes.
Les contrôles ont inclus les boutons de période, les tableaux dépliants,
le changement de thème, le blocage de Chart.js et, en français, des POST
ralentis avec erreur simulée, activations répétées et déplacement du focus.
La recette n’a qu’une cible par type. Pour le contrôle des sélecteurs,
une seconde option désactivée a été ajoutée au DOM du navigateur.

La fenêtre mobile de Chromium ne valide pas TalkBack. Sur Android, reprendre
les trois parcours avec TalkBack et un compte de recette dédié, vérifier
l’annonce unique après double toucher, le retour au mois courant, puis
l’ouverture et la lecture par ligne et colonne des trois tableaux, y compris
en défilement horizontal. Refaire le contrôle avec les deux thèmes et les
autres langues. Les parcours authentifiés en production restent à vérifier
séparément avec des données de test. Aucune conformité WCAG globale ne
peut être déduite de ces observations.
