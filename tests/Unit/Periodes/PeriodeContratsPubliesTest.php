<?php

namespace Tests\Unit\Periodes;

use App\Support\Periodes\Periode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Compatibilité des contrats publiés avant le standard (lot API de l'espace client et de l'espace
 * parrain, ADR 0057) : date de fin seule, ancien paramètre `period`, période arrêtée à maintenant et
 * bornes d'une période métier. Aucune base de données.
 */
class PeriodeContratsPubliesTest extends TestCase
{
    private function maintenant(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-20 15:30:00', 'UTC');
    }

    private function requete(array $query): Request
    {
        return Request::create('/api/v1/mobile/commandes/mine', 'GET', $query);
    }

    public function test_une_date_de_fin_seule_n_est_acceptee_que_pour_un_contrat_publie(): void
    {
        Periode::valider($this->requete(['date_fin' => '2026-11-10']), contratPublie: true);

        $this->expectException(ValidationException::class);
        Periode::valider($this->requete(['date_fin' => '2026-11-10']));
    }

    public function test_un_contrat_publie_n_accepte_que_les_cles_officielles(): void
    {
        Periode::valider($this->requete(['periode' => 'week']));
        Periode::valider($this->requete(['periode' => 'cette_semaine']), contratPublie: true);

        $this->expectException(ValidationException::class);
        Periode::valider($this->requete(['periode' => 'week']), contratPublie: true);
    }

    public function test_une_date_de_fin_seule_borne_seulement_la_fin(): void
    {
        $periode = Periode::depuisRequete($this->requete(['date_fin' => '2026-11-10']), $this->maintenant(), contratPublie: true);

        $this->assertNull($periode->debut);
        $this->assertSame('2026-11-10 23:59:59', $periode->fin->toDateTimeString());
        $this->assertSame([null, '2026-11-10'], $periode->datesIncluses());
        $this->assertSame("Jusqu'au 10/11/2026", $periode->libelle());
        $this->assertSame(['periode' => Periode::PERSONNALISEE, 'date_debut' => null, 'date_fin' => '2026-11-10'], $periode->valeursFiltre());
        $this->assertNull($periode->precedente($this->maintenant()));

        $requete = $periode->appliquer(DB::table('commandes'), 'validated_at');
        $this->assertSame('select * from "commandes" where "validated_at" < ?', $requete->toSql());
        $this->assertSame(['2026-11-11 00:00:00'], $requete->getBindings());

        $this->assertTrue($periode->contient(CarbonImmutable::parse('2020-01-01')));
        $this->assertFalse($periode->contient(CarbonImmutable::parse('2026-11-11 00:00:00')));
    }

    public function test_sans_contrat_publie_une_date_de_fin_seule_reste_sans_effet(): void
    {
        $periode = Periode::depuisRequete($this->requete(['date_fin' => '2026-11-10']), $this->maintenant());

        $this->assertSame(Periode::TOUT, $periode->cle);
    }

    /** @return array<string, array{0: string, 1: ?string, 2: ?string, 3: ?string, 4: ?string}> */
    public static function periodsHistoriques(): array
    {
        return [
            '7j' => ['7j', null, null, '2026-11-14', '2026-11-20'],
            '30j' => ['30j', null, null, '2026-10-22', '2026-11-20'],
            'ce_mois (du 1er à aujourd’hui)' => ['ce_mois', null, null, '2026-11-01', '2026-11-20'],
            'mois_passe' => ['mois_passe', null, null, '2026-10-01', '2026-10-31'],
            'custom' => ['custom', '2026-11-02', '2026-11-05', '2026-11-02', '2026-11-05'],
            'custom, début seul (fin ouverte)' => ['custom', '2026-11-02', null, '2026-11-02', null],
            'custom, fin seule' => ['custom', null, '2026-11-05', null, '2026-11-05'],
            'custom sans dates' => ['custom', null, null, null, null],
        ];
    }

    #[DataProvider('periodsHistoriques')]
    public function test_ancien_parametre_period_resolu_a_l_identique(string $period, ?string $du, ?string $au, ?string $debut, ?string $fin): void
    {
        $periode = Periode::depuisPeriodHistorique($period, $du, $au, $this->maintenant());

        $this->assertSame([$debut, $fin], $periode->datesIncluses());
    }

    public function test_une_periode_arretee_a_maintenant_exclut_les_operations_futures(): void
    {
        $periode = Periode::rapide('aujourd_hui', $this->maintenant())->arreteeA($this->maintenant());

        $this->assertSame(['2026-11-20', '2026-11-20'], $periode->datesIncluses());
        $this->assertSame(['2026-11-20 00:00:00', '2026-11-20 15:30:01'], $periode->appliquer(DB::table('ventes'), 'created_at')->getBindings());
        // Une colonne DATE garde la journée entière.
        $this->assertSame(['2026-11-20', '2026-11-21'], $periode->appliquer(DB::table('depenses'), 'date_depense', colonneDate: true)->getBindings());
        $this->assertTrue($periode->contient(CarbonImmutable::parse('2026-11-20 15:30:00')));
        $this->assertFalse($periode->contient(CarbonImmutable::parse('2026-11-20 15:30:01')));

        $passee = Periode::rapide('hier', $this->maintenant());
        $this->assertSame($passee, $passee->arreteeA($this->maintenant()));
    }

    public function test_une_periode_metier_est_appliquee_avec_la_regle_commune(): void
    {
        $periode = Periode::entre(CarbonImmutable::parse('2026-11-16 08:00:00'), CarbonImmutable::parse('2026-11-30 12:00:00'));

        $this->assertSame(['2026-11-16', '2026-11-30'], $periode->datesIncluses());
        $this->assertSame(['2026-11-16', '2026-12-01'], $periode->appliquer(DB::table('depenses'), 'date_depense', colonneDate: true)->getBindings());
    }

    public function test_une_expression_sql_peut_servir_de_colonne(): void
    {
        $periode = Periode::rapide('hier', $this->maintenant());
        $requete = $periode->appliquer(DB::table('commande_ventes'), DB::raw('COALESCE(validated_at, created_at)'));

        $this->assertSame('select * from "commande_ventes" where COALESCE(validated_at, created_at) >= ? and COALESCE(validated_at, created_at) < ?', $requete->toSql());
    }
}
