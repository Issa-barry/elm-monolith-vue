<?php

namespace Tests\Unit\Stock\Ecarts;

use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\QualificationEcart;
use App\Support\Stock\Ecarts\TraceSaisie;
use PHPUnit\Framework\TestCase;

/** Détail figé d'une saisie validée, écrit au journal d'activité et à l'historique. */
class TraceSaisieTest extends TestCase
{
    public function test_une_ligne_garde_la_reference_la_saisie_l_ecart_et_chaque_motif(): void
    {
        // Précommande : la part non préparée posée par le serveur, puis le seul motif choisi.
        $ecart = QualificationEcart::qualifier(EtapeEcart::CHARGEMENT_VENTE, 'Pack', 540, 500, [
            ['motif' => 'autre', 'quantite' => 10, 'commentaire' => ' Rupture '],
        ], 510, nonPrepare: 30);

        $this->assertSame([
            'produit' => 'Pack',
            'reference' => 540,
            'quantite' => 500,
            'ecart' => -40,
            'sens' => 'manquant',
            'excedent' => 0,
            'motifs' => [
                ['code' => 'non_prepare_precommande', 'motif' => 'Non préparé (précommande)', 'quantite' => 30, 'commentaire' => null],
                ['code' => 'autre', 'motif' => 'Autre', 'quantite' => 10, 'commentaire' => 'Rupture'],
            ],
        ], TraceSaisie::ligne('Pack', $ecart));
    }

    public function test_une_ligne_conforme_n_a_aucun_motif(): void
    {
        $ligne = TraceSaisie::ligne('Pack', QualificationEcart::qualifier(EtapeEcart::RECEPTION_VENTE, 'Pack', 500, 500));

        $this->assertSame([0, 'conforme', []], [$ligne['ecart'], $ligne['sens'], $ligne['motifs']]);
    }

    public function test_l_excedent_d_une_reception_de_transfert_est_trace_avec_son_motif(): void
    {
        $ecart = QualificationEcart::qualifier(EtapeEcart::RECEPTION_TRANSFERT, 'Pack', 100, 100, [], 100, 5, 'Cinq de trop');
        $ligne = TraceSaisie::ligne('Pack', $ecart);

        $this->assertSame([0, 'conforme', 5], [$ligne['ecart'], $ligne['sens'], $ligne['excedent']]);
        $this->assertSame(
            [['code' => 'excedent_constate', 'motif' => 'Excédent constaté', 'quantite' => 5, 'commentaire' => 'Cinq de trop']],
            $ligne['motifs'],
        );
    }
}
