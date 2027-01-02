<?php

namespace Tests\Feature\Stock;

use App\Enums\NatureOperation;
use App\Enums\StatutCommandeVente;
use App\Enums\TypeEcartLogistique;
use App\Models\CommandeVente;
use App\Models\CommandeVenteLigne;
use App\Models\EcartSaisie;
use App\Models\MouvementStock;
use App\Models\Site;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\CommandeVenteService;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\SensEcart;
use App\Support\Stock\Ecarts\TraitementEcart;
use App\Support\Stock\SaisieQuantites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\HasProduitVariante;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Écarts du chargement et de la réception d'une vente branchés sur la qualification et le journal
 * (ADR 0081, lot 2) : sens calculé, répartition entre motifs, plafonds, journal écrit avec l'étape.
 */
class EcartsVenteTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, HasProduitVariante, RefreshDatabase;

    private Site $site;

    private string $varianteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initOrgAndUser(['ventes.read', 'ventes.valider_chargement', 'ventes.valider_reception']);

        $this->site = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Agence',
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
        $this->user->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        $this->varianteId = $this->makeProduitAvecVariante($this->org, ['nom' => 'Pack'], ['prix_vente' => 2000, 'prix_usine' => 1500])
            ->variantePrincipale()->first()->id;
        VarianteStock::create([
            'organization_id' => $this->org->id,
            'produit_variante_id' => $this->varianteId,
            'site_id' => $this->site->id,
            'qte_stock' => 1000,
        ]);

        $this->actingAs($this->user);
    }

    // ── Chargement ────────────────────────────────────────────────────────────

    public function test_le_chargement_qualifie_l_ecart_par_un_seul_motif_et_l_ecrit_au_journal(): void
    {
        $commande = $this->enChargement(540);

        $this->poster($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => 530,
            'type_ecart' => 'surplus', // falsifié : jamais cru
            'ecarts' => [
                ['motif' => 'capacite_vehicule', 'quantite' => 10, 'commentaire' => 'Camion plein'],
            ],
        ]])->assertSessionHasNoErrors();

        $ligne = $this->ligne($commande);
        $this->assertSame(StatutCommandeVente::LIVRAISON_EN_COURS, $commande->fresh()->statut);
        $this->assertSame(TypeEcartLogistique::MANQUANT, $ligne->type_ecart);
        $this->assertSame('Capacité du véhicule 10 (Camion plein)', $ligne->commentaire_ecart);

        $saisie = EcartSaisie::sole();
        $this->assertSame(EtapeEcart::CHARGEMENT_VENTE, $saisie->etape);
        $this->assertSame(SensEcart::MANQUANT, $saisie->sens);
        $this->assertSame([540, 530, -10], [$saisie->quantite_reference, $saisie->quantite_saisie, $saisie->ecart]);
        $this->assertSame($this->site->id, $saisie->site_id);
        $this->assertSame($commande->vehicule_id, $saisie->vehicule_id);
        $this->assertSame($this->user->id, $saisie->auteur_id);
        $this->assertSame(
            [[MotifEcart::CAPACITE_VEHICULE, 10, TraitementEcart::DOCUMENTE]],
            $saisie->repartitions->map(fn ($p) => [$p->motif, $p->quantite, $p->traitement])->all(),
        );
    }

    /** D8 révisée le 20/12/2026 : un seul motif choisi par ligne, refusé même s'il couvre l'écart. */
    public function test_le_chargement_refuse_plusieurs_motifs_sur_une_ligne(): void
    {
        $commande = $this->enChargement(540);

        $this->poster($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => 530,
            'ecarts' => [
                ['motif' => 'casse', 'quantite' => 4],
                ['motif' => 'capacite_vehicule', 'quantite' => 6, 'commentaire' => 'Camion plein'],
            ],
        ]])->assertSessionHasErrors(['lignes.0.ecarts' => 'Un seul motif par ligne : choisissez le motif de l\'écart dans la liste.']);

        $this->assertSame(StatutCommandeVente::CHARGEMENT_EN_COURS, $commande->fresh()->statut);
        $this->assertSame(0, EcartSaisie::count());
    }

    /** Le service refuse aussi plusieurs motifs : aucun appelant ne contourne la règle D8. */
    public function test_le_service_refuse_plusieurs_motifs_meme_sans_la_validation_http(): void
    {
        $commande = $this->enChargement(540);

        $this->assertRefus(
            fn () => CommandeVenteService::validerChargement($commande, [[
                'id' => $this->ligne($commande)->id,
                'quantite_chargee' => 530,
                'ecarts' => [['motif' => 'casse', 'quantite' => 4], ['motif' => 'perte', 'quantite' => 6]],
            ]]),
            '« Pack » : un seul motif par ligne ; choisissez le motif de l\'écart dans la liste.',
        );
        $this->assertSame(0, EcartSaisie::count());
    }

    /** Précommande : la part « Non préparé » posée par le serveur s'ajoute au seul motif choisi. */
    public function test_une_precommande_garde_la_part_non_preparee_avec_le_motif_choisi(): void
    {
        $commande = $this->enChargement(540, ['est_precommande' => true]);
        $this->ligne($commande)->update(['quantite_preparee' => 500]);

        $this->poster($commande->fresh(), [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => 490,
            'ecarts' => [['motif' => 'casse', 'quantite' => 10]],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(
            [[MotifEcart::NON_PREPARE_PRECOMMANDE, 40], [MotifEcart::CASSE, 10]],
            EcartSaisie::sole()->repartitions->map(fn ($p) => [$p->motif, $p->quantite])->all(),
        );
    }

    public function test_un_chargement_conforme_est_journalise_sans_motif(): void
    {
        $commande = $this->enChargement(540);

        $this->poster($commande, [['id' => $this->ligne($commande)->id, 'quantite_chargee' => 540, 'ecarts' => []]])
            ->assertSessionHasNoErrors();

        $this->assertSame(TypeEcartLogistique::CONFORME, $this->ligne($commande)->type_ecart);
        $this->assertSame(SensEcart::CONFORME, EcartSaisie::sole()->sens);
        $this->assertCount(0, EcartSaisie::sole()->repartitions);
    }

    /** @return array<string, array{0: int, 1: list<array<string, mixed>>, 2: string}> */
    public static function repartitionsRefusees(): array
    {
        return [
            'motifs qui ne couvrent pas l\'écart' => [530, [['motif' => 'casse', 'quantite' => 4]], '« Pack » : les motifs couvrent 4 sur un écart de -10.'],
            'motif d\'une autre étape' => [530, [['motif' => 'refus_client', 'quantite' => 10]], '« Pack » : le motif « Refus du client » n\'est pas possible pour un Manquant (Chargement d\'une vente).'],
            'motif d\'un autre sens' => [545, [['motif' => 'casse', 'quantite' => 5]], '« Pack » : le motif « Casse » n\'est pas possible pour un Surplus (Chargement d\'une vente).'],
            'motif posé par le serveur' => [530, [['motif' => 'non_prepare_precommande', 'quantite' => 10]], '« Pack » : le motif « Non préparé (précommande) » est fixé par le serveur.'],
            'quantité négative' => [530, [['motif' => 'casse', 'quantite' => -10]], '« Pack » : la quantité du motif « Casse » doit être un nombre entier positif.'],
            'motif inconnu' => [530, [['motif' => 'vol_organise', 'quantite' => 10]], '« Pack » : motif d\'écart inconnu.'],
        ];
    }

    /** @param list<array<string, mixed>> $ecarts */
    #[DataProvider('repartitionsRefusees')]
    public function test_une_repartition_invalide_est_refusee_sans_rien_enregistrer(int $chargee, array $ecarts, string $message): void
    {
        $commande = $this->enChargement(540);

        $this->poster($commande, [['id' => $this->ligne($commande)->id, 'quantite_chargee' => $chargee, 'ecarts' => $ecarts]])
            ->assertSessionHasErrors(['statut' => $message]);

        $this->assertSame(StatutCommandeVente::CHARGEMENT_EN_COURS, $commande->fresh()->statut);
        $this->assertNull($this->ligne($commande)->quantite_chargee);
        $this->assertSame(0, EcartSaisie::count());
        $this->assertSame(0, MouvementStock::count());
    }

    /** ECLOG-006 : 540 demandés, 500 préparés, 490 chargés → 40 posés par le serveur + 10 à qualifier. */
    public function test_la_part_non_preparee_d_une_precommande_est_posee_par_le_serveur(): void
    {
        $commande = $this->enChargement(540, ['est_precommande' => true]);
        $this->ligne($commande)->update(['quantite_preparee' => 500]);

        CommandeVenteService::validerChargement($commande->fresh(), [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => 490,
            'ecarts' => [['motif' => 'casse', 'quantite' => 10]],
        ]]);

        $this->assertSame(
            [[MotifEcart::NON_PREPARE_PRECOMMANDE, 40], [MotifEcart::CASSE, 10]],
            EcartSaisie::sole()->repartitions->map(fn ($p) => [$p->motif, $p->quantite])->all(),
        );
    }

    public function test_une_precommande_ne_se_charge_pas_au_dela_du_prepare(): void
    {
        $commande = $this->enChargement(540, ['est_precommande' => true]);
        $this->ligne($commande)->update(['quantite_preparee' => 500]);

        $this->assertRefus(
            fn () => CommandeVenteService::validerChargement($commande->fresh(), [['id' => $this->ligne($commande)->id, 'quantite_chargee' => 510, 'ecarts' => []]]),
            '« Pack » : 510 saisis, mais au plus 500 sont possibles.',
        );
        $this->assertSame(0, EcartSaisie::count());
    }

    /** Ancien écran : le type n'est pas cru, le motif libre devient une part « Autre ». */
    public function test_l_ancienne_saisie_reste_acceptee(): void
    {
        $commande = $this->enChargement(540);

        $this->poster($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => 535,
            'type_ecart' => 'conforme',
            'commentaire_ecart' => 'Rupture au dépôt',
        ]])->assertSessionHasNoErrors();

        $ligne = $this->ligne($commande);
        $this->assertSame(TypeEcartLogistique::MANQUANT, $ligne->type_ecart);
        $this->assertSame('Rupture au dépôt', $ligne->commentaire_ecart);
        $part = EcartSaisie::sole()->repartitions->sole();
        $this->assertSame([MotifEcart::AUTRE, 5, 'Rupture au dépôt'], [$part->motif, $part->quantite, $part->commentaire]);
    }

    // ── Réception ─────────────────────────────────────────────────────────────

    public function test_la_reception_est_journalisee_avec_son_motif(): void
    {
        $commande = $this->enLivraison(100);

        $this->poster($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_livree' => 92,
            'ecarts' => [['motif' => 'refus_client', 'quantite' => 8]],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(StatutCommandeVente::LIVREE, $commande->fresh()->statut);
        $this->assertSame(TypeEcartLogistique::MANQUANT, $this->ligne($commande)->type_ecart_reception);
        // Facture sur l'accepté en bon état (D1) : 92 × 2000.
        $this->assertEquals(184000, $commande->fresh()->total_commande);

        $reception = EcartSaisie::where('etape', EtapeEcart::RECEPTION_VENTE->value)->sole();
        $this->assertSame([100, 92, -8], [$reception->quantite_reference, $reception->quantite_saisie, $reception->ecart]);
        $this->assertSame([MotifEcart::REFUS_CLIENT], $reception->repartitions->pluck('motif')->all());
        $this->assertSame(2, EcartSaisie::count());
    }

    /**
     * D2 révisée le 17/12/2026 : 500 chargés, 600 trouvés chez le client et acceptés. Facture sur
     * 600, surplus journalisé et sorti du stock du site, rattaché à la ligne.
     */
    public function test_un_surplus_accepte_par_le_client_est_facture_et_sort_du_stock(): void
    {
        $commande = $this->enLivraison(500);

        $this->poster($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_livree' => 600,
            'ecarts' => [['motif' => 'erreur_chargement', 'quantite' => 100, 'commentaire' => 'Palette en plus']],
        ]])->assertSessionHasNoErrors();

        $ligne = $this->ligne($commande);
        $this->assertSame(StatutCommandeVente::LIVREE, $commande->fresh()->statut);
        $this->assertSame(600, $ligne->quantite_livree);
        $this->assertSame(TypeEcartLogistique::SURPLUS, $ligne->type_ecart_reception);
        $this->assertEquals(1200000, $commande->fresh()->total_commande);

        $reception = EcartSaisie::where('etape', EtapeEcart::RECEPTION_VENTE->value)->sole();
        $this->assertSame([500, 600, 100, SensEcart::SURPLUS], [$reception->quantite_reference, $reception->quantite_saisie, $reception->ecart, $reception->sens]);
        $part = $reception->repartitions->sole();
        $this->assertSame([MotifEcart::ERREUR_CHARGEMENT, 100, TraitementEcart::DOCUMENTE, false], [$part->motif, $part->quantite, $part->traitement, (bool) $part->inventaire_a_faire]);

        // 1000 − 500 au chargement − 100 à la réception, sur la même ligne.
        $this->assertSame(400, (int) VarianteStock::value('qte_stock'));
        $this->assertSame(
            [[500, 0], [100, 1]],
            MouvementStock::where('source_type', CommandeVenteLigne::class)->where('source_id', $ligne->id)->where('type', 'sortie')
                ->orderBy('occurrence')->get()->map(fn ($m) => [$m->quantite, $m->occurrence])->all(),
        );
    }

    /** @return array<string, array{0: list<array<string, mixed>>, 1: string}> */
    public static function surplusRefuses(): array
    {
        return [
            'sans motif' => [[], '« Pack » : indiquez le motif de l\'écart (+100).'],
            'motif d\'un manquant' => [[['motif' => 'refus_client', 'quantite' => 100]], '« Pack » : le motif « Refus du client » n\'est pas possible pour un Surplus (Réception d\'une vente).'],
            'motifs qui ne couvrent pas le surplus' => [[['motif' => 'erreur_comptage', 'quantite' => 40]], '« Pack » : les motifs couvrent 40 sur un écart de +100.'],
        ];
    }

    /** @param list<array<string, mixed>> $ecarts */
    #[DataProvider('surplusRefuses')]
    public function test_un_surplus_sans_motif_valable_est_refuse_sans_rien_enregistrer(array $ecarts, string $message): void
    {
        $commande = $this->enLivraison(500);

        $this->poster($commande, [['id' => $this->ligne($commande)->id, 'quantite_livree' => 600, 'ecarts' => $ecarts]])
            ->assertSessionHasErrors(['statut' => $message]);

        $this->assertSame(StatutCommandeVente::LIVRAISON_EN_COURS, $commande->fresh()->statut);
        $this->assertNull($this->ligne($commande)->quantite_livree);
        $this->assertSame(1, EcartSaisie::count());
        $this->assertSame(500, (int) VarianteStock::value('qte_stock'));
    }

    /** Même contrôle de disponibilité qu'au chargement : jamais de sortie sur un stock absent. */
    public function test_un_surplus_au_dela_du_stock_disponible_est_refuse(): void
    {
        $commande = $this->enLivraison(500);
        VarianteStock::query()->update(['qte_stock' => 40]);

        $this->poster($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_livree' => 600,
            'ecarts' => [['motif' => 'erreur_chargement', 'quantite' => 100]],
        ]])->assertSessionHasErrors(['statut' => 'Stock insuffisant pour « Pack » : 100 demandés, 40 disponibles.']);

        $this->assertSame(StatutCommandeVente::LIVRAISON_EN_COURS, $commande->fresh()->statut);
        $this->assertSame(1, EcartSaisie::count());
        $this->assertSame(40, (int) VarianteStock::value('qte_stock'));
        $this->assertEquals(1000000, $commande->fresh()->total_commande);
    }

    /** L'annulation exceptionnelle réintègre la sortie du chargement et celle du surplus. */
    public function test_l_annulation_exceptionnelle_reintegre_aussi_le_surplus(): void
    {
        $commande = $this->enLivraison(500);
        CommandeVenteService::validerReception($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_livree' => 600,
            'ecarts' => [['motif' => 'erreur_comptage', 'quantite' => 100]],
        ]]);
        $this->assertSame(400, (int) VarianteStock::value('qte_stock'));

        DB::transaction(fn () => CommandeVenteService::annulerPourErreurSaisie($commande->fresh(), 'Commande saisie deux fois'));

        $this->assertSame(1000, (int) VarianteStock::value('qte_stock'));
    }

    public function test_une_casse_declaree_sans_ecart_a_la_reception_est_refusee(): void
    {
        $commande = $this->enLivraison(100);

        $this->poster($commande, [[
            'id' => $this->ligne($commande)->id,
            'quantite_livree' => 100,
            'type_ecart_reception' => 'casse',
            'commentaire_ecart_reception' => 'Deux packs écrasés',
        ]])->assertSessionHasErrors('statut');

        $this->assertSame(StatutCommandeVente::LIVRAISON_EN_COURS, $commande->fresh()->statut);
    }

    // ── Concurrence et annulation ─────────────────────────────────────────────

    /** Deux requêtes ont lu la commande avant la première validation : une seule saisie, une seule sortie. */
    public function test_deux_chargements_simultanes_ne_laissent_qu_une_saisie_et_une_sortie(): void
    {
        $premiere = $this->enChargement(100);
        $seconde = $premiere->fresh();

        CommandeVenteService::validerChargement($premiere, [['id' => $this->ligne($premiere)->id, 'quantite_chargee' => 100, 'ecarts' => []]]);

        $this->assertRefus(
            fn () => CommandeVenteService::validerChargement($seconde, [[
                'id' => $this->ligne($seconde)->id,
                'quantite_chargee' => 90,
                'ecarts' => [['motif' => 'casse', 'quantite' => 10]],
            ]]),
            SaisieQuantites::MESSAGE_ETAPE_CHANGEE,
        );

        $this->assertSame(1, EcartSaisie::count());
        $this->assertSame(SensEcart::CONFORME, EcartSaisie::sole()->sens);
        $this->assertSame(1, MouvementStock::count());
        $this->assertSame(900, (int) VarianteStock::value('qte_stock'));
    }

    public function test_deux_receptions_simultanees_ne_laissent_qu_une_saisie(): void
    {
        $premiere = $this->enLivraison(100);
        $seconde = $premiere->fresh();

        CommandeVenteService::validerReception($premiere, [['id' => $this->ligne($premiere)->id, 'quantite_livree' => 100, 'ecarts' => []]]);

        $this->assertRefus(
            fn () => CommandeVenteService::validerReception($seconde, [[
                'id' => $this->ligne($seconde)->id,
                'quantite_livree' => 95,
                'ecarts' => [['motif' => 'refus_client', 'quantite' => 5]],
            ]]),
            SaisieQuantites::MESSAGE_ETAPE_CHANGEE,
        );

        $this->assertSame(1, EcartSaisie::where('etape', EtapeEcart::RECEPTION_VENTE->value)->count());
    }

    /** JOURNAL-003 : l'annulation pour erreur de saisie annule les saisies, sans les effacer. */
    public function test_l_annulation_exceptionnelle_annule_les_saisies_du_journal(): void
    {
        $commande = $this->enLivraison(100);

        DB::transaction(fn () => CommandeVenteService::annulerPourErreurSaisie($commande->fresh(), 'Commande saisie deux fois'));

        $saisie = EcartSaisie::sole();
        $this->assertSame(EcartSaisie::STATUT_ANNULE, $saisie->statut);
        $this->assertSame('Commande saisie deux fois', $saisie->annulation_motif);
        $this->assertSame($this->user->id, $saisie->annule_par_id);
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $attributs */
    private function enChargement(int $demandee, array $attributs = []): CommandeVente
    {
        $commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->site->id,
            'vehicule_id' => Vehicule::factory()->create(['organization_id' => $this->org->id, 'capacite_packs' => 1000])->id,
            'nature_operation' => NatureOperation::DISTRIBUTION_CLIENT,
            'statut' => StatutCommandeVente::CHARGEMENT_EN_COURS,
            'total_commande' => $demandee * 2000,
            ...$attributs,
        ]);
        $commande->lignes()->create([
            'variante_id' => $this->varianteId,
            'quantite_demandee' => $demandee,
            'prix_usine_snapshot' => 1500,
            'prix_vente_snapshot' => 2000,
            'total_ligne' => $demandee * 2000,
        ]);

        return $commande->fresh();
    }

    private function enLivraison(int $quantite): CommandeVente
    {
        $commande = $this->enChargement($quantite);
        CommandeVenteService::validerChargement($commande, [['id' => $this->ligne($commande)->id, 'quantite_chargee' => $quantite, 'ecarts' => []]]);

        return $commande->fresh();
    }

    private function ligne(CommandeVente $commande): CommandeVenteLigne
    {
        return $commande->lignes()->sole();
    }

    private function poster(CommandeVente $commande, array $lignes): TestResponse
    {
        return $this->post(route('ventes.statut.avancer', $commande), ['lignes' => $lignes]);
    }

    private function assertRefus(callable $operation, string $message): void
    {
        try {
            $operation();
            $this->fail('L\'étape aurait dû être refusée.');
        } catch (ValidationException $e) {
            $this->assertContains($message, $e->errors()['statut'] ?? []);
        }
    }
}
