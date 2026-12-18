<?php

namespace Tests\Feature\Stock;

use App\Enums\NatureOperation;
use App\Enums\StatutCommandeVente;
use App\Models\CommandeVente;
use App\Models\CommandeVenteLigne;
use App\Models\EcartSaisie;
use App\Models\MouvementStock;
use App\Models\Site;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\CommandeVenteService;
use App\Support\Stock\SaisieQuantites;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\HasProduitVariante;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Saisie des quantités d'une vente au chargement et à la réception (ADR 0074) : chaque quantité est
 * saisie (0 accepté), tout écart a un motif et le statut est revérifié sous verrou.
 */
class SaisieQuantitesVenteTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, HasProduitVariante, RefreshDatabase;

    private const CHARGEMENT = ['quantite_chargee', 'type_ecart', 'commentaire_ecart'];

    private const RECEPTION = ['quantite_livree', 'type_ecart_reception', 'commentaire_ecart_reception'];

    private Site $site;

    /** @var array<int, string> */
    private array $varianteIds = [];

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

        foreach (['Pack', 'Bidon'] as $nom) {
            $variante = $this->makeProduitAvecVariante($this->org, ['nom' => $nom], ['prix_vente' => 2000, 'prix_usine' => 1500])
                ->variantePrincipale()->first();
            VarianteStock::create([
                'organization_id' => $this->org->id,
                'produit_variante_id' => $variante->id,
                'site_id' => $this->site->id,
                'qte_stock' => 100,
            ]);
            $this->varianteIds[] = $variante->id;
        }

        $this->actingAs($this->user);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** Vente de deux articles, 10 demandés chacun, en cours de chargement ; réception explicite. */
    private function enChargement(): CommandeVente
    {
        $commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->site->id,
            'vehicule_id' => Vehicule::factory()->create(['organization_id' => $this->org->id, 'capacite_packs' => 100])->id,
            'nature_operation' => NatureOperation::DISTRIBUTION_CLIENT,
            'statut' => StatutCommandeVente::CHARGEMENT_EN_COURS,
            'total_commande' => 40000,
        ]);
        foreach ($this->varianteIds as $varianteId) {
            $commande->lignes()->create([
                'variante_id' => $varianteId,
                'quantite_demandee' => 10,
                'prix_usine_snapshot' => 1500,
                'prix_vente_snapshot' => 2000,
                'total_ligne' => 20000,
            ]);
        }

        return $commande->fresh();
    }

    private function enLivraison(): CommandeVente
    {
        $commande = $this->enChargement();
        CommandeVenteService::validerChargement($commande, $this->saisie($commande, self::CHARGEMENT, [10, 10]));

        return $commande->fresh();
    }

    /** @return array{0: CommandeVente, 1: array<int, string>} commande à l'étape et ses trois champs */
    private function aLEtape(string $etape): array
    {
        return $etape === 'chargement'
            ? [$this->enChargement(), self::CHARGEMENT]
            : [$this->enLivraison(), self::RECEPTION];
    }

    /** @return array<int, CommandeVenteLigne> lignes dans l'ordre Pack, Bidon */
    private function lignes(CommandeVente $commande): array
    {
        $parVariante = $commande->lignes()->get()->keyBy('variante_id');

        return array_map(fn (string $id) => $parVariante[$id], $this->varianteIds);
    }

    /**
     * @param  array<int, string>  $champs
     * @param  array<int, int|null>  $quantites
     * @return array<int, array<string, mixed>>
     */
    private function saisie(CommandeVente $commande, array $champs, array $quantites, ?string $motif = null): array
    {
        $lignes = $this->lignes($commande);

        return array_map(fn (int $i) => [
            'id' => $lignes[$i]->id,
            $champs[0] => $quantites[$i],
            $champs[1] => 'conforme',
            $champs[2] => $motif,
        ], array_keys($quantites));
    }

    private function poster(CommandeVente $commande, array $lignes): TestResponse
    {
        return $this->post(route('ventes.statut.avancer', $commande), ['lignes' => $lignes]);
    }

    /** Toute la trace en base que l'étape aurait pu laisser. */
    private function etat(CommandeVente $commande): array
    {
        $commande = $commande->fresh();

        return [
            $commande->statut,
            (float) $commande->total_commande,
            $commande->lignes()->orderBy('id')->get(['quantite_chargee', 'quantite_livree', 'commentaire_ecart', 'commentaire_ecart_reception', 'total_ligne'])->toArray(),
            VarianteStock::orderBy('id')->pluck('qte_stock')->all(),
            MouvementStock::count(),
            $commande->activites()->count(),
            EcartSaisie::where('statut', EcartSaisie::STATUT_ACTIF)->count(),
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function etapes(): array
    {
        return ['chargement' => ['chargement'], 'réception' => ['reception']];
    }

    // ── Quantité obligatoire ──────────────────────────────────────────────────

    #[DataProvider('etapes')]
    public function test_une_saisie_absente_partielle_ou_vide_est_refusee_sans_rien_enregistrer(string $etape): void
    {
        [$commande, $champs] = $this->aLEtape($etape);
        $avant = $this->etat($commande);
        $sansCle = $this->saisie($commande, $champs, [10, 10]);
        unset($sansCle[1][$champs[0]]);

        foreach ([
            'aucune ligne' => [],
            'une seule ligne' => $this->saisie($commande, $champs, [10]),
            'quantité vide' => $this->saisie($commande, $champs, [10, null], 'Motif'),
            'quantité absente' => $sansCle,
        ] as $cas => $saisie) {
            $this->poster($commande, $saisie)->assertSessionHasErrors('statut');
            $this->assertEquals($avant, $this->etat($commande), $cas);
        }
    }

    public function test_une_quantite_negative_ou_un_type_inconnu_est_refuse(): void
    {
        $commande = $this->enChargement();
        $negative = $this->saisie($commande, self::CHARGEMENT, [-1, 10], 'Motif');
        $inconnu = $this->saisie($commande, self::CHARGEMENT, [10, 10]);
        $inconnu[0]['type_ecart'] = 'inexistant';

        $this->poster($commande, $negative)->assertSessionHasErrors('lignes.0.quantite_chargee');
        $this->poster($commande, $inconnu)->assertSessionHasErrors('lignes.0.type_ecart');

        $this->assertSame(StatutCommandeVente::CHARGEMENT_EN_COURS, $commande->fresh()->statut);
    }

    // ── Motif d'un écart ──────────────────────────────────────────────────────

    #[DataProvider('etapes')]
    public function test_un_ecart_sans_motif_est_refuse_sans_rien_enregistrer(string $etape): void
    {
        [$commande, $champs] = $this->aLEtape($etape);
        $avant = $this->etat($commande);

        // Un surplus exige aussi un motif à la réception (ADR 0081, D2 révisée le 17/12/2026).
        $cas = [[0, null, '-10'], [9, '   ', '-1'], [11, null, '+1']];

        foreach ($cas as [$quantite, $motif, $ecart]) {
            $this->poster($commande, $this->saisie($commande, $champs, [10, $quantite], $motif))
                ->assertSessionHasErrors(['statut' => "« Bidon » : indiquez le motif de l'écart ({$ecart})."]);
            $this->assertEquals($avant, $this->etat($commande));
        }
    }

    /**
     * ADR 0081, D2 révisée le 17/12/2026 : le client peut accepter plus que le chargé ; l'ancien
     * écran (motif libre → « Autre ») est accepté, le surplus est facturé et sort du stock.
     */
    public function test_la_reception_d_une_vente_accepte_un_surplus_motive(): void
    {
        $commande = $this->enLivraison();

        $this->poster($commande, $this->saisie($commande, self::RECEPTION, [10, 11], 'Ajout du client'))
            ->assertSessionHasNoErrors();

        [, $bidon] = $this->lignes($commande);
        $this->assertSame(11, $bidon->quantite_livree);
        $this->assertSame(StatutCommandeVente::LIVREE, $commande->fresh()->statut);
        $this->assertSame(
            [90, 89],
            array_map(fn (string $id) => (int) VarianteStock::where('produit_variante_id', $id)->value('qte_stock'), $this->varianteIds),
        );
    }

    #[DataProvider('etapes')]
    public function test_une_quantite_nulle_motivee_est_une_vraie_valeur(string $etape): void
    {
        [$commande, $champs] = $this->aLEtape($etape);

        $this->poster($commande, $this->saisie($commande, $champs, [10, 0], ' Rien '))->assertSessionHasNoErrors();

        [, $bidon] = $this->lignes($commande);
        $this->assertSame(0, $bidon->{$champs[0]});
        $this->assertSame('Rien', $bidon->{$champs[2]});
        $this->assertEquals(0, $bidon->total_ligne);
        $this->assertEquals(20000, $commande->fresh()->total_commande);
        $this->assertSame(
            $etape === 'chargement' ? StatutCommandeVente::LIVRAISON_EN_COURS : StatutCommandeVente::LIVREE,
            $commande->fresh()->statut,
        );
    }

    #[DataProvider('etapes')]
    public function test_une_saisie_conforme_n_exige_aucun_motif(string $etape): void
    {
        [$commande, $champs] = $this->aLEtape($etape);

        $this->poster($commande, $this->saisie($commande, $champs, [10, 10]))->assertSessionHasNoErrors();

        $this->assertNull($this->lignes($commande)[0]->{$champs[2]});
        $this->assertEquals(40000, $commande->fresh()->total_commande);
    }

    /** La réception d'une vente ne réajuste jamais le stock : il est sorti au chargement. */
    public function test_un_ecart_de_reception_motive_ne_touche_pas_au_stock(): void
    {
        $commande = $this->enLivraison();
        $stock = VarianteStock::orderBy('id')->pluck('qte_stock')->all();

        $this->poster($commande, $this->saisie($commande, self::RECEPTION, [8, 10], 'Refusés'))->assertSessionHasNoErrors();

        $this->assertSame([90, 90], $stock);
        $this->assertSame($stock, VarianteStock::orderBy('id')->pluck('qte_stock')->all());
        $this->assertSame(2, MouvementStock::count());
        $this->assertEquals(36000, $commande->fresh()->total_commande);
    }

    /** Écart de réception = livré + retourné − chargé : un retour n'est pas un manquant. */
    public function test_un_retour_est_deduit_de_l_ecart_de_reception(): void
    {
        $commande = $this->enLivraison();
        $this->lignes($commande)[0]->update(['quantite_retournee' => 4]);

        $this->poster($commande, $this->saisie($commande, self::RECEPTION, [6, 10]))->assertSessionHasNoErrors();

        $this->assertSame(StatutCommandeVente::LIVREE, $commande->fresh()->statut);
    }

    // ── Double soumission et concurrence ──────────────────────────────────────

    /** Avant l'ADR 0074, ce second envoi validait la réception sans aucune quantité. */
    public function test_renvoyer_le_chargement_ne_valide_pas_la_reception(): void
    {
        $commande = $this->enChargement();
        $saisie = $this->saisie($commande, self::CHARGEMENT, [10, 10]);

        $this->poster($commande, $saisie)->assertSessionHasNoErrors();
        $avant = $this->etat($commande);

        $this->poster($commande, $saisie)
            ->assertSessionHasErrors(['statut' => SaisieQuantites::MESSAGE_ETAPE_CHANGEE]);

        $this->assertEquals($avant, $this->etat($commande));
        $this->assertSame(StatutCommandeVente::LIVRAISON_EN_COURS, $commande->fresh()->statut);
    }

    /** Deux requêtes ont lu la commande avant la première validation : la seconde est refusée. */
    public function test_deux_chargements_concurrents_ne_gardent_que_le_premier(): void
    {
        $premiere = $this->enChargement();
        $seconde = $premiere->fresh();

        CommandeVenteService::validerChargement($premiere, $this->saisie($premiere, self::CHARGEMENT, [10, 10]));
        $avant = $this->etat($premiere);

        $this->assertEtapeChangee(fn () => CommandeVenteService::validerChargement(
            $seconde,
            $this->saisie($seconde, self::CHARGEMENT, [7, 10], 'Concurrent'),
        ));
        $this->assertEquals($avant, $this->etat($premiere));
    }

    public function test_deux_receptions_concurrentes_ne_gardent_que_la_premiere(): void
    {
        $premiere = $this->enLivraison();
        $seconde = $premiere->fresh();

        CommandeVenteService::validerReception($premiere, $this->saisie($premiere, self::RECEPTION, [10, 10]));
        $avant = $this->etat($premiere);

        $this->assertEtapeChangee(fn () => CommandeVenteService::validerReception(
            $seconde,
            $this->saisie($seconde, self::RECEPTION, [7, 10], 'Concurrent'),
        ));
        $this->assertEquals($avant, $this->etat($premiere));
    }

    public function test_une_commande_annulee_entre_temps_ne_se_charge_plus(): void
    {
        $commande = $this->enChargement();
        CommandeVente::whereKey($commande->id)->update(['statut' => StatutCommandeVente::ANNULEE->value]);

        $this->assertEtapeChangee(fn () => CommandeVenteService::validerChargement(
            $commande,
            $this->saisie($commande, self::CHARGEMENT, [10, 10]),
        ));

        $this->assertSame(StatutCommandeVente::ANNULEE, $commande->fresh()->statut);
        $this->assertSame(0, MouvementStock::count());
    }

    private function assertEtapeChangee(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('L\'étape aurait dû être refusée.');
        } catch (ValidationException $e) {
            $this->assertSame(['statut' => [SaisieQuantites::MESSAGE_ETAPE_CHANGEE]], $e->errors());
        }
    }
}
