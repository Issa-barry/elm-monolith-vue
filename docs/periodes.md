# Filtres de période — convention obligatoire

Décision : [ADR 0057](adr/0057-standard-unique-des-periodes.md). Audit initial :
[audit-filtres-periodes.md](audit-filtres-periodes.md).

> Une seule définition des périodes, un seul moteur de calcul côté Laravel, une validation commune et
> une utilisation uniforme par tous les modules. Les interfaces transmettent une période ; elles ne
> calculent jamais ses bornes.

Cette règle s'applique à tous les développeurs et à tous les agents IA, pour tout nouvel écran et toute
évolution d'un filtre existant. Une dérogation doit être justifiée (voir « Dérogations »).

## 1. Deux modes, un seul objet

| Mode | Paramètres envoyés | Exemple |
| --- | --- | --- |
| Période rapide | `periode=<clé>` | `GET /backoffice/ventes?periode=ce_mois` |
| Intervalle personnalisé (« Du » / « Au ») | `date_debut=AAAA-MM-JJ&date_fin=AAAA-MM-JJ` | `GET /backoffice/ventes?date_debut=2026-11-01&date_fin=2026-11-04` |

Les deux modes produisent le même objet `App\Support\Periodes\Periode` (clé, début, fin).

### Périodes rapides

| Libellé | Clé | Bornes |
| --- | --- | --- |
| Aujourd'hui | `aujourd_hui` | jour en cours |
| Hier | `hier` | veille |
| Cette semaine | `cette_semaine` | lundi → dimanche |
| Semaine dernière | `semaine_precedente` | lundi → dimanche de la semaine précédente |
| Ce mois | `ce_mois` | 1er → dernier jour du mois |
| Mois dernier | `mois_precedent` | mois précédent (jamais de débordement un 29, 30 ou 31) |
| Cette année | `cette_annee` | 1er janvier → 31 décembre |
| Année dernière | `annee_precedente` | année précédente |
| Toutes les périodes | `tout` | aucune borne |
| Date précise | `date_precise` | une journée : `date_debut` = `date_fin` (voir ci-dessous) |
| Période personnalisée | `personnalisee` | `date_debut` → `date_fin` (aujourd'hui si vide) |

`tout` (et non `toutes`) est la clé déjà publiée dans l'API et le front Nuxt : elle ne change pas.

**Date précise** (`Periode::DATE_PRECISE`, 13/11/2026, [ADR 0063](adr/0063-rapport-activite-par-agence.md)) :
ce n'est **pas un troisième mode**. L'écran affiche un seul calendrier et envoie la même date en
`date_debut` et `date_fin` (mode « Du / Au ») ; jamais `periode=date_precise` (refusé : « Période
inconnue. »). Le serveur renvoie la clé `date_precise` au filtre quand les deux dates saisies sont
identiques (`cleAffichee()`, `valeursFiltre($parametre, $cles)`, `pourFront($cles)`). Une date de début
seule (fin ouverte) n'est jamais une date précise. Hors `STANDARD` : proposée seulement par les écrans
qui la listent (aujourd'hui les rapports, `RapportPerimetreResolver::PERIODES`).

Extension réservée aux tableaux de bord (ventes et commissions) : `t1`–`t4` (trimestres) et `s1`,
`s2` (semestres) de l'année en cours (`Periode::TRIMESTRES_SEMESTRES`). Choix complets des deux
tableaux de bord (23/11/2026) : `Periode::TABLEAU_DE_BORD` = `STANDARD` (dates libres comprises) +
trimestres et semestres. Un seul filtre par tableau de bord (`SelecteurPeriode.vue`) pilote toutes
les cartes et tous les graphiques ; le découpage du graphique (un jour par barre jusqu'à 31 jours, un
mois au-delà, jamais après aujourd'hui) est calculé par `TranchesPeriode`.

**Période de comparaison** (22/11/2026, Stat-Commissions) : `$periode->precedente()`
renvoie la période qui précède, de même durée — autant de mois pour une période en mois entiers
(« Ce mois » → mois précédent, T1 → T4 de l'année précédente, « Cette année » → année précédente),
autant de jours sinon (semaine, jour, dates libres). Une période **en cours** n'est comparée qu'à la
même durée écoulée : « Ce mois » au 22 → du 1er au 22 du mois précédent (78 jours de T3 → 78 jours
de T2), arrêtée à la fin de la période précédente si elle est plus courte (31 mars → février entier).
`null` pour « Toutes les périodes » et une période pas encore commencée. Comme toute borne, elle se
calcule uniquement ici.

Anciennes clés encore acceptées (liens et vues enregistrées) : `today`, `week`, `month`, `all`,
`semaine_derniere`, `mois_dernier`, et `date_from`/`date_to` pour les dates. Ne plus les produire.

## 2. Règles

1. **Un seul calculateur** : `Periode::rapide()` / `Periode::depuisRequeteValidee()`. Aucun contrôleur,
   service ou composant front ne calcule ses propres bornes.
2. **Fuseau** : celui de l'application (`config/app.php`, `UTC` = heure de Conakry, sans heure d'été).
3. **Dates incluses** : du 1er au 4 novembre = toutes les opérations du 4 novembre jusqu'à 23:59:59.
4. **Date de début obligatoire, fin facultative** (décision du 10/11/2026) : sans `date_fin`, la période va
   jusqu'à aujourd'hui (résolu par le serveur, jamais par le navigateur) ; une date de début dans le futur
   sans date de fin est refusée (« Sans date de fin, la date de début ne peut pas dépasser aujourd'hui. »).
   Une date de fin seule est refusée. `date_fin` ≥ `date_debut`. La fin ouverte est renvoyée vide au
   filtre (`valeursFiltre()`) : une vue enregistrée suit le jour courant.
5. **Exclusivité** : `periode` et des dates ensemble sont refusés (« Choisissez une période ou des
   dates, pas les deux »). Exception tolérée : une clé sans effet (`tout`, `all`, `personnalisee`)
   envoyée avec des dates est retirée avant validation.
6. **Erreur explicite, jamais de repli silencieux** : back-office → retour à la page avec le message
   sous le champ (`errors.date_fin`…) ; API → 422.
7. **Bornes SQL semi-ouvertes** : `colonne >= début` et `colonne < lendemain 00:00`
   (`Periode::appliquer()`), sans `whereDate`/`whereMonth`/`whereYear` sur la colonne, pour garder
   l'index et ignorer les microsecondes. Colonne `DATE` (ex. `date_depense`) : `colonneDate: true`.
8. **Même résolution partout** : liste, statistiques, exports Excel/CSV et impression d'un écran
   appellent la même méthode avec la même requête.
9. **Défaut propre à l'écran** : sans choix, chaque écran garde son défaut (Factures `ce_mois`,
   tableaux de bord des ventes et des commissions `ce_mois`, rapport d'activité `aujourd_hui`,
   autres listes `tout`).
10. **Périodes métier à part** : quinzaines P1/P2, mois comptable et périodes de paie ne passent pas
    par `Periode` (voir § 5).

## 3. Utilisation

### Backend

```php
use App\Support\Periodes\Periode;

$periode = Periode::depuisRequeteValidee($request);              // défaut « Toutes les périodes »
$periode = Periode::depuisRequeteValidee($request, 'ce_mois');   // autre défaut
$periode->appliquer($query, 'created_at');                       // colonne datetime
$periode->appliquer($query, 'date_depense', colonneDate: true);  // colonne date

return Inertia::render('Module/Index', [
    'filters' => [...$filters, ...$periode->valeursFiltre()],    // periode, date_debut, date_fin
]);
```

- Choix restreints : `Periode::depuisRequeteValidee($request, 'aujourd_hui', $cles)`. Sans
  `personnalisee` dans `$cles`, des dates sont refusées (« Cet écran ne propose pas de dates libres »).
- Données déjà chargées en PHP : `$periode->contient($date)`.
- Libellé d'export : `$periode->libelle()` (« Ce mois (du 01/11/2026 au 30/11/2026) »).
- FormRequest : `Periode::regles()` et `Periode::messages()`.
- Vues enregistrées : `Periode::clesAcceptees()` (déjà branché dans `SavedFilterScopes`).

### Front (back-office)

```ts
{ key: 'periode', label: 'Période', type: 'period', defaultValue: 'tout' }
```

- Les choix viennent du serveur (`page.props.periodes`, partagé par `HandleInertiaRequests`) : ne pas
  passer d'`options` en dur.
- `DataFilters.vue` envoie `periode` pour un raccourci, `date_debut` + `date_fin` pour « Période
  personnalisée », et bloque « Appliquer » tant que les deux dates ne sont pas valides. L'erreur du
  serveur s'affiche sous le champ. « Date précise » remplace « Du » / « Au » par un seul champ
  « Date » et envoie cette date en `date_debut` et `date_fin` (« Appliquer » bloqué sans date).
- Panneau « Filtres » : les champs « Du » / « Au » sont toujours visibles sous la liste (dès que
  l'écran propose `personnalisee`). Saisir une date passe en « Période personnalisée » ; choisir un
  raccourci efface les dates ; vider les deux dates revient au défaut de l'écran. Dans la barre, les
  dates n'apparaissent qu'après le choix « Période personnalisée ».
- Toute liste PrimeVue du panneau (modal) porte `append-to="self"` : ouverte dans `body`, ses choix
  ne sont pas cliquables.
- Tableaux de bord (Stat-Ventes, Stat-Commissions) : `components/periodes/SelecteurPeriode.vue`
  reçoit la période résolue (`pourFront()` + `libelle()`), recharge la page avec `periode=<clé>` ou,
  pour « Période personnalisée », avec `date_debut` + `date_fin` saisies dans une fenêtre
  contextuelle (Popover) au clic sur « Appliquer » (bloqué sans les deux dates ou si la fin précède
  le début), qui affiche aussi l'erreur du serveur. La liste affiche ensuite les dates appliquées
  (« 01/11/2026 – 30/11/2026 ») ; la ligne de filtres ne s'élargit jamais. Aucun graphique
  n'a de période propre ni ne filtre des données dans le navigateur : les tranches viennent du
  serveur (`TranchesPeriode`).

### Front Nuxt et mobile

Ils envoient la clé ou les deux dates, jamais de bornes calculées (`config/clientActivity.ts`).

**API de l'espace client et de l'espace parrain** (lot API, 03/12/2026) : toutes les FormRequest
(`activite`, `commandes/mine`, `commissions`, `depenses/mine`, `parrain/commissions`,
`parrain/paiements`) valident avec `Periode::regles()` et résolvent la période par
`Periode::depuisRequete()` ; les contrôleurs filtrent avec `appliquer()`. `periode` est désormais
accepté sur `commandes/mine` et les deux listes du parrain. La période comptable P1/P2 reste calculée
par `PeriodeComptableFiltre` et s'applique avec la même règle SQL (`enPeriode()`, `Periode::entre()`).
Sur l'activité, une période rapide en cours s'arrête à l'instant présent (`arreteeA()`).

**Compatibilité des contrats publiés (temporaire)** — le front Nuxt n'utilise plus ces anciens usages
(corrigé le 04/12/2026 dans `elm-vitrine-nuxt`) ; la compatibilité se retire une fois cette version de
Nuxt en production, les anciennes versions déployées pouvant encore les envoyer :

| Ancien usage | Traitement | Où |
| --- | --- | --- |
| `date_fin` seule | Acceptée : toutes les opérations jusqu'à cette date (`contratPublie: true`, qui n'accepte aussi que les clés officielles, jamais les anciennes clés du back-office) | API espace client et parrain, pages client Inertia (gains, solde d'un véhicule) |
| `period` = `7j`, `30j`, `ce_mois`, `mois_passe`, `custom` | Résolu à l'identique par `Periode::depuisPeriodHistorique()` (7 ou 30 derniers jours, du 1er à aujourd'hui, mois précédent, dates libres) ; exclut `periode` | `GET /v1/mobile/dashboard` et tableau de bord client Inertia (liens existants) |
| Aucun filtre de période sur le tableau de bord | `period=ce_mois` (du 1er à aujourd'hui), défaut publié | idem |

Le tableau de bord client Inertia envoie désormais `periode` (choix du serveur, `page.props.periodes`).
Ne jamais utiliser `contratPublie` ni `period` pour un nouvel écran.

## 4. Registre et contrôles CI

| Contrôle | Où | Bloque |
| --- | --- | --- |
| Registre des écrans | `tests/Feature/Periodes/RegistreFiltresPeriodeTest.php` | écran qui valide une période sans être inscrit ; écran inscrit qui n'accepte pas `periode=hier`, des dates valides, une date de début seule, ou qui ne refuse pas une date de fin seule / une fin avant le début avec le message commun |
| Architecture | `tests/Unit/Architecture/PeriodesArchitectureTest.php` | `startOfMonth`, `subMonth`, `whereDate`… dans un contrôleur ; lecture directe de `date_debut`/`date_fin` dans `app/Http` ; exception devenue inutile |
| Front | `scripts/check-ui-standards.mjs` (`npm run lint:standards`, job CI `quality`) | champ `type: 'date-range'` ; liste de périodes codée en dur (`value: 'ce_mois'`, `value: 'last_week'`…) |
| Moteur | `tests/Unit/Periodes/PeriodeTest.php` | bornes, changements de mois et d'année, année bissextile, semaine, dates identiques, alias, validation, SQL |
| Contrats publiés | `tests/Unit/Periodes/PeriodeContratsPubliesTest.php` | date de fin seule, clés officielles seulement, ancien `period`, période arrêtée à maintenant, bornes d'une période métier |

Ajouter un écran : utiliser `Periode::depuisRequeteValidee`, l'inscrire dans `REGISTRE` (ou
`REGISTRE_SANS_DATES`), déclarer le champ `period` côté front.

**Packings** (03/12/2026, ancienne dérogation levée) : la liste est filtrée par le serveur (statut, recherche, période sur la
date du packing, `colonneDate: true`) et inscrite au registre ; plus aucun filtrage dans le navigateur.

## 5. Dérogations

| Écran / endpoint | Raison | Suite |
| --- | --- | --- |
| Commissions (Livreurs, Propriétaires, Agences, Consultants), Ajustements, Périodes, Fiches | Période métier : quinzaines `AAAA-MM-P1/P2/M` (`CommissionPeriodeFilter`) | définitive |
| Salaires, Paie, Transmissions de paie | Période de paie (`annee`, `mois`) | définitive |
| Journal financier, Remises agences, Financement agence | Mois comptable (`annee`, `mois`) | définitive |
| Situation de trésorerie | Date de situation unique, pas une période | définitive |
| Réceptions fournisseurs | File des réceptions à faire, pas un historique | à revoir si demandé |

Côté front, une dérogation se déclare avec un commentaire `periode-standard-ignore: <raison>` (raison
obligatoire). Côté backend, elle s'inscrit dans les listes d'exceptions de `PeriodesArchitectureTest`,
avec sa raison.
