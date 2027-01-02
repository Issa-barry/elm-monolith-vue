<?php

namespace Tests\Feature\Logistique;

use App\Enums\MotifRetourTransfert;
use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Models\EquipeLivraison;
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
use App\Services\TransfertLogistiqueService;
use App\Services\TransfertRetourService;
use App\Support\Stock\Ecarts\EtapeEcart;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Historique du transfert : chargement, réception, invalidation et retours tracés avec le détail par
 * produit, dans la transaction de l'étape, une seule fois, sur le web comme par l'API (ADR 0081,
 * JOURNAL-006).
 */
class TracabiliteEtapesTransfertTest extends TestCase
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
        foreach ([[$this->source, 1000], [$this->destination, 0]] as [$site, $quantite]) {
            VarianteStock::create([
                'organization_id' => $this->org->id,
                'produit_variante_id' => $this->varianteId,
                'site_id' => $site->id,
                'qte_stock' => $quantite,
            ]);
        }

        $this->admin = User::factory()->create(['organization_id' => $this->org->id]);
        $this->admin->assignRole('admin_entreprise');
        $this->admin->sites()->attach($this->destination->id, ['role' => 'employe', 'is_default' => true]);
        $this->actingAs($this->admin);
    }

    // ── Chargement ────────────────────────────────────────────────────────────

    public function test_le_chargement_web_est_trace_une_fois_avec_le_detail_par_produit(): void
    {
        $transfert = $this->enChargement(540);

        $this->poster($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 535,
            'ecarts' => [['motif' => 'deterioration', 'quantite' => 5]],
        ]])->assertSessionHasNoErrors();

        $activite = $this->activite($transfert, 'chargement_valide');
        $this->assertSame($this->admin->id, $activite->user_id);
        $this->assertNotNull($activite->created_at);
        $this->assertSame(EtapeEcart::CHARGEMENT_TRANSFERT->value, $activite->details['etape']);
        $this->assertSame(535, $activite->details['quantite']);
        $this->assertSame([[
            'produit' => $this->produit(),
            'reference' => 540,
            'quantite' => 535,
            'ecart' => -5,
            'sens' => 'manquant',
            'excedent' => 0,
            'motifs' => [
                ['code' => 'deterioration', 'motif' => 'Détérioration', 'quantite' => 5, 'commentaire' => null],
            ],
        ]], $activite->details['lignes']);
    }

    public function test_le_depart_confirme_par_l_api_est_trace_une_fois_au_nom_du_livreur(): void
    {
        $transfert = $this->enChargement(100);
        $livreur = $this->connecterLivreur($transfert);

        $this->putJson(route('client.logistique.quantites-chargees', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 104,
        ]]])->assertOk();
        $this->postJson(route('client.logistique.confirmer-depart', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [['motif' => 'ajout_demande', 'quantite' => 4, 'commentaire' => 'Demandé par le dépôt']],
        ]]])->assertOk();

        $activite = $this->activite($transfert, 'chargement_valide');
        $this->assertSame($livreur->id, $activite->user_id);
        $ligne = $activite->details['lignes'][0];
        $this->assertSame([100, 104, 4, 'surplus'], [$ligne['reference'], $ligne['quantite'], $ligne['ecart'], $ligne['sens']]);
        $this->assertSame([['code' => 'ajout_demande', 'motif' => 'Ajout demandé', 'quantite' => 4, 'commentaire' => 'Demandé par le dépôt']], $ligne['motifs']);
    }

    // ── Commentaire général et « Autre » (ECLOG-005 révisée le 20/12/2026) ──────

    public function test_le_commentaire_general_du_chargement_web_est_trace_a_part_des_motifs(): void
    {
        $transfert = $this->enChargement(100);

        $this->poster($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 95,
            'ecarts' => [['motif' => 'autre', 'quantite' => 5]],
        ]], ['commentaire' => '  Véhicule parti en avance  '])->assertSessionHasNoErrors();

        $activite = $this->activite($transfert, 'chargement_valide');
        $this->assertSame('Véhicule parti en avance', $activite->details['commentaire']);
        // « Autre » sans commentaire est accepté ; la qualification reste celle de la ligne.
        $this->assertSame([['code' => 'autre', 'motif' => 'Autre', 'quantite' => 5, 'commentaire' => null]], $activite->details['lignes'][0]['motifs']);
    }

    public function test_sans_commentaire_general_la_trace_n_en_porte_aucun(): void
    {
        $transfert = $this->enChargement(100);

        $this->poster($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 100,
            'ecarts' => [],
        ]], ['commentaire' => '   '])->assertSessionHasNoErrors();

        $this->assertArrayNotHasKey('commentaire', $this->activite($transfert, 'chargement_valide')->details);
    }

    public function test_un_commentaire_general_trop_long_est_refuse(): void
    {
        $transfert = $this->enChargement(100);

        $this->poster($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 100,
            'ecarts' => [],
        ]], ['commentaire' => str_repeat('a', 501)])->assertSessionHasErrors('commentaire');

        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
    }

    public function test_le_commentaire_general_du_depart_confirme_par_l_api_est_trace(): void
    {
        $transfert = $this->enChargement(100);
        $this->connecterLivreur($transfert);

        $this->putJson(route('client.logistique.quantites-chargees', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 98,
        ]]])->assertOk();
        $this->postJson(route('client.logistique.confirmer-depart', $transfert), [
            'lignes' => [['id' => $this->ligne($transfert)->id, 'ecarts' => [['motif' => 'autre', 'quantite' => 2]]]],
            'commentaire' => 'Chargement fait sous la pluie',
        ])->assertOk();

        $activite = $this->activite($transfert, 'chargement_valide');
        $this->assertSame('Chargement fait sous la pluie', $activite->details['commentaire']);
        $this->assertSame(['autre'], array_column($activite->details['lignes'][0]['motifs'], 'code'));
    }

    public function test_le_commentaire_general_de_la_reception_par_l_api_est_trace_a_cote_de_l_excedent(): void
    {
        $transfert = $this->enTransit(100);

        $this->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_recue' => 97,
        ]]])->assertOk();
        $this->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert), [
            'lignes' => [[
                'id' => $this->ligne($transfert)->id,
                'ecarts' => [['motif' => 'casse', 'quantite' => 3]],
                'quantite_excedent' => 2,
                'commentaire_excedent' => 'Deux bidons d\'un autre lot',
            ]],
            'commentaire' => 'Réception contrôlée avec le chauffeur',
        ])->assertOk();

        $activite = $this->activite($transfert, 'reception_validee');
        $this->assertSame('Réception contrôlée avec le chauffeur', $activite->details['commentaire']);
        // Le commentaire d'excédent reste distinct, sur sa part.
        $this->assertSame('Deux bidons d\'un autre lot', $activite->details['lignes'][0]['motifs'][1]['commentaire']);
    }

    public function test_le_commentaire_general_de_la_reception_web_est_trace_et_affiche_sur_la_fiche(): void
    {
        $transfert = $this->enTransit(100);

        $this->poster($transfert, [$this->reception($transfert, 100)], ['commentaire' => 'RAS'])->assertSessionHasNoErrors();

        $this->assertSame('RAS', $this->activite($transfert, 'reception_validee')->details['commentaire']);
        $this->get(route('logistique.show', $transfert))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where(
                'activites',
                fn ($activites) => collect($activites)->firstWhere('action', 'reception_validee')['details']['commentaire'] === 'RAS',
            ));
    }

    public function test_un_chargement_refuse_ne_laisse_aucune_trace(): void
    {
        $transfert = $this->enChargement(100);

        $this->poster($transfert, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => 90,
            'ecarts' => [],
        ]])->assertSessionHasErrors('statut');

        $this->assertSame(0, TransfertActivite::where('action', 'chargement_valide')->count());
        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
    }

    // ── Réception ─────────────────────────────────────────────────────────────

    public function test_la_reception_par_l_api_est_tracee_une_fois_avec_ecart_motifs_et_excedent(): void
    {
        $transfert = $this->enTransit(100);

        $this->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_recue' => 95,
        ]]])->assertOk();
        $this->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'ecarts' => [['motif' => 'casse', 'quantite' => 5]],
            'quantite_excedent' => 1,
            'commentaire_excedent' => 'Un bidon d\'un autre lot',
        ]]])->assertOk();

        $activite = $this->activite($transfert, 'reception_validee');
        $this->assertSame($this->admin->id, $activite->user_id);
        $this->assertSame(EtapeEcart::RECEPTION_TRANSFERT->value, $activite->details['etape']);
        $ligne = $activite->details['lignes'][0];
        $this->assertSame([100, 95, -5, 'manquant', 1], [$ligne['reference'], $ligne['quantite'], $ligne['ecart'], $ligne['sens'], $ligne['excedent']]);
        $this->assertSame(['casse', 'excedent_constate'], array_column($ligne['motifs'], 'code'));
        $this->assertSame('Un bidon d\'un autre lot', $ligne['motifs'][1]['commentaire']);
    }

    public function test_une_reception_refusee_ne_laisse_aucune_trace(): void
    {
        $transfert = $this->enTransit(100);

        $this->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_recue' => 103,
            'ecart_motif' => 'Trois en trop',
        ]]])->assertOk();
        $this->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert))->assertStatus(422);

        $this->assertSame(0, TransfertActivite::where('action', 'reception_validee')->count());
    }

    /** Deux réceptions ont lu le transfert en livraison : une seule trace, celle de la réception retenue. */
    public function test_deux_receptions_simultanees_ne_laissent_qu_une_trace(): void
    {
        $transfert = $this->enTransit(100);
        $premiere = $transfert->fresh();
        $seconde = $transfert->fresh();

        TransfertLogistiqueService::avancerStatut($premiere, StatutTransfert::TRANSIT, [$this->reception($transfert, 100)], $this->destination->id);
        try {
            TransfertLogistiqueService::avancerStatut($seconde, StatutTransfert::TRANSIT, [$this->reception($transfert, 90, [['motif' => 'casse', 'quantite' => 10]])], $this->destination->id);
            $this->fail('La seconde réception aurait dû être refusée.');
        } catch (ValidationException) {
        }

        $this->assertSame(100, $this->activite($transfert, 'reception_validee')->details['lignes'][0]['quantite']);
    }

    // ── Invalidation ──────────────────────────────────────────────────────────

    /** La réception annulée garde sa trace ; l'invalidation fige les quantités annulées ; la nouvelle s'ajoute. */
    public function test_l_invalidation_trace_les_quantites_annulees_sans_effacer_la_reception(): void
    {
        $transfert = $this->enTransit(100);
        $this->receptionner($transfert, 90, [['motif' => 'casse', 'quantite' => 10]]);

        $this->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'invalider'])
            ->assertRedirect("/backoffice/logistique/{$transfert->id}");
        $this->receptionner($transfert, 98, [['motif' => 'casse', 'quantite' => 2]]);

        $invalidation = $this->activite($transfert, 'reception_invalidee');
        $this->assertSame($this->admin->id, $invalidation->user_id);
        $this->assertSame('Réception renvoyée en livraison', $invalidation->details['motif']);
        $this->assertSame([[
            'produit' => $this->produit(),
            'reference' => 100,
            'quantite' => 90,
            'ecart' => -10,
            'sens' => 'manquant',
            'motifs' => [],
        ]], $invalidation->details['lignes']);

        $receptions = TransfertActivite::where('transfert_logistique_id', $transfert->id)
            ->where('action', 'reception_validee')->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount(2, $receptions);
        $quantites = $receptions->map(fn (TransfertActivite $a) => $a->details['lignes'][0]['quantite'])->sort()->values()->all();
        $this->assertSame([90, 98], $quantites);
        $premiere = $receptions->first(fn (TransfertActivite $a) => $a->details['lignes'][0]['quantite'] === 90);
        $this->assertSame([['code' => 'casse', 'motif' => 'Casse', 'quantite' => 10, 'commentaire' => null]], $premiere->details['lignes'][0]['motifs']);
    }

    public function test_l_invalidation_par_l_api_est_tracee_une_fois(): void
    {
        $transfert = $this->enTransit(100);
        $this->receptionner($transfert, 100);

        $this->postJson(route('api.backoffice.logistique.transferts.validation-admin', $transfert), ['decision' => 'invalider'])->assertOk();
        // Rejouée : le transfert n'est plus en réception, rien n'est tracé.
        $this->postJson(route('api.backoffice.logistique.transferts.validation-admin', $transfert), ['decision' => 'invalider']);

        $this->assertSame(100, $this->activite($transfert, 'reception_invalidee')->details['quantite']);
    }

    // ── Retours ───────────────────────────────────────────────────────────────

    public function test_un_retour_trace_le_detail_par_produit(): void
    {
        $transfert = $this->enTransit(100);

        TransfertRetourService::enregistrer($transfert, [['id' => $this->ligne($transfert)->id, 'quantite' => 30]], MotifRetourTransfert::REFUS_RECEPTION, null);

        $activite = $this->activite($transfert, 'retour_enregistre');
        $this->assertSame(30, $activite->details['quantite']);
        $this->assertSame([['produit' => $this->produit(), 'quantite' => 30, 'quantite_chargee' => 100]], $activite->details['lignes']);
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    private function activite(TransfertLogistique $transfert, string $action): TransfertActivite
    {
        return TransfertActivite::where('transfert_logistique_id', $transfert->id)->where('action', $action)->sole();
    }

    private function produit(): string
    {
        return TransfertLigne::where('variante_id', $this->varianteId)->firstOrFail()->variante->produit->nom;
    }

    private function site(string $nom): Site
    {
        return Site::create([
            'organization_id' => $this->org->id,
            'nom' => $nom,
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
    }

    private function enChargement(int $demandee): TransfertLogistique
    {
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->destination->id,
            'vehicule_id' => $this->vehicule->id,
            'statut' => StatutTransfert::CHARGEMENT,
            'created_by' => $this->admin->id,
        ]);
        TransfertLigne::create([
            'transfert_logistique_id' => $transfert->id,
            'variante_id' => $this->varianteId,
            'quantite_demandee' => $demandee,
        ]);

        return $transfert->fresh();
    }

    private function enTransit(int $quantite): TransfertLogistique
    {
        $transfert = $this->enChargement($quantite);
        TransfertLogistiqueService::avancerStatut($transfert, StatutTransfert::CHARGEMENT, [[
            'id' => $this->ligne($transfert)->id,
            'quantite_chargee' => $quantite,
            'ecarts' => [],
        ]]);

        return $transfert->fresh();
    }

    /** @param list<array<string, mixed>> $ecarts */
    private function reception(TransfertLogistique $transfert, int $recue, array $ecarts = []): array
    {
        return ['id' => $this->ligne($transfert)->id, 'quantite_recue' => $recue, 'ecarts' => $ecarts];
    }

    /** @param list<array<string, mixed>> $ecarts */
    private function receptionner(TransfertLogistique $transfert, int $recue, array $ecarts = []): void
    {
        $this->poster($transfert, [$this->reception($transfert, $recue, $ecarts)])->assertSessionHasNoErrors();
    }

    private function ligne(TransfertLogistique $transfert): TransfertLigne
    {
        return $transfert->lignes()->sole();
    }

    /** @param array<string, mixed> $enPlus */
    private function poster(TransfertLogistique $transfert, array $lignes, array $enPlus = [])
    {
        return $this->post(route('logistique.statut.avancer', $transfert), [
            'destination_attendue_id' => $transfert->fresh()->site_destination_id,
            'lignes' => $lignes,
            ...$enPlus,
        ]);
    }

    private function connecterLivreur(TransfertLogistique $transfert): User
    {
        $equipe = EquipeLivraison::create([
            'organization_id' => $this->org->id,
            'vehicule_id' => $this->vehicule->id,
            'nom' => 'Équipe',
            'is_active' => true,
        ]);
        $transfert->update(['equipe_livraison_id' => $equipe->id]);

        $compte = User::factory()->create(['organization_id' => $this->org->id]);
        $livreur = Livreur::factory()->create(['organization_id' => $this->org->id]);
        Livreur::whereKey($livreur->id)->update(['user_id' => $compte->id]);
        EquipeLivreur::create(['equipe_id' => $equipe->id, 'livreur_id' => $livreur->id, 'role' => 'chauffeur', 'ordre' => 0]);
        Sanctum::actingAs($compte);

        return $compte;
    }
}
