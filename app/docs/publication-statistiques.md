# Règle de publication des statistiques publiques

L’[issue #168](https://github.com/Rayman223/energy-cost-management/issues/168)
fixe la règle à appliquer aux statistiques communautaires. Le
[relevé de décembre 2026](audit-133-mesures.md#vérifications-complémentaires)
a vérifié sur des foyers fictifs le masquage sous le seuil de cinq pour une
catégorie et une série. La publication par instantanés prolonge ce contrôle
en comparant les cohortes dans le temps.

## Cadence et garanties retenues

- Publier au plus un instantané par mois, le 5 à 00 h UTC, pour le mois civil
  UTC qui vient de se terminer. Conserver la période et la date de publication
  à l’écran. Une erreur ou une donnée arrivée trop tard laisse la cellule
  indisponible pour ce mois. Une valeur publiée reste figée et peut seulement
  être masquée. Les nouvelles données et corrections alimentent les périodes
  suivantes auxquelles elles se rapportent.
- Compter les foyers qui contribuent effectivement à chaque cellule. Une cellule
  est un indicateur sur une période et un périmètre définis, y compris le pays
  ou le groupe de pays, la devise et la catégorie si ces dimensions s’appliquent.
  Exiger au moins cinq foyers pour chaque agrégat, chaque catégorie et chaque
  point de série. Conserver l’arrondi de publication et exclure les foyers
  retirés du calcul et du décompte.
- Comparer chaque cellule admissible à la dernière cellule effectivement publiée
  pour le même indicateur et le même périmètre. Accepter une cohorte identique.
  En cas de changement, exiger séparément que le nombre d’entrants et le nombre
  de sortants valent chacun zéro ou au moins cinq. Une période masquée ne
  remplace pas la référence. Le retrait d’une valeur déjà visible ne remet pas
  la référence à zéro. Garder les appartenances et les motifs de masquage en
  accès restreint.
- Évaluer conjointement les cellules et les informations qui en dépendent,
  y compris les décomptes de couverture, les totaux, le groupe « Autres », les
  comparaisons communautaires affichées après connexion, la liste des pays et
  le sitemap. Utiliser la même publication pour tous ces rendus. Masquer aussi
  les valeurs complémentaires qui permettraient de déduire une cellule masquée.
  Produire les séries à partir des points publiés, avec des trous visibles. Un
  récapitulatif construit à partir des seules valeurs publiées indique sa
  couverture partielle. Les chiffres ENTSO-E issus exclusivement de sources
  publiques et les chiffres personnels accessibles à leur foyer sont hors
  de cette règle. [U.S. Census Bureau, suppression complémentaire](https://www.census.gov/topics/business-economy/disclosure/about.html)
- Avant d’ouvrir un périmètre ou de changer son découpage, vérifier sa
  compatibilité avec les publications précédentes. Au démarrage, retirer les
  chiffres calculés en direct et commencer au premier mois civil complet après
  la bascule. Une première publication est possible après cet examen, en
  l’absence de publication comparable. Si une telle publication existe et que
  sa cohorte de référence manque, masquer la cellule candidate. Garder hors
  publication les fenêtres glissantes et les classements calculés à partir de
  données communautaires en direct jusqu’à validation d’une règle adaptée. [NIST SP 800-188, § 3.4](https://nvlpubs.nist.gov/nistpubs/SpecialPublications/NIST.SP.800-188.pdf#page=48)

Le retrait prime sur la cadence. Toute requête commencée après sa confirmation
reçoit un rendu qui masque toutes les cellules encore accessibles qui
incluent ce foyer ainsi que leurs valeurs dépendantes. Cela couvre les réponses
en cache sous le contrôle de l’instance. Les cellules masquées restent masquées
pour ces périodes et les instantanés suivants excluent le foyer tant que le
retrait est actif. Les copies déjà diffusées peuvent subsister chez des tiers.

L’objectif de disponibilité est une page consultable en permanence et un nouveau
lot mensuel lorsque des cellules sont admissibles. Afficher l’indisponibilité des
valeurs avec la même présentation pour les différents motifs. La couverture
peut rester partielle plusieurs mois. Le seuil et la stabilité de cohorte sont
des conditions de publication vérifiables. Des risques d’inférence subsistent,
notamment quand les contributions changent au sein d’une cohorte stable ou quand
les visiteurs disposent de données externes. [NIST SP 800-188, § 3.4](https://nvlpubs.nist.gov/nistpubs/SpecialPublications/NIST.SP.800-188.pdf#page=48)

## Comparaison sur des cohortes fictives

Les plages désignent des identifiants fictifs de foyers éligibles, bornes
incluses. Chacune des trois lignes représente un indicateur suivi sur quatre
mois. L’exercice évalue uniquement l’admissibilité et la disponibilité des
cellules. Les chiffres donnent donc la couverture maximale avant examen des
valeurs et de leurs dépendances. Aucun relevé ni montant réel n’est utilisé.

| Indicateur | Janvier | Février | Mars | Avril |
| --- | --- | --- | --- | --- |
| Agrégat | 1–12 | 1–12 | 1–11 | 1–7 et 13–17 |
| Catégorie | 1–6 | 1–5 | 1–4 | 1–5 |
| Point de série | 1–4 | 1–5 | 1–10 | 1–10 |

Chaque option applique d’abord le seuil de cinq foyers. Le tableau compte les
cellules disponibles au 5 mai sur les quatre mois observés. Pour l’option
trimestrielle, les trois mois d’un trimestre sont examinés en ordre chronologique
lors du lot suivant le trimestre, le 5 du mois. La comparaison de cadence est
faite sans retrait. Le retrait fait l’objet d’un scénario distinct.

| Option | Agrégat sur 4 | Catégorie sur 4 | Série sur 4 | Total sur 12 |
| --- | ---: | ---: | ---: | ---: |
| Cadence mensuelle, seuil seul | 4 | 3 | 3 | 10 |
| Cadence mensuelle, cohorte strictement identique après la première publication | 2 | 1 | 1 | 4 |
| Cadence mensuelle, changements de cohorte par groupes d’au moins cinq | 3 | 1 | 3 | 7 |
| Cadence trimestrielle, mêmes changements minimaux | 2 | 1 | 2 | 5 |
| Cadence mensuelle, changements minimaux, agrégat seul | 3 | 0 | 0 | 3 |

Avec la règle mensuelle retenue, l’agrégat de mars est masqué et celui d’avril
passe avec cinq entrées et cinq sorties par rapport à février. La catégorie
reste en retrait à partir de février. Pour la série, janvier est absent et les
trois points suivants sont admissibles. La cadence trimestrielle reporte le
premier examen de janvier d’environ deux mois et celui d’avril au 5 juillet.
Elle ne change pas les critères d’admissibilité par mois.

Dans le scénario de retrait, le foyer 6 se retire le 7 mars après le deuxième
lot mensuel. Trois des quatre cellules alors visibles le contiennent. Le
masquage immédiat laisse visible le point de série de février. Un instantané
servi jusqu’au lot suivant sans invalidation garderait les trois cellules
concernées visibles pendant 29 jours. Le masquage des valeurs dépendantes peut
réduire davantage la couverture.

## Application et exploitation

- La migration enregistre la bascule et ouvre la première période au premier
  jour du mois suivant. Le site affiche l’état indisponible jusqu’au premier
  lot admissible. Les tarifs et modes de contrat sont ceux en vigueur le
  dernier jour du mois publié.
- La tâche `statistics-publication` de l’ordonnanceur interne utilise le créneau
  UTC. Sur une instance équipée de son propre cron, exécuter
  `php app/scripts/run_scheduled_task.php statistics-publication` le 5 à 00 h
  dans un calendrier UTC. Un lot manqué ou mis en pause reste indisponible pour
  la période. Le journal de la tâche est `logs/statistics-publication.log`.
- Les consommations communautaires sont les moyennes des variations observées
  entre relevés du même mois. Le graphique électrique réutilise le point déjà
  publié pour chaque mois. La courbe personnelle garde les différences entre
  relevés successifs, même lorsqu’un seul relevé est saisi par mois. La page
  indique les deux méthodes de calcul. Le prix de marché affiche sa propre
  période d’observation.
- Le tarif privilégie la devise de référence du pays, puis la devise comptant
  le plus de foyers éligibles. Le choix reste figé après publication. Le total
  tarifaire et ses catégories sont masqués ensemble lorsqu’une catégorie compte une cohorte
  différente du total ou échoue au contrôle. Les deux modes de contrat doivent
  être admissibles pour afficher la répartition. Le groupe « Autres » reste
  indisponible avec ce découpage.
- Un retrait depuis le compte, un blocage ou un effacement masque les cellules
  liées en base dans la même transaction. Les totaux et les décomptes de
  couverture du lot sont alors masqués. Les routes concernées servent leurs
  réponses avec `Cache-Control: no-store`. Purger tout cache applicatif ou
  proxy configuré pour ces routes lors de la bascule.
- Les cohortes privées conservent des clés aléatoires pour comparer les lots.
  L’effacement d’un compte détruit la correspondance avec ces clés. Les clés
  restantes servent de référence pour les publications futures.

Les tests MariaDB couvrent les bornes UTC, le seuil exact, le rejeu, les
données tardives, le masquage complémentaire, les changements de cohorte et la
prise en compte d’un retrait pendant un lot. Ils vérifient que le retrait et
la réinscription ne rétablissent pas une cellule masquée. Acheminer tout
constat sensible via la [procédure de signalement privé](../../SECURITY.md#reporting-a-vulnerability).
