<?php

namespace Tests\Unit\Stock\Ecarts;

use App\Support\Stock\Ecarts\DecisionRegularisation;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\TraitementEcart;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Table des décisions de régularisation (ADR 0081, REGUL-003, REGUL-005, REGUL-006). Aucune base de données. */
class DecisionRegularisationTest extends TestCase
{
    /** @return array<string, array{DecisionRegularisation, list<MotifEcart>, array<string, string>, ?string, bool}> */
    public static function decisions(): array
    {
        return [
            'provenance confirmée' => [DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, [MotifEcart::EXCEDENT_CONSTATE], ['source' => 'sortie', 'destination' => 'entree'], 'logistique.regulariser_ecarts', false],
            'provenance inconnue' => [DecisionRegularisation::PROVENANCE_INCONNUE, [MotifEcart::EXCEDENT_CONSTATE], ['destination' => 'entree'], 'logistique.regulariser_ecarts_sans_provenance', true],
            'retrouvé au site source' => [DecisionRegularisation::RETROUVE_SITE_SOURCE, [MotifEcart::ERREUR_CHARGEMENT], ['source' => 'entree'], 'logistique.regulariser_ecarts', false],
            'classé sans suite' => [DecisionRegularisation::CLASSEE_SANS_SUITE, [MotifEcart::EXCEDENT_CONSTATE, MotifEcart::ERREUR_CHARGEMENT, MotifEcart::RAMENE_SITE_SOURCE], [], 'logistique.regulariser_ecarts', true],
            'retour au site source' => [DecisionRegularisation::RETOUR_SITE_SOURCE, [MotifEcart::RAMENE_SITE_SOURCE, MotifEcart::ERREUR_CHARGEMENT], ['source' => 'entree'], null, false],
            'compensation' => [DecisionRegularisation::COMPENSATION, [], [], 'logistique.annuler_regularisation', true],
        ];
    }

    /** @param list<MotifEcart> $motifs */
    #[DataProvider('decisions')]
    public function test_chaque_decision_a_ses_motifs_ses_mouvements_et_sa_permission(DecisionRegularisation $decision, array $motifs, array $mouvements, ?string $permission, bool $commentaire): void
    {
        $aRegulariser = array_filter(MotifEcart::cases(), fn (MotifEcart $m) => $m->traitement(EtapeEcart::RECEPTION_TRANSFERT) === TraitementEcart::A_REGULARISER);
        $applicables = array_values(array_filter($aRegulariser, fn (MotifEcart $m) => $decision->applicableA($m)));

        $this->assertEqualsCanonicalizing($motifs, $applicables);
        $this->assertSame($mouvements, $decision->mouvements());
        $this->assertSame($mouvements !== [], $decision->creeMouvement());
        $this->assertSame($permission, $decision->permission());
        $this->assertSame($commentaire, $decision->commentaireObligatoire());
    }

    public function test_seules_les_decisions_avec_mouvement_bloquent_l_invalidation(): void
    {
        $this->assertSame(
            [DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, DecisionRegularisation::PROVENANCE_INCONNUE, DecisionRegularisation::RETROUVE_SITE_SOURCE, DecisionRegularisation::RETOUR_SITE_SOURCE],
            DecisionRegularisation::avecMouvement(),
        );
    }

    public function test_la_fiche_ne_propose_ni_le_retour_ni_la_compensation(): void
    {
        $this->assertSame(
            [DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE, DecisionRegularisation::PROVENANCE_INCONNUE, DecisionRegularisation::RETROUVE_SITE_SOURCE, DecisionRegularisation::RETOUR_SURPLUS, DecisionRegularisation::CLASSEE_SANS_SUITE],
            DecisionRegularisation::deFiche(),
        );
        $this->assertFalse(DecisionRegularisation::RETOUR_SITE_SOURCE->estDeFiche());
        $this->assertFalse(DecisionRegularisation::COMPENSATION->estDeFiche());
    }

    /**
     * Révision du 20/12/2026 : un surplus, quel que soit son motif, n'a que les décisions de
     * l'excédent ; il n'a jamais quitté le site source pour le système, aucun retour ne l'y fait entrer.
     */
    public function test_un_surplus_n_a_que_les_decisions_de_l_excedent(): void
    {
        $surplus = fn (DecisionRegularisation $d) => $d->applicableA(MotifEcart::ERREUR_CHARGEMENT, true);
        $manquant = fn (DecisionRegularisation $d) => $d->applicableA(MotifEcart::ERREUR_CHARGEMENT);

        $this->assertTrue($surplus(DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE));
        $this->assertTrue($surplus(DecisionRegularisation::RETOUR_SURPLUS));
        $this->assertTrue($surplus(DecisionRegularisation::CLASSEE_SANS_SUITE));
        $this->assertFalse($surplus(DecisionRegularisation::RETROUVE_SITE_SOURCE));
        $this->assertFalse($surplus(DecisionRegularisation::RETOUR_SITE_SOURCE));

        $this->assertTrue($manquant(DecisionRegularisation::RETROUVE_SITE_SOURCE));
        $this->assertFalse($manquant(DecisionRegularisation::RETOUR_SURPLUS));
        $this->assertFalse($manquant(DecisionRegularisation::PROVENANCE_SOURCE_CONFIRMEE));

        $this->assertSame([], DecisionRegularisation::RETOUR_SURPLUS->mouvements());
        $this->assertSame(DecisionRegularisation::PERMISSION_REGULARISER, DecisionRegularisation::RETOUR_SURPLUS->permission());
    }
}
