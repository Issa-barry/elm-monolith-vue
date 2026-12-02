<?php

namespace Tests\Feature;

use App\Enums\CategorieVehicule;
use App\Enums\CommissionActivationStatut;
use App\Enums\CommissionMode;
use App\Enums\CommissionScopeType;
use App\Enums\CommissionStrategieAncrageSite;
use App\Enums\CommissionUniteCalcul;
use App\Enums\DeclencheurCommissionVente;
use App\Enums\StatutCommandeVente;
use App\Enums\StatutCommission;
use App\Models\Categorie;
use App\Models\Client;
use App\Models\CommandeVente;
use App\Models\CommandeVenteLigne;
use App\Models\CommissionCibleType;
use App\Models\CommissionEnveloppe;
use App\Models\CommissionEnveloppePart;
use App\Models\CommissionProcessus;
use App\Models\CommissionRegle;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivraisonPartageCategorie;
use App\Models\EquipeLivreur;
use App\Models\Livreur;
use App\Models\Organization;
use App\Models\Parametre;
use App\Models\Produit;
use App\Models\Proprietaire;
use App\Models\Site;
use App\Models\Vehicule;
use App\Services\CommandeVenteService;
use App\Services\Commission\CommissionEnveloppeGenerator;
use App\Services\Commission\CommissionProcessusDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\HasProduitVariante;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasCaissesDediees;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Naissance de la commission de vente — CommandeVenteService::validerChargement() /
 * CommissionTriggerService / CommissionGenerator. Le calcul lui-même
 * (CommissionCalculator) n'est pas retesté ici, seulement le QUAND et le SUR
 * QUOI (cf. CommandeVenteCommissionEligibiliteTest pour le calcul).
 *
 * Le déclencheur organisation (Parametre::getDeclencheurCommissionVente) ne
 * choisit QUE le moment de naissance de la commission, jamais son statut
 * initial : elle naît toujours CREEE, quel que soit le déclencheur — seule la
 * validation de la période de paiement la fait passer IMPAYE (cf.
 * CommissionAdjustmentService::activerCommissionsCreees()). Les tests de cette
 * classe sans Parametre::set... explicite couvrent le défaut CHARGEMENT_VALIDE.
 */
class CommissionTriggerVenteTest extends TestCase
{
    use HasAdminSetup, HasCaissesDediees, HasOrgAndUser, HasProduitVariante, RefreshDatabase;

    private Site $defaultSite;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initOrgAndUser(['ventes.read', 'ventes.create', 'ventes.update', 'factures.encaisser']);

        // Les tests de cette classe sans Parametre::set... explicite couvrent le déclencheur
        // CHARGEMENT_VALIDE (cf. docblock de classe) — fixé ici explicitement car ce n'est plus
        // le fallback par défaut de l'organisation depuis le 18/08/2026 (devenu FACTURE_ENCAISSEE,
        // cf. Parametre::getDeclencheurCommissionVente()). La section "Déclencheur
        // FACTURE_ENCAISSEE" plus bas appelle son propre Parametre::set..., qui prévaut sur
        // celui-ci.
        Parametre::setDeclencheurCommissionVente($this->org->id, DeclencheurCommissionVente::CHARGEMENT_VALIDE);

        $this->defaultSite = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Site Test',
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
        $this->user->sites()->attach($this->defaultSite->id, ['role' => 'employe', 'is_default' => true]);

        // Les encaissements de ce fichier sont en espèces : elles exigent une caisse dédiée active de
        // l'auteur sur le site de la facture (règle du 23/09/2026).
        $this->creerCaisseActive($this->defaultSite->id, $this->user->id);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** @return array{processus: CommissionProcessus, categorie: Categorie} */
    private function ensureBareme(Organization $org, float $montantEquipe = 300, float $montantProprietaire = 350): array
    {
        $processus = CommissionProcessus::firstOrCreate(
            ['organization_id' => $org->id, 'code' => CommissionProcessus::CODE_VENTE],
            [
                'libelle' => 'Vente',
                'declencheur' => 'chargement_valide',
                'strategie_ancrage_site' => CommissionStrategieAncrageSite::OPERATION->value,
                'statut' => CommissionActivationStatut::ACTIF->value,
            ],
        );

        $categorie = Categorie::firstOrCreate(
            ['organization_id' => $org->id, 'nom' => 'Défaut'],
            ['statut' => 'actif'],
        );

        CommissionRegle::firstOrCreate(
            [
                'organization_id' => $org->id,
                'processus_id' => $processus->id,
                'cible_type' => CommissionCibleType::CODE_EQUIPE_LIVRAISON,
                'scope_type' => CommissionScopeType::GLOBAL->value,
            ],
            [
                'libelle' => 'Livraison — Global',
                'mode' => CommissionMode::A_REPARTIR->value,
                'unite_calcul' => CommissionUniteCalcul::PAR_UNITE_VENDUE->value,
                'montant' => $montantEquipe,
                'effective_from' => now()->subDay()->toDateString(),
                'statut' => 'active',
            ],
        );
        CommissionRegle::firstOrCreate(
            [
                'organization_id' => $org->id,
                'processus_id' => $processus->id,
                'cible_type' => CommissionCibleType::CODE_PROPRIETAIRE,
                'scope_type' => CommissionScopeType::GLOBAL->value,
            ],
            [
                'libelle' => 'Propriétaire — Global',
                'mode' => CommissionMode::DIRECT->value,
                'unite_calcul' => CommissionUniteCalcul::PAR_UNITE_VENDUE->value,
                'montant' => $montantProprietaire,
                'effective_from' => now()->subDay()->toDateString(),
                'statut' => 'active',
            ],
        );

        return ['processus' => $processus, 'categorie' => $categorie];
    }

    /** $montantChauffeur/$montantConvoyeur : montants GNF fixes, doivent sommer au barème équipe (300 par défaut, cf. ensureBareme()). */
    private function makeVehiculeAvecEquipe(?Organization $org = null, int $montantChauffeur = 200, int $montantConvoyeur = 100): Vehicule
    {
        $org ??= $this->org;
        ['categorie' => $categorie] = $this->ensureBareme($org);

        $proprietaire = Proprietaire::factory()->create(['organization_id' => $org->id]);
        $vehicule = Vehicule::factory()->create([
            'organization_id' => $org->id,
            'proprietaire_id' => $proprietaire->id,
            'capacite_packs' => 10,
        ]);

        $chauffeur = Livreur::factory()->create(['organization_id' => $org->id]);
        $convoyeur = Livreur::factory()->create(['organization_id' => $org->id]);

        $equipe = EquipeLivraison::create([
            'organization_id' => $org->id,
            'vehicule_id' => $vehicule->id,
            'nom' => 'Équipe Test',
            'is_active' => true,
        ]);
        EquipeLivreur::create(['equipe_id' => $equipe->id, 'livreur_id' => $chauffeur->id, 'role' => 'chauffeur', 'ordre' => 0]);
        EquipeLivreur::create(['equipe_id' => $equipe->id, 'livreur_id' => $convoyeur->id, 'role' => 'convoyeur', 'ordre' => 1]);

        if ($montantChauffeur > 0) {
            EquipeLivraisonPartageCategorie::create([
                'equipe_id' => $equipe->id, 'categorie_id' => $categorie->id,
                'processus_id' => CommissionProcessusDefaults::resoudreOuCreer($org->id, CommissionProcessus::CODE_VENTE)->id,
                'livreur_id' => $chauffeur->id, 'part_pourcentage' => 0,
                'montant_unitaire' => $montantChauffeur,
                'effective_from' => now()->subDay(),
            ]);
        }
        if ($montantConvoyeur > 0) {
            EquipeLivraisonPartageCategorie::create([
                'equipe_id' => $equipe->id, 'categorie_id' => $categorie->id,
                'processus_id' => CommissionProcessusDefaults::resoudreOuCreer($org->id, CommissionProcessus::CODE_VENTE)->id,
                'livreur_id' => $convoyeur->id, 'part_pourcentage' => 0,
                'montant_unitaire' => $montantConvoyeur,
                'effective_from' => now()->subDay(),
            ]);
        }

        return $vehicule->fresh();
    }

    /**
     * Véhicule "interne", propriété du propriétaire interne configuré sur l'organisation (cf.
     * Organization::proprietaireInterne()) — le fait qu'un véhicule soit interne ne doit jamais
     * neutraliser sa commission propriétaire : elle suit le même moteur
     * (CommissionEnveloppeGenerator) qu'un véhicule "partenaire", pour le même propriétaire
     * économique de l'entreprise.
     */
    private function makeVehiculeInterneAvecEquipe(?Organization $org = null): Vehicule
    {
        $org ??= $this->org;
        ['categorie' => $categorie] = $this->ensureBareme($org);

        $proprietaireInterne = Proprietaire::factory()->create(['organization_id' => $org->id]);
        $org->forceFill(['proprietaire_interne_id' => $proprietaireInterne->id])->save();

        $vehicule = Vehicule::factory()->create([
            'organization_id' => $org->id,
            'categorie' => CategorieVehicule::INTERNE,
            'proprietaire_id' => $proprietaireInterne->id,
            'capacite_packs' => 10,
        ]);

        $chauffeur = Livreur::factory()->create(['organization_id' => $org->id]);

        $equipe = EquipeLivraison::create([
            'organization_id' => $org->id,
            'vehicule_id' => $vehicule->id,
            'nom' => 'Équipe Interne Test',
            'is_active' => true,
        ]);
        EquipeLivreur::create(['equipe_id' => $equipe->id, 'livreur_id' => $chauffeur->id, 'role' => 'chauffeur', 'ordre' => 0]);
        EquipeLivraisonPartageCategorie::create([
            'equipe_id' => $equipe->id, 'categorie_id' => $categorie->id,
            'processus_id' => CommissionProcessusDefaults::resoudreOuCreer($org->id, CommissionProcessus::CODE_VENTE)->id,
            'livreur_id' => $chauffeur->id, 'part_pourcentage' => 0,
            'montant_unitaire' => 300,
            'effective_from' => now()->subDay(),
        ]);

        return $vehicule->fresh();
    }

    private function makeProduit(?Organization $org = null): Produit
    {
        $org ??= $this->org;
        ['categorie' => $categorie] = $this->ensureBareme($org);

        return $this->makeProduitAvecVariante(
            $org,
            ['nom' => 'Produit Test', 'categorie_id' => $categorie->id],
            ['prix_vente' => 2000, 'prix_usine' => 1500],
        );
    }

    /** @return array{commande: CommandeVente, ligne: CommandeVenteLigne} */
    private function creerCommandeAvecLigne(Vehicule $vehicule, Produit $produit, ?Site $site = null, array $attrs = []): array
    {
        $commande = CommandeVente::factory()->create(array_merge([
            'organization_id' => $vehicule->organization_id,
            'site_id' => $site?->id ?? $this->defaultSite->id,
            'vehicule_id' => $vehicule->id,
            'statut' => StatutCommandeVente::BROUILLON,
            'total_commande' => 4000,
        ], $attrs));

        $ligne = $commande->lignes()->create([
            'variante_id' => $produit->variantePrincipale()->first()->id,
            'quantite_demandee' => 2,
            'prix_usine_snapshot' => 1500.0,
            'prix_vente_snapshot' => 2000.0,
            'total_ligne' => 4000.0,
        ]);

        $this->seedVarianteStockSuffisant($produit->variantePrincipale()->first(), $site ?? $this->defaultSite);

        return compact('commande', 'ligne');
    }

    /** Fait progresser la commande jusqu'à CHARGEMENT_EN_COURS (avant validation). */
    private function amenerAChargementEnCours(CommandeVente $commande): CommandeVente
    {
        $this->actingAs($this->user);

        CommandeVenteService::confirmer($commande);
        CommandeVenteService::demarrerChargement($commande);

        return $commande->fresh();
    }

    /** Fait progresser la commande jusqu'à LIVRAISON_EN_COURS via le vrai service (pas de mock). */
    private function validerChargementComplet(CommandeVente $commande, CommandeVenteLigne $ligne, ?int $quantiteChargee = null): CommandeVente
    {
        $this->amenerAChargementEnCours($commande);

        CommandeVenteService::validerChargement($commande, [[
            'id' => $ligne->id,
            'quantite_chargee' => $quantiteChargee ?? $ligne->quantite_demandee,
            'type_ecart' => 'conforme',
            'commentaire_ecart' => $quantiteChargee === null ? null : 'Écart de chargement',
        ]]);

        return $commande->fresh();
    }

    private function encaisserIntegralement(CommandeVente $commande): void
    {
        $facture = $commande->fresh('facture')->facture;

        $this->actingAs($this->user)
            ->post(route('encaissements.store', $facture), [
                'montant' => $facture->montant_restant,
                'mode_paiement' => 'especes',
            ])
            ->assertRedirect();
    }

    // ── Naissance de la commission ──────────────────────────────────────────

    public function test_aucune_commission_avant_validation_du_chargement(): void
    {
        $vehicule = $this->makeVehiculeAvecEquipe();
        $produit = $this->makeProduit();
        ['commande' => $commande] = $this->creerCommandeAvecLigne($vehicule, $produit);

        $this->amenerAChargementEnCours($commande);

        $this->assertDatabaseMissing('commission_enveloppes', ['source_id' => $commande->id]);
    }

    public function test_validation_du_chargement_cree_la_commission_en_statut_creee(): void
    {
        $vehicule = $this->makeVehiculeAvecEquipe();
        $produit = $this->makeProduit();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $produit);

        $commande = $this->validerChargementComplet($commande, $ligne);

        $enveloppes = CommissionEnveloppe::where('source_id', $commande->id)->get();
        $this->assertNotEmpty($enveloppes);
        // CREEE, pas IMPAYE : ne devient payable qu'à la validation de la période
        // de paiement (cf. CommissionAdjustmentService::activerCommissionsCreees()).
        $this->assertTrue($enveloppes->every(fn (CommissionEnveloppe $e) => $e->statut === StatutCommission::CREEE));
    }

    /**
     * Décision du 28/08/2026 : un client sélectionné devient le débiteur de la facture (cf.
     * SolvabiliteService), mais le véhicule reste le support logistique de la livraison — la
     * commission de son équipe doit naître exactement comme sans client, aucune dépendance
     * entre "qui paie" et "qui livre/touche une commission".
     */
    public function test_commission_generee_normalement_meme_avec_un_client_facture(): void
    {
        $vehicule = $this->makeVehiculeAvecEquipe();
        $produit = $this->makeProduit();
        $client = Client::factory()->create(['organization_id' => $this->org->id]);
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne(
            $vehicule, $produit, attrs: ['client_id' => $client->id]
        );

        $commande = $this->validerChargementComplet($commande, $ligne);

        $enveloppes = CommissionEnveloppe::where('source_id', $commande->id)->get();
        $this->assertNotEmpty($enveloppes, 'la commission équipe doit naître même quand la commande est facturée à un client');
    }

    public function test_commission_calculee_sur_la_quantite_reellement_chargee_pas_la_demandee(): void
    {
        $vehicule = $this->makeVehiculeAvecEquipe();
        $produit = $this->makeProduit();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $produit);

        // 2 packs demandés, seulement 1 chargé.
        $commande = $this->validerChargementComplet($commande, $ligne, quantiteChargee: 1);

        $total = (float) CommissionEnveloppe::where('source_id', $commande->id)->sum('montant_total');
        $this->assertGreaterThan(0, $total);
        // Barème (300 équipe + 350 propriétaire) × 1 pack = 650, jamais × 2 (base demandée).
        $this->assertEquals(650.0, $total);
    }

    public function test_double_validation_ne_duplique_pas_la_commission(): void
    {
        $vehicule = $this->makeVehiculeAvecEquipe();
        $produit = $this->makeProduit();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $produit);

        $commande = $this->validerChargementComplet($commande, $ligne);
        $count = CommissionEnveloppe::where('source_id', $commande->id)->count();

        // Rejoue la génération directement (ex: retry technique) : idempotente,
        // protégée par l'existence déjà vérifiée dans executerAvecTentative().
        CommissionEnveloppeGenerator::genererPourCommandeVente($commande->fresh());

        $this->assertEquals($count, CommissionEnveloppe::where('source_id', $commande->id)->count());
    }

    // ── Véhicule interne : commission propriétaire non neutralisée ──────────

    /**
     * Un véhicule "interne" génère une commission propriétaire pour le propriétaire interne de
     * l'organisation exactement comme un véhicule "partenaire" pour son propriétaire tiers — la
     * catégorie du véhicule ne doit jamais supprimer ni neutraliser cette commission (cf.
     * Organization::proprietaireInterne()).
     */
    public function test_vehicule_interne_genere_une_commission_pour_le_proprietaire_interne(): void
    {
        $vehicule = $this->makeVehiculeInterneAvecEquipe();
        $produit = $this->makeProduit();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $produit);

        $commande = $this->validerChargementComplet($commande, $ligne);

        $enveloppeProprietaire = CommissionEnveloppe::where('source_id', $commande->id)
            ->where('cible_type', CommissionCibleType::CODE_PROPRIETAIRE)
            ->firstOrFail();
        $partProprietaire = CommissionEnveloppePart::where('enveloppe_id', $enveloppeProprietaire->id)
            ->where('beneficiaire_type', CommissionEnveloppePart::TYPE_PROPRIETAIRE)
            ->first();

        $this->assertNotNull($partProprietaire);
        $this->assertSame($vehicule->proprietaire_id, $partProprietaire->beneficiaire_id);
        $this->assertSame($this->org->proprietaire_interne_id, $partProprietaire->beneficiaire_id);
        // Barème propriétaire (350/pack) × 2 packs = 700, un véhicule interne n'est
        // jamais neutralisé par rapport à un véhicule partenaire.
        $this->assertEqualsWithDelta(700.0, (float) $partProprietaire->montant_brut, 0.01);
    }

    // ── Cas silencieux (pas de commission, pas d'erreur) ────────────────────

    public function test_vehicule_non_eligible_ne_genere_aucune_commission_et_ne_bloque_pas(): void
    {
        $vehicule = $this->makeVehiculeAvecEquipe();
        $produit = $this->makeProduit();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne(
            $vehicule, $produit, attrs: ['commission_eligible_snapshot' => false]
        );

        $commande = $this->validerChargementComplet($commande, $ligne);

        $this->assertEquals(StatutCommandeVente::LIVRAISON_EN_COURS, $commande->statut);
        $this->assertDatabaseMissing('commission_enveloppes', ['source_id' => $commande->id]);
    }

    public function test_vehicule_sans_equipe_ne_genere_pas_la_commission_equipe_mais_ne_prive_pas_le_proprietaire(): void
    {
        $this->ensureBareme($this->org);
        $proprietaire = Proprietaire::factory()->create(['organization_id' => $this->org->id]);
        $vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'proprietaire_id' => $proprietaire->id,
            'capacite_packs' => 10,
        ]);
        $produit = $this->makeProduit();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $produit);

        $commande = $this->validerChargementComplet($commande, $ligne);

        $this->assertEquals(StatutCommandeVente::LIVRAISON_EN_COURS, $commande->statut);
        // Indépendance des cibles (chantier 2A, 05/09/2026 — révise l'ancienne décision AMOA #4
        // "tout-ou-rien") : la cible équipe_livraison échoue faute d'équipe, mais la cible
        // propriétaire, pourtant valide, reçoit malgré tout son enveloppe.
        $this->assertDatabaseHas('commission_enveloppes', [
            'source_id' => $commande->id,
            'cible_type' => CommissionCibleType::CODE_PROPRIETAIRE,
        ]);
        $this->assertDatabaseMissing('commission_enveloppes', [
            'source_id' => $commande->id,
            'cible_type' => CommissionCibleType::CODE_EQUIPE_LIVRAISON,
        ]);
    }

    // ── Répartition d'équipe invalide : jamais bloquant pour l'opération commerciale ──

    /**
     * Contrairement à l'ancien moteur (qui bloquait la validation du chargement via une
     * exception si taux_commission_proprietaire + taux_commission ne totalisaient pas 100 %),
     * une répartition manquante ou invalide ne bloque JAMAIS l'opération commerciale : la
     * validation du chargement réussit toujours, seule la génération de la commission pour
     * la cible équipe_livraison échoue silencieusement (tracée dans
     * commission_generation_attempts) — cf. décision AMOA, CommissionEnveloppeGenerator.
     */
    public function test_partage_categorie_manquant_ne_bloque_pas_la_validation_du_chargement(): void
    {
        ['categorie' => $categorie] = $this->ensureBareme($this->org);
        $vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'proprietaire_id' => Proprietaire::factory()->create(['organization_id' => $this->org->id])->id,
            'capacite_packs' => 10,
        ]);
        $equipe = EquipeLivraison::create([
            'organization_id' => $this->org->id,
            'vehicule_id' => $vehicule->id,
            'nom' => 'Équipe Sans Partage',
            'is_active' => true,
        ]);
        EquipeLivreur::create([
            'equipe_id' => $equipe->id,
            'livreur_id' => Livreur::factory()->create(['organization_id' => $this->org->id])->id,
            'role' => 'chauffeur',
            'ordre' => 0,
        ]);
        // Aucun EquipeLivraisonPartageCategorie créé pour cette équipe/catégorie.

        $produit = $this->makeProduit();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule->fresh(), $produit);

        $commande = $this->validerChargementComplet($commande, $ligne);

        $this->assertEquals(StatutCommandeVente::LIVRAISON_EN_COURS, $commande->statut);
        // Indépendance des cibles (chantier 2A, 05/09/2026) : la cible propriétaire, valide,
        // reçoit malgré tout son enveloppe — seule la cible livraison échoue (statut PARTIEL,
        // pas ERREUR, puisqu'une cible a bien été générée).
        $this->assertDatabaseHas('commission_enveloppes', [
            'source_id' => $commande->id,
            'cible_type' => CommissionCibleType::CODE_PROPRIETAIRE,
        ]);
        $this->assertDatabaseMissing('commission_enveloppes', [
            'source_id' => $commande->id,
            'cible_type' => CommissionCibleType::CODE_EQUIPE_LIVRAISON,
        ]);
        $this->assertDatabaseHas('commission_generation_attempts', [
            'source_id' => $commande->id,
            'statut' => 'partiel',
        ]);
    }

    // ── Déclencheur FACTURE_ENCAISSEE ────────────────────────────────────────

    public function test_facture_encaissee_la_validation_du_chargement_ne_genere_aucune_commission(): void
    {
        Parametre::setDeclencheurCommissionVente($this->org->id, DeclencheurCommissionVente::FACTURE_ENCAISSEE);

        $vehicule = $this->makeVehiculeAvecEquipe();
        $produit = $this->makeProduit();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $produit);

        $this->validerChargementComplet($commande, $ligne);

        $this->assertDatabaseMissing('commission_enveloppes', ['source_id' => $commande->id]);
    }

    public function test_facture_encaissee_encaissement_genere_une_commission_en_statut_creee(): void
    {
        Parametre::setDeclencheurCommissionVente($this->org->id, DeclencheurCommissionVente::FACTURE_ENCAISSEE);

        $vehicule = $this->makeVehiculeAvecEquipe();
        $produit = $this->makeProduit();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $produit);

        $commande = $this->validerChargementComplet($commande, $ligne);
        $this->assertDatabaseMissing('commission_enveloppes', ['source_id' => $commande->id]);

        $this->encaisserIntegralement($commande);

        $enveloppes = CommissionEnveloppe::where('source_id', $commande->id)->get();
        $this->assertNotEmpty($enveloppes);
        // CREEE même à l'encaissement : jamais IMPAYE direct, quel que soit le
        // déclencheur — seule la validation de période sort de CREEE.
        $this->assertTrue($enveloppes->every(fn (CommissionEnveloppe $e) => $e->statut === StatutCommission::CREEE));
    }

    /**
     * Non-régression (incident du 2026-08-26) : une commission générée sous FACTURE_ENCAISSEE
     * restait active/payable même après suppression de l'encaissement qui l'avait fait naître
     * (facture repassée sous PAYEE). Corrigé par
     * CommissionTriggerService::onFactureVenteEncaissementRetire(), appelé symétriquement à
     * onFactureVenteEncaissee() depuis FactureVente::recalculStatut() — annule les parts/
     * enveloppes non encore payées quand la facture sort de PAYEE.
     */
    public function test_facture_encaissee_suppression_de_lencaissement_declencheur_devrait_invalider_la_commission(): void
    {
        Parametre::setDeclencheurCommissionVente($this->org->id, DeclencheurCommissionVente::FACTURE_ENCAISSEE);

        $vehicule = $this->makeVehiculeAvecEquipe();
        $produit = $this->makeProduit();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $produit);

        $commande = $this->validerChargementComplet($commande, $ligne);
        $this->encaisserIntegralement($commande);

        $facture = $commande->fresh('facture')->facture;
        $this->assertTrue($facture->isPayee(), 'précondition : facture payée');
        $enveloppesAvant = CommissionEnveloppe::where('source_id', $commande->id)->get();
        $this->assertNotEmpty($enveloppesAvant, 'précondition : commission générée');

        $encaissement = $facture->encaissements()->sole();
        // Supprimer un encaissement exige `ventes.annuler_exceptionnel` depuis le 24/09/2026.
        $this->user->givePermissionTo(Permission::firstOrCreate(['name' => 'ventes.annuler_exceptionnel', 'guard_name' => 'web']));
        $this->actingAs($this->user)
            ->delete(route('encaissements.destroy', $encaissement))
            ->assertRedirect();

        $facture->refresh();
        $this->assertFalse(
            $facture->isPayee(),
            'la facture doit redescendre sous PAYEE une fois son seul encaissement supprimé',
        );

        // Plus de fait générateur (facture non payée) = plus de commission active/payable :
        // les enveloppes doivent être passées ANNULEE, jamais laissées CREEE/IMPAYE comme si
        // l'encaissement existait toujours.
        $enveloppesActives = CommissionEnveloppe::where('source_id', $commande->id)
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->get();
        $this->assertEmpty($enveloppesActives, 'toutes les enveloppes doivent être annulées');

        $enveloppesAnnulees = CommissionEnveloppe::where('source_id', $commande->id)
            ->where('statut', StatutCommission::ANNULEE->value)
            ->get();
        $this->assertCount(2, $enveloppesAnnulees);
        $this->assertTrue(
            $enveloppesAnnulees->every(
                fn (CommissionEnveloppe $e) => $e->parts->every(fn ($p) => $p->statut === StatutCommission::ANNULEE)
            ),
            'les parts individuelles doivent aussi être annulées, pas seulement l’enveloppe',
        );
    }

    public function test_facture_encaissee_encaissement_partiel_ne_genere_pas_de_commission(): void
    {
        Parametre::setDeclencheurCommissionVente($this->org->id, DeclencheurCommissionVente::FACTURE_ENCAISSEE);

        $vehicule = $this->makeVehiculeAvecEquipe();
        $produit = $this->makeProduit();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $produit);

        $commande = $this->validerChargementComplet($commande, $ligne);
        $facture = $commande->fresh('facture')->facture;

        $this->actingAs($this->user)
            ->post(route('encaissements.store', $facture), [
                'montant' => (float) $facture->montant_restant / 2,
                'mode_paiement' => 'especes',
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('commission_enveloppes', ['source_id' => $commande->id]);
    }

    /** Double POST d'encaissement (retry) → pas de doublon malgré 2 transitions vers PAYEE observées. */
    public function test_facture_encaissee_idempotence_sur_retry(): void
    {
        Parametre::setDeclencheurCommissionVente($this->org->id, DeclencheurCommissionVente::FACTURE_ENCAISSEE);

        $vehicule = $this->makeVehiculeAvecEquipe();
        $produit = $this->makeProduit();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $produit);

        $commande = $this->validerChargementComplet($commande, $ligne);

        $this->encaisserIntegralement($commande);
        $count = CommissionEnveloppe::where('source_id', $commande->id)->count();
        // Rejoue le recalcul de statut (ex: event modèle rejoué / job relancé) alors
        // que la facture est déjà PAYEE : ne doit pas re-générer.
        $commande->fresh('facture')->facture->recalculStatut();

        $this->assertEquals($count, CommissionEnveloppe::where('source_id', $commande->id)->count());
    }

    // ── Multi-tenant ─────────────────────────────────────────────────────────

    public function test_parametre_organisation_est_independant(): void
    {
        Parametre::setDeclencheurCommissionVente($this->org->id, DeclencheurCommissionVente::FACTURE_ENCAISSEE);

        $orgB = Organization::factory()->create();
        Parametre::setDeclencheurCommissionVente($orgB->id, DeclencheurCommissionVente::CHARGEMENT_VALIDE);

        // Org A (FACTURE_ENCAISSEE) : rien au chargement.
        $vehiculeA = $this->makeVehiculeAvecEquipe();
        $produitA = $this->makeProduit();
        ['commande' => $commandeA, 'ligne' => $ligneA] = $this->creerCommandeAvecLigne($vehiculeA, $produitA);
        $this->validerChargementComplet($commandeA, $ligneA);

        $this->assertDatabaseMissing('commission_enveloppes', ['source_id' => $commandeA->id]);
        $this->assertEquals(
            DeclencheurCommissionVente::CHARGEMENT_VALIDE,
            Parametre::getDeclencheurCommissionVente($orgB->id),
        );
        $this->assertEquals(
            DeclencheurCommissionVente::FACTURE_ENCAISSEE,
            Parametre::getDeclencheurCommissionVente($this->org->id),
        );
    }

    // ── COMM-023 : équipe figée au chargement ───────────────────────────────

    /** Reproduit EquipeLivraisonController::destroy() (et le transfert du dernier livreur). */
    private function supprimerEquipe(Vehicule $vehicule): EquipeLivraison
    {
        $equipe = $vehicule->fresh()->equipe;
        Vehicule::whereKey($vehicule->id)->update(['is_active' => false]);
        $equipe->membres()->delete();
        $equipe->delete();

        return $equipe;
    }

    private function creerNouvelleEquipe(Vehicule $vehicule): Livreur
    {
        $livreur = Livreur::factory()->create(['organization_id' => $vehicule->organization_id]);
        $equipe = EquipeLivraison::create([
            'organization_id' => $vehicule->organization_id,
            'vehicule_id' => $vehicule->id,
            'is_active' => true,
        ]);
        EquipeLivreur::create(['equipe_id' => $equipe->id, 'livreur_id' => $livreur->id, 'role' => 'chauffeur', 'ordre' => 0]);
        EquipeLivraisonPartageCategorie::create([
            'equipe_id' => $equipe->id,
            'categorie_id' => Categorie::where('organization_id', $vehicule->organization_id)->where('nom', 'Défaut')->value('id'),
            'processus_id' => CommissionProcessusDefaults::resoudreOuCreer($vehicule->organization_id, CommissionProcessus::CODE_VENTE)->id,
            'livreur_id' => $livreur->id,
            'part_pourcentage' => 0,
            'montant_unitaire' => 300,
            'effective_from' => now()->toDateString(),
        ]);
        Vehicule::whereKey($vehicule->id)->update(['is_active' => true]);

        return $livreur;
    }

    /** @return array<string, float> beneficiaire_id => montant des parts de l'enveloppe Livreurs */
    private function partsEquipe(CommandeVente $commande): array
    {
        $enveloppe = CommissionEnveloppe::where('source_id', $commande->id)
            ->where('cible_type', CommissionCibleType::CODE_EQUIPE_LIVRAISON)
            ->first();
        $this->assertNotNull($enveloppe, 'Enveloppe Livreurs attendue.');

        return CommissionEnveloppePart::where('enveloppe_id', $enveloppe->id)
            ->pluck('montant_brut', 'beneficiaire_id')
            ->map(fn ($m) => (float) $m)
            ->all();
    }

    public function test_validation_du_chargement_fige_l_equipe_du_vehicule(): void
    {
        $vehicule = $this->makeVehiculeAvecEquipe();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $this->makeProduit());

        $commande = $this->validerChargementComplet($commande, $ligne);

        $this->assertSame($vehicule->equipe->id, $commande->equipe_livraison_id);
    }

    public function test_equipe_supprimee_apres_chargement_la_commission_va_a_l_equipe_qui_a_charge(): void
    {
        Parametre::setDeclencheurCommissionVente($this->org->id, DeclencheurCommissionVente::FACTURE_ENCAISSEE);
        $vehicule = $this->makeVehiculeAvecEquipe();
        $anciensMembres = $vehicule->equipe->membres->pluck('livreur_id', 'role');
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $this->makeProduit());
        $commande = $this->validerChargementComplet($commande, $ligne);

        $this->supprimerEquipe($vehicule);
        $this->encaisserIntegralement($commande);

        $this->assertEquals([
            $anciensMembres['chauffeur'] => 400.0,
            $anciensMembres['convoyeur'] => 200.0,
        ], $this->partsEquipe($commande));
    }

    public function test_equipe_remplacee_apres_chargement_la_nouvelle_equipe_ne_recoit_rien(): void
    {
        Parametre::setDeclencheurCommissionVente($this->org->id, DeclencheurCommissionVente::FACTURE_ENCAISSEE);
        $vehicule = $this->makeVehiculeAvecEquipe();
        $chauffeurInitial = $vehicule->equipe->membres->firstWhere('role', 'chauffeur')->livreur_id;
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $this->makeProduit());
        $commande = $this->validerChargementComplet($commande, $ligne);

        $this->supprimerEquipe($vehicule);
        $nouveauLivreur = $this->creerNouvelleEquipe($vehicule);
        $this->encaisserIntegralement($commande);

        $parts = $this->partsEquipe($commande);
        $this->assertSame(400.0, $parts[$chauffeurInitial]);
        $this->assertArrayNotHasKey($nouveauLivreur->id, $parts);
    }

    public function test_commande_sans_equipe_figee_garde_l_equipe_actuelle_du_vehicule(): void
    {
        Parametre::setDeclencheurCommissionVente($this->org->id, DeclencheurCommissionVente::FACTURE_ENCAISSEE);
        $vehicule = $this->makeVehiculeAvecEquipe();
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $this->makeProduit());
        $commande = $this->validerChargementComplet($commande, $ligne);
        // Commande chargée avant COMM-023 : aucune équipe figée.
        $commande->update(['equipe_livraison_id' => null]);

        $this->supprimerEquipe($vehicule);
        $nouveauLivreur = $this->creerNouvelleEquipe($vehicule);
        $this->encaisserIntegralement($commande);

        $this->assertEquals([$nouveauLivreur->id => 600.0], $this->partsEquipe($commande));
    }

    /**
     * Régularisation de VTE-231026-150 (27/10/2026) : commande chargée avant COMM-023, équipe
     * supprimée avant le calcul → commission Livreurs partielle. Renseigner l'équipe qui a chargé
     * puis relancer depuis la fiche commande génère sa part, à la date d'origine.
     */
    public function test_regularisation_en_renseignant_l_equipe_qui_a_charge_puis_relance(): void
    {
        Parametre::setDeclencheurCommissionVente($this->org->id, DeclencheurCommissionVente::FACTURE_ENCAISSEE);
        $vehicule = $this->makeVehiculeAvecEquipe();
        $chauffeurInitial = $vehicule->equipe->membres->firstWhere('role', 'chauffeur')->livreur_id;
        ['commande' => $commande, 'ligne' => $ligne] = $this->creerCommandeAvecLigne($vehicule, $this->makeProduit());
        $commande = $this->validerChargementComplet($commande, $ligne);
        $equipeQuiACharge = $commande->equipe_livraison_id;
        $commande->update(['equipe_livraison_id' => null]);

        $this->supprimerEquipe($vehicule);
        $this->encaisserIntegralement($commande);
        $this->assertDatabaseMissing('commission_enveloppes', [
            'source_id' => $commande->id,
            'cible_type' => CommissionCibleType::CODE_EQUIPE_LIVRAISON,
        ]);
        $nouveauLivreur = $this->creerNouvelleEquipe($vehicule);
        $earnedAtOrigine = CommissionEnveloppe::where('source_id', $commande->id)->min('earned_at');

        $this->travelTo(now()->addDays(4));
        CommandeVente::whereKey($commande->id)->update(['equipe_livraison_id' => $equipeQuiACharge]);
        $this->actingAs($this->user)
            ->post(route('ventes.commissions.relancer', $commande))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $parts = $this->partsEquipe($commande);
        $this->assertSame(400.0, $parts[$chauffeurInitial]);
        $this->assertArrayNotHasKey($nouveauLivreur->id, $parts);
        $this->assertEquals(
            $earnedAtOrigine,
            CommissionEnveloppe::where('source_id', $commande->id)
                ->where('cible_type', CommissionCibleType::CODE_EQUIPE_LIVRAISON)
                ->value('earned_at'),
        );
    }
}
