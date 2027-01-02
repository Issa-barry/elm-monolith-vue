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
use App\Services\Vehicules\BlocageChargementVehiculeService;
use App\Support\Commission\EligibiliteCommissionTransfert;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Création et modification d'un transfert, communes au web et à l'API (ADR 0084, section 8) : moyen de
 * transport, véhicule non bloqué, capacité à deux niveaux, partage de commission, variantes, stock
 * disponible au site de départ, trace et notification de l'équipe.
 */
final class CreationTransfertService
{
    public function __construct(
        private readonly TransportTransfertService $transports,
        private readonly ControleChargeTransfertService $charges,
    ) {}

    /**
     * @param  array<string, mixed>  $data  données validées, site de départ compris
     *
     * @throws ValidationException
     */
    public function creer(string $orgId, array $data): TransfertLogistique
    {
        ['transport' => $transport, 'vehicule' => $vehicule] = $this->transports->resoudre($orgId, $data);
        $lignes = $this->lignes($orgId, $data['lignes']);

        if ($vehicule !== null) {
            BlocageChargementVehiculeService::exigerChargeable($orgId, $vehicule->id);
            $this->charges->exigerAffectation($vehicule, $lignes);
            $this->verifierPartageLivraison(['vehicule_id' => $vehicule->id, 'lignes' => $lignes], $orgId);
        }

        $transfert = DB::transaction(function () use ($orgId, $data, $transport, $lignes) {
            // Stock contrôlé avant toute création.
            $this->exigerStock($data['site_source_id'], $lignes);

            $transfert = TransfertLogistique::create([
                'organization_id' => $orgId,
                'site_source_id' => $data['site_source_id'],
                'site_destination_id' => $data['site_destination_id'],
                ...$transport,
                'date_depart_prevue' => $data['date_depart_prevue'] ?? null,
                'date_arrivee_prevue' => $data['date_arrivee_prevue'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->enregistrerLignes($transfert, $lignes);

            TransfertActiviteService::log($transfert, 'creation');

            return $transfert;
        });

        if ($transfert->equipe_livraison_id) {
            NotifierLivreursTransfertJob::dispatch($transfert->id, $transfert->reference);
        }

        return $transfert;
    }

    /**
     * Modification d'un brouillon (TRL-003) : mêmes contrôles que la création ; le site de départ ne
     * change jamais. Le partage de commission n'est revu que si le véhicule change.
     *
     * @param  array<string, mixed>  $data  données validées
     *
     * @throws ValidationException
     */
    public function modifier(TransfertLogistique $transfert, array $data): void
    {
        $orgId = $transfert->organization_id;
        ['transport' => $transport, 'vehicule' => $vehicule] = $this->transports->resoudre($orgId, $data);
        $lignes = $this->lignes($orgId, $data['lignes']);

        if ($vehicule !== null) {
            BlocageChargementVehiculeService::exigerChargeable($orgId, $vehicule->id);
            $this->charges->exigerAffectation($vehicule, $lignes);
            if ($vehicule->id !== $transfert->vehicule_id) {
                $this->verifierPartageLivraison(['vehicule_id' => $vehicule->id, 'lignes' => $lignes], $orgId);
            }
        }

        DB::transaction(function () use ($transfert, $data, $transport, $lignes) {
            $verrouille = TransfertLogistique::whereKey($transfert->getKey())->lockForUpdate()->firstOrFail();
            if (! $verrouille->isEditable()) {
                throw ValidationException::withMessages(['lignes' => 'Ce transfert n\'est plus en brouillon : il ne peut plus être modifié. Actualisez la page.']);
            }

            // Stock contrôlé avant toute modification, comme à la création.
            $this->exigerStock($verrouille->site_source_id, $lignes);

            $verrouille->update([
                'site_destination_id' => $data['site_destination_id'],
                ...$transport,
                'date_depart_prevue' => $data['date_depart_prevue'] ?? null,
                'date_arrivee_prevue' => $data['date_arrivee_prevue'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $verrouille->lignes()->delete();
            $this->enregistrerLignes($verrouille, $lignes);
        });

        $transfert->refresh();
    }

    /**
     * Lignes résolues : variante précise d'un produit géré en stock, une seule fois par transfert
     * (TRL-001, TRL-002), avec le libellé du produit à figer.
     *
     * @param  array<int, array<string, mixed>>  $lignes
     * @return list<array{produit_id: string, variante_id: string, produit_libelle: string, quantite_demandee: int, notes: ?string}>
     *
     * @throws ValidationException
     */
    private function lignes(string $orgId, array $lignes): array
    {
        $resolues = [];
        foreach ($lignes as $ligne) {
            $variante = $this->variante($orgId, $ligne);
            if (isset($resolues[$variante->id])) {
                $this->refuserLigne("« {$variante->designation} » figure sur plusieurs lignes : regroupez la quantité sur une seule ligne.");
            }

            $resolues[$variante->id] = [
                'produit_id' => $variante->produit_id,
                'variante_id' => $variante->id,
                'produit_libelle' => Str::limit($variante->designation, 497),
                'quantite_demandee' => (int) $ligne['quantite_demandee'],
                'notes' => $ligne['notes'] ?? null,
            ];
        }

        return array_values($resolues);
    }

    /**
     * @param  list<array{variante_id: string, quantite_demandee: int}>  $lignes
     *
     * @throws ValidationException
     */
    private function exigerStock(string $siteSourceId, array $lignes): void
    {
        $erreurs = [];
        TransfertLogistiqueService::verifierDisponibiliteLignes(
            $siteSourceId,
            array_map(fn (array $l) => ['variante_id' => $l['variante_id'], 'quantite' => $l['quantite_demandee']], $lignes),
            $erreurs,
        );

        if ($erreurs !== []) {
            throw ValidationException::withMessages(['lignes' => $erreurs]);
        }
    }

    /** @param  list<array<string, mixed>>  $lignes */
    private function enregistrerLignes(TransfertLogistique $transfert, array $lignes): void
    {
        foreach ($lignes as $ligne) {
            $transfert->lignes()->create(Arr::except($ligne, 'produit_id'));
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
                'Impossible d\'utiliser ce véhicule pour ce transfert : le partage de commission du véhicule %s n\'est pas conforme pour le processus « Transfert logistique ». %s Corrigez la répartition de l\'équipe avant de continuer.',
                $vehicule->nom_vehicule,
                $nonConformites->map(fn (array $nc) => CommissionPartageLivraisonCategorieChecker::libelleNonConformite($nc))->implode(' '),
            ),
        ]);
    }

    /**
     * Variante à transférer : celle demandée, ou l'unique variante du produit (application qui n'envoie
     * encore que le produit).
     *
     * @throws ValidationException
     */
    private function variante(string $orgId, array $ligne): ProduitVariante
    {
        $produit = Produit::with(['variantes', 'produitType'])->where('organization_id', $orgId)->findOrFail($ligne['produit_id']);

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
