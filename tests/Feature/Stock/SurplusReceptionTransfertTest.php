<?php

namespace Tests\Feature\Stock;

use App\Enums\StatutCommission;
use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Models\CommissionLogistique;
use App\Models\EcartRegularisation;
use App\Models\EcartRepartition;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Site;
use App\Models\TransfertActivite;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\Logistique\ClotureTransfertService;
use App\Services\Logistique\SurplusReceptionService;
use App\Services\TransfertLogistiqueService;
use App\Support\Stock\Ecarts\DecisionRegularisation;
use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\TraitementSurplus;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Surplus de réception d'un transfert saisi dans la quantité reçue et traité dès la réception (ADR
 * 0081, révision du 20/12/2026) : le traitement proposé n'est exécuté qu'à l'accord (REGUL-002),
 * avec les droits de celui qui le donne ; un retour au site source ne crée aucun mouvement et attend
 * la confirmation de son arrivée ; la clôture attend que tous les surplus soient traités.
 */
class SurplusReceptionTransfertTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private Site $source;

    private Site $destination;

    private Vehicule $vehicule;

    private User $admin;

    private string $varianteId;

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
            'livraison_vente' => false,
            'livraison_logistique' => true,
            'is_active' => true,
        ]);
        $this->varianteId = $this->makeProduitAvecVariante($this->org, ['nom' => 'Bidon', 'type' => 'fabricable'])->variantePrincipale()->first()->id;

        $this->admin = User::factory()->create(['organization_id' => $this->org->id]);
        $this->admin->assignRole('admin_entreprise');
        $this->admin->sites()->attach($this->destination->id, ['role' => 'employe', 'is_default' => true]);
        $this->actingAs($this->admin);
    }

    // ── Proposition : aucun mouvement avant l'accord ──────────────────────────

    public function test_la_proposition_n_est_pas_executee_avant_l_accord(): void
    {
        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::CONSERVER);

        $this->assertSame([70, 30], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertSame(0, EcartRegularisation::count());
        $part = $this->surplus();
        $this->assertSame([TraitementSurplus::CONSERVER, EcartRepartition::REGULARISATION_EN_ATTENTE], [$part->traitement_propose, $part->regularisation_statut]);
        $this->assertSame(1, SurplusReceptionService::nombreNonTraites($transfert));
    }

    // ── Accord : exécution des traitements proposés ───────────────────────────

    public function test_conserver_a_l_accord_sort_du_site_source_et_entre_a_destination(): void
    {
        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::CONSERVER);

        $this->approuver($transfert)->assertSessionHasNoErrors()->assertSessionMissing('warning');

        // 2 de plus à destination, 2 de moins à la source : jamais de stock compté deux fois.
        $this->assertSame([68, 32], [$this->stock($this->source), $this->stock($this->destination)]);
        $decision = EcartRegularisation::sole();
        $this->assertSame([DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, 2, $this->admin->id], [$decision->decision, $decision->quantite, $decision->auteur_id]);
        $this->assertSame(EcartRepartition::REGULARISATION_REGULARISEE, $this->surplus()->regularisation_statut);
        $this->assertSame('accord', $transfert->fresh()->validation_reception);
        $this->assertSame(0, SurplusReceptionService::nombreNonTraites($transfert));
    }

    public function test_retourner_a_l_accord_ne_cree_aucun_mouvement_et_attend_l_arrivee(): void
    {
        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::RETOURNER);

        $this->approuver($transfert)->assertSessionHasNoErrors();

        $this->assertSame([70, 30], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertSame(0, MouvementStock::where('source_type', EcartRegularisation::class)->count());
        $decision = EcartRegularisation::sole();
        $this->assertSame([DecisionRegularisation::RETOUR_SURPLUS, null], [$decision->decision, $decision->source_type]);
        $this->assertSame(EcartRepartition::REGULARISATION_RETOUR_EN_COURS, $this->surplus()->regularisation_statut);
        $this->assertSame(1, SurplusReceptionService::nombreNonTraites($transfert));
    }

    public function test_classer_sans_suite_a_l_accord_garde_la_justification(): void
    {
        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::CLASSER, 'Bidons vides comptés par erreur');

        $this->approuver($transfert)->assertSessionHasNoErrors();

        $this->assertSame([70, 30], [$this->stock($this->source), $this->stock($this->destination)]);
        $decision = EcartRegularisation::sole();
        $this->assertSame([DecisionRegularisation::CLASSEE_SANS_SUITE, 'Bidons vides comptés par erreur'], [$decision->decision, $decision->commentaire]);
        $this->assertSame(EcartRepartition::REGULARISATION_CLASSEE_SANS_SUITE, $this->surplus()->regularisation_statut);
    }

    public function test_le_responsable_peut_remplacer_le_traitement_propose_a_l_accord(): void
    {
        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::CONSERVER);
        $part = $this->surplus();

        $this->approuver($transfert, [$part->id => ['traitement' => 'retourner']])->assertSessionHasNoErrors();

        $this->assertSame([70, 30], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertSame(DecisionRegularisation::RETOUR_SURPLUS, EcartRegularisation::sole()->decision);
        // La proposition reste au journal telle qu'elle a été faite.
        $this->assertSame(TraitementSurplus::CONSERVER, $part->fresh()->traitement_propose);
    }

    public function test_stock_source_insuffisant_l_accord_passe_et_le_surplus_reste_en_attente(): void
    {
        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::CONSERVER);
        VarianteStock::where('produit_variante_id', $this->varianteId)->where('site_id', $this->source->id)->update(['qte_stock' => 1]);

        $this->approuver($transfert)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning', fn (string $message) => str_contains($message, 'Stock disponible insuffisant au site source'));

        $this->assertSame('accord', $transfert->fresh()->validation_reception);
        $this->assertSame([1, 30], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertSame(0, EcartRegularisation::count());
        $this->assertSame(EcartRepartition::REGULARISATION_EN_ATTENTE, $this->surplus()->regularisation_statut);
    }

    public function test_l_avertissement_du_surplus_en_attente_arrive_sur_la_fiche_du_transfert(): void
    {
        // Recette SUR-08 : le message est partagé à la page (flash.warning), avec le succès.
        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::CONSERVER);
        VarianteStock::where('produit_variante_id', $this->varianteId)->where('site_id', $this->source->id)->update(['qte_stock' => 1]);

        $this->followingRedirects()
            ->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'accord'])
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Logistique/Show')
                ->where('flash.success', 'Réception approuvée. Commission générée automatiquement.')
                ->where('flash.warning', fn (string $message) => str_contains($message, 'Stock disponible insuffisant au site source')));
    }

    public function test_sans_la_permission_de_regulariser_le_surplus_reste_en_attente(): void
    {
        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::CONSERVER);
        $transfert->update(['validation_reception' => 'accord', 'validated_by' => $this->admin->id, 'validated_at' => now()]);
        $sansDroit = $this->utilisateur(['logistique.read'], $this->destination);

        $restes = SurplusReceptionService::executerApresAccord($transfert->fresh(), $sansDroit);

        $this->assertSame(['Surplus de 2 : « Conserver à destination » reste à décider par un utilisateur habilité.'], $restes);
        $this->assertSame(0, EcartRegularisation::count());
        $this->assertSame(EcartRepartition::REGULARISATION_EN_ATTENTE, $this->surplus()->regularisation_statut);
    }

    public function test_accord_automatique_execute_la_proposition_avec_les_droits_du_receptionnaire(): void
    {
        $this->destination->update(['approbation_reception_logistique_obligatoire' => false]);

        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::CONSERVER);

        $this->assertSame('accord', $transfert->fresh()->validation_reception);
        $this->assertSame([68, 32], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertSame(DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, EcartRegularisation::sole()->decision);
    }

    // ── Arrivée du surplus retourné ───────────────────────────────────────────

    public function test_confirmer_l_arrivee_sans_mouvement_traite_le_surplus(): void
    {
        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::RETOURNER);
        $this->approuver($transfert);
        $retour = EcartRegularisation::sole();

        $this->confirmerArrivee($transfert, $retour)->assertSessionHasNoErrors()->assertRedirect("/backoffice/logistique/{$transfert->id}");

        $this->assertNotNull($retour->fresh()->arrivee_confirmee_at);
        $this->assertSame($this->admin->id, $retour->fresh()->arrivee_confirmee_par_id);
        $this->assertSame([70, 30], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertSame(0, MouvementStock::where('source_type', EcartRegularisation::class)->count());
        $this->assertSame(EcartRepartition::REGULARISATION_REGULARISEE, $this->surplus()->regularisation_statut);
        $this->assertSame(1, TransfertActivite::where('action', 'surplus_arrivee_confirmee')->count());

        // Une seule confirmation.
        $this->confirmerArrivee($transfert, $retour)->assertSessionHasErrors('regularisation');
    }

    public function test_confirmer_l_arrivee_exige_la_permission_du_retour_et_le_site_source(): void
    {
        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::RETOURNER);
        $this->approuver($transfert);
        $retour = EcartRegularisation::sole();

        $this->actingAs($this->utilisateur(['logistique.read'], $this->source));
        $this->confirmerArrivee($transfert, $retour)->assertForbidden();

        $this->actingAs($this->utilisateur(['logistique.read', 'logistique.enregistrer_retour'], $this->destination));
        $this->confirmerArrivee($transfert, $retour)->assertForbidden();

        $this->actingAs($this->utilisateur(['logistique.read', 'logistique.enregistrer_retour'], $this->source));
        $this->confirmerArrivee($transfert, $retour)->assertSessionHasNoErrors();
        $this->assertNotNull($retour->fresh()->arrivee_confirmee_at);
    }

    public function test_une_autre_organisation_ne_confirme_pas_l_arrivee(): void
    {
        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::RETOURNER);
        $this->approuver($transfert);
        $retour = EcartRegularisation::sole();

        $autreOrg = Organization::factory()->create();
        $etranger = User::factory()->create(['organization_id' => $autreOrg->id]);
        $etranger->assignRole('admin_entreprise');

        $this->actingAs($etranger);
        // Rejeté avant d'atteindre l'action (organisation sans accès) : rien n'est confirmé.
        $this->confirmerArrivee($transfert, $retour)->assertSessionMissing('success');
        $this->assertNull($retour->fresh()->arrivee_confirmee_at);
    }

    // ── Clôture (REGUL-007 révisée) ───────────────────────────────────────────

    public function test_la_cloture_attend_que_le_surplus_soit_traite(): void
    {
        $transfert = $this->recuAvecSurplus(32, TraitementSurplus::RETOURNER);
        $this->approuver($transfert);
        $this->commissionVersee($transfert);

        // Commissions versées, mais le surplus est encore en retour : pas de clôture.
        $this->assertFalse(ClotureTransfertService::cloturerSiPossible($transfert->fresh()));
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);

        // L'arrivée confirmée est le dernier traitement : le transfert se clôture aussitôt.
        $this->confirmerArrivee($transfert, EcartRegularisation::sole())->assertSessionHasNoErrors();
        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);
        $this->assertSame(1, TransfertActivite::where('action', 'cloture')->count());
    }

    public function test_sans_surplus_la_cloture_suit_les_commissions(): void
    {
        $transfert = $this->recuAvecSurplus(30, null);
        $transfert->update(['validation_reception' => 'accord', 'cloture_automatique' => true]);
        $commission = $this->commissionVersee($transfert);
        $commission->update(['montant_verse' => 0, 'statut' => StatutCommission::IMPAYE]);

        $this->assertFalse(ClotureTransfertService::cloturerSiPossible($transfert->fresh()));

        $commission->update(['montant_verse' => 3000, 'statut' => StatutCommission::PAYE]);
        $this->assertTrue(ClotureTransfertService::cloturerSiPossible($transfert->fresh()));
        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    private function site(string $nom): Site
    {
        return Site::create(['organization_id' => $this->org->id, 'nom' => $nom, 'type' => 'depot', 'localisation' => 'Conakry']);
    }

    /** @param  list<string>  $permissions */
    private function utilisateur(array $permissions, Site $site): User
    {
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $user->assignRole(Role::firstOrCreate(['name' => 'agent_logistique_test', 'guard_name' => 'web']));
        $user->givePermissionTo($permissions);
        $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    private function stock(Site $site): int
    {
        return (int) VarianteStock::where('produit_variante_id', $this->varianteId)->where('site_id', $site->id)->value('qte_stock');
    }

    private function surplus(): EcartRepartition
    {
        return EcartRepartition::where('est_excedent', true)->sole();
    }

    /** 30 chargés (100 → 70 à la source), puis réception de $recue avec le traitement proposé pour le surplus. */
    private function recuAvecSurplus(int $recue, ?TraitementSurplus $traitement, ?string $justification = null): TransfertLogistique
    {
        VarianteStock::create([
            'organization_id' => $this->org->id,
            'produit_variante_id' => $this->varianteId,
            'site_id' => $this->source->id,
            'qte_stock' => 100,
        ]);
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->destination->id,
            'vehicule_id' => $this->vehicule->id,
            'statut' => StatutTransfert::CHARGEMENT,
        ]);
        $ligne = TransfertLigne::create([
            'transfert_logistique_id' => $transfert->id,
            'variante_id' => $this->varianteId,
            'quantite_demandee' => 30,
            'quantite_chargee' => 30,
        ]);
        TransfertLogistiqueService::avancerStatut($transfert);

        $ligne->update(['quantite_recue' => $recue]);
        TransfertLogistiqueService::avancerStatut($transfert->fresh(), ecarts: [array_filter([
            'id' => $ligne->id,
            'ecarts' => $recue > 30 ? [['motif' => MotifEcart::ERREUR_CHARGEMENT->value, 'quantite' => $recue - 30]] : null,
            'traitement_surplus' => $traitement?->value,
            'commentaire_surplus' => $justification,
        ], fn ($v) => $v !== null)]);

        return $transfert->fresh();
    }

    /** @param  array<string, array<string, ?string>>  $traitements */
    private function approuver(TransfertLogistique $transfert, array $traitements = []): TestResponse
    {
        return $this->from("/backoffice/logistique/{$transfert->id}")
            ->post("/backoffice/logistique/{$transfert->id}/validation-reception", array_filter([
                'decision' => 'accord',
                'traitements' => $traitements ?: null,
            ]));
    }

    private function confirmerArrivee(TransfertLogistique $transfert, EcartRegularisation $retour): TestResponse
    {
        return $this->from("/backoffice/logistique/{$transfert->id}")
            ->post("/backoffice/logistique/{$transfert->id}/regularisations/{$retour->id}/arrivee");
    }

    private function commissionVersee(TransfertLogistique $transfert): CommissionLogistique
    {
        return CommissionLogistique::create([
            'organization_id' => $this->org->id,
            'transfert_logistique_id' => $transfert->id,
            'vehicule_id' => $this->vehicule->id,
            'base_calcul' => 'forfait',
            'valeur_base' => 3000,
            'montant_total' => 3000,
            'montant_verse' => 3000,
            'statut' => StatutCommission::PAYE,
        ]);
    }
}
