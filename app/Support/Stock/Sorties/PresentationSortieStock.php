<?php

namespace App\Support\Stock\Sorties;

use App\Enums\DestinationSortie;
use App\Enums\MotifSortieStock;
use App\Enums\ProduitStatut;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Models\SortieStock;
use App\Models\SortieStockLigne;
use App\Models\SortieStockRetour;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\Stock\DestinationsSortieService;
use App\Services\Stock\RetenuesSortiesStockService;
use App\Services\Stock\SortieStockService;
use App\Support\Stock\EtatStock;

/**
 * Données des écrans des sorties de stock (ADR 0079, lot 3) : ligne de liste, fiche, options du
 * formulaire. Aucune règle métier : les droits affichés viennent de la policy et de
 * SortieStockService, qui revérifient tout à l'exécution.
 */
final class PresentationSortieStock
{
    /** Date et heure d'une étape, identiques dans la liste, la fiche et le bon PDF (24 heures). */
    public const DATE_HEURE = 'd/m/Y à H:i';

    public function __construct(private readonly SortieStockService $service) {}

    /** @return array<string, mixed> */
    public function ligneListe(SortieStock $sortie): array
    {
        return [
            'id' => $sortie->id,
            'numero' => $sortie->numero,
            'statut' => $sortie->statut->value,
            'statut_label' => $sortie->statut_label,
            'etat_retour_label' => $sortie->libelleEtatRetour(),
            'qte_remise' => $sortie->estRemise() ? (int) $sortie->lignes->sum('quantite') : null,
            'qte_retournee' => $sortie->estRemise() ? (int) $sortie->lignes->sum('qte_retournee') : null,
            'date_intervention' => $sortie->date_intervention?->format('d/m/Y'),
            'date_remise' => $sortie->date_remise?->format('d/m/Y'),
            'date_validation' => $sortie->validee_at?->toDateString(),
            'demandee_le' => $sortie->created_at?->format(self::DATE_HEURE),
            'validee_le' => $sortie->validee_at?->format(self::DATE_HEURE),
            'site_nom' => $sortie->site_nom ?? $sortie->site?->nom,
            'destination' => $sortie->destination->value,
            'destination_label' => $sortie->destination->label(),
            'beneficiaire' => $this->beneficiaire($sortie),
            'proprietaire_nom' => $sortie->versVehicule()
                ? ($sortie->proprietaire_nom ?? $sortie->vehicule?->proprietaire?->nom_affichage)
                : null,
            'motif_label' => $sortie->libelleMotif(),
            // Montant figé à la remise, sinon celui figé à la validation ; null avant.
            'montant' => $sortie->estRemise()
                ? ($sortie->montant !== null ? (float) $sortie->montant : null)
                : ($sortie->montant_estime_validation !== null ? (float) $sortie->montant_estime_validation : null),
            'demandeur' => $this->nom($sortie->demandeur),
            'validateur' => $this->nom($sortie->validateur),
            'produits' => $sortie->lignes->map(fn (SortieStockLigne $ligne) => [
                'libelle' => $ligne->libelle_snapshot ?? SortieStockService::libelleVariante($ligne->variante),
                'quantite' => $ligne->quantite,
            ])->values()->all(),
        ];
    }

    /**
     * Fiche d'une sortie, avec les actions que le serveur accepterait pour cet utilisateur.
     *
     * @return array<string, mixed>
     */
    public function fiche(SortieStock $sortie, User $user): array
    {
        $sortie->loadMissing([
            'lignes.variante.produit', 'lignes.variante.valeurs.option', 'retours.ligne', 'retours.auteur.personne', 'site', 'vehicule.proprietaire',
            'siteBeneficiaire', 'demandeur.personne', 'modificateur.personne', 'validateur.personne', 'remetteur.personne', 'annulateur.personne',
        ]);

        $enCours = $sortie->estDemandee() || $sortie->estValidee();
        $disponibles = $enCours ? $this->disponibles($sortie) : [];
        // Valeur estimée au coût moyen du jour pour toute sortie non remise, annulée comprise, comme
        // le bon PDF (décision du 26/12/2026) ; une sortie remise affiche sa valeur figée.
        [$montantEstime, $inconnu] = $sortie->estRemise() ? [null, false] : $this->service->montantEstime($sortie->lignes);

        return [
            ...$this->ligneListe($sortie),
            'site_id' => $sortie->site_id,
            'vehicule_id' => $sortie->vehicule_id,
            'vehicule_categorie' => $sortie->vehicule_categorie ?? $sortie->vehicule?->categorie?->value,
            'site_beneficiaire_id' => $sortie->site_beneficiaire_id,
            'motif' => $sortie->motif->value,
            'motif_precision' => $sortie->motif_precision,
            'observations' => $sortie->observations,
            'imputation' => $sortie->imputation,
            'imputation_label' => match ($sortie->imputation) {
                SortieStock::IMPUTATION_RETENUE_PROPRIETAIRE => 'Retenue sur le propriétaire',
                SortieStock::IMPUTATION_CHARGE_INTERNE => 'Charge interne',
                default => null,
            },
            // Statut de retenue sur les fiches du propriétaire (ADR 0079, STK-064).
            'retenue_label' => app(RetenuesSortiesStockService::class)->libelle($sortie),
            'montant_estime' => $montantEstime,
            'montant_estime_partiel' => $inconnu,
            // Valeur des retours, à la valeur figée de chaque ligne ; la valeur remise ne change pas.
            'montant_retourne' => $sortie->estRemise() && $sortie->retours->isNotEmpty()
                ? (float) $sortie->retours->sum(fn (SortieStockRetour $retour) => (float) $retour->montant)
                : null,
            'regle_validation' => $sortie->regle_validation_snapshot,
            'journal' => array_values(array_filter([
                ['etape' => 'Demandée', 'par' => $this->nom($sortie->demandeur), 'le' => $sortie->created_at?->format(self::DATE_HEURE)],
                $sortie->contenu_modifie_at ? ['etape' => 'Modifiée', 'par' => $this->nom($sortie->modificateur), 'le' => $sortie->contenu_modifie_at->format(self::DATE_HEURE)] : null,
                $sortie->validee_at ? ['etape' => 'Validée', 'par' => $this->nom($sortie->validateur), 'le' => $sortie->validee_at->format(self::DATE_HEURE)] : null,
                $sortie->remise_at ? ['etape' => 'Remise', 'par' => $this->nom($sortie->remetteur), 'le' => $sortie->remise_at->format(self::DATE_HEURE)] : null,
                $sortie->annulee_at ? ['etape' => 'Annulée', 'par' => $this->nom($sortie->annulateur), 'le' => $sortie->annulee_at->format(self::DATE_HEURE), 'motif' => $sortie->motif_annulation] : null,
            ])),
            'lignes' => $sortie->lignes->map(fn (SortieStockLigne $ligne) => [
                'id' => $ligne->id,
                'variante_id' => $ligne->produit_variante_id,
                'libelle' => $ligne->libelle_snapshot ?? SortieStockService::libelleVariante($ligne->variante),
                'reference' => $ligne->reference_snapshot ?? $ligne->variante?->sku,
                'quantite' => $ligne->quantite,
                'qte_retournee' => $ligne->qte_retournee,
                'retournable' => $ligne->quantiteRetournable(),
                'numero_serie' => $ligne->numero_serie,
                'repere' => $ligne->repere,
                'categorie_nom' => $ligne->categorie_nom,
                'valeur_unitaire' => $ligne->valeur_unitaire !== null ? (float) $ligne->valeur_unitaire : null,
                'montant' => $ligne->montant !== null ? (float) $ligne->montant : null,
                'disponible' => $enCours ? ($disponibles[$ligne->produit_variante_id] ?? 0) : null,
            ])->values()->all(),
            'retours' => $sortie->retours->sortByDesc('created_at')->map(fn (SortieStockRetour $retour) => [
                'id' => $retour->id,
                'date' => $retour->date?->format('d/m/Y'),
                'quantite' => $retour->quantite,
                'libelle' => $retour->ligne?->libelle_snapshot,
                'motif' => $retour->motif,
                'montant' => $retour->montant !== null ? (float) $retour->montant : null,
                'par' => $this->nom($retour->auteur),
            ])->values()->all(),
            'historique' => HistoriqueSortieStock::pour($sortie),
            'actions' => $this->actions($sortie, $user),
        ];
    }

    /** Ligne de liste avec les actions de son menu, celles de la fiche. @return array<string, mixed> */
    public function ligneListeAvecActions(SortieStock $sortie, User $user): array
    {
        return $this->ligneListe($sortie) + ['actions' => $this->actions($sortie, $user)];
    }

    /**
     * Actions que le serveur accepterait pour cet utilisateur, selon le statut et les droits ; la
     * même liste sert aux boutons de la fiche et au menu de la ligne. Le serveur revérifie tout.
     *
     * @return array<string, bool|string|null>
     */
    public function actions(SortieStock $sortie, User $user): array
    {
        $peutValider = $sortie->estDemandee() && $user->can('valider', $sortie);
        $motifNonValidable = $peutValider ? $this->service->motifNonValidable($sortie, $user) : null;

        return [
            'modifier' => $sortie->estDemandee() && $user->can('update', $sortie),
            'valider' => $peutValider && $motifNonValidable === null,
            'motif_non_validable' => $motifNonValidable,
            'remettre' => $sortie->estValidee() && $user->can('remettre', $sortie),
            'annuler' => ($sortie->estDemandee() || $sortie->estValidee()) && $user->can('annuler', $sortie),
            'retour' => $sortie->estRemise() && $user->can('retour', $sortie)
                && $sortie->lignes->contains(fn (SortieStockLigne $l) => $l->quantiteRetournable() > 0),
        ];
    }

    /**
     * Options du formulaire de demande : sites d'écriture, véhicules avec propriétaire, sites
     * bénéficiaires, produits gérés en stock dont la catégorie autorise une destination (avec le
     * disponible par site). Le serveur revérifie chaque choix.
     *
     * @return array<string, mixed>
     */
    public function optionsFormulaire(User $user): array
    {
        $orgId = $user->organization_id;
        $sitesEcriture = $this->service->sitesEcriture($user);

        $sites = Site::where('organization_id', $orgId)
            ->when($sitesEcriture !== null, fn ($q) => $q->whereIn('id', $sitesEcriture === [] ? [''] : $sitesEcriture))
            ->orderBy('nom')
            ->get(['id', 'nom']);

        $catalogue = DestinationsSortieService::catalogue($orgId);
        $produits = Produit::with(['produitType', 'variantes.valeurs.option'])
            ->where('organization_id', $orgId)
            ->where('statut', '!=', ProduitStatut::ARCHIVE->value)
            ->orderBy('nom')
            ->get();

        $variantes = [];
        foreach ($produits as $produit) {
            if (! $produit->produitType?->gere_stock) {
                continue;
            }
            $destination = DestinationsSortieService::resoudreDansCatalogue($produit->categorie_id, $catalogue)->destination;
            if (! $destination->autoriseUneDestination()) {
                continue;
            }
            foreach ($produit->variantes as $variante) {
                $variantes[] = [
                    'value' => $variante->id,
                    'label' => $this->libelle($produit, $variante),
                    'reference' => $variante->sku,
                    'vehicule' => $destination->autoriseVehicule(),
                    'interne' => $destination->autoriseInterne(),
                ];
            }
        }

        $stocks = VarianteStock::where('organization_id', $orgId)
            ->whereIn('produit_variante_id', array_column($variantes, 'value') ?: [''])
            ->get(['produit_variante_id', 'site_id', 'qte_stock', 'qte_reservee']);
        $disponibles = [];
        foreach ($stocks as $stock) {
            $disponibles[$stock->produit_variante_id][$stock->site_id] = (int) $stock->qte_stock - (int) $stock->qte_reservee;
        }

        return [
            'sites' => $sites->map(fn (Site $s) => ['value' => $s->id, 'label' => $s->nom])->values(),
            'sites_beneficiaires' => Site::where('organization_id', $orgId)->orderBy('nom')->get(['id', 'nom'])
                ->map(fn (Site $s) => ['value' => $s->id, 'label' => $s->nom])->values(),
            'vehicules' => Vehicule::query()
                ->where('organization_id', $orgId)
                ->whereNotNull('proprietaire_id')
                ->orderBy('nom_vehicule')->orderBy('immatriculation')
                ->get()
                ->map(fn (Vehicule $v) => [
                    'value' => $v->id,
                    'label' => collect([$v->nom_vehicule, $v->immatriculation])
                        ->filter(fn (?string $partie) => filled($partie))
                        ->implode(' — '),
                ])->values(),
            'variantes' => $variantes,
            'disponibles' => (object) $disponibles,
            'motifs' => MotifSortieStock::options(),
            'destinations' => [
                ['value' => DestinationSortie::VEHICULE->value, 'label' => DestinationSortie::VEHICULE->label()],
                ['value' => DestinationSortie::INTERNE->value, 'label' => DestinationSortie::INTERNE->label()],
            ],
        ];
    }

    /** Valeurs d'une sortie pour son formulaire de modification. @return array<string, mixed> */
    public function valeursFormulaire(SortieStock $sortie): array
    {
        $sortie->loadMissing('lignes');

        return [
            'id' => $sortie->id,
            'numero' => $sortie->numero,
            'site_id' => $sortie->site_id,
            'destination' => $sortie->destination->value,
            'vehicule_id' => $sortie->vehicule_id,
            'site_beneficiaire_id' => $sortie->site_beneficiaire_id,
            'motif' => $sortie->motif->value,
            'motif_precision' => $sortie->motif_precision,
            'date_intervention' => $sortie->date_intervention?->toDateString(),
            'observations' => $sortie->observations,
            'lignes' => $sortie->lignes->map(fn (SortieStockLigne $l) => [
                'variante_id' => $l->produit_variante_id,
                'quantite' => $l->quantite,
                'numero_serie' => $l->numero_serie,
                'repere' => $l->repere,
            ])->values()->all(),
        ];
    }

    /**
     * Le véhicule (nom puis immatriculation, figée à la remise) ou le site utilisateur ; jamais le
     * propriétaire, affiché à part sur la fiche.
     */
    private function beneficiaire(SortieStock $sortie): string
    {
        if (! $sortie->versVehicule()) {
            return (string) ($sortie->site_beneficiaire_nom ?? $sortie->siteBeneficiaire?->nom ?? '—');
        }

        return self::libelleVehicule($sortie);
    }

    /** « Nom — immatriculation » du véhicule (immatriculation figée à la remise), comme sur la fiche et le bon. */
    public static function libelleVehicule(SortieStock $sortie): string
    {
        $libelle = collect([$sortie->vehicule?->nom_vehicule, $sortie->vehicule_immatriculation ?? $sortie->vehicule?->immatriculation])
            ->filter(fn (?string $partie) => filled($partie))
            ->implode(' — ');

        return $libelle !== '' ? $libelle : '—';
    }

    /** Disponible (stock − réservé) au site de la sortie, par variante. @return array<string, int> */
    private function disponibles(SortieStock $sortie): array
    {
        return VarianteStock::where('organization_id', $sortie->organization_id)
            ->where('site_id', $sortie->site_id)
            ->whereIn('produit_variante_id', $sortie->lignes->pluck('produit_variante_id')->all() ?: [''])
            ->get(['produit_variante_id', 'qte_stock', 'qte_reservee'])
            ->mapWithKeys(fn (VarianteStock $s) => [$s->produit_variante_id => (int) $s->qte_stock - (int) $s->qte_reservee])
            ->all();
    }

    private function libelle(Produit $produit, ProduitVariante $variante): string
    {
        return $variante->combo_hash === ProduitVariante::COMBO_HASH_DEFAUT
            ? (string) $produit->nom
            : $produit->nom.' — '.EtatStock::libelleVariante($variante);
    }

    private function nom(?User $user): ?string
    {
        return $user ? trim(($user->prenom ?? '').' '.($user->nom ?? '')) : null;
    }
}
