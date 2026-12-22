<?php

namespace Tests\Unit\Stock\Ecarts;

use App\Models\CommandeVenteLigne;
use App\Models\TransfertLigne;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\MotifEcart;
use App\Support\Stock\Ecarts\QualificationEcart;
use App\Support\Stock\Ecarts\ReferenceEcart;
use App\Support\Stock\Ecarts\SensEcart;
use App\Support\Stock\Ecarts\TraitementEcart;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Socle commun de qualification des écarts (ADR 0081, ECLOG-001 à 010). Aucune base de données. */
class QualificationEcartTest extends TestCase
{
    // ── Sens (ECLOG-001) ──────────────────────────────────────────────────────

    #[DataProvider('sens')]
    public function test_le_sens_est_calcule_depuis_les_quantites(int $reference, int $saisie, SensEcart $attendu): void
    {
        $parts = $attendu === SensEcart::CONFORME ? [] : [['motif' => 'erreur_comptage', 'quantite' => abs($saisie - $reference)]];

        $ecart = QualificationEcart::qualifier(EtapeEcart::CHARGEMENT_TRANSFERT, 'Pack', $reference, $saisie, $parts);

        $this->assertSame($attendu, $ecart->sens);
        $this->assertSame($saisie - $reference, $ecart->ecart);
    }

    public static function sens(): array
    {
        return [
            'conforme' => [100, 100, SensEcart::CONFORME],
            'surplus' => [100, 104, SensEcart::SURPLUS],
            'manquant' => [100, 97, SensEcart::MANQUANT],
            'manquant total (0 est une vraie valeur)' => [100, 0, SensEcart::MANQUANT],
        ];
    }

    // ── Quantités et plafonds (ECLOG-003) ─────────────────────────────────────

    public function test_une_quantite_absente_est_refusee(): void
    {
        $this->assertErreur('saisissez la quantité (0 est accepté)', EtapeEcart::RECEPTION_VENTE, 10, null);
    }

    public function test_une_quantite_negative_est_refusee(): void
    {
        $this->assertErreur('ne peut pas être négative', EtapeEcart::RECEPTION_VENTE, 10, -1);
    }

    /** D2 révisée le 17/12/2026 : le client peut accepter plus que le chargé, avec un motif. */
    public function test_la_reception_d_une_vente_accepte_un_surplus_motive(): void
    {
        $ligne = new CommandeVenteLigne(['quantite_demandee' => 540, 'quantite_chargee' => 500, 'quantite_retournee' => 0]);
        $ref = ReferenceEcart::receptionVente($ligne);

        $this->assertSame([500, null], [$ref->reference, $ref->plafond]);
        $this->assertErreur('indiquez le motif de l\'écart (+100)', EtapeEcart::RECEPTION_VENTE, $ref->reference, 600, [], $ref->plafond);

        $ecart = QualificationEcart::qualifier(EtapeEcart::RECEPTION_VENTE, 'Pack', $ref->reference, 600, [['motif' => 'erreur_chargement', 'quantite' => 100]], $ref->plafond);
        $this->assertSame([100, SensEcart::SURPLUS], [$ecart->ecart, $ecart->sens]);
        $this->assertSame(TraitementEcart::DOCUMENTE, $ecart->parts[0]->traitement);
        // Le surplus sort du stock à la réception : aucun inventaire à signaler.
        $this->assertFalse($ecart->parts[0]->inventaireAFaire);
    }

    public function test_la_reception_d_un_transfert_ne_depasse_pas_le_charge_moins_le_retourne(): void
    {
        $sansRetour = ReferenceEcart::receptionTransfert(new TransfertLigne(['quantite_chargee' => 100, 'quantite_retournee' => 0]));
        $avecRetour = ReferenceEcart::receptionTransfert(new TransfertLigne(['quantite_chargee' => 100, 'quantite_retournee' => 30]));

        $this->assertSame([100, 100], [$sansRetour->reference, $sansRetour->plafond]);
        $this->assertSame([70, 70], [$avecRetour->reference, $avecRetour->plafond]);
        $this->assertErreur('105 saisis, mais au plus 100', EtapeEcart::RECEPTION_TRANSFERT, 100, 105, [], 100);
    }

    public function test_un_chargement_sans_precommande_n_a_pas_de_plafond(): void
    {
        $ref = ReferenceEcart::chargementVente(new CommandeVenteLigne(['quantite_demandee' => 10, 'quantite_preparee' => 8]), false);

        $this->assertSame([10, null, 0], [$ref->reference, $ref->plafond, $ref->nonPrepare]);
    }

    public function test_un_transfert_sans_quantite_demandee_n_a_pas_de_reference_de_chargement(): void
    {
        $this->assertNull(ReferenceEcart::chargementTransfert(new TransfertLigne(['quantite_demandee' => null])));
    }

    // ── Un seul motif par ligne (ECLOG-004 et D8 révisées le 20/12/2026, ECLOG-005) ──

    public function test_un_seul_motif_couvre_tout_l_ecart(): void
    {
        $ecart = QualificationEcart::qualifier(EtapeEcart::CHARGEMENT_VENTE, 'Pack', 100, 95, [
            ['motif' => 'non_prepare', 'quantite' => 5, 'commentaire' => '  '],
        ]);

        $this->assertCount(1, $ecart->parts);
        $this->assertSame(TraitementEcart::DOCUMENTE, $ecart->parts[0]->traitement);
        $this->assertNull($ecart->parts[0]->commentaire);
        $this->assertSame(0, $ecart->quantitePerte());
        $this->assertSame('Non préparé 5', $ecart->resume());
    }

    /** @return array<string, array{0: list<array<string, mixed>>}> */
    public static function plusieursMotifsChoisis(): array
    {
        return [
            'deux motifs qui couvrent l\'écart' => [[['motif' => 'casse', 'quantite' => 3], ['motif' => 'non_prepare', 'quantite' => 2]]],
            'deux motifs qui ne le couvrent pas' => [[['motif' => 'casse', 'quantite' => 3], ['motif' => 'perte', 'quantite' => 4]]],
            'le même motif deux fois' => [[['motif' => 'casse', 'quantite' => 2], ['motif' => 'casse', 'quantite' => 3]]],
            'un motif et une part vide' => [[['motif' => 'casse', 'quantite' => 5], []]],
        ];
    }

    #[DataProvider('plusieursMotifsChoisis')]
    public function test_plusieurs_motifs_choisis_sont_refuses(array $parts): void
    {
        $this->assertErreur('« Pack » : un seul motif par ligne ; choisissez le motif de l\'écart dans la liste.', EtapeEcart::CHARGEMENT_VENTE, 100, 95, $parts);
    }

    public function test_les_parts_du_serveur_s_ajoutent_au_motif_choisi_sans_compter_comme_motif(): void
    {
        // Précommande : « Non préparé (précommande) » posé par le serveur + un seul motif choisi.
        $precommande = QualificationEcart::qualifier(EtapeEcart::CHARGEMENT_VENTE, 'Pack', 540, 490, [['motif' => 'casse', 'quantite' => 10]], 500, nonPrepare: 40);
        $this->assertSame([MotifEcart::NON_PREPARE_PRECOMMANDE, MotifEcart::CASSE], array_map(fn ($p) => $p->motif, $precommande->parts));

        // Réception d'un transfert : un seul motif choisi + l'excédent déclaré à part.
        $reception = QualificationEcart::qualifier(EtapeEcart::RECEPTION_TRANSFERT, 'Pack', 10, 8, [['motif' => 'casse', 'quantite' => 2]], 10, 3);
        $this->assertSame([MotifEcart::CASSE, MotifEcart::EXCEDENT_CONSTATE], array_map(fn ($p) => $p->motif, $reception->parts));

        // La part automatique ne libère pas une place pour un second motif choisi.
        $this->assertErreur('un seul motif par ligne', EtapeEcart::CHARGEMENT_VENTE, 540, 480, [
            ['motif' => 'casse', 'quantite' => 10],
            ['motif' => 'perte', 'quantite' => 10],
        ], 500, nonPrepare: 40);
    }

    public function test_le_motif_doit_couvrir_tout_l_ecart(): void
    {
        $this->assertErreur('les motifs couvrent 3 sur un écart de -5', EtapeEcart::CHARGEMENT_VENTE, 100, 95, [['motif' => 'casse', 'quantite' => 3]]);
        $this->assertErreur('les motifs couvrent 7 sur un écart de -5', EtapeEcart::CHARGEMENT_VENTE, 100, 95, [['motif' => 'casse', 'quantite' => 7]]);
    }

    public function test_un_ecart_sans_motif_est_refuse(): void
    {
        $this->assertErreur('indiquez le motif de l\'écart (-3)', EtapeEcart::RECEPTION_TRANSFERT, 100, 97);
        $this->assertErreur('indiquez le motif de l\'écart (+4)', EtapeEcart::CHARGEMENT_TRANSFERT, 100, 104);
    }

    /** ECLOG-005 révisée le 20/12/2026 : le motif suffit, « Autre » compris. */
    public function test_autre_est_accepte_sans_commentaire(): void
    {
        foreach ([[], ['commentaire' => '   ']] as $enPlus) {
            $ecart = QualificationEcart::qualifier(EtapeEcart::RECEPTION_VENTE, 'Pack', 10, 8, [['motif' => 'autre', 'quantite' => 2, ...$enPlus]]);
            $this->assertSame([MotifEcart::AUTRE, 2, null], [$ecart->parts[0]->motif, $ecart->parts[0]->quantite, $ecart->parts[0]->commentaire]);
        }
    }

    /** Une ancienne version d'application envoie encore un commentaire par motif : il est conservé. */
    public function test_le_commentaire_d_un_motif_envoye_par_une_ancienne_application_est_conserve(): void
    {
        $ecart = QualificationEcart::qualifier(EtapeEcart::RECEPTION_VENTE, 'Pack', 10, 8, [['motif' => 'autre', 'quantite' => 2, 'commentaire' => ' Bidons sales ']]);
        $this->assertSame('Bidons sales', $ecart->parts[0]->commentaire);
    }

    #[DataProvider('quantitesDePartInvalides')]
    public function test_la_quantite_d_une_part_est_un_entier_positif(mixed $quantite): void
    {
        $this->assertErreur('doit être un nombre entier positif', EtapeEcart::RECEPTION_TRANSFERT, 10, 8, [['motif' => 'casse', 'quantite' => $quantite]]);
    }

    public static function quantitesDePartInvalides(): array
    {
        return ['zéro' => [0], 'négative' => [-2], 'décimale' => [1.5], 'texte' => ['deux'], 'absente' => [null]];
    }

    public function test_une_ligne_conforme_n_a_aucun_motif(): void
    {
        $this->assertErreur('aucun motif n\'est attendu sans écart', EtapeEcart::RECEPTION_TRANSFERT, 10, 10, [['motif' => 'casse', 'quantite' => 1]]);
        $this->assertSame([], QualificationEcart::qualifier(EtapeEcart::RECEPTION_TRANSFERT, 'Pack', 10, 10)->parts);
    }

    // ── Motifs selon l'étape et le sens (D4) ──────────────────────────────────

    public function test_un_motif_hors_de_son_etape_est_refuse(): void
    {
        $this->assertErreur('« Refus du client » n\'est pas possible', EtapeEcart::CHARGEMENT_VENTE, 10, 8, [['motif' => 'refus_client', 'quantite' => 2]]);
        $this->assertErreur('« Non préparé » n\'est pas possible', EtapeEcart::RECEPTION_TRANSFERT, 10, 8, [['motif' => 'non_prepare', 'quantite' => 2]]);
    }

    public function test_un_motif_hors_de_son_sens_est_refuse(): void
    {
        $this->assertErreur('« Ajout demandé » n\'est pas possible pour un Manquant', EtapeEcart::CHARGEMENT_VENTE, 10, 8, [['motif' => 'ajout_demande', 'quantite' => 2]]);
        $this->assertErreur('« Casse » n\'est pas possible pour un Surplus', EtapeEcart::CHARGEMENT_VENTE, 10, 12, [['motif' => 'casse', 'quantite' => 2]]);
        $this->assertErreur('« Refus du client » n\'est pas possible pour un Surplus', EtapeEcart::RECEPTION_VENTE, 10, 12, [['motif' => 'refus_client', 'quantite' => 2]]);
        $this->assertErreur('« Ajout demandé » n\'est pas possible pour un Surplus', EtapeEcart::RECEPTION_TRANSFERT, 10, 12, [['motif' => 'ajout_demande', 'quantite' => 2]]);
    }

    public function test_les_motifs_proposes_suivent_l_etape_et_le_sens(): void
    {
        $valeurs = fn (EtapeEcart $e, SensEcart $s) => array_map(fn (MotifEcart $m) => $m->value, MotifEcart::proposes($e, $s));

        $this->assertSame(['casse', 'perte', 'deterioration', 'erreur_chargement', 'ramene_site_source', 'erreur_comptage', 'autre'], $valeurs(EtapeEcart::RECEPTION_TRANSFERT, SensEcart::MANQUANT));
        $this->assertSame(['casse', 'perte', 'deterioration', 'erreur_chargement', 'refus_client', 'erreur_comptage', 'autre'], $valeurs(EtapeEcart::RECEPTION_VENTE, SensEcart::MANQUANT));
        $this->assertSame(['erreur_preparation', 'ajout_demande', 'erreur_comptage', 'autre'], $valeurs(EtapeEcart::CHARGEMENT_VENTE, SensEcart::SURPLUS));
        $this->assertSame(['erreur_chargement', 'erreur_comptage', 'autre'], $valeurs(EtapeEcart::RECEPTION_VENTE, SensEcart::SURPLUS));
        // Révision du 20/12/2026 : le surplus d'une réception de transfert a la même liste que la vente.
        $this->assertSame(['erreur_chargement', 'erreur_comptage', 'autre'], $valeurs(EtapeEcart::RECEPTION_TRANSFERT, SensEcart::SURPLUS));
        $this->assertSame([], $valeurs(EtapeEcart::RECEPTION_TRANSFERT, SensEcart::CONFORME));
    }

    #[DataProvider('traitements')]
    public function test_le_traitement_est_deduit_du_motif_et_de_l_etape(MotifEcart $motif, EtapeEcart $etape, ?TraitementEcart $attendu): void
    {
        $this->assertSame($attendu, $motif->traitement($etape));
    }

    public static function traitements(): array
    {
        return [
            'casse au chargement' => [MotifEcart::CASSE, EtapeEcart::CHARGEMENT_TRANSFERT, TraitementEcart::PERTE],
            'casse à la réception' => [MotifEcart::CASSE, EtapeEcart::RECEPTION_TRANSFERT, TraitementEcart::PERTE],
            'non préparé au chargement' => [MotifEcart::NON_PREPARE, EtapeEcart::CHARGEMENT_VENTE, TraitementEcart::DOCUMENTE],
            'erreur de chargement, transfert' => [MotifEcart::ERREUR_CHARGEMENT, EtapeEcart::RECEPTION_TRANSFERT, TraitementEcart::A_REGULARISER],
            'erreur de chargement, vente' => [MotifEcart::ERREUR_CHARGEMENT, EtapeEcart::RECEPTION_VENTE, TraitementEcart::DOCUMENTE],
            'ramené au site source' => [MotifEcart::RAMENE_SITE_SOURCE, EtapeEcart::RECEPTION_TRANSFERT, TraitementEcart::A_REGULARISER],
            'refus du client hors vente' => [MotifEcart::REFUS_CLIENT, EtapeEcart::RECEPTION_TRANSFERT, null],
            'excédent hors transfert' => [MotifEcart::EXCEDENT_CONSTATE, EtapeEcart::RECEPTION_VENTE, null],
        ];
    }

    public function test_l_inventaire_a_faire_est_marque_sans_rien_corriger(): void
    {
        $vente = QualificationEcart::qualifier(EtapeEcart::RECEPTION_VENTE, 'Pack', 10, 7, [['motif' => 'erreur_chargement', 'quantite' => 3]]);
        $transfert = QualificationEcart::qualifier(EtapeEcart::RECEPTION_TRANSFERT, 'Pack', 10, 7, [['motif' => 'erreur_chargement', 'quantite' => 3]]);

        $this->assertTrue($vente->parts[0]->inventaireAFaire);
        $this->assertFalse($transfert->parts[0]->inventaireAFaire);
        $this->assertSame(3, $transfert->quantiteTraitee(TraitementEcart::A_REGULARISER));
    }

    // ── Falsification par le client ───────────────────────────────────────────

    public function test_un_motif_inconnu_ou_un_sens_envoye_comme_motif_est_refuse(): void
    {
        $this->assertErreur('motif d\'écart inconnu', EtapeEcart::RECEPTION_TRANSFERT, 10, 8, [['motif' => 'surplus', 'quantite' => 2]]);
        $this->assertErreur('motif d\'écart inconnu', EtapeEcart::RECEPTION_TRANSFERT, 10, 8, [['quantite' => 2]]);
    }

    public function test_un_motif_automatique_ne_peut_pas_etre_envoye_par_le_client(): void
    {
        $this->assertErreur('« Non préparé (précommande) » est fixé par le serveur', EtapeEcart::CHARGEMENT_VENTE, 10, 8, [['motif' => 'non_prepare_precommande', 'quantite' => 2]]);
        $this->assertErreur('« Excédent constaté » est fixé par le serveur', EtapeEcart::RECEPTION_TRANSFERT, 10, 8, [['motif' => 'excedent_constate', 'quantite' => 2]]);
    }

    // ── Précommande (ECLOG-006, D15) ──────────────────────────────────────────

    public function test_la_part_non_preparee_est_creee_par_le_serveur_et_le_reste_qualifie_par_l_utilisateur(): void
    {
        $ref = ReferenceEcart::chargementVente(new CommandeVenteLigne(['quantite_demandee' => 540, 'quantite_preparee' => 500]), true);
        $this->assertSame([540, 500, 40], [$ref->reference, $ref->plafond, $ref->nonPrepare]);

        $ecart = QualificationEcart::qualifier(EtapeEcart::CHARGEMENT_VENTE, 'Pack', $ref->reference, 490, [['motif' => 'casse', 'quantite' => 10]], $ref->plafond, nonPrepare: $ref->nonPrepare);

        $this->assertSame(-50, $ecart->ecart);
        $this->assertSame([MotifEcart::NON_PREPARE_PRECOMMANDE, MotifEcart::CASSE], array_map(fn ($p) => $p->motif, $ecart->parts));
        $this->assertSame([40, 10], array_map(fn ($p) => $p->quantite, $ecart->parts));
        $this->assertSame(10, $ecart->quantitePerte());
    }

    public function test_une_precommande_chargee_comme_preparee_n_a_que_la_part_automatique(): void
    {
        $ecart = QualificationEcart::qualifier(EtapeEcart::CHARGEMENT_VENTE, 'Pack', 540, 500, [], 500, nonPrepare: 40);

        $this->assertCount(1, $ecart->parts);
        $this->assertSame(0, $ecart->quantitePerte());
    }

    public function test_le_manque_au_dela_du_non_prepare_doit_etre_qualifie(): void
    {
        $this->assertErreur('indiquez le motif de l\'écart (-50)', EtapeEcart::CHARGEMENT_VENTE, 540, 490, [], 500, nonPrepare: 40);
    }

    public function test_une_part_non_preparee_hors_precommande_est_une_erreur_de_programmation(): void
    {
        $this->expectException(LogicException::class);
        QualificationEcart::qualifier(EtapeEcart::RECEPTION_VENTE, 'Pack', 10, 5, [], nonPrepare: 5);
    }

    // ── Excédent (ECLOG-010) ──────────────────────────────────────────────────

    public function test_l_excedent_d_un_transfert_est_une_part_a_regulariser(): void
    {
        $ecart = QualificationEcart::qualifier(EtapeEcart::RECEPTION_TRANSFERT, 'Pack', 100, 100, [], 100, 5, 'Cinq packs de trop');

        $this->assertSame(SensEcart::CONFORME, $ecart->sens);
        $this->assertSame(5, $ecart->excedent);
        $this->assertSame(MotifEcart::EXCEDENT_CONSTATE, $ecart->parts[0]->motif);
        $this->assertSame(TraitementEcart::A_REGULARISER, $ecart->parts[0]->traitement);
        $this->assertSame('Cinq packs de trop', $ecart->parts[0]->commentaire);
    }

    public function test_un_excedent_hors_reception_de_transfert_ou_negatif_est_refuse(): void
    {
        $this->assertErreur('un excédent ne se déclare qu\'à la réception d\'un transfert', EtapeEcart::RECEPTION_VENTE, 10, 10, [], 10, 2);
        $this->assertErreur('l\'excédent ne peut pas être négatif', EtapeEcart::RECEPTION_TRANSFERT, 10, 10, [], 10, -2);
    }

    // ── Ancienne saisie : un type, un motif en texte (compatibilité, D1) ──────

    public function test_le_type_envoye_par_un_ancien_client_n_est_jamais_cru(): void
    {
        $this->assertSame([['motif' => 'autre', 'quantite' => 3, 'commentaire' => 'carton ouvert']], QualificationEcart::partsHeritees(-3, 'surplus', 'carton ouvert'));
        $this->assertSame([['motif' => 'autre', 'quantite' => 4, 'commentaire' => 'en trop']], QualificationEcart::partsHeritees(4, 'casse', 'en trop'));
        $this->assertSame([['motif' => 'casse', 'quantite' => 3, 'commentaire' => null]], QualificationEcart::partsHeritees(-3, 'casse', ' '));
        $this->assertSame([], QualificationEcart::partsHeritees(-3, 'manquant', null));
        $this->assertSame([], QualificationEcart::partsHeritees(0, 'conforme', 'RAS'));
    }

    public function test_une_casse_comptee_comme_recue_est_refusee(): void
    {
        $this->assertStringContainsString('quantité reçue en bon état', (string) QualificationEcart::erreurSaisieHeritee('Pack', 0, 'casse'));
        $this->assertStringContainsString('quantité reçue en bon état', (string) QualificationEcart::erreurSaisieHeritee('Pack', 0, 'perte'));
        $this->assertNull(QualificationEcart::erreurSaisieHeritee('Pack', -3, 'casse'));
        $this->assertNull(QualificationEcart::erreurSaisieHeritee('Pack', 0, 'conforme'));
    }

    public function test_les_erreurs_peuvent_etre_regroupees_sans_exception(): void
    {
        $this->assertSame([], QualificationEcart::erreurs(EtapeEcart::RECEPTION_VENTE, 'Pack', 10, 10));
        $this->assertCount(1, QualificationEcart::erreurs(EtapeEcart::RECEPTION_VENTE, 'Pack', 10, 7));
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    /** @param list<array<string, mixed>> $parts */
    private function assertErreur(string $attendu, EtapeEcart $etape, int $reference, ?int $saisie, array $parts = [], ?int $plafond = null, int $excedent = 0, int $nonPrepare = 0): void
    {
        try {
            QualificationEcart::qualifier($etape, 'Pack', $reference, $saisie, $parts, $plafond, $excedent, null, $nonPrepare);
        } catch (ValidationException $e) {
            $messages = implode(' | ', $e->errors()['statut'] ?? []);
            $this->assertStringContainsString($attendu, $messages);
            $this->assertStringContainsString('« Pack »', $messages);

            return;
        }

        $this->fail("Saisie acceptée alors que l'erreur « {$attendu} » était attendue.");
    }
}
