# DataFilters — Système de filtres générique

## Vue d'ensemble

`DataFilters.vue` est le composant unique de filtrage de l'application.  
Toutes les pages de liste doivent l'utiliser. Aucun module ne recrée son propre système de filtre.

**Localisation :** `resources/js/components/filters/DataFilters.vue`

---

## Barre standard

Chaque page de liste affiche dans cet ordre :

```
[ Recherche ] [ Agence / Site* ] [ Filtres ▾ (badge) ] [ N résultats ] [ Réinitialiser ]
```

`*` visible uniquement pour les admins (`is-admin` + `sites` fournis).

Le bouton **Filtres** ouvre un drawer latéral droit contenant les champs configurés via la prop `fields`.

La recherche est **immédiate** (client-side, aucun appel serveur au keystroke).  
Les filtres avancés sont appliqués uniquement au clic sur **Appliquer les filtres**.

---

## Props

| Prop | Type | Défaut | Description |
|------|------|--------|-------------|
| `url` | `string` | — | Si fourni, déclenche `router.get(url, params)` à l'application |
| `baseParams` | `Record<string, string \| string[]>` | `{}` | Params toujours inclus (ex: `{ livreur_id }`) |
| `values` | `Record<string, unknown>` | `{}` | Valeurs courantes des filtres (issues des props Inertia) |
| `sites` | `Array<{ id: string; nom: string }>` | `[]` | Liste des sites pour le filtre admin |
| `isAdmin` | `boolean` | `false` | Affiche le multi-select Agence/Site dans la barre principale |
| `searchPlaceholder` | `string` | `'Rechercher…'` | Placeholder du champ de recherche |
| `searchKey` | `string` | — | Si fourni, inclut la valeur de recherche dans les params serveur |
| `resultCount` | `number` | **requis** | Nombre de résultats affichés |
| `fields` | `FilterField[]` | **requis** | Configuration des champs du drawer |
| `triggerTarget` | `HTMLElement \| null` | `null` | Élément où déplacer le bouton **Filtres** (ex. en-tête de page, à côté de « Nouveau ») ; voir [Bouton « Filtres » dans l'en-tête](#bouton--filtres--dans-len-tête-triggertarget) |

## v-model

```vue
v-model:search="search"
```

Lie le champ de recherche à un ref local du parent. La valeur change immédiatement à chaque frappe.

## Événements

| Événement | Payload | Déclenchement |
|-----------|---------|---------------|
| `@apply` | `values: Record<string, unknown>` | Clic sur "Appliquer les filtres" |
| `@reset` | — | Clic sur "Réinitialiser" |

---

## Interface FilterField

```typescript
interface FilterField {
  key: string           // nom du paramètre URL
  label: string         // libellé affiché dans le drawer
  type: FilterFieldType
  options?: Array<{ value: string | number; label: string }>
  placeholder?: string
  startKey?: string     // date-range / period : nom du param début
  endKey?: string       // date-range / period : nom du param fin
  inline?: boolean      // dans la barre plutôt que dans le drawer
  searchable?: boolean  // select uniquement : liste avec recherche par nom + croix d'effacement
  wide?: boolean        // champ inline plus large (280 px au lieu de 180) pour un libellé long
  defaultValue?: string // period uniquement : raccourci par défaut (non envoyé, pas un filtre actif)
  aide?: string         // select / multi-select du tiroir : infobulle (InfoTooltip) à côté du libellé
}

type FilterFieldType =
  | 'text'
  | 'select'
  | 'multi-select'
  | 'date'
  | 'date-range'
  | 'period'
  | 'number'
  | 'boolean'
```

---

## Types de champs

### `select` et `multi-select`
Les deux types utilisent `FilterMultiSelect` (PrimeVue MultiSelect avec toggle "Tous" custom).  
La différence entre les deux est sémantique — en pratique ils s'affichent identiquement.

```typescript
{ key: 'statuts', label: 'Statut', type: 'multi-select', options: [
    { value: 'en_cours', label: 'En cours' },
    { value: 'terminee', label: 'Terminée' },
] }
```

La valeur interne est toujours un `string[]`. Vide `[]` = Tous = paramètre omis de l'URL.

### `select` avec recherche (`searchable: true`)
Pour choisir **une entité par son nom** dans une liste trop longue pour être parcourue à l'œil (une caisse,
un client…), un `select` peut être `searchable` : `FilterSearchSelect` (PrimeVue Select avec champ de
recherche, croix d'effacement, libellé complet affiché) remplace la liste à cocher. Le contrat ne change
pas : l'état interne reste un `string[]` d'au plus une valeur, et **c'est l'identifiant (`value`) qui part au
serveur**, jamais le libellé — le filtrage se fait côté backend. Ajouter `wide: true` (champ `inline`) pour
que le nom choisi s'affiche en entier dans la barre.

```typescript
{ key: 'caisse_id', label: 'Caisse', type: 'select', inline: true, searchable: true, wide: true,
  placeholder: 'Rechercher une caisse…', options: caisses }  // caisses: [{ value: id, label: nom }]
```

### `text`
Champ texte libre.
```typescript
{ key: 'vehicule', label: 'Véhicule', type: 'text', placeholder: 'Nom ou immatriculation…' }
```

### `date-range`
**Interdit pour une période** (ADR 0057, `lint:standards`) : utiliser `period`. Le type reste dans
le composant pour un intervalle qui n'est pas une période de filtrage.

### `period`
Seul filtre de période du back-office (convention : [periodes.md](periodes.md)). Raccourcis
(Aujourd'hui, Hier, Cette semaine, Semaine dernière, Ce mois, Mois dernier, Cette année, Année
dernière, Toutes les périodes) **résolus côté serveur** par `App\Support\Periodes\Periode`, plus
« Période personnalisée » qui affiche « Du » / « Au ». Sans `options`, le champ reprend les choix
standard partagés par le serveur (`page.props.periodes`). Un raccourci envoie `periode=<clé>` ;
`personnalisee` envoie `startKey`/`endKey` (défaut `date_debut`/`date_fin`), jamais les deux à la
fois. « Appliquer » reste grisé tant que les deux dates ne sont pas valides et ordonnées ; une
erreur renvoyée par le serveur (`errors.date_fin`…) s'affiche sous le champ. `defaultValue` n'est
pas envoyé et ne compte pas comme filtre actif.
```typescript
{ key: 'periode', label: 'Période', type: 'period', defaultValue: 'tout' }
```
Côté contrôleur : `$periode = Periode::depuisRequeteValidee($request)`,
`$periode->appliquer($query, 'created_at')`, et `...$periode->valeursFiltre()` dans les `filters`
renvoyés à la page.

### `date`
Champ date unique.
```typescript
{ key: 'date_echeance', label: 'Date d\'échéance', type: 'date' }
```

### `number`
Champ numérique, dans le drawer ou — avec `inline: true` — directement dans la barre (même gabarit
que le champ `text` : libellé au-dessus, `h-9`, 180 px, **Entrée** applique ; spinners du navigateur
masqués). Une valeur vide est omise de l'URL.

Pour une plage (montant, quantité…), déclarer **deux** champs `number` : le backend applique
`>=` sur la borne min et `<=` sur la borne max (bornes incluses) et ignore une valeur non numérique.
```typescript
// Dans le tiroir du bouton « Filtres » (défaut) ; ajouter `inline: true` pour les mettre dans la barre.
{ key: 'montant_min', label: 'Montant min', type: 'number', placeholder: '0' },
{ key: 'montant_max', label: 'Montant max', type: 'number', placeholder: '0' },
```
Exemple en production : `Comptabilite/MouvementsFonds/Index.vue` (barre : Agence → **Caisse** (recherche par
nom) → Référence → Nature ; **Origine / Destination** (position de la caisse), **Statut, agences d'origine et
de destination et Montant min/max dans le tiroir « Filtres »**, dont le bouton est placé dans l'en-tête à côté
de « Nouveau mouvement » ; backend dans `MouvementFondsController::index`).

Filtre Caisse de Mouvements de fonds : `caisse_id` (identifiant d'un support de trésorerie) filtre les
mouvements où cette caisse est l'**origine OU la destination** (`compte_tresorerie_origine_id` /
`compte_tresorerie_destination_id`) ; `caisse_role` (`origine` | `destination`, facultatif) restreint à une
seule position et est **ignoré sans caisse**. Les caisses proposées sont celles qui figurent sur un mouvement
que l'utilisateur peut voir (un non-admin ne découvre jamais une caisse hors de ses agences) ; deux caisses
de même nom sont distinguées par leur agence. Les filtres se cumulent (ET) avec tous les autres.

### `boolean`
PrimeVue Select avec les options Tous / Oui / Non. Émet `'1'`, `'0'` ou `''`.
```typescript
{ key: 'is_active', label: 'Actif', type: 'boolean' }
```

---

## Utilisation dans une page — filtrage serveur

Cas le plus courant : les données viennent du backend, les filtres déclenchent un rechargement.

```vue
<script setup lang="ts">
import DataFilters, { type FilterField } from '@/components/filters/DataFilters.vue'

const props = defineProps<{
    commandes: Commande[]
    filters: { statuts?: string[]; periode?: string; date_debut?: string; date_fin?: string }
    sites: { id: string; nom: string }[]
    is_admin: boolean
}>()

const search = ref('')

const commandesFiltrees = computed(() => {
    const q = search.value.toLowerCase().trim()
    if (!q) return props.commandes
    return props.commandes.filter(c => c.reference.toLowerCase().includes(q))
})

const filterValues = computed(() => ({
    statuts: props.filters.statuts ?? [],
    periode: props.filters.periode ?? 'tout',
    date_debut: props.filters.date_debut ?? '',
    date_fin: props.filters.date_fin ?? '',
}))

const filterFields: FilterField[] = [
    { key: 'statuts', label: 'Statut', type: 'multi-select',
      options: [{ value: 'en_cours', label: 'En cours' }, { value: 'terminee', label: 'Terminée' }] },
    { key: 'periode', label: 'Période', type: 'period', defaultValue: 'tout' },
]
</script>

<template>
    <DataFilters
        url="/commandes"
        :values="filterValues"
        :sites="sites"
        :is-admin="is_admin"
        v-model:search="search"
        search-placeholder="Référence, client…"
        :result-count="commandesFiltrees.length"
        :fields="filterFields"
    />
</template>
```

---

## Utilisation dans une page — filtrage client-side

Pour les pages où toutes les données sont déjà chargées et le filtrage se fait localement.

```vue
<script setup lang="ts">
import DataFilters, { type FilterField } from '@/components/filters/DataFilters.vue'

const props = defineProps<{ items: Item[] }>()

const search = ref('')
const localStatuts = ref<string[]>([])

const filterFields: FilterField[] = [
    { key: 'statuts', label: 'Statut', type: 'multi-select',
      options: [{ value: 'actif', label: 'Actif' }, { value: 'inactif', label: 'Inactif' }] },
]

const localFilterValues = computed(() => ({ statuts: localStatuts.value }))

function handleApply(vals: Record<string, unknown>) {
    localStatuts.value = (vals.statuts as string[]) ?? []
}

function resetFilters() {
    search.value = ''
    localStatuts.value = []
}

const filteredItems = computed(() => {
    let list = props.items
    if (localStatuts.value.length > 0) {
        list = list.filter(i => localStatuts.value.includes(i.statut))
    }
    const q = search.value.toLowerCase().trim()
    if (!q) return list
    return list.filter(i => i.nom.toLowerCase().includes(q))
})
</script>

<template>
    <DataFilters
        v-model:search="search"
        :values="localFilterValues"
        :fields="filterFields"
        :result-count="filteredItems.length"
        @apply="handleApply"
        @reset="resetFilters"
    />
</template>
```

---

## Params serveur — convention

Quand `url` est fourni et l'utilisateur clique **Appliquer les filtres**, le composant appelle :

```javascript
router.get(url, params, { preserveScroll: true, replace: true })
```

**Convention : vide = Tous = omis des params.**

| Valeur interne | Résultat dans l'URL |
|----------------|---------------------|
| `[]` | Param absent (= tous) |
| `['actif']` | `statuts[]=actif` |
| `['actif', 'inactif']` | `statuts[]=actif&statuts[]=inactif` |
| `''` | Param absent |
| `'2024-01-01'` | `date_debut=2024-01-01` |

Construction des params :
1. `baseParams` toujours inclus
2. `searchKey` → `params[searchKey] = search.value` (si fourni et non vide)
3. `site_ids` → inclus si au moins un site sélectionné
4. `multi-select`/`select` : inclus si `arr.length > 0 && arr.length < totalOptions`
5. `text`/`date`/`number` : inclus si non vide

---

## Option "Tous" dans les selects

`FilterMultiSelect` (utilisé pour `select` et `multi-select`) ajoute un header custom avec une case "Tous".

- **Clic "Tous"** quand rien ou tout est sélectionné → vide le modèle (= pas de filtre actif)
- **Clic "Tous"** quand une sélection partielle existe → sélectionne tout
- **Convention externe** : modèle vide `[]` = Tous = omis du param URL

---

## Agence / Site (admin)

Le filtre Agence/Site est dans la **barre principale** (pas dans le drawer). Il est libre pour qui consulte toutes les agences — administrateur, superviseur (ADR 0034) ou rôle ayant la permission `sites.lecture_toutes_agences` (ADR 0025) — et verrouillé sur ses agences pour les autres. `DataFilters.vue` lit `auth.voit_toutes_agences` (calculé par le serveur), jamais le nom d'un rôle ; le serveur reste l'autorité et ignore toute agence demandée hors périmètre.

**Périmètre propre à une page** (Dépenses, ADR 0065) : la page passe `:toutes-agences` (booléen
calculé par le serveur) et `:sites` = exactement les agences consultables. Le sélecteur n'est alors
jamais verrouillé : l'utilisateur choisit une ou plusieurs agences parmi celles proposées, vide = tout
son périmètre (« Toutes les agences » ou « Toutes mes agences »). Sans cette prop, comportement global
ci-dessus inchangé.

```vue
<DataFilters
    :sites="sites"
    :is-admin="is_admin"
    ...
/>
```

Il n'est pas compté dans le badge du bouton Filtres mais est inclus dans `hasActiveFilters` (qui conditionne l'affichage de "Réinitialiser").

---

## Slot inline

Pour ajouter des contrôles directement dans la barre (hors drawer) :

```vue
<DataFilters ...>
    <template #inline>
        <Select v-model="localPeriode" :options="periodes" ... />
    </template>
</DataFilters>
```

---

## Bouton « Filtres » dans l'en-tête (`triggerTarget`)

Deux façons de placer le bouton **Filtres** dans l'en-tête de page, à côté de « Nouveau » :

- **`trigger-only`** — tous les champs vont dans le tiroir et la page n'a pas de barre de filtres
  (Produits, Supports…). Ventes et Stock ajoutent `quick-bar` : leurs champs `inline` vont dans la
  barre rapide du tableau (cf. « Barre rapide du tableau »).
- **`triggerTarget`** — la page garde des champs directement dans la barre (`inline: true`) **et** déplace
  le bouton **Filtres** (donc le tiroir des champs sans `inline`) dans l'en-tête. C'est **une seule instance**
  de `DataFilters` : le bouton est simplement téléporté (`<Teleport>`), l'état reste partagé. Le bouton
  « Appliquer les filtres » du tiroir envoie aussi les champs de la barre, « Réinitialiser » vide tout, et le
  badge du bouton ne compte que les filtres du tiroir.

```vue
<script setup lang="ts">
const filtresHote = ref<HTMLElement | null>(null)
</script>

<template>
    <ListPageActions>
        <template #filters><div ref="filtresHote" class="contents"></div></template>
        <template #primary><Link href="…">Nouveau mouvement</Link></template>
    </ListPageActions>

    <DataFilters url="…" :values="filters" :fields="filterFields" :trigger-target="filtresHote" />
</template>
```

- Le conteneur cible est un `<div class="contents">` placé dans le slot `#filters` de `ListPageActions` :
  l'ordre standard des actions d'en-tête (Exporter → Importer → Filtres → Nouveau) est ainsi conservé, et
  le conteneur vide n'ajoute aucun espace.
- Tant que la cible n'existe pas (premier rendu, avant que le `ref` soit posé) ou si `triggerTarget` n'est pas
  fourni, le bouton reste dans la barre : le comportement historique est inchangé.
- Exemple en production : `Comptabilite/MouvementsFonds/Index.vue`.

---

## Barre rapide du tableau (`QuickFilters.vue` + `quick-bar`)

Mise en place le 25/10/2026 sur la liste **Ventes** (`/backoffice/ventes`), en première étape.
Distribution et Précommandes, servies par la même page, gardent tous leurs critères dans le
panneau. Étendue le 25/12/2026, à la demande explicite du propriétaire du produit, au **Stock**
(`/backoffice/produits/stock`), qui reprend le tableau des Ventes (mêmes composants `QuickFilters`
et `DataTable`, lignes alternées, pagination PrimeVue côté serveur) ; seuls les champs changent.

```
┌ carte du tableau ───────────────────────────────────────────────────────────────┐
│ [N° commande] [Livreur] [Véhicule]        [🔍 Rechercher une vente…]   Effacer  │  ← QuickFilters
├─────────────────────────────────────────────────────────────────────────────────┤
│ Référence │ Véhicule │ Livreur │ …                                              │  ← DataTable
```

- Disposition : filtres rapides à gauche, recherche à droite, sur une seule ligne à partir de
  1280 px. En dessous, les filtres rapides forment une grille sur une ligne, puis la recherche ;
  sur mobile, « Mes vues » et « Filtres » viennent ensuite. L'ordre au clavier suit l'affichage.
- L'en-tête de page ne change pas : `ListPageActions` garde l'ordre Exporter → Filtres → Nouveau, et
  `DataFilters` reste en **`trigger-only`**, avec un bouton toujours libellé **« Filtres »**.
- Les champs de la barre sont les champs `inline: true` de `filterFields`. Avec `quick-bar`,
  `DataFilters` les retire du panneau, mais les conserve à l'application du panneau. Ils ne comptent
  pas dans le badge, et le « Réinitialiser » du panneau ne les efface pas. Retirer une vue
  enregistrée efface tout.
- `QuickFilters.vue` reçoit les mêmes `fields` (filtrés), les **valeurs appliquées renvoyées par le
  serveur** (`values`), `baseParams` et `savedFilterScope`. Chaque saisie (après 400 ms, ou tout de
  suite avec Entrée) repart de ces valeurs et ne remplace que son critère, puis envoie `all=1`. La
  croix d'un champ n'efface que ce champ ; « Effacer » vide la barre et garde le panneau.
- Aucun filtrage local : sur Ventes, la recherche mobile passe aussi par `recherche` côté serveur.
  Le panneau reste dans la barre mobile, à côté de la recherche.
- Champs de la barre : texte (saisie différée) ou liste `select` / `multi-select` (appliquée dès le
  choix, `FilterMultiSelect` ouvert dans la page pour ne pas être coupé par le cadre du tableau).
  Toutes les options cochées valent « aucun filtre ». Une liste `disabled` est verrouillée (Agence
  imposée par le serveur). Une Agence déclarée comme champ `site_ids` (Stock) remplace le
  sélecteur générique du panneau (`hide-agence-selector`) et n'est jamais comptée deux fois.
- La recherche s'appelle **`recherche`**, jamais `search`. Elle est traitée par le contrôleur sur les
  champs métier, dans un seul `OR` regroupé qui n'élargit jamais le périmètre (organisation,
  agences, nature de la liste).

| Liste | Recherche (`recherche`) | Filtres rapides | Panneau « Filtres » |
|---|---|---|---|
| Ventes | référence, client (nom, téléphone), véhicule (nom, immatriculation), livreur de l'équipe (nom, téléphone) | `numero_commande` (référence de la vente), `livreur`, `vehicule` | Agence (`site_ids[]`), Statut commande, Statut facture, Statut commission, Période, Propriétaire, Client |
| Stock | produit, SKU, code-barres, variante (valeurs d'options), agence (nom, code), catégorie | Agence (`site_ids[]`, liste multiple, verrouillée hors vision toutes agences), `search` (Produit ou SKU, champ historique), `categorie_id` (liste) | État du stock |

```vue
<ListPageActions>
    <template #filters>
        <DataFilters trigger-only quick-bar url="/backoffice/ventes" :values="filterValues" :fields="filterFields" … />
    </template>
</ListPageActions>

<div class="overflow-hidden rounded-xl border bg-card">
    <QuickFilters url="/backoffice/ventes" :fields="champsBarreRapide" search-key="recherche"
        :values="filterValues" saved-filter-scope="ventes" />
    <DataTable … />
</div>
```

### Pagination et tri côté serveur (Ventes, 11/11/2026)

La liste **Ventes** ne charge plus toutes les ventes de la période : le serveur renvoie une page de
20 ventes (`page`), triée côté serveur (`tri`, `sens` = `asc`/`desc`) sur les colonnes triables du
tableau (référence, date prévue, site, quantité, montant, restant, date, processus, statut ; par
défaut les plus récentes d'abord). La période par défaut reste « Tout ».

- Les **totaux** (cartes au-dessus du tableau) portent toujours sur **toutes** les ventes filtrées,
  jamais sur la page affichée : ils sont calculés en SQL par `App\Support\Ventes\ListeVentes::totaux()`
  avec les mêmes règles que les accesseurs (`FactureVente::montant_restant`, `montant_encaisse`).
- Changer un filtre revient à la première page ; changer de tri aussi.
- Deux tris diffèrent de l'ancien tri fait dans le navigateur (comportements validés le 12/11/2026) :
  - **Date** : ordre chronologique de création (date et heure). Avant, le navigateur triait le
    texte affiché « jj/mm/aaaa », donc d'abord par jour du mois, quels que soient le mois et l'année.
  - **Restant** : trié sur le solde réel de la facture (net − encaissements nets des
    remboursements), sans le plancher à 0 de l'affichage. Une facture en trop-perçu (affichée 0)
    vient donc avant les factures soldées en ordre croissant, après elles en ordre décroissant ;
    une vente sans facture vient en premier en ordre croissant, en dernier en ordre décroissant.
- L'**export** (`/backoffice/ventes/export`) est inchangé : il porte sur tous les résultats choisis
  dans sa fenêtre, indépendamment de la page affichée.
- Distribution et Précommandes, servies par la même page, gardent leur liste complète triée dans le
  navigateur.

### Pagination et tri côté serveur (Véhicules, 12/11/2026)

La liste **Véhicules** envoie une page de 20 véhicules (`page`), sur ordinateur comme sur mobile
(qui affichait auparavant tous les véhicules d'un coup). Les quatre colonnes triables (véhicule,
type, usage, statut) sont triées côté serveur (`tri`, `sens`) sur tous les véhicules filtrés ;
par défaut, ordre du nom du véhicule.

- Filtres, recherche, « Mes vues » et compteurs du haut (Total, Actifs, Inactifs, Sans équipe, Par
  type, toujours indépendants des filtres) donnent exactement les mêmes résultats qu'avant : ils
  lisent, pour tous les véhicules, les mêmes champs que la ligne affichée
  (`VehiculeController::ligneListe()`), filtrés par `VehiculeIndexFilters`.
- Le tri reproduit celui que faisait le tableau dans le navigateur (`App\Support\Vehicules\ListeVehicules`) :
  textes comparés comme `Intl.Collator` numérique (« Camion 2 » avant « Camion 10 », accents
  pondérés), valeurs vides toujours en dernier, égalités dans l'ordre du nom. Sans l'extension PHP
  `intl`, ordre naturel insensible à la casse (accents non pondérés).
- Les états « Partages » et « Part du parrain » ne sont calculés que pour les 20 véhicules affichés,
  sauf si un filtre en dépend (alors pour tous) : l'état d'un véhicule ne dépend que de lui.
- Changer un filtre ou un tri revient à la première page. Les exports sont inchangés (tous les
  véhicules de l'organisation).

### Pagination et tri côté serveur (Factures de vente, 22/11/2026)

La liste **Factures de vente** ne charge plus toutes les factures de la période : le serveur renvoie
une page de 20 factures (`page`), sur ordinateur comme sur mobile, triée côté serveur (`tri`,
`sens`) sur les huit colonnes triables (référence, site, quantité, montant, encaissé, restant,
statut, date ; par défaut les plus récentes d'abord). La période par défaut reste « Ce mois ».

- Les **cartes** (Total, Restant à encaisser, Impayées, Soldées) portent toujours sur **toutes** les
  factures filtrées, jamais sur la page affichée : calcul SQL de
  `App\Support\Ventes\ListeFactures::totaux()`, mêmes règles que les accesseurs
  (`FactureVente::montant_restant`, `montant_encaisse`).
- **Suivi toutes périodes** : quand une période est choisie (tout sauf « Tout »), les cartes
  Restant à encaisser et Impayées affichent en plus une ligne « Toutes périodes », calculée avec les
  mêmes filtres sans la période (`ListeFactures::suiviToutesPeriodes()`). Une facture ancienne
  encore due ne disparaît donc jamais du suivi quand le mois change. Le périmètre d'agence
  s'applique à cette ligne comme aux cartes.
- La **recherche du téléphone** (référence, véhicule, client, site) est faite par le serveur
  (`recherche`) sur toutes les factures filtrées, plus sur la seule page affichée.
- Changer un filtre, la recherche ou le tri revient à la première page. Filtres, « Mes vues »,
  périmètre d'agence, permissions et encaissement depuis la liste sont inchangés.
- Côté page, la pagination et le tri passent par le composable partagé
  `resources/js/composables/usePaginationServeur.ts` (DataTable PrimeVue en mode lazy, rechargement
  Inertia), aussi utilisé par la liste Véhicules.

---

## Réinitialisation

Clic sur **Réinitialiser** (dans la barre ou dans le drawer) :
1. Vide toutes les valeurs locales du composant (y compris `localSiteIds`)
2. Vide `search`
3. Appelle `router.get(url, baseParams)` si `url` est fourni
4. Émet `@reset`

Avec `quick-bar`, le « Réinitialiser » du panneau garde les champs de la barre rapide (cf. ci-dessus).

---

## Vues enregistrées (« Mes vues »)

Prop `savedFilterScope` : affiche le bouton **Mes vues** (`SavedViews.vue`) à côté de **Filtres**.
L'utilisateur enregistre les critères courants sous un nom, les réapplique en un clic, et peut
marquer une vue comme **vue par défaut** (appliquée à l'ouverture de la liste sans paramètre).

Listes activées :

| Scope | Page | Critères enregistrables | Partage |
|---|---|---|---|
| `achats` | `/backoffice/achats` | `statut`, `recherche`, `reference`, `fournisseur_id`, `a_valider_par_moi`, `site_ids`, `site_scope` | `achats.update` |
| `precommandes` | `/backoffice/precommandes` | `statuts`, `en_retard`, `statut_facture`, `statut_commission`, `periode`, `date_debut`, `date_fin`, `vehicule`, `proprietaire`, `livreur`, `client`, `numero_commande`, `site_ids`, `site_scope` | `ventes.update` |
| `produits` | `/backoffice/produits` | `search`, `produit_type_id`, `statut`, `categorie_id`, `stock`, `site_ids`, `site_scope` | `produits.update` |
| `stock` | `/backoffice/produits/stock` | `search`, `categorie_id`, `stock_statut`, `site_ids`, `site_scope` | `produits.update` |
| `ventes` | `/backoffice/ventes` | `periode`, `statuts`, `statut_facture`, `statut_commission`, `date_debut`, `date_fin`, `vehicule`, `proprietaire`, `livreur`, `client`, `numero_commande`, `recherche`, `site_ids`, `site_scope` | `ventes.update` |
| `tresorerie-supports` | `/backoffice/comptabilite/tresorerie/supports` | `statut`, `type`, `nature`, `agent_id`, `site_ids`, `site_scope` | `tresorerie.gerer_soldes_ouverture` |

Les supports de trésorerie reprennent l'accès de leur liste : `tresorerie.read` **ou**
`tresorerie.gerer_soldes_ouverture`. Les vues filtrent les supports et leurs cartes de synthèse ;
la portée des agences reste contrôlée côté serveur, et l'agent est enregistré par identifiant.

Les achats utilisent la policy de leur liste et les agences retournées par
`PerimetreCommandesAchat::sitesConsultables()` via la configuration optionnelle `allowed_sites`.
La recherche `recherche` porte sur la référence et le fournisseur avant pagination ; le critère
historique `reference` garde son comportement. La barre mobile et le drawer utilisent les mêmes
filtres serveur. Les vues sont indépendantes de celles des ventes.

Règles (garanties par `SavedFilterService`) :

- lecture/écriture exigent la permission de la liste déclarée dans `authorize` (`viewAny` Produit pour `produits` et `stock`) ;
  un scope inconnu répond 404 ; les vues sont isolées par organisation **et** par scope ;
- seuls les critères du scope sont acceptés (`array:` strict) — un critère d'une autre liste est refusé ;
- une vue **personnelle** n'est visible que de son auteur ; une vue **partagée** exige la permission
  de partage du scope et reste en lecture seule pour les autres utilisateurs ;
- un non-admin ne peut enregistrer que ses agences ; `site_scope = mine` (« Adapter la vue aux agences
  de chaque utilisateur ») se résout au moment de l'application ;
- les critères de la vue remplacent ceux de l'URL, la liste reste seule autorité métier (aucun calcul
  n'est porté par la vue). Sur Stock, un non-admin reste limité à ses agences quoi que contienne la vue ;
- `DataFilters` envoie `all=1` lors d'un filtrage/réinitialisation manuel : la vue par défaut ne se
  réapplique alors pas. Toute réinitialisation propre à une page doit aussi envoyer `all=1`.

### Architecture — un seul moteur, une configuration par liste

| Élément | Rôle | Modifier quand… |
|---|---|---|
| `app/Support/SavedFilters/SavedFilterScopes.php` | **Configuration** : une entrée par liste (`authorize`, `share`, `sites`, `criteria` + règles) | on active les vues sur une nouvelle liste ou on ajoute un critère |
| `app/Services/SavedFilterService.php` | **Moteur** : stockage, visibilité, partage, vue par défaut, « mes agences », validation | on change le comportement pour toutes les listes |
| `app/Http/Controllers/SavedFilters/*` + routes `saved-filters/{scope}` | API JSON commune (liste, créer, renommer, supprimer, défaut) | jamais pour une liste précise |
| `resources/js/components/filters/SavedViews.vue` | **UX unique** : menu Mes vues, dialogues, étoile « par défaut » | on change le design ou le parcours partout |
| `DataFilters.vue` (prop `savedFilterScope`) | Intègre `SavedViews`, fournit les critères courants et leur libellé | — |

Tables : `saved_filters` (vues, par organisation/auteur/scope) et `saved_filter_preferences` (vue par
défaut **par utilisateur** et par scope — choisir une vue partagée comme défaut n'affecte personne d'autre).

### Ajouter les vues sur une nouvelle liste (sans recopier de code)

Ventes, Factures et Véhicules utilisent les scopes `ventes`, `factures` et `vehicules`.
Le partage exige `ventes.update` (ventes/factures) ou `vehicules.update`. La vue des ventes
ne s'applique pas à Distribution, même si ces pages partagent un contrôleur.
Précommandes (06/10/2026) a son propre scope `precommandes` (même contrôleur, choisi par nom de
route) : une vue de ventes ne s'y applique jamais, ni l'inverse. Ses compteurs (En cours, À
préparer, En livraison, En retard) restent calculés hors filtres Statut / En retard ; un clic sur
une carte repart des filtres effectifs renvoyés par le serveur (vue comprise) et envoie `all=1`.
Les filtres des véhicules sont appliqués côté serveur par `VehiculeIndexFilters` ; les compteurs
restent globaux. Le type et l'agence du propriétaire sont enregistrés par identifiant, tandis
que `site_ids[]` désigne l'agence du véhicule. Sur Factures, une vue sans période conserve le
mois courant (`ce_mois`) et `periode=tout` permet de voir toutes les dates. Le critère `periode` des
vues accepte les clés de `Periode::clesAcceptees()` (anciennes clés `today`, `week`, `month`, `all`
comprises) ; Achats, Cashback et Mouvements de fonds l'acceptent aussi.

Les listes comptables utilisent également ce moteur via la prop `savedFilterScope` de
`CommissionIndexLayout.vue` : `commissions-livreurs`, `commissions-proprietaires`,
`commissions-sites`, `commissions-consultants` et `cashback`. Chaque liste conserve ses propres
vues et sa préférence par défaut. La lecture reprend `canReadCommissions()` pour les commissions
et la policy cashback ; le partage exige respectivement `commissions.update` et `cashback.update`.
Les consultants et le cashback n'exposent pas l'option « mes agences », leurs listes n'ayant pas
ce filtre. Les critères sont validés côté serveur et les identifiants sont limités à l'organisation.

1. `SavedFilterScopes::all()` : ajouter l'entrée du scope (mêmes clés que les paramètres de requête de la liste).
2. Contrôleur Index : `$savedView = app(SavedFilterService::class)->applyToRequest($request, '<scope>');`
   **avant** de lire les filtres, puis exposer `'saved_view' => $savedView` aux props Inertia.
3. Page : `<DataFilters saved-filter-scope="<scope>" … />` ; toute réinitialisation propre à la page envoie `all=1`.
4. Tests : une vue du scope est appliquée par la liste (modèle : `tests/Feature/StockSavedViewsTest.php`).

---

## Ajouter un nouveau type de champ

1. Ajouter la valeur dans `FilterFieldType` dans `DataFilters.vue`
2. Ajouter un bloc `v-else-if="field.type === 'nouveau-type'"` dans le template du drawer
3. Mettre à jour `buildParams()` si le nouveau type a une sérialisation particulière
4. Mettre à jour `drawerFilterCount` pour le compter correctement
5. Mettre à jour `initLocal()` pour l'initialiser depuis `values`

---

## Maintenance

**La maintenance future se fait dans `DataFilters.vue` uniquement.**  
Toute amélioration bénéficie automatiquement à tous les modules.

Chaque module ne doit gérer que :
1. Sa configuration `filterFields`
2. Le `filterValues` computed (mapping props → values)
3. Sa logique backend (controllers)

Ne jamais recréer un système de filtre dans un module. Si un besoin n'est pas couvert par `DataFilters`, étendre le composant.

**Composants secondaires :**
- `FilterMultiSelect.vue` — wrapper PrimeVue MultiSelect avec toggle "Tous" custom
- `FilterBar.vue` — barre flex conteneur (slot default + slot `#actions`)
- `FilterDrawer.vue` — Sheet latérale avec bouton Filtres + Apply/Reset
