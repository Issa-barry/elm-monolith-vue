<?php

namespace Tests\Feature\Depenses;

use App\Enums\StatutDepense;
use App\Enums\TypeLignePaiement;
use App\Enums\TypePeriodePaiement;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\Organization;
use App\Models\PaiementFiche;
use App\Models\PaiementPeriode;
use App\Models\Produit;
use App\Models\ProduitType;
use App\Models\Proprietaire;
use App\Models\Site;
use App\Models\SortieStock;
use App\Models\SortieStockLigne;
use App\Models\SortieStockRetour;
use App\Models\TypeVehicule;
use App\Models\User;
use App\Models\Vehicule;
use App\Services\ProduitService;
use App\Services\Stock\RetenuesSortiesStockService;
use App\Support\Depenses\ListeConsolideeDepenses;
use App\Support\Permissions\PermissionCatalog;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Imputations issues du stock dans la liste des dépenses (ADR 0083, lot 1, serveur) : origine
 * `saisies` par défaut et inchangée, lignes automatiques lues depuis les bons remis vers un
 * véhicule, en lecture seule et sans rien créer ; permission `sorties-stock.read` et périmètre exact
 * de la liste des bons ; net après retours ; propriétaire figé ; filtres propres à une famille ;
 * fusion par date de remise ; indicateurs jamais additionnés.
 */
class DepensesImputationsStockTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Site $kaloum;

    private Site $matoto;

    private Proprietaire $proprietaire;

    private Vehicule $vehicule;

    private DepenseType $typeVehicule;

    private DepenseType $typeInterne;

    private User $auteur;

    private bool $typesProduitsCrees = false;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-20 10:00:00');

        foreach ([...PermissionCatalog::crudPermissionNames(), ...array_keys(PermissionCatalog::STANDALONE)] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->org = Organization::factory()->create();
        $this->kaloum = $this->site('Kaloum');
        $this->matoto = $this->site('Matoto');
        $this->proprietaire = Proprietaire::factory()->create(['organization_id' => $this->org->id]);
        $type = TypeVehicule::create(['organization_id' => $this->org->id, 'nom' => 'Tricycle', 'is_active' => true]);
        $this->vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'type_vehicule_id' => $type->id,
            'proprietaire_id' => $this->proprietaire->id,
            'site_id' => $this->kaloum->id,
        ]);
        $this->typeVehicule = DepenseType::factory()->vehicule()->create(['organization_id' => $this->org->id]);
        $this->typeInterne = DepenseType::factory()->interne()->create(['organization_id' => $this->org->id]);
        $this->auteur = User::factory()->create(['organization_id' => $this->org->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Origine par défaut ────────────────────────────────────────────────────

    public function test_a_l_ouverture_la_liste_reste_celle_des_depenses_saisies(): void
    {
        $depense = $this->depense($this->kaloum, '2026-12-10');
        $this->sortie($this->kaloum, '2026-12-15');
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $sansOrigine = $this->props($financier, []);
        $saisies = $this->props($financier, ['origine' => 'saisies']);

        $this->assertSame(1, $sansOrigine['depenses']['total']);
        $this->assertSame($depense->id, $sansOrigine['depenses']['data'][0]['id']);
        $this->assertArrayNotHasKey('origine', $sansOrigine['depenses']['data'][0]);
        $this->assertArrayNotHasKey('origine', $sansOrigine['filters']);
        $this->assertSame('saisies', $sansOrigine['origine']);
        $this->assertTrue($sansOrigine['peut_voir_imputations_stock']);
        $this->assertNull($sansOrigine['stats_imputations_stock']);
        $this->assertSame($sansOrigine['depenses']['data'], $saisies['depenses']['data']);
        $this->assertSame($sansOrigine['stats'], $saisies['stats']);
    }

    public function test_une_origine_ou_un_statut_d_imputation_inconnus_sont_refuses(): void
    {
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $this->actingAs($financier)->get(route('depenses.index', ['origine' => 'achats']))
            ->assertRedirect()->assertSessionHasErrors('origine');
        $this->actingAs($financier)->get(route('depenses.index', ['origine' => 'stock', 'statut_imputation' => 'payee']))
            ->assertRedirect()->assertSessionHasErrors('statut_imputation');
    }

    public function test_un_statut_d_imputation_avec_les_depenses_saisies_seules_est_refuse(): void
    {
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        foreach ([[], ['origine' => 'saisies']] as $origine) {
            $this->actingAs($financier)->get(route('depenses.index', $origine + ['statut_imputation' => 'non_comptabilisee']))
                ->assertRedirect()->assertSessionHasErrors([
                    'statut_imputation' => "Le statut d'imputation ne concerne que les sorties de stock : choisissez l'origine Issues du stock ou Toutes.",
                ]);
        }

        foreach (['stock', 'toutes'] as $origine) {
            $this->actingAs($financier)->get(route('depenses.index', ['origine' => $origine, 'statut_imputation' => 'non_comptabilisee']))
                ->assertOk();
        }
    }

    // ── Lignes retenues et montants ───────────────────────────────────────────

    public function test_seules_les_sorties_remises_vers_un_vehicule_sont_listees(): void
    {
        $remise = $this->sortie($this->kaloum, '2026-12-15', 3000);
        $this->ligne($remise, 'Pneu 185', 3);
        $this->sortie($this->kaloum, '2026-12-15', 500, ['destination' => 'interne', 'vehicule_id' => null, 'imputation' => SortieStock::IMPUTATION_CHARGE_INTERNE]);
        $this->sortie($this->kaloum, '2026-12-15', 500, ['statut' => 'demandee', 'imputation' => null, 'montant' => null]);
        $this->sortie($this->kaloum, '2026-12-15', 500, ['statut' => 'validee', 'imputation' => null, 'montant' => null]);
        $this->sortie($this->kaloum, '2026-12-15', 500, ['statut' => 'annulee', 'imputation' => null, 'montant' => null]);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $props = $this->props($financier, ['origine' => 'stock']);

        $this->assertSame(1, $props['depenses']['total']);
        $ligne = $props['depenses']['data'][0];
        $this->assertSame('stock-'.$remise->id, $ligne['id']);
        $this->assertSame('stock', $ligne['origine']);
        $this->assertSame($remise->numero, $ligne['numero']);
        $this->assertSame('2026-12-15', $ligne['date_depense']);
        $this->assertNull($ligne['montant']);
        $this->assertEquals(3000.0, $ligne['valeur_remise']);
        $this->assertEquals(0.0, $ligne['valeur_retournee']);
        $this->assertEquals(3000.0, $ligne['net_imputable']);
        $this->assertSame(1, $ligne['nombre_produits']);
        $this->assertSame('Pneu 185', $ligne['materiel']);
        $this->assertSame(3, $ligne['quantite_remise']);
        $this->assertSame('Propriétaire figé', $ligne['proprietaire_nom']);
        $this->assertSame('RC-1234-A', $ligne['vehicule_immatriculation']);
        $this->assertSame('non_comptabilisee', $ligne['statut_imputation']);
        $this->assertSame('Non comptabilisée : retenue en attente du paramétrage comptable', $ligne['statut_imputation_label']);
        $this->assertSame('En attente du paramétrage comptable', $ligne['statut_comptable_label']);
        $this->assertFalse($ligne['can_valider']);
        $this->assertFalse($ligne['can_rejeter']);
    }

    public function test_un_bon_de_plusieurs_produits_donne_une_ligne_avec_le_nombre_de_produits(): void
    {
        $sortie = $this->sortie($this->kaloum, '2026-12-15', 9000);
        $this->ligne($sortie, 'Pneu 185', 2);
        $this->ligne($sortie, 'Chambre à air', 1);
        $this->ligne($sortie, 'Valve', 4);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $ligne = $this->props($financier, ['origine' => 'stock'])['depenses']['data'][0];

        $this->assertSame(3, $ligne['nombre_produits']);
        $this->assertSame('Pneu 185 et 2 autres', $ligne['materiel']);
        $this->assertNull($ligne['quantite_remise']);
        $this->assertNull($ligne['quantite_retournee']);
    }

    public function test_les_retours_reduisent_le_net_sans_effacer_la_valeur_remise(): void
    {
        $sortie = $this->sortie($this->kaloum, '2026-12-15', 360000);
        $ligne = $this->ligne($sortie, 'Pneu Michelin', 3, 120000);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $this->retour($sortie, $ligne, 1, 120000);
        $partiel = $this->props($financier, ['origine' => 'stock']);
        $this->assertEquals(120000.0, $partiel['depenses']['data'][0]['valeur_retournee']);
        $this->assertEquals(240000.0, $partiel['depenses']['data'][0]['net_imputable']);
        $this->assertSame('Retour partiel', $partiel['depenses']['data'][0]['etat_retour']);

        $this->retour($sortie, $ligne, 2, 240000);
        $integral = $this->props($financier, ['origine' => 'stock']);
        $donnees = $integral['depenses']['data'][0];
        $this->assertSame(1, $integral['depenses']['total']);
        $this->assertEquals(360000.0, $donnees['valeur_remise']);
        $this->assertEquals(360000.0, $donnees['valeur_retournee']);
        $this->assertEquals(0.0, $donnees['net_imputable']);
        $this->assertSame('Retour intégral', $donnees['etat_retour']);
        $this->assertSame('non_comptabilisee', $donnees['statut_imputation']);
        $this->assertEquals(app(RetenuesSortiesStockService::class)->montantRetenu($sortie->fresh('retours')), $donnees['net_imputable']);
        $this->assertEquals(['total' => 1, 'valeur_remise' => 360000, 'valeur_retournee' => 360000, 'net_imputable' => 0], $integral['stats_imputations_stock']);
    }

    public function test_le_net_en_sql_des_totaux_et_du_filtre_egale_le_montant_retenu(): void
    {
        $sorties = [
            $this->sortie($this->kaloum, '2026-12-11', 3000),
            $this->sortie($this->kaloum, '2026-12-12', 1500.5),
            $this->sortie($this->kaloum, '2026-12-13', 800),
        ];
        $this->retour($sorties[0], $this->ligne($sorties[0], 'Pneu', 3, 1000), 1, 1000);
        $this->retour($sorties[2], $this->ligne($sorties[2], 'Valve', 1, 800), 1, 800);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $service = app(RetenuesSortiesStockService::class);
        $attendu = collect($sorties)->sum(fn (SortieStock $s) => $service->montantRetenu($s->fresh('retours')));
        $props = $this->props($financier, ['origine' => 'stock']);

        $this->assertEquals(round($attendu, 2), $props['stats_imputations_stock']['net_imputable']);
        $this->assertEquals(2000.0 + 1500.5, $props['stats_imputations_stock']['net_imputable']);
        $this->assertSame([$sorties[0]->numero], array_column($this->props($financier, ['origine' => 'stock', 'montant' => '2000'])['depenses']['data'], 'numero'));
        $this->assertSame([$sorties[2]->numero], array_column($this->props($financier, ['origine' => 'stock', 'montant' => '0'])['depenses']['data'], 'numero'));
    }

    public function test_la_ligne_garde_le_proprietaire_fige_a_la_remise(): void
    {
        $sortie = $this->sortie($this->kaloum, '2026-12-15');
        $nouveau = Proprietaire::factory()->create(['organization_id' => $this->org->id]);
        $this->vehicule->update(['proprietaire_id' => $nouveau->id]);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $ligne = $this->props($financier, ['origine' => 'stock'])['depenses']['data'][0];

        $this->assertSame($this->proprietaire->id, $ligne['proprietaire_id']);
        $this->assertSame('Propriétaire figé', $ligne['beneficiaire_label']);
        $this->assertSame(1, $this->props($financier, ['origine' => 'stock', 'proprietaire_id' => $this->proprietaire->id])['depenses']['total']);
        $this->assertSame(0, $this->props($financier, ['origine' => 'stock', 'proprietaire_id' => $nouveau->id])['depenses']['total']);
        $this->assertSame($sortie->numero, $ligne['numero']);
    }

    // ── Droits et périmètre ───────────────────────────────────────────────────

    public function test_sans_la_permission_des_bons_aucune_ligne_automatique_meme_pour_ses_propres_bons(): void
    {
        $depense = $this->depense($this->kaloum, '2026-12-10');
        $comptable = $this->utilisateur('comptable', [$this->kaloum]);
        $demandeur = $this->utilisateur('demandeur', [$this->kaloum], ['sorties-stock.create']);
        $this->sortie($this->kaloum, '2026-12-15', 3000, ['created_by' => $demandeur->id]);

        foreach ([$comptable, $demandeur] as $user) {
            $stock = $this->props($user, ['origine' => 'stock']);
            $this->assertSame(0, $stock['depenses']['total']);
            $this->assertSame([], $stock['depenses']['data']);
            $this->assertFalse($stock['peut_voir_imputations_stock']);
            $this->assertSame(0, $stock['stats_imputations_stock']['total']);

            $toutes = $this->props($user, ['origine' => 'toutes']);
            $this->assertSame([$depense->id], array_column($toutes['depenses']['data'], 'id'));
        }
    }

    public function test_les_lignes_automatiques_suivent_exactement_le_perimetre_de_la_liste_des_bons(): void
    {
        $magasinier = $this->utilisateur('magasinier', [$this->kaloum], ['sorties-stock.read']);
        $admin = User::factory()->create(['organization_id' => $this->org->id]);
        $chezLui = $this->sortie($this->kaloum, '2026-12-15');
        $ailleurs = $this->sortie($this->matoto, '2026-12-14');
        $demandeAilleurs = $this->sortie($this->matoto, '2026-12-13', 3000, ['created_by' => $magasinier->id]);
        $valideeAilleurs = $this->sortie($this->matoto, '2026-12-12', 3000, ['created_by' => $admin->id, 'validee_par' => $magasinier->id]);

        $depenses = array_column($this->props($magasinier, ['origine' => 'stock'])['depenses']['data'], 'numero');
        $bons = $this->numerosListeDesBons($magasinier, ['statut' => 'remise']);

        sort($depenses);
        sort($bons);
        $this->assertSame($bons, $depenses);
        $this->assertEqualsCanonicalizing([$chezLui->numero, $demandeAilleurs->numero, $valideeAilleurs->numero], $depenses);
        $this->assertNotContains($ailleurs->numero, $depenses);

        // Le filtre Agence ne fait que restreindre, comme dans la liste des bons.
        $matoto = array_column($this->props($magasinier, ['origine' => 'stock', 'site_ids' => [$this->matoto->id]])['depenses']['data'], 'numero');
        $this->assertEqualsCanonicalizing($this->numerosListeDesBons($magasinier, ['statut' => 'remise', 'site_ids' => [$this->matoto->id]]), $matoto);
        $this->assertEqualsCanonicalizing([$demandeAilleurs->numero, $valideeAilleurs->numero], $matoto);
    }

    public function test_aucune_sortie_d_une_autre_organisation(): void
    {
        $this->sortie($this->kaloum, '2026-12-15');
        $autreOrg = Organization::factory()->create();
        $autreSite = Site::create(['organization_id' => $autreOrg->id, 'nom' => 'Ailleurs', 'type' => 'depot', 'localisation' => 'Conakry']);
        $role = Role::firstOrCreate(['name' => 'financier_externe', 'guard_name' => 'web']);
        $role->givePermissionTo(['depenses.read', 'sorties-stock.read', 'depenses.lecture_toutes_agences']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $externe = User::factory()->create(['organization_id' => $autreOrg->id]);
        $externe->assignRole($role);
        $externe->sites()->attach($autreSite->id, ['role' => 'employe', 'is_default' => true]);

        $this->assertSame(0, $this->props($externe, ['origine' => 'stock'])['depenses']['total']);
    }

    // ── Filtres ───────────────────────────────────────────────────────────────

    public function test_un_filtre_propre_a_une_famille_exclut_l_autre(): void
    {
        $validee = $this->depense($this->kaloum, '2026-12-10', StatutDepense::VALIDE);
        $soumise = $this->depense($this->kaloum, '2026-12-09', StatutDepense::SOUMIS);
        $interne = $this->depense($this->kaloum, '2026-12-08', StatutDepense::VALIDE, $this->typeInterne);
        $sortie = $this->sortie($this->kaloum, '2026-12-15');
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);
        $cles = fn (array $filtres) => array_column($this->props($financier, ['origine' => 'toutes', ...$filtres])['depenses']['data'], 'cle');

        $this->assertSame(['stock-'.$sortie->id, 'depense-'.$validee->id, 'depense-'.$soumise->id, 'depense-'.$interne->id], $cles([]));
        $this->assertSame(['depense-'.$validee->id, 'depense-'.$soumise->id], $cles(['type' => [$this->typeVehicule->id]]));
        $this->assertSame(['depense-'.$soumise->id], $cles(['statut' => [StatutDepense::SOUMIS->value]]));
        $this->assertSame(['stock-'.$sortie->id, 'depense-'.$validee->id, 'depense-'.$interne->id], $cles(['statut' => [StatutDepense::VALIDE->value]]));
        $this->assertSame(['depense-'.$interne->id], $cles(['categorie' => ['interne']]));
        $this->assertSame(['stock-'.$sortie->id, 'depense-'.$validee->id, 'depense-'.$soumise->id], $cles(['categorie' => ['vehicule']]));
        $this->assertSame(['stock-'.$sortie->id], $cles(['statut_imputation' => 'non_comptabilisee']));
    }

    public function test_le_statut_d_imputation_est_celui_du_bon_et_se_filtre(): void
    {
        $nonComptabilisee = $this->sortie($this->kaloum, '2026-12-15');
        $enAttente = $this->sortie($this->kaloum, '2026-12-14', 3000, ['comptabilisee_at' => now()]);
        $retenue = $this->sortie($this->kaloum, '2026-12-13', 3000, ['comptabilisee_at' => now()]);
        $this->retenirSurUneFiche($retenue, 'FICHE-PRO-001');
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $service = app(RetenuesSortiesStockService::class);
        $lignes = collect($this->props($financier, ['origine' => 'stock'])['depenses']['data'])->keyBy('sortie_stock_id');
        foreach ([$nonComptabilisee, $enAttente, $retenue] as $sortie) {
            $this->assertSame($service->statut($sortie->fresh())['statut'], $lignes[$sortie->id]['statut_imputation']);
            $this->assertSame($service->libelle($sortie->fresh()), $lignes[$sortie->id]['statut_imputation_label']);
        }
        $this->assertSame('Retenue sur la fiche FICHE-PRO-001', $lignes[$retenue->id]['statut_imputation_label']);
        $this->assertSame('Comptabilisée', $lignes[$retenue->id]['statut_comptable_label']);

        foreach (['non_comptabilisee' => $nonComptabilisee, 'en_attente' => $enAttente, 'retenue' => $retenue] as $statut => $sortie) {
            $this->assertSame([$sortie->numero], array_column($this->props($financier, ['origine' => 'stock', 'statut_imputation' => $statut])['depenses']['data'], 'numero'), $statut);
        }
    }

    public function test_la_periode_porte_sur_la_date_de_remise(): void
    {
        $sortie = $this->sortie($this->kaloum, '2026-12-03', 3000, ['date_intervention' => '2026-11-28']);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $this->assertSame([$sortie->numero], array_column($this->props($financier, ['origine' => 'stock', 'periode' => 'ce_mois'])['depenses']['data'], 'numero'));
        $this->assertSame(0, $this->props($financier, ['origine' => 'stock', 'periode' => 'mois_precedent'])['depenses']['total']);
        $this->assertSame('2026-11-28', $this->props($financier, ['origine' => 'stock'])['depenses']['data'][0]['date_intervention']);
    }

    public function test_la_recherche_retrouve_un_bon_par_son_numero_ou_son_produit(): void
    {
        $pneu = $this->sortie($this->kaloum, '2026-12-15');
        $this->ligne($pneu, 'Pneu Michelin', 1);
        $valve = $this->sortie($this->kaloum, '2026-12-14');
        $this->ligne($valve, 'Valve', 1);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $this->assertSame([$pneu->numero], array_column($this->props($financier, ['origine' => 'stock', 'search' => 'Michelin'])['depenses']['data'], 'numero'));
        $this->assertSame([$valve->numero], array_column($this->props($financier, ['origine' => 'stock', 'search' => $valve->numero])['depenses']['data'], 'numero'));
    }

    // ── Vue « Toutes » ────────────────────────────────────────────────────────

    public function test_toutes_fusionne_par_date_sans_doublon_ni_oubli_d_une_page_a_l_autre(): void
    {
        $attendu = [];
        for ($jour = 1; $jour <= 25; $jour++) {
            $date = sprintf('2026-11-%02d', $jour);
            $attendu[] = ['date' => $date, 'cle' => 'depense-'.$this->depense($this->kaloum, $date)->id, 'rang' => 0];
        }
        for ($jour = 1; $jour <= 10; $jour++) {
            $date = sprintf('2026-11-%02d', $jour * 2);
            $attendu[] = ['date' => $date, 'cle' => 'stock-'.$this->sortie($this->kaloum, $date)->id, 'rang' => 1];
        }
        usort($attendu, fn (array $a, array $b) => [$b['date'], $a['rang']] <=> [$a['date'], $b['rang']]);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $page1 = $this->props($financier, ['origine' => 'toutes']);
        $page2 = $this->props($financier, ['origine' => 'toutes', 'page' => 2]);

        $this->assertSame(35, $page1['depenses']['total']);
        $this->assertCount(30, $page1['depenses']['data']);
        $this->assertCount(5, $page2['depenses']['data']);
        $this->assertSame(array_column($attendu, 'cle'), [...array_column($page1['depenses']['data'], 'cle'), ...array_column($page2['depenses']['data'], 'cle')]);
    }

    public function test_les_indicateurs_des_deux_familles_ne_sont_jamais_additionnes(): void
    {
        $this->depense($this->kaloum, '2026-12-10', StatutDepense::VALIDE, null, 152000);
        $this->depense($this->kaloum, '2026-12-09', StatutDepense::SOUMIS, null, 48000);
        $this->sortie($this->kaloum, '2026-12-15', 360000);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $saisies = $this->props($financier, []);
        $toutes = $this->props($financier, ['origine' => 'toutes']);
        $stock = $this->props($financier, ['origine' => 'stock']);

        $this->assertEquals(['total' => 2, 'montant_total' => 200000, 'en_attente' => 1, 'validees' => 1], $saisies['stats']);
        $this->assertSame($saisies['stats'], $toutes['stats']);
        $this->assertEquals(['total' => 1, 'valeur_remise' => 360000, 'valeur_retournee' => 0, 'net_imputable' => 360000], $toutes['stats_imputations_stock']);
        $this->assertSame(3, $toutes['depenses']['total']);
        $this->assertEquals(['total' => 0, 'montant_total' => 0, 'en_attente' => 0, 'validees' => 0], $stock['stats']);
        $this->assertSame($toutes['stats_imputations_stock'], $stock['stats_imputations_stock']);
    }

    public function test_hors_origine_saisies_une_depense_porte_son_origine_et_son_net_imputable(): void
    {
        $vehicule = $this->depense($this->kaloum, '2026-12-10', StatutDepense::VALIDE, null, 152000);
        $interne = $this->depense($this->kaloum, '2026-12-09', StatutDepense::VALIDE, $this->typeInterne, 20000);
        $brouillon = $this->depense($this->kaloum, '2026-12-08', StatutDepense::BROUILLON, null, 10000);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $lignes = collect($this->props($financier, ['origine' => 'toutes'])['depenses']['data'])->keyBy('id');

        $this->assertSame('saisie', $lignes[$vehicule->id]['origine']);
        $this->assertSame('depense-'.$vehicule->id, $lignes[$vehicule->id]['cle']);
        $this->assertEquals(152000.0, $lignes[$vehicule->id]['montant']);
        $this->assertEquals(152000.0, $lignes[$vehicule->id]['net_imputable']);
        $this->assertNull($lignes[$vehicule->id]['valeur_remise']);
        $this->assertNull($lignes[$interne->id]['net_imputable']);
        $this->assertNull($lignes[$brouillon->id]['net_imputable']);
    }

    public function test_afficher_les_imputations_ne_cree_ni_ne_modifie_aucune_ligne(): void
    {
        $sortie = $this->sortie($this->kaloum, '2026-12-15');
        $this->retour($sortie, $this->ligne($sortie, 'Pneu', 3, 1000), 1, 1000);
        $this->depense($this->kaloum, '2026-12-10', StatutDepense::VALIDE);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);
        $tables = ['depenses', 'depense_imputations', 'compta_ecritures', 'mouvements_stock', 'paiement_fiche_lignes', 'sorties_stock', 'sortie_stock_retours'];
        $avant = collect($tables)->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count()])->all();
        $sortieAvant = $sortie->fresh()->getAttributes();

        foreach (['stock', 'toutes'] as $origine) {
            $this->props($financier, ['origine' => $origine]);
            $this->props($financier, ['origine' => $origine, 'statut_imputation' => 'non_comptabilisee']);
        }

        $this->assertSame($avant, collect($tables)->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count()])->all());
        $this->assertSame($sortieAvant, $sortie->fresh()->getAttributes());
    }

    public function test_la_fusion_conserve_l_ordre_de_chaque_famille(): void
    {
        $fusion = ListeConsolideeDepenses::fusionner(
            [['origine' => 'saisie', 'id' => 'a', 'date' => '2026-12-10'], ['origine' => 'saisie', 'id' => 'b', 'date' => '2026-12-10'], ['origine' => 'saisie', 'id' => 'c', 'date' => '2026-12-01']],
            [['origine' => 'stock', 'id' => 'x', 'date' => '2026-12-12'], ['origine' => 'stock', 'id' => 'y', 'date' => '2026-12-10']],
        );

        $this->assertSame(['x', 'a', 'b', 'y', 'c'], array_column($fusion, 'id'));
    }

    // ── Export CSV et impression (lot 3) ──────────────────────────────────────

    public function test_l_export_des_depenses_saisies_reste_identique_et_sans_ligne_du_stock(): void
    {
        $depense = $this->depense($this->kaloum, '2026-12-10', StatutDepense::VALIDE, null, 152000);
        $this->sortie($this->kaloum, '2026-12-15');
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        foreach ([[], ['origine' => 'saisies']] as $parametres) {
            $csv = $this->csv($financier, $parametres);

            $this->assertSame([
                'Référence', 'Date', 'Type', 'Catégorie', 'Concerné', 'Téléphone concerné',
                'Véhicule', 'Montant (GNF)', 'Dépenses (GNF)', 'Statut', 'Site',
                'Saisi par', 'Validé par', 'Commentaire',
            ], $csv[0]);
            $this->assertCount(2, $csv);
            $this->assertSame($depense->id, $csv[1][0]);
            $this->assertSame('152 000', $csv[1][7]);
            $this->assertSame('0', $csv[1][8]);
        }
    }

    public function test_l_export_du_stock_laisse_le_montant_vide_et_porte_les_valeurs_du_bon(): void
    {
        $sortie = $this->sortie($this->kaloum, '2026-12-15', 360000, ['date_intervention' => '2026-12-14']);
        $ligne = $this->ligne($sortie, 'Pneu Michelin', 3, 120000);
        $this->retour($sortie, $ligne, 1, 120000);
        $this->depense($this->kaloum, '2026-12-16');
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $csv = $this->csv($financier, ['origine' => 'stock']);

        $this->assertSame([
            'Référence', 'Date', 'Type', 'Catégorie', 'Concerné', 'Téléphone concerné',
            'Véhicule', 'Montant (GNF)', 'Dépenses (GNF)', 'Statut', 'Site',
            'Saisi par', 'Validé par', 'Commentaire',
            'Origine', 'Valeur remise (GNF)', 'Valeur retournée (GNF)', 'Net imputable (GNF)',
            "Statut d'imputation", 'Statut comptable', "Date d'intervention", 'Document source',
            'Nombre de produits',
        ], $csv[0]);
        $this->assertCount(2, $csv, 'Aucune dépense saisie avec l’origine « Issues du stock ».');
        $ligneCsv = array_combine($csv[0], $csv[1]);
        $this->assertSame($sortie->numero, $ligneCsv['Référence']);
        $this->assertSame('2026-12-15', $ligneCsv['Date']);
        $this->assertSame('Sortie de stock', $ligneCsv['Type']);
        $this->assertSame('Véhicule', $ligneCsv['Catégorie']);
        $this->assertSame('Propriétaire figé', $ligneCsv['Concerné']);
        $this->assertSame('RC-1234-A', $ligneCsv['Véhicule']);
        $this->assertSame('', $ligneCsv['Montant (GNF)']);
        $this->assertSame('', $ligneCsv['Dépenses (GNF)']);
        $this->assertSame('Sortie de stock', $ligneCsv['Origine']);
        $this->assertSame('360 000', $ligneCsv['Valeur remise (GNF)']);
        $this->assertSame('120 000', $ligneCsv['Valeur retournée (GNF)']);
        $this->assertSame('240 000', $ligneCsv['Net imputable (GNF)']);
        $this->assertSame('Non comptabilisée : retenue en attente du paramétrage comptable', $ligneCsv["Statut d'imputation"]);
        $this->assertSame('En attente du paramétrage comptable', $ligneCsv['Statut comptable']);
        $this->assertSame('2026-12-14', $ligneCsv["Date d'intervention"]);
        $this->assertSame($sortie->numero, $ligneCsv['Document source']);
        $this->assertSame('1', $ligneCsv['Nombre de produits']);
    }

    public function test_l_export_toutes_suit_l_ordre_de_la_liste_sans_additionner_les_familles(): void
    {
        $vehicule = $this->depense($this->kaloum, '2026-12-16', StatutDepense::VALIDE, null, 152000);
        $interne = $this->depense($this->kaloum, '2026-12-10', StatutDepense::VALIDE, $this->typeInterne, 40000);
        $sortie = $this->sortie($this->kaloum, '2026-12-12', 3000);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $csv = $this->csv($financier, ['origine' => 'toutes']);
        $lignes = array_map(fn (array $l) => array_combine($csv[0], $l), array_slice($csv, 1));
        $liste = $this->props($financier, ['origine' => 'toutes'])['depenses']['data'];

        $this->assertSame([$vehicule->id, $sortie->numero, $interne->id], array_column($lignes, 'Référence'));
        $this->assertSame(array_map(fn (array $l) => $l['numero'] ?? $l['id'], $liste), array_column($lignes, 'Référence'));
        $this->assertSame(['Saisie', 'Sortie de stock', 'Saisie'], array_column($lignes, 'Origine'));
        // La colonne Montant ne porte que les dépenses saisies : sa somme n'inclut jamais le stock.
        $this->assertSame(['152 000', '', '40 000'], array_column($lignes, 'Montant (GNF)'));
        $this->assertSame(['152 000', '3 000', ''], array_column($lignes, 'Net imputable (GNF)'));
        $this->assertSame(['', '3 000', ''], array_column($lignes, 'Valeur remise (GNF)'));
        $this->assertSame(['', $sortie->numero, ''], array_column($lignes, 'Document source'));
    }

    public function test_l_export_suit_les_droits_le_perimetre_et_le_statut_d_imputation(): void
    {
        $depense = $this->depense($this->kaloum, '2026-12-10');
        $magasinier = $this->utilisateur('magasinier', [$this->kaloum], ['sorties-stock.read']);
        $comptable = $this->utilisateur('comptable', [$this->kaloum]);
        $chezLui = $this->sortie($this->kaloum, '2026-12-15');
        $ailleurs = $this->sortie($this->matoto, '2026-12-14');
        $comptabilisee = $this->sortie($this->kaloum, '2026-12-13', 3000, ['comptabilisee_at' => '2026-12-13 10:00:00']);

        $references = fn (User $user, array $parametres) => array_column(array_slice($this->csv($user, $parametres), 1), 0);

        $this->assertEqualsCanonicalizing(
            array_column($this->props($magasinier, ['origine' => 'stock'])['depenses']['data'], 'numero'),
            $references($magasinier, ['origine' => 'stock']),
        );
        $this->assertEqualsCanonicalizing([$chezLui->numero, $comptabilisee->numero], $references($magasinier, ['origine' => 'stock']));
        $this->assertNotContains($ailleurs->numero, $references($magasinier, ['origine' => 'toutes']));
        $this->assertSame([$comptabilisee->numero], $references($magasinier, ['origine' => 'toutes', 'statut_imputation' => 'en_attente']));

        // Sans la permission des bons : aucune ligne du stock, même dans le fichier (DEPIMP-021).
        $this->assertSame([], $references($comptable, ['origine' => 'stock']));
        $this->assertSame([$depense->id], $references($comptable, ['origine' => 'toutes']));
    }

    public function test_l_export_et_l_impression_refusent_une_origine_ou_un_statut_invalides(): void
    {
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        foreach (['depenses.export.excel', 'depenses.imprimer'] as $route) {
            $this->actingAs($financier)->get(route($route, ['origine' => 'achats']))
                ->assertRedirect()->assertSessionHasErrors('origine');
            $this->actingAs($financier)->get(route($route, ['statut_imputation' => 'en_attente']))
                ->assertRedirect()->assertSessionHasErrors('statut_imputation');
            $this->actingAs($financier)->get(route($route, ['origine' => 'saisies', 'statut_imputation' => 'en_attente']))
                ->assertRedirect()->assertSessionHasErrors('statut_imputation');
        }
    }

    public function test_l_impression_des_depenses_saisies_reste_identique(): void
    {
        $this->depense($this->kaloum, '2026-12-10', StatutDepense::VALIDE, null, 152000);
        $this->sortie($this->kaloum, '2026-12-15');
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);

        $sansOrigine = $this->actingAs($financier)->get(route('depenses.imprimer'))->assertOk();
        $saisies = $this->actingAs($financier)->get(route('depenses.imprimer', ['origine' => 'saisies']))->assertOk();

        $sansOrigine->assertSee('Liste des dépenses — Kaloum')->assertSee('152 000 GNF')
            ->assertDontSee('Imputations issues du stock')->assertDontSee('Dépenses saisies');
        $this->assertFalse($sansOrigine->viewData('consolidee'));
        $this->assertEquals($sansOrigine->viewData('sites'), $saisies->viewData('sites'));
    }

    public function test_l_impression_toutes_separe_les_deux_parties_et_leurs_totaux(): void
    {
        $this->depense($this->kaloum, '2026-12-10', StatutDepense::VALIDE, null, 152000);
        $kaloum = $this->sortie($this->kaloum, '2026-12-15', 360000);
        $this->retour($kaloum, $this->ligne($kaloum, 'Pneu', 3, 120000), 1, 120000);
        $matoto = $this->sortie($this->matoto, '2026-12-14', 50000);
        $financier = $this->utilisateur('financier', [$this->kaloum, $this->matoto], ['sorties-stock.read']);

        $reponse = $this->actingAs($financier)->get(route('depenses.imprimer', ['origine' => 'toutes']))->assertOk();

        $reponse->assertSeeInOrder(['Dépenses saisies — Kaloum', '152 000 GNF', 'Imputations issues du stock — Kaloum', $kaloum->numero, 'Imputations issues du stock — Matoto', $matoto->numero]);
        $reponse->assertDontSee('Liste des dépenses —');
        // Totaux propres à chaque partie : aucun total général commun.
        $this->assertEquals(152000, $reponse->viewData('sites')->sum('total'));
        $stock = $reponse->viewData('sites_stock')->keyBy('site_nom');
        $this->assertEquals([360000, 120000, 240000], [$stock['Kaloum']['valeur_remise'], $stock['Kaloum']['valeur_retournee'], $stock['Kaloum']['net_imputable']]);
        $this->assertEquals(50000, $stock['Matoto']['net_imputable']);
        $reponse->assertSee('TOTAUX DES SORTIES DE STOCK')->assertSee('240 000 GNF');
    }

    public function test_l_impression_du_stock_n_a_que_la_partie_du_stock_et_suit_les_droits(): void
    {
        $this->depense($this->kaloum, '2026-12-10', StatutDepense::VALIDE, null, 152000);
        $sortie = $this->sortie($this->kaloum, '2026-12-15');
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);
        $comptable = $this->utilisateur('comptable', [$this->kaloum]);

        $this->actingAs($financier)->get(route('depenses.imprimer', ['origine' => 'stock']))->assertOk()
            ->assertSee('Imputations issues du stock — Kaloum')->assertSee($sortie->numero)
            ->assertDontSee('Dépenses saisies')->assertDontSee('152 000');

        $this->actingAs($comptable)->get(route('depenses.imprimer', ['origine' => 'stock']))->assertOk()
            ->assertDontSee($sortie->numero)->assertSee('Aucune sortie de stock imputée pour ces critères.');
    }

    public function test_exporter_ou_imprimer_ne_cree_ni_ne_modifie_aucune_ligne(): void
    {
        $sortie = $this->sortie($this->kaloum, '2026-12-15');
        $this->retour($sortie, $this->ligne($sortie, 'Pneu', 3, 1000), 1, 1000);
        $this->depense($this->kaloum, '2026-12-10', StatutDepense::VALIDE);
        $financier = $this->utilisateur('financier', [$this->kaloum], ['sorties-stock.read']);
        $tables = ['depenses', 'depense_imputations', 'compta_ecritures', 'mouvements_stock', 'paiement_fiche_lignes', 'sorties_stock', 'sortie_stock_retours'];
        $avant = collect($tables)->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count()])->all();
        $sortieAvant = $sortie->fresh()->getAttributes();

        foreach (['stock', 'toutes'] as $origine) {
            $this->csv($financier, ['origine' => $origine]);
            $this->actingAs($financier)->get(route('depenses.imprimer', ['origine' => $origine]))->assertOk();
        }

        $this->assertSame($avant, collect($tables)->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count()])->all());
        $this->assertSame($sortieAvant, $sortie->fresh()->getAttributes());
    }

    // ── Aides ─────────────────────────────────────────────────────────────────

    /**
     * Lignes du fichier CSV exporté, en-tête compris.
     *
     * @param  array<string, mixed>  $parametres
     * @return list<list<string>>
     */
    private function csv(User $user, array $parametres): array
    {
        $contenu = $this->actingAs($user)->get(route('depenses.export.excel', $parametres))->assertOk()->streamedContent();
        $contenu = preg_replace('/^\xEF\xBB\xBF/', '', $contenu);
        $lignes = array_values(array_filter(preg_split('/\r\n|\n/', $contenu), fn (string $l) => $l !== ''));

        return array_map(fn (string $l) => str_getcsv($l, ';'), $lignes);
    }

    /**
     * @param  array<string, mixed>  $parametres
     * @return array<string, mixed>
     */
    private function props(User $user, array $parametres): array
    {
        $reponse = $this->actingAs($user)->get(route('depenses.index', $parametres))->assertOk();
        $reponse->assertInertia(fn (Assert $page) => $page->component('Depenses/Index'));

        return json_decode(json_encode($reponse->viewData('page')['props']), true);
    }

    /**
     * @param  array<string, mixed>  $parametres
     * @return list<string>
     */
    private function numerosListeDesBons(User $user, array $parametres): array
    {
        return collect($this->actingAs($user)->get(route('stock.sorties.index', $parametres))->assertOk()
            ->viewData('page')['props']['sorties']['data'])->pluck('numero')->all();
    }

    /** @param  list<string>  $permissionsEnPlus */
    private function utilisateur(string $role, array $sites, array $permissionsEnPlus = []): User
    {
        $roleModel = Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $roleModel->givePermissionTo(['depenses.read', ...$permissionsEnPlus]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $user->assignRole($roleModel);
        foreach ($sites as $i => $site) {
            $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => $i === 0]);
        }

        return $user;
    }

    private function site(string $nom): Site
    {
        return Site::create(['organization_id' => $this->org->id, 'nom' => $nom, 'type' => 'depot', 'localisation' => 'Conakry']);
    }

    private function depense(Site $site, string $date, StatutDepense $statut = StatutDepense::VALIDE, ?DepenseType $type = null, float $montant = 10000): Depense
    {
        $type ??= $this->typeVehicule;

        return Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->auteur->id,
            'depense_type_id' => $type->id,
            'beneficiaire_type' => $type->is($this->typeVehicule) ? 'vehicule' : null,
            'beneficiaire_id' => $type->is($this->typeVehicule) ? $this->vehicule->id : null,
            'site_id' => $site->id,
            'montant' => $montant,
            'date_depense' => $date,
            'statut' => $statut->value,
        ]);
    }

    /** @param  array<string, mixed>  $surcharges */
    private function sortie(Site $site, string $dateRemise, ?float $montant = 3000, array $surcharges = []): SortieStock
    {
        $this->sequence++;

        return SortieStock::create(array_merge([
            'organization_id' => $this->org->id,
            'numero' => sprintf('BS-201226-%03d', $this->sequence),
            'site_id' => $site->id,
            'site_nom' => $site->nom,
            'destination' => 'vehicule',
            'vehicule_id' => $this->vehicule->id,
            'motif' => 'crevaison_dommage',
            'date_intervention' => $dateRemise,
            'date_remise' => $dateRemise,
            'remise_at' => $dateRemise.' 09:00:00',
            'statut' => 'remise',
            'created_by' => $this->auteur->id,
            'vehicule_immatriculation' => 'RC-1234-A',
            'proprietaire_id' => $this->proprietaire->id,
            'proprietaire_nom' => 'Propriétaire figé',
            'imputation' => SortieStock::IMPUTATION_RETENUE_PROPRIETAIRE,
            'montant' => $montant,
        ], $surcharges));
    }

    private function ligne(SortieStock $sortie, string $libelle, int $quantite, float $valeurUnitaire = 1000): SortieStockLigne
    {
        return SortieStockLigne::create([
            'organization_id' => $this->org->id,
            'sortie_stock_id' => $sortie->id,
            'produit_variante_id' => $this->variante($libelle),
            'quantite' => $quantite,
            'qte_retournee' => 0,
            'libelle_snapshot' => $libelle,
            'valeur_unitaire' => $valeurUnitaire,
            'montant' => $quantite * $valeurUnitaire,
        ]);
    }

    private function retour(SortieStock $sortie, SortieStockLigne $ligne, int $quantite, float $montant): SortieStockRetour
    {
        $ligne->update(['qte_retournee' => $ligne->qte_retournee + $quantite]);

        return SortieStockRetour::create([
            'organization_id' => $this->org->id,
            'sortie_stock_id' => $sortie->id,
            'sortie_stock_ligne_id' => $ligne->id,
            'quantite' => $quantite,
            'date' => '2026-12-16',
            'motif' => 'Pièce non montée',
            'valeur_unitaire' => $montant / $quantite,
            'montant' => $montant,
        ]);
    }

    private function retenirSurUneFiche(SortieStock $sortie, string $reference): void
    {
        $periode = PaiementPeriode::create([
            'organization_id' => $this->org->id,
            'reference' => 'PAY-20261201-PRO',
            'type' => TypePeriodePaiement::PROPRIETAIRE->value,
            'date_debut' => '2026-12-01',
            'date_fin' => '2026-12-15',
            'statut' => 'brouillon',
        ]);
        $fiche = PaiementFiche::create([
            'organization_id' => $this->org->id, 'periode_id' => $periode->id, 'reference' => $reference,
            'beneficiaire_type' => 'proprietaire', 'beneficiaire_id' => $this->proprietaire->id,
            'beneficiaire_nom' => 'Propriétaire figé', 'montant_brut' => 0, 'total_deductions' => 3000, 'montant_net' => 0,
            'montant_paye' => 0, 'statut' => 'a_payer',
        ]);
        $fiche->lignes()->create([
            'source_type' => SortieStock::class, 'source_id' => $sortie->id,
            'type_ligne' => TypeLignePaiement::SORTIE_STOCK->value, 'libelle' => 'Sortie', 'montant' => -3000, 'ordre' => 1,
        ]);
    }

    /** Un produit par ligne : un bon ne porte jamais deux lignes de la même variante. */
    private function variante(string $nom): string
    {
        if (! $this->typesProduitsCrees) {
            ProduitTypeDefaultSeeder::seedPourOrganisation($this->org->id);
            $this->typesProduitsCrees = true;
        }
        /** @var Produit $produit */
        $produit = app(ProduitService::class)->creer([
            'organization_id' => $this->org->id,
            'nom' => $nom.' '.(++$this->sequence),
            'produit_type_id' => ProduitType::where('organization_id', $this->org->id)->where('code', 'materiel')->value('id'),
            'statut' => 'actif',
            'prix_achat' => 500,
        ]);

        return $produit->variantePrincipale()->first()->id;
    }
}
