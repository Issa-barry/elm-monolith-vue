<?php

namespace Tests\Feature\Logistique;

use App\Enums\CommissionActivationStatut;
use App\Enums\CommissionGenerationStatut;
use App\Enums\CommissionMode;
use App\Enums\CommissionScopeType;
use App\Enums\CommissionUniteCalcul;
use App\Enums\MotifRetourTransfert;
use App\Enums\StatutCommission;
use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Models\Categorie;
use App\Models\CommissionCibleType;
use App\Models\CommissionEnveloppe;
use App\Models\CommissionEnveloppePart;
use App\Models\CommissionGenerationAttempt;
use App\Models\CommissionProcessus;
use App\Models\CommissionRegle;
use App\Models\EcartRepartition;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivraisonPartageCategorie;
use App\Models\EquipeLivreur;
use App\Models\Livreur;
use App\Models\Organization;
use App\Models\Site;
use App\Models\TransfertActivite;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\Commission\CommissionMonitoringService;
use App\Services\Commission\CommissionProcessusDefaults;
use App\Services\Stock\RegularisationEcartsService;
use App\Services\TransfertLogistiqueService;
use App\Services\TransfertRetourService;
use App\Support\Stock\Ecarts\DecisionRegularisation;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Clôture automatique (ADR 0084, TRL-026 à TRL-029) et équipe figée au départ (TRL-010) : réception
 * approuvée, aucun écart en attente, commissions dues entièrement versées. Un transfert approuvé
 * avant la mise en service ne se clôture jamais par effet indirect.
 */
class ClotureAutomatiqueTransfertTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private Site $source;

    private Site $destination;

    private Vehicule $vehicule;

    private EquipeLivraison $equipe;

    private Livreur $livreur;

    private User $admin;

    private Categorie $categorie;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        Feature::for($this->org)->activate(ModuleFeature::LOGISTIQUE);
        $this->source = $this->site('Source');
        $this->destination = $this->site('Destination');
        $this->vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'livraison_logistique' => true,
            'is_active' => true,
        ]);
        $this->categorie = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Eau']);
        [$this->equipe, $this->livreur] = $this->equipe($this->vehicule);

        $this->admin = User::factory()->create(['organization_id' => $this->org->id]);
        $this->admin->assignRole('admin_entreprise');
        $this->admin->sites()->attach($this->destination->id, ['role' => 'employe', 'is_default' => true]);
        $this->actingAs($this->admin);
    }

    // ── Conditions de clôture (TRL-026, TRL-028) ──────────────────────────────

    /** Sans produit Fabricable ni écart, l'accord est automatique et la clôture suit (TRL-024, TRL-026). */
    public function test_sans_fabricable_ni_ecart_la_reception_cloture_sans_approbation(): void
    {
        $transfert = $this->recu(30, 'materiel');

        $this->assertSame('accord', $transfert->validation_reception);
        $this->assertSame(StatutTransfert::CLOTURE, $transfert->statut);
    }

    public function test_sans_commission_l_approbation_d_un_ecart_documente_cloture(): void
    {
        $transfert = $this->recu(28, 'materiel', 'deterioration');
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->statut);

        $this->approuver($transfert)->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);
        $this->assertSame(1, TransfertActivite::where('action', 'cloture')->count());
    }

    public function test_l_approbation_automatique_cloture_aussi(): void
    {
        $this->destination->update(['approbation_reception_logistique_obligatoire' => false]);

        $this->assertSame(StatutTransfert::CLOTURE, $this->recu(30, 'materiel')->statut);
    }

    public function test_un_refus_ne_cloture_jamais(): void
    {
        $transfert = $this->recu(28, 'materiel', 'deterioration');

        $this->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'refus', 'motif' => 'À revoir'])
            ->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
    }

    public function test_la_commission_due_bloque_jusqu_au_dernier_versement(): void
    {
        $this->bareme($this->equipe, $this->livreur);
        $transfert = $this->recu(30);
        $this->approuver($transfert)->assertSessionHasNoErrors();
        $part = $this->part($transfert);
        $this->assertSame(6000.0, (float) $part->montant_net);
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);

        $this->verser($part, 4000);
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);

        $this->verser($part, 6000);
        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);

        // L'annulation d'un versement laisse le transfert clôturé.
        $this->verser($part, 0);
        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);
    }

    /** ADR 0084, critère 12 : stock déplacé, aucune commission ni alerte malgré un barème actif. */
    public function test_un_produit_fabricable_hors_flotte_ne_genere_aucune_commission_et_se_cloture(): void
    {
        $this->bareme($this->equipe, $this->livreur);
        $transfert = $this->enChargement('fabricable');
        $transfert->update(['mode_transport' => 'autre', 'vehicule_id' => null, 'equipe_livraison_id' => null, 'transporteur_nom' => 'Porteur']);
        TransfertLogistiqueService::avancerStatut($transfert->fresh());
        $this->receptionner($transfert->fresh(), 30);

        $this->approuver($transfert->fresh())->assertSessionHasNoErrors();

        $this->assertSame(0, CommissionEnveloppePart::count());
        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);
        $this->assertCount(0, app(CommissionMonitoringService::class)->anomalies($this->org->id));
    }

    public function test_une_commission_en_erreur_bloque_jusqu_a_sa_relance_et_son_versement(): void
    {
        $this->bareme($this->equipe, $this->livreur);
        $panne = true;
        CommissionEnveloppe::creating(function () use (&$panne) {
            if ($panne) {
                throw new \RuntimeException('Panne simulée');
            }
        });
        $transfert = $this->recu(30);
        $this->approuver($transfert);

        $this->assertSame(CommissionGenerationStatut::ERREUR, CommissionGenerationAttempt::sole()->statut);
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);

        $panne = false;
        $monitoring = app(CommissionMonitoringService::class);
        $monitoring->relancer($this->org->id, [$monitoring->anomalies($this->org->id)->first()['id']], $this->admin->id);
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);

        $this->verser($this->part($transfert), 6000);
        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);
    }

    /** Partage de l'équipe absent : la commission reste à régulariser, le transfert reste ouvert. */
    public function test_une_commission_a_regulariser_ne_cloture_pas_en_silence(): void
    {
        $this->bareme($this->equipe, $this->livreur);
        EquipeLivraisonPartageCategorie::query()->delete();
        $transfert = $this->recu(30);
        $this->approuver($transfert);

        $this->assertNotSame(CommissionGenerationStatut::SUCCES, CommissionGenerationAttempt::sole()->statut);
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
    }

    // ── Écarts (TRL-027) ──────────────────────────────────────────────────────

    public function test_un_manque_en_attente_bloque_jusqu_a_sa_decision(): void
    {
        $transfert = $this->recu(25, 'materiel', 'erreur_chargement');
        $this->approuver($transfert);
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);

        $this->decider($transfert, 2);
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);

        $this->decider($transfert, 3);
        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);
    }

    public function test_un_manque_revenu_par_retour_cloture(): void
    {
        $transfert = $this->recu(25, 'materiel', 'ramene_site_source');
        $this->approuver($transfert);

        TransfertRetourService::enregistrer(
            $transfert->fresh(),
            [['id' => $transfert->lignes()->sole()->id, 'quantite' => 5]],
            MotifRetourTransfert::ERREUR_CHARGEMENT,
        );

        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);
    }

    public function test_une_perte_constatee_ne_bloque_pas(): void
    {
        $transfert = $this->recu(25, 'materiel', 'casse');
        $this->approuver($transfert);

        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);
    }

    // ── Anciens transferts (TRL-029) ──────────────────────────────────────────

    public function test_un_transfert_approuve_avant_la_mise_en_service_reste_receptionne(): void
    {
        $this->bareme($this->equipe, $this->livreur);
        $transfert = $this->recu(25, 'fabricable', 'erreur_chargement');
        $this->approuver($transfert);
        $transfert->fresh()->update(['cloture_automatique' => false]);

        $this->decider($transfert, 5);
        $this->verser($this->part($transfert), (float) $this->part($transfert)->montant_net);

        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
    }

    // ── Équipe figée au départ (TRL-010) ──────────────────────────────────────

    public function test_la_commission_revient_a_l_equipe_qui_est_partie(): void
    {
        $this->bareme($this->equipe, $this->livreur);
        $transfert = $this->parti('fabricable');
        $this->assertSame($this->equipe->id, $transfert->equipe_livraison_id);
        $this->assertNotNull($transfert->equipe_figee_at);

        // Après le départ, le véhicule reçoit une autre équipe, avec son propre partage.
        $this->equipe->update(['vehicule_id' => Vehicule::factory()->create(['organization_id' => $this->org->id])->id]);
        [$nouvelle, $autreLivreur] = $this->equipe($this->vehicule);
        $this->partage($nouvelle, $autreLivreur);

        $this->receptionner($transfert, 30);
        $this->approuver($transfert)->assertSessionHasNoErrors();

        $this->assertSame($this->livreur->id, $this->part($transfert)->beneficiaire_id);
        $this->assertSame($this->equipe->id, $transfert->fresh()->equipe_livraison_id);
    }

    public function test_l_equipe_du_vehicule_au_depart_remplace_celle_de_la_creation(): void
    {
        $transfert = $this->enChargement('materiel');
        $this->equipe->update(['vehicule_id' => Vehicule::factory()->create(['organization_id' => $this->org->id])->id]);
        [$nouvelle] = $this->equipe($this->vehicule);

        TransfertLogistiqueService::avancerStatut($transfert);

        $this->assertSame($nouvelle->id, $transfert->fresh()->equipe_livraison_id);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function site(string $nom): Site
    {
        return Site::create(['organization_id' => $this->org->id, 'nom' => $nom, 'type' => 'depot', 'localisation' => 'Conakry']);
    }

    /** @return array{EquipeLivraison, Livreur} */
    private function equipe(Vehicule $vehicule): array
    {
        $equipe = EquipeLivraison::create(['organization_id' => $this->org->id, 'vehicule_id' => $vehicule->id, 'nom' => 'Équipe', 'is_active' => true]);
        $livreur = Livreur::factory()->create(['organization_id' => $this->org->id]);
        EquipeLivreur::create(['equipe_id' => $equipe->id, 'livreur_id' => $livreur->id, 'taux_commission' => 100]);

        return [$equipe, $livreur];
    }

    /** 200 GNF par unité, tout au livreur de l'équipe. */
    private function bareme(EquipeLivraison $equipe, Livreur $livreur): void
    {
        $processus = CommissionProcessusDefaults::resoudreOuCreer($this->org->id, CommissionProcessus::CODE_LOGISTIQUE_TRANSFERT);
        $processus->update(['statut' => CommissionActivationStatut::ACTIF->value]);
        CommissionRegle::create([
            'organization_id' => $this->org->id,
            'processus_id' => $processus->id,
            'libelle' => 'Livraison',
            'scope_type' => CommissionScopeType::GLOBAL->value,
            'cible_type' => CommissionCibleType::CODE_EQUIPE_LIVRAISON,
            'mode' => CommissionMode::A_REPARTIR->value,
            'unite_calcul' => CommissionUniteCalcul::PAR_UNITE_VENDUE->value,
            'montant' => 200,
            'effective_from' => now()->subDay()->toDateString(),
            'statut' => 'active',
        ]);
        $this->partage($equipe, $livreur);
    }

    private function partage(EquipeLivraison $equipe, Livreur $livreur): void
    {
        EquipeLivraisonPartageCategorie::create([
            'equipe_id' => $equipe->id,
            'categorie_id' => $this->categorie->id,
            'processus_id' => CommissionProcessusDefaults::resoudreOuCreer($this->org->id, CommissionProcessus::CODE_LOGISTIQUE_TRANSFERT)->id,
            'livreur_id' => $livreur->id,
            'part_pourcentage' => 0,
            'montant_unitaire' => 200,
            'effective_from' => now()->subDay(),
        ]);
    }

    private function enChargement(string $type): TransfertLogistique
    {
        $varianteId = $this->makeProduitAvecVariante($this->org, ['nom' => 'Bidon', 'type' => $type, 'categorie_id' => $this->categorie->id])->variantePrincipale()->first()->id;
        VarianteStock::create(['organization_id' => $this->org->id, 'produit_variante_id' => $varianteId, 'site_id' => $this->source->id, 'qte_stock' => 100]);

        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->destination->id,
            'vehicule_id' => $this->vehicule->id,
            'equipe_livraison_id' => $this->equipe->id,
            'statut' => StatutTransfert::CHARGEMENT,
        ]);
        TransfertLigne::create(['transfert_logistique_id' => $transfert->id, 'variante_id' => $varianteId, 'quantite_demandee' => 30, 'quantite_chargee' => 30]);

        return $transfert;
    }

    private function parti(string $type): TransfertLogistique
    {
        $transfert = $this->enChargement($type);
        TransfertLogistiqueService::avancerStatut($transfert);

        return $transfert->fresh();
    }

    private function receptionner(TransfertLogistique $transfert, int $recue, ?string $motif = null): void
    {
        $ligne = $transfert->lignes()->sole();
        $ligne->update(['quantite_recue' => $recue, 'ecart_type' => $recue === 30 ? 'conforme' : null]);

        TransfertLogistiqueService::avancerStatut($transfert->fresh(), ecarts: $motif === null ? [] : [[
            'id' => $ligne->id,
            'ecarts' => [['motif' => $motif, 'quantite' => 30 - $recue]],
        ]]);
    }

    private function recu(int $recue, string $type = 'fabricable', ?string $motif = null): TransfertLogistique
    {
        $transfert = $this->parti($type);
        $this->receptionner($transfert, $recue, $motif);

        return $transfert->fresh();
    }

    private function approuver(TransfertLogistique $transfert): TestResponse
    {
        return $this->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'accord']);
    }

    private function decider(TransfertLogistique $transfert, int $quantite): void
    {
        $part = EcartRepartition::where('motif', 'erreur_chargement')->sole();
        RegularisationEcartsService::decider($transfert->fresh(), $part->id, DecisionRegularisation::CLASSEE_SANS_SUITE, $quantite, 'Sans suite', null, $this->admin->id);
    }

    private function part(TransfertLogistique $transfert): CommissionEnveloppePart
    {
        return CommissionEnveloppePart::whereHas('enveloppe', fn ($q) => $q->where('source_id', $transfert->id))->sole();
    }

    /** Montant versé porté sur la part puis recalcul de l'enveloppe, comme le paiement d'une fiche. */
    private function verser(CommissionEnveloppePart $part, float $montant): void
    {
        // La validation de la période active d'abord la commission créée.
        $part->enveloppe->update(['statut' => StatutCommission::IMPAYE]);
        $part->update(['montant_verse' => $montant]);
        $part->enveloppe->recalculStatutGlobal();
    }
}
