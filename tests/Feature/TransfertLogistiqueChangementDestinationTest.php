<?php

namespace Tests\Feature;

use App\Enums\MotifChangementDestination;
use App\Enums\MotifRetourTransfert;
use App\Enums\SiteStatut;
use App\Enums\StatutTransfert;
use App\Enums\TypeEcartLogistique;
use App\Features\ModuleFeature;
use App\Jobs\DispatchPushNotificationsJob;
use App\Models\EquipeLivraison;
use App\Models\EquipeLivreur;
use App\Models\Livreur;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\Produit;
use App\Models\Site;
use App\Models\TransfertActivite;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Notifications\DestinationTransfertChangeeNotification;
use App\Services\Logistique\ChangementDestinationTransfertService;
use App\Services\TransfertLogistiqueService;
use App\Services\TransfertRetourService;
use App\Support\Logistique\DestinationAttendueReception;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Changement de destination d'un transfert parti (ADR 0077) : éligibilité (jamais après une
 * première réception, même invalidée), motif choisi dans la liste (commentaire obligatoire pour
 * « Autre »), historique de chaque redirection, aucun
 * mouvement de stock ni commission, réception commencée effacée, réception concurrente refusée,
 * permission dédiée, notifications.
 */
class TransfertLogistiqueChangementDestinationTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private const PERMISSIONS = [
        'logistique.read', 'logistique.update', 'logistique.changer_destination', 'logistique.enregistrer_retour',
        'logistique.valider_chargement', 'logistique.valider_reception', 'logistique.annuler',
    ];

    private const MOTIF = MotifChangementDestination::DEMANDE_SITE_DESTINATAIRE;

    private Organization $org;

    private Site $source;

    private Site $destination;

    private Site $lambanyi;

    private Site $kipe;

    /** Site des administrateurs et du superviseur, étranger au transfert. */
    private Site $siege;

    private Vehicule $vehicule;

    private Produit $produit;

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
        foreach (['super_admin', 'admin_entreprise', 'manager', User::ROLE_SUPERVISEUR] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->source = $this->makeSite('Matoto');
        $this->destination = $this->makeSite('Sonfonia');
        $this->lambanyi = $this->makeSite('Lambanyi');
        $this->kipe = $this->makeSite('Kipé');
        $this->siege = $this->makeSite('Siège');
        $this->vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'livraison_vente' => false,
            'livraison_logistique' => true,
            'is_active' => true,
        ]);

        $this->produit = $this->makeProduitAvecVariante($this->org, ['nom' => 'Eau 19L', 'type' => 'fabricable']);
        $this->varianteId = $this->produit->variantePrincipale()->first()->id;

        $this->agentSource = $this->makeUser('manager', $this->source);
        $this->actingAs($this->agentSource);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function makeSite(string $nom, ?Organization $org = null): Site
    {
        return Site::create([
            'organization_id' => ($org ?? $this->org)->id,
            'nom' => $nom,
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
    }

    private function makeUser(string $role, ?Site $site, array $permissions = self::PERMISSIONS, ?Organization $org = null): User
    {
        $user = User::factory()->create([
            'organization_id' => ($org ?? $this->org)->id,
            'email' => fake()->unique()->safeEmail(),
        ]);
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

    private function stock(Site $site): int
    {
        return (int) VarianteStock::where('produit_variante_id', $this->varianteId)->where('site_id', $site->id)->value('qte_stock');
    }

    private function makeTransfert(StatutTransfert $statut = StatutTransfert::CHARGEMENT, int $qte = 30): TransfertLogistique
    {
        VarianteStock::updateOrCreate(
            ['produit_variante_id' => $this->varianteId, 'site_id' => $this->source->id],
            ['organization_id' => $this->org->id, 'qte_stock' => 100],
        );

        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->destination->id,
            'vehicule_id' => $this->vehicule->id,
            'statut' => $statut,
            'date_arrivee_prevue' => today()->toDateString(),
        ]);

        TransfertLigne::create([
            'transfert_logistique_id' => $transfert->id,
            'variante_id' => $this->varianteId,
            'quantite_demandee' => $qte,
            'quantite_chargee' => $qte,
        ]);

        return $transfert->fresh();
    }

    /** Transfert parti (TRANSIT) : 30 chargés, sortis du stock source (100 → 70). */
    private function makeTransfertEnTransit(int $qte = 30): TransfertLogistique
    {
        $transfert = $this->makeTransfert(StatutTransfert::CHARGEMENT, $qte);
        TransfertLogistiqueService::avancerStatut($transfert);

        return $transfert->fresh();
    }

    private function ligne(TransfertLogistique $transfert): TransfertLigne
    {
        return $transfert->fresh()->lignes()->firstOrFail();
    }

    private function changer(
        TransfertLogistique $transfert,
        ?Site $nouvelle = null,
        MotifChangementDestination $motif = self::MOTIF,
        ?string $commentaire = null,
        ?string $date = null,
        ?User $auteur = null,
        ?string $destinationAttendueId = null,
    ): TransfertLogistique {
        return ChangementDestinationTransfertService::changer(
            $transfert,
            $destinationAttendueId ?? $transfert->fresh()->site_destination_id,
            ($nouvelle ?? $this->lambanyi)->id,
            $motif,
            $commentaire,
            $date,
            $auteur ?? $this->agentSource,
        );
    }

    private function assertRefuse(callable $operation, string $cle, ?string $message = null): void
    {
        try {
            $operation();
            $this->fail('L\'opération aurait dû être refusée.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($cle, $e->errors());
            if ($message !== null) {
                $this->assertSame($message, $e->errors()[$cle][0]);
            }
        }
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

    /** Réception web : la fenêtre envoie toujours la destination affichée (en cours, par défaut). */
    private function postReception(TransfertLogistique $transfert, int $recue, array $extra = [])
    {
        return $this->from("/backoffice/logistique/{$transfert->id}")
            ->post("/backoffice/logistique/{$transfert->id}/statut/avancer", array_merge([
                'destination_attendue_id' => $transfert->fresh()->site_destination_id,
                'lignes' => [[
                    'id' => $this->ligne($transfert)->id,
                    'quantite_recue' => $recue,
                    'ecart_type' => TypeEcartLogistique::CONFORME->value,
                    'ecart_motif' => 'Constat',
                ]],
            ], $extra));
    }

    /** Comparaison stricte des valeurs, sans l'ordre des clés : MySQL réordonne les clés d'une colonne JSON. */
    private function assertSameSansOrdre(array $attendu, array $reel): void
    {
        $trier = function (array $tableau) use (&$trier): array {
            ksort($tableau);

            return array_map(fn ($valeur) => is_array($valeur) ? $trier($valeur) : $valeur, $tableau);
        };

        $this->assertSame($trier($attendu), $trier($reel));
    }

    private function activites(TransfertLogistique $transfert, string $action)
    {
        return TransfertActivite::where('transfert_logistique_id', $transfert->id)->where('action', $action)->orderBy('created_at')->get();
    }

    // ── Éligibilité ───────────────────────────────────────────────────────────

    public function test_en_livraison_en_cours_la_destination_change_sans_toucher_au_stock_ni_aux_commissions(): void
    {
        $transfert = $this->makeTransfertEnTransit(30);
        $mouvements = MouvementStock::count();

        $ecritures = [];
        DB::listen(function ($query) use (&$ecritures) {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $ecritures[] = $query->sql;
            }
        });

        $resultat = $this->changer($transfert);

        $this->assertSame($this->lambanyi->id, $resultat->site_destination_id);
        $this->assertSame($transfert->reference, $resultat->reference);
        $this->assertSame($this->source->id, $resultat->site_source_id);
        $this->assertSame(StatutTransfert::TRANSIT, $resultat->statut);
        $this->assertSame(30, $this->ligne($transfert)->quantite_chargee);

        $this->assertSame($mouvements, MouvementStock::count());
        $this->assertSame(70, $this->stock($this->source));
        $this->assertSame(0, $this->stock($this->destination));
        $this->assertSame(0, $this->stock($this->lambanyi));

        // Aucune écriture hors transfert et historique : ni stock, ni mouvement, ni commission.
        foreach ($ecritures as $sql) {
            $this->assertMatchesRegularExpression('/"?(transferts_logistiques|transfert_activites|transfert_lignes|notifications)"?/', $sql);
            $this->assertDoesNotMatchRegularExpression('/mouvements_stock|variante_stocks|commission/i', $sql);
        }
    }

    public function test_en_chargement_la_destination_change(): void
    {
        $transfert = $this->makeTransfert(StatutTransfert::CHARGEMENT);

        $this->assertSame($this->lambanyi->id, $this->changer($transfert)->site_destination_id);
        $this->assertSame(0, MouvementStock::count());
    }

    public static function statutsNonEligibles(): array
    {
        return [
            'brouillon' => [StatutTransfert::BROUILLON],
            'réceptionné' => [StatutTransfert::RECEPTION],
            'clôturé' => [StatutTransfert::CLOTURE],
            'annulé' => [StatutTransfert::ANNULE],
            'retourné' => [StatutTransfert::RETOURNE],
        ];
    }

    #[DataProvider('statutsNonEligibles')]
    public function test_changement_refuse_hors_chargement_et_livraison_en_cours(StatutTransfert $statut): void
    {
        $transfert = $this->makeTransfert($statut);

        $this->assertRefuse(fn () => $this->changer($transfert), 'statut');
        $this->assertSame($this->destination->id, $transfert->fresh()->site_destination_id);
        $this->assertCount(0, $this->activites($transfert, 'destination_changee'));
    }

    public function test_une_reception_invalidee_interdit_definitivement_le_changement(): void
    {
        $agentDestination = $this->makeUser('manager', $this->destination);
        $admin = $this->makeUser('admin_entreprise', $this->siege);
        $transfert = $this->makeTransfertEnTransit(30);

        $this->actingAs($agentDestination)->postReception($transfert, 30, ['destination_attendue_id' => $this->destination->id])
            ->assertSessionHasNoErrors();
        $premiere = $transfert->fresh()->premiere_reception_at;
        $this->assertNotNull($premiere);

        $this->actingAs($admin)
            ->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'invalider'])
            ->assertRedirect("/backoffice/logistique/{$transfert->id}");

        $transfert = $transfert->fresh();
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->statut);
        $this->assertNull($transfert->date_arrivee_reelle);
        $this->assertTrue($premiere->equalTo($transfert->premiere_reception_at));

        $this->assertRefuse(fn () => $this->changer($transfert, auteur: $admin), 'statut');
        $this->actingAs($this->agentSource)->postChangement($transfert)->assertForbidden();
        $this->assertSame($this->destination->id, $transfert->fresh()->site_destination_id);
    }

    public function test_une_nouvelle_reception_garde_la_date_de_la_premiere(): void
    {
        $agentDestination = $this->makeUser('manager', $this->destination);
        $admin = $this->makeUser('admin_entreprise', $this->siege);
        $transfert = $this->makeTransfertEnTransit(30);

        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->actingAs($agentDestination)->postReception($transfert, 30)->assertSessionHasNoErrors();
        $this->actingAs($admin)->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'invalider']);

        Carbon::setTestNow('2026-12-05 15:00:00');
        $this->actingAs($agentDestination)->postReception($transfert, 28)->assertSessionHasNoErrors();
        Carbon::setTestNow();

        $this->assertSame('2026-12-01 10:00:00', $transfert->fresh()->premiere_reception_at->format('Y-m-d H:i:s'));
    }

    public function test_une_invalidation_sans_date_connue_conserve_la_date_d_arrivee_effacee(): void
    {
        $admin = $this->makeUser('admin_entreprise', $this->siege);
        $transfert = $this->makeTransfert(StatutTransfert::RECEPTION);
        // Réception antérieure à l'ADR 0077 dont aucune trace n'a été reprise.
        $transfert->update(['date_arrivee_reelle' => '2026-11-20', 'premiere_reception_at' => null]);

        $this->actingAs($admin)->post("/backoffice/logistique/{$transfert->id}/validation-reception", ['decision' => 'invalider']);

        $transfert = $transfert->fresh();
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->statut);
        $this->assertSame('2026-11-20', $transfert->premiere_reception_at->toDateString());
        $this->assertFalse($transfert->isRedirigeable());
    }

    public function test_apres_un_retour_partiel_le_reliquat_part_vers_la_nouvelle_destination(): void
    {
        $transfert = $this->makeTransfertEnTransit(30);
        TransfertRetourService::enregistrer($transfert, [['id' => $this->ligne($transfert)->id, 'quantite' => 10]], MotifRetourTransfert::REFUS_RECEPTION, null);
        $this->assertSame(80, $this->stock($this->source));

        $this->changer($transfert);

        $agentLambanyi = $this->makeUser('manager', $this->lambanyi);
        // Seul le reliquat (chargé 30 − retourné 10) peut être réceptionné.
        $this->actingAs($agentLambanyi)->postReception($transfert, 21)->assertSessionHasErrors('statut');
        $this->actingAs($agentLambanyi)->postReception($transfert, 20, ['destination_attendue_id' => $this->lambanyi->id])
            ->assertSessionHasNoErrors();

        $this->assertSame(StatutTransfert::RECEPTION, $transfert->fresh()->statut);
        $this->assertSame(20, $this->stock($this->lambanyi));
        $this->assertSame(0, $this->stock($this->destination));
        $this->assertSame(80, $this->stock($this->source));
    }

    public function test_apres_un_retour_total_le_changement_est_refuse(): void
    {
        $transfert = $this->makeTransfertEnTransit(30);
        TransfertRetourService::enregistrer($transfert, [['id' => $this->ligne($transfert)->id, 'quantite' => 30]], MotifRetourTransfert::REFUS_RECEPTION, null);

        $this->assertSame(StatutTransfert::RETOURNE, $transfert->fresh()->statut);
        $this->assertRefuse(fn () => $this->changer($transfert), 'statut');
    }

    // ── Motif ─────────────────────────────────────────────────────────────────

    public function test_la_liste_propose_exactement_les_quatre_motifs_dans_l_ordre(): void
    {
        $this->assertSame([
            ['value' => 'erreur_destination_initiale', 'label' => 'Erreur de destination initiale'],
            ['value' => 'demande_site_destinataire', 'label' => 'Demande du site destinataire'],
            ['value' => 'demande_direction', 'label' => 'Demande de la direction'],
            ['value' => 'autre', 'label' => 'Autre'],
        ], MotifChangementDestination::options());
    }

    public static function motifsSansCommentaireObligatoire(): array
    {
        return [
            'erreur de destination initiale' => [MotifChangementDestination::ERREUR_DESTINATION_INITIALE],
            'demande du site destinataire' => [MotifChangementDestination::DEMANDE_SITE_DESTINATAIRE],
            'demande de la direction' => [MotifChangementDestination::DEMANDE_DIRECTION],
        ];
    }

    #[DataProvider('motifsSansCommentaireObligatoire')]
    public function test_le_commentaire_est_facultatif_hors_motif_autre(MotifChangementDestination $motif): void
    {
        $transfert = $this->makeTransfertEnTransit();

        $this->postChangement($transfert, ['motif' => $motif->value])->assertSessionHasNoErrors();
        $this->changer($transfert, $this->kipe, $motif, '  Précision libre  ');

        $traces = $this->activites($transfert, 'destination_changee');
        $sansCommentaire = $traces->firstWhere(fn ($a) => $a->details['nouvelle_destination_id'] === $this->lambanyi->id)->details;
        $avecCommentaire = $traces->firstWhere(fn ($a) => $a->details['nouvelle_destination_id'] === $this->kipe->id)->details;

        $this->assertSame($this->kipe->id, $transfert->fresh()->site_destination_id);
        $this->assertSame($motif->label(), $sansCommentaire['motif']);
        $this->assertSame($motif->value, $sansCommentaire['motif_code']);
        $this->assertNull($sansCommentaire['commentaire']);
        $this->assertSame('Précision libre', $avecCommentaire['commentaire']);
    }

    public function test_le_motif_autre_est_accepte_avec_un_commentaire(): void
    {
        $transfert = $this->makeTransfertEnTransit();

        $this->postChangement($transfert, ['motif' => 'autre', 'commentaire' => '  Route coupée vers Sonfonia  '])
            ->assertSessionHasNoErrors();

        $details = $this->activites($transfert, 'destination_changee')->sole()->details;
        $this->assertSame($this->lambanyi->id, $transfert->fresh()->site_destination_id);
        $this->assertSame('Autre', $details['motif']);
        $this->assertSame('autre', $details['motif_code']);
        $this->assertSame('Route coupée vers Sonfonia', $details['commentaire']);
    }

    public static function commentairesAbsents(): array
    {
        return [
            'absent' => [null],
            'vide' => [''],
            'espaces' => ['   '],
            'blancs divers' => ["\n\t  "],
        ];
    }

    #[DataProvider('commentairesAbsents')]
    public function test_le_motif_autre_sans_commentaire_est_refuse_par_le_service(?string $commentaire): void
    {
        $transfert = $this->makeTransfertEnTransit();

        $this->assertRefuse(
            fn () => $this->changer($transfert, motif: MotifChangementDestination::AUTRE, commentaire: $commentaire),
            'commentaire',
            ChangementDestinationTransfertService::MESSAGE_COMMENTAIRE_REQUIS,
        );
        $this->assertSame($this->destination->id, $transfert->fresh()->site_destination_id);
        $this->assertCount(0, $this->activites($transfert, 'destination_changee'));
    }

    public function test_le_commentaire_est_limite_a_1000_caracteres_sans_ses_espaces_de_bord(): void
    {
        $transfert = $this->makeTransfertEnTransit();
        $long = str_repeat('é', 1000);

        $this->assertRefuse(
            fn () => $this->changer($transfert, motif: MotifChangementDestination::AUTRE, commentaire: str_repeat('a', 1001)),
            'commentaire',
            ChangementDestinationTransfertService::MESSAGE_COMMENTAIRE_TROP_LONG,
        );

        $this->changer($transfert, motif: MotifChangementDestination::AUTRE, commentaire: "  {$long}  ");

        $this->assertSame($long, $this->activites($transfert, 'destination_changee')->sole()->details['commentaire']);
    }

    public function test_le_controleur_refuse_un_motif_absent_ou_hors_liste(): void
    {
        $transfert = $this->makeTransfertEnTransit();

        $this->postChangement($transfert, ['motif' => null])->assertSessionHasErrors(['motif' => 'Choisissez le motif du changement.']);
        $this->postChangement($transfert, ['motif' => 'Besoin urgent à Lambanyi'])->assertSessionHasErrors('motif');
        $this->postChangement($transfert, ['motif' => 'AUTRE'])->assertSessionHasErrors('motif');

        $this->assertSame($this->destination->id, $transfert->fresh()->site_destination_id);
        $this->assertCount(0, $this->activites($transfert, 'destination_changee'));
    }

    public function test_le_controleur_refuse_autre_sans_commentaire_et_un_commentaire_trop_long(): void
    {
        $transfert = $this->makeTransfertEnTransit();

        $this->postChangement($transfert, ['motif' => 'autre'])
            ->assertSessionHasErrors(['commentaire' => ChangementDestinationTransfertService::MESSAGE_COMMENTAIRE_REQUIS]);
        $this->postChangement($transfert, ['motif' => 'autre', 'commentaire' => '   '])
            ->assertSessionHasErrors(['commentaire' => ChangementDestinationTransfertService::MESSAGE_COMMENTAIRE_REQUIS]);
        $this->postChangement($transfert, ['motif' => 'demande_direction', 'commentaire' => str_repeat('a', 1001)])
            ->assertSessionHasErrors(['commentaire' => ChangementDestinationTransfertService::MESSAGE_COMMENTAIRE_TROP_LONG]);

        $this->assertSame($this->destination->id, $transfert->fresh()->site_destination_id);
        $this->assertCount(0, $this->activites($transfert, 'destination_changee'));
    }

    // ── Destination ───────────────────────────────────────────────────────────

    public function test_destinations_refusees(): void
    {
        $transfert = $this->makeTransfertEnTransit();
        $autreOrg = Organization::factory()->create();
        $etranger = $this->makeSite('Ailleurs', $autreOrg);
        $supprime = $this->makeSite('Supprimé');
        $supprime->delete();

        foreach ([$this->destination, $this->source, $etranger, $supprime] as $site) {
            $this->assertRefuse(fn () => $this->changer($transfert, $site), 'nouvelle_destination_id');
        }
        $this->postChangement($transfert, ['nouvelle_destination_id' => 'inexistant'])->assertSessionHasErrors('nouvelle_destination_id');

        $this->assertSame($this->destination->id, $transfert->fresh()->site_destination_id);
        $this->assertCount(0, $this->activites($transfert, 'destination_changee'));
    }

    public function test_un_site_inactif_ou_suspendu_est_accepte_comme_a_la_creation(): void
    {
        $transfert = $this->makeTransfertEnTransit();
        $inactif = $this->makeSite('Fermé');
        $inactif->update(['statut' => SiteStatut::INACTIVE]);
        $suspendu = $this->makeSite('Suspendu');
        $suspendu->update(['statut' => SiteStatut::SUSPENDUE]);

        $this->changer($transfert, $inactif);
        $this->assertSame($inactif->id, $transfert->fresh()->site_destination_id);

        $this->changer($transfert, $suspendu);
        $this->assertSame($suspendu->id, $transfert->fresh()->site_destination_id);
    }

    public function test_seconde_redirection_avec_destination_perimee_refusee(): void
    {
        $transfert = $this->makeTransfertEnTransit();

        // Les deux utilisateurs ont ouvert la fiche quand le transfert allait à Sonfonia.
        $this->changer($transfert, $this->lambanyi, destinationAttendueId: $this->destination->id);
        $this->assertRefuse(
            fn () => $this->changer($transfert, $this->kipe, destinationAttendueId: $this->destination->id),
            'nouvelle_destination_id',
            ChangementDestinationTransfertService::MESSAGE_DESTINATION_CHANGEE,
        );

        $this->assertSame($this->lambanyi->id, $transfert->fresh()->site_destination_id);
        $this->assertCount(1, $this->activites($transfert, 'destination_changee'));
    }

    // ── Historique ────────────────────────────────────────────────────────────

    public function test_chaque_redirection_garde_sa_trace_avec_les_noms_du_moment(): void
    {
        $transfert = $this->makeTransfertEnTransit();

        Carbon::setTestNow('2026-12-07 09:15:00');
        $this->changer($transfert, $this->lambanyi, MotifChangementDestination::ERREUR_DESTINATION_INITIALE);
        Carbon::setTestNow('2026-12-07 11:40:00');
        $admin = $this->makeUser('admin_entreprise', $this->siege);
        $this->changer($transfert, $this->kipe, MotifChangementDestination::AUTRE, 'Client absent à Lambanyi', auteur: $admin);
        Carbon::setTestNow();

        $this->lambanyi->update(['nom' => 'Lambanyi Nord']);

        $traces = $this->activites($transfert, 'destination_changee');
        $this->assertCount(2, $traces);

        $this->assertSame($this->agentSource->id, $traces[0]->user_id);
        $this->assertSame('2026-12-07 09:15:00', $traces[0]->created_at->format('Y-m-d H:i:s'));
        $this->assertSameSansOrdre([
            'ancienne_destination_id' => $this->destination->id,
            'ancienne_destination' => 'Sonfonia',
            'nouvelle_destination_id' => $this->lambanyi->id,
            'nouvelle_destination' => 'Lambanyi',
            'motif' => 'Erreur de destination initiale',
            'motif_code' => 'erreur_destination_initiale',
            'commentaire' => null,
            'statut' => 'transit',
            'statut_label' => 'Livraison en cours',
            'ancienne_date_arrivee_prevue' => today()->toDateString(),
            'nouvelle_date_arrivee_prevue' => today()->toDateString(),
        ], $traces[0]->details);

        $this->assertSame($admin->id, $traces[1]->user_id);
        $this->assertSame('Lambanyi', $traces[1]->details['ancienne_destination']);
        $this->assertSame('Kipé', $traces[1]->details['nouvelle_destination']);
        $this->assertSame('Autre', $traces[1]->details['motif']);
        $this->assertSame('autre', $traces[1]->details['motif_code']);
        $this->assertSame('Client absent à Lambanyi', $traces[1]->details['commentaire']);
        $this->assertSame('a changé la destination du transfert', $traces[1]->action_label);
    }

    public function test_un_echec_en_cours_d_enregistrement_ne_laisse_aucune_modification(): void
    {
        Notification::fake();
        $transfert = $this->makeTransfertEnTransit();
        $this->ligne($transfert)->update(['quantite_recue' => 28, 'ecart_type' => TypeEcartLogistique::MANQUANT->value, 'ecart_motif' => 'Casse']);

        TransfertActivite::creating(fn () => throw new RuntimeException('Panne'));

        try {
            $this->changer($transfert);
            $this->fail('L\'échec aurait dû remonter.');
        } catch (RuntimeException) {
        }

        $this->assertSame($this->destination->id, $transfert->fresh()->site_destination_id);
        $this->assertSame(28, $this->ligne($transfert)->quantite_recue);
        Notification::assertNothingSent();
    }

    public function test_date_d_arrivee_prevue_facultative_jamais_dans_le_passe(): void
    {
        $transfert = $this->makeTransfertEnTransit();
        $demain = today()->addDay()->toDateString();

        $this->assertRefuse(fn () => $this->changer($transfert, date: today()->subDay()->toDateString()), 'date_arrivee_prevue');
        $this->postChangement($transfert, ['date_arrivee_prevue' => today()->subDay()->toDateString()])->assertSessionHasErrors('date_arrivee_prevue');

        $this->changer($transfert, $this->lambanyi);
        $this->assertSame(today()->toDateString(), $transfert->fresh()->date_arrivee_prevue->toDateString());

        $this->changer($transfert, $this->kipe, date: $demain);
        $this->assertSame($demain, $transfert->fresh()->date_arrivee_prevue->toDateString());
        $this->assertSame($demain, $this->activites($transfert, 'destination_changee')->last()->details['nouvelle_date_arrivee_prevue']);
    }

    // ── Réception commencée et réception concurrente ─────────────────────────

    public function test_la_reception_commencee_par_l_ancienne_destination_est_effacee_et_tracee(): void
    {
        $transfert = $this->makeTransfertEnTransit(30);
        $ligne = $this->ligne($transfert);
        $ligne->update(['quantite_recue' => 28, 'ecart_type' => TypeEcartLogistique::MANQUANT->value, 'ecart_motif' => 'Deux packs manquants']);

        $this->changer($transfert);

        $ligne->refresh();
        $this->assertNull($ligne->quantite_recue);
        $this->assertNull($ligne->ecart_type);
        $this->assertNull($ligne->ecart_motif);

        $trace = $this->activites($transfert, 'reception_saisie_effacee')->sole();
        $this->assertSame('Sonfonia', $trace->details['ancienne_destination']);
        $this->assertSameSansOrdre([[
            'ligne_id' => $ligne->id,
            'produit' => 'Eau 19L',
            'quantite_recue' => 28,
            'ecart_type' => 'manquant',
            'ecart_motif' => 'Deux packs manquants',
        ]], $trace->details['lignes']);
    }

    public function test_sans_reception_commencee_aucune_trace_d_effacement(): void
    {
        $transfert = $this->makeTransfertEnTransit();

        $this->changer($transfert);

        $this->assertCount(0, $this->activites($transfert, 'reception_saisie_effacee'));
    }

    public function test_l_ancienne_destination_ne_peut_plus_receptionner(): void
    {
        $agentDestination = $this->makeUser('manager', $this->destination);
        $transfert = $this->makeTransfertEnTransit();
        $this->changer($transfert);

        $this->actingAs($agentDestination)->postReception($transfert, 30)->assertForbidden();

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertSame(0, $this->stock($this->destination));
        $this->assertSame(0, $this->stock($this->lambanyi));
    }

    public function test_reception_ouverte_avant_la_redirection_refusee_sous_verrou(): void
    {
        $agentDestination = $this->makeUser('manager', $this->destination);
        $transfert = $this->makeTransfertEnTransit();
        // L'agent de Sonfonia a ouvert la réception (droits vérifiés) avant que la redirection ne passe.
        $vuParLAgent = $transfert->fresh();
        $this->changer($transfert);

        $this->assertRefuse(fn () => TransfertLogistiqueService::avancerStatut(
            $vuParLAgent,
            StatutTransfert::TRANSIT,
            [['id' => $this->ligne($transfert)->id, 'quantite_recue' => 30, 'ecart_type' => TypeEcartLogistique::CONFORME->value]],
            $this->destination->id,
            $agentDestination,
        ), 'statut', TransfertLogistiqueService::MESSAGE_DESTINATION_CHANGEE);

        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertNull($this->ligne($transfert)->quantite_recue);
        $this->assertSame(0, $this->stock($this->lambanyi));
        $this->assertSame(0, $this->stock($this->destination));
        $this->assertNull($transfert->fresh()->premiere_reception_at);
    }

    public function test_droits_du_receptionnaire_reverifies_sous_verrou_sans_destination_attendue(): void
    {
        $agentDestination = $this->makeUser('manager', $this->destination);
        $transfert = $this->makeTransfertEnTransit();
        $this->changer($transfert);

        $this->assertRefuse(fn () => TransfertLogistiqueService::avancerStatut(
            $transfert->fresh(),
            StatutTransfert::TRANSIT,
            [['id' => $this->ligne($transfert)->id, 'quantite_recue' => 30, 'ecart_type' => TypeEcartLogistique::CONFORME->value]],
            null,
            $agentDestination,
        ), 'statut');
    }

    public function test_un_administrateur_qui_receptionne_une_destination_perimee_est_refuse(): void
    {
        $admin = $this->makeUser('admin_entreprise', $this->siege);
        $transfert = $this->makeTransfertEnTransit();
        $this->changer($transfert);

        $this->actingAs($admin)->postReception($transfert, 30, ['destination_attendue_id' => $this->destination->id])
            ->assertSessionHasErrors(['statut' => TransfertLogistiqueService::MESSAGE_DESTINATION_CHANGEE]);
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
    }

    public function test_la_nouvelle_destination_receptionne_puis_plus_aucun_changement(): void
    {
        $agentLambanyi = $this->makeUser('manager', $this->lambanyi);
        $transfert = $this->makeTransfertEnTransit(30);
        $this->changer($transfert);

        $this->actingAs($agentLambanyi)->postReception($transfert, 30, ['destination_attendue_id' => $this->lambanyi->id])
            ->assertSessionHasNoErrors();

        $transfert = $transfert->fresh();
        $this->assertSame(StatutTransfert::RECEPTION, $transfert->statut);
        $this->assertNotNull($transfert->premiere_reception_at);
        $this->assertSame(30, $this->stock($this->lambanyi));
        $this->assertSame(0, $this->stock($this->destination));
        $this->assertSame(1, MouvementStock::where('site_id', $this->lambanyi->id)->where('type', 'entree')->count());
        $this->assertRefuse(fn () => $this->changer($transfert, $this->kipe), 'statut');
    }

    public function test_api_reception_de_l_ancienne_destination_refusee_apres_redirection(): void
    {
        $agentDestination = $this->makeUser('manager', $this->destination);
        $agentLambanyi = $this->makeUser('manager', $this->lambanyi);
        $transfert = $this->makeTransfertEnTransit(30);
        $this->changer($transfert);
        $saisie = ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_recue' => 30,
            'ecart_type' => TypeEcartLogistique::CONFORME->value,
        ]]];

        $this->actingAs($agentDestination)
            ->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), $saisie)
            ->assertForbidden();
        $this->actingAs($agentDestination)
            ->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert))
            ->assertForbidden();

        // Destination vue périmée côté application : refus explicite, rien d'enregistré.
        $this->actingAs($agentLambanyi)
            ->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), $saisie + ['destination_attendue_id' => $this->destination->id])
            ->assertStatus(422)
            ->assertJsonPath('message', TransfertLogistiqueService::MESSAGE_DESTINATION_CHANGEE)
            ->assertJsonPath('code', DestinationAttendueReception::CODE_DESTINATION_CHANGEE);
        $this->assertNull($this->ligne($transfert)->quantite_recue);

        $this->actingAs($agentLambanyi)
            ->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), $saisie + ['destination_attendue_id' => $this->lambanyi->id])
            ->assertOk();
        $this->actingAs($agentLambanyi)
            ->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert), ['destination_attendue_id' => $this->destination->id])
            ->assertStatus(422)
            ->assertJsonPath('message', TransfertLogistiqueService::MESSAGE_DESTINATION_CHANGEE)
            ->assertJsonPath('code', DestinationAttendueReception::CODE_DESTINATION_CHANGEE);
        $this->actingAs($agentLambanyi)
            ->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert), ['destination_attendue_id' => $this->lambanyi->id])
            ->assertOk();

        $this->assertSame(30, $this->stock($this->lambanyi));
    }

    private function saisieApi(TransfertLogistique $transfert): array
    {
        return ['lignes' => [[
            'id' => $this->ligne($transfert)->id,
            'quantite_recue' => 30,
            'ecart_type' => TypeEcartLogistique::CONFORME->value,
        ]]];
    }

    public function test_api_reception_sans_destination_acceptee_tant_que_le_reglage_est_desactive(): void
    {
        config(['logistique.reception_api_destination_obligatoire' => false]);
        $agentDestination = $this->makeUser('manager', $this->destination);
        $transfert = $this->makeTransfertEnTransit(30);

        $this->actingAs($agentDestination)
            ->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), $this->saisieApi($transfert))
            ->assertOk();
        $this->actingAs($agentDestination)
            ->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert))
            ->assertOk();

        $this->assertSame(30, $this->stock($this->destination));
    }

    public function test_api_reception_sans_destination_refusee_une_fois_le_reglage_active(): void
    {
        config(['logistique.reception_api_destination_obligatoire' => true]);
        $agentDestination = $this->makeUser('manager', $this->destination);
        $transfert = $this->makeTransfertEnTransit(30);

        $this->actingAs($agentDestination)
            ->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), $this->saisieApi($transfert))
            ->assertStatus(422)
            ->assertJsonPath('errors.destination_attendue_id.0', DestinationAttendueReception::MESSAGE_MANQUANTE);
        $this->assertNull($this->ligne($transfert)->quantite_recue);

        $this->actingAs($agentDestination)
            ->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), $this->saisieApi($transfert) + ['destination_attendue_id' => $this->destination->id])
            ->assertOk();

        $this->actingAs($agentDestination)
            ->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert))
            ->assertStatus(422)
            ->assertJsonPath('errors.destination_attendue_id.0', DestinationAttendueReception::MESSAGE_MANQUANTE);
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
        $this->assertSame(0, $this->stock($this->destination));

        $this->actingAs($agentDestination)
            ->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert), ['destination_attendue_id' => $this->destination->id])
            ->assertOk();
        $this->assertSame(30, $this->stock($this->destination));
    }

    public function test_api_reception_sans_destination_tracee_pour_controler_les_anciennes_applications(): void
    {
        config(['logistique.reception_api_destination_obligatoire' => false]);
        Log::spy();
        $agentDestination = $this->makeUser('manager', $this->destination);
        $transfert = $this->makeTransfertEnTransit(30);

        $this->actingAs($agentDestination)
            ->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), $this->saisieApi($transfert))
            ->assertOk();
        $this->actingAs($agentDestination)
            ->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert), ['destination_attendue_id' => $this->destination->id])
            ->assertOk();

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $contexte) => $message === DestinationAttendueReception::TRACE_ABSENCE
            && $contexte['transfert_id'] === $transfert->id
            && $contexte['user_id'] === $agentDestination->id
            && $contexte['route'] === 'api.backoffice.logistique.transferts.reception');
    }

    public function test_api_reglage_active_destination_perimee_toujours_refusee(): void
    {
        config(['logistique.reception_api_destination_obligatoire' => true]);
        $agentLambanyi = $this->makeUser('manager', $this->lambanyi);
        $transfert = $this->makeTransfertEnTransit(30);
        $this->changer($transfert);

        $this->actingAs($agentLambanyi)
            ->putJson(route('api.backoffice.logistique.transferts.reception', $transfert), $this->saisieApi($transfert) + ['destination_attendue_id' => $this->destination->id])
            ->assertStatus(422)
            ->assertJsonPath('message', TransfertLogistiqueService::MESSAGE_DESTINATION_CHANGEE);
        $this->actingAs($agentLambanyi)
            ->postJson(route('api.backoffice.logistique.transferts.valider-reception', $transfert), ['destination_attendue_id' => $this->destination->id])
            ->assertStatus(422);
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
    }

    // ── Permissions et organisations ──────────────────────────────────────────

    public function test_agent_du_site_source_change_la_destination(): void
    {
        $transfert = $this->makeTransfertEnTransit();

        $this->postChangement($transfert)
            ->assertRedirect("/backoffice/logistique/{$transfert->id}")
            ->assertSessionHas('success');

        $this->assertSame($this->lambanyi->id, $transfert->fresh()->site_destination_id);
    }

    public function test_la_permission_dediee_est_exigee_de_tous_sauf_du_super_admin(): void
    {
        $sansPermission = ['logistique.read', 'logistique.update'];
        $transfert = $this->makeTransfertEnTransit();

        foreach ([
            $this->makeUser('manager', $this->source, $sansPermission),
            $this->makeUser('admin_entreprise', $this->siege, $sansPermission),
            $this->makeUser(User::ROLE_SUPERVISEUR, $this->siege, $sansPermission),
        ] as $utilisateur) {
            $this->actingAs($utilisateur)->postChangement($transfert)->assertForbidden();
        }
        $this->assertSame($this->destination->id, $transfert->fresh()->site_destination_id);

        $superAdmin = $this->makeUser('super_admin', null, []);
        $this->actingAs($superAdmin)->postChangement($transfert)->assertSessionHas('success');
        $this->assertSame($this->lambanyi->id, $transfert->fresh()->site_destination_id);
    }

    public function test_administrateur_et_superviseur_agissent_sans_rattachement_au_site_source(): void
    {
        $transfert = $this->makeTransfertEnTransit();

        $this->actingAs($this->makeUser('admin_entreprise', $this->siege))->postChangement($transfert)->assertSessionHas('success');
        $this->actingAs($this->makeUser(User::ROLE_SUPERVISEUR, $this->siege))
            ->postChangement($transfert->fresh(), ['nouvelle_destination_id' => $this->kipe->id])
            ->assertSessionHas('success');

        $this->assertSame($this->kipe->id, $transfert->fresh()->site_destination_id);
    }

    public function test_les_agents_des_destinations_ne_peuvent_pas_rediriger(): void
    {
        $agentDestination = $this->makeUser('manager', $this->destination);
        $agentLambanyi = $this->makeUser('manager', $this->lambanyi);
        $transfert = $this->makeTransfertEnTransit();

        $this->actingAs($agentDestination)->postChangement($transfert)->assertForbidden();

        $this->actingAs($this->agentSource)->postChangement($transfert)->assertSessionHas('success');
        $this->actingAs($agentLambanyi)->postChangement($transfert->fresh(), ['nouvelle_destination_id' => $this->kipe->id])->assertForbidden();
        $this->actingAs($agentDestination)->postChangement($transfert->fresh(), ['nouvelle_destination_id' => $this->kipe->id])->assertForbidden();

        $this->assertSame($this->lambanyi->id, $transfert->fresh()->site_destination_id);
    }

    public function test_le_super_admin_ne_contourne_pas_l_eligibilite(): void
    {
        $superAdmin = $this->makeUser('super_admin', null, []);
        $transfert = $this->makeTransfert(StatutTransfert::RECEPTION);

        $this->actingAs($superAdmin)->postChangement($transfert)->assertSessionHasErrors('statut');
        $this->assertSame($this->destination->id, $transfert->fresh()->site_destination_id);
    }

    public function test_isolation_organisationnelle(): void
    {
        $autreOrg = Organization::factory()->create();
        Feature::for($autreOrg)->activate(ModuleFeature::LOGISTIQUE);
        $etranger = $this->makeUser('admin_entreprise', $this->makeSite('Ailleurs', $autreOrg), self::PERMISSIONS, $autreOrg);
        $transfert = $this->makeTransfertEnTransit();

        $statut = $this->actingAs($etranger)->postChangement($transfert)->status();

        $this->assertContains($statut, [403, 404]);
        $this->assertSame($this->destination->id, $transfert->fresh()->site_destination_id);
    }

    public function test_migration_accorde_la_permission_aux_roles_systeme_administrateur_et_manager(): void
    {
        $admin = Role::firstOrCreate(['name' => 'admin_entreprise', 'guard_name' => 'web']);
        $manager = Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'web']);
        $commerciale = Role::create(['name' => 'commerciale', 'guard_name' => 'web']);
        $commerciale->givePermissionTo('logistique.update');

        $migration = $this->migration('2026_12_07_100200_backfill_logistique_changer_destination_permission.php');
        $migration->up();
        $migration->up();

        $this->assertTrue($admin->fresh()->hasPermissionTo('logistique.changer_destination'));
        $this->assertTrue($manager->fresh()->hasPermissionTo('logistique.changer_destination'));
        $this->assertFalse($commerciale->fresh()->hasPermissionTo('logistique.changer_destination'));
        $this->assertSame(1, Permission::where('name', 'logistique.changer_destination')->count());
        $this->assertSame(1, $admin->fresh()->permissions()->where('name', 'logistique.changer_destination')->count());
    }

    // ── Notifications ─────────────────────────────────────────────────────────

    public function test_notifications_ancienne_et_nouvelle_destination_et_administrateurs(): void
    {
        Notification::fake();
        $agentAncienne = $this->makeUser('manager', $this->destination);
        $lecteurAncienne = $this->makeUser('manager', $this->destination, ['logistique.read']);
        $agentNouvelle = $this->makeUser('manager', $this->lambanyi);
        $admin = $this->makeUser('admin_entreprise', $this->siege);
        $adminNouvelle = $this->makeUser('admin_entreprise', $this->lambanyi);
        $agentKipe = $this->makeUser('manager', $this->kipe);
        $autreOrg = Organization::factory()->create();
        $adminAutreOrg = $this->makeUser('admin_entreprise', null, self::PERMISSIONS, $autreOrg);
        $transfert = $this->makeTransfertEnTransit();

        $this->changer($transfert);

        $pour = fn (string $destinataire) => fn (DestinationTransfertChangeeNotification $n, array $canaux, User $u) => $canaux === ['database']
            && $n->toArray($u)['destinataire'] === $destinataire
            && $n->toArray($u)['resource'] === ['type' => 'transfert_logistique', 'id' => $transfert->id]
            && $n->toArray($u)['motif'] === self::MOTIF->label()
            && $n->toArray($u)['motif_code'] === self::MOTIF->value
            && $n->toArray($u)['commentaire'] === null;

        Notification::assertSentTo($agentNouvelle, DestinationTransfertChangeeNotification::class, $pour(DestinationTransfertChangeeNotification::NOUVELLE_DESTINATION));
        // Un administrateur rattaché à la nouvelle destination ne reçoit que le message à réceptionner.
        Notification::assertSentToTimes($adminNouvelle, DestinationTransfertChangeeNotification::class, 1);
        Notification::assertSentTo($adminNouvelle, DestinationTransfertChangeeNotification::class, $pour(DestinationTransfertChangeeNotification::NOUVELLE_DESTINATION));
        Notification::assertSentTo($agentAncienne, DestinationTransfertChangeeNotification::class, $pour(DestinationTransfertChangeeNotification::ANCIENNE_DESTINATION));
        Notification::assertSentTo($admin, DestinationTransfertChangeeNotification::class, $pour(DestinationTransfertChangeeNotification::ADMINISTRATEUR));
        Notification::assertNotSentTo([$this->agentSource, $lecteurAncienne, $agentKipe, $adminAutreOrg], DestinationTransfertChangeeNotification::class);

        Bus::assertDispatched(DispatchPushNotificationsJob::class, fn (DispatchPushNotificationsJob $job) => $job->payload['data'] === ['type' => 'transfer.destination_changed', 'transfert_id' => $transfert->id]
            && $job->userIds === [$agentNouvelle->id, $adminNouvelle->id]
            && $job->payload['title'] === 'Transfert à réceptionner');
        Bus::assertDispatched(DispatchPushNotificationsJob::class, fn (DispatchPushNotificationsJob $job) => $job->userIds === [$agentAncienne->id]
            && $job->payload['title'] === 'Transfert redirigé');
        Bus::assertDispatched(DispatchPushNotificationsJob::class, fn (DispatchPushNotificationsJob $job) => $job->userIds === [$admin->id]
            && $job->payload['title'] === 'Changement de destination');
    }

    /** Équipe affectée au transfert : un livreur avec compte, un sans compte. */
    private function affecterEquipe(TransfertLogistique $transfert, array $comptes): EquipeLivraison
    {
        $equipe = EquipeLivraison::create([
            'organization_id' => $this->org->id,
            'vehicule_id' => $this->vehicule->id,
            'nom' => 'Équipe Matoto',
            'is_active' => true,
        ]);
        foreach (array_values($comptes) as $ordre => $compte) {
            $livreur = Livreur::factory()->create([
                'organization_id' => $this->org->id,
                'user_id' => $compte?->id,
            ]);
            EquipeLivreur::create(['equipe_id' => $equipe->id, 'livreur_id' => $livreur->id, 'role' => 'chauffeur', 'ordre' => $ordre + 1]);
        }
        $transfert->update(['equipe_livraison_id' => $equipe->id]);

        return $equipe;
    }

    public function test_le_livreur_de_l_equipe_affectee_avec_compte_est_notifie(): void
    {
        Notification::fake();
        $compteLivreur = User::factory()->create(['organization_id' => $this->org->id]);
        $compteInactif = User::factory()->create(['organization_id' => $this->org->id, 'is_active' => false]);
        $transfert = $this->makeTransfertEnTransit();
        $this->affecterEquipe($transfert, [$compteLivreur, null, $compteInactif]);

        $this->changer($transfert);

        Notification::assertSentToTimes($compteLivreur, DestinationTransfertChangeeNotification::class, 1);
        Notification::assertSentTo($compteLivreur, DestinationTransfertChangeeNotification::class, function (DestinationTransfertChangeeNotification $n, array $canaux, User $u) use ($transfert) {
            $donnees = $n->toArray($u);

            return $donnees['destinataire'] === DestinationTransfertChangeeNotification::LIVREUR
                && $donnees['resource'] === ['type' => 'transfert_logistique', 'id' => $transfert->id]
                && str_contains($donnees['message'], 'livrez désormais à Lambanyi (et non plus à Sonfonia)');
        });
        Notification::assertNotSentTo($compteInactif, DestinationTransfertChangeeNotification::class);
        Bus::assertDispatched(DispatchPushNotificationsJob::class, fn (DispatchPushNotificationsJob $job) => $job->userIds === [$compteLivreur->id]
            && $job->payload['title'] === 'Destination de livraison modifiée'
            && $job->payload['data'] === ['type' => 'transfer.destination_changed', 'transfert_id' => $transfert->id]);
    }

    public function test_sans_equipe_ou_sans_compte_aucun_livreur_notifie(): void
    {
        Notification::fake();
        $sansEquipe = $this->makeTransfertEnTransit();
        $this->changer($sansEquipe);

        $sansCompte = $this->makeTransfertEnTransit();
        $this->affecterEquipe($sansCompte, [null]);
        $this->changer($sansCompte);

        Bus::assertNotDispatched(DispatchPushNotificationsJob::class, fn (DispatchPushNotificationsJob $job) => $job->payload['title'] === 'Destination de livraison modifiée');
    }

    public function test_un_livreur_deja_notifie_comme_agent_ou_auteur_ne_recoit_pas_de_second_message(): void
    {
        Notification::fake();
        $agentLambanyiLivreur = $this->makeUser('manager', $this->lambanyi);
        $transfert = $this->makeTransfertEnTransit();
        $this->affecterEquipe($transfert, [$agentLambanyiLivreur, $this->agentSource]);

        $this->changer($transfert);

        Notification::assertSentToTimes($agentLambanyiLivreur, DestinationTransfertChangeeNotification::class, 1);
        Notification::assertSentTo($agentLambanyiLivreur, DestinationTransfertChangeeNotification::class, fn (DestinationTransfertChangeeNotification $n, array $c, User $u) => $n->toArray($u)['destinataire'] === DestinationTransfertChangeeNotification::NOUVELLE_DESTINATION);
        Notification::assertNotSentTo($this->agentSource, DestinationTransfertChangeeNotification::class);
        Bus::assertNotDispatched(DispatchPushNotificationsJob::class, fn (DispatchPushNotificationsJob $job) => $job->payload['title'] === 'Destination de livraison modifiée');
    }

    public function test_le_livreur_retrouve_la_redirection_dans_ses_notifications_mobiles(): void
    {
        $compteLivreur = User::factory()->create(['organization_id' => $this->org->id]);
        $transfert = $this->makeTransfertEnTransit();
        $this->affecterEquipe($transfert, [$compteLivreur]);

        $this->changer($transfert);

        $this->actingAs($compteLivreur, 'sanctum')
            ->getJson('/api/v1/mobile/notifications')
            ->assertOk()
            ->assertJsonFragment(['type' => 'transfer.destination_changed', 'titre' => 'Destination de livraison modifiée']);
    }

    public function test_messages_des_notifications(): void
    {
        $transfert = $this->makeTransfertEnTransit();
        $changement = [
            'transfert_id' => $transfert->id,
            'reference' => 'TRF-071226-001',
            'site_source' => 'Matoto',
            'ancienne_destination' => 'Sonfonia',
            'nouvelle_destination' => 'Lambanyi',
            'motif' => self::MOTIF->label(),
            'motif_code' => self::MOTIF->value,
            'commentaire' => null,
            'auteur' => 'Agent',
            'change_le' => now()->toIso8601String(),
        ];

        $nouvelle = (new DestinationTransfertChangeeNotification($changement, DestinationTransfertChangeeNotification::NOUVELLE_DESTINATION))->toArray($this->agentSource);
        $ancienne = (new DestinationTransfertChangeeNotification($changement, DestinationTransfertChangeeNotification::ANCIENNE_DESTINATION))->toArray($this->agentSource);

        $this->assertSame('transfert_destination_changee', $nouvelle['type']);
        $this->assertStringContainsString('désormais destiné à Lambanyi (au lieu de Sonfonia)', $nouvelle['message']);
        $this->assertStringContainsString("n'est plus destiné à Sonfonia : il est redirigé vers Lambanyi", $ancienne['message']);
        $this->assertStringEndsWith('Motif : Demande du site destinataire', $ancienne['message']);

        $avecCommentaire = array_merge($changement, [
            'motif' => 'Autre',
            'motif_code' => 'autre',
            'commentaire' => 'Route coupée vers Sonfonia',
        ]);
        $admin = (new DestinationTransfertChangeeNotification($avecCommentaire, DestinationTransfertChangeeNotification::ADMINISTRATEUR))->toArray($this->agentSource);
        $this->assertStringEndsWith('Motif : Autre — Route coupée vers Sonfonia', $admin['message']);
        $this->assertSame('Route coupée vers Sonfonia', $admin['commentaire']);
        $this->assertSame('autre', $admin['motif_code']);

        $long = (new DestinationTransfertChangeeNotification(array_merge($avecCommentaire, ['commentaire' => str_repeat('x', 400)]), DestinationTransfertChangeeNotification::ADMINISTRATEUR))->toArray($this->agentSource);
        $this->assertStringEndsWith('...', $long['message']);
        $this->assertSame(400, mb_strlen($long['commentaire']));
    }

    public function test_une_redirection_refusee_ne_notifie_rien(): void
    {
        Notification::fake();
        $this->makeUser('manager', $this->lambanyi);
        $transfert = $this->makeTransfert(StatutTransfert::RECEPTION);

        $this->assertRefuse(fn () => $this->changer($transfert), 'statut');

        Notification::assertNothingSent();
        Bus::assertNotDispatched(DispatchPushNotificationsJob::class);
    }

    // ── Reprise de premiere_reception_at ──────────────────────────────────────

    public function test_reprise_des_premieres_receptions_existantes(): void
    {
        $invalide = $this->makeTransfert(StatutTransfert::TRANSIT);
        TransfertActivite::create(['transfert_logistique_id' => $invalide->id, 'action' => 'reception_validee'])
            ->forceFill(['created_at' => '2026-11-10 08:00:00'])->save();
        TransfertActivite::create(['transfert_logistique_id' => $invalide->id, 'action' => 'reception_invalidee'])
            ->forceFill(['created_at' => '2026-11-12 08:00:00'])->save();

        $entreeAnnulee = $this->makeTransfert(StatutTransfert::TRANSIT);
        $mouvement = MouvementStock::create([
            'organization_id' => $this->org->id,
            'produit_variante_id' => $this->varianteId,
            'site_id' => $this->destination->id,
            'type' => 'entree',
            'quantite' => 5,
            'stock_avant' => 0,
            'stock_apres' => 5,
            'source_type' => TransfertLigne::class,
            'source_id' => $this->ligne($entreeAnnulee)->id,
        ]);
        $mouvement->forceFill(['created_at' => '2026-11-15 14:30:00'])->save();

        $receptionne = $this->makeTransfert(StatutTransfert::RECEPTION);
        DB::table('transferts_logistiques')->where('id', $receptionne->id)->update(['date_arrivee_reelle' => '2026-11-20']);

        // Trace horodatée le jour de l'arrivée : son heure prime sur la date seule (00:00).
        $horodate = $this->makeTransfert(StatutTransfert::RECEPTION);
        DB::table('transferts_logistiques')->where('id', $horodate->id)->update(['date_arrivee_reelle' => '2026-11-22']);
        TransfertActivite::create(['transfert_logistique_id' => $horodate->id, 'action' => 'reception_validee'])
            ->forceFill(['created_at' => '2026-11-22 10:32:00'])->save();

        $jamaisArrive = $this->makeTransfert(StatutTransfert::TRANSIT);
        TransfertActivite::create(['transfert_logistique_id' => $jamaisArrive->id, 'action' => 'chargement_valide']);

        $dejaRenseigne = $this->makeTransfert(StatutTransfert::RECEPTION);
        DB::table('transferts_logistiques')->where('id', $dejaRenseigne->id)->update([
            'date_arrivee_reelle' => '2026-11-01',
            'premiere_reception_at' => '2026-11-25 10:00:00',
        ]);

        $migration = $this->migration('2026_12_07_100100_backfill_premiere_reception_at_transferts_logistiques.php');
        $migration->up();
        $migration->up();

        $date = fn (TransfertLogistique $t) => $t->fresh()->premiere_reception_at?->format('Y-m-d H:i:s');
        $this->assertSame('2026-11-10 08:00:00', $date($invalide));
        $this->assertSame('2026-11-15 14:30:00', $date($entreeAnnulee));
        $this->assertSame('2026-11-20 00:00:00', $date($receptionne));
        $this->assertSame('2026-11-22 10:32:00', $date($horodate));
        $this->assertNull($date($jamaisArrive));
        $this->assertSame('2026-11-25 10:00:00', $date($dejaRenseigne));
        $this->assertFalse($invalide->fresh()->isRedirigeable());
        $this->assertTrue($jamaisArrive->fresh()->isRedirigeable());
    }

    private function migration(string $fichier): Migration
    {
        return require database_path('migrations/'.$fichier);
    }
}
