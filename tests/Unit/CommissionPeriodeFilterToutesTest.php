<?php

namespace Tests\Unit;

use App\Support\Commission\CommissionPeriodeFilter;
use App\Support\Commission\PerimetreParDefautLivreurs;
use PHPUnit\Framework\TestCase;

/**
 * Choix « Toutes les périodes » du filtre Période des listes de commissions (15/12/2026) : même
 * code que sur la liste des livreurs, aucune restriction, l'emporte sur les périodes cochées avec
 * lui.
 */
class CommissionPeriodeFilterToutesTest extends TestCase
{
    public function test_toutes_les_periodes_ne_restreint_rien_meme_avec_une_periode_cochee(): void
    {
        $this->assertSame([], CommissionPeriodeFilter::normaliserCodes(['2026-08-M', 'toutes']));
        $this->assertSame([], CommissionPeriodeFilter::normaliserCodes('toutes'));
    }

    public function test_la_selection_restituee_garde_le_choix_toutes(): void
    {
        $this->assertSame(['toutes'], CommissionPeriodeFilter::selection(['2026-08-M', 'toutes']));
        $this->assertSame(['2026-08-M'], CommissionPeriodeFilter::selection(['2026-08-M', 'pas-une-periode']));
        $this->assertSame([], CommissionPeriodeFilter::selection([]));
    }

    public function test_meme_code_que_la_liste_des_livreurs(): void
    {
        $this->assertSame(PerimetreParDefautLivreurs::TOUTES, CommissionPeriodeFilter::TOUTES);
    }
}
