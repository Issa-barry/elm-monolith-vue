<?php

namespace Tests\Feature\Depenses;

use App\Enums\CategorieDepense;
use App\Enums\StatutCommandeVente;
use App\Enums\StatutDepense;
use App\Enums\StatutTransfert;
use App\Models\CommandeVente;
use App\Models\Depense;
use App\Models\DepenseType;
use App\Models\Organization;
use App\Models\Parametre;
use App\Models\Site;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\Vehicule;
use App\Support\Depenses\CompteurCommandesRavitaillement as Compteur;
use App\Support\Depenses\RegleRavitaillement;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Définition unique du compteur de commandes entre deux ravitaillements (DEPCARB-009,
 * docs/depenses-carburant-commande.md), partagée par le contrôle de saisie et la carte « Anomalies de
 * ravitaillement » : commandes non annulées du véhicule (brouillons compris), toutes agences, rangées
 * par création ; pleins non rejetés ni annulés (brouillons compris), placés par leur commande.
 */
class CompteurCommandesRavitaillementTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Site $matoto;

    private Site $cba;

    private Vehicule $v;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create();
        $this->matoto = Site::create(['organization_id' => $this->org->id, 'nom' => 'Matoto', 'type' => 'depot', 'localisation' => 'Conakry']);
        $this->cba = Site::create(['organization_id' => $this->org->id, 'nom' => 'CBA', 'type' => 'depot', 'localisation' => 'Conakry']);
        $this->v = Vehicule::factory()->create(['organization_id' => $this->org->id]);
    }

    private function vente(string $creeLe, array $attributs = [], ?Vehicule $v = null, ?Site $site = null): CommandeVente
    {
        $vente = CommandeVente::create([
            'organization_id' => $this->org->id,
            'site_id' => ($site ?? $this->matoto)->id,
            'vehicule_id' => ($v ?? $this->v)->id,
            'reference' => 'VTE-'.uniqid(),
            'total_commande' => 10000,
            'statut' => StatutCommandeVente::LIVREE,
            ...$attributs,
        ]);
        DB::table('commandes_ventes')->where('id', $vente->id)->update(['created_at' => $creeLe]);

        return $vente->refresh();
    }

    private function transfert(string $creeLe, array $attributs = []): TransfertLogistique
    {
        $transfert = TransfertLogistique::create([
            'organization_id' => $this->org->id,
            'reference' => 'TRF-'.uniqid(),
            'site_source_id' => $this->cba->id,
            'site_destination_id' => $this->matoto->id,
            'vehicule_id' => $this->v->id,
            'statut' => StatutTransfert::CLOTURE->value,
            'created_by' => User::factory()->create(['organization_id' => $this->org->id])->id,
            ...$attributs,
        ]);
        DB::table('transferts_logistiques')->where('id', $transfert->id)->update(['created_at' => $creeLe]);

        return $transfert->refresh();
    }

    private function rang(CommandeVente|TransfertLogistique $c): string
    {
        return Compteur::rang($c->created_at, $c->id);
    }

    private function commandes(): array
    {
        return Compteur::commandes($this->org->id, [$this->v->id])->get($this->v->id, []);
    }

    public function test_seuil_de_trois_plein_sur_la_commande_un_puis_sur_la_commande_quatre(): void
    {
        $c = [];
        foreach (range(1, 7) as $i) {
            $c[$i] = $this->vente(sprintf('2026-12-0%d 08:00:00', $i));
        }
        $commandes = $this->commandes();

        $this->assertSame(3, Compteur::compter($commandes, $this->rang($c[1]), $this->rang($c[4])));
        $this->assertSame(1, Compteur::compter($commandes, $this->rang($c[1]), $this->rang($c[2])));
        $this->assertSame(2, Compteur::compter($commandes, $this->rang($c[1]), $this->rang($c[3])));
        $this->assertSame(3, Compteur::compter($commandes, $this->rang($c[4]), $this->rang($c[7])));
    }

    public function test_commandes_non_annulees_de_toutes_les_agences_brouillons_compris(): void
    {
        $debut = $this->vente('2026-12-01 08:00:00');
        // Comptées : autre agence, brouillon, pas encore partie, transferts brouillon ou en chargement.
        $this->vente('2026-12-01 09:00:00', site: $this->cba);
        $this->vente('2026-12-01 09:30:00', ['statut' => StatutCommandeVente::BROUILLON]);
        $this->vente('2026-12-01 10:00:00', ['statut' => StatutCommandeVente::A_CHARGER]);
        $this->transfert('2026-12-01 11:00:00', ['statut' => StatutTransfert::CHARGEMENT->value]);
        $this->transfert('2026-12-01 11:30:00', ['statut' => StatutTransfert::BROUILLON->value]);
        // Pas comptées : annulées, supprimée, autre véhicule.
        $this->vente('2026-12-01 12:00:00', ['statut' => StatutCommandeVente::ANNULEE]);
        $this->vente('2026-12-01 12:30:00', ['statut' => StatutCommandeVente::ANNULEE_ERREUR_SAISIE]);
        $this->vente('2026-12-01 13:00:00')->delete();
        $this->transfert('2026-12-01 13:30:00', ['statut' => StatutTransfert::ANNULE->value]);
        $this->vente('2026-12-01 14:00:00', v: Vehicule::factory()->create(['organization_id' => $this->org->id]));
        $fin = $this->vente('2026-12-01 18:00:00');

        $this->assertSame(6, Compteur::compter($this->commandes(), $this->rang($debut), $this->rang($fin)));
    }

    public function test_ordre_de_creation_et_identifiant_a_la_meme_seconde(): void
    {
        // Le départ ne change pas l'ordre : seule la création compte.
        $a = $this->vente('2026-12-01 08:00:00', ['chargement_valide_at' => '2026-12-05 08:00:00']);
        $b = $this->vente('2026-12-02 08:00:00');
        $memeSeconde = [$this->vente('2026-12-03 08:00:00'), $this->vente('2026-12-03 08:00:00')];
        usort($memeSeconde, fn ($x, $y) => strcmp($x->id, $y->id));

        $this->assertLessThan($this->rang($b), $this->rang($a));
        $this->assertSame(1, Compteur::compter($this->commandes(), $this->rang($memeSeconde[0]), $this->rang($memeSeconde[1])));
    }

    public function test_un_plein_garde_le_rang_de_sa_commande_annulee_depuis(): void
    {
        $a = $this->vente('2026-12-01 08:00:00');
        $b = $this->vente('2026-12-02 08:00:00');
        $c = $this->vente('2026-12-03 08:00:00');
        $a->update(['statut' => StatutCommandeVente::ANNULEE]);

        // La commande annulée ne compte plus, mais son rang borne toujours l'intervalle.
        $this->assertSame(2, Compteur::compter($this->commandes(), $this->rang($a), $this->rang($c)));
        $this->assertSame(0, Compteur::compter($this->commandes(), $this->rang($c), $this->rang($b)), 'ordre inversé');
    }

    public function test_commandes_chargees_en_deux_requetes_et_limitees_a_la_fenetre(): void
    {
        $autre = Vehicule::factory()->create(['organization_id' => $this->org->id]);
        $this->vente('2026-11-20 08:00:00');
        $this->vente('2026-12-02 08:00:00');
        $this->transfert('2026-12-03 08:00:00');
        $this->vente('2026-12-02 09:00:00', v: $autre);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $commandes = Compteur::commandes($this->org->id, [$this->v->id, $autre->id], CarbonImmutable::parse('2026-12-01'));
        $requetes = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(2, $requetes);
        $this->assertCount(2, $commandes->get($this->v->id));
        $this->assertCount(1, $commandes->get($autre->id));
    }

    public function test_pleins_non_rejetes_ni_annules_des_types_qui_exigent_une_commande(): void
    {
        $carburant = DepenseType::factory()->create(['organization_id' => $this->org->id, 'code' => 'carburant', 'categorie' => CategorieDepense::VEHICULE->value, 'commande_obligatoire' => true]);
        $autreType = DepenseType::factory()->create(['organization_id' => $this->org->id, 'code' => 'pneus', 'categorie' => CategorieDepense::VEHICULE->value]);
        $commande = $this->vente('2026-12-01 08:00:00');
        $plein = fn (StatutDepense $statut, ?DepenseType $type = null) => Depense::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => User::factory()->create(['organization_id' => $this->org->id])->id,
            'depense_type_id' => ($type ?? $carburant)->id,
            'beneficiaire_type' => CategorieDepense::VEHICULE->value,
            'beneficiaire_id' => $this->v->id,
            'commande_vente_id' => $commande->id,
            'montant' => 100_000,
            'date_depense' => '2026-12-01',
            'statut' => $statut->value,
        ]);
        $retenus = [$plein(StatutDepense::VALIDE)->id, $plein(StatutDepense::SOUMIS)->id, $plein(StatutDepense::BROUILLON)->id];
        $plein(StatutDepense::REJETE);
        $plein(StatutDepense::ANNULE);
        $plein(StatutDepense::VALIDE)->delete();
        $plein(StatutDepense::VALIDE, $autreType);

        $this->assertSame([$carburant->id], Compteur::typesControles($this->org->id));
        $ids = Compteur::pleins($this->org->id, Compteur::typesControles($this->org->id))->pluck('d.id')->map(fn ($id) => (string) $id)->sort()->values()->all();
        $this->assertSame(collect($retenus)->map(fn ($id) => (string) $id)->sort()->values()->all(), $ids);

        $duVehicule = Compteur::pleinsVehicule($this->org->id, $this->v->id, $retenus[0]);
        $this->assertCount(2, $duVehicule);
        $this->assertSame($this->rang($commande), $duVehicule->first()['rang']);
        $this->assertSame('01/12/2026', $duVehicule->first()['date']);

        $this->assertSame(['type' => 'vente', 'id' => 'v1'], Compteur::ancre('v1', null));
        $this->assertSame(['type' => 'transfert', 'id' => 't1'], Compteur::ancre(null, 't1'));
        $this->assertNull(Compteur::ancre(null, null));
    }

    public function test_la_regle_lit_le_parametre_et_la_date_reelle_d_activation(): void
    {
        Carbon::setTestNow('2026-12-13 10:00:00');

        // Jamais réglé : actif à 3 depuis la création de l'organisation.
        $this->assertTrue(RegleRavitaillement::actif($this->org->id));
        $this->assertSame(3, RegleRavitaillement::seuil($this->org->id));
        $this->assertTrue($this->org->created_at->equalTo(RegleRavitaillement::controleEnVigueurDepuis($this->org->id)));

        Parametre::setDepensesFrequenceCarburant($this->org->id, false, 4);
        $this->assertFalse(RegleRavitaillement::actif($this->org->id));
        $this->assertSame(4, RegleRavitaillement::seuil($this->org->id));
        $this->assertNull(RegleRavitaillement::controleEnVigueurDepuis($this->org->id));

        // Réactivé : la date d'entrée en vigueur est celle de la réactivation…
        Carbon::setTestNow('2026-12-14 09:30:00');
        Parametre::setDepensesFrequenceCarburant($this->org->id, true, 4);
        $this->assertSame('2026-12-14 09:30:00', RegleRavitaillement::controleEnVigueurDepuis($this->org->id)?->toDateTimeString());

        // … et un simple changement de seuil ne la déplace pas.
        Carbon::setTestNow('2026-12-15 09:30:00');
        Parametre::setDepensesFrequenceCarburant($this->org->id, true, 2);
        $this->assertSame('2026-12-14 09:30:00', RegleRavitaillement::controleEnVigueurDepuis($this->org->id)?->toDateTimeString());
    }
}
