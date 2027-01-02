<?php

namespace App\Services\Logistique;

use App\Jobs\NotifierLivreursTransfertJob;
use App\Models\CommissionProcessus;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Models\TransfertLogistique;
use App\Models\Vehicule;
use App\Services\Commission\CommissionPartageLivraisonCategorieChecker;
use App\Services\TransfertActiviteService;
use App\Services\TransfertLogistiqueService;
use App\Services\VehiculeCapaciteService;
use App\Services\Vehicules\BlocageChargementVehiculeService;
use App\Support\Commission\EligibiliteCommissionTransfert;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Création d'un transfert, commune au web et à l'API (ADR 0084, section 8) : véhicule non bloqué,
 * capacité par catégorie, partage de commission, variantes, stock disponible au site de départ, trace
 * et notification de l'équipe. La modification web réutilise les mêmes contrôles.
 */
final class CreationTransfertService
{
    public function __construct(private readonly VehiculeCapaciteService $capacites) {}

    /**
     * @param  array<string, mixed>  $data  données validées, site de départ compris
     *
     * @throws ValidationException
     */
    public function creer(string $orgId, array $data): TransfertLogistique
    {
        BlocageChargementVehiculeService::exigerChargeable($orgId, $data['vehicule_id'] ?? null);
        $this->verifierCapacite($data);
        $this->verifierPartageLivraison($data, $orgId);

        $transfert = DB::transaction(function () use ($orgId, $data) {
            // Lignes et stock contrôlés avant toute création.
            $lignes = $this->lignesControlees($data['site_source_id'], $data['lignes']);

            $transfert = TransfertLogistique::create([
                'organization_id' => $orgId,
                'site_source_id' => $data['site_source_id'],
                'site_destination_id' => $data['site_destination_id'],
                'vehicule_id' => $data['vehicule_id'] ?? null,
                'equipe_livraison_id' => $data['equipe_livraison_id'] ?? null,
                'date_depart_prevue' => $data['date_depart_prevue'] ?? null,
                'date_arrivee_prevue' => $data['date_arrivee_prevue'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($lignes as $ligne) {
                $transfert->lignes()->create($ligne);
            }

            TransfertActiviteService::log($transfert, 'creation');

            return $transfert;
        });

        if ($transfert->equipe_livraison_id) {
            NotifierLivreursTransfertJob::dispatch($transfert->id, $transfert->reference);
        }

        return $transfert;
    }

    /**
     * Lignes prêtes à enregistrer : variante résolue, une seule ligne par variante, stock disponible
     * au site de départ.
     *
     * @param  array<int, array<string, mixed>>  $lignes
     * @return list<array{variante_id: string, quantite_demandee: int, notes: ?string}>
     *
     * @throws ValidationException
     */
    public function lignesControlees(string $siteSourceId, array $lignes): array
    {
        $parVariante = [];
        foreach ($lignes as $ligne) {
            $variante = $this->variante($ligne);
            $parVariante[$variante->id] ??= [
                'variante_id' => $variante->id,
                'quantite_demandee' => (int) $ligne['quantite_demandee'],
                'notes' => $ligne['notes'] ?? null,
            ];
        }
        $controlees = array_values($parVariante);

        $erreurs = [];
        TransfertLogistiqueService::verifierDisponibiliteLignes(
            $siteSourceId,
            array_map(fn (array $l) => ['variante_id' => $l['variante_id'], 'quantite' => $l['quantite_demandee']], $controlees),
            $erreurs,
        );

        if ($erreurs !== []) {
            throw ValidationException::withMessages(['lignes' => $erreurs]);
        }

        return $controlees;
    }

    /**
     * Même contrôle que la vente web et le PDV, sans exiger un chargement complet : un transfert peut
     * charger moins que la capacité du véhicule, jamais plus.
     *
     * @throws ValidationException
     */
    public function verifierCapacite(array $data): void
    {
        $vehicule = Vehicule::query()->find($data['vehicule_id'] ?? null);

        if ($vehicule !== null) {
            $this->capacites->verifier($vehicule, $data['lignes'] ?? [], 'quantite_demandee', false);
        }
    }

    /**
     * Garde-fou préventif, symétrique à CommandeVenteFormBuilder::ensurePartageLivraisonCategorieConfigure() :
     * évite un transfert réceptionné dont la commission reste « à régulariser » faute de partage
     * Livreur conforme pour une catégorie transférée (incident CMD-300826-007). La configuration peut
     * encore changer avant la génération : le contrôle réduit le risque, il ne l'élimine pas.
     *
     * @throws ValidationException
     */
    public function verifierPartageLivraison(array $data, string $orgId): void
    {
        $vehicule = Vehicule::query()->with('equipe')->find($data['vehicule_id'] ?? null);
        if (! $vehicule || ! $vehicule->equipe) {
            return;
        }

        // Seules les lignes Fabricable ouvrent droit à commission (ADR 0078) : le partage d'une
        // catégorie de matériel n'est jamais exigé.
        $categorieIds = CommissionPartageLivraisonCategorieChecker::categorieIdsDepuisLignes(
            EligibiliteCommissionTransfert::lignesSaisiesEligibles($data['lignes'] ?? []),
        );

        // Partage CONFORME exigé (somme exacte + chaque membre actif présent), plus seulement
        // existant — décision du 24/09/2026, même juge que la vente.
        $nonConformites = CommissionPartageLivraisonCategorieChecker::nonConformites(
            $orgId,
            $vehicule->equipe,
            CommissionProcessus::CODE_LOGISTIQUE_TRANSFERT,
            $vehicule->type_vehicule_id,
            $categorieIds,
            Carbon::today(),
        );

        if ($nonConformites->isEmpty()) {
            return;
        }

        throw ValidationException::withMessages([
            'vehicule_id' => sprintf(
                'Impossible de créer ce transfert : le partage de commission du véhicule %s n\'est pas conforme pour le processus « Transfert logistique ». %s Corrigez la répartition de l\'équipe avant de continuer.',
                $vehicule->nom_vehicule,
                $nonConformites->map(fn (array $nc) => CommissionPartageLivraisonCategorieChecker::libelleNonConformite($nc))->implode(' '),
            ),
        ]);
    }

    /**
     * Variante à transférer : celle demandée, ou l'unique variante du produit. Les formulaires ne
     * proposent encore qu'un choix de produit.
     *
     * @throws ValidationException
     */
    private function variante(array $ligne): ProduitVariante
    {
        $produit = Produit::with(['variantes', 'produitType'])->findOrFail($ligne['produit_id']);

        // Un service ne se transfère pas : il n'a pas de stock (ADR 0084, critère 8).
        if (! $produit->produitType?->gere_stock) {
            $this->refuserLigne("Le produit « {$produit->nom} » ne gère pas de stock : il ne se transfère pas.");
        }

        if (! empty($ligne['variante_id'])) {
            // Une variante d'un autre produit contournerait le contrôle de capacité par catégorie.
            return $produit->variantes->firstWhere('id', $ligne['variante_id'])
                ?? $this->refuserLigne("La déclinaison demandée n'appartient pas au produit « {$produit->nom} ».");
        }

        return match ($produit->variantes->count()) {
            1 => $produit->variantes->first(),
            0 => $this->refuserLigne("Le produit « {$produit->nom} » n'a aucune variante disponible."),
            default => $this->refuserLigne("Le produit « {$produit->nom} » a plusieurs déclinaisons — précisez la variante à transférer."),
        };
    }

    private function refuserLigne(string $message): never
    {
        throw ValidationException::withMessages(['lignes' => $message]);
    }
}
