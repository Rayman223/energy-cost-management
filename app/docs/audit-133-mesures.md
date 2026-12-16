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
