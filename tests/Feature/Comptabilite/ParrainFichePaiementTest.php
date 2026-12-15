<?php

namespace Tests\Feature\Comptabilite;

use App\Enums\CategorieDepense;
use App\Enums\CommissionGenerationStatut;
use App\Enums\CommissionMode;
use App\Enums\CommissionMotifNonGeneration;
use App\Enums\CommissionRegleStatut;
use App\Enums\CommissionScopeType;
use App\Enums\CommissionUniteCalcul;
use App\Enums\DeclencheurCommissionVente;
use App\Enums\EvenementComptable;
use App\Enums\NatureOperation;
use App\Enums\StatutCommandeVente;
use App\Enums\StatutDepense;
use App\Enums\StatutPeriodePaiement;
use App\Enums\TypePeriodePaiement;
use App\Models\Categorie;
use App\Models\CommandeVente;
use App\Models\CommissionCibleType;
use App\Models\CommissionEnveloppe;
use App\Models\CommissionEnveloppePart;
use App\Models\CommissionGenerationAttempt;
use App\Models\CommissionProcessus;
use App\Models\CommissionRegle;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivraisonPartageCategorie;
use App\Models\EquipeLivreur;
use App\Models\Livreur;
use App\Models\PaiementFiche;
use App\Models\PaiementFichePaiement;
use App\Models\PaiementPeriode;
use App\Models\Parametre;
use App\Models\Parrain;
use App\Models\PieceComptable;
use App\Models\Produit;
use App\Models\Proprietaire;
use App\Models\Site;
use App\Models\User;
use App\Models\Vehicule;
use App\Services\CommandeVenteService;
use App\Services\Commission\CommissionEnveloppeGenerator;
use App\Services\Commission\CommissionProcessusDefaults;
use App\Services\Commission\PartageLivraisonVersionService;
use App\Services\Commission\PartageParrainService;
use App\Services\CommissionEnveloppePartAllocationService;
use App\Services\Comptabilite\PlanComptableBootstrapService;
use App\Services\PeriodeCalculatorService;
use App\Services\PeriodeComptableService;
use App\Services\PeriodePaiementService;
use App\Services\PeriodeValidationService;
use App\Services\Tresorerie\ObligationsAgenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\Concerns\HasProduitVariante;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Paiement de la part du parrain (ADR 0035, lot 3) : fiche « parrain » à la quinzaine, payée par
 * l'agence du véhicule ; écritures 622500 / 467210 à la validation, 467210 / trésorerie au
 * paiement ; fiche complémentaire après un paiement ; colonnes Parrains P1/P2 de la prévision de
 * trésorerie. Barème 1 000 GNF/pack : chauffeur 500, convoyeur 300, parrain 200.
 */
class ParrainFichePaiementTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, HasProduitVariante, RefreshDatabase;

    private Site $site;

    private Categorie $categorie;

    private Produit $produit;

    private Vehicule $vehicule;

    private EquipeLivraison $equipe;

    private Livreur $chauffeur;

    private Livreur $convoyeur;

    private Parrain $parrain;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-10 10:00:00');

        $this->initOrgAndUser([
            'ventes.read', 'ventes.create', 'ventes.update',
            'comptabilite.read', 'equipes-livraison.update', 'vehicules.update',
        ]);
        app(PlanComptableBootstrapService::class)->bootstrap($this->org->id);
        Parametre::setDeclencheurCommissionVente($this->org->id, DeclencheurCommissionVente::CHARGEMENT_VALIDE);

        $this->site = $this->user->sites()->firstOrFail();
        $this->categorie = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Sachet d\'eau', 'statut' => 'actif']);
        $this->produit = $this->makeProduitAvecVariante(
            $this->org,
            ['nom' => 'Pack de 25 Sachets', 'categorie_id' => $this->categorie->id],
            ['prix_vente' => 2000, 'prix_usine' => 1500],
        );

        $this->vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->site->id,
            'proprietaire_id' => Proprietaire::factory()->create(['organization_id' => $this->org->id])->id,
            'livraison_vente' => true,
            'livraison_logistique' => false,
            'is_active' => true,
        ]);
        $this->equipe = EquipeLivraison::create([
            'organization_id' => $this->org->id,
            'vehicule_id' => $this->vehicule->id,
            'nom' => 'Équipe',
            'is_active' => true,
        ]);
        foreach (['chauffeur', 'convoyeur'] as $ordre => $role) {
            $livreur = Livreur::factory()->create(['organization_id' => $this->org->id, 'is_active' => true]);
            EquipeLivreur::create(['equipe_id' => $this->equipe->id, 'livreur_id' => $livreur->id, 'role' => $role, 'ordre' => $ordre]);
            $this->{$role} = $livreur;
        }

        $vente = CommissionProcessusDefaults::resoudreOuCreer($this->org->id, CommissionProcessus::CODE_VENTE);
        CommissionRegle::create([
            'organization_id' => $this->org->id,
            'processus_id' => $vente->id,
            'libelle' => 'Livreur — Sachet',
            'scope_type' => CommissionScopeType::CATEGORIE->value,
            'scope_id' => $this->categorie->id,
            'cible_type' => CommissionCibleType::CODE_EQUIPE_LIVRAISON,
            'mode' => CommissionMode::A_REPARTIR->value,
            'unite_calcul' => CommissionUniteCalcul::PAR_UNITE_VENDUE->value,
            'montant' => 1000,
            'effective_from' => '2026-10-01',
            'statut' => CommissionRegleStatut::ACTIVE->value,
        ]);
        foreach ([$this->chauffeur->id => 600, $this->convoyeur->id => 400] as $livreurId => $montant) {
            EquipeLivraisonPartageCategorie::create([
                'equipe_id' => $this->equipe->id,
                'processus_id' => $vente->id,
                'categorie_id' => $this->categorie->id,
                'livreur_id' => $livreurId,
                'part_pourcentage' => 0,
                'montant_unitaire' => $montant,
                'effective_from' => '2026-10-01',
            ]);
        }

        $this->parrain = Parrain::factory()->create(['organization_id' => $this->org->id]);
        DB::transaction(function () {
            $this->vehicule->update(['parrain_id' => $this->parrain->id]);
            PartageParrainService::appliquerChangementDeParrain($this->vehicule, null);
        });
        PartageLivraisonVersionService::versionner(
            $this->equipe->id, $vente->id, $this->categorie->id,
            [$this->chauffeur->id => 500, $this->convoyeur->id => 300], Carbon::today(), 200,
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function vendre(int $qte): CommandeVente
    {
        $commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->site->id,
            'vehicule_id' => $this->vehicule->id,
            'nature_operation' => NatureOperation::VENTE_STANDARD->value,
            'statut' => StatutCommandeVente::BROUILLON,
            'commission_eligible_snapshot' => true,
            'total_commande' => $qte * 2000,
        ]);
        $variante = $this->produit->variantePrincipale()->first();
        $ligne = $commande->lignes()->create([
            'variante_id' => $variante->id,
            'quantite_demandee' => $qte,
            'prix_usine_snapshot' => 1500,
            'prix_vente_snapshot' => 2000,
            'total_ligne' => $qte * 2000,
        ]);
        $this->seedVarianteStockSuffisant($variante, $this->site);

        $this->actingAs($this->user);
        CommandeVenteService::confirmer($commande);
        CommandeVenteService::demarrerChargement($commande->fresh());
        CommandeVenteService::validerChargement($commande->fresh(), [
            ['id' => $ligne->id, 'quantite_chargee' => $qte, 'type_ecart' => 'conforme'],
        ]);

        return $commande->fresh();
    }

    /**
     * Vente générée sans partage d'équipe actif (Propriétaire seul) : tentative PARTIELLE, comme une
     * commande créée avant la correction de son équipe — c'est elle que la relance complète.
     */
    private function venteSansPartageEquipe(int $qte): CommandeVente
    {
        CommissionRegle::create([
            'organization_id' => $this->org->id,
            'processus_id' => CommissionProcessusDefaults::resoudreOuCreer($this->org->id, CommissionProcessus::CODE_VENTE)->id,
            'libelle' => 'Propriétaire — Global',
            'scope_type' => CommissionScopeType::GLOBAL->value,
            'cible_type' => CommissionCibleType::CODE_PROPRIETAIRE,
            'mode' => CommissionMode::DIRECT->value,
            'unite_calcul' => CommissionUniteCalcul::PAR_UNITE_VENDUE->value,
            'montant' => 100,
            'effective_from' => '2026-10-01',
            'statut' => CommissionRegleStatut::ACTIVE->value,
        ]);
        EquipeLivraisonPartageCategorie::where('equipe_id', $this->equipe->id)->delete();

        $commande = $this->vendre($qte);
        $this->assertSame(0, $this->enveloppesEquipe($commande)->count());
        $this->assertSame(
            CommissionGenerationStatut::PARTIEL,
            CommissionGenerationAttempt::where('source_id', $commande->id)->latest('created_at')->latest('id')->first()->statut,
        );

        return $commande;
    }

    private function retablirPartageAvecParrain(): void
    {
        PartageLivraisonVersionService::versionner(
            $this->equipe->id,
            CommissionProcessusDefaults::resoudreOuCreer($this->org->id, CommissionProcessus::CODE_VENTE)->id,
            $this->categorie->id,
            [$this->chauffeur->id => 500, $this->convoyeur->id => 300],
            Carbon::today(),
            200,
        );
    }

    /** @return Collection<int, CommissionEnveloppe> */
    private function enveloppesEquipe(CommandeVente $commande): Collection
    {
        return CommissionEnveloppe::where('source_type', CommandeVente::class)
            ->where('source_id', $commande->id)
            ->where('cible_type', CommissionCibleType::CODE_EQUIPE_LIVRAISON)
            ->with('parts')
            ->get();
    }

    private function periode(TypePeriodePaiement $type): PaiementPeriode
    {
        $periode = app(PeriodePaiementService::class)->getOrCreatePeriod($this->org->id, $type, Carbon::today());
        app(PeriodeCalculatorService::class)->calculerSiNecessaire($periode);

        return $periode->fresh();
    }

    /** @return Collection<int, PaiementFiche> */
    private function fichesParrain(PaiementPeriode $periode)
    {
        return PaiementFiche::where('periode_id', $periode->id)
            ->where('beneficiaire_type', 'parrain')
            ->orderBy('rang')
            ->get();
    }

    public function test_la_fiche_parrain_reprend_sa_part_en_premiere_quinzaine_sans_toucher_aux_livreurs(): void
    {
        $this->vendre(100);

        $periodeParrain = $this->periode(TypePeriodePaiement::PARRAIN);
        $fiche = $this->fichesParrain($periodeParrain)->sole();

        $this->assertStringContainsString('P1-PAR', $periodeParrain->reference);
        $this->assertSame($this->parrain->id, $fiche->beneficiaire_id);
        $this->assertEquals(20000.0, (float) $fiche->montant_net);
        $this->assertSame($this->site->id, $fiche->site_id, 'Payée par l\'agence du véhicule.');

        $periodeLivreurs = $this->periode(TypePeriodePaiement::LIVREUR);
        $this->assertEquals(80000.0, (float) PaiementFiche::where('periode_id', $periodeLivreurs->id)->sum('montant_net'));
        $this->assertEquals(
            100000.0,
            (float) CommissionEnveloppePart::whereIn('beneficiaire_type', ['livreur', 'parrain'])->sum('montant_net'),
            'Aucune commission en plus : livreurs + parrain = enveloppe.',
        );
    }

    public function test_la_fiche_parrain_suit_la_seconde_quinzaine(): void
    {
        Carbon::setTestNow('2026-10-20 10:00:00');
        $this->vendre(10);

        $periode = $this->periode(TypePeriodePaiement::PARRAIN);

        $this->assertStringContainsString('P2-PAR', $periode->reference);
        $this->assertEquals(2000.0, (float) $this->fichesParrain($periode)->sole()->montant_net);
    }

    public function test_validation_et_paiement_partiel_passent_en_comptabilite_puis_fiche_complementaire(): void
    {
        $this->vendre(100);
        $periode = $this->periode(TypePeriodePaiement::PARRAIN);

        // Part validée d'office : la période se valide sans intervention.
        app(PeriodeValidationService::class)->validerSiComplete($periode);
        $this->assertSame(StatutPeriodePaiement::VALIDEE, $periode->fresh()->statut);

        $fiche = $this->fichesParrain($periode)->sole();
        $engagement = PieceComptable::where('source_type', $fiche->getMorphClass())
            ->where('source_id', $fiche->id)
            ->where('type_evenement', EvenementComptable::FICHE_PARRAIN_VALIDEE->value)
            ->firstOrFail();
        $lignes = $engagement->lignes()->with('compte')->get()->keyBy(fn ($l) => $l->compte->numero);
        $this->assertEquals(20000.0, (float) $lignes['622500']->debit);
        $this->assertEquals(20000.0, (float) $lignes['467210']->credit);

        $paiement = PaiementFichePaiement::create([
            'fiche_id' => $fiche->id,
            'organization_id' => $this->org->id,
            'montant' => 5000,
            'mode_paiement' => 'especes',
            'date_paiement' => '2026-10-16',
        ]);
        $reglement = PieceComptable::where('source_type', $paiement->getMorphClass())
            ->where('source_id', $paiement->id)
            ->where('type_evenement', EvenementComptable::PAIEMENT_PARRAIN->value)
            ->firstOrFail();
        $lignesReglement = $reglement->lignes()->with('compte')->get()->keyBy(fn ($l) => $l->compte->numero);
        $this->assertEquals(5000.0, (float) $lignesReglement['467210']->debit);
        $this->assertEquals(5000.0, (float) $lignesReglement['571000']->credit);
        $this->assertArrayNotHasKey('622500', $lignesReglement->all(), 'Aucune charge recréée au paiement.');

        // Nouvelle vente dans la même quinzaine : la fiche payée reste intacte, la part
        // tardive va sur une fiche complémentaire.
        $this->vendre(10);
        $fiches = $this->fichesParrain($periode->fresh());

        $this->assertCount(2, $fiches);
        $this->assertEquals(20000.0, (float) $fiches->first()->montant_net);
        $this->assertEquals(5000.0, (float) $fiches->first()->fresh()->montant_paye);
        $this->assertSame(2, $fiches->last()->rang);
        $this->assertSame($fiche->id, $fiches->last()->fiche_origine_id);
        $this->assertEquals(2000.0, (float) $fiches->last()->montant_net);
    }

    /** PARRAIN-026 : une dépense validée imputée au parrain est retenue sur sa fiche de la quinzaine. */
    public function test_une_depense_imputee_au_parrain_est_deduite_de_sa_fiche_et_soldee_en_comptabilite(): void
    {
        $this->vendre(100);
        $type = DepenseType::factory()->create(['organization_id' => $this->org->id, 'categorie' => CategorieDepense::PARRAIN->value]);
        $depense = Depense::factory()->soumis()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'site_id' => $this->site->id,
            'depense_type_id' => $type->id,
            'beneficiaire_type' => 'parrain',
            'beneficiaire_id' => $this->parrain->id,
            'montant' => 3000,
            'date_depense' => '2026-10-10',
        ]);
        $depense->update(['statut' => StatutDepense::VALIDE]);

        $periode = $this->periode(TypePeriodePaiement::PARRAIN);
        $fiche = $this->fichesParrain($periode)->sole();
        $this->assertEquals(20000.0, (float) $fiche->montant_brut);
        $this->assertEquals(3000.0, (float) $fiche->total_deductions);
        $this->assertEquals(17000.0, (float) $fiche->montant_net);
        $this->assertTrue($fiche->lignes()->where('source_id', $depense->id)->where('montant', -3000)->exists());

        app(PeriodeValidationService::class)->validerSiComplete($periode);
        $this->assertSame(StatutPeriodePaiement::VALIDEE, $periode->fresh()->statut);

        $engagement = PieceComptable::where('source_type', $fiche->getMorphClass())
            ->where('source_id', $fiche->id)
            ->where('type_evenement', EvenementComptable::FICHE_PARRAIN_VALIDEE->value)
            ->firstOrFail();
        $lignes = $engagement->lignes()->with('compte')->get()->keyBy(fn ($l) => $l->compte->numero);
        $this->assertEquals(20000.0, (float) $lignes['622500']->debit);
        $this->assertEquals(17000.0, (float) $lignes['467210']->credit);
        $this->assertEquals(3000.0, (float) $lignes['467220']->credit);

        $solde467220 = DB::table('compta_ecritures')
            ->join('compta_comptes', 'compta_comptes.id', '=', 'compta_ecritures.compte_comptable_id')
            ->where('compta_comptes.organization_id', $this->org->id)
            ->where('compta_comptes.numero', '467220')
            ->selectRaw('SUM(debit) - SUM(credit) as solde')
            ->value('solde');
        $this->assertEquals(0.0, (float) $solde467220, 'L\'avance de la dépense est soldée par la retenue sur la fiche.');
    }

    public function test_la_prevision_de_tresorerie_porte_les_parrains_en_p1(): void
    {
        $this->vendre(100);

        $rows = collect(app(ObligationsAgenceService::class)->calculerPourMois($this->org->id, 2026, 10));
        $agence = $rows->firstWhere('site_id', $this->site->id);

        $this->assertEquals(20000.0, (float) $agence['parrains_p1']);
        $this->assertEquals(0.0, (float) $agence['parrains_p2']);
        $this->assertEquals(80000.0, (float) $agence['livreurs_p1'], 'La colonne livreurs ne compte que les livreurs.');
    }

    public function test_relancer_une_generation_partielle_cree_la_part_du_parrain_sans_doublon(): void
    {
        $commande = $this->venteSansPartageEquipe(100);
        $this->retablirPartageAvecParrain();

        CommissionEnveloppeGenerator::genererPourCommandeVente($commande->fresh());
        CommissionEnveloppeGenerator::genererPourCommandeVente($commande->fresh());

        $this->assertSame(1, $this->enveloppesEquipe($commande)->count(), 'Une seule enveloppe Livreur, même relancée deux fois.');
        $this->assertEquals(20000.0, (float) $this->enveloppesEquipe($commande)->sole()->parts->firstWhere('beneficiaire_type', 'parrain')->montant_net);
        $this->assertEquals(20000.0, (float) $this->fichesParrain($this->periode(TypePeriodePaiement::PARRAIN))->sole()->montant_net);
    }

    public function test_une_periode_parrain_cloturee_bloque_la_relance_de_lenveloppe_livreur(): void
    {
        $commande = $this->venteSansPartageEquipe(100);
        $this->retablirPartageAvecParrain();
        $periode = app(PeriodePaiementService::class)->getOrCreatePeriod($this->org->id, TypePeriodePaiement::PARRAIN, Carbon::today());
        $periode->update(['statut' => StatutPeriodePaiement::CLOTUREE->value]);

        CommissionEnveloppeGenerator::genererPourCommandeVente($commande->fresh());

        $this->assertSame(0, $this->enveloppesEquipe($commande)->count(), 'La part du parrain ne serait jamais payée : rien n\'est créé.');
        $tentative = CommissionGenerationAttempt::where('source_id', $commande->id)->latest('created_at')->latest('id')->first();
        $this->assertSame(CommissionGenerationStatut::PARTIEL, $tentative->statut);
        $this->assertContains(
            CommissionMotifNonGeneration::PERIODE_FIGEE->value,
            collect($tentative->detail_erreur['cibles'] ?? [])->pluck('code')->all(),
        );
        $this->assertSame(0, PaiementFiche::where('beneficiaire_type', 'parrain')->count());
    }

    public function test_reaffecter_le_vehicule_deplace_la_fiche_parrain_et_sa_dette_vers_la_nouvelle_agence(): void
    {
        $this->vendre(100);
        $periode = $this->periode(TypePeriodePaiement::PARRAIN);
        app(PeriodeValidationService::class)->validerSiComplete($periode);
        $nouvelleAgence = Site::create(['organization_id' => $this->org->id, 'nom' => 'Agence B', 'type' => 'agence', 'localisation' => 'Kindia']);

        $this->vehicule->update(['site_id' => $nouvelleAgence->id]);

        $fiche = $this->fichesParrain($periode)->sole();
        $this->assertSame($nouvelleAgence->id, $fiche->site_id);
        foreach ([EvenementComptable::FICHE_REAFFECTEE_SORTIE, EvenementComptable::FICHE_REAFFECTEE_ENTREE] as $evenement) {
            $piece = PieceComptable::where('type_evenement', $evenement->value)
                ->whereHas('lignes.compte', fn ($q) => $q->where('numero', '467210'))
                ->sole();
            $this->assertEquals(40000.0, (float) $piece->lignes()->sum('debit') + (float) $piece->lignes()->sum('credit'));
            $this->assertSame(
                [$evenement === EvenementComptable::FICHE_REAFFECTEE_SORTIE ? $this->site->id : $nouvelleAgence->id],
                $piece->lignes()->pluck('site_id')->unique()->values()->all(),
            );
        }
    }

    public function test_l_espace_parrain_affiche_les_memes_montants_que_la_fiche_du_back_office(): void
    {
        $this->vendre(100);
        $periode = $this->periode(TypePeriodePaiement::PARRAIN);
        app(PeriodeValidationService::class)->validerSiComplete($periode);
        $fiche = $this->fichesParrain($periode)->sole();

        // Même enchaînement que PaiementFichePaiementController::store().
        $paiement = PaiementFichePaiement::create([
            'fiche_id' => $fiche->id,
            'organization_id' => $this->org->id,
            'montant' => 5000,
            'mode_paiement' => 'especes',
            'date_paiement' => '2026-10-16',
        ]);
        CommissionEnveloppePartAllocationService::allouer($fiche, $paiement);

        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);
        $compte = User::factory()->create(['organization_id' => $this->org->id]);
        $compte->assignRole('client');
        $this->parrain->forceFill(['user_id' => $compte->id])->save();

        Sanctum::actingAs($compte, ['*']);
        $synthese = $this->getJson(route('client.parrain.synthese'))->assertOk();
        $fiche->refresh();

        $this->assertEquals(20000.0, $synthese->json('totaux.total_genere'));
        $this->assertEquals((float) $fiche->montant_net, $synthese->json('totaux.total_genere'));
        $this->assertEquals((float) $fiche->montant_paye, $synthese->json('totaux.deja_paye'));
        $this->assertEquals($fiche->montant_restant, $synthese->json('totaux.reste_a_payer'));
        $this->assertEquals(0.0, $synthese->json('totaux.en_attente_periode'));

        $this->getJson(route('client.parrain.commissions'))
            ->assertOk()
            ->assertJsonPath('data.0.montant_unitaire', 200)
            ->assertJsonPath('data.0.reference', $fiche->lignes()->first()->source->enveloppe->source->reference)
            ->assertJsonPath('data.0.vehicule.id', $this->vehicule->id);

        $this->getJson(route('client.parrain.paiements'))->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_l_espace_parrain_filtre_ses_listes_par_periode(): void
    {
        $this->vendre(100);
        $periode = $this->periode(TypePeriodePaiement::PARRAIN);
        app(PeriodeValidationService::class)->validerSiComplete($periode);
        $fiche = $this->fichesParrain($periode)->sole();
        $paiement = PaiementFichePaiement::create([
            'fiche_id' => $fiche->id,
            'organization_id' => $this->org->id,
            'montant' => 5000,
            'mode_paiement' => 'especes',
            'date_paiement' => '2026-10-09',
        ]);
        CommissionEnveloppePartAllocationService::allouer($fiche, $paiement);

        Role::firstOrCreate(['name' => 'client', 'guard_name' => 'web']);
        $compte = User::factory()->create(['organization_id' => $this->org->id]);
        $compte->assignRole('client');
        $this->parrain->forceFill(['user_id' => $compte->id])->save();
        Sanctum::actingAs($compte, ['*']);

        $commissions = fn (array $filtres) => $this->getJson(route('client.parrain.commissions', $filtres));
        $commissions(['periode' => 'aujourd_hui'])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('filters.periode', 'aujourd_hui');
        $commissions(['periode' => 'hier'])->assertOk()->assertJsonCount(0, 'data');
        // Date de fin seule : contrat publié avant le standard, toujours accepté.
        $commissions(['date_fin' => '2026-10-09'])->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('filters.date_fin', '2026-10-09');
        $commissions(['date_fin' => '2026-10-10'])->assertOk()->assertJsonCount(1, 'data');
        $commissions(['periode' => 'ce_mois', 'date_debut' => '2026-10-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['periode' => 'Choisissez une période ou des dates, pas les deux.']);

        $paiements = fn (array $filtres) => $this->getJson(route('client.parrain.paiements', $filtres));
        $paiements(['periode' => 'hier'])->assertOk()->assertJsonCount(1, 'data');
        $paiements(['periode' => 'aujourd_hui'])->assertOk()->assertJsonCount(0, 'data');
        $paiements(['date_debut' => '2026-10-09', 'date_fin' => '2026-10-09'])->assertOk()->assertJsonCount(1, 'data');
        $paiements(['date_debut' => '09/10/2026'])->assertUnprocessable()->assertJsonValidationErrors(['date_debut']);
    }

    public function test_la_page_fiches_parrains_liste_la_fiche(): void
    {
        $this->vendre(100);
        $periode = $this->periode(TypePeriodePaiement::PARRAIN);

        $this->actingAs($this->user)
            ->get(route('comptabilite.fiches.parrains'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Comptabilite/Fiches/Index')
                ->where('type', 'parrain')
                ->where('fiches.data.0.beneficiaire_type', 'parrain')
                // Filtre Période : libellé des commissions, pas la référence PAY-….
                ->where('periodes.0.id', $periode->id)
                ->where('periodes.0.reference', $periode->reference)
                ->where('periodes.0.label', PeriodeComptableService::labelForCode(PeriodeComptableService::codeForLivreur(Carbon::today())))
            );
    }
}
