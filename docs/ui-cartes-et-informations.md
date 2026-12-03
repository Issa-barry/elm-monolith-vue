# Cartes de synthèse et informations contextuelles

Référence visuelle : **Comptabilité → Trésorerie → Supports de trésorerie**.
Les pages Supports de trésorerie, Ma situation et Rapport d'activité utilisent
les mêmes composants, sans dupliquer leur présentation.

## Carte de synthèse

Utiliser `resources/js/components/KpiCard.vue` :

```vue
<KpiCard
    title="Solde total"
    :value="formatQuantite(solde)"
    unit="GNF"
    detail="2 caisses dédiées"
/>
```

- `value` est une valeur déjà formatée ; `unit` est affichée séparément et plus petite.
- `detail` est facultatif : une information courte, pas un paragraphe métier.
- `warning` donne une couleur d'avertissement au détail.
- `as="button"` rend la carte interactive ; `active` souligne la sélection.
  La page fournit le clic et les attributs d'accessibilité adaptés au parcours.
- Le slot `indicator` permet d'ajouter un chevron, par exemple dans un onglet.
- `horizontal` place le détail à côté du montant sur un écran suffisamment large.

Conserver Poppins, les tailles, les espacements et l'ombre définis dans le composant.
Adapter le nombre de colonnes à la largeur du contenu plutôt que de réduire les chiffres.
Le nombre reste insécable ; GNF peut passer à la ligne.

```vue
<div class="@container">
    <div class="grid grid-cols-1 gap-7 @[40rem]:grid-cols-2 @[70rem]:grid-cols-4">
        <KpiCard v-for="item in indicateurs" :key="item.id"
            :title="item.titre" :value="item.valeur" :unit="item.unite" />
    </div>
</div>
```

Pour cinq cartes monétaires, les rapports utilisent trois colonnes dès 70 rem
et cinq dès 90 rem de largeur disponible.

### Variante compacte

`compact` garde le même langage (Poppins, ombre, hiérarchie titre / chiffre / détail) en plus dense :
padding 20 × 16 px, titre 13 px, chiffre 22 px en chiffres tabulaires, détail 12,5 px. Réservée à une
ligne de cinq ou six indicateurs de synthèse au-dessus d'un tableau (Rapport par agence). Grille :
une colonne, deux dès 30 rem, trois dès 52 rem, six dès 92 rem — un montant en milliards de GNF tient
sans réduire la police. La variante normale reste la référence des autres écrans (tailles inchangées).

```vue
<KpiCard compact title="Encaissé" :value="formatQuantite(total)" unit="GNF" detail="12 paiements" />
```

Toujours `value` sans unité (`formatQuantite`) et `unit="GNF"` : jamais `formatGNF` dans `value`,
sinon « GNF » s'affiche deux fois.

### Exception : tableaux de bord reproduits d'Apollo

Les tableaux de bord (Stat-Ventes, Stat-Commissions) reprennent à l'identique des pages du template
Apollo (`_template/apollo-vue-6.2.0`) au lieu de `KpiCard` : cartes Banking pour les ventes, cartes
Ecommerce (mini-courbe, flèche d'évolution, Knob) pour les commissions — demande du 22/11/2026, cf.
[tableau-de-bord-commissions.md](tableau-de-bord-commissions.md#reprise-du-template-apollo). Même
conversion des tailles (rem Apollo × 14 px). Stat-Dépenses reprend les cartes Ecommerce. Stat-Stock,
Stat-RH, Stat-Véhicules et Stat-Carburant & Pneus, sans évolution ni série à tracer, partagent
`components/dashboard/shared/LignesIndicateursApollo.vue` (27/11/2026) : même carte Apollo, icône
PrimeIcons dans l'angle du titre (cartes métriques d'Apollo, `apps/Files.vue`) à la place de la
mini-courbe, détail court sur une ligne, en ambre pour une alerte, titre de section par ligne. Un
nouveau tableau de bord du même genre réutilise ce composant. Les autres écrans gardent `KpiCard`.

## Bouton d'information

Utiliser `resources/js/components/InfoTooltip.vue` à côté du titre :

```vue
<h2 class="flex items-center gap-2 text-base font-semibold">
    Solde total
    <InfoTooltip label="Comprendre le solde total">
        Le solde actuel est calculé à partir du grand livre.
    </InfoTooltip>
</h2>
```

Le composant fournit le ⓘ bleu et l'infobulle au survol ou au focus clavier.
Le libellé accessible est obligatoire. Le slot accepte aussi un contenu structuré.
Conserver les informations indispensables à l'interprétation des montants visibles
dans la page, par exemple la période filtrée en en-tête du détail des dettes clients.
Ne pas imbriquer ce bouton dans une carte rendue elle-même comme un bouton.
