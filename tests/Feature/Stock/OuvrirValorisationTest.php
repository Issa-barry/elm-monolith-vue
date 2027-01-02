<?php

namespace Tests\Feature\Stock;

use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\Site;
use App\Models\User;
use App\Models\ValorisationOuverture;
use App\Models\VarianteStock;
use App\Models\VarianteValorisation;
use App\Services\MouvementStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Ouverture déclarée de la valorisation depuis la fiche produit et affichage des valeurs
 * (ADR 0079, lot 1) : permission dédiée, isolation entre organisations, quantités recomptées par
 * le serveur, valeur du stock et des mouvements sur la fiche et dans l'historique.
 */
class OuvrirValorisationTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private Site $site;

    private Produit $produit;

    private string $varianteId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
        $this->site = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Dépôt central',
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
        $this->produit = $this->makeProduitAvecVariante($this->org, ['nom' => 'Pneu R14', 'type' => 'materiel']);
        $this->varianteId = $this->produit->variantePrincipale()->first()->id;

        VarianteStock::create([
            'organization_id' => $this->org->id,
            'produit_variante_id' => $this->varianteId,
            'site_id' => $this->site->id,
            'qte_stock' => 12,
        ]);
    }

    private function utilisateur(array $permissions, ?Organization $org = null, ?Site $site = null): User
    {
        Role::firstOrCreate(['name' => 'magasinier', 'guard_name' => 'web']);
        foreach ($permissions as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        $user = User::factory()->create(['organization_id' => ($org ?? $this->org)->id]);
        $user->assignRole('magasinier');
        $user->givePermissionTo($permissions);
        $user->sites()->attach(($site ?? $this->site)->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    private function ouvrir(User $user, array $donnees = []): TestResponse
    {
        return $this->actingAs($user)->post(
            route('produits.valorisation.ouvrir', [$this->produit, $this->varianteId]),
            array_merge([
                'cump' => 450000,
                'motif' => 'Inventaire initial des pneus',
                'justificatif' => 'Facture FRS-2026-118',
                'quantite_attendue' => 12,
            ], $donnees),
        );
    }

    public function test_sans_la_permission_l_ouverture_est_refusee(): void
    {
        $this->ouvrir($this->utilisateur(['produits.read']))->assertForbidden();

        $this->assertSame(0, VarianteValorisation::count());
    }

    public function test_un_utilisateur_d_une_autre_organisation_ne_peut_pas_ouvrir(): void
    {
        $autreOrg = Organization::factory()->create();
        $autreSite = Site::create(['organization_id' => $autreOrg->id, 'nom' => 'Autre', 'type' => 'depot', 'localisation' => 'Kindia']);

        $reponse = $this->ouvrir($this->utilisateur(['produits.read', 'produits.ouvrir_valorisation'], $autreOrg, $autreSite));

        $this->assertContains($reponse->status(), [403, 404]);
        $this->assertSame(0, VarianteValorisation::count());
    }

    public function test_l_ouverture_valorise_le_stock_sans_le_modifier(): void
    {
        $user = $this->utilisateur(['produits.read', 'produits.ouvrir_valorisation']);

        $this->ouvrir($user)->assertRedirect()->assertSessionHasNoErrors();

        $valorisation = VarianteValorisation::firstOrFail();
        $this->assertSame(12, $valorisation->quantite);
        $this->assertEqualsWithDelta(5_400_000, (float) $valorisation->valeur, 0.001);
        $this->assertSame(12, (int) VarianteStock::where('produit_variante_id', $this->varianteId)->value('qte_stock'));
        $this->assertSame(0, MouvementStock::count());
        $this->assertSame($user->id, ValorisationOuverture::firstOrFail()->created_by);
    }

    public function test_le_justificatif_est_facultatif_mais_limite_a_255_caracteres(): void
    {
        $user = $this->utilisateur(['produits.read', 'produits.ouvrir_valorisation']);

        $this->ouvrir($user, ['justificatif' => str_repeat('a', 256)])->assertSessionHasErrors('justificatif');
        $this->assertSame(0, VarianteValorisation::count());

        $this->ouvrir($user, ['justificatif' => ''])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull(ValorisationOuverture::firstOrFail()->justificatif);
    }

    public function test_une_quantite_affichee_perimee_est_refusee(): void
    {
        $user = $this->utilisateur(['produits.read', 'produits.ouvrir_valorisation']);

        $this->ouvrir($user, ['quantite_attendue' => 10])->assertSessionHasErrors('quantite_attendue');
        $this->ouvrir($user, ['motif' => ''])->assertSessionHasErrors('motif');
        $this->ouvrir($user, ['cump' => 0])->assertSessionHasErrors('cump');

        $this->assertSame(0, VarianteValorisation::count());
    }

    public function test_la_fiche_et_l_historique_affichent_les_valeurs(): void
    {
        $user = $this->utilisateur(['produits.read', 'produits.ouvrir_valorisation']);

        $this->actingAs($user)->get(route('produits.show', $this->produit))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('produit.valeur_stock', null)
                ->where('can_ouvrir_valorisation', true)
                ->where('valorisations.0.ouverte', false)
                ->where('valorisations.0.etat.quantite', 12));

        $this->ouvrir($user)->assertSessionHasNoErrors();
        DB::transaction(fn () => MouvementStockService::appliquer($this->varianteId, $this->site->id, $this->org->id, 'sortie', 2, userId: $user->id));

        $this->actingAs($user)->get(route('produits.show', $this->produit))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('produit.valeur_stock', 4_500_000)
                ->where('valorisations.0.ouverte', true)
                ->where('valorisations.0.valorisation.cump', 450_000)
                ->where('mouvements.0.valeur_totale', 900_000)
                ->where('mouvements.0.valorisation_nature', 'Coût moyen'));

        $this->actingAs($user)->getJson(route('produits.historique', $this->produit))
            ->assertOk()
            ->assertJsonPath('ajustements.0.valeur_totale', 900000)
            ->assertJsonPath('ajustements.0.valorisation_valeur', -900000);
    }

    public function test_la_fiche_ne_propose_pas_l_ouverture_sans_la_permission(): void
    {
        $this->actingAs($this->utilisateur(['produits.read']))->get(route('produits.show', $this->produit))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can_ouvrir_valorisation', false));
    }
}
