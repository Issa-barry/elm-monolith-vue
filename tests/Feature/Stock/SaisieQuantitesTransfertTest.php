<?php

namespace Tests\Feature\Stock;

use App\Enums\StatutTransfert;
use App\Enums\TypeEcartLogistique;
use App\Features\ModuleFeature;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivreur;
use App\Models\Livreur;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\TransfertLogistiqueService;
use App\Support\Stock\SaisieQuantites;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Saisie des quantités d'un transfert au chargement et à la réception, sur le web et par l'API
 * (ADR 0074) : chaque quantité est saisie (0 accepté), tout écart a un motif et le statut est
 * revérifié sous verrou, dans la même transaction que la saisie.
 */
class SaisieQuantitesTransfertTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private Site $source;

    private Site $destination;

    private Vehicule $vehicule;

    private User $admin;

    /** @var array<int, string> */
    private array $varianteIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        Feature::for($this->org)->activate(ModuleFeature::LOGISTIQUE);
        $this->source = $this->site('Source');
        $this->destination = $this->site('Destination');
        $this->vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'livraison_vente' => false,
            'livraison_logistique' => true,
            'is_active' => true,
        ]);

        foreach (['Pack', 'Bidon'] as $nom) {
            $variante = $this->makeProduitAvecVariante($this->org, ['nom' => $nom, 'type' => 'fabricable'])->variantePrincipale()->first();
            foreach ([[$this->source, 100], [$this->destination, 0]] as [$site, $quantite]) {
                VarianteStock::create([
                    'organization_id' => $this->org->id,
                    'produit_variante_id' => $variante->id,
                    'site_id' => $site->id,
                    'qte_stock' => $quantite,
                ]);
            }
            $this->varianteIds[] = $variante->id;
        }

        $this->admin = User::factory()->create(['organization_id' => $this->org->id]);
        $this->admin->assignRole('admin_entreprise');
        $this->admin->sites()->attach($this->destination->id, ['role' => 'employe', 'is_default' => true]);
        $this->actingAs($this->admin);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function site(string $nom): Site
    {
        return Site::create([
            'organization_id' => $this->org->id,
            'nom' => $nom,
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
    }

    /** Transfert de deux articles, 10 demandés chacun, en cours de chargement. */
    private function enChargement(): TransfertLogistique
    {
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->destination->id,
            'vehicule_id' => $this->vehicule->id,
            'statut' => StatutTransfert::CHARGEMENT,
            'created_by' => $this->admin->id,
        ]);
        foreach ($this->varianteIds as $varianteId) {
            TransfertLigne::create([
                'transfert_logistique_id' => $transfert->id,
                'variante_id' => $varianteId,
                'quantite_demandee' => 10,
            ]);
        }

        return $transfert->fresh();
    }

    private function enTransit(): TransfertLogistique
    {
        $transfert = $this->enChargement();
        TransfertLogistiqueService::avancerStatut($transfert, StatutTransfert::CHARGEMENT, $this->chargement($transfert, [10, 10]));

        return $transfert->fresh();
    }

    /** @return array<int, TransfertLigne> lignes dans l'ordre Pack, Bidon */
    private function lignes(TransfertLogistique $transfert): array
    {
        $parVariante = $transfert->lignes()->get()->keyBy('variante_id');

        return array_map(fn (string $id) => $parVariante[$id], $this->varianteIds);
    }

    /** @param  array<int, int|null>  $quantites */
    private function chargement(TransfertLogistique $transfert, array $quantites, ?string $motif = null): array
    {
        $lignes = $this->lignes($transfert);

        return array_map(fn (int $i) => [
            'id' => $lignes[$i]->id,
            'quantite_chargee' => $quantites[$i],
            'motif_ecart_chargement' => $motif,
        ], array_keys($quantites));
    }

    /** @param  array<int, int|null>  $quantites */
    private function reception(TransfertLogistique $transfert, array $quantites, ?string $motif = null): array
    {
        $lignes = $this->lignes($transfert);

        return array_map(fn (int $i) => [
            'id' => $lignes[$i]->id,
            'quantite_recue' => $quantites[$i],
            'ecart_type' => 'conforme',
            'ecart_motif' => $motif,
        ], array_keys($quantites));
    }

    private function poster(TransfertLogistique $transfert, array $lignes): TestResponse
    {
        // Destination affichée envoyée comme le fait l'écran (obligatoire à la réception, ADR 0077).
        return $this->post(route('logistique.statut.avancer', $transfert), [
            'destination_attendue_id' => $transfert->fresh()->site_destination_id,
            'lignes' => $lignes,
        ]);
    }

    /** Toute la trace en base que l'étape aurait pu laisser. */
    private function etat(TransfertLogistique $transfert): array
    {
        return [
            $transfert->fresh()->statut,
            $transfert->lignes()->orderBy('id')->get(['quantite_chargee', 'motif_ecart_chargement', 'quantite_recue', 'ecart_type', 'ecart_motif'])->toArray(),
            VarianteStock::orderBy('id')->pluck('qte_stock')->all(),
            MouvementStock::count(),
            $transfert->activites()->count(),
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function etapes(): array
    {
        return ['chargement' => ['chargement'], 'réception' => ['reception']];
    }

    private function aLEtape(string $etape): TransfertLogistique
    {
        return $etape === 'chargement' ? $this->enChargement() : $this->enTransit();
    }

    // ── Web : quantité obligatoire ────────────────────────────────────────────

    #[DataProvider('etapes')]
    public function test_une_saisie_absente_partielle_ou_vide_est_refusee_sans_rien_enregistrer(string $etape): void
    {
        $transfert = $this->aLEtape($etape);
        $avant = $this->etat($transfert);

        foreach ([
            'aucune ligne' => [],
            'une seule ligne' => $this->{$etape}($transfert, [10]),
            'quantité vide' => $this->{$etape}($transfert, [10, null], 'Motif'),
        ] as $cas => $saisie) {
            $this->poster($transfert, $saisie)->assertSessionHasErrors('statut');
            $this->assertEquals($avant, $this->etat($transfert), $cas);
        }
    }

    /**
     * ADR 0081 (ECLOG-001) : un type inconnu reste refusé ; un type absent ou falsifié est remplacé
     * par le sens calculé à partir des quantités.
     */
    public function test_le_type_d_ecart_est_calcule_par_le_serveur(): void
    {
        $transfert = $this->enTransit();
        $saisie = $this->reception($transfert, [10, 8], 'Deux bidons manquants');

        $saisie[0]['ecart_type'] = 'inexistant';
        $this->poster($transfert, $saisie)->assertSessionHasErrors('lignes.0.ecart_type');
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);

        $saisie[0]['ecart_type'] = null;
        $saisie[1]['ecart_type'] = 'surplus';
        $this->poster($transfert, $saisie)->assertSessionHasNoErrors();

        [$pack, $bidon] = $this->lignes($transfert);
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
        $this->assertSame(TypeEcartLogistique::CONFORME, $pack->ecart_type);
        $this->assertSame(TypeEcartLogistique::MANQUANT, $bidon->ecart_type);
    }

    // ── Web : motif d'un écart ────────────────────────────────────────────────

    #[DataProvider('etapes')]
    public function test_un_ecart_sans_motif_est_refuse_sans_rien_enregistrer(string $etape): void
    {
        $transfert = $this->aLEtape($etape);
        $avant = $this->etat($transfert);

        // Un surplus n'existe qu'au chargement : la réception est bornée au chargé (ADR 0081, D3).
        $cas = [[0, null, '-10'], [9, '   ', '-1'], ...($etape === 'chargement' ? [[11, null, '+1']] : [])];

        foreach ($cas as [$quantite, $motif, $ecart]) {
            $this->poster($transfert, $this->{$etape}($transfert, [10, $quantite], $motif))
                ->assertSessionHasErrors(['statut' => "« Bidon » : indiquez le motif de l'écart ({$ecart})."]);
            $this->assertEquals($avant, $this->etat($transfert));
        }
    }

    public function test_un_chargement_nul_motive_est_une_vraie_valeur(): void
    {
        $transfert = $this->enChargement();

        $this->poster($transfert, $this->chargement($transfert, [10, 0], ' Rupture '))->assertSessionHasNoErrors();

        [, $bidon] = $this->lignes($transfert);
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertSame(0, $bidon->quantite_chargee);
        $this->assertSame('Rupture', $bidon->motif_ecart_chargement);
        $this->assertNull($bidon->ecart_motif);
    }

    /** ECLOG-015 : un transfert ne part jamais vide, même avec un motif ; il n'est pas annulé pour autant. */
    public function test_un_chargement_entierement_nul_est_refuse_sans_rien_enregistrer(): void
    {
        $transfert = $this->enChargement();
        $avant = $this->etat($transfert);

        foreach ([null, 'Rupture', 'Casse'] as $motif) {
            $this->poster($transfert, $this->chargement($transfert, [0, 0], $motif))
                ->assertSessionHasErrors(['statut' => TransfertLogistiqueService::MESSAGE_AUCUNE_MARCHANDISE_CHARGEE]);
            $this->assertEquals($avant, $this->etat($transfert));
        }

        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
        $this->assertDatabaseCount('ecarts_saisies', 0);
    }

    public function test_une_seule_unite_chargee_suffit_au_depart(): void
    {
        $transfert = $this->enChargement();

        $this->poster($transfert, $this->chargement($transfert, [0, 1], 'Rupture'))->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertDatabaseCount('ecarts_saisies', 2);
        $this->assertEquals(199, VarianteStock::where('site_id', $this->source->id)->sum('qte_stock'));
    }

    public function test_une_reception_nulle_motivee_est_une_vraie_valeur(): void
    {
        $transfert = $this->enTransit();

        $this->poster($transfert, $this->reception($transfert, [10, 0], ' Perdus '))->assertSessionHasNoErrors();

        [, $bidon] = $this->lignes($transfert);
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
        $this->assertSame(0, $bidon->quantite_recue);
        $this->assertSame('Perdus', $bidon->ecart_motif);
        $this->assertNull($bidon->motif_ecart_chargement);
        $this->assertEquals(10, VarianteStock::where('site_id', $this->destination->id)->sum('qte_stock'));
    }

    public function test_un_retour_au_site_source_n_est_pas_un_ecart(): void
    {
        $transfert = $this->enTransit();
        $this->lignes($transfert)[0]->update(['quantite_retournee' => 4]);

        $this->poster($transfert, $this->reception($transfert, [6, 10]))->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
    }

    /** Le motif d'une réception invalidée ne justifie jamais l'écart de la suivante. */
    public function test_une_reception_invalidee_ne_preremplit_ni_quantite_ni_motif(): void
    {
        $transfert = $this->enTransit();
        $this->poster($transfert, $this->reception($transfert, [10, 8], 'Ancien motif'))->assertSessionHasNoErrors();
        $this->post(route('logistique.validation-reception.store', $transfert), ['decision' => 'invalider'])->assertSessionHasNoErrors();
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);

        $this->poster($transfert, $this->reception($transfert, [10, null]))->assertSessionHasErrors('statut');
        $this->poster($transfert, $this->reception($transfert, [10, 8]))->assertSessionHasErrors('statut');
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);

        $this->poster($transfert, $this->reception($transfert, [10, 10]))->assertSessionHasNoErrors();
        $this->assertNull($this->lignes($transfert)[1]->ecart_motif);
    }

    // ── Double soumission et concurrence ──────────────────────────────────────

    public function test_renvoyer_le_chargement_ne_touche_pas_a_la_reception(): void
    {
        $transfert = $this->enChargement();
        $saisie = $this->chargement($transfert, [10, 10]);

        $this->poster($transfert, $saisie)->assertSessionHasNoErrors();
        $avant = $this->etat($transfert);

        $this->poster($transfert, $saisie)
            ->assertSessionHasErrors(['statut' => SaisieQuantites::MESSAGE_ETAPE_CHANGEE]);
        $this->assertEquals($avant, $this->etat($transfert));
    }

    /** Deux requêtes ont lu le transfert avant la première validation : la seconde est refusée. */
    #[DataProvider('etapes')]
    public function test_deux_validations_concurrentes_ne_gardent_que_la_premiere(string $etape): void
    {
        $premiere = $this->aLEtape($etape);
        $seconde = $premiere->fresh();
        $attendu = $premiere->statut;

        TransfertLogistiqueService::avancerStatut($premiere, $attendu, $this->{$etape}($premiere, [10, 10]));
        $avant = $this->etat($premiere);

        try {
            TransfertLogistiqueService::avancerStatut($seconde, $attendu, $this->{$etape}($seconde, [7, 10], 'Concurrent'));
            $this->fail('La seconde validation aurait dû être refusée.');
        } catch (ValidationException $e) {
            $this->assertSame(['statut' => [SaisieQuantites::MESSAGE_ETAPE_CHANGEE]], $e->errors());
        }
        $this->assertEquals($avant, $this->etat($premiere));
    }

    /**
     * Le statut change entre la lecture du transfert par la requête et le verrou. Écrit dans la
     * transaction de l'action : un refus par exception annule aussi ce changement, le statut final
     * n'est donc pas vérifié.
     */
    private function changerLeStatutAvantLeVerrou(TransfertLogistique $transfert, StatutTransfert $statut): void
    {
        $fait = false;
        Event::listen(TransactionBeginning::class, function () use (&$fait, $transfert, $statut) {
            if (! $fait) {
                $fait = true;
                DB::table('transferts_logistiques')->where('id', $transfert->id)->update(['statut' => $statut->value]);
            }
        });
    }

    public function test_le_web_refuse_une_etape_changee_avant_le_verrou(): void
    {
        $transfert = $this->enChargement();
        $saisie = $this->chargement($transfert, [10, 10]);
        $this->changerLeStatutAvantLeVerrou($transfert, StatutTransfert::ANNULE);

        $this->poster($transfert, $saisie)
            ->assertSessionHasErrors(['statut' => SaisieQuantites::MESSAGE_ETAPE_CHANGEE]);

        $this->assertNull($this->lignes($transfert)[0]->quantite_chargee);
        $this->assertSame(0, MouvementStock::count());
    }

    // ── API ───────────────────────────────────────────────────────────────────

    private function connecterLivreur(TransfertLogistique $transfert): void
    {
        $equipe = EquipeLivraison::create([
            'organization_id' => $this->org->id,
            'vehicule_id' => $this->vehicule->id,
            'nom' => 'Équipe',
            'is_active' => true,
        ]);
        $transfert->update(['equipe_livraison_id' => $equipe->id]);

        $compte = User::factory()->create(['organization_id' => $this->org->id]);
        $livreur = Livreur::factory()->create(['organization_id' => $this->org->id]);
        Livreur::whereKey($livreur->id)->update(['user_id' => $compte->id]);
        EquipeLivreur::create(['equipe_id' => $equipe->id, 'livreur_id' => $livreur->id, 'role' => 'chauffeur', 'ordre' => 0]);
        Sanctum::actingAs($compte);
    }

    public function test_api_le_depart_exige_le_motif_de_l_ecart(): void
    {
        $transfert = $this->enChargement();
        $this->connecterLivreur($transfert);

        $this->putJson(route('client.logistique.quantites-chargees', $transfert), ['lignes' => $this->chargement($transfert, [10, 8])])->assertOk();
        $this->postJson(route('client.logistique.confirmer-depart', $transfert))
            ->assertStatus(422)
            ->assertJson(['message' => "« Bidon » : indiquez le motif de l'écart (-2)."]);
        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);

        $this->putJson(route('client.logistique.quantites-chargees', $transfert), ['lignes' => $this->chargement($transfert, [10, 8], 'Rupture')])
            ->assertOk();
        $this->postJson(route('client.logistique.confirmer-depart', $transfert))->assertOk();
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertSame('Rupture', $this->lignes($transfert)[1]->motif_ecart_chargement);
    }

    public function test_api_le_depart_est_refuse_quand_rien_n_est_charge(): void
    {
        $transfert = $this->enChargement();
        $this->connecterLivreur($transfert);
        $saisir = fn (array $quantites) => $this->putJson(route('client.logistique.quantites-chargees', $transfert), [
            'lignes' => $this->chargement($transfert, $quantites, 'Rupture'),
        ])->assertOk();

        $saisir([0, 0]);
        $this->postJson(route('client.logistique.confirmer-depart', $transfert))
            ->assertStatus(422)
            ->assertJson(['message' => TransfertLogistiqueService::MESSAGE_AUCUNE_MARCHANDISE_CHARGEE]);
        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
        $this->assertSame(0, MouvementStock::count());

        $saisir([10, 0]);
        $this->postJson(route('client.logistique.confirmer-depart', $transfert))->assertOk();
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
    }

    public function test_api_la_reception_exige_le_motif_de_l_ecart(): void
    {
        $transfert = $this->enTransit();
        $saisir = fn (?string $motif) => $this->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), [
            'lignes' => $this->reception($transfert, [10, 8], $motif),
        ])->assertOk();

        $saisir(null);
        $this->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert))
            ->assertStatus(422)
            ->assertJson(['message' => "« Bidon » : indiquez le motif de l'écart (-2)."]);

        $saisir('Cassés');
        $this->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert))->assertOk();
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
    }

    /** @return array<string, array{0: string, 1: StatutTransfert, 2: StatutTransfert}> */
    public static function ecrituresApi(): array
    {
        return [
            'quantités chargées après le départ' => ['client.logistique.quantites-chargees', StatutTransfert::CHARGEMENT, StatutTransfert::TRANSIT],
            'départ déjà confirmé' => ['client.logistique.confirmer-depart', StatutTransfert::CHARGEMENT, StatutTransfert::TRANSIT],
            'réception saisie après validation' => ['api.backoffice.logistique.transferts.reception', StatutTransfert::TRANSIT, StatutTransfert::RECEPTION],
            'réception déjà validée' => ['api.backoffice.logistique.transferts.valider-reception', StatutTransfert::TRANSIT, StatutTransfert::RECEPTION],
            'réception déjà invalidée' => ['api.backoffice.logistique.transferts.validation-admin', StatutTransfert::RECEPTION, StatutTransfert::TRANSIT],
        ];
    }

    #[DataProvider('ecrituresApi')]
    public function test_api_une_etape_changee_avant_le_verrou_est_refusee(string $route, StatutTransfert $lu, StatutTransfert $reel): void
    {
        $transfert = $this->enChargement();
        $transfert->lignes()->update(['quantite_chargee' => 10, 'quantite_recue' => 10, 'ecart_type' => 'conforme']);
        $transfert->update(['statut' => $lu]);
        if (str_starts_with($route, 'client.')) {
            $this->connecterLivreur($transfert);
        }
        $donnees = match (true) {
            str_ends_with($route, 'quantites-chargees') => ['lignes' => $this->chargement($transfert, [3, 3], 'Tardif')],
            str_ends_with($route, '.reception') => ['lignes' => $this->reception($transfert, [3, 3], 'Tardif')],
            str_ends_with($route, 'validation-admin') => ['decision' => 'invalider'],
            default => [],
        };
        $avant = $this->etat($transfert);
        $this->changerLeStatutAvantLeVerrou($transfert, $reel);

        $methode = str_ends_with($route, 'quantites-chargees') || str_ends_with($route, '.reception') ? 'PUT' : 'POST';
        $this->json($methode, route($route, $transfert), $donnees)
            ->assertStatus(422)
            ->assertExactJson(['message' => SaisieQuantites::MESSAGE_ETAPE_CHANGEE]);

        $this->assertEquals(array_slice($avant, 1), array_slice($this->etat($transfert), 1));
    }
}
