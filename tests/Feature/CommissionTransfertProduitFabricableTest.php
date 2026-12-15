<?php

namespace Tests\Feature;

use App\Enums\CommissionActivationStatut;
use App\Enums\CommissionGenerationStatut;
use App\Enums\CommissionMode;
use App\Enums\CommissionScopeType;
use App\Enums\CommissionUniteCalcul;
use App\Enums\DeclencheurCommissionLogistique;
use App\Enums\PrestataireType;
use App\Enums\StatutTransfert;
use App\Enums\TypeEcartLogistique;
use App\Features\ModuleFeature;
use App\Models\Categorie;
use App\Models\CommandeVente;
use App\Models\CommissionCibleType;
use App\Models\CommissionConsultantAffectation;
use App\Models\CommissionEnveloppe;
use App\Models\CommissionEnveloppeLigne;
use App\Models\CommissionGenerationAttempt;
use App\Models\CommissionProcessus;
use App\Models\CommissionRegle;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivraisonPartageCategorie;
use App\Models\EquipeLivreur;
use App\Models\Livreur;
use App\Models\Organization;
use App\Models\Parametre;
use App\Models\Personne;
use App\Models\Prestataire;
use App\Models\Produit;
use App\Models\Proprietaire;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\Vehicule;
use App\Notifications\CommissionManquanteNotification;
use App\Services\Commission\CommissionEnveloppeGenerator;
use App\Services\Commission\CommissionMonitoringService;
use App\Services\Commission\CommissionProcessusDefaults;
use App\Services\TransfertLogistiqueService;
use App\Support\Commission\EligibiliteCommissionTransfert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Laravel\Pennant\Feature;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * ADR 0078 : sur un transfert logistique, seules les lignes de produits Fabricable ouvrent droit à
 * commission, pour tous les bénéficiaires (propriétaire, équipe de livraison, site, consultant),
 * même face à une règle de barème GLOBALE. Les lignes exclues sont tracées dans la tentative ; un
 * transfert de matériel seul ne déclenche ni alerte ni anomalie. Les ventes ne changent pas.
 */
class CommissionTransfertProduitFabricableTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private User $admin;

    private Site $siteSource;

    private Site $siteDestination;

    private Vehicule $vehicule;

    private EquipeLivraison $equipe;

    private Livreur $chauffeur;

    private Livreur $convoyeur;

    private Categorie $categorieEau;

    private Categorie $categorieMateriel;

    private Produit $eau;

    private Produit $pneu;

    private CommissionProcessus $processus;

    protected function setUp(): void
    {
        parent::setUp();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        Feature::for($this->org)->activate(ModuleFeature::LOGISTIQUE);

        Role::firstOrCreate(['name' => 'admin_entreprise', 'guard_name' => 'web']);
        foreach (['logistique.create', 'logistique.read', 'logistique.update'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $this->siteSource = Site::create(['organization_id' => $this->org->id, 'nom' => 'Usine', 'type' => 'depot', 'localisation' => 'Conakry']);
        $this->siteDestination = Site::create(['organization_id' => $this->org->id, 'nom' => 'Agence', 'type' => 'agence', 'localisation' => 'Conakry']);

        $this->admin = User::factory()->create(['organization_id' => $this->org->id]);
        $this->admin->assignRole('admin_entreprise');
        $this->admin->givePermissionTo(['logistique.create', 'logistique.read', 'logistique.update']);
        $this->admin->sites()->attach($this->siteSource->id, ['role' => 'responsable', 'is_default' => true]);

        $this->vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'proprietaire_id' => Proprietaire::factory()->create(['organization_id' => $this->org->id])->id,
            'livraison_vente' => true,
            'livraison_logistique' => true,
            'is_active' => true,
            'capacite_packs' => 1000,
        ]);
        $this->equipe = EquipeLivraison::create(['organization_id' => $this->org->id, 'vehicule_id' => $this->vehicule->id, 'nom' => 'Équipe', 'is_active' => true]);
        $this->chauffeur = Livreur::factory()->create(['organization_id' => $this->org->id]);
        $this->convoyeur = Livreur::factory()->create(['organization_id' => $this->org->id]);
        EquipeLivreur::create(['equipe_id' => $this->equipe->id, 'livreur_id' => $this->chauffeur->id, 'role' => 'chauffeur', 'ordre' => 0]);
        EquipeLivreur::create(['equipe_id' => $this->equipe->id, 'livreur_id' => $this->convoyeur->id, 'role' => 'convoyeur', 'ordre' => 1]);
        $this->vehicule->update(['equipe_livraison_id' => $this->equipe->id]);

        $this->categorieEau = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Eau', 'statut' => 'actif']);
        $this->categorieMateriel = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Pneus', 'statut' => 'actif']);
        $this->eau = $this->makeProduitAvecVariante($this->org, ['nom' => 'Pack eau', 'type' => 'fabricable', 'categorie_id' => $this->categorieEau->id]);
        $this->pneu = $this->makeProduitAvecVariante($this->org, ['nom' => 'Pneu 315', 'type' => 'materiel', 'categorie_id' => $this->categorieMateriel->id]);

        $this->processus = CommissionProcessusDefaults::resoudreOuCreer($this->org->id, CommissionProcessus::CODE_LOGISTIQUE_TRANSFERT);
        $this->processus->update(['statut' => CommissionActivationStatut::ACTIF->value]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** Règles GLOBALES pour les 4 cibles et partage des livreurs sur la seule catégorie Eau. */
    private function configurerBaremesGlobaux(): void
    {
        foreach ([
            CommissionCibleType::CODE_PROPRIETAIRE => 100,
            CommissionCibleType::CODE_EQUIPE_LIVRAISON => 50,
            CommissionCibleType::CODE_SITE => 20,
            CommissionCibleType::CODE_CONSULTANT => 10,
        ] as $cible => $montant) {
            $this->creerRegle($this->processus, $cible, $montant);
        }

        $personne = Personne::create(['organization_id' => $this->org->id, 'nom' => 'Consultant', 'prenom' => 'Test']);
        $consultant = Prestataire::create(['organization_id' => $this->org->id, 'personne_id' => $personne->id, 'type' => PrestataireType::CONSULTANT->value, 'is_active' => true]);
        CommissionConsultantAffectation::create(['organization_id' => $this->org->id, 'prestataire_id' => $consultant->id, 'effective_from' => now()->subDay()->toDateString(), 'statut' => 'active']);

        foreach ([[$this->chauffeur, 30], [$this->convoyeur, 20]] as [$livreur, $montant]) {
            EquipeLivraisonPartageCategorie::create([
                'equipe_id' => $this->equipe->id,
                'categorie_id' => $this->categorieEau->id,
                'processus_id' => $this->processus->id,
                'livreur_id' => $livreur->id,
                'part_pourcentage' => 0,
                'montant_unitaire' => $montant,
                'effective_from' => now()->subDay(),
            ]);
        }
    }

    private function creerRegle(CommissionProcessus $processus, string $cible, int $montant): CommissionRegle
    {
        return CommissionRegle::create([
            'organization_id' => $this->org->id,
            'processus_id' => $processus->id,
            'libelle' => "Global {$cible}",
            'scope_type' => CommissionScopeType::GLOBAL->value,
            'scope_id' => null,
            'cible_type' => $cible,
            'mode' => $cible === CommissionCibleType::CODE_EQUIPE_LIVRAISON ? CommissionMode::A_REPARTIR->value : CommissionMode::DIRECT->value,
            'unite_calcul' => CommissionUniteCalcul::PAR_UNITE_VENDUE->value,
            'montant' => $montant,
            'effective_from' => now()->subDay()->toDateString(),
            'statut' => 'active',
        ]);
    }

    /** @param  list<array{0: Produit, 1: int, 2?: ?int}>  $lignes  produit, quantité chargée, quantité reçue */
    private function creerTransfert(array $lignes, StatutTransfert $statut = StatutTransfert::CHARGEMENT): TransfertLogistique
    {
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->siteSource->id,
            'site_destination_id' => $this->siteDestination->id,
            'vehicule_id' => $this->vehicule->id,
            'equipe_livraison_id' => $this->equipe->id,
            'statut' => $statut,
            'created_by' => $this->admin->id,
        ]);

        foreach ($lignes as $ligne) {
            [$produit, $quantite] = $ligne;
            $variante = $produit->variantePrincipale()->first();
            TransfertLigne::create([
                'transfert_logistique_id' => $transfert->id,
                'variante_id' => $variante->id,
                'quantite_demandee' => $quantite,
                'quantite_chargee' => $quantite,
                'quantite_recue' => $ligne[2] ?? null,
                'ecart_type' => isset($ligne[2]) ? TypeEcartLogistique::CONFORME->value : null,
            ]);
            $this->seedVarianteStockSuffisant($variante, $this->siteSource);
        }

        return $transfert->fresh();
    }

    /** @return Collection<string, CommissionEnveloppe> */
    private function enveloppes(TransfertLogistique $transfert)
    {
        return CommissionEnveloppe::where('source_type', TransfertLogistique::class)
            ->where('source_id', $transfert->id)
            ->get()
            ->keyBy('cible_type');
    }

    private function tentative(TransfertLogistique $transfert): CommissionGenerationAttempt
    {
        return CommissionGenerationAttempt::where('source_type', TransfertLogistique::class)
            ->where('source_id', $transfert->id)
            ->sole();
    }

    // ── Transfert de matériel seul ───────────────────────────────────────────

    public function test_un_transfert_de_materiel_seul_ne_genere_aucune_commission_meme_avec_une_regle_globale(): void
    {
        Notification::fake();
        $this->configurerBaremesGlobaux();
        $transfert = $this->creerTransfert([[$this->pneu, 40]]);

        CommissionEnveloppeGenerator::genererPourTransfertLogistique($transfert, 'quantite_chargee');

        $this->assertCount(0, $this->enveloppes($transfert));

        $tentative = $this->tentative($transfert);
        $this->assertSame(CommissionGenerationStatut::SUCCES, $tentative->statut);
        $this->assertNull($tentative->motif_erreur);
        $this->assertSame([[
            'transfert_ligne_id' => $transfert->lignes->sole()->id,
            'variante_id' => $this->pneu->variantePrincipale()->first()->id,
            'produit_id' => $this->pneu->id,
            'produit' => 'Pneu 315',
            'type_produit' => 'materiel',
            'quantite' => 40,
            'motif' => EligibiliteCommissionTransfert::MOTIF_EXCLUSION,
        ]], $tentative->detail_erreur['lignes_exclues']);
        $this->assertSame('produit non Fabricable', EligibiliteCommissionTransfert::MOTIF_EXCLUSION);

        Notification::assertNotSentTo($this->admin, CommissionManquanteNotification::class);
        $this->assertCount(0, app(CommissionMonitoringService::class)->anomalies($this->org->id));
    }

    public function test_un_transfert_de_materiel_seul_valide_au_chargement_napparait_pas_au_monitoring(): void
    {
        Notification::fake();
        Parametre::setDeclencheurCommissionLogistique($this->org->id, DeclencheurCommissionLogistique::CHARGEMENT_VALIDE);
        $this->configurerBaremesGlobaux();
        $transfert = $this->creerTransfert([[$this->pneu, 40]]);

        $this->actingAs($this->admin);
        TransfertLogistiqueService::avancerStatut($transfert);

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertCount(0, $this->enveloppes($transfert));
        $this->assertSame(CommissionGenerationStatut::SUCCES, $this->tentative($transfert)->statut);
        $this->assertCount(0, app(CommissionMonitoringService::class)->anomalies($this->org->id));
        Notification::assertNotSentTo($this->admin, CommissionManquanteNotification::class);
    }

    public function test_un_transfert_fabricable_sans_bareme_reste_signale_comme_avant(): void
    {
        Notification::fake();
        $transfert = $this->creerTransfert([[$this->eau, 10]]);

        CommissionEnveloppeGenerator::genererPourTransfertLogistique($transfert, 'quantite_chargee');

        $this->assertCount(0, $this->enveloppes($transfert));
        $tentative = $this->tentative($transfert);
        $this->assertSame(CommissionGenerationStatut::SUCCES, $tentative->statut);
        $this->assertNull($tentative->detail_erreur);
        Notification::assertSentTo($this->admin, CommissionManquanteNotification::class);
    }

    // ── Transfert mixte ──────────────────────────────────────────────────────

    public function test_un_transfert_mixte_ne_commissionne_que_les_lignes_fabricables_pour_les_quatre_cibles(): void
    {
        Notification::fake();
        $this->configurerBaremesGlobaux();
        $transfert = $this->creerTransfert([[$this->eau, 100], [$this->pneu, 40]]);

        CommissionEnveloppeGenerator::genererPourTransfertLogistique($transfert, 'quantite_chargee');

        // 100 packs d'eau seulement : les 40 pneus n'entrent dans aucun calcul.
        $enveloppes = $this->enveloppes($transfert);
        $this->assertCount(4, $enveloppes);
        $this->assertSame(10000.0, (float) $enveloppes[CommissionCibleType::CODE_PROPRIETAIRE]->montant_total);
        $this->assertSame(5000.0, (float) $enveloppes[CommissionCibleType::CODE_EQUIPE_LIVRAISON]->montant_total);
        $this->assertSame(2000.0, (float) $enveloppes[CommissionCibleType::CODE_SITE]->montant_total);
        $this->assertSame(1000.0, (float) $enveloppes[CommissionCibleType::CODE_CONSULTANT]->montant_total);

        $ligneEau = $transfert->lignes->firstWhere('variante_id', $this->eau->variantePrincipale()->first()->id);
        $lignesCalculees = CommissionEnveloppeLigne::whereIn('enveloppe_id', $enveloppes->pluck('id'))->pluck('source_ligne_id')->unique()->values()->all();
        $this->assertSame([$ligneEau->id], $lignesCalculees);

        // Aucun partage exigé sur la catégorie Pneus : la génération est complète, sans alerte.
        $tentative = $this->tentative($transfert);
        $this->assertSame(CommissionGenerationStatut::SUCCES, $tentative->statut);
        $this->assertCount(1, $tentative->detail_erreur['lignes_exclues']);
        $this->assertSame($this->pneu->id, $tentative->detail_erreur['lignes_exclues'][0]['produit_id']);
        Notification::assertNotSentTo($this->admin, CommissionManquanteNotification::class);
    }

    public function test_un_transfert_mixte_a_la_reception_porte_sur_le_fabricable_recu(): void
    {
        $this->configurerBaremesGlobaux();
        // Eau : 100 chargés, 90 reçus (10 retournés) ; pneus reçus en totalité.
        $transfert = $this->creerTransfert([[$this->eau, 100, 90], [$this->pneu, 40, 40]], StatutTransfert::RECEPTION);

        CommissionEnveloppeGenerator::genererPourTransfertLogistique($transfert, 'quantite_recue');

        $enveloppes = $this->enveloppes($transfert);
        $this->assertSame(9000.0, (float) $enveloppes[CommissionCibleType::CODE_PROPRIETAIRE]->montant_total);
        $this->assertSame(4500.0, (float) $enveloppes[CommissionCibleType::CODE_EQUIPE_LIVRAISON]->montant_total);
        $this->assertSame(40, $this->tentative($transfert)->detail_erreur['lignes_exclues'][0]['quantite']);
    }

    public function test_une_commission_deja_generee_nest_jamais_recalculee(): void
    {
        $this->configurerBaremesGlobaux();
        $transfert = $this->creerTransfert([[$this->eau, 100], [$this->pneu, 40]]);
        CommissionEnveloppeGenerator::genererPourTransfertLogistique($transfert, 'quantite_chargee');
        $avant = $this->enveloppes($transfert)->map(fn (CommissionEnveloppe $e) => [$e->id, (float) $e->montant_total])->all();

        CommissionEnveloppeGenerator::genererPourTransfertLogistique($transfert->fresh(), 'quantite_chargee');

        $apres = $this->enveloppes($transfert)->map(fn (CommissionEnveloppe $e) => [$e->id, (float) $e->montant_total])->all();
        $this->assertSame($avant, $apres);
        $this->assertSame(1, CommissionGenerationAttempt::where('source_id', $transfert->id)->count());
    }

    // ── Contrôle de partage à la création ────────────────────────────────────

    public function test_la_creation_dun_transfert_mixte_nexige_pas_de_partage_sur_le_materiel(): void
    {
        $this->configurerBaremesGlobaux();
        $this->seedVarianteStockSuffisant($this->eau->variantePrincipale()->first(), $this->siteSource);
        $this->seedVarianteStockSuffisant($this->pneu->variantePrincipale()->first(), $this->siteSource);

        $this->actingAs($this->admin)->post('/backoffice/logistique', [
            'site_source_id' => $this->siteSource->id,
            'site_destination_id' => $this->siteDestination->id,
            'vehicule_id' => $this->vehicule->id,
            'lignes' => [
                ['produit_id' => $this->eau->id, 'quantite_demandee' => 10, 'notes' => ''],
                ['produit_id' => $this->pneu->id, 'quantite_demandee' => 4, 'notes' => ''],
            ],
        ])->assertSessionDoesntHaveErrors('vehicule_id');

        $this->assertSame(1, TransfertLogistique::where('organization_id', $this->org->id)->count());
    }

    public function test_la_creation_exige_toujours_le_partage_de_la_categorie_fabricable(): void
    {
        $this->creerRegle($this->processus, CommissionCibleType::CODE_EQUIPE_LIVRAISON, 50);
        $this->seedVarianteStockSuffisant($this->eau->variantePrincipale()->first(), $this->siteSource);

        $this->actingAs($this->admin)->post('/backoffice/logistique', [
            'site_source_id' => $this->siteSource->id,
            'site_destination_id' => $this->siteDestination->id,
            'vehicule_id' => $this->vehicule->id,
            'lignes' => [['produit_id' => $this->eau->id, 'quantite_demandee' => 10, 'notes' => '']],
        ])->assertSessionHasErrors('vehicule_id');
    }

    // ── Ventes inchangées ────────────────────────────────────────────────────

    public function test_la_vente_dun_produit_non_fabricable_garde_sa_commission(): void
    {
        $processusVente = CommissionProcessusDefaults::resoudreOuCreer($this->org->id, CommissionProcessus::CODE_VENTE);
        $processusVente->update(['statut' => CommissionActivationStatut::ACTIF->value]);
        $this->creerRegle($processusVente, CommissionCibleType::CODE_PROPRIETAIRE, 100);

        $commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->siteSource->id,
            'vehicule_id' => $this->vehicule->id,
            'commission_eligible_snapshot' => true,
            'total_commande' => 10 * 2000,
        ]);
        $commande->lignes()->create([
            'variante_id' => $this->pneu->variantePrincipale()->first()->id,
            'quantite_demandee' => 10,
            'quantite_chargee' => 10,
            'quantite_nette_chargee' => 10,
            'prix_usine_snapshot' => 1500,
            'prix_vente_snapshot' => 2000,
            'total_ligne' => 10 * 2000,
        ]);

        CommissionEnveloppeGenerator::genererPourCommandeVente($commande->fresh());

        $enveloppe = CommissionEnveloppe::where('source_type', CommandeVente::class)
            ->where('source_id', $commande->id)
            ->where('cible_type', CommissionCibleType::CODE_PROPRIETAIRE)
            ->sole();
        $this->assertSame(1000.0, (float) $enveloppe->montant_total);
    }
}
