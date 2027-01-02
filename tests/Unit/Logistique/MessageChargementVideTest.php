<?php

namespace Tests\Unit\Logistique;

use App\Services\TransfertLogistiqueService;
use PHPUnit\Framework\TestCase;

/**
 * ECLOG-015 : la fenêtre de chargement affiche, avant l'envoi, exactement la raison que le serveur
 * donnerait. Les deux textes sont écrits séparément (PHP et Vue) : ce test empêche qu'ils divergent.
 */
class MessageChargementVideTest extends TestCase
{
    public function test_l_ecran_et_le_serveur_donnent_la_meme_raison(): void
    {
        $fenetre = file_get_contents(dirname(__DIR__, 3).'/resources/js/pages/Logistique/partials/ChargementDialog.vue');

        $this->assertStringContainsString(
            '"'.TransfertLogistiqueService::MESSAGE_AUCUNE_MARCHANDISE_CHARGEE.'"',
            $fenetre,
        );
    }
}
