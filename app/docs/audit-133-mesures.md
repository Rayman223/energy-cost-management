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
