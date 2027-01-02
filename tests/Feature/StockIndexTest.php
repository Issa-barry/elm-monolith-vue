<?php

namespace Tests\Feature;

use App\Enums\StockStatut;
use App\Models\Categorie;
use App\Models\DroitAjustementStock;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\ProduitOption;
use App\Models\ProduitOptionValeur;
use App\Models\ProduitSeuilAlerte;
use App\Models\ProduitType;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Models\User;
use App\Models\VarianteStock;
use App\Services\ProduitSeuilAlerteService;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

class StockIndexTest extends TestCase
{
    use HasProduitVariante;
    use RefreshDatabase;

    private Organization $organization;

    private Site $siteA;

    private Site $siteB;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        ProduitTypeDefaultSeeder::seedPourOrganisation($this->organization->id);
        $this->siteA = Site::factory()->create([
            'organization_id' => $this->organization->id,
            'nom' => 'Agence Alpha',
        ]);
        $this->siteB = Site::factory()->create([
            'organization_id' => $this->organization->id,
            'nom' => 'Agence Beta',
        ]);

        Permission::firstOrCreate(['name' => 'produits.read', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'admin_entreprise', 'guard_name' => 'web']);
        $this->admin = User::factory()->create(['organization_id' => $this->organization->id]);
        $this->admin->assignRole('admin_entreprise');
        $this->admin->givePermissionTo('produits.read');
        $this->admin->sites()->attach($this->siteA->id, ['role' => 'employe', 'is_default' => true]);
    }

    public function test_la_page_exige_la_permission_produits_read(): void
    {
        $user = User::factory()->create(['organization_id' => $this->organization->id]);

        $this->actingAs($user)
            ->get(route('produits.stock.index'))
            ->assertForbidden();
    }

    public function test_la_page_affiche_le_grain_variante_site_et_exclut_les_types_sans_stock(): void
    {
        $produit = $this->makeProduitAvecVariante($this->organization, [
            'nom' => 'Bidon premium',
        ], ['sku' => 'BIDON-001']);
        // Activation ET seuil PAR SITE (remplacent les anciennes colonnes globales
        // produits.alerte_stock_active/seuil_alerte_stock, désormais historiques/figées) — ici
        // uniquement sur Agence Alpha, cf. StockStatutService::alerteActivePourSite()/
        // seuilEffectifPourSite().
        ProduitSeuilAlerte::create([
            'organization_id' => $this->organization->id,
            'produit_id' => $produit->id,
            'site_id' => $this->siteA->id,
            'actif' => true,
            'seuil_alerte_stock' => 5,
        ]);
        $variante = $produit->variantePrincipale()->first();
        $secondeVariante = $this->makeVariante($produit, [
            'sku' => 'BIDON-002',
            'is_default' => false,
            'combo_hash' => 'bidon-deux',
            'position' => 2,
        ]);
        $this->stock($variante, $this->siteA, 3);
        $this->stock($secondeVariante, $this->siteA, 12);

        $this->makeProduitAvecVariante($this->organization, [
            'nom' => 'Service livraison',
            'produit_type_id' => ProduitType::where('organization_id', $this->organization->id)
                ->where('code', 'service')
                ->value('id'),
        ], ['sku' => 'SERVICE-001']);

        $this->actingAs($this->admin)
            ->get(route('produits.stock.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Produits/Stock/Index')
                ->has('stocks.data', 4)
                ->where('stocks.data.0.produit_nom', 'Bidon premium')
                ->where('stocks.data.0.site_nom', 'Agence Alpha')
                ->where('stocks.data.0.qte_disponible', 3)
                ->where('stocks.data.0.statut', 'stock_faible')
                ->where('stocks.data.0.seuil_effectif', 5)
                ->where('stocks.data.1.site_nom', 'Agence Beta')
                ->where('stocks.data.1.qte_disponible', 0)
                // Agence Beta n'a aucune ligne produit_seuils_alerte (jamais configurée) :
                // disponible par défaut (mode "Tous les sites") — statutPour() étant une
                // fonction pure, l'état réel (Rupture, quantité 0) reste affiché tel quel, que
                // l'alerte soit active ou non sur ce site (décision du 02/09/2026 après-midi).
                ->where('stocks.data.1.statut', 'rupture')
            );
    }

    /**
     * Une alerte désactivée (actif=false) n'exclut PLUS ce site du filtre "Rupture de stock" —
     * le stock physique reste réel indépendamment de l'alerte (décision du 02/09/2026
     * après-midi) : seule la DISPONIBILITÉ gouverne ces filtres, jamais l'alerte.
     */
    public function test_le_filtre_rupture_inclut_un_site_disponible_meme_sans_alerte_active(): void
    {
        $produit = $this->makeProduitAvecVariante($this->organization, [
            'nom' => 'Produit sans alerte mais disponible',
        ], ['sku' => 'RUPT-SANS-ALERTE-001']);
        ProduitSeuilAlerte::create([
            'organization_id' => $this->organization->id,
            'produit_id' => $produit->id,
            'site_id' => $this->siteA->id,
            'actif' => false,
            'seuil_alerte_stock' => 10,
        ]);
        $this->stock($produit->variantePrincipale()->first(), $this->siteA, 0);

        $this->actingAs($this->admin)
            ->get(route('produits.stock.index', ['stock_statut' => ['rupture'], 'site_ids' => [$this->siteA->id]]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 1)
                ->where('stocks.data.0.produit_nom', 'Produit sans alerte mais disponible')
            );
    }

    /**
     * Régression 02/09/2026 après-midi : les filtres de statut (Rupture/Stock faible/Stock
     * négatif/Disponible) doivent exclure un site NON DISPONIBLE pour ce produit — aucune
     * rupture "métier" ne peut exister là où le produit n'est pas vendu/géré.
     */
    public function test_le_filtre_rupture_exclut_un_site_non_disponible(): void
    {
        $produitDisponible = $this->makeProduitAvecVariante($this->organization, [
            'nom' => 'Produit disponible',
        ], ['sku' => 'RUPT-DISPO-001']);
        $this->stock($produitDisponible->variantePrincipale()->first(), $this->siteA, 0);

        $produitNonDisponible = $this->makeProduitAvecVariante($this->organization, [
            'nom' => 'Produit non disponible',
        ], ['sku' => 'RUPT-NON-DISPO-001']);
        ProduitSeuilAlerte::create([
            'organization_id' => $this->organization->id,
            'produit_id' => $produitNonDisponible->id,
            'site_id' => $this->siteA->id,
            'disponible' => false,
        ]);
        $this->stock($produitNonDisponible->variantePrincipale()->first(), $this->siteA, 0);

        // Scopé sur siteA (site_ids) : la page croise chaque variante avec CHAQUE site
        // consultable (cf. stockQuery()), donc sans ce filtre siteB apparaîtrait aussi — hors
        // sujet ici, où seul siteA porte une configuration explicite pour les deux produits.
        $this->actingAs($this->admin)
            ->get(route('produits.stock.index', ['stock_statut' => ['rupture'], 'site_ids' => [$this->siteA->id]]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 1)
                ->where('stocks.data.0.produit_nom', 'Produit disponible')
            );
    }

    /**
     * Garde-fou de couverture (régression 04/09/2026 : `stock_statut=disponible` — et
     * `stock_negatif` — n'étaient exercés par AUCUN test avant ce correctif, seule branche du
     * match() de stockQuery() jamais atteinte par la suite). Garantit que chaque valeur de
     * l'enum reste au moins EXÉCUTÉE (colonnes/jointures valides, pas d'exception PHP). Ne
     * détecte PAS un mismatch placeholders/bindings dans un whereRaw() : la suite tourne sur
     * SQLite (phpunit.xml), qui — contrairement à MySQL/HY093 — complète silencieusement un `?`
     * non lié par NULL au lieu de lever une erreur (vérifié empiriquement en rejouant ce test
     * contre le bug d'origine : il passait toujours). Le seul test qui détecte réellement ce
     * mismatch est celui ci-dessous, car il inclut un produit SANS ligne produit_seuils_alerte —
     * c'est exactement ce cas qui fait basculer le `?` non lié sur NULL et fausse le résultat.
     */
    public function test_chaque_valeur_de_stock_statut_sexecute_sans_erreur_sql(): void
    {
        $produit = $this->makeProduitAvecVariante($this->organization, [], ['sku' => 'SMOKE-STATUT-001']);
        $this->stock($produit->variantePrincipale()->first(), $this->siteA, 5);

        foreach (StockStatut::cases() as $statut) {
            $this->actingAs($this->admin)
                ->get(route('produits.stock.index', ['stock_statut' => [$statut->value], 'site_ids' => [$this->siteA->id]]))
                ->assertOk();
        }
    }

    /**
     * Régression 04/09/2026 (SQLSTATE[HY093] en production sur MySQL) : {$seuil} apparaît deux
     * fois dans la même expression whereRaw ("(seuil <= 0 OR quantite > seuil)") donc deux `?` à
     * lier, mais un seul binding était fourni. En local/CI (SQLite), ce mismatch ne lève PAS
     * d'erreur — le `?` non lié est silencieusement traité comme NULL — d'où l'assertion sur les
     * DONNÉES retournées plutôt que sur l'absence d'exception : `produitSansSeuil` (aucune ligne
     * produit_seuils_alerte) est le cas précis où le `?` non lié fausse le résultat, car c'est le
     * seul chemin qui dépend de la valeur de repli portée par ce second placeholder.
     */
    public function test_le_filtre_disponible_ne_leve_pas_derreur_sql_et_retourne_les_lignes_attendues(): void
    {
        $produitSansSeuil = $this->makeProduitAvecVariante($this->organization, [
            'nom' => 'Produit disponible sans seuil configuré',
        ], ['sku' => 'DISPO-SANS-SEUIL-001']);
        // Sans ligne produit_seuils_alerte, le seuil effectif retombe sur le seuil organisation
        // (10 par défaut, cf. Parametre::getSeuilStockFaible()) : le stock doit le dépasser pour
        // tomber dans "Disponible" plutôt que "Stock faible".
        $this->stock($produitSansSeuil->variantePrincipale()->first(), $this->siteA, 15);

        $produitAvecSeuil = $this->makeProduitAvecVariante($this->organization, [
            'nom' => 'Produit disponible au-dessus du seuil',
        ], ['sku' => 'DISPO-AVEC-SEUIL-001']);
        ProduitSeuilAlerte::create([
            'organization_id' => $this->organization->id,
            'produit_id' => $produitAvecSeuil->id,
            'site_id' => $this->siteA->id,
            'actif' => true,
            'seuil_alerte_stock' => 5,
        ]);
        $this->stock($produitAvecSeuil->variantePrincipale()->first(), $this->siteA, 20);

        $produitRupture = $this->makeProduitAvecVariante($this->organization, [
            'nom' => 'Produit en rupture',
        ], ['sku' => 'DISPO-RUPTURE-001']);
        $this->stock($produitRupture->variantePrincipale()->first(), $this->siteA, 0);

        $this->actingAs($this->admin)
            ->get(route('produits.stock.index', ['stock_statut' => ['disponible'], 'site_ids' => [$this->siteA->id]]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 2)
                ->where('stocks.data.0.produit_nom', 'Produit disponible au-dessus du seuil')
                ->where('stocks.data.1.produit_nom', 'Produit disponible sans seuil configuré')
            );
    }

    public function test_les_filtres_site_recherche_categorie_et_statut_sont_appliques(): void
    {
        $categorie = Categorie::create([
            'organization_id' => $this->organization->id,
            'nom' => 'Boissons',
        ]);
        $produit = $this->makeProduitAvecVariante($this->organization, [
            'nom' => 'Eau minérale',
            'categorie_id' => $categorie->id,
        ], ['sku' => 'EAU-FILTRE-001']);
        app(ProduitSeuilAlerteService::class)->definir($produit, $this->siteA->id, true, 10);
        $this->stock($produit->variantePrincipale()->first(), $this->siteA, 5);

        $autre = $this->makeProduitAvecVariante($this->organization, [
            'nom' => 'Carton vide',
        ], ['sku' => 'CARTON-001']);
        $this->stock($autre->variantePrincipale()->first(), $this->siteA, 20);

        $this->actingAs($this->admin)
            ->get(route('produits.stock.index', [
                'site_ids' => [$this->siteA->id],
                'search' => 'EAU-FILTRE',
                'categorie_id' => [$categorie->id],
                'stock_statut' => ['stock_faible'],
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 1)
                ->where('stocks.data.0.produit_id', $produit->id)
                ->where('stocks.data.0.site_id', $this->siteA->id)
                ->where('filters.site_ids.0', $this->siteA->id)
            );
    }

    public function test_un_non_admin_ne_voit_que_ses_sites_meme_si_un_autre_site_est_demande(): void
    {
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $manager = User::factory()->create(['organization_id' => $this->organization->id]);
        $manager->assignRole('manager');
        $manager->givePermissionTo('produits.read');
        $manager->sites()->attach($this->siteA->id, ['role' => 'employe', 'is_default' => true]);

        $produit = $this->makeProduitAvecVariante($this->organization, [], ['sku' => 'SCOPE-001']);
        $variante = $produit->variantePrincipale()->first();
        $this->stock($variante, $this->siteA, 7);
        $this->stock($variante, $this->siteB, 99);

        $this->actingAs($manager)
            ->get(route('produits.stock.index', ['site_ids' => [$this->siteB->id]]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 1)
                ->where('stocks.data.0.site_id', $this->siteA->id)
                ->where('stocks.data.0.qte_disponible', 7)
                ->where('filters.site_ids.0', $this->siteA->id)
            );
    }

    public function test_aucune_donnee_dune_autre_organisation_nest_retournee(): void
    {
        $autreOrganisation = Organization::factory()->create();
        ProduitTypeDefaultSeeder::seedPourOrganisation($autreOrganisation->id);
        $autreSite = Site::factory()->create(['organization_id' => $autreOrganisation->id]);
        $autreProduit = $this->makeProduitAvecVariante($autreOrganisation, [
            'nom' => 'Produit secret',
        ], ['sku' => 'SECRET-001']);
        $this->stock($autreProduit->variantePrincipale()->first(), $autreSite, 50);

        $this->actingAs($this->admin)
            ->get(route('produits.stock.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('stocks.data', 0));
    }

    public function test_le_droit_dajustement_est_expose_uniquement_sur_les_sites_autorises(): void
    {
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $manager = User::factory()->create(['organization_id' => $this->organization->id]);
        $manager->assignRole('manager');
        $manager->givePermissionTo('produits.read');
        $manager->sites()->attach([
            $this->siteA->id => ['role' => 'employe', 'is_default' => true],
            $this->siteB->id => ['role' => 'employe', 'is_default' => false],
        ]);
        DroitAjustementStock::create([
            'organization_id' => $this->organization->id,
            'role_name' => 'manager',
            'perimetre' => 'agences_selectionnees',
            'sites' => [$this->siteA->id],
            'peut_augmenter' => true,
            'peut_diminuer' => false,
        ]);
        $this->makeProduitAvecVariante($this->organization, [], ['sku' => 'DROIT-001']);

        $this->actingAs($manager)
            ->get(route('produits.stock.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 2)
                ->where('stocks.data.0.site_id', $this->siteA->id)
                ->where('stocks.data.0.can_ajuster', true)
                ->where('stocks.data.1.site_id', $this->siteB->id)
                ->where('stocks.data.1.can_ajuster', false)
                ->where('can_augmenter_stock', true)
                ->where('can_diminuer_stock', false)
            );
    }

    public function test_historique_est_filtre_par_variante_et_site_et_protege_le_scope_site(): void
    {
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $manager = User::factory()->create(['organization_id' => $this->organization->id]);
        $manager->assignRole('manager');
        $manager->givePermissionTo('produits.read');
        $manager->sites()->attach($this->siteA->id, ['role' => 'employe', 'is_default' => true]);

        $produit = $this->makeProduitAvecVariante($this->organization, [], ['sku' => 'HIST-001']);
        $variante = $produit->variantePrincipale()->first();
        $this->mouvement($variante, $this->siteA, 4, $manager);
        $this->mouvement($variante, $this->siteB, 9, $manager);

        $this->actingAs($manager)
            ->getJson(route('produits.historique', $produit).'?variante_id='.$variante->id.'&site_id='.$this->siteA->id)
            ->assertOk()
            ->assertJsonCount(1, 'ajustements')
            ->assertJsonPath('ajustements.0.site_nom', $this->siteA->nom);

        $this->actingAs($manager)
            ->getJson(route('produits.historique', $produit).'?variante_id='.$variante->id.'&site_id='.$this->siteB->id)
            ->assertNotFound();
    }

    public function test_la_photo_de_variante_est_prioritaire_avec_repli_sur_le_produit(): void
    {
        $produit = $this->makeProduitAvecVariante($this->organization, ['nom' => 'Bouteilles']);
        $variante = $produit->variantePrincipale()->first();
        $this->makeVariante($produit, ['sku' => 'PHOTO-002', 'is_default' => false, 'combo_hash' => 'photo-deux', 'position' => 2]);

        $this->actingAs($this->admin)->get(route('produits.stock.index'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('stocks.data.0.image_url', null)
            ->where('stocks.data.2.image_url', null));

        $produit->medias()->create([
            'organization_id' => $this->organization->id,
            'path' => 'produits/secondaire.jpg',
            'is_primary' => false,
            'position' => 0,
        ]);
        $produit->medias()->create([
            'organization_id' => $this->organization->id,
            'path' => 'produits/principale.jpg',
            'is_primary' => true,
            'position' => 1,
        ]);
        $photoVariante = $produit->medias()->create([
            'organization_id' => $this->organization->id,
            'path' => 'produits/variante.jpg',
            'is_primary' => false,
            'position' => 2,
        ]);
        $variante->update(['media_id' => $photoVariante->id]);

        $this->actingAs($this->admin)->get(route('produits.stock.index'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('stocks.data', 4)
            ->where('stocks.data.0.image_url', Storage::disk('public')->url('produits/variante.jpg'))
            ->where('stocks.data.1.image_url', Storage::disk('public')->url('produits/variante.jpg'))
            ->where('stocks.data.2.image_url', Storage::disk('public')->url('produits/principale.jpg'))
            ->where('stocks.data.3.image_url', Storage::disk('public')->url('produits/principale.jpg')));
    }

    public function test_la_recherche_globale_couvre_produit_sku_reference_variante_agence_et_categorie(): void
    {
        $this->siteB->update(['code' => 'BTA77']);
        $boissons = Categorie::create([
            'organization_id' => $this->organization->id,
            'nom' => 'Boissons fraîches',
        ]);
        $eau = $this->makeProduitAvecVariante($this->organization, [
            'nom' => 'Eau minérale',
            'categorie_id' => $boissons->id,
        ], ['sku' => 'EAU-RG-001', 'code_barres' => '3760000000017']);
        $carton = $this->makeProduitAvecVariante($this->organization, [
            'nom' => 'Carton vide',
        ], ['sku' => 'CRT-RG-002']);
        $option = ProduitOption::create([
            'organization_id' => $this->organization->id,
            'produit_id' => $carton->id,
            'nom' => 'Conditionnement',
            'position' => 1,
        ]);
        $valeur = ProduitOptionValeur::create([
            'organization_id' => $this->organization->id,
            'produit_option_id' => $option->id,
            'valeur' => 'Lot de six',
            'position' => 1,
        ]);
        $lot = $this->makeVariante($carton, [
            'is_default' => false,
            'sku' => 'CRT-RG-LOT',
            'combo_hash' => 'lot-de-six',
        ]);
        $lot->valeurs()->attach($valeur->id, ['produit_option_id' => $option->id]);

        // Données homonymes d'une autre organisation : jamais retournées.
        $autreOrganisation = Organization::factory()->create();
        ProduitTypeDefaultSeeder::seedPourOrganisation($autreOrganisation->id);
        Site::factory()->create(['organization_id' => $autreOrganisation->id, 'nom' => 'Agence Beta']);
        $this->makeProduitAvecVariante($autreOrganisation, ['nom' => 'Eau minérale'], ['sku' => 'EAU-RG-001']);

        $lignes = fn (string $recherche) => collect(
            $this->actingAs($this->admin)
                ->get(route('produits.stock.index', ['recherche' => $recherche]))
                ->assertOk()
                ->viewData('page')['props']['stocks']['data']
        )->map(fn (array $ligne) => $ligne['variante_id'].'@'.$ligne['site_id'])->sort()->values()->all();

        $varianteEau = $eau->variantePrincipale()->first()->id;
        $varianteCarton = $carton->variantePrincipale()->first()->id;
        $surLesDeuxSites = fn (string $variante) => [$variante.'@'.$this->siteA->id, $variante.'@'.$this->siteB->id];
        $trie = fn (array $valeurs) => collect($valeurs)->sort()->values()->all();

        $this->assertSame($trie($surLesDeuxSites($varianteEau)), $lignes('minérale'), 'nom du produit');
        $this->assertSame($trie($surLesDeuxSites($varianteEau)), $lignes('EAU-RG'), 'SKU');
        $this->assertSame($trie($surLesDeuxSites($varianteEau)), $lignes('3760000000017'), 'code-barres');
        $this->assertSame($trie($surLesDeuxSites($varianteEau)), $lignes('fraîches'), 'catégorie');
        $this->assertSame($trie($surLesDeuxSites($lot->id)), $lignes('Lot de six'), 'variante');
        $this->assertSame(
            $trie([$varianteEau.'@'.$this->siteB->id, $varianteCarton.'@'.$this->siteB->id, $lot->id.'@'.$this->siteB->id]),
            $lignes('Beta'),
            'nom de l’agence',
        );
        $this->assertSame($lignes('Beta'), $lignes('BTA77'), 'code de l’agence');
        $this->assertSame([], $lignes('introuvable-xyz'));
    }

    public function test_la_recherche_globale_se_combine_avec_les_autres_filtres_et_est_renvoyee(): void
    {
        $produit = $this->makeProduitAvecVariante($this->organization, ['nom' => 'Eau minérale'], ['sku' => 'EAU-CB-001']);
        $this->stock($produit->variantePrincipale()->first(), $this->siteA, 5);

        $this->actingAs($this->admin)
            ->get(route('produits.stock.index', [
                'recherche' => 'Eau',
                'site_ids' => [$this->siteA->id],
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 1)
                ->where('stocks.data.0.site_id', $this->siteA->id)
                ->where('filters.recherche', 'Eau')
            );
    }

    private function stock(ProduitVariante $variante, Site $site, int $quantite): void
    {
        VarianteStock::create([
            'organization_id' => $variante->organization_id,
            'produit_variante_id' => $variante->id,
            'site_id' => $site->id,
            'qte_stock' => $quantite,
        ]);
    }

    private function mouvement(ProduitVariante $variante, Site $site, int $quantite, User $user): void
    {
        MouvementStock::create([
            'organization_id' => $variante->organization_id,
            'produit_variante_id' => $variante->id,
            'site_id' => $site->id,
            'type' => 'entree',
            'quantite' => $quantite,
            'stock_avant' => 0,
            'stock_apres' => $quantite,
            'created_by' => $user->id,
        ]);
    }
}
