<?php

namespace Tests\Feature\Logistique;

use App\Enums\StatutTransfert;
use App\Features\ModuleFeature;
use App\Models\EquipeLivraison;
use App\Models\Organization;
use App\Models\Parametre;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Models\TransfertActivite;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\Vehicule;
use App\Support\Commission\EligibiliteCommissionTransfert;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\HasProduitVariante;
use Tests\TestCase;

/**
 * Lot 2 du circuit unique des transferts (ADR 0084) : tous les produits stockés, variantes, mode de
 * transport, charge totale du véhicule et accord de réception sans produit Fabricable. Produits de
 * test non Fabricables, sauf précision : aucune commission n'entre en jeu.
 */
class TransportEtChargeTransfertTest extends TestCase
{
    use HasProduitVariante, RefreshDatabase;

    private Organization $org;

    private Site $source;

    private Site $destination;

    private Vehicule $vehicule;

    private EquipeLivraison $equipe;

    private ProduitVariante $pneu;

    private ProduitVariante $filtre;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->org = Organization::factory()->create();
        Feature::for($this->org)->activate(ModuleFeature::LOGISTIQUE);
        $this->source = $this->site('Source');
        $this->destination = $this->site('Destination');
        $this->vehicule = $this->vehicule('Camion A');
        $this->equipe = EquipeLivraison::where('vehicule_id', $this->vehicule->id)->sole();
        $this->pneu = $this->variante('Pneu', ['poids_kg' => 9]);
        $this->filtre = $this->variante('Filtre', ['poids_kg' => 15]);

        $admin = User::factory()->create(['organization_id' => $this->org->id]);
        $admin->assignRole('admin_entreprise');
        $admin->sites()->attach($this->source->id, ['role' => 'employe', 'is_default' => true]);
        $admin->sites()->attach($this->destination->id, ['role' => 'employe', 'is_default' => false]);
        $this->actingAs($admin);
    }

    // ── Produits et variantes (TRL-001, TRL-002) ──────────────────────────────

    public function test_le_formulaire_propose_les_produits_stockes_jamais_un_service(): void
    {
        $this->variante('Lavage', [], 'service');
        $this->variante('Eau 1,5 L', [], 'fabricable');

        $noms = collect($this->get(route('logistique.create'))->assertOk()->viewData('page')['props']['produits'])->pluck('nom');

        foreach (['Pneu', 'Filtre', 'Eau 1,5 L'] as $nom) {
            $this->assertTrue($noms->contains(fn (string $n) => strcasecmp($n, $nom) === 0), "{$nom} absent de la liste");
        }
        $this->assertFalse($noms->contains(fn (string $n) => strcasecmp($n, 'Lavage') === 0));
    }

    public function test_un_service_est_refuse_meme_envoye_directement(): void
    {
        $service = $this->variante('Lavage', [], 'service');

        $this->creer([$this->ligne($service, 1)])->assertSessionHasErrors('lignes');
        $this->assertSame(0, TransfertLogistique::count());
    }

    public function test_une_variante_ne_figure_qu_une_fois(): void
    {
        $this->creer([$this->ligne($this->pneu, 2), $this->ligne($this->pneu, 3)])->assertSessionHasErrors('lignes');
        $this->assertSame(0, TransfertLogistique::count());
    }

    public function test_deux_variantes_d_un_meme_produit_gardent_chacune_sa_ligne(): void
    {
        $autre = $this->makeVariante($this->pneu->produit, ['is_default' => false, 'combo_hash' => 'arriere']);
        $this->seedVarianteStockSuffisant($autre, $this->source);

        $this->creer([$this->ligne($this->pneu, 2), $this->ligne($autre, 3)])->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(
            [[$this->pneu->id, 2], [$autre->id, 3]],
            TransfertLogistique::sole()->lignes->map(fn ($l) => [$l->variante_id, $l->quantite_demandee])->all(),
        );
    }

    public function test_le_libelle_du_produit_reste_fige_apres_un_renommage(): void
    {
        $this->creer([$this->ligne($this->pneu, 2)])->assertSessionHasNoErrors();
        $ligne = TransfertLogistique::sole()->lignes()->sole();
        $libelle = $ligne->designation;

        $this->pneu->produit->update(['nom' => 'Nouveau nom']);

        $this->assertSame($libelle, $ligne->fresh()->designation);
    }

    // ── Mode de transport (TRL-007 à TRL-009) ─────────────────────────────────

    public function test_le_transport_est_facultatif_a_la_demande_mais_exige_au_demarrage(): void
    {
        $this->creer([$this->ligne($this->pneu, 2)], ['mode_transport' => null, 'vehicule_id' => null])->assertSessionHasNoErrors();
        $transfert = TransfertLogistique::sole();
        $this->assertNull($transfert->mode_transport);

        $this->avancer($transfert)->assertSessionHasErrors();
        $this->assertSame(StatutTransfert::BROUILLON, $transfert->fresh()->statut);

        $this->changerTransport($transfert, $this->horsFlotte())->assertSessionHasNoErrors();
        $this->avancer($transfert)->assertSessionHasNoErrors();
        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
    }

    public function test_hors_flotte_le_nom_du_transporteur_est_exige_et_lui_seul(): void
    {
        $this->creer([$this->ligne($this->pneu, 2)], ['mode_transport' => 'autre', 'vehicule_id' => null])
            ->assertSessionHasErrors('transporteur_nom');
        $this->creer([$this->ligne($this->pneu, 2)], ['mode_transport' => 'autre', 'transporteur_nom' => 'Porteur'])
            ->assertSessionHasNoErrors();

        $transfert = TransfertLogistique::sole();
        // Le véhicule envoyé avec un transport hors flotte n'est jamais retenu.
        $this->assertSame([null, null, 'Porteur'], [$transfert->vehicule_id, $transfert->equipe_livraison_id, $transfert->transporteur_nom]);
    }

    public function test_hors_flotte_aucune_capacite_n_est_controlee_et_aucune_commission_attendue(): void
    {
        $eau = $this->variante('Eau', ['poids_kg' => 500], 'fabricable');
        $this->creer([$this->ligne($eau, 1000)], $this->horsFlotte())->assertSessionHasNoErrors();
        $transfert = TransfertLogistique::sole();

        $this->avancer($transfert)->assertSessionHasNoErrors();
        $this->charger($transfert, 1000)->assertSessionHasNoErrors();

        $transfert->refresh();
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->statut);
        $this->assertNull($transfert->controle_charge);
        $this->assertFalse(EligibiliteCommissionTransfert::commissionAttendue($transfert));
        $this->assertCount(0, EligibiliteCommissionTransfert::repartir($transfert)['eligibles']);
    }

    public function test_un_vehicule_sans_equipe_ou_inactif_est_refuse(): void
    {
        $sansEquipe = $this->vehicule('Camion seul', [], equipe: false);
        $inactif = $this->vehicule('Camion arrêté', ['is_active' => false]);

        foreach ([$sansEquipe, $inactif] as $vehicule) {
            $this->creer([$this->ligne($this->pneu, 1)], ['vehicule_id' => $vehicule->id])->assertSessionHasErrors('vehicule_id');
        }
        $this->assertSame(0, TransfertLogistique::count());
    }

    public function test_le_changement_de_transport_est_trace_puis_ferme_apres_le_depart(): void
    {
        $transfert = $this->enChargement([$this->ligne($this->pneu, 2)]);

        $this->changerTransport($transfert, $this->horsFlotte())->assertSessionHasNoErrors();
        $this->assertNull($transfert->fresh()->vehicule_id);
        $trace = TransfertActivite::where('action', 'transport_modifie')->sole();
        $this->assertStringContainsString('Camion A', $trace->details['ancien_transport']);
        $this->assertStringContainsString('Moto-taxi', $trace->details['nouveau_transport']);

        $this->charger($transfert, 2)->assertSessionHasNoErrors();
        $this->changerTransport($transfert, ['mode_transport' => 'flotte', 'vehicule_id' => $this->vehicule->id]);

        $this->assertNull($transfert->fresh()->vehicule_id);
        $this->assertSame(1, TransfertActivite::where('action', 'transport_modifie')->count());
    }

    public function test_changer_le_transport_exige_la_permission_et_la_meme_organisation(): void
    {
        $transfert = $this->enChargement([$this->ligne($this->pneu, 2)]);

        $sansDroit = User::factory()->create(['organization_id' => $this->org->id]);
        $sansDroit->sites()->attach($this->source->id, ['role' => 'employe', 'is_default' => true]);
        $this->actingAs($sansDroit);
        $this->changerTransport($transfert, $this->horsFlotte())->assertForbidden();

        $autreOrg = Organization::factory()->create();
        Feature::for($autreOrg)->activate(ModuleFeature::LOGISTIQUE);
        $etranger = User::factory()->create(['organization_id' => $autreOrg->id]);
        $etranger->assignRole('admin_entreprise');
        $siteEtranger = Site::create(['organization_id' => $autreOrg->id, 'nom' => 'Ailleurs', 'type' => 'depot', 'localisation' => 'Conakry']);
        $etranger->sites()->attach($siteEtranger->id, ['role' => 'employe', 'is_default' => true]);
        $this->actingAs($etranger);
        $this->assertContains($this->changerTransport($transfert, $this->horsFlotte())->status(), [403, 404]);

        $this->assertSame($this->vehicule->id, $transfert->fresh()->vehicule_id);
    }

    public function test_le_vehicule_d_une_autre_organisation_est_refuse(): void
    {
        $etranger = Vehicule::factory()->create(['organization_id' => Organization::factory()->create()->id, 'livraison_logistique' => true, 'is_active' => true]);

        $this->creer([$this->ligne($this->pneu, 1)], ['vehicule_id' => $etranger->id])->assertSessionHasErrors('vehicule_id');
    }

    // ── Charge totale (TRL-012 à TRL-018) ─────────────────────────────────────

    public function test_mille_cinquante_kg_sur_mille_sont_refuses_avec_le_depassement(): void
    {
        $this->vehicule->update(['charge_utile_kg' => 1000]);

        // 100 × 9 kg + 10 × 15 kg = 1 050 kg.
        $reponse = $this->creer([$this->ligne($this->pneu, 100), $this->ligne($this->filtre, 10)])->assertSessionHasErrors('lignes');

        $message = implode(' ', $reponse->getSession()->get('errors')->get('lignes'));
        foreach (['1 050 kg', '1 000 kg', 'dépassement de 50 kg'] as $extrait) {
            $this->assertStringContainsString($extrait, $message);
        }
        $this->assertSame(0, TransfertLogistique::count());
    }

    public function test_la_limite_exacte_est_acceptee(): void
    {
        $this->vehicule->update(['charge_utile_kg' => 1050]);

        $this->creer([$this->ligne($this->pneu, 100), $this->ligne($this->filtre, 10)])->assertSessionHasNoErrors();
    }

    public function test_le_volume_est_controle_separement_du_poids(): void
    {
        $this->vehicule->update(['charge_utile_kg' => 1000, 'volume_utile_m3' => 1]);
        $this->pneu->update(['volume_m3' => 0.3]);

        $this->creer([$this->ligne($this->pneu, 4)])->assertSessionHasErrors('lignes');
        $this->creer([$this->ligne($this->pneu, 3)])->assertSessionHasNoErrors();
    }

    public function test_sans_limite_le_controle_n_a_pas_lieu_et_ne_se_dit_pas_conforme(): void
    {
        $transfert = $this->enChargement([$this->ligne($this->pneu, 100)]);
        $this->charger($transfert, 100)->assertSessionHasNoErrors();

        $controle = $transfert->fresh()->controle_charge;
        $this->assertSame(['non_controle', 'non_controle'], [$controle['poids']['resultat'], $controle['volume']['resultat']]);
    }

    public function test_une_mesure_absente_donne_un_controle_incomplet_fige_au_depart(): void
    {
        $this->vehicule->update(['charge_utile_kg' => 1000]);
        $this->filtre->update(['poids_kg' => null]);
        $transfert = $this->enChargement([$this->ligne($this->pneu, 2), $this->ligne($this->filtre, 1)]);

        $this->charger($transfert, null)->assertSessionHasNoErrors();

        $transfert->refresh();
        $this->assertSame('incomplet', $transfert->controle_charge['poids']['resultat']);
        $this->assertSame([['produit' => $this->filtre->fresh()->designation, 'mesures' => ['poids']]], $transfert->controle_charge['manquants']);
        $this->assertEquals(18, $transfert->poids_depart_kg);

        // Figé : la fiche du véhicule et celle du produit changent, pas le départ enregistré.
        $this->vehicule->update(['charge_utile_kg' => 1]);
        $this->pneu->update(['poids_kg' => 500]);
        $this->get(route('logistique.show', $transfert))->assertInertia(fn (Assert $page) => $page
            ->where('transfert.controle_charge.poids.total', 18)
            ->where('transfert.controle_charge.poids.limite', 1000));
    }

    public function test_les_mesures_exigees_bloquent_le_depart_et_nomment_le_produit(): void
    {
        Parametre::setMesuresTransfertExigees($this->org->id, true);
        $this->vehicule->update(['charge_utile_kg' => 1000]);
        $this->pneu->update(['poids_kg' => null]);
        $transfert = $this->enChargement([$this->ligne($this->pneu, 2)]);

        $reponse = $this->charger($transfert, 2)->assertSessionHasErrors();
        $this->assertStringContainsStringIgnoringCase('pneu', implode(' ', $reponse->getSession()->get('errors')->all()));
        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);

        $this->pneu->update(['poids_kg' => 9]);
        $this->charger($transfert, 2)->assertSessionHasNoErrors();
        $this->assertSame(StatutTransfert::TRANSIT, $transfert->fresh()->statut);
    }

    public function test_le_depart_recontrole_la_charge_reellement_chargee(): void
    {
        $this->vehicule->update(['charge_utile_kg' => 100]);
        $transfert = $this->enChargement([$this->ligne($this->pneu, 11)]);

        // 12 × 9 = 108 kg chargés, pour 99 kg demandés.
        $this->charger($transfert, 12, [['motif' => 'ajout_demande', 'quantite' => 1]])->assertSessionHasErrors();

        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);
    }

    public function test_un_vehicule_trop_petit_est_refuse_au_changement_de_transport(): void
    {
        $petit = $this->vehicule('Tricycle', ['charge_utile_kg' => 10]);
        $transfert = $this->enChargement([$this->ligne($this->pneu, 2)]);

        $this->changerTransport($transfert, ['mode_transport' => 'flotte', 'vehicule_id' => $petit->id])->assertSessionHasErrors('lignes');

        $this->assertSame($this->vehicule->id, $transfert->fresh()->vehicule_id);
    }

    // ── Accord de réception sans produit Fabricable (TRL-024) ─────────────────

    public function test_sans_fabricable_et_sans_ecart_la_reception_est_accordee_automatiquement(): void
    {
        Parametre::setApprobationReceptionLogistiqueObligatoire($this->org->id, true);
        $transfert = $this->receptionner(5, 5);

        $this->assertSame('accord', $transfert->validation_reception);
        $this->assertSame(1, TransfertActivite::where('action', 'validation_admin_auto_sans_ecart')->count());
    }

    public function test_sans_fabricable_avec_ecart_l_approbation_reste_manuelle(): void
    {
        Parametre::setApprobationReceptionLogistiqueObligatoire($this->org->id, false);
        $transfert = $this->receptionner(5, 4, [['motif' => 'deterioration', 'quantite' => 1]]);

        $this->assertNull($transfert->validation_reception);
    }

    public function test_avec_un_fabricable_le_reglage_d_approbation_s_applique(): void
    {
        Parametre::setApprobationReceptionLogistiqueObligatoire($this->org->id, true);
        $this->pneu->produit->update(['produit_type_id' => $this->produitTypeId($this->org, 'fabricable')]);
        $transfert = $this->receptionner(5, 5, transport: $this->horsFlotte());

        $this->assertNull($transfert->validation_reception);
    }

    // ── Saisie des limites, des mesures et du réglage ─────────────────────────

    public function test_le_reglage_est_desactive_par_defaut_et_inchange_s_il_n_est_pas_envoye(): void
    {
        $this->assertFalse(Parametre::isMesuresTransfertExigees($this->org->id));
        $base = ['declencheur_commission_logistique' => 'reception_effectuee', 'approbation_reception_logistique_obligatoire' => true];
        $url = route('settings.logistique.update');

        $this->put($url, [...$base, 'mesures_transfert_exigees' => true])->assertSessionHasNoErrors();
        $this->assertTrue(Parametre::isMesuresTransfertExigees($this->org->id));

        $this->put($url, $base)->assertSessionHasNoErrors();
        $this->assertTrue(Parametre::isMesuresTransfertExigees($this->org->id));
    }

    public function test_les_mesures_d_une_variante_s_enregistrent_et_refusent_zero(): void
    {
        $url = route('produits.variantes.update', [$this->pneu->produit, $this->pneu]);

        $this->put($url, ['prix_achat' => 1500, 'poids_kg' => 0])->assertSessionHasErrors('poids_kg');
        $this->put($url, ['prix_achat' => 1500, 'poids_kg' => 8.125, 'volume_m3' => 0.01234])->assertSessionHasNoErrors();

        $this->pneu->refresh();
        $this->assertEquals([8.125, 0.01234], [(float) $this->pneu->poids_kg, (float) $this->pneu->volume_m3]);
    }

    // ── Aides ─────────────────────────────────────────────────────────────────

    private function site(string $nom): Site
    {
        return Site::create(['organization_id' => $this->org->id, 'nom' => $nom, 'type' => 'depot', 'localisation' => 'Conakry']);
    }

    /** @param array<string, mixed> $attributs */
    private function vehicule(string $nom, array $attributs = [], bool $equipe = true): Vehicule
    {
        $vehicule = Vehicule::factory()->create([
            'organization_id' => $this->org->id,
            'nom_vehicule' => $nom,
            'livraison_logistique' => true,
            'is_active' => true,
            ...$attributs,
        ]);
        if ($equipe) {
            EquipeLivraison::create(['organization_id' => $this->org->id, 'vehicule_id' => $vehicule->id, 'nom' => $nom, 'is_active' => true]);
        }

        return $vehicule;
    }

    /** @param array<string, mixed> $mesures */
    private function variante(string $nom, array $mesures = [], string $type = 'materiel'): ProduitVariante
    {
        /** @var Produit $produit */
        $produit = $this->makeProduitAvecVariante($this->org, ['nom' => $nom, 'type' => $type], $mesures);
        $variante = $produit->variantePrincipale()->first();
        $this->seedVarianteStockSuffisant($variante, $this->source);
        VarianteStock::firstOrCreate(
            ['produit_variante_id' => $variante->id, 'site_id' => $this->destination->id],
            ['organization_id' => $this->org->id, 'qte_stock' => 0],
        );

        return $variante;
    }

    /** @return array<string, mixed> */
    private function ligne(ProduitVariante $variante, int $quantite): array
    {
        return ['produit_id' => $variante->produit_id, 'variante_id' => $variante->id, 'quantite_demandee' => $quantite];
    }

    /** @return array<string, string> */
    private function horsFlotte(): array
    {
        return ['mode_transport' => 'autre', 'transporteur_nom' => 'Moto-taxi'];
    }

    /**
     * @param  list<array<string, mixed>>  $lignes
     * @param  array<string, mixed>  $transport
     */
    private function creer(array $lignes, array $transport = []): TestResponse
    {
        return $this->post(route('logistique.store'), [
            'site_source_id' => $this->source->id,
            'site_destination_id' => $this->destination->id,
            'mode_transport' => 'flotte',
            'vehicule_id' => $this->vehicule->id,
            ...$transport,
            'lignes' => $lignes,
        ]);
    }

    /** @param array<string, mixed> $transport */
    private function changerTransport(TransfertLogistique $transfert, array $transport): TestResponse
    {
        return $this->put(route('logistique.transport.update', $transfert), $transport);
    }

    /** @param array<string, mixed> $donnees */
    private function avancer(TransfertLogistique $transfert, array $donnees = []): TestResponse
    {
        return $this->post(route('logistique.statut.avancer', $transfert), [
            'destination_attendue_id' => $transfert->fresh()->site_destination_id,
            ...$donnees,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $lignes
     * @param  array<string, mixed>  $transport
     */
    private function enChargement(array $lignes, array $transport = []): TransfertLogistique
    {
        $this->creer($lignes, $transport)->assertSessionHasNoErrors();
        $transfert = TransfertLogistique::sole();
        $this->avancer($transfert)->assertSessionHasNoErrors();
        $this->assertSame(StatutTransfert::CHARGEMENT, $transfert->fresh()->statut);

        return $transfert->fresh();
    }

    /** @param list<array<string, mixed>> $ecarts */
    private function charger(TransfertLogistique $transfert, ?int $quantite, array $ecarts = []): TestResponse
    {
        return $this->avancer($transfert, ['lignes' => $transfert->lignes()->get()->map(fn ($l) => [
            'id' => $l->id,
            'quantite_chargee' => $quantite ?? $l->quantite_demandee,
            'ecarts' => $ecarts,
        ])->all()]);
    }

    /**
     * @param  list<array<string, mixed>>  $ecarts
     * @param  array<string, mixed>  $transport
     */
    private function receptionner(int $chargee, int $recue, array $ecarts = [], array $transport = []): TransfertLogistique
    {
        $transfert = $this->enChargement([$this->ligne($this->pneu, $chargee)], $transport);
        $this->charger($transfert, $chargee)->assertSessionHasNoErrors();
        $this->avancer($transfert, ['lignes' => [[
            'id' => $transfert->lignes()->sole()->id,
            'quantite_recue' => $recue,
            'ecarts' => $ecarts,
        ]]])->assertSessionHasNoErrors();

        return $transfert->fresh();
    }
}
