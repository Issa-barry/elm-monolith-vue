<?php

namespace Tests\Feature\Stock;

use App\Enums\AuditEvent;
use App\Models\AuditLog;
use App\Models\Categorie;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\ProduitType;
use App\Models\Proprietaire;
use App\Models\RegleValidationRole;
use App\Models\Site;
use App\Models\SortieStock;
use App\Models\TypeVehicule;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\ProduitService;
use App\Services\Stock\ActivationSortiesStockService;
use App\Services\Stock\ValorisationStockService;
use App\Support\Paiements\OperationPaiement;
use Database\Seeders\ProduitTypeDefaultSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Bons de sortie, documents sensibles (décision du 25/12/2026) : le demandeur consulte et
 * télécharge ses propres bons avec la seule permission de demander, jamais ceux des autres ; la
 * permission de consulter garde son périmètre d'agences ; chaque ouverture de la fiche et du PDF
 * est tracée, hors de l'historique de la fiche. Cahier de recette CF-01 à CF-03.
 */
class SortiesStockAccesDemandeurTest extends TestCase
{
    use RefreshDatabase;

    private const TOUTES = [
        'sorties-stock.read', 'sorties-stock.create', 'sorties-stock.update', 'sorties-stock.valider',
        'sorties-stock.remettre', 'sorties-stock.annuler', 'sorties-stock.retour', 'sorties-stock.activer',
        'vehicules.read',
    ];

    private Organization $org;

    private Site $kaloum;

    private Site $matoto;

    private User $superAdmin;

    private User $demandeur;

    private User $magasinier;

    private Produit $pneu;

    private Vehicule $vehicule;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 10:00:00');

        foreach (self::TOUTES as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web'])->givePermissionTo(self::TOUTES);
        Role::firstOrCreate(['name' => 'demandeur', 'guard_name' => 'web'])->givePermissionTo(['sorties-stock.create', 'vehicules.read']);
        Role::firstOrCreate(['name' => 'magasinier', 'guard_name' => 'web'])->givePermissionTo(['sorties-stock.read', 'sorties-stock.create', 'vehicules.read']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        ProduitTypeDefaultSeeder::seedPourOrganisation($this->org->id);
        RegleValidationRole::provisionnerSortiesStockParDefaut($this->org->id);

        $this->kaloum = Site::factory()->for($this->org)->create(['nom' => 'Kaloum']);
        $this->matoto = Site::factory()->for($this->org)->create(['nom' => 'Matoto']);
        $this->superAdmin = $this->utilisateur('super_admin', $this->kaloum);
        $this->demandeur = $this->utilisateur('demandeur', $this->kaloum);
        $this->magasinier = $this->utilisateur('magasinier', $this->kaloum);

        $pneus = Categorie::create(['organization_id' => $this->org->id, 'nom' => 'Pneus', 'sorties_autorisees' => 'vehicule']);
        $this->pneu = $this->produit($pneus);
        $type = TypeVehicule::create(['organization_id' => $this->org->id, 'nom' => 'Tricycle', 'is_active' => true]);
        $this->vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'type_vehicule_id' => $type->id,
            'proprietaire_id' => Proprietaire::factory()->create(['organization_id' => $this->org->id])->id,
        ]);

        app(ActivationSortiesStockService::class)->activer($this->org, $this->superAdmin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function utilisateur(string $role, Site $site, ?Organization $org = null): User
    {
        $user = User::factory()->create(['organization_id' => ($org ?? $this->org)->id]);
        $user->assignRole($role);
        $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);

        return $user;
    }

    private function produit(Categorie $categorie): Produit
    {
        $produit = app(ProduitService::class)->creer([
            'organization_id' => $this->org->id,
            'nom' => 'Pneu 185',
            'produit_type_id' => ProduitType::where('organization_id', $this->org->id)->where('code', 'materiel')->value('id'),
            'statut' => 'actif',
            'prix_achat' => 500,
        ]);
        $produit->updateQuietly(['categorie_id' => $categorie->id]);
        $variante = $produit->variantePrincipale()->first();
        foreach ([$this->kaloum, $this->matoto] as $site) {
            VarianteStock::create(['organization_id' => $this->org->id, 'produit_variante_id' => $variante->id, 'site_id' => $site->id, 'qte_stock' => 10]);
        }
        ValorisationStockService::ouvrir($variante, '1000', 'Inventaire initial', 'Inventaire du 01/12', 20, $this->superAdmin);

        return $produit->fresh();
    }

    /** Comme le navigateur, suit la redirection vers la fiche (qui consomme la marque de retour d'action). */
    private function demander(User $user, ?Site $site = null): SortieStock
    {
        $this->actingAs($user)->followingRedirects()->withHeader(OperationPaiement::ENTETE, (string) Str::uuid())
            ->post(route('stock.sorties.store'), [
                'site_id' => ($site ?? $this->kaloum)->id,
                'destination' => 'vehicule',
                'vehicule_id' => $this->vehicule->id,
                'motif' => 'crevaison_dommage',
                'date_intervention' => '2026-12-17',
                'lignes' => [['variante_id' => $this->pneu->variantePrincipale()->first()->id, 'quantite' => 1]],
            ])->assertOk();

        return SortieStock::where('created_by', $user->id)->latest('created_at')->latest('numero')->firstOrFail();
    }

    /** @return list<string> */
    private function numerosListe(User $user): array
    {
        return collect($this->actingAs($user)->get(route('stock.sorties.index'))->assertOk()
            ->viewData('page')['props']['sorties']['data'])->pluck('numero')->all();
    }

    // ── Accès du demandeur (permission de demander seule) ─────────────────────

    public function test_le_demandeur_sans_consultation_ouvre_le_formulaire_puis_la_fiche_de_sa_demande(): void
    {
        $this->actingAs($this->demandeur)->get(route('stock.sorties.create'))->assertOk();

        $reponse = $this->actingAs($this->demandeur)->withHeader(OperationPaiement::ENTETE, (string) Str::uuid())
            ->post(route('stock.sorties.store'), [
                'site_id' => $this->kaloum->id, 'destination' => 'vehicule', 'vehicule_id' => $this->vehicule->id,
                'motif' => 'crevaison_dommage', 'date_intervention' => '2026-12-17',
                'lignes' => [['variante_id' => $this->pneu->variantePrincipale()->first()->id, 'quantite' => 1]],
            ]);
        $sortie = SortieStock::where('created_by', $this->demandeur->id)->firstOrFail();
        $reponse->assertRedirect(route('stock.sorties.show', $sortie));

        $this->actingAs($this->demandeur)->get(route('stock.sorties.show', $sortie))->assertOk();
        $pdf = $this->actingAs($this->demandeur)->get(route('stock.sorties.pdf', $sortie))->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
    }

    public function test_le_demandeur_ne_voit_dans_la_liste_que_ses_propres_demandes(): void
    {
        $sienne = $this->demander($this->demandeur);
        $autreMemeAgence = $this->demander($this->magasinier);

        $this->assertSame([$sienne->numero], $this->numerosListe($this->demandeur));
        // Recherche et filtres ne l'élargissent jamais.
        $recherche = collect($this->actingAs($this->demandeur)->get(route('stock.sorties.index', ['recherche' => $autreMemeAgence->numero]))
            ->viewData('page')['props']['sorties']['data']);
        $this->assertCount(0, $recherche);
    }

    public function test_le_demandeur_ne_peut_ouvrir_ni_la_fiche_ni_le_pdf_du_bon_d_un_autre(): void
    {
        $autre = $this->demander($this->magasinier);

        $this->actingAs($this->demandeur)->get(route('stock.sorties.show', $autre))->assertForbidden();
        $this->actingAs($this->demandeur)->get(route('stock.sorties.pdf', $autre))->assertForbidden();
        $this->actingAs($this->demandeur)->get(route('stock.sorties.pdf', ['sortie' => $autre, 'preview' => 1]))->assertForbidden();
        $this->assertSame(0, AuditLog::where('auditable_id', $autre->id)->where('actor_id', $this->demandeur->id)->count());
    }

    public function test_le_bon_d_une_autre_organisation_reste_introuvable(): void
    {
        $autreOrg = Organization::factory()->create();
        $etranger = $this->utilisateur('demandeur', Site::factory()->for($autreOrg)->create(), $autreOrg);
        $sortie = $this->demander($this->demandeur);

        $this->actingAs($etranger)->get(route('stock.sorties.show', $sortie))->assertNotFound();
        $this->actingAs($etranger)->get(route('stock.sorties.pdf', $sortie))->assertNotFound();
    }

    public function test_sans_permission_de_demander_ni_de_consulter_ses_anciens_bons_sont_fermes(): void
    {
        $sortie = $this->demander($this->demandeur);
        Role::findByName('demandeur')->revokePermissionTo('sorties-stock.create');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->demandeur->refresh();

        $this->actingAs($this->demandeur)->get(route('stock.sorties.index'))->assertForbidden();
        $this->actingAs($this->demandeur)->get(route('stock.sorties.show', $sortie))->assertForbidden();
        $this->actingAs($this->demandeur)->get(route('stock.sorties.pdf', $sortie))->assertForbidden();
    }

    public function test_le_demandeur_seul_n_ouvre_ni_le_catalogue_ni_le_stock_ni_une_fiche_produit(): void
    {
        $this->assertFalse($this->demandeur->can('produits.read'));

        $this->actingAs($this->demandeur)->get(route('produits.index'))->assertForbidden();
        $this->actingAs($this->demandeur)->get(route('produits.stock.index'))->assertForbidden();
        $this->actingAs($this->demandeur)->get(route('produits.show', $this->pneu))->assertForbidden();
        $this->actingAs($this->demandeur)->get(route('stock.sorties.index'))->assertOk();
    }

    public function test_l_onglet_pieces_du_vehicule_reste_reserve_a_la_consultation(): void
    {
        $this->actingAs($this->demandeur)->getJson(route('stock.sorties.pieces-vehicule', $this->vehicule))->assertForbidden();
        $this->actingAs($this->magasinier)->getJson(route('stock.sorties.pieces-vehicule', $this->vehicule))->assertOk();
    }

    // ── Permission de consulter : périmètre d'agences inchangé ────────────────

    public function test_la_consultation_garde_son_perimetre_d_agences(): void
    {
        $kaloumAutre = $this->demander($this->demandeur);
        $matoto = $this->demander($this->superAdmin, $this->matoto);

        $this->assertContains($kaloumAutre->numero, $this->numerosListe($this->magasinier));
        $this->assertNotContains($matoto->numero, $this->numerosListe($this->magasinier));
        $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $kaloumAutre))->assertOk();
        $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $matoto))->assertForbidden();
        $this->actingAs($this->magasinier)->get(route('stock.sorties.pdf', $matoto))->assertForbidden();
    }

    // ── Traçabilité des consultations ─────────────────────────────────────────

    public function test_chaque_ouverture_de_la_fiche_et_du_pdf_est_tracee_hors_de_l_historique(): void
    {
        $sortie = $this->demander($this->demandeur);

        $this->actingAs($this->magasinier)->get(route('stock.sorties.show', $sortie))->assertOk();
        $this->actingAs($this->magasinier)->get(route('stock.sorties.pdf', ['sortie' => $sortie, 'preview' => 1]))->assertOk();
        $this->actingAs($this->demandeur)->get(route('stock.sorties.pdf', $sortie))->assertOk();

        $consultation = AuditLog::where('auditable_id', $sortie->id)->where('meta->action', 'consultation')->sole();
        $this->assertSame(AuditEvent::VIEWED->value, $consultation->event_code);
        $this->assertSame($this->magasinier->id, $consultation->actor_id);
        $this->assertSame($sortie->numero, $consultation->new_values['numero']);
        $this->assertSame('2026-12-18 10:00:00', $consultation->created_at->format('Y-m-d H:i:s'));

        $pdfs = AuditLog::where('auditable_id', $sortie->id)->where('meta->action', 'pdf')->orderBy('id')->get();
        $this->assertSame([AuditEvent::PRINTED->value, AuditEvent::PRINTED->value], $pdfs->pluck('event_code')->all());
        $this->assertSame([$this->magasinier->id, $this->demandeur->id], $pdfs->pluck('actor_id')->all());
        $this->assertSame(['apercu', 'telechargement'], $pdfs->map(fn (AuditLog $l) => $l->new_values['mode'])->all());
        $this->assertSame([$sortie->numero, $sortie->numero], $pdfs->map(fn (AuditLog $l) => $l->new_values['numero'])->all());

        // L'historique de la fiche ne montre que les étapes du circuit.
        $historique = $this->actingAs($this->demandeur)->get(route('stock.sorties.show', $sortie))
            ->viewData('page')['props']['sortie']['historique'];
        $this->assertSame(['Création'], array_column($historique, 'action'));
    }

    public function test_le_retour_sur_la_fiche_apres_une_action_n_est_pas_une_consultation(): void
    {
        // Demande : redirection automatique vers la fiche.
        $this->actingAs($this->demandeur)->followingRedirects()->withHeader(OperationPaiement::ENTETE, (string) Str::uuid())
            ->post(route('stock.sorties.store'), [
                'site_id' => $this->kaloum->id, 'destination' => 'vehicule', 'vehicule_id' => $this->vehicule->id,
                'motif' => 'crevaison_dommage', 'date_intervention' => '2026-12-17',
                'lignes' => [['variante_id' => $this->pneu->variantePrincipale()->first()->id, 'quantite' => 1]],
            ])->assertOk();
        $sortie = SortieStock::where('created_by', $this->demandeur->id)->sole();
        $fiche = route('stock.sorties.show', $sortie);

        // Validation puis remise depuis la fiche : retour sur la fiche.
        $this->actingAs($this->superAdmin)->from($fiche)->followingRedirects()->withHeader(OperationPaiement::ENTETE, (string) Str::uuid())
            ->patch(route('stock.sorties.valider', $sortie))->assertOk();
        $this->actingAs($this->superAdmin)->from($fiche)->followingRedirects()->withHeader(OperationPaiement::ENTETE, (string) Str::uuid())
            ->patch(route('stock.sorties.remettre', $sortie), ['date_remise' => '2026-12-18'])->assertOk();
        // Action refusée (retour sans motif) : erreurs renvoyées sur la fiche.
        $this->actingAs($this->superAdmin)->from($fiche)->followingRedirects()->withHeader(OperationPaiement::ENTETE, (string) Str::uuid())
            ->post(route('stock.sorties.retours.store', $sortie), ['ligne_id' => $sortie->lignes()->first()->id, 'quantite' => 1, 'date' => '2026-12-18'])
            ->assertOk();
        // Retour réussi, puis annulation refusée (une sortie remise ne s'annule pas).
        $this->actingAs($this->superAdmin)->from($fiche)->followingRedirects()->withHeader(OperationPaiement::ENTETE, (string) Str::uuid())
            ->post(route('stock.sorties.retours.store', $sortie), ['ligne_id' => $sortie->lignes()->first()->id, 'quantite' => 1, 'date' => '2026-12-18', 'motif' => 'Pièce non montée'])
            ->assertOk();
        $this->actingAs($this->superAdmin)->from($fiche)->followingRedirects()->withHeader(OperationPaiement::ENTETE, (string) Str::uuid())
            ->patch(route('stock.sorties.annuler', $sortie), ['motif' => 'Doublon'])->assertOk();

        $this->assertSame('remise', $sortie->fresh()->statut->value);
        $this->assertSame(0, AuditLog::where('auditable_id', $sortie->id)->where('meta->action', 'consultation')->count());
        $this->assertSame(['demande', 'validation', 'remise', 'retour'], AuditLog::where('auditable_id', $sortie->id)
            ->orderBy('id')->get()->map(fn (AuditLog $l) => $l->meta['action'] ?? null)->all());

        // Ouverture volontaire ensuite : comptée.
        $this->actingAs($this->superAdmin)->get($fiche)->assertOk();
        $this->assertSame(1, AuditLog::where('auditable_id', $sortie->id)->where('meta->action', 'consultation')->count());
    }

    public function test_un_rechargement_partiel_de_la_fiche_n_est_pas_compte_comme_une_consultation(): void
    {
        $sortie = $this->demander($this->demandeur);
        $version = $this->actingAs($this->demandeur)->get(route('stock.sorties.show', $sortie))->viewData('page')['version'];

        $this->actingAs($this->demandeur)->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => 'Stock/Sorties/Show',
            'X-Inertia-Partial-Data' => 'sortie',
        ])->get(route('stock.sorties.show', $sortie))->assertOk();

        $this->assertSame(1, AuditLog::where('auditable_id', $sortie->id)->where('meta->action', 'consultation')->count());
    }
}
