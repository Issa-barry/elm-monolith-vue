<?php

namespace Tests\Feature\Ventes;

use App\Enums\AuditEvent;
use App\Enums\NatureOperation;
use App\Enums\StatutCommandeVente;
use App\Models\AuditLog;
use App\Models\CommandeVente;
use App\Models\CommandeVenteActivite;
use App\Models\CommandeVenteLigne;
use App\Models\Site;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Services\CommandeVenteService;
use App\Support\Stock\SaisieQuantites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\HasProduitVariante;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/**
 * Traçabilité des étapes logistiques d'une vente : le chargement et la réception validés laissent
 * chacun une entrée au journal d'activité (détail par produit, motifs, montant recalculé) et une
 * entrée à l'historique (avant / après), écrites avec l'étape, figées, jamais en double.
 * Exemple de VTE-171226-001 : 540 demandés, 500 chargés (Casse 40), 300 acceptés (Casse 200).
 */
class TracabiliteEtapesVenteTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, HasProduitVariante, RefreshDatabase;

    private Site $site;

    private string $varianteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initOrgAndUser(['ventes.read', 'ventes.valider_chargement', 'ventes.valider_reception', 'ventes.annuler_exceptionnel']);

        $this->site = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Agence',
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
        $this->user->sites()->attach($this->site->id, ['role' => 'employe', 'is_default' => true]);

        $this->varianteId = $this->makeProduitAvecVariante($this->org, ['nom' => 'Pack Bouteille de 1500ml'], ['prix_vente' => 19000, 'prix_usine' => 15000])
            ->variantePrincipale()->first()->id;
        VarianteStock::create([
            'organization_id' => $this->org->id,
            'produit_variante_id' => $this->varianteId,
            'site_id' => $this->site->id,
            'qte_stock' => 1000,
        ]);

        $this->actingAs($this->user);
    }

    public function test_le_chargement_valide_est_trace_avec_les_quantites_les_motifs_et_l_auteur(): void
    {
        $commande = $this->enChargement(540);

        $this->charger($commande, 500, [['motif' => 'casse', 'quantite' => 40]])->assertSessionHasNoErrors();

        $activite = CommandeVenteActivite::where('action', 'chargement_valide')->sole();
        $this->assertSame($this->user->id, $activite->user_id);
        $this->assertNotNull($activite->created_at);
        $this->assertSame(500, $activite->details['quantite']);
        $this->assertSame([[
            'produit' => 'Pack Bouteille de 1500ml',
            'reference' => 540,
            'quantite' => 500,
            'ecart' => -40,
            'sens' => 'manquant',
            'excedent' => 0,
            'motifs' => [['code' => 'casse', 'motif' => 'Casse', 'quantite' => 40, 'commentaire' => null]],
        ]], $activite->details['lignes']);
        $this->assertEquals(540 * 19000, $activite->details['montant_avant']);
        $this->assertEquals(500 * 19000, $activite->details['montant_apres']);

        $audit = AuditLog::where('event_code', AuditEvent::CHARGEMENT_VALIDE->value)->sole();
        $this->assertSame($commande->id, $audit->auditable_id);
        $this->assertSame($this->org->id, $audit->organization_id);
        $this->assertSame($this->user->id, $audit->actor_id);
        $this->assertSame($this->user->name, $audit->actor_name_snapshot);
        $this->assertSame('chargement_en_cours', $audit->old_values['statut']);
        $this->assertSame('livraison_en_cours', $audit->new_values['statut']);
        $this->assertEquals(540 * 19000, $audit->old_values['total_commande']);
        $this->assertEquals(500 * 19000, $audit->new_values['total_commande']);
        $this->assertSame($activite->details['lignes'], $audit->new_values['chargement']);
    }

    public function test_la_reception_validee_est_tracee_avec_l_accepte_les_motifs_et_le_montant_recalcule(): void
    {
        $commande = $this->enLivraison(540, 500, [['motif' => 'casse', 'quantite' => 40]]);

        $this->post(route('ventes.statut.avancer', $commande), ['lignes' => [[
            'id' => $this->ligne($commande)->id,
            'quantite_livree' => 300,
            'ecarts' => [['motif' => 'casse', 'quantite' => 200, 'commentaire' => 'Palette tombée']],
        ]]])->assertSessionHasNoErrors();

        $activite = CommandeVenteActivite::where('action', 'reception_validee')->sole();
        $this->assertSame('a validé la réception', $activite->action_label);
        $this->assertSame($this->user->id, $activite->user_id);
        $this->assertSame([300, 500, -200], [
            $activite->details['lignes'][0]['quantite'],
            $activite->details['lignes'][0]['reference'],
            $activite->details['lignes'][0]['ecart'],
        ]);
        $this->assertSame(
            [['code' => 'casse', 'motif' => 'Casse', 'quantite' => 200, 'commentaire' => 'Palette tombée']],
            $activite->details['lignes'][0]['motifs'],
        );
        $this->assertEquals(500 * 19000, $activite->details['montant_avant']);
        $this->assertEquals(300 * 19000, $activite->details['montant_apres']);

        $audit = AuditLog::where('event_code', AuditEvent::RECEPTION_VALIDEE->value)->sole();
        $this->assertSame(['livraison_en_cours', 'livree'], [$audit->old_values['statut'], $audit->new_values['statut']]);
        $this->assertEquals(300 * 19000, $audit->new_values['total_commande']);
        $this->assertSame($activite->details['lignes'], $audit->new_values['reception']);
    }

    // ── Commentaire général et « Autre » (ECLOG-005 révisée le 20/12/2026) ──────

    public function test_le_commentaire_general_du_chargement_est_trace_a_part_des_motifs(): void
    {
        $commande = $this->enChargement(540);

        $this->charger($commande, 530, [['motif' => 'autre', 'quantite' => 10]], ['commentaire' => ' Client prévenu du manque '])
            ->assertSessionHasNoErrors();

        $activite = CommandeVenteActivite::where('action', 'chargement_valide')->sole();
        $this->assertSame('Client prévenu du manque', $activite->details['commentaire']);
        // « Autre » sans commentaire est accepté ; la qualification reste celle de la ligne.
        $this->assertSame(
            [['code' => 'autre', 'motif' => 'Autre', 'quantite' => 10, 'commentaire' => null]],
            $activite->details['lignes'][0]['motifs'],
        );
        $this->assertSame('Autre 10', $this->ligne($commande)->commentaire_ecart);
    }

    public function test_le_commentaire_general_de_la_reception_est_trace_et_absent_s_il_est_vide(): void
    {
        $commande = $this->enChargement(540);
        $this->charger($commande, 540, [], ['commentaire' => '   '])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('commentaire', CommandeVenteActivite::where('action', 'chargement_valide')->sole()->details);

        $this->post(route('ventes.statut.avancer', $commande), [
            'lignes' => [['id' => $this->ligne($commande)->id, 'quantite_livree' => 540, 'ecarts' => []]],
            'commentaire' => 'Livré en présence du gérant',
        ])->assertSessionHasNoErrors();

        $this->assertSame(
            'Livré en présence du gérant',
            CommandeVenteActivite::where('action', 'reception_validee')->sole()->details['commentaire'],
        );
    }

    public function test_la_fiche_affiche_le_commentaire_general_enregistre_avec_l_etape(): void
    {
        $commande = $this->enChargement(540);
        $this->charger($commande, 540, [], ['commentaire' => 'Client prévenu'])->assertSessionHasNoErrors();

        $this->get(route('ventes.show', $commande))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('activites.0.action', 'chargement_valide')
                ->where('activites.0.details.commentaire', 'Client prévenu'));
    }

    public function test_un_commentaire_general_trop_long_est_refuse_sans_trace(): void
    {
        $commande = $this->enChargement(540);

        $this->charger($commande, 540, [], ['commentaire' => str_repeat('a', 501)])->assertSessionHasErrors('commentaire');

        $this->assertSame(0, CommandeVenteActivite::where('action', 'chargement_valide')->count());
        $this->assertSame(StatutCommandeVente::CHARGEMENT_EN_COURS, $commande->fresh()->statut);
    }

    public function test_la_fiche_expose_le_detail_au_journal_et_a_l_historique(): void
    {
        $commande = $this->enLivraison(540, 500, [['motif' => 'casse', 'quantite' => 40]]);
        CommandeVenteService::validerReception($commande->fresh(), [[
            'id' => $this->ligne($commande)->id,
            'quantite_livree' => 300,
            'ecarts' => [['motif' => 'casse', 'quantite' => 200]],
        ]]);

        $this->get(route('ventes.show', $commande))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('activites.0.action', 'reception_validee')
                ->where('activites.0.action_label', 'a validé la réception')
                ->where('activites.0.user_name', $this->user->name)
                ->where('activites.0.details.lignes.0.quantite', 300)
                ->where('activites.0.details.lignes.0.motifs.0.motif', 'Casse')
                ->where('activites.1.action', 'chargement_valide')
                ->where('activites.1.details.lignes.0.quantite', 500)
                ->where('historiques.0.event_code', 'reception_validee')
                ->where('historiques.0.new_values.reception.0.quantite', 300)
                ->where('historiques.1.event_code', 'chargement_valide')
                ->where('historiques.1.new_values.chargement.0.reference', 540));
    }

    /** Une étape refusée ne laisse aucune trace : la trace s'écrit dans sa transaction. */
    public function test_une_etape_refusee_n_est_pas_tracee(): void
    {
        $commande = $this->enChargement(540);

        $this->charger($commande, 500, [])->assertSessionHasErrors('statut');

        $this->assertSame(0, CommandeVenteActivite::where('action', 'chargement_valide')->count());
        $this->assertSame(0, AuditLog::where('event_code', AuditEvent::CHARGEMENT_VALIDE->value)->count());
    }

    /** Double soumission ou requête concurrente : une seule validation, une seule trace. */
    public function test_une_double_soumission_ne_trace_qu_une_fois(): void
    {
        $commande = $this->enChargement(540);
        $perimee = $commande->fresh();

        $this->charger($commande, 540, [])->assertSessionHasNoErrors();
        $this->charger($commande, 540, [])->assertSessionHasErrors();

        try {
            CommandeVenteService::validerChargement($perimee, [['id' => $this->ligne($perimee)->id, 'quantite_chargee' => 530, 'ecarts' => [['motif' => 'casse', 'quantite' => 10]]]]);
            $this->fail('La seconde validation aurait dû être refusée.');
        } catch (ValidationException $e) {
            $this->assertContains(SaisieQuantites::MESSAGE_ETAPE_CHANGEE, $e->errors()['statut'] ?? []);
        }

        $this->assertSame(1, CommandeVenteActivite::where('action', 'chargement_valide')->count());
        $this->assertSame(1, AuditLog::where('event_code', AuditEvent::CHARGEMENT_VALIDE->value)->count());
        $this->assertSame(540, CommandeVenteActivite::where('action', 'chargement_valide')->sole()->details['quantite']);
    }

    /** Une annulation ajoute sa propre trace et n'efface ni ne réécrit celles des étapes. */
    public function test_les_traces_sont_conservees_apres_une_annulation_exceptionnelle(): void
    {
        $commande = $this->enLivraison(540, 500, [['motif' => 'casse', 'quantite' => 40]]);
        $avant = CommandeVenteActivite::where('action', 'chargement_valide')->sole()->details;

        DB::transaction(fn () => CommandeVenteService::annulerPourErreurSaisie($commande->fresh(), 'Commande saisie deux fois'));

        $this->assertSame(StatutCommandeVente::ANNULEE_ERREUR_SAISIE, $commande->fresh()->statut);
        $this->assertSame($avant, CommandeVenteActivite::where('action', 'chargement_valide')->sole()->details);
        $this->assertSame(1, AuditLog::where('event_code', AuditEvent::CHARGEMENT_VALIDE->value)->count());
        $this->assertSame(500, AuditLog::where('event_code', AuditEvent::CHARGEMENT_VALIDE->value)->sole()->new_values['chargement'][0]['quantite']);
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    private function enChargement(int $demandee): CommandeVente
    {
        $commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->site->id,
            'vehicule_id' => Vehicule::factory()->create(['organization_id' => $this->org->id, 'capacite_packs' => 1000])->id,
            'nature_operation' => NatureOperation::DISTRIBUTION_CLIENT,
            'statut' => StatutCommandeVente::CHARGEMENT_EN_COURS,
            'total_commande' => $demandee * 19000,
        ]);
        $commande->lignes()->create([
            'variante_id' => $this->varianteId,
            'quantite_demandee' => $demandee,
            'prix_usine_snapshot' => 15000,
            'prix_vente_snapshot' => 19000,
            'total_ligne' => $demandee * 19000,
        ]);

        return $commande->fresh();
    }

    /** @param list<array<string, mixed>> $ecarts */
    private function enLivraison(int $demandee, int $chargee, array $ecarts): CommandeVente
    {
        $commande = $this->enChargement($demandee);
        CommandeVenteService::validerChargement($commande, [['id' => $this->ligne($commande)->id, 'quantite_chargee' => $chargee, 'ecarts' => $ecarts]]);

        return $commande->fresh();
    }

    /**
     * @param  list<array<string, mixed>>  $ecarts
     * @param  array<string, mixed>  $enPlus
     */
    private function charger(CommandeVente $commande, int $quantite, array $ecarts, array $enPlus = []): TestResponse
    {
        return $this->post(route('ventes.statut.avancer', $commande), ['lignes' => [[
            'id' => $this->ligne($commande)->id,
            'quantite_chargee' => $quantite,
            'ecarts' => $ecarts,
        ]], ...$enPlus]);
    }

    private function ligne(CommandeVente $commande): CommandeVenteLigne
    {
        return $commande->lignes()->sole();
    }
}
