<?php

namespace App\Support\Stock\Transferts;

use App\Enums\ProduitStatut;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Models\TransfertStock;
use App\Models\TransfertStockLigne;
use App\Models\User;
use App\Models\VarianteStock;
use App\Services\Stock\SortieStockService;
use App\Services\Stock\TransfertStockService;
use App\Support\Stock\EtatStock;

/**
 * Données des écrans des transferts de stock (ADR 0079, lot 5) : ligne de liste, fiche, options du
 * formulaire. Aucune règle métier : les actions affichées viennent de TransfertStockService, qui
 * revérifie tout à l'exécution.
 */
final class PresentationTransfertStock
{
    private const DATE_HEURE = 'd/m/Y H:i';

    public function __construct(private readonly TransfertStockService $service) {}

    /** @return array<string, mixed> */
    public function ligneListe(TransfertStock $transfert): array
    {
        return [
            'id' => $transfert->id,
            'numero' => $transfert->numero,
            'statut' => $transfert->statut->value,
            'statut_label' => $transfert->statut_label,
            'cree_le' => $transfert->created_at?->format('d/m/Y'),
            'date_expedition' => $transfert->date_expedition?->format('d/m/Y'),
            'date_reception' => $transfert->date_reception?->format('d/m/Y'),
            // Ancienneté du transit en jours (STK-033) : affichée seulement pour un transfert en transit.
            'jours_en_transit' => $transfert->estExpedie() && $transfert->date_expedition
                ? (int) $transfert->date_expedition->diffInDays(now()->startOfDay())
                : null,
            'site_source_nom' => $transfert->siteSource?->nom,
            'site_destination_nom' => $transfert->siteDestination?->nom,
            'nb_articles' => (int) ($transfert->lignes_sum_qte_demandee ?? 0),
            'demandeur' => $this->nom($transfert->demandeur),
        ];
    }

    /**
     * Fiche d'un transfert, avec les actions que le serveur accepterait pour cet utilisateur.
     *
     * @return array<string, mixed>
     */
    public function fiche(TransfertStock $transfert, User $user): array
    {
        $transfert->loadMissing([
            'lignes.variante.produit', 'siteSource', 'siteDestination', 'demandeur.personne', 'modificateur.personne',
            'validateur.personne', 'expediteur.personne', 'receptionnaire.personne', 'cloturateur.personne', 'annulateur.personne',
        ]);
        $transfert->loadSum('lignes', 'qte_demandee');

        $enCours = $transfert->estDemande() || $transfert->estValide();
        $disponibles = $enCours ? $this->disponibles($transfert) : [];

        return [
            ...$this->ligneListe($transfert),
            'site_source_id' => $transfert->site_source_id,
            'site_destination_id' => $transfert->site_destination_id,
            'observations' => $transfert->observations,
            'motif_reliquat' => $transfert->motif_reliquat,
            'motif_non_recu' => $transfert->motif_non_recu,
            'motif_annulation' => $transfert->motif_annulation,
            'journal' => array_values(array_filter([
                $this->etape('Demandé', $transfert->demandeur, $transfert->created_at),
                $transfert->contenu_modifie_at ? $this->etape('Modifié', $transfert->modificateur, $transfert->contenu_modifie_at) : null,
                $transfert->validee_at ? $this->etape('Validé', $transfert->validateur, $transfert->validee_at) : null,
                $transfert->expediee_at ? $this->etape('Expédié', $transfert->expediteur, $transfert->expediee_at, $transfert->motif_reliquat) : null,
                $transfert->recue_at ? $this->etape('Reçu', $transfert->receptionnaire, $transfert->recue_at) : null,
                $transfert->cloturee_non_recue_at ? $this->etape('Clos non reçu', $transfert->cloturateur, $transfert->cloturee_non_recue_at, $transfert->motif_non_recu) : null,
                $transfert->annulee_at ? $this->etape('Annulé', $transfert->annulateur, $transfert->annulee_at, $transfert->motif_annulation) : null,
            ])),
            'lignes' => $transfert->lignes->sortBy('libelle_snapshot')->map(fn (TransfertStockLigne $ligne) => [
                'id' => $ligne->id,
                'variante_id' => $ligne->produit_variante_id,
                'libelle' => $ligne->libelle_snapshot ?? SortieStockService::libelleVariante($ligne->variante),
                'reference' => $ligne->variante?->sku,
                'qte_demandee' => $ligne->qte_demandee,
                'qte_validee' => $ligne->qte_validee,
                'qte_expediee' => $ligne->qte_expediee,
                'qte_recue' => $ligne->qte_recue,
                'motif_ecart' => $ligne->motif_ecart,
                'valeur_unitaire' => $ligne->valeur_unitaire !== null ? (float) $ligne->valeur_unitaire : null,
                'disponible' => $enCours ? ($disponibles[$ligne->produit_variante_id] ?? 0) : null,
            ])->values()->all(),
            'actions' => $this->service->actionsPossibles($transfert, $user),
        ];
    }

    /**
     * Options du formulaire : sites de départ de l'utilisateur, tous les sites actifs comme
     * destination, produits transférables (gérés en stock, non fabriqués) avec le disponible par
     * site. Le serveur revérifie chaque choix.
     *
     * @return array<string, mixed>
     */
    public function optionsFormulaire(User $user): array
    {
        $orgId = $user->organization_id;
        $sitesEcriture = $this->service->sitesEcriture($user);
        $sitesActifs = Site::where('organization_id', $orgId)->actives()->orderBy('nom')->get(['id', 'nom']);

        $variantes = [];
        $produits = Produit::with(['produitType', 'variantes.valeurs.option'])
            ->where('organization_id', $orgId)
            ->where('statut', '!=', ProduitStatut::ARCHIVE->value)
            ->orderBy('nom')
            ->get();
        foreach ($produits as $produit) {
            if (! TransfertStockService::produitTransferable($produit)) {
                continue;
            }
            foreach ($produit->variantes as $variante) {
                $variantes[] = ['value' => $variante->id, 'label' => $this->libelle($produit, $variante), 'reference' => $variante->sku];
            }
        }

        $disponibles = [];
        VarianteStock::where('organization_id', $orgId)
            ->whereIn('produit_variante_id', array_column($variantes, 'value') ?: [''])
            ->get(['produit_variante_id', 'site_id', 'qte_stock', 'qte_reservee'])
            ->each(function (VarianteStock $stock) use (&$disponibles) {
                $disponibles[$stock->produit_variante_id][$stock->site_id] = (int) $stock->qte_stock - (int) $stock->qte_reservee;
            });

        return [
            'sites_source' => $sitesActifs
                ->filter(fn (Site $s) => $sitesEcriture === null || in_array($s->id, $sitesEcriture, true))
                ->map(fn (Site $s) => ['value' => $s->id, 'label' => $s->nom])->values(),
            'sites_destination' => $sitesActifs->map(fn (Site $s) => ['value' => $s->id, 'label' => $s->nom])->values(),
            'variantes' => $variantes,
            'disponibles' => (object) $disponibles,
        ];
    }

    /** Valeurs d'une demande pour son formulaire de modification. @return array<string, mixed> */
    public function valeursFormulaire(TransfertStock $transfert): array
    {
        $transfert->loadMissing('lignes');

        return [
            'id' => $transfert->id,
            'numero' => $transfert->numero,
            'site_source_id' => $transfert->site_source_id,
            'site_destination_id' => $transfert->site_destination_id,
            'observations' => $transfert->observations,
            'lignes' => $transfert->lignes->map(fn (TransfertStockLigne $l) => [
                'variante_id' => $l->produit_variante_id,
                'quantite' => $l->qte_demandee,
            ])->values()->all(),
        ];
    }

    /** @return array<string, int> disponible (stock − réservé) au site de départ, par variante */
    private function disponibles(TransfertStock $transfert): array
    {
        return VarianteStock::where('organization_id', $transfert->organization_id)
            ->where('site_id', $transfert->site_source_id)
            ->whereIn('produit_variante_id', $transfert->lignes->pluck('produit_variante_id')->all() ?: [''])
            ->get(['produit_variante_id', 'qte_stock', 'qte_reservee'])
            ->mapWithKeys(fn (VarianteStock $s) => [$s->produit_variante_id => (int) $s->qte_stock - (int) $s->qte_reservee])
            ->all();
    }

    /** @return array{etape: string, par: ?string, le: ?string, motif: ?string} */
    private function etape(string $etape, ?User $user, mixed $date, ?string $motif = null): array
    {
        return ['etape' => $etape, 'par' => $this->nom($user), 'le' => $date?->format(self::DATE_HEURE), 'motif' => $motif];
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
