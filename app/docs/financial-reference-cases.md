# Cas de référence pour les calculs financiers

## Règle d’arrondi

Les montants des lignes tarifaires sont exprimés TTC. Le calcul conserve les
montants non arrondis des lignes jusqu’au total de la sous-période tarifaire.
Le détail expose les montants des lignes à quatre décimales.

Pour chaque sous-période couverte par une grille, soit `T` la somme brute
des lignes TTC et `r` le taux de TVA de cette grille en pourcentage.

- TTC = arrondi au centime de `T`.
- HTVA = arrondi au centime de `T / (1 + r / 100)`.
- TVA = TTC arrondi − HTVA arrondi, exprimée au centime.

Au demi-centime, l’arrondi s’éloigne de zéro. À 21 %, 10,035 € TTC brut
donnent 10,04 € TTC, 8,29 € HTVA et 1,75 € de TVA. Un crédit brut de
−10,035 € donne respectivement −10,04 €, −8,29 € et −1,75 €.
Ces deux cas sont couverts par [le test de la grille unique][rounding-test].

Sur plusieurs sous-périodes, le décompte additionne leurs TTC arrondis et leurs
HTVA arrondis, puis calcule la TVA par différence entre ces deux totaux.
Chaque sous-période utilise le taux de la grille en vigueur. Lorsque les taux
diffèrent, le décompte global indique le montant de TVA sans taux unique.

## Estimations mensuelles reproductibles

Les cas du [test PHPUnit de référence][reference-test] prennent juin 2026 en UTC.
Les bascules et le repli utilisent un tarif fixe de 0,20 € TTC/kWh. La formule
dynamique applique le taux de la grille au prix spot HTVA avec un coefficient
de 1 et une marge nulle. Les grilles portent uniquement la charge d’énergie.

| Cas | Calcul de référence | TTC | HTVA | TVA |
|---|---|---:|---:|---:|
| Spot négatif | 10 kWh × −0,10 € HTVA/kWh × 1,21 | −1,21 € | −1,00 € | −0,21 € |
| Fixe puis dynamique | Au fixe à 6 %, 15 kWh × 0,20 € donnent 3,00 € TTC et 2,83 € HTVA. Au dynamique à 21 %, 15 kWh × 0,10 € × 1,21 donnent un TTC brut de 1,815 €, soit 1,82 € TTC et 1,50 € HTVA après arrondi. | 4,82 € | 4,33 € | 0,49 € |
| Dynamique puis fixe | Au dynamique à 6 %, 15 kWh × 0,10 € × 1,06 donnent 1,59 € TTC et 1,50 € HTVA. Au fixe à 21 %, 15 kWh × 0,20 € donnent 3,00 € TTC et 2,48 € HTVA. | 4,59 € | 3,98 € | 0,61 € |
| Arrondi par sous-période | Deux grilles à 21 %, chacune avec 5 kWh à 0,127 € TTC/kWh. Chaque grille donne 0,635 € TTC et 0,52479… € HTVA bruts, soit 0,64 € TTC et 0,52 € HTVA après arrondi. | 1,28 € | 1,04 € | 0,24 € |
| Prix spot absents | 10 kWh × 0,20 € TTC au tarif fournisseur à 21 %. L’estimation signale le repli. | 2,00 € | 1,65 € | 0,35 € |
| Consommation mesurée à zéro | La période contient des relevés et la grille ne comporte aucun forfait. | 0,00 € | 0,00 € | 0,00 € |

Les deux bascules ont lieu le 16 juin à minuit. Il y a 15 kWh de chaque côté
et seuls les créneaux de la grille dynamique utilisent le spot. Une nouvelle
grille au 1er juillet, à 0,90 € TTC/kWh et 10 % de TVA, est hors du calcul de
juin. Les dates de fin tarifaires suivent la [convention de fin exclue][dates].
Dans le cas d’arrondi par sous-période, un arrondi des seules sommes brutes
mensuelles donnerait 1,27 € TTC et 1,05 € HTVA.
Un mois sans relevés ne produit aucun décompte et porte le motif
`dash.reason.no_data_month`.

## Rapprocher les estimations des factures

Le cas synthétique de rapprochement facture deux lignes de 5 kWh au spot de
0,10 € HTVA/kWh et à 21 % de TVA. Le TTC brut de chaque ligne vaut 0,605 €.
La facture synthétique arrondit chaque ligne à 0,61 € pour un total de 1,22 €.
L’application arrondit la somme brute à 1,21 €. Le rapprochement affiche
un écart de **+0,01 €** (facturé moins estimé).

### Décomptes publiés

Les deux cas publics du [test PHPUnit de référence][reference-test] rejouent
les postes comparables dans le calculateur tarifaire avec les prix unitaires
publiés. Les sources donnent les quantités de la période et les montants
facturés. Un rejeu de l’indexation horaire demanderait aussi les relevés par
créneau et la formule du contrat.

| Cas | Période et postes comparés | Facturé | Estimé | Écart facturé moins estimé |
|---|---|---:|---:|---:|
| [Décompte publié par la CWaPE][cwape-invoice] | Du 6 avril 2013 au 31 mars 2014, sous-total électricité HTVA | 351,14 € | 351,11 € | +0,03 € |
| [Décompte publié par le Médiateur national de l’énergie][ombudsman-invoice] | 2018–2019, consommation en heures pleines et creuses TTC | 1 147,63 € | 1 147,59 € | +0,04 € |

Pour le décompte CWaPE, le calculateur obtient 351,11 € HTVA avec les
2 050,50 kWh relevés. La somme des lignes arrondies au centime donne 351,12 €,
soit un premier écart de +0,01 €. Pour la ligne énergie de nuit, le passage de
2 050,50 kWh relevés à 2 051 kWh affichés sur la facture fait passer le montant
de 99,80 € à 99,82 € HTVA. Ces deux ajustements reproduisent le sous-total
facturé de 351,14 €, avec un solde inexpliqué de 0,00 €.

Pour le décompte français, les 5 043 kWh en heures pleines à 0,1405 € TTC/kWh
donnent 708,54 €, comme sur la facture. Les 3 959 kWh en heures creuses à
0,1109 € TTC/kWh donnent 439,05 € contre 439,09 € facturés. Les données
publiées laissent un solde inexpliqué de +0,04 € sur les heures creuses.
Le périmètre comparé couvre uniquement la consommation TTC.

### Préparer un nouveau rapprochement

Pour chaque facture, préparer un relevé anonymisé des données utiles au rejeu.

1. Relever les bornes de la période, le fuseau, la devise et les lignes facturées
   avec leurs quantités, tarifs, taux de TVA et montants. Remplacer les références
   client et compteur par un identifiant de cas. Retirer les coordonnées,
   références bancaires et autres identifiants avant tout partage.
2. Conserver les relevés, les prix spot et les grilles en vigueur qui correspondent
   à cette période, ainsi que les paramètres de la formule fournisseur. Pour un
   contrat indexé au mois, relever la méthode de pondération employée. Si le
   fournisseur utilise un profil standard (RLP), conserver son code et les poids
   de la période afin de reproduire le prix mensuel. Voir [le guide de
   l’indexation et des profils de charge][load-profiles].
   Pour le rapprochement dynamique de l’application, isoler la part énergie.
   Pour une comparaison au décompte complet, aligner les postes de la facture
   et de l’estimation, et isoler les acomptes et régularisations.
3. Reporter les montants pour chaque périmètre comparable. Ventiler les écarts
   attribuables à l’arrondi, à la période, aux données manquantes ou aux lignes
   hors périmètre. Reporter tout solde inexpliqué. Garder le motif lorsqu’une
   période est écartée du rapprochement.

[dates]: date-bounds.md
[load-profiles]: entsoe-dynamic-prices.md#6-bis-importer-un-profil-de-charge-rlp
[rounding-test]: ../../tests/Unit/Service/TariffCalculatorServiceTest.php
[reference-test]: ../../tests/Unit/Service/FinancialReferenceTest.php
[cwape-invoice]: https://www.cwape.be/sites/default/files/cwape-documents/3184.pdf#page=234
[ombudsman-invoice]: https://www.energie-mediateur.fr/wp-content/uploads/2021/05/d2020-20961_recommandation.pdf#page=2
