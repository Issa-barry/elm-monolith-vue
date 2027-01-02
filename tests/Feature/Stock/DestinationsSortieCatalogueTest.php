<?php

namespace Tests\Feature\Stock;

use App\Enums\DestinationSortie;
use App\Models\AuditLog;
use App\Models\Categorie;
use App\Models\DroitAjustementStock;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\ProduitType;
use App\Models\Site;
use App\Models\VarianteStock;
use App\Services\ProduitService;
use App\Services\Stock\ActivationSortiesStockService;
use App\Services\Stock\DestinationsSortieService;
use App\Support\Stock\Catalogue\ResolutionDestinationSortie;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Catalogue des destinations de sortie (ADR 0079, lot 2, STK-001 à STK-015) : réglage « Sorties
 * autorisées » des catégories, résolution par les parents, refus par défaut, audit, aperçu et
 * restriction des motifs de diminution (STK-003).
 */
class DestinationsSortieCatalogueTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initOrgAndUser([
            'produits.read', 'produits.create', 'produits.update',
            'categories.read', 'categories.create', 'categories.update',
        ]);
        ProduitTypeDefaultSeeder::seedPourOrganisation($this->org->id);

        DroitAjustementStock::create([
            'organization_id' => $this->org->id,
            'role_name' => 'admin_entreprise',
            'perimetre' => 'toutes_agences',
            'peut_augmenter' => true,
            'peut_diminuer' => true,
        ]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function categorie(string $nom, ?string $sorties = null, ?Categorie $parent = null, ?Organization $org = null): Categorie
    {
        return Categorie::create([
            'organization_id' => ($org ?? $this->org)->id,
            'nom' => $nom,
            'parent_id' => $parent?->id,
            'sorties_autorisees' => $sorties,
        ]);
    }

    private function produit(?Categorie $categorie, int $stock = 0, string $type = 'materiel', ?Organization $org = null, string $nom = 'Pièce test'): Produit
    {
        $org ??= $this->org;
        ProduitTypeDefaultSeeder::seedPourOrganisation($org->id);

        $produit = app(ProduitService::class)->creer([
            'organization_id' => $org->id,
            'nom' => $nom,
            'produit_type_id' => ProduitType::where('organization_id', $org->id)->where('code', $type)->value('id'),
            'statut' => 'actif',
            'prix_achat' => 500,
        ]);
        $produit->updateQuietly(['categorie_id' => $categorie?->id]);

        if ($stock > 0) {
            VarianteStock::create([
                'organization_id' => $org->id,
                'produit_variante_id' => $produit->variantePrincipale()->first()->id,
                'site_id' => $this->site()->id,
                'qte_stock' => $stock,
            ]);
            $produit->updateQuietly(['qte_stock' => $stock]);
        }

        return $produit->fresh();
    }

    private function activerSorties(): void
    {
        app(ActivationSortiesStockService::class)->activer($this->org, $this->user);
    }

    private function site(): Site
    {
        return $this->user->sites()->first();
    }

    private function journal(Categorie|Produit|Organization $modele): AuditLog
    {
        return AuditLog::where('auditable_type', $modele->getMorphClass())
            ->where('auditable_id', $modele->getKey())
            ->latest('id')
            ->firstOrFail();
    }

    // ── Résolution (STK-001, STK-002, STK-004) ────────────────────────────────

    public function test_heritage_sur_plusieurs_niveaux(): void
    {
        $racine = $this->categorie('Pièces', 'vehicule');
        $moteur = $this->categorie('Moteur', null, $racine);
        $filtres = $this->categorie('Filtres', null, $moteur);

        $resolution = DestinationsSortieService::resoudrePourProduit($this->produit($filtres));

        $this->assertSame(DestinationSortie::VEHICULE, $resolution->destination);
        $this->assertSame(ResolutionDestinationSortie::RAISON_REGLAGE, $resolution->raison);
        $this->assertTrue($resolution->heritee());
        $this->assertSame($filtres->id, $resolution->categorieId);
        $this->assertSame($racine->id, $resolution->categorieSourceId);
        $this->assertSame('Pièces', $resolution->categorieSourceNom);
    }

    public function test_le_reglage_le_plus_proche_l_emporte_sur_celui_des_parents(): void
    {
        $racine = $this->categorie('Pièces', 'vehicule');
        $bureau = $this->categorie('Fournitures', 'interne', $racine);
        $papier = $this->categorie('Papier', null, $bureau);
        $bloquee = $this->categorie('Réservée', 'aucune', $racine);

        $this->assertSame(DestinationSortie::INTERNE, DestinationsSortieService::resoudrePourProduit($this->produit($papier))->destination);
        $this->assertSame($bureau->id, DestinationsSortieService::resoudrePourProduit($this->produit($papier))->categorieSourceId);

        $resolution = DestinationsSortieService::resoudrePourProduit($this->produit($bloquee));
        $this->assertSame(DestinationSortie::AUCUNE, $resolution->destination);
        $this->assertSame(ResolutionDestinationSortie::RAISON_REGLAGE, $resolution->raison);
        $this->assertFalse($resolution->heritee());
    }

    public function test_racine_sans_reglage_n_autorise_aucune_sortie(): void
    {
        $racine = $this->categorie('Divers');
        $enfant = $this->categorie('Divers 2', null, $racine);

        $resolution = DestinationsSortieService::resoudrePourProduit($this->produit($enfant));

        $this->assertSame(DestinationSortie::AUCUNE, $resolution->destination);
        $this->assertSame(ResolutionDestinationSortie::RAISON_SANS_REGLAGE, $resolution->raison);
        $this->assertNull($resolution->categorieSourceId);
    }

    public function test_produit_sans_categorie_n_autorise_aucune_sortie(): void
    {
        $resolution = DestinationsSortieService::resoudrePourProduit($this->produit(null));

        $this->assertSame(DestinationSortie::AUCUNE, $resolution->destination);
        $this->assertSame(ResolutionDestinationSortie::RAISON_SANS_CATEGORIE, $resolution->raison);
    }

    public function test_produit_non_gere_en_stock_n_autorise_aucune_sortie(): void
    {
        $categorie = $this->categorie('Prestations', 'les_deux');

        $resolution = DestinationsSortieService::resoudrePourProduit($this->produit($categorie, type: 'service'));

        $this->assertSame(DestinationSortie::AUCUNE, $resolution->destination);
        $this->assertSame(ResolutionDestinationSortie::RAISON_NON_GERE_EN_STOCK, $resolution->raison);
    }

    public function test_les_quatre_destinations(): void
    {
        $attendu = [
            'vehicule' => [true, false],
            'interne' => [false, true],
            'les_deux' => [true, true],
            'aucune' => [false, false],
        ];

        foreach ($attendu as $valeur => [$vehicule, $interne]) {
            $produit = $this->produit($this->categorie("Cat {$valeur}", $valeur));
            $destination = DestinationsSortieService::resoudrePourProduit($produit)->destination;

            $this->assertSame($valeur, $destination->value);
            $this->assertSame($vehicule, $destination->autoriseVehicule(), $valeur);
            $this->assertSame($interne, $destination->autoriseInterne(), $valeur);
            $this->assertSame($vehicule || $interne, $destination->autoriseUneDestination(), $valeur);
        }
    }

    public function test_le_mode_verrouille_donne_la_meme_resolution(): void
    {
        $racine = $this->categorie('Pièces', 'les_deux');
        $produit = $this->produit($this->categorie('Freins', null, $racine));

        $resolution = DestinationsSortieService::resoudrePourProduit($produit, verrouiller: true);

        $this->assertSame(DestinationSortie::LES_DEUX, $resolution->destination);
        $this->assertSame($racine->id, $resolution->categorieSourceId);
    }

    public function test_aucun_reglage_au_niveau_du_produit(): void
    {
        $this->assertNotContains('sorties_autorisees', (new Produit)->getFillable());
        $this->assertFalse(\Schema::hasColumn('produits', 'sorties_autorisees'));
    }

    // ── Enregistrement et audit des catégories (STK-001, STK-011) ─────────────

    public function test_creation_avec_reglage_et_audit(): void
    {
        $this->actingAs($this->user)
            ->post(route('produits.categories.store'), ['nom' => 'Pièces', 'sorties_autorisees' => 'vehicule'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $categorie = Categorie::where('nom', 'Pièces')->firstOrFail();
        $this->assertSame('vehicule', $categorie->sorties_autorisees);

        $journal = $this->journal($categorie);
        $this->assertSame('created', $journal->event_code);
        $this->assertSame('Véhicule', $journal->new_values['sorties_autorisees']);
    }

    public function test_reglage_invalide_refuse(): void
    {
        $categorie = $this->categorie('Pièces');

        $this->actingAs($this->user)
            ->put(route('produits.categories.update', $categorie), ['nom' => 'Pièces', 'sorties_autorisees' => 'partout'])
            ->assertSessionHasErrors('sorties_autorisees');

        $this->assertNull($categorie->fresh()->sorties_autorisees);
    }

    public function test_audit_du_reglage_et_du_parent_avec_anciennes_et_nouvelles_valeurs(): void
    {
        $atelier = $this->categorie('Atelier', 'interne');
        $categorie = $this->categorie('Pièces', 'vehicule');

        $this->actingAs($this->user)
            ->put(route('produits.categories.update', $categorie), [
                'nom' => 'Pièces',
                'parent_id' => $atelier->id,
                'sorties_autorisees' => null,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNull($categorie->fresh()->sorties_autorisees);
        $this->assertSame($atelier->id, $categorie->fresh()->parent_id);

        $journal = $this->journal($categorie);
        $this->assertSame('updated', $journal->event_code);
        $this->assertSame('Aucune (catégorie racine)', $journal->old_values['parent']);
        $this->assertSame('Atelier', $journal->new_values['parent']);
        $this->assertSame('Véhicule', $journal->old_values['sorties_autorisees']);
        $this->assertStringContainsString('parente', $journal->new_values['sorties_autorisees']);
    }

    public function test_modification_sans_changement_ne_journalise_rien(): void
    {
        $categorie = $this->categorie('Pièces', 'vehicule');

        $this->actingAs($this->user)
            ->put(route('produits.categories.update', $categorie), ['nom' => 'Pièces', 'sorties_autorisees' => 'vehicule'])
            ->assertRedirect();

        $this->assertSame(0, AuditLog::where('auditable_id', $categorie->id)->count());
    }

    public function test_index_des_categories_expose_le_reglage_et_la_resolution(): void
    {
        $racine = $this->categorie('Pièces', 'vehicule');
        $this->categorie('Freins', null, $racine);

        $props = $this->actingAs($this->user)
            ->get(route('produits.categories.index'))
            ->assertOk()
            ->original->getData()['page']['props'];

        $freins = collect($props['categories'])->firstWhere('nom', 'Freins');
        $this->assertNull($freins['sorties_autorisees']);
        $this->assertSame('vehicule', $freins['sorties_resolues']['destination']);
        $this->assertTrue($freins['sorties_resolues']['heritee']);
        $this->assertSame('Pièces', $freins['sorties_resolues']['categorie_source_nom']);
        $this->assertCount(4, $props['destinations_sortie']);
    }

    // ── Changement de catégorie d'un produit (STK-011, STK-012) ───────────────

    public function test_changement_de_categorie_avec_du_stock_est_audite_sans_toucher_au_stock(): void
    {
        $avant = $this->categorie('Consommables');
        $apres = $this->categorie('Pièces', 'vehicule');
        $produit = $this->produit($avant, stock: 40);
        $mouvements = \DB::table('mouvements_stock')->count();

        $this->actingAs($this->user)
            ->put(route('produits.update', $produit), [
                'nom' => $produit->nom,
                'produit_type_id' => $produit->produit_type_id,
                'statut' => 'actif',
                'categorie_id' => $apres->id,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame($apres->id, $produit->fresh()->categorie_id);
        $this->assertSame(40, (int) $produit->fresh()->qte_stock);
        $this->assertSame(40, (int) VarianteStock::where('produit_variante_id', $produit->variantePrincipale()->first()->id)->value('qte_stock'));
        $this->assertSame($mouvements, \DB::table('mouvements_stock')->count());

        $journal = $this->journal($produit);
        $this->assertSame('Consommables', $journal->old_values['categorie']);
        $this->assertSame('Pièces', $journal->new_values['categorie']);
        $this->assertSame(DestinationSortie::VEHICULE, DestinationsSortieService::resoudrePourProduit($produit->fresh())->destination);
    }

    public function test_changement_de_reglage_ne_modifie_aucune_operation_passee(): void
    {
        $categorie = $this->categorie('Pièces', 'vehicule');
        $produit = $this->produit($categorie, stock: 10);

        $this->actingAs($this->user)
            ->post(route('produits.ajuster-stock', $produit), [
                'site_id' => $this->site()->id,
                'date' => now()->toDateString(),
                'diminuer' => 2,
                'motif_type' => 'casse',
            ])
            ->assertSessionHasNoErrors();
        $mouvementsAvant = \DB::table('mouvements_stock')->orderBy('id')->get()->toArray();

        $this->actingAs($this->user)
            ->put(route('produits.categories.update', $categorie), ['nom' => 'Pièces', 'sorties_autorisees' => 'aucune'])
            ->assertSessionHasNoErrors();

        $this->assertEquals($mouvementsAvant, \DB::table('mouvements_stock')->orderBy('id')->get()->toArray());
        $this->assertSame(8, (int) $produit->fresh()->qte_stock);
    }

    // ── Aperçu (STK-014) ──────────────────────────────────────────────────────

    public function test_apercu_categorie_compte_les_produits_et_sous_categories_concernes(): void
    {
        $racine = $this->categorie('Pièces');
        $freins = $this->categorie('Freins', null, $racine);
        $pneus = $this->categorie('Pneus', 'interne', $racine);
        $this->produit($racine, stock: 5, nom: 'Courroie');
        $this->produit($freins, stock: 12, nom: 'Plaquette');
        $this->produit($pneus, stock: 30, nom: 'Pneu');
        $this->produit($freins, type: 'service', nom: 'Montage');

        $reponse = $this->actingAs($this->user)
            ->getJson(route('produits.categories.apercu-sorties', ['categorie' => $racine, 'sorties_autorisees' => 'vehicule']))
            ->assertOk()
            ->json();

        $this->assertTrue($reponse['change']);
        $this->assertSame('aucune', $reponse['avant']['destination']);
        $this->assertSame('vehicule', $reponse['apres']['destination']);
        $this->assertSame(2, $reponse['produits_concernes']);
        $this->assertSame(17, $reponse['quantite_en_stock']);
        $this->assertSame(1, $reponse['sous_categories_concernees']);
        $this->assertSame([['avant' => 'Aucune', 'apres' => 'Véhicule', 'produits' => 2, 'quantite' => 17]], $reponse['transitions']);

        $this->assertNull($racine->fresh()->sorties_autorisees);
        $this->assertSame(0, AuditLog::where('auditable_id', $racine->id)->count());
    }

    public function test_apercu_categorie_d_un_changement_de_parent(): void
    {
        $atelier = $this->categorie('Atelier', 'interne');
        $categorie = $this->categorie('Outils');
        $this->produit($categorie, stock: 3);

        $reponse = $this->actingAs($this->user)
            ->getJson(route('produits.categories.apercu-sorties', ['categorie' => $categorie, 'parent_id' => $atelier->id]))
            ->assertOk()
            ->json();

        $this->assertTrue($reponse['change']);
        $this->assertSame('interne', $reponse['apres']['destination']);
        $this->assertTrue($reponse['apres']['heritee']);
        $this->assertSame(1, $reponse['produits_concernes']);
    }

    public function test_apercu_categorie_sans_effet(): void
    {
        $categorie = $this->categorie('Pièces', 'vehicule');
        $this->produit($categorie, stock: 3);

        $reponse = $this->actingAs($this->user)
            ->getJson(route('produits.categories.apercu-sorties', ['categorie' => $categorie, 'sorties_autorisees' => 'vehicule']))
            ->assertOk()
            ->json();

        $this->assertFalse($reponse['change']);
        $this->assertSame(0, $reponse['produits_concernes']);
    }

    public function test_apercu_categorie_refuse_un_parent_descendant(): void
    {
        $racine = $this->categorie('Pièces');
        $enfant = $this->categorie('Freins', null, $racine);

        $this->actingAs($this->user)
            ->getJson(route('produits.categories.apercu-sorties', ['categorie' => $racine, 'parent_id' => $enfant->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_id');
    }

    public function test_apercu_categorie_exige_la_permission_de_modifier(): void
    {
        $categorie = $this->categorie('Pièces');
        $lecteur = $this->makeUserWithPermissions($this->org, ['categories.read']);
        $lecteur->sites()->attach($this->site()->id, ['role' => 'employe', 'is_default' => true]);

        $this->actingAs($lecteur)
            ->getJson(route('produits.categories.apercu-sorties', ['categorie' => $categorie, 'sorties_autorisees' => 'vehicule']))
            ->assertForbidden();
    }

    public function test_apercu_produit_d_un_changement_de_categorie(): void
    {
        $pieces = $this->categorie('Pièces', 'les_deux');
        $produit = $this->produit($this->categorie('Divers'), stock: 25);

        $reponse = $this->actingAs($this->user)
            ->getJson(route('produits.apercu-categorie', ['produit' => $produit, 'categorie_id' => $pieces->id]))
            ->assertOk()
            ->json();

        $this->assertTrue($reponse['change']);
        $this->assertSame('aucune', $reponse['avant']['destination']);
        $this->assertSame('les_deux', $reponse['apres']['destination']);
        $this->assertSame(25, $reponse['quantite_en_stock']);
        $this->assertSame('Divers', $produit->fresh()->categorie->nom);

        $sansCategorie = $this->actingAs($this->user)
            ->getJson(route('produits.apercu-categorie', ['produit' => $produit]))
            ->assertOk()
            ->json();
        $this->assertFalse($sansCategorie['change']);
        $this->assertSame('sans_categorie', $sansCategorie['apres']['raison']);
    }

    // ── Isolation entre organisations ─────────────────────────────────────────

    public function test_la_resolution_ignore_les_categories_d_une_autre_organisation(): void
    {
        $autre = Organization::factory()->create();
        $etrangere = $this->categorie('Étrangère', 'vehicule', org: $autre);

        $resolution = DestinationsSortieService::resoudrePourCategorie($etrangere->id, $this->org->id);
        $this->assertSame(DestinationSortie::AUCUNE, $resolution->destination);
        $this->assertSame(ResolutionDestinationSortie::RAISON_SANS_CATEGORIE, $resolution->raison);

        $this->assertArrayNotHasKey($etrangere->id, DestinationsSortieService::catalogue($this->org->id));
    }

    public function test_apercus_refuses_pour_une_autre_organisation(): void
    {
        $autre = Organization::factory()->create();
        $etrangere = $this->categorie('Étrangère', 'vehicule', org: $autre);
        $produitEtranger = $this->produit($etrangere, org: $autre);
        $maCategorie = $this->categorie('Pièces');
        $monProduit = $this->produit($maCategorie);

        $this->actingAs($this->user)
            ->getJson(route('produits.categories.apercu-sorties', ['categorie' => $etrangere, 'sorties_autorisees' => 'aucune']))
            ->assertForbidden();

        $this->actingAs($this->user)
            ->getJson(route('produits.apercu-categorie', ['produit' => $produitEtranger, 'categorie_id' => $maCategorie->id]))
            ->assertForbidden();

        $this->actingAs($this->user)
            ->getJson(route('produits.categories.apercu-sorties', ['categorie' => $maCategorie, 'parent_id' => $etrangere->id]))
            ->assertJsonValidationErrors('parent_id');

        $this->actingAs($this->user)
            ->getJson(route('produits.apercu-categorie', ['produit' => $monProduit, 'categorie_id' => $etrangere->id]))
            ->assertJsonValidationErrors('categorie_id');
    }

    // ── Activation du circuit des sorties ─────────────────────────────────────

    public function test_avant_activation_l_ajustement_web_garde_tous_les_motifs(): void
    {
        $produit = $this->produit($this->categorie('Pièces', 'vehicule'), stock: 10);

        foreach (['don', 'sortie_exceptionnelle', 'perte', 'casse', 'correction_stock'] as $motif) {
            $this->actingAs($this->user)
                ->post(route('produits.ajuster-stock', $produit), [
                    'site_id' => $this->site()->id,
                    'date' => now()->toDateString(),
                    'diminuer' => 1,
                    'motif_type' => $motif,
                ])
                ->assertSessionHasNoErrors();
        }

        $this->actingAs($this->user)
            ->post(route('produits.ajuster-stock', $produit), [
                'site_id' => $this->site()->id,
                'date' => now()->toDateString(),
                'diminuer' => 1,
                'motif_type' => 'autre',
                'motif_detail' => 'Prêt à un partenaire',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(4, (int) $produit->fresh()->qte_stock);
        $this->assertSame(6, \DB::table('mouvements_stock')->where('type', 'sortie')->count());
    }

    public function test_avant_activation_l_ajustement_api_garde_tous_les_motifs(): void
    {
        Sanctum::actingAs($this->user, ['*']);
        $produit = $this->produit($this->categorie('Pièces', 'les_deux'), stock: 10);

        $this->postJson(route('api.backoffice.produits.ajuster-stock', $produit), ['diminuer' => 1, 'motif_type' => 'don'])
            ->assertOk();
        $this->postJson(route('api.backoffice.produits.ajuster-stock', $produit), ['diminuer' => 1, 'motif_type' => 'sortie_exceptionnelle'])
            ->assertOk();

        $this->assertSame(8, (int) $produit->fresh()->qte_stock);
    }

    public function test_avant_activation_les_ecrans_proposent_tous_les_motifs(): void
    {
        $produit = $this->produit($this->categorie('Pièces', 'vehicule'), stock: 10);

        $fiche = $this->actingAs($this->user)->get(route('produits.show', $produit))->assertOk()
            ->original->getData()['page']['props']['produit'];
        $this->assertFalse($fiche['diminution_inventaire_seulement']);

        $lignes = collect($this->actingAs($this->user)->get(route('produits.stock.index'))->assertOk()
            ->original->getData()['page']['props']['stocks']['data']);
        $this->assertFalse($lignes->firstWhere('produit_id', $produit->id)['diminution_inventaire_seulement']);
    }

    public function test_aucune_organisation_n_est_activee_par_defaut(): void
    {
        $this->assertNull($this->org->fresh()->sorties_stock_activees_le);
        $this->assertFalse(ActivationSortiesStockService::estActive($this->org->id));
    }

    public function test_l_activation_est_datee_attribuee_et_journalisee(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 18)->setTime(9, 30));
        $this->activerSorties();

        $org = $this->org->fresh();
        $this->assertSame('2026-12-18 09:30:00', $org->sorties_stock_activees_le->toDateTimeString());
        $this->assertSame($this->user->id, $org->sorties_stock_activees_par);
        $this->assertTrue(ActivationSortiesStockService::estActive($org->id));

        $journal = $this->journal($org);
        $this->assertSame('updated', $journal->event_code);
        $this->assertSame($this->org->id, $journal->organization_id);
        $this->assertSame($this->user->id, $journal->actor_id);
        $this->assertNull($journal->old_values['sorties_stock_activees_le']);
        $this->assertSame('2026-12-18 09:30:00', $journal->new_values['sorties_stock_activees_le']);
        $this->assertSame('activation_sorties_stock', $journal->meta['action']);

        $this->travelTo(now()->addDay());
        $this->activerSorties();
        $this->assertSame('2026-12-18 09:30:00', $this->org->fresh()->sorties_stock_activees_le->toDateTimeString());
        $this->assertSame(1, AuditLog::where('auditable_id', $this->org->id)->count());
    }

    public function test_l_activation_est_propre_a_chaque_organisation(): void
    {
        $autre = Organization::factory()->create();
        $etranger = $this->makeUserWithPermissions($autre, []);

        $this->expectException(\InvalidArgumentException::class);
        try {
            app(ActivationSortiesStockService::class)->activer($this->org, $etranger);
        } finally {
            $this->assertFalse(ActivationSortiesStockService::estActive($this->org->id));
        }
    }

    public function test_l_activation_d_une_autre_organisation_ne_change_rien_ici(): void
    {
        $autre = Organization::factory()->create();
        app(ActivationSortiesStockService::class)->activer($autre, $this->makeUserWithPermissions($autre, []));
        $produit = $this->produit($this->categorie('Pièces', 'vehicule'), stock: 3);

        $this->actingAs($this->user)
            ->post(route('produits.ajuster-stock', $produit), [
                'site_id' => $this->site()->id,
                'date' => now()->toDateString(),
                'diminuer' => 1,
                'motif_type' => 'don',
            ])
            ->assertSessionHasNoErrors();
    }

    // ── STK-003 : diminution par ajustement, circuit activé ───────────────────

    public function test_ajustement_web_refuse_un_motif_hors_inventaire_si_la_categorie_autorise_une_sortie(): void
    {
        $this->activerSorties();
        $produit = $this->produit($this->categorie('Pièces', 'vehicule'), stock: 10);

        foreach (['don', 'sortie_exceptionnelle'] as $motif) {
            $this->actingAs($this->user)
                ->post(route('produits.ajuster-stock', $produit), [
                    'site_id' => $this->site()->id,
                    'date' => now()->toDateString(),
                    'diminuer' => 1,
                    'motif_type' => $motif,
                ])
                ->assertSessionHasErrors('motif_type');
        }

        $this->assertSame(10, (int) $produit->fresh()->qte_stock);
    }

    public function test_ajustement_web_accepte_perte_casse_correction_et_les_augmentations(): void
    {
        $this->activerSorties();
        $produit = $this->produit($this->categorie('Pièces', 'interne'), stock: 10);

        foreach (['perte', 'casse', 'correction_stock'] as $motif) {
            $this->actingAs($this->user)
                ->post(route('produits.ajuster-stock', $produit), [
                    'site_id' => $this->site()->id,
                    'date' => now()->toDateString(),
                    'diminuer' => 1,
                    'motif_type' => $motif,
                ])
                ->assertSessionHasNoErrors();
        }

        $this->actingAs($this->user)
            ->post(route('produits.ajuster-stock', $produit), [
                'site_id' => $this->site()->id,
                'date' => now()->toDateString(),
                'augmenter' => 5,
                'motif_type' => 'autre',
                'motif_detail' => 'Retour fournisseur',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(12, (int) $produit->fresh()->qte_stock);
    }

    public function test_ajustement_sans_destination_autorisee_garde_tous_les_motifs(): void
    {
        $this->activerSorties();
        foreach ([null, $this->categorie('Divers'), $this->categorie('Réservée', 'aucune')] as $i => $categorie) {
            $produit = $this->produit($categorie, stock: 5, nom: "Produit {$i}");

            $this->actingAs($this->user)
                ->post(route('produits.ajuster-stock', $produit), [
                    'site_id' => $this->site()->id,
                    'date' => now()->toDateString(),
                    'diminuer' => 1,
                    'motif_type' => 'don',
                ])
                ->assertSessionHasNoErrors();

            $this->assertSame(4, (int) $produit->fresh()->qte_stock);
        }
    }

    public function test_ajustement_api_applique_la_meme_regle(): void
    {
        $this->activerSorties();
        Sanctum::actingAs($this->user, ['*']);
        $produit = $this->produit($this->categorie('Pièces', 'les_deux'), stock: 10);

        $this->postJson(route('api.backoffice.produits.ajuster-stock', $produit), ['diminuer' => 1, 'motif_type' => 'don'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('motif_type');

        $this->postJson(route('api.backoffice.produits.ajuster-stock', $produit), ['diminuer' => 1, 'motif_type' => 'perte'])
            ->assertOk();

        $this->assertSame(9, (int) $produit->fresh()->qte_stock);
    }

    public function test_la_regle_suit_la_categorie_au_moment_de_l_ajustement(): void
    {
        $this->activerSorties();
        $categorie = $this->categorie('Pièces');
        $produit = $this->produit($categorie, stock: 10);
        $categorie->update(['sorties_autorisees' => 'vehicule']);

        $this->actingAs($this->user)
            ->post(route('produits.ajuster-stock', $produit), [
                'site_id' => $this->site()->id,
                'date' => now()->toDateString(),
                'diminuer' => 1,
                'motif_type' => 'don',
            ])
            ->assertSessionHasErrors('motif_type');
    }

    public function test_les_ecrans_recoivent_l_indicateur_de_diminution_d_inventaire(): void
    {
        $this->activerSorties();
        $produit = $this->produit($this->categorie('Pièces', 'vehicule'), stock: 10);
        $libre = $this->produit(null, stock: 4, nom: 'Libre');

        $fiche = $this->actingAs($this->user)->get(route('produits.show', $produit))->assertOk()
            ->original->getData()['page']['props']['produit'];
        $this->assertTrue($fiche['diminution_inventaire_seulement']);

        $lignes = collect($this->actingAs($this->user)->get(route('produits.stock.index'))->assertOk()
            ->original->getData()['page']['props']['stocks']['data']);
        $this->assertTrue($lignes->firstWhere('produit_id', $produit->id)['diminution_inventaire_seulement']);
        $this->assertFalse($lignes->firstWhere('produit_id', $libre->id)['diminution_inventaire_seulement']);
    }
}
