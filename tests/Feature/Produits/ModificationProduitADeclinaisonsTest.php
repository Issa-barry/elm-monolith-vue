<?php

namespace Tests\Feature\Produits;

use App\Models\Categorie;
use App\Models\Produit;
use App\Models\ProduitType;
use App\Services\ProduitService;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Recette D-04 : modifier la fiche d'un produit à déclinaisons (Produits > Modifier, ou API)
 * créait une seconde variante « par défaut » vide, qui changeait la référence affichée du
 * produit et le faisait apparaître deux fois dans les listes de choix. Une variante par défaut
 * n'est créée que pour un produit qui n'a encore aucune variante.
 */
class ModificationProduitADeclinaisonsTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initOrgAndUser(['produits.read', 'produits.create', 'produits.update']);
        ProduitTypeDefaultSeeder::seedPourOrganisation($this->org->id);
    }

    private function typeId(): string
    {
        return ProduitType::where('organization_id', $this->org->id)->where('code', 'achat_vente')->value('id');
    }

    private function categorie(string $nom): Categorie
    {
        return Categorie::create(['organization_id' => $this->org->id, 'nom' => $nom, 'statut' => 'actif']);
    }

    /** @param  array<int, string>  $dimensions */
    private function pneu(array $dimensions, ?string $codeBarres = null): Produit
    {
        $produit = app(ProduitService::class)->creer([
            'organization_id' => $this->org->id,
            'nom' => 'Pneu Michelin',
            'produit_type_id' => $this->typeId(),
            'statut' => 'actif',
            'categorie_id' => $this->categorie('Pneus')->id,
            'prix_achat' => 1000,
            'prix_vente' => 1500,
            'options' => [['nom' => 'Dimension', 'valeurs' => $dimensions]],
        ]);

        // Code-barres propre à la première déclinaison (unique par organisation).
        if ($codeBarres !== null) {
            $produit->variantes()->where('position', 0)->update(['code_barres' => $codeBarres]);
        }

        return $produit->fresh();
    }

    /** Champs envoyés par la page Produits > Modifier, tels qu'elle les reçoit du serveur. */
    private function champsDuFormulaire(Produit $produit): array
    {
        $props = $this->actingAs($this->user)
            ->get(route('produits.edit', $produit))
            ->assertOk()
            ->viewData('page')['props']['produit'];

        return [
            'nom' => $props['nom'],
            'produit_type_id' => $props['produit_type_id'],
            'statut' => $props['statut'],
            'categorie_id' => $props['categorie_id'],
            'code_barres' => $props['code_barres'],
            'prix_achat' => $props['prix_achat'],
            'prix_vente' => $props['prix_vente'],
            'cout' => $props['cout'],
        ];
    }

    /** @return array<int, array{sku: string, is_default: bool, prix_vente: ?int}> */
    private function etatVariantes(Produit $produit): array
    {
        return $produit->variantes()->orderBy('position')->get()
            ->map(fn ($v) => ['sku' => $v->sku, 'is_default' => (bool) $v->is_default, 'prix_vente' => $v->prix_vente])
            ->all();
    }

    public function test_changer_la_categorie_d_un_produit_a_une_declinaison_ne_cree_aucune_variante(): void
    {
        $produit = $this->pneu(['185/65 R15'], '3274080005003');
        $avant = $this->etatVariantes($produit);
        $nouvelle = $this->categorie('Pièces de rechange');

        $this->actingAs($this->user)
            ->put(route('produits.update', $produit), [...$this->champsDuFormulaire($produit), 'categorie_id' => $nouvelle->id])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('produits.show', $produit));

        $this->assertSame($nouvelle->id, $produit->fresh()->categorie_id);
        $this->assertSame($avant, $this->etatVariantes($produit));
        $this->assertSame(0, $produit->variantes()->where('is_default', true)->count());
    }

    public function test_le_prix_d_un_produit_a_une_seule_declinaison_s_applique_a_cette_declinaison(): void
    {
        $produit = $this->pneu(['185/65 R15']);
        $sku = $produit->variantes()->value('sku');

        $this->actingAs($this->user)
            ->put(route('produits.update', $produit), [...$this->champsDuFormulaire($produit), 'prix_vente' => 1800])
            ->assertSessionHasNoErrors();

        $this->assertSame([['sku' => $sku, 'is_default' => false, 'prix_vente' => 1800]], $this->etatVariantes($produit));
    }

    public function test_changer_la_categorie_d_un_produit_a_plusieurs_declinaisons_ne_touche_a_aucune_variante(): void
    {
        $produit = $this->pneu(['185/65 R15', '195/65 R15']);
        // Prix déjà ajusté variante par variante : le formulaire principal affiche la première.
        $produit->variantes()->where('position', 1)->first()->update(['prix_vente' => 1900]);
        $avant = $this->etatVariantes($produit);
        $nouvelle = $this->categorie('Pièces de rechange');

        $this->actingAs($this->user)
            ->put(route('produits.update', $produit), [...$this->champsDuFormulaire($produit), 'categorie_id' => $nouvelle->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($nouvelle->id, $produit->fresh()->categorie_id);
        $this->assertSame($avant, $this->etatVariantes($produit));
        $this->assertSame(1500, $avant[0]['prix_vente']);
        $this->assertSame(1900, $avant[1]['prix_vente']);
    }

    public function test_un_prix_modifie_sur_un_produit_a_plusieurs_declinaisons_est_refuse_sans_rien_ecrire(): void
    {
        $produit = $this->pneu(['185/65 R15', '195/65 R15']);
        $categorieAvant = $produit->categorie_id;
        $avant = $this->etatVariantes($produit);

        $this->actingAs($this->user)
            ->put(route('produits.update', $produit), [
                ...$this->champsDuFormulaire($produit),
                'categorie_id' => $this->categorie('Pièces de rechange')->id,
                'prix_vente' => 2500,
            ])
            ->assertSessionHasErrors(['prix_vente' => 'Ce produit a plusieurs déclinaisons : ce champ se modifie variante par variante, dans la liste des variantes.']);

        $this->assertSame($categorieAvant, $produit->fresh()->categorie_id);
        $this->assertSame($avant, $this->etatVariantes($produit));
    }

    public function test_un_produit_simple_garde_sa_variante_par_defaut(): void
    {
        $produit = app(ProduitService::class)->creer([
            'organization_id' => $this->org->id,
            'nom' => 'Bidon',
            'produit_type_id' => $this->typeId(),
            'statut' => 'actif',
            'prix_achat' => 1000,
            'prix_vente' => 1500,
        ]);
        $sku = $produit->variantes()->value('sku');

        $this->actingAs($this->user)
            ->put(route('produits.update', $produit), [...$this->champsDuFormulaire($produit), 'prix_vente' => 1700])
            ->assertSessionHasNoErrors();

        $this->assertSame([['sku' => $sku, 'is_default' => true, 'prix_vente' => 1700]], $this->etatVariantes($produit));
    }

    public function test_un_produit_sans_variante_recoit_sa_variante_par_defaut(): void
    {
        $produit = Produit::create([
            'organization_id' => $this->org->id,
            'nom' => 'Produit sans variante',
            'produit_type_id' => $this->typeId(),
            'statut' => 'actif',
        ]);

        app(ProduitService::class)->mettreAJourSimple($produit, ['prix_achat' => 1000, 'prix_vente' => 1500]);

        $variantes = $this->etatVariantes($produit);
        $this->assertCount(1, $variantes);
        $this->assertTrue($variantes[0]['is_default']);
        $this->assertSame(1500, $variantes[0]['prix_vente']);
    }

    public function test_api_modifier_un_produit_a_plusieurs_declinaisons_ne_cree_aucune_variante(): void
    {
        Sanctum::actingAs($this->user, ['*']);
        $produit = $this->pneu(['185/65 R15', '195/65 R15'], '3274080005003');
        $avant = $this->etatVariantes($produit);
        $nouvelle = $this->categorie('Pièces de rechange');

        // Code-barres renvoyé tel quel : il appartient à la variante affichée, pas à un autre produit.
        $this->putJson(route('api.backoffice.produits.update', $produit), ['categorie_id' => $nouvelle->id, 'code_barres' => '3274080005003'])
            ->assertOk();

        $this->assertSame($nouvelle->id, $produit->fresh()->categorie_id);
        $this->assertSame($avant, $this->etatVariantes($produit));

        $this->putJson(route('api.backoffice.produits.update', $produit), ['prix_vente' => 2500])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('prix_vente');

        $this->assertSame($avant, $this->etatVariantes($produit));
    }
}
