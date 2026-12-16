# Rejeu des mesures SQL de l’issue #171

Ce relevé prolonge les [mesures de la PR #152](audit-133-mesures.md#sql-sur-une-base-isolée). Le jeu de référence reconstitue la période, le nombre de foyers et la structure décrits dans la PR. Le générateur fixe les index et les tarifs, dont les valeurs d’origine ne figurent pas dans le relevé initial.

## Jeux synthétiques

Chaque registre électrique reçoit 8 761 relevés horaires, du 1er décembre 2025 à 00:00 UTC au 1er décembre 2026 à 00:00 UTC inclus. Les index augmentent de 0,25 à 0,31 kWh par heure selon le foyer. Les dates de fin des grilles sont exclusives. La référence et les variantes contrôlées répartissent les foyers à parts égales entre la Belgique et la France.

| Scénario | Foyers | Compteurs électriques | Registres électriques | Grilles fixes | Relevés électriques | Relevés gaz + eau |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Référence | 20 | 20 | 20 | 20 | 175 220 | 0 |
| 10 foyers | 10 | 10 | 10 | 10 | 87 610 | 0 |
| 80 foyers | 80 | 80 | 80 | 80 | 700 880 | 0 |
| 2 compteurs par foyer | 20 | 40 | 40 | 20 | 350 440 | 0 |
| 4 compteurs par foyer | 20 | 80 | 80 | 20 | 700 880 | 0 |
| 2 grilles par foyer | 20 | 20 | 20 | 40 | 175 220 | 0 |
| 4 grilles par foyer | 20 | 20 | 20 | 80 | 175 220 | 0 |
| Mixte | 40 | 58 | 76 | 94 | 665 836 | 13 176 |

Le jeu mixte regroupe 24 foyers BE, 12 FR et 4 NL. Parmi eux, 12 BE et 6 FR ont un second compteur électrique à deux registres, quatre grilles fixes successives, un compteur de gaz et un compteur d’eau. Les compteurs de gaz et d’eau reçoivent chacun 366 relevés quotidiens. Les quatre foyers NL exercent le cas d’une cohorte sous le seuil. Pour les jeux à deux grilles, le tarif change le 15 novembre 2026. Pour ceux à quatre grilles, il change les 8, 15 et 22 novembre.

## Méthode

- **Historique électrique.** `getHistoryPage(25, 0)` pour le premier foyer BE. Il couvre la première page et la ligne de contexte du compteur sélectionné par défaut.
- **Coût électrique.** `estimateMonthElectricity(2026, 11)` pour ce même foyer. Le calcul porte sur ses compteurs électriques et les grilles successives du mois.
- **Agrégation annuelle.** `StatisticsService::publicOverview()` sur `StatisticsRepository`, avec la fenêtre du 1er décembre 2025 inclus au 1er décembre 2026 exclu. C’est le parcours de la PR #152.
- **Aperçu publié.** `StatisticsService::published()->publicOverview()` lit l’instantané de novembre 2026 préparé par le service de publication avant la mesure. La requête des prix de marché reçoit la même fenêtre annuelle. Le rapport indique le coût de la lecture appliquée par `/stats` depuis la PR #178, hors génération de l’instantané. [PR #178](https://github.com/Rayman223/energy-cost-management/pull/178)

Le CLI vérifie les cardinalités, charge le schéma de la révision mesurée et lance `ANALYZE TABLE`. Il vérifie que l’historique a 25 lignes, que le coût est disponible et couvre le nombre de segments attendu, et que les agrégats d’usage publient les cohortes attendues. Pour chaque parcours, une connexion PDO dédiée trace un premier appel via le journal général de MariaDB. Un `EXPLAIN` par requête collectée donne les estimations de l’optimiseur. Le CLI mesure ensuite cinq appels à cache chaud avec `hrtime()`, en recréant les repositories et services à chaque appel et en laissant le journal désactivé. Les cinq réponses sont comparées à celle de la capture. L’horloge SQL de lecture est fixée au 5 décembre 2026 UTC.

Les temps couvrent le code PHP de ces appels et les allers-retours sur le socket local. L’environnement mesuré utilise PHP 8.4.28 et MariaDB 11.8.9 sous Linux x86-64, sur un AMD Ryzen 7 5700G avec un tampon InnoDB de 512 Mio. Les résultats décrivent ces fixtures synthétiques, avec des tarifs fixes et des prix de marché vides.

## Résultats

Chaque cellule donne le **nombre de requêtes · la médiane en millisecondes**. Les huit scénarios ont été mesurés sur le commit `113ced0` de `main`.

| Scénario | Historique | Coût mensuel | Agrégation annuelle | Aperçu publié |
| --- | ---: | ---: | ---: | ---: |
| Référence | 3 · 0,611 | 10 · 2,208 | 7 · 242,051 | 2 · 0,635 |
| 10 foyers | 3 · 0,530 | 10 · 2,205 | 7 · 114,887 | 2 · 0,590 |
| 80 foyers | 3 · 1,591 | 10 · 2,526 | 7 · 1 654,841 | 2 · 0,602 |
| 2 compteurs par foyer | 3 · 0,482 | 10 · 2,600 | 7 · 455,754 | 2 · 0,638 |
| 4 compteurs par foyer | 3 · 0,475 | 10 · 1,997 | 7 · 861,947 | 2 · 0,559 |
| 2 grilles par foyer | 3 · 0,494 | 16 · 2,545 | 7 · 203,673 | 2 · 0,516 |
| 4 grilles par foyer | 3 · 0,418 | 20 · 3,621 | 7 · 201,378 | 2 · 0,595 |
| Mixte | 3 · 0,439 | 20 · 3,846 | 7 · 892,468 | 2 · 0,729 |

Sur les trois parcours historiques, le relevé initial donnait **3 · 0,53 ms**, **10 · 2,19 ms** et **7 · 256,80 ms**. Le rejeu du commit `ee80870` retrouve les trois nombres de requêtes, avec des médianes de 0,458 ms, 1,736 ms et 204,709 ms sur le nouveau jeu de référence. Les temps publiés dans la PR #152 utilisent une connexion TCP locale et le rejeu utilise ses propres valeurs d’index.

### Évolution avec les objets

- **Historique.** Les trois requêtes couvrent la sélection du compteur, ses registres et la page de relevés. Le plan de la page trie une table dérivée estimée à 26 lignes et utilise l’index `uq_meter_readings`. Ajouter des compteurs au foyer élargit son parc, tandis que cet appel reste limité au compteur choisi.
- **Coût mensuel.** Avec une seule grille, le nombre reste à dix quand on ajoute des foyers ou des compteurs. Le plan du test de présence de relevés utilise `uq_meter_readings` et estime 720 lignes pour un compteur et 2 880 pour quatre. Avec deux puis quatre grilles, le calcul passe à 16 puis 20 requêtes. Les grilles et leurs lignes sont chargées en deux requêtes dans tous les cas. La ventilation par grille effectue deux lectures par borne distincte du découpage, et le journal montre que ce passage relit aussi les deux bornes du mois.
- **Agrégation annuelle.** L’appel garde sept requêtes. Le plan de l’électricité estime 184 360 lignes intermédiaires sur la référence et 735 680 à 80 foyers. Il utilise des tables temporaires et des tris pour ces agrégations. Avec 700 880 relevés dans les deux gros jeux, la médiane atteint 861,947 ms sur quatre compteurs par foyer et 1 654,841 ms à 80 foyers. Le second jeu montre une forte dispersion, de 967,656 à 2 005,546 ms. Un rejeu dédié donne 890,335 ms, de 878,741 à 915,951 ms. Cette dispersion empêche d’attribuer l’écart entre les deux gros jeux à la seule répartition des compteurs. Dans le jeu mixte, les plans gaz et eau parcourent la table des relevés de gaz et d’eau, estimée à 13 122 lignes chacun.
- **Aperçu publié.** Deux requêtes dans chacun des huit jeux. Le plan cherche la publication par mois et ses cellules via `uniq_statistics_month_cell`. La seconde requête lit les prix de marché, dont la table est vide pour ces mesures.

## Reproduire les mesures

Installer les dépendances Composer du checkout et lancer une instance MariaDB jetable. Les commandes suivantes utilisent l’authentification Unix socket avec le compte courant. Le CLI crée et supprime sa propre base pour chaque scénario. Avec l’extension PHP PCNTL, un arrêt par Ctrl+C ou SIGTERM déclenche aussi le nettoyage.

```bash
benchmark_dir=$(mktemp -d)
benchmark_user=$(id -un)
mariadb-install-db --no-defaults --datadir="$benchmark_dir/data" \
  --auth-root-authentication-method=socket --auth-root-socket-user="$benchmark_user" --skip-test-db
mariadbd --no-defaults --datadir="$benchmark_dir/data" --socket="$benchmark_dir/db.sock" \
  --pid-file="$benchmark_dir/db.pid" --log-error="$benchmark_dir/db.log" \
  --skip-networking --skip-log-bin --innodb-buffer-pool-size=512M &
```

Une fois le serveur prêt, exécuter le CLI depuis la racine du dépôt. `--scenario=reference` limite la mesure au jeu de référence. `--checkout=/chemin/vers/le/checkout` charge le code et le schéma d’une autre révision, avec ses dépendances Composer installées. Chaque variante s’exécute en série sur la même instance. Dans les nouveaux exports, le champ `source_dirty` indique si le schéma, les sources applicatives ou les fichiers Composer ont des modifications locales dans le checkout mesuré.

```bash
php app/tools/benchmark_sql.php --socket="$benchmark_dir/db.sock" --user="$benchmark_user" > mesures.json
mariadb-admin --no-defaults --socket="$benchmark_dir/db.sock" --user="$benchmark_user" shutdown
```

Le [JSON des mesures et des plans](benchmark-sql-171.json) contient les cinq temps bruts, la médiane, le min/max, les requêtes exécutées et leurs plans complets pour chaque parcours. Reprendre le même générateur, les mêmes jeux et la même instance pour une comparaison avant et après.
