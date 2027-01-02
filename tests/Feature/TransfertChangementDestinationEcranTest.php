<?php

namespace Tests\Feature;

use App\Enums\MotifChangementDestination;
use App\Enums\SiteStatut;
use App\Enums\StatutTransfert;
use App\Enums\TypeEcartLogistique;
use App\Features\ModuleFeature;
use App\Jobs\DispatchPushNotificationsJob;
use App\Models\EquipeLivraison;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Site;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Notifications\DestinationTransfertChangeeNotification;
use App\Notifications\EcartReceptionTransfertNotification;
use App\Services\Logistique\ChangementDestinationTransfertService;
use App\Services\TransfertActiviteService;
use App\Services\TransfertLogistiqueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Lot 2 du changement de destination (ADR 0077) : écran de la fiche (bouton, choix proposés,
 * formulaire, historique), réception web avec destination affichée obligatoire, section
 * « Transferts redirigés » de la cloche et ouverture d'une notification.
 */
class TransfertChangementDestinationEcranTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private const PERMISSIONS = [
        'logistique.read', 'logistique.update', 'logistique.changer_destination',
        'logistique.valider_chargement', 'logistique.valider_reception', 'logistique.annuler',
    ];

    private const MOTIF = MotifChangementDestination::DEMANDE_DIRECTION;

    private Organization $org;

    private Site $source;

    private Site $sonfonia;

    private Site $lambanyi;

    private Site $siege;

    private Vehicule $vehicule;

    private string $varianteId;

    private User $agentSource;

    protected function setUp(): void
    {
        parent::setUp();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Bus::fake([DispatchPushNotificationsJob::class]);

        $this->org = Organization::factory()->create();
        Feature::for($this->org)->activate(ModuleFeature::LOGISTIQUE);

        foreach ([...self::PERMISSIONS, 'logistique.approuver_reception'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }
        foreach (['super_admin', 'admin_entreprise', 'manager'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->source = $this->makeSite('Matoto');
        $this->sonfonia = $this->makeSite('Sonfonia');
        $this->lambanyi = $this->makeSite('Lambanyi');
        $this->siege = $this->makeSite('Siège');
        $this->vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id, 'livraison_vente' => false, 'livraison_logistique' => true, 'is_active' => true,
        ]);
        // Un transfert de la flotte exige une équipe sur le véhicule (ADR 0084, TRL-008).
        EquipeLivraison::create(['organization_id' => $this->org->id, 'vehicule_id' => $this->vehicule->id, 'nom' => 'Équipe', 'is_active' => true]);
        $this->varianteId = $this->makeProduitAvecVariante($this->org, ['nom' => 'Eau 19L', 'type' => 'fabricable'])->variantePrincipale()->first()->id;

        $this->agentSource = $this->makeUser('manager', $this->source);
        $this->actingAs($this->agentSource);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function makeSite(string $nom, ?Organization $org = null, SiteStatut $statut = SiteStatut::ACTIVE): Site
    {
        return Site::create([
            'organization_id' => ($org ?? $this->org)->id, 'nom' => $nom, 'type' => 'depot', 'localisation' => 'Conakry', 'statut' => $statut,
        ]);
    }

    private function makeUser(string $role, ?Site $site, array $permissions = self::PERMISSIONS, ?Organization $org = null): User
    {
        $user = User::factory()->create(['organization_id' => ($org ?? $this->org)->id, 'email' => fake()->unique()->safeEmail()]);
        $user->assignRole($role);
        $user->givePermissionTo($permissions);
        // L'approbation de la réception est la permission de l'administrateur (ADR 0084).
        if ($role === 'admin_entreprise') {
            $user->givePermissionTo('logistique.approuver_reception');
        }
        if ($site) {
            $user->sites()->attach($site->id, ['role' => 'employe', 'is_default' => true]);
        }

        return $user;
    }

    private function makeTransfert(StatutTransfert $statut = StatutTransfert::CHARGEMENT): TransfertLogistique
    {
        VarianteStock::updateOrCreate(
            ['produit_variante_id' => $this->varianteId, 'site_id' => $this->source->id],
            ['organization_id' => $this->org->id, 'qte_stock' => 100],
        );
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->sonfonia->id,
            'vehicule_id' => $this->vehicule->id,
            'statut' => $statut,
            'date_arrivee_prevue' => '2026-12-20',
        ]);
        TransfertLigne::create([
            'transfert_logistique_id' => $transfert->id, 'variante_id' => $this->varianteId, 'quantite_demandee' => 30, 'quantite_chargee' => 30,
        ]);

        return $transfert->fresh();
    }

    private function makeTransfertEnTransit(): TransfertLogistique
    {
        $transfert = $this->makeTransfert();
        TransfertLogistiqueService::avancerStatut($transfert);

        return $transfert->fresh();
    }

    private function fiche(TransfertLogistique $transfert)
    {
        return $this->get("/backoffice/logistique/{$transfert->id}");
    }

    private function postChangement(TransfertLogistique $transfert, array $donnees = [])
    {
        return $this->from("/backoffice/logistique/{$transfert->id}")
            ->post("/backoffice/logistique/{$transfert->id}/destination", array_merge([
                'destination_attendue_id' => $transfert->site_destination_id,
                'nouvelle_destination_id' => $this->lambanyi->id,
                'motif' => self::MOTIF->value,
            ], $donnees));
    }

    private function postReception(TransfertLogistique $transfert, array $extra = [])
    {
        return $this->from("/backoffice/logistique/{$transfert->id}")
            ->post("/backoffice/logistique/{$transfert->id}/statut/avancer", array_merge([
                'lignes' => [[
                    'id' => $transfert->lignes()->value('id'),
                    'quantite_recue' => 30,
                    'ecart_type' => TypeEcartLogistique::CONFORME->value,
                ]],
            ], $extra));
    }

    private function rediriger(TransfertLogistique $transfert): void
    {
        ChangementDestinationTransfertService::changer($transfert, $this->sonfonia->id, $this->lambanyi->id, self::MOTIF, null, null, $this->agentSource);
    }

    // ── 1-3. Bouton : statut, première réception, permission, périmètre ───────

    public function test_le_bouton_et_les_choix_sont_proposes_a_l_agent_du_site_source(): void
    {
        $inactif = $this->makeSite('Kaloum', statut: SiteStatut::INACTIVE);
        $supprime = $this->makeSite('Dixinn');
        $supprime->delete();
        $this->makeSite('Autre organisation', Organization::factory()->create());
        $transfert = $this->makeTransfertEnTransit();

        $this->fiche($transfert)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Logistique/Show')
            ->where('can_changer_destination', true)
            ->where('date_du_jour', now()->toDateString())
            ->where('motifs_changement_destination', MotifChangementDestination::options())
            ->where('transfert.site_destination_id', $this->sonfonia->id)
            ->where('destinations_possibles', [
                ['id' => $inactif->id, 'nom' => 'Kaloum', 'statut_label' => SiteStatut::INACTIVE->label()],
                ['id' => $this->lambanyi->id, 'nom' => 'Lambanyi', 'statut_label' => null],
                ['id' => $this->siege->id, 'nom' => 'Siège', 'statut_label' => null],
            ]));
    }

    public function test_le_bouton_est_propose_en_chargement(): void
    {
        $this->fiche($this->makeTransfert())->assertInertia(fn (Assert $page) => $page->where('can_changer_destination', true));
    }

    /** @return array<string, array{StatutTransfert}> */
    public static function statutsNonRedirigeables(): array
    {
        return [
            'brouillon' => [StatutTransfert::BROUILLON],
            'réceptionné' => [StatutTransfert::RECEPTION],
            'clôturé' => [StatutTransfert::CLOTURE],
            'annulé' => [StatutTransfert::ANNULE],
            'retourné' => [StatutTransfert::RETOURNE],
        ];
    }

    #[DataProvider('statutsNonRedirigeables')]
    public function test_aucun_bouton_hors_chargement_et_livraison(StatutTransfert $statut): void
    {
        $this->fiche($this->makeTransfert($statut))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can_changer_destination', false)
            ->where('destinations_possibles', [])
            ->where('motifs_changement_destination', []));
    }

    public function test_aucun_bouton_apres_une_premiere_reception_invalidee(): void
    {
        $transfert = $this->makeTransfertEnTransit();
        $transfert->update(['premiere_reception_at' => now()->subDay()]);

        $this->fiche($transfert)->assertInertia(fn (Assert $page) => $page->where('can_changer_destination', false));
    }

    public function test_aucun_bouton_meme_pour_le_super_admin_une_fois_receptionne(): void
    {
        $superAdmin = $this->makeUser('super_admin', $this->siege, []);

        $this->actingAs($superAdmin)->fiche($this->makeTransfert(StatutTransfert::RECEPTION))
            ->assertInertia(fn (Assert $page) => $page->where('can_changer_destination', false));
    }

    public function test_aucun_bouton_sans_la_permission_dediee(): void
    {
        $sansPermission = $this->makeUser('manager', $this->source, ['logistique.read', 'logistique.update']);

        $this->actingAs($sansPermission)->fiche($this->makeTransfertEnTransit())
            ->assertInertia(fn (Assert $page) => $page->where('can_changer_destination', false)->where('destinations_possibles', []));
    }

    public function test_aucun_bouton_pour_un_agent_hors_du_site_source_mais_oui_pour_un_administrateur(): void
    {
        $transfert = $this->makeTransfertEnTransit();
        $agentDestination = $this->makeUser('manager', $this->sonfonia);
        $admin = $this->makeUser('admin_entreprise', $this->siege);

        $this->actingAs($agentDestination)->fiche($transfert)->assertInertia(fn (Assert $page) => $page->where('can_changer_destination', false));
        $this->actingAs($admin)->fiche($transfert)->assertInertia(fn (Assert $page) => $page->where('can_changer_destination', true));
    }

    public function test_une_autre_organisation_n_ouvre_pas_la_fiche_et_ne_redirige_pas(): void
    {
        $transfert = $this->makeTransfertEnTransit();
        $autreOrg = Organization::factory()->create();
        Feature::for($autreOrg)->activate(ModuleFeature::LOGISTIQUE);
        $etranger = $this->makeUser('admin_entreprise', $this->makeSite('Ailleurs', $autreOrg), org: $autreOrg);

        $this->actingAs($etranger)->fiche($transfert)->assertForbidden();
        $this->actingAs($etranger)->postChangement($transfert)->assertForbidden();
        $this->assertSame($this->sonfonia->id, $transfert->fresh()->site_destination_id);
    }

    // ── 4-7. Formulaire ───────────────────────────────────────────────────────

    public function test_la_redirection_depuis_le_formulaire_conserve_la_date_prevue_sans_mouvement_de_stock(): void
    {
        $transfert = $this->makeTransfertEnTransit();
        $mouvementsAvant = MouvementStock::count();

        $this->postChangement($transfert)
            ->assertSessionHasNoErrors()
            ->assertRedirect("/backoffice/logistique/{$transfert->id}")
            ->assertSessionHas('success');

        $transfert = $transfert->fresh();
        $this->assertSame($this->lambanyi->id, $transfert->site_destination_id);
        $this->assertSame($this->source->id, $transfert->site_source_id);
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->statut);
        $this->assertSame('2026-12-20', $transfert->date_arrivee_prevue->toDateString());
        $this->assertSame($mouvementsAvant, MouvementStock::count());
    }

    public function test_la_date_prevue_saisie_remplace_l_ancienne(): void
    {
        $transfert = $this->makeTransfertEnTransit();

        $this->postChangement($transfert, ['date_arrivee_prevue' => now()->addDays(3)->toDateString()])->assertSessionHasNoErrors();

        $this->assertSame(now()->addDays(3)->toDateString(), $transfert->fresh()->date_arrivee_prevue->toDateString());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function saisiesInvalides(): array
    {
        return [
            'motif absent' => [['motif' => ''], 'motif'],
            'motif en texte libre' => [['motif' => 'Route coupée vers Sonfonia'], 'motif'],
            'autre sans commentaire' => [['motif' => 'autre'], 'commentaire'],
            'autre avec un commentaire fait d\'espaces' => [['motif' => 'autre', 'commentaire' => '     '], 'commentaire'],
            'commentaire trop long' => [['commentaire' => str_repeat('a', 1001)], 'commentaire'],
            'destination absente' => [['nouvelle_destination_id' => ''], 'nouvelle_destination_id'],
            'date passée' => [['date_arrivee_prevue' => '2020-01-01'], 'date_arrivee_prevue'],
            'destination affichée absente' => [['destination_attendue_id' => ''], 'destination_attendue_id'],
        ];
    }

    #[DataProvider('saisiesInvalides')]
    public function test_une_saisie_invalide_est_refusee_sans_rien_changer(array $donnees, string $champ): void
    {
        $transfert = $this->makeTransfertEnTransit();

        $this->postChangement($transfert, $donnees)->assertSessionHasErrors($champ);

        $this->assertSame($this->sonfonia->id, $transfert->fresh()->site_destination_id);
    }

    public function test_une_destination_affichee_perimee_est_refusee(): void
    {
        $transfert = $this->makeTransfertEnTransit();
        $this->rediriger($transfert);

        // Le formulaire avait été ouvert quand le transfert allait encore à Sonfonia.
        $this->postChangement($transfert, ['destination_attendue_id' => $this->sonfonia->id, 'nouvelle_destination_id' => $this->siege->id])
            ->assertSessionHasErrors(['nouvelle_destination_id' => ChangementDestinationTransfertService::MESSAGE_DESTINATION_CHANGEE]);

        $this->assertSame($this->lambanyi->id, $transfert->fresh()->site_destination_id);
    }

    // ── 8. Historique ─────────────────────────────────────────────────────────

    public function test_la_redirection_apparait_dans_l_historique_de_la_fiche(): void
    {
        $transfert = $this->makeTransfertEnTransit();
        $this->postChangement($transfert, ['motif' => 'autre', 'commentaire' => 'Route coupée vers Sonfonia'])->assertSessionHasNoErrors();

        $this->fiche($transfert)->assertInertia(fn (Assert $page) => $page
            ->where('activites', fn ($activites) => collect($activites)->contains(fn ($a) => $a['action'] === 'destination_changee'
                && $a['action_label'] !== 'destination_changee'
                && $a['user_nom'] === trim($this->agentSource->prenom.' '.$this->agentSource->nom)
                && $a['details']['ancienne_destination'] === 'Sonfonia'
                && $a['details']['nouvelle_destination'] === 'Lambanyi'
                && $a['details']['motif'] === 'Autre'
                && $a['details']['motif_code'] === 'autre'
                && $a['details']['commentaire'] === 'Route coupée vers Sonfonia'
                && $a['details']['statut_label'] === StatutTransfert::TRANSIT->label()
                && preg_match('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}$#', $a['created_at']) === 1)));
    }

    public function test_un_ancien_changement_en_texte_libre_reste_lisible_dans_l_historique(): void
    {
        $transfert = $this->makeTransfertEnTransit();
        // Changement enregistré avant la liste des motifs (08/12/2026) : ni code ni commentaire.
        TransfertActiviteService::log($transfert, 'destination_changee', [
            'ancienne_destination' => 'Sonfonia',
            'nouvelle_destination' => 'Lambanyi',
            'motif' => 'Besoin urgent à Lambanyi',
            'statut_label' => StatutTransfert::TRANSIT->label(),
        ], $this->agentSource->id);

        $this->fiche($transfert)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('activites', fn ($activites) => collect($activites)->contains(fn ($a) => $a['action'] === 'destination_changee'
                && $a['details']['motif'] === 'Besoin urgent à Lambanyi'
                && ! array_key_exists('commentaire', $a['details']))));
    }

    // ── 9-11. Cloche ──────────────────────────────────────────────────────────

    public function test_la_cloche_affiche_la_redirection_aux_destinataires_seulement(): void
    {
        $agentLambanyi = $this->makeUser('manager', $this->lambanyi);
        $agentSonfonia = $this->makeUser('manager', $this->sonfonia);
        $transfert = $this->makeTransfertEnTransit();
        $this->postChangement($transfert)->assertSessionHasNoErrors();

        $this->actingAs($agentLambanyi)->fiche($transfert)->assertInertia(fn (Assert $page) => $page
            ->where('transferts_rediriges.total', 1)
            ->where('transferts_rediriges.recents.0.titre', 'Transfert à réceptionner')
            ->where('transferts_rediriges.recents.0.message', fn ($m) => str_contains($m, $transfert->reference)));
        $this->actingAs($agentSonfonia)->fiche($transfert)->assertInertia(fn (Assert $page) => $page
            ->where('transferts_rediriges.total', 1)
            ->where('transferts_rediriges.recents.0.titre', 'Transfert redirigé'));
        // L'auteur n'est pas notifié de sa propre action.
        $this->actingAs($this->agentSource)->fiche($transfert)->assertInertia(fn (Assert $page) => $page->where('transferts_rediriges.total', 0));
    }

    public function test_la_cloche_est_vide_sans_droit_de_lecture_logistique(): void
    {
        $agentLambanyi = $this->makeUser('manager', $this->lambanyi);
        $transfert = $this->makeTransfertEnTransit();
        $this->postChangement($transfert)->assertSessionHasNoErrors();
        $agentLambanyi->revokePermissionTo('logistique.read');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->actingAs($agentLambanyi->fresh())->get('/backoffice/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('transferts_rediriges.total', 0));
    }

    public function test_ouvrir_la_notification_la_marque_lue_avec_les_autres_du_meme_transfert_et_ouvre_la_fiche(): void
    {
        $agentLambanyi = $this->makeUser('manager', $this->lambanyi);
        $transfert = $this->makeTransfertEnTransit();
        $autre = $this->makeTransfertEnTransit();
        $this->postChangement($transfert)->assertSessionHasNoErrors();
        $this->postChangement($autre)->assertSessionHasNoErrors();
        // Seconde redirection du premier transfert : Lambanyi → Siège → Lambanyi.
        ChangementDestinationTransfertService::changer($transfert->fresh(), $this->lambanyi->id, $this->siege->id, self::MOTIF, null, null, $this->agentSource);
        ChangementDestinationTransfertService::changer($transfert->fresh(), $this->siege->id, $this->lambanyi->id, self::MOTIF, null, null, $this->agentSource);

        $notifications = $agentLambanyi->unreadNotifications()->where('type', DestinationTransfertChangeeNotification::class)->get();
        $this->assertCount(4, $notifications);
        $duPremier = $notifications->filter(fn ($n) => $n->data['resource']['id'] === $transfert->id);

        $this->actingAs($agentLambanyi)
            ->post("/backoffice/logistique/transferts-rediriges/{$duPremier->first()->id}/ouvrir")
            ->assertRedirect("/backoffice/logistique/{$transfert->id}");

        $restantes = $agentLambanyi->unreadNotifications()->where('type', DestinationTransfertChangeeNotification::class)->get();
        $this->assertCount(1, $restantes);
        $this->assertSame($autre->id, $restantes->first()->data['resource']['id']);
        $this->actingAs($agentLambanyi)->fiche($transfert)->assertInertia(fn (Assert $page) => $page->where('transferts_rediriges.total', 1));
    }

    public function test_on_n_ouvre_ni_la_notification_d_un_autre_ni_une_notification_d_un_autre_type(): void
    {
        $agentLambanyi = $this->makeUser('manager', $this->lambanyi);
        $intrus = $this->makeUser('manager', $this->lambanyi);
        $transfert = $this->makeTransfertEnTransit();
        $this->postChangement($transfert)->assertSessionHasNoErrors();
        $sienne = $agentLambanyi->unreadNotifications()->firstOrFail();
        $ecart = $agentLambanyi->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => EcartReceptionTransfertNotification::class,
            'data' => ['message' => 'Écart', 'resource' => ['id' => $transfert->id]],
        ]);

        $this->actingAs($intrus)->post("/backoffice/logistique/transferts-rediriges/{$sienne->id}/ouvrir")->assertNotFound();
        $this->actingAs($agentLambanyi)->post("/backoffice/logistique/transferts-rediriges/{$ecart->id}/ouvrir")->assertNotFound();
        $this->assertNull($sienne->fresh()->read_at);
        $this->assertNull($ecart->fresh()->read_at);
    }

    // ── 12. Ancienne destination ──────────────────────────────────────────────

    public function test_l_ancienne_destination_ouvre_la_fiche_sans_pouvoir_receptionner(): void
    {
        $agentSonfonia = $this->makeUser('manager', $this->sonfonia);
        $transfert = $this->makeTransfertEnTransit();
        $this->postChangement($transfert)->assertSessionHasNoErrors();
        $notification = $agentSonfonia->unreadNotifications()->firstOrFail();

        $this->actingAs($agentSonfonia)->post("/backoffice/logistique/transferts-rediriges/{$notification->id}/ouvrir")
            ->assertRedirect("/backoffice/logistique/{$transfert->id}");
        $this->actingAs($agentSonfonia)->fiche($transfert)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can_valider_reception', false)
            ->where('can_changer_destination', false));

        $this->actingAs($agentSonfonia)->postReception($transfert, ['destination_attendue_id' => $this->sonfonia->id])->assertForbidden();
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
    }

    // ── Réception web : destination affichée obligatoire ──────────────────────

    public function test_la_reception_web_exige_la_destination_affichee(): void
    {
        $agentSonfonia = $this->makeUser('manager', $this->sonfonia);
        $transfert = $this->makeTransfertEnTransit();

        $this->actingAs($agentSonfonia)->postReception($transfert)->assertSessionHasErrors('destination_attendue_id');
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);

        $this->actingAs($agentSonfonia)->postReception($transfert, ['destination_attendue_id' => $this->sonfonia->id])->assertSessionHasNoErrors();
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
    }

    public function test_la_liste_transmet_la_destination_vue_a_la_reception(): void
    {
        $agentSonfonia = $this->makeUser('manager', $this->sonfonia);
        $transfert = $this->makeTransfertEnTransit();

        $this->actingAs($agentSonfonia)->get('/backoffice/logistique/receptions')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('transferts', fn ($transferts) => collect($transferts)
                ->contains(fn ($t) => $t['id'] === $transfert->id && $t['site_destination_id'] === $this->sonfonia->id)));
    }

    // ── 13. Non-régression ────────────────────────────────────────────────────

    public function test_les_autres_transitions_web_n_exigent_pas_la_destination(): void
    {
        $transfert = $this->makeTransfert(StatutTransfert::BROUILLON);

        $this->from("/backoffice/logistique/{$transfert->id}")
            ->post("/backoffice/logistique/{$transfert->id}/statut/avancer")
            ->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
    }
}
