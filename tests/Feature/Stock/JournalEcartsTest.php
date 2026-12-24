<?php

namespace Tests\Feature\Stock;

use App\Enums\NatureOperation;
use App\Enums\StatutCommandeVente;
use App\Models\CommandeVente;
use App\Models\CommandeVenteLigne;
use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Models\Organization;
use App\Models\Site;
use App\Services\Stock\JournalEcartsService;
use App\Support\Stock\Ecarts\EcartQualifie;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\QualificationEcart;
use App\Support\Stock\Ecarts\TraitementEcart;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\HasProduitVariante;
use Tests\Feature\Concerns\HasAdminSetup;
use Tests\Feature\Concerns\HasOrgAndUser;
use Tests\TestCase;

/** Journal des écarts (ADR 0081, JOURNAL-001 à 003) : historique complet, jamais réécrit. */
class JournalEcartsTest extends TestCase
{
    use HasAdminSetup, HasOrgAndUser, HasProduitVariante, RefreshDatabase;

    private Site $site;

    private CommandeVente $commande;

    private CommandeVenteLigne $ligne;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initOrgAndUser(['ventes.read']);

        $this->site = Site::create([
            'organization_id' => $this->org->id,
            'nom' => 'Agence',
            'type' => 'depot',
            'localisation' => 'Conakry',
        ]);
        $variante = $this->makeProduitAvecVariante($this->org, ['nom' => 'Pack'])->variantePrincipale()->first();

        $this->commande = CommandeVente::factory()->create([
            'organization_id' => $this->org->id,
            'site_id' => $this->site->id,
            'nature_operation' => NatureOperation::DISTRIBUTION_CLIENT,
            'statut' => StatutCommandeVente::LIVRAISON_EN_COURS,
        ]);
        $this->ligne = $this->commande->lignes()->create([
            'variante_id' => $variante->id,
            'quantite_demandee' => 100,
            'quantite_chargee' => 100,
            'prix_usine_snapshot' => 1500,
            'prix_vente_snapshot' => 2000,
            'total_ligne' => 200000,
        ]);
    }

    public function test_une_saisie_et_son_motif_sont_journalises(): void
    {
        $saisie = $this->enregistrer($this->reception(95, [
            ['motif' => 'refus_client', 'quantite' => 5, 'commentaire' => 'Client absent du dépôt'],
        ]));

        $this->assertSame(1, $saisie->passage);
        $this->assertSame(EcartSaisie::STATUT_ACTIF, $saisie->statut);
        $this->assertSame([100, 95, -5], [$saisie->quantite_reference, $saisie->quantite_saisie, $saisie->ecart]);
        $this->assertSame($this->org->id, $saisie->organization_id);
        $this->assertSame($this->user->id, $saisie->auteur_id);
        $this->assertSame([TraitementEcart::DOCUMENTE], $saisie->repartitions->pluck('traitement')->all());
        $this->assertSame('Client absent du dépôt', $saisie->repartitions[0]->commentaire);
        $this->assertNull($saisie->repartitions[0]->regularisation_statut);
    }

    public function test_une_ligne_conforme_est_journalisee_sans_repartition(): void
    {
        $saisie = $this->enregistrer($this->reception(100));

        $this->assertSame(0, $saisie->ecart);
        $this->assertCount(0, $saisie->repartitions);
    }

    public function test_une_part_a_regulariser_est_mise_en_attente(): void
    {
        $ecart = QualificationEcart::qualifier(EtapeEcart::RECEPTION_TRANSFERT, 'Pack', 100, 97, [['motif' => 'erreur_chargement', 'quantite' => 3]], 100, 5);
        $saisie = $this->enregistrer($ecart);

        $this->assertSame(
            [EcartRepartition::REGULARISATION_EN_ATTENTE, EcartRepartition::REGULARISATION_EN_ATTENTE],
            $saisie->repartitions->pluck('regularisation_statut')->all(),
        );
        $this->assertSame(5, $saisie->quantite_excedent);
    }

    public function test_une_reception_invalidee_est_remplacee_sans_effacer_l_historique(): void
    {
        $this->enregistrer($this->reception(95, [['motif' => 'casse', 'quantite' => 5]]));

        DB::transaction(fn () => JournalEcartsService::remplacer($this->ligne, EtapeEcart::RECEPTION_VENTE, $this->user->id, 'Recomptage demandé'));
        $this->enregistrer($this->reception(98, [['motif' => 'casse', 'quantite' => 2]]));

        $historique = JournalEcartsService::historique($this->ligne);
        $this->assertSame([1, 2], $historique->pluck('passage')->all());
        $this->assertSame([EcartSaisie::STATUT_REMPLACE, EcartSaisie::STATUT_ACTIF], $historique->pluck('statut')->all());
        $this->assertSame('Recomptage demandé', $historique[0]->annulation_motif);
        $this->assertSame($this->user->id, $historique[0]->annule_par_id);
        $this->assertSame([5, 2], $historique->map(fn ($s) => $s->repartitions[0]->quantite)->all());
    }

    public function test_une_seconde_saisie_active_de_la_meme_etape_est_refusee(): void
    {
        $this->enregistrer($this->reception(100));

        $this->expectException(LogicException::class);
        $this->enregistrer($this->reception(100));
    }

    public function test_deux_ecritures_simultanees_du_meme_passage_sont_refusees_par_la_base(): void
    {
        $premiere = $this->enregistrer($this->reception(100));

        $this->expectException(UniqueConstraintViolationException::class);
        EcartSaisie::create([...$premiere->only([
            'organization_id', 'etape', 'ligne_type', 'ligne_id', 'operation_type', 'operation_id',
            'produit_variante_id', 'site_id', 'quantite_reference', 'quantite_saisie', 'ecart', 'sens', 'passage',
        ]), 'constate_at' => now(), 'statut' => EcartSaisie::STATUT_ACTIF]);
    }

    public function test_une_saisie_ne_se_modifie_ni_ne_se_supprime(): void
    {
        $saisie = $this->enregistrer($this->reception(95, [['motif' => 'casse', 'quantite' => 5]]));

        $this->assertRefuse(fn () => $saisie->update(['quantite_saisie' => 100]));
        $this->assertRefuse(fn () => $saisie->delete());
        $this->assertRefuse(fn () => $saisie->repartitions[0]->update(['quantite' => 1]));
        $this->assertRefuse(fn () => $saisie->repartitions[0]->delete());

        $this->assertSame(95, $saisie->fresh()->quantite_saisie);
    }

    public function test_une_saisie_remplacee_ne_peut_plus_changer_de_statut(): void
    {
        $saisie = $this->enregistrer($this->reception(100));
        DB::transaction(fn () => JournalEcartsService::remplacer($this->ligne, EtapeEcart::RECEPTION_VENTE, null, 'Invalidation'));

        $this->assertSame(0, DB::transaction(fn () => JournalEcartsService::remplacer($this->ligne, EtapeEcart::RECEPTION_VENTE, null, 'Encore')));
        $this->assertRefuse(fn () => $saisie->fresh()->update(['statut' => EcartSaisie::STATUT_ACTIF]));
    }

    public function test_l_annulation_d_une_operation_annule_toutes_ses_saisies_actives(): void
    {
        $chargement = QualificationEcart::qualifier(EtapeEcart::CHARGEMENT_VENTE, 'Pack', 100, 100);
        $this->enregistrer($chargement);
        $this->enregistrer($this->reception(100));

        $annulees = DB::transaction(fn () => JournalEcartsService::annulerOperation($this->commande, $this->user->id, 'Commande saisie par erreur'));

        $this->assertSame(2, $annulees);
        $this->assertSame(0, EcartSaisie::where('statut', EcartSaisie::STATUT_ACTIF)->count());
    }

    public function test_le_journal_s_ecrit_dans_l_organisation_de_l_operation(): void
    {
        $autre = Organization::factory()->create();

        $this->expectException(LogicException::class);
        DB::transaction(fn () => JournalEcartsService::enregistrer($this->reception(100), $this->ligne, $this->commande, [
            'organization_id' => $autre->id,
            'produit_variante_id' => $this->ligne->variante_id,
            'site_id' => $this->site->id,
        ]));
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    /** @param list<array<string, mixed>> $parts */
    private function reception(int $saisie, array $parts = []): EcartQualifie
    {
        return QualificationEcart::qualifier(EtapeEcart::RECEPTION_VENTE, 'Pack', 100, $saisie, $parts, 100);
    }

    private function enregistrer(EcartQualifie $ecart): EcartSaisie
    {
        return DB::transaction(fn () => JournalEcartsService::enregistrer($ecart, $this->ligne, $this->commande, [
            'organization_id' => $this->org->id,
            'produit_variante_id' => $this->ligne->variante_id,
            'site_id' => $this->site->id,
            'auteur_id' => $this->user->id,
        ]));
    }

    private function assertRefuse(callable $operation): void
    {
        try {
            $operation();
        } catch (LogicException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Le journal des écarts a accepté une modification.');
    }
}
