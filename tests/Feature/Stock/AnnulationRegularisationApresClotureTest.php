<?php

namespace Tests\Feature\Stock;

use App\Enums\StatutCommission;
use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Models\CommissionCibleType;
use App\Models\CommissionEnveloppe;
use App\Models\CommissionEnveloppePart;
use App\Models\CommissionProcessus;
use App\Models\EcartRegularisation;
use App\Models\EcartRepartition;
use App\Models\Livreur;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Models\TransfertActivite;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\VarianteValorisation;
use App\Models\Vehicule;
use App\Services\Commission\CommissionProcessusDefaults;
use App\Services\Stock\EffetCompensationService;
use App\Services\Stock\ValorisationStockService;
use App\Services\TransfertLogistiqueService;
use App\Services\Vehicules\BlocageSurplusVehiculeService;
use App\Support\Stock\Ecarts\DecisionRegularisation;
use App\Support\Stock\Ecarts\OperationRegularisation;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Annulation d'une régularisation après la clôture (ADR 0084, TRL-030 à TRL-039, critères 29 à 41) :
 * contre-mouvements, valeur, statut et trace dans une seule transaction, sans réouverture libre du
 * transfert et sans toucher aux commissions.
 */
class AnnulationRegularisationApresClotureTest extends TestCase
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
        $this->vehicule = Vehicule::factory()->create(['organization_id' => $this->org->id, 'livraison_logistique' => true, 'is_active' => true]);
        $this->varianteId = $this->makeProduitAvecVariante($this->org, ['nom' => 'Bidon'])->variantePrincipale()->first()->id;

        $this->admin = User::factory()->create(['organization_id' => $this->org->id]);
        $this->admin->assignRole('admin_entreprise');
        $this->admin->sites()->attach($this->destination->id, ['role' => 'employe', 'is_default' => true]);
        $this->actingAs($this->admin);
    }

    // ── Mouvements, statut et trace ───────────────────────────────────────────

    public function test_l_annulation_ramene_le_transfert_cloture_a_receptionne_et_rend_le_stock(): void
    {
        $transfert = $this->clotureAvecSurplus(DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE);
        $this->assertSame([68, 32], [$this->stock($this->source), $this->stock($this->destination)]);

        $this->annuler($transfert)->assertSessionHasNoErrors();

        $transfert->refresh();
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->statut);
        $this->assertSame('accord', $transfert->validation_reception);
        $this->assertSame([70, 30], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertSame(EcartRepartition::REGULARISATION_EN_ATTENTE, $this->part()->regularisation_statut);

        // Rien n'est supprimé : les mouvements d'origine restent, chacun avec son contre-mouvement.
        $mouvements = MouvementStock::where('source_type', EcartRegularisation::class)->get();
        $this->assertCount(4, $mouvements);
        $this->assertCount(2, $mouvements->whereNotNull('annule_par_id'));

        $trace = TransfertActivite::where('action', 'regularisation_compensee')->sole();
        $this->assertSame($this->admin->id, $trace->user_id);
        $this->assertSame(['cloture', 'reception'], [$trace->details['statut_avant'], $trace->details['statut_apres']]);
        $this->assertSame('Erreur de saisie', $trace->details['commentaire']);
        $this->assertEqualsCanonicalizing(
            $mouvements->pluck('annule_par_id')->filter()->all(),
            array_column($trace->details['contre_mouvements'], 'mouvement_id'),
        );
        // Variante non valorisée : aucun effet de valeur affiché, jamais 0.
        $this->assertNull($trace->details['effet_valeur']);
    }

    public function test_une_nouvelle_decision_cloture_de_nouveau(): void
    {
        $transfert = $this->clotureAvecSurplus();
        $this->annuler($transfert)->assertSessionHasNoErrors();

        $this->decider($transfert, DecisionRegularisation::CLASSEE_SANS_SUITE)->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);
        $this->assertSame(30, $this->stock($this->destination));
    }

    /** TRL-029 : un ancien transfert clôturé, ramené à « Réceptionné », retrouve la clôture automatique. */
    public function test_un_ancien_transfert_cloture_suit_la_cloture_automatique_apres_l_annulation(): void
    {
        $transfert = $this->clotureAvecSurplus();
        $transfert->update(['cloture_automatique' => false]);

        $this->annuler($transfert)->assertSessionHasNoErrors();
        $this->assertTrue($transfert->fresh()->cloture_automatique);
    }

    public function test_un_classement_sans_suite_s_annule_sans_mouvement(): void
    {
        $transfert = $this->clotureAvecSurplus(DecisionRegularisation::CLASSEE_SANS_SUITE);

        $this->annuler($transfert)->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
        $this->assertSame(0, MouvementStock::where('source_type', EcartRegularisation::class)->count());
    }

    public function test_le_motif_est_obligatoire(): void
    {
        $transfert = $this->clotureAvecSurplus();

        $this->annuler($transfert, '   ')->assertSessionHasErrors('motif');
        $this->assertRienNAChange($transfert);
    }

    // ── Stock insuffisant (TRL-033) ───────────────────────────────────────────

    public function test_la_marchandise_reservee_ou_partie_bloque_l_annulation(): void
    {
        $transfert = $this->clotureAvecSurplus();
        // Le stock d'un autre site ne compense pas, et le réservé n'est pas disponible.
        $this->stockLigne($this->destination)->update(['qte_reservee' => 31]);

        $this->annuler($transfert)->assertSessionHasErrors('quantite');
        $this->assertRienNAChange($transfert);

        $this->stockLigne($this->destination)->update(['qte_reservee' => 0, 'qte_stock' => 1]);
        $this->annuler($transfert)->assertSessionHasErrors('quantite');
        $this->assertSame(1, $this->stock($this->destination));
        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);
    }

    public function test_le_refus_est_annonce_avant_la_confirmation(): void
    {
        $transfert = $this->clotureAvecSurplus();
        $this->stockLigne($this->destination)->update(['qte_reservee' => 31]);

        $this->get("/backoffice/logistique/{$transfert->id}")->assertInertia(fn (Assert $page) => $page
            ->where('regularisations.parts.0.decisions.0.peut_compenser', true)
            ->where('regularisations.parts.0.decisions.0.apercu_compensation.rouvre_transfert', true)
            ->where('regularisations.parts.0.decisions.0.apercu_compensation.valorisation', null)
            ->where('regularisations.parts.0.decisions.0.apercu_compensation.refus', fn ($refus) => str_contains((string) $refus, '2 à retirer de Destination, 1 disponible(s)'))
        );
    }

    // ── Atomicité (TRL-032) ───────────────────────────────────────────────────

    public function test_un_incident_en_fin_d_operation_n_ecrit_rien(): void
    {
        $transfert = $this->clotureAvecSurplus(DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE);
        $avant = MouvementStock::count();
        // La trace est la dernière écriture : les mouvements et le statut sont déjà écrits.
        TransfertActivite::creating(fn () => throw new \RuntimeException('Panne simulée'));

        $this->annuler($transfert)->assertStatus(500);

        $this->assertSame($avant, MouvementStock::count());
        $this->assertSame([68, 32], [$this->stock($this->source), $this->stock($this->destination)]);
        $this->assertRienNAChange($transfert);
    }

    // ── Valorisation (TRL-035) ────────────────────────────────────────────────

    public function test_l_annulation_retire_la_valeur_inscrite_a_l_origine_meme_si_le_cout_moyen_a_change(): void
    {
        $transfert = $this->clotureAvecSurplus(valeur: 1_000);
        $this->assertValeur(102, 102_000);
        // Le coût moyen change après la décision (achat plus cher, même effet sur la valorisation).
        $this->valorisation()->update(['valeur' => 204_000, 'cump' => 2_000]);

        $this->annuler($transfert)->assertSessionHasNoErrors();

        // 2 × 1 000 (valeur d'origine) retirés, pas 2 × 2 000.
        $this->assertValeur(100, 202_000);
        $this->assertEqualsWithDelta(2_020, (float) $this->valorisation()->cump, 0.0001);

        $effet = TransfertActivite::where('action', 'regularisation_compensee')->sole()->details['effet_valeur'];
        $this->assertSame([102, 100], [$effet['quantite_avant'], $effet['quantite_apres']]);
        $this->assertEquals([204_000, 202_000], [$effet['valeur_avant'], $effet['valeur_apres']]);
    }

    public function test_l_apercu_annonce_la_valeur_reellement_ecrite(): void
    {
        $transfert = $this->clotureAvecSurplus(valeur: 1_000);
        $this->valorisation()->update(['valeur' => 204_000, 'cump' => 2_000]);

        $apercu = EffetCompensationService::apercu($transfert, EcartRegularisation::sole(), $this->part());
        $this->annuler($transfert)->assertSessionHasNoErrors();

        $valorisation = $this->valorisation();
        $this->assertNull($apercu['refus']);
        $this->assertSame($apercu['valorisation']['quantite_apres'], $valorisation->quantite);
        $this->assertEqualsWithDelta($apercu['valorisation']['valeur_apres'], (float) $valorisation->valeur, 0.01);
        $this->assertEqualsWithDelta($apercu['valorisation']['cout_moyen_apres'], (float) $valorisation->cump, 0.0001);
    }

    public function test_une_valeur_devenue_negative_est_refusee_sans_rien_ecrire(): void
    {
        $transfert = $this->clotureAvecSurplus(valeur: 1_000);
        // Il ne reste que 1 500 GNF : en retirer 2 000 donnerait une valeur négative.
        $this->valorisation()->update(['valeur' => 1_500, 'cump' => 14.7059]);

        $this->annuler($transfert)->assertSessionHasErrors(['regularisation' => EffetCompensationService::MESSAGE_VALEUR_INCOHERENTE]);

        $this->assertValeur(102, 1_500);
        $this->assertSame(32, $this->stock($this->destination));
        $this->assertRienNAChange($transfert);
    }

    // ── Double envoi (TRL-038) ────────────────────────────────────────────────

    public function test_la_meme_cle_ne_s_enregistre_qu_une_fois(): void
    {
        $transfert = $this->clotureAvecSurplus();
        $cle = (string) Str::uuid();

        $this->annuler($transfert, cle: $cle)->assertSessionHasNoErrors();
        $this->annuler($transfert, cle: $cle)->assertSessionHasNoErrors();

        $this->assertSame(1, EcartRegularisation::where('decision', DecisionRegularisation::COMPENSATION->value)->count());
        $this->assertSame(30, $this->stock($this->destination));

        $this->annuler($transfert, 'Autre motif', cle: $cle)
            ->assertSessionHasErrors(['operation' => OperationRegularisation::MESSAGE_CLE_REUTILISEE]);
    }

    public function test_une_autre_cle_ne_compense_pas_deux_fois_la_meme_decision(): void
    {
        $transfert = $this->clotureAvecSurplus();
        $this->annuler($transfert, cle: (string) Str::uuid())->assertSessionHasNoErrors();

        $this->annuler($transfert, cle: (string) Str::uuid())->assertSessionHasErrors('regularisation');
        $this->assertSame(30, $this->stock($this->destination));
    }

    // ── Commissions (TRL-036) ─────────────────────────────────────────────────

    public function test_l_annulation_ne_touche_ni_la_commission_ni_le_versement(): void
    {
        $transfert = $this->clotureAvecSurplus();
        $enveloppe = CommissionEnveloppe::create([
            'organization_id' => $this->org->id,
            'source_type' => TransfertLogistique::class,
            'source_id' => $transfert->id,
            'processus_id' => CommissionProcessusDefaults::resoudreOuCreer($this->org->id, CommissionProcessus::CODE_LOGISTIQUE_TRANSFERT)->id,
            'cible_type' => CommissionCibleType::CODE_EQUIPE_LIVRAISON,
            'cible_id' => (string) Str::ulid(),
            'montant_total' => 6000,
            'montant_verse' => 6000,
            'earned_at' => today(),
            'statut' => StatutCommission::PAYE->value,
        ]);
        $part = CommissionEnveloppePart::create([
            'enveloppe_id' => $enveloppe->id,
            'beneficiaire_type' => CommissionEnveloppePart::TYPE_LIVREUR,
            'beneficiaire_id' => Livreur::factory()->create(['organization_id' => $this->org->id])->id,
            'montant_brut' => 6000,
            'montant_net' => 6000,
            'montant_verse' => 6000,
            'statut' => StatutCommission::PAYE->value,
        ]);
        $avant = [$enveloppe->fresh()->getAttributes(), $part->fresh()->getAttributes()];

        $this->annuler($transfert)->assertSessionHasNoErrors();

        $this->assertSame($avant, [$enveloppe->fresh()->getAttributes(), $part->fresh()->getAttributes()]);
        $this->assertSame(1, CommissionEnveloppe::count());
    }

    // ── Véhicule du surplus (TRL-037) ─────────────────────────────────────────

    public function test_annuler_un_surplus_rebloque_son_vehicule_jusqu_a_la_nouvelle_decision(): void
    {
        $transfert = $this->clotureAvecSurplus();
        $message = fn () => BlocageSurplusVehiculeService::message($this->org->id, $this->vehicule->id);
        $this->assertNull($message());

        $this->annuler($transfert)->assertSessionHasNoErrors();
        $this->assertStringContainsString($transfert->reference, (string) $message());

        $this->decider($transfert, DecisionRegularisation::CLASSEE_SANS_SUITE);
        $this->assertNull($message());
    }

    public function test_annuler_un_manque_ne_bloque_pas_le_vehicule(): void
    {
        $transfert = $this->recu(25, 'erreur_chargement');
        $this->approuver($transfert);
        $this->decider($transfert, DecisionRegularisation::CLASSEE_SANS_SUITE, 5);
        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);

        $this->annuler($transfert)->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
        $this->assertNull(BlocageSurplusVehiculeService::message($this->org->id, $this->vehicule->id));
    }

    // ── Autorisations (TRL-030, TRL-031) ──────────────────────────────────────

    public function test_la_permission_et_les_sites_touches_restent_exiges_apres_la_cloture(): void
    {
        $transfert = $this->clotureAvecSurplus(DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE);

        $this->actingAs($this->compte(['logistique.read', 'logistique.update', 'logistique.approuver_reception', 'logistique.regulariser_ecarts'], [$this->source, $this->destination]));
        $this->annuler($transfert)->assertForbidden();

        $this->actingAs($this->compte(['logistique.read', 'logistique.annuler_regularisation'], [$this->destination]));
        $this->annuler($transfert)->assertForbidden();
        $this->assertRienNAChange($transfert);

        $this->actingAs($this->compte(['logistique.read', 'logistique.annuler_regularisation'], [$this->source, $this->destination]));
        $this->annuler($transfert)->assertSessionHasNoErrors();
    }

    public function test_aucune_action_ne_rouvre_simplement_un_transfert_cloture(): void
    {
        $transfert = $this->clotureAvecSurplus();

        $this->post("/backoffice/logistique/{$transfert->id}/statut/avancer");
        $this->post("/backoffice/logistique/{$transfert->id}/statut/annuler");
        $this->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'invalider']);

        $this->assertRienNAChange($transfert);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function assertRienNAChange(TransfertLogistique $transfert): void
    {
        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);
        $this->assertSame(0, EcartRegularisation::where('decision', DecisionRegularisation::COMPENSATION->value)->count());
        $this->assertNull(EcartRegularisation::sole()->compensee_par_id);
        $this->assertSame(0, TransfertActivite::where('action', 'regularisation_compensee')->count());
    }

    private function site(string $nom): Site
    {
        return Site::create(['organization_id' => $this->org->id, 'nom' => $nom, 'type' => 'depot', 'localisation' => 'Conakry']);
    }

    /**
     * @param  list<string>  $permissions
     * @param  list<Site>  $sites
     */
    private function compte(array $permissions, array $sites): User
    {
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $user->assignRole(Role::firstOrCreate(['name' => 'agent_logistique_test', 'guard_name' => 'web']));
        $user->givePermissionTo($permissions);
        foreach ($sites as $i => $site) {
            $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => $i === 0]);
        }

        return $user;
    }

    private function stockLigne(Site $site): VarianteStock
    {
        return VarianteStock::where('produit_variante_id', $this->varianteId)->where('site_id', $site->id)->sole();
    }

    private function stock(Site $site): int
    {
        return (int) $this->stockLigne($site)->qte_stock;
    }

    private function valorisation(): VarianteValorisation
    {
        return VarianteValorisation::where('produit_variante_id', $this->varianteId)->sole();
    }

    private function assertValeur(int $quantite, float $valeur): void
    {
        $this->assertSame($quantite, $this->valorisation()->quantite);
        $this->assertEqualsWithDelta($valeur, (float) $this->valorisation()->valeur, 0.01);
    }

    private function part(): EcartRepartition
    {
        return EcartRepartition::query()->sole();
    }

    /** 30 chargés (100 → 70 à la source), puis réception de $recue : manque sous $motif, ou surplus. */
    private function recu(int $recue, ?string $motif = null, ?float $valeur = null): TransfertLogistique
    {
        VarianteStock::create(['organization_id' => $this->org->id, 'produit_variante_id' => $this->varianteId, 'site_id' => $this->source->id, 'qte_stock' => 100]);
        if ($valeur !== null) {
            ValorisationStockService::ouvrir(ProduitVariante::findOrFail($this->varianteId), (string) $valeur, 'Inventaire initial', 'Inventaire', 100, $this->admin);
        }
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->destination->id,
            'vehicule_id' => $this->vehicule->id,
            'statut' => StatutTransfert::CHARGEMENT,
        ]);
        $ligne = TransfertLigne::create(['transfert_logistique_id' => $transfert->id, 'variante_id' => $this->varianteId, 'quantite_demandee' => 30, 'quantite_chargee' => 30]);
        TransfertLogistiqueService::avancerStatut($transfert);

        $ligne->update(['quantite_recue' => min($recue, 30)]);
        TransfertLogistiqueService::avancerStatut($transfert->fresh(), ecarts: [$recue > 30
            ? ['id' => $ligne->id, 'ecarts' => [], 'quantite_excedent' => $recue - 30, 'commentaire_excedent' => 'En trop dans le camion']
            : ['id' => $ligne->id, 'ecarts' => [['motif' => $motif, 'quantite' => 30 - $recue]]],
        ]);

        return $transfert->fresh();
    }

    /**
     * Surplus de 2 au motif « Excédent constaté » (ancienne application, sans traitement proposé),
     * réception approuvée, décision prise : le transfert est clôturé.
     */
    private function clotureAvecSurplus(DecisionRegularisation $decision = DecisionRegularisation::PROVENANCE_INCONNUE, ?float $valeur = null): TransfertLogistique
    {
        $transfert = $this->recu(32, valeur: $valeur);
        $this->approuver($transfert);
        $this->decider($transfert, $decision)->assertSessionHasNoErrors();
        $this->assertSame(StatutTransfert::CLOTURE, $transfert->fresh()->statut);

        return $transfert->fresh();
    }

    private function approuver(TransfertLogistique $transfert): void
    {
        $this->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'accord'])->assertSessionHasNoErrors();
    }

    private function decider(TransfertLogistique $transfert, DecisionRegularisation $decision, int $quantite = 2): TestResponse
    {
        return $this->from("/backoffice/logistique/{$transfert->id}")
            ->post("/backoffice/logistique/{$transfert->id}/ecarts/{$this->part()->id}/regularisations", [
                'decision' => $decision->value,
                'quantite' => $quantite,
                'commentaire' => 'Décision de test',
            ]);
    }

    private function annuler(TransfertLogistique $transfert, string $motif = 'Erreur de saisie', ?string $cle = null): TestResponse
    {
        $decision = EcartRegularisation::where('decision', '!=', DecisionRegularisation::COMPENSATION->value)->orderBy('id')->firstOrFail();

        return $this->from("/backoffice/logistique/{$transfert->id}")
            ->withHeaders($cle !== null ? ['Idempotency-Key' => $cle] : [])
            ->post("/backoffice/logistique/{$transfert->id}/regularisations/{$decision->id}/compensation", ['motif' => $motif]);
    }
}
