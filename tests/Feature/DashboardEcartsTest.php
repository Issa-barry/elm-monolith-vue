<?php

namespace Tests\Feature;

use App\Enums\StatutTransfert;
use App\Enums\TypeEcartLogistique;
use App\Features\ModuleFeature;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Models\TransfertActivite;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Pennant\Feature;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Tableau de bord des écarts de stock, Stat-Écarts (docs/tableau-de-bord-ecarts.md) : écarts
 * physiques ligne par ligne (jamais compensés), anomalies informatiques du journal, quantités par
 * article, périmètre départ ou réception, intervenants et mouvements dans le détail, lecture seule.
 */
class DashboardEcartsTest extends TestCase
{
    use HasProduitVariante;
    use RefreshDatabase;

    private Organization $org;

    private Site $kouria;

    private Site $matoto;

    private Site $lambanyi;

    private User $admin;

    private ProduitVariante $sachets;

    private ProduitVariante $bouteilles;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-22 10:00:00');

        $this->org = Organization::factory()->create();
        ProduitTypeDefaultSeeder::seedPourOrganisation($this->org->id);
        $this->kouria = Site::factory()->create(['organization_id' => $this->org->id, 'nom' => 'Kouria']);
        $this->matoto = Site::factory()->create(['organization_id' => $this->org->id, 'nom' => 'Matoto']);
        $this->lambanyi = Site::factory()->create(['organization_id' => $this->org->id, 'nom' => 'Lambanyi']);

        Permission::firstOrCreate(['name' => 'logistique.read', 'guard_name' => 'web']);
        $this->admin = $this->utilisateur('admin_entreprise', [$this->kouria]);

        $this->sachets = $this->makeProduitAvecVariante($this->org, ['nom' => 'Pack de 25 Sachets'], ['sku' => 'SACH'])->variantePrincipale()->first();
        $this->bouteilles = $this->makeProduitAvecVariante($this->org, ['nom' => 'Pack Bouteille 500ml'], ['sku' => 'B500'])->variantePrincipale()->first();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function utilisateur(string $role, array $sites, array $permissions = ['logistique.read']): User
    {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $user->assignRole($role);
        foreach ($permissions as $permission) {
            $user->givePermissionTo($permission);
        }
        foreach ($sites as $i => $site) {
            $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => $i === 0]);
        }

        return $user;
    }

    /**
     * Transfert reçu avec une ligne, et les mouvements de stock que l'application écrit (sortie du
     * chargé au départ, entrée du reçu à la réception) sauf si $journal = false.
     */
    private function transfert(Site $source, Site $destination, ProduitVariante $variante, int $chargee, int $recue, string $arrivee = '2026-11-15', StatutTransfert $statut = StatutTransfert::RECEPTION, bool $journal = true, ?string $motif = null): TransfertLigne
    {
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $source->id,
            'site_destination_id' => $destination->id,
            'statut' => $statut,
            'date_arrivee_reelle' => $arrivee,
            'created_by' => $this->admin->id,
        ]);
        $ligne = TransfertLigne::create([
            'transfert_logistique_id' => $transfert->id,
            'variante_id' => $variante->id,
            'quantite_demandee' => $chargee,
            'quantite_chargee' => $chargee,
            'quantite_recue' => $recue,
            'quantite_retournee' => 0,
            'ecart_type' => match ($recue <=> $chargee) {
                0 => TypeEcartLogistique::CONFORME->value,
                1 => TypeEcartLogistique::SURPLUS->value,
                -1 => TypeEcartLogistique::MANQUANT->value,
            },
            'ecart_motif' => $motif,
        ]);
        if ($journal) {
            $this->mouvement($ligne, $source, 'sortie', $chargee);
            $this->mouvement($ligne, $destination, 'entree', $recue);
        }

        return $ligne;
    }

    private function mouvement(TransfertLigne $ligne, Site $site, string $type, int $quantite, int $occurrence = 0): MouvementStock
    {
        return MouvementStock::create([
            'organization_id' => $this->org->id,
            'site_id' => $site->id,
            'produit_variante_id' => $ligne->variante_id,
            'type' => $type,
            'quantite' => $quantite,
            'date' => '2026-11-15',
            'stock_avant' => 0,
            'stock_apres' => 0,
            'source_type' => TransfertLigne::class,
            'source_id' => $ligne->id,
            'occurrence' => $occurrence,
            'created_by' => $this->admin->id,
        ]);
    }

    private function page(User $user, array $parametres = []): array
    {
        $reponse = $this->actingAs($user)->get(route('dashboard.ecarts', $parametres));
        $reponse->assertOk()->assertSessionHasNoErrors();

        return $reponse->viewData('page')['props'];
    }

    public function test_les_ecarts_sont_sommes_ligne_par_ligne_et_par_article(): void
    {
        $this->transfert($this->kouria, $this->matoto, $this->sachets, 1700, 1612);
        $this->transfert($this->kouria, $this->lambanyi, $this->sachets, 1700, 1762);
        $this->transfert($this->kouria, $this->lambanyi, $this->sachets, 1900, 1895, '2026-11-05');
        $this->transfert($this->kouria, $this->matoto, $this->sachets, 1000, 1000);
        $this->transfert($this->kouria, $this->matoto, $this->bouteilles, 500, 450);
        // Hors calcul : transfert annulé, et arrivée hors de la période (« Ce mois »).
        $this->transfert($this->kouria, $this->matoto, $this->sachets, 100, 10, '2026-11-10', StatutTransfert::ANNULE);
        $this->transfert($this->kouria, $this->matoto, $this->sachets, 100, 10, '2026-10-30');

        $props = $this->page($this->admin);

        // Article par défaut : le plus grand manquant ; jamais de total entre articles.
        $this->assertSame($this->sachets->id, $props['article']);
        $this->assertSame(['Pack de 25 Sachets', 'Pack Bouteille 500ml'], array_column($props['par_article'], 'label'));
        $this->assertSame([93, 50], array_column($props['par_article'], 'manquants'));
        $this->assertSame([62, 0], array_column($props['par_article'], 'surplus'));

        // Manquants et surplus jamais compensés : 88 + 5 manquants, 62 surplus.
        $this->assertSame(4, $props['cartes']['transferts']);
        $this->assertSame(4, $props['cartes']['lignes']);
        $this->assertSame(93, $props['cartes']['manquants']);
        $this->assertSame(62, $props['cartes']['surplus']);
        $this->assertSame(0, $props['cartes']['informatiques']);

        $this->assertSame(['Matoto', 'Lambanyi'], array_column($props['par_agence'], 'label'));
        $this->assertSame([88, 5], array_column($props['par_agence'], 'manquants'));
        $this->assertSame([0, 62], array_column($props['par_agence'], 'surplus'));

        $this->assertSame('jour', $props['evolution']['granularite']);
        $this->assertSame(93, array_sum($props['evolution']['manquants']));
        $this->assertSame(62, array_sum($props['evolution']['surplus']));

        $bouteilles = $this->page($this->admin, ['article' => $this->bouteilles->id]);
        $this->assertSame(50, $bouteilles['cartes']['manquants']);
        $this->assertSame(0, $bouteilles['cartes']['surplus']);
    }

    public function test_une_reception_ressaisie_sans_entree_en_stock_est_une_anomalie_informatique(): void
    {
        // TRF-151126-003 : entrée de la 1re réception annulée, nouvelle réception jamais entrée.
        $ligne = $this->transfert($this->kouria, $this->lambanyi, $this->sachets, 1650, 1704, journal: false);
        $this->mouvement($ligne, $this->kouria, 'sortie', 1650);
        $entree = $this->mouvement($ligne, $this->lambanyi, 'entree', 1650);
        $contre = $this->mouvement($ligne, $this->lambanyi, 'sortie', 1650);
        $entree->update(['annule_par_id' => $contre->id]);
        $this->transfert($this->kouria, $this->matoto, $this->sachets, 1000, 1000);

        $props = $this->page($this->admin);

        $this->assertSame(1, $props['cartes']['informatiques']);
        $this->assertSame(1, $props['cartes']['transferts_informatiques']);

        $informatiques = $this->page($this->admin, ['type' => 'informatique']);
        $this->assertSame(1, $informatiques['pagination']['total']);
        $detail = $informatiques['lignes'][0];
        $this->assertSame(54, $detail['ecart']);
        $this->assertSame(['Entrée à la réception : 0 au journal pour 1704 reçus'], $detail['anomalies']);
        $this->assertCount(3, $detail['mouvements']);
        $this->assertTrue($detail['mouvements'][1]['annule']);
        $this->assertFalse($detail['mouvements'][2]['annule']);
    }

    public function test_une_ligne_conforme_au_journal_juste_n_est_pas_listee(): void
    {
        $this->transfert($this->kouria, $this->matoto, $this->sachets, 1000, 1000);

        $props = $this->page($this->admin);

        $this->assertSame(0, $props['pagination']['total']);
        $this->assertSame([], $props['par_article']);
        $this->assertNull($props['article']);
        $this->assertSame(0, $props['cartes']['transferts']);
    }

    public function test_le_detail_donne_les_intervenants_l_historique_et_filtre_par_type(): void
    {
        $ligne = $this->transfert($this->kouria, $this->matoto, $this->sachets, 1700, 1612);
        $this->transfert($this->kouria, $this->lambanyi, $this->sachets, 1700, 1762, '2026-11-14', motif: 'Comptage');
        $chargeur = $this->utilisateur('agent', [$this->kouria], []);
        $chargeur->personne->update(['prenom' => 'Alpha', 'nom' => 'Macka']);
        $this->admin->personne->update(['prenom' => 'Moussa', 'nom' => 'Sidibe']);
        foreach ([[$chargeur, 'chargement_valide'], [$this->admin, 'reception_validee'], [$this->admin, 'reception_invalidee'], [$this->admin, 'reception_validee'], [$this->admin, 'validation_admin_accord']] as [$acteur, $action]) {
            TransfertActivite::create(['transfert_logistique_id' => $ligne->transfert_logistique_id, 'user_id' => $acteur->id, 'action' => $action]);
        }

        $tous = $this->page($this->admin);
        $this->assertSame(2, $tous['pagination']['total']);
        // Plus récent d'abord.
        $this->assertSame(['Matoto', 'Lambanyi'], array_column($tous['lignes'], 'destination'));

        $manquants = $this->page($this->admin, ['type' => 'manquant']);
        $this->assertSame(1, $manquants['pagination']['total']);
        $detail = $manquants['lignes'][0];
        $this->assertSame(-88, $detail['ecart']);
        $this->assertSame('Manquant', $detail['ecart_type_label']);
        $this->assertNull($detail['ecart_motif']);
        $this->assertSame('Alpha Macka', $detail['charge_par']);
        $this->assertSame('Moussa Sidibe', $detail['recu_par']);
        $this->assertSame('Moussa Sidibe', $detail['valide_par']);
        $this->assertSame('Approuvée', $detail['validation']);
        $this->assertSame(1, $detail['invalidations']);
        $this->assertContains('a invalidé la réception', array_column($detail['historique'], 'label'));
        $this->assertSame([], $detail['anomalies']);

        $surplus = $this->page($this->admin, ['type' => 'surplus']);
        $this->assertSame('Comptage', $surplus['lignes'][0]['ecart_motif']);
    }

    public function test_le_detail_est_pagine(): void
    {
        for ($i = 0; $i < 27; $i++) {
            $this->transfert($this->kouria, $this->matoto, $this->sachets, 100, 99);
        }

        $page1 = $this->page($this->admin);
        $this->assertCount(25, $page1['lignes']);
        $this->assertSame(['page' => 1, 'par_page' => 25, 'total' => 27, 'derniere_page' => 2, 'tri' => null, 'sens' => null], $page1['pagination']);

        $page2 = $this->page($this->admin, ['page' => 2]);
        $this->assertCount(2, $page2['lignes']);
        $this->assertSame(27, $page2['cartes']['manquants']);
    }

    public function test_un_responsable_voit_les_transferts_partis_de_ses_agences_ou_recus_par_elles(): void
    {
        $responsable = $this->utilisateur('manager', [$this->matoto]);
        $this->transfert($this->kouria, $this->matoto, $this->sachets, 100, 90);
        $this->transfert($this->matoto, $this->lambanyi, $this->sachets, 100, 80);
        $this->transfert($this->kouria, $this->lambanyi, $this->sachets, 100, 50);

        $props = $this->page($responsable);

        $this->assertTrue($props['perimetre_limite']);
        $this->assertSame(['Matoto'], array_column($props['agences'], 'label'));
        $this->assertSame(30, $props['cartes']['manquants']);
        $this->assertSame(2, $props['pagination']['total']);

        $this->actingAs($responsable)->get(route('dashboard.ecarts', ['site_id' => $this->kouria->id]))
            ->assertSessionHasErrors(['site_id' => 'Agence inconnue ou hors de votre périmètre.']);
    }

    public function test_filtres_invalides_refuses_avec_un_message(): void
    {
        $this->transfert($this->kouria, $this->matoto, $this->sachets, 100, 90);

        $this->actingAs($this->admin)->get(route('dashboard.ecarts', ['article' => $this->bouteilles->id]))
            ->assertSessionHasErrors(['article' => 'Article sans écart sur la période ou hors de votre périmètre.']);
        $this->actingAs($this->admin)->get(route('dashboard.ecarts', ['type' => 'autre']))
            ->assertSessionHasErrors(['type' => 'Type d\'écart inconnu.']);
    }

    public function test_l_acces_exige_la_lecture_des_transferts_et_le_module(): void
    {
        $sansDroit = $this->utilisateur('manager', [$this->matoto], []);
        $this->actingAs($sansDroit)->get(route('dashboard.ecarts'))->assertForbidden();

        Feature::for($this->org)->deactivate(ModuleFeature::LOGISTIQUE);
        $this->actingAs($this->admin)->get(route('dashboard.ecarts'))->assertForbidden();
    }

    public function test_le_tableau_ne_modifie_ni_le_stock_ni_les_transferts(): void
    {
        $this->transfert($this->kouria, $this->matoto, $this->sachets, 1700, 1612);
        $mouvements = MouvementStock::count();
        $lignes = TransfertLigne::orderBy('id')->get()->toArray();

        $this->page($this->admin);
        $this->page($this->admin, ['type' => 'manquant', 'periode' => 'tout']);

        $this->assertSame($mouvements, MouvementStock::count());
        $this->assertSame($lignes, TransfertLigne::orderBy('id')->get()->toArray());
    }
}
