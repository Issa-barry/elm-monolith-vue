<?php

namespace App\Support\Stock\Ecarts;

use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Qualification d'un écart de quantité, commune au chargement et à la réception des ventes et des
 * transferts (ADR 0081) : sens calculé, plafond, motif, traitement. Ne lit ni n'écrit rien en base
 * et ne décide d'aucun mouvement de stock, d'aucune facture ni commission : chaque service d'étape
 * applique ses propres conséquences.
 *
 * Un seul motif choisi par ligne (D8 révisée le 20/12/2026). Les parts posées par le serveur
 * s'ajoutent à ce motif sans en être : « Non préparé (précommande) » d'une précommande et
 * « Excédent constaté » d'une réception de transfert.
 */
final class QualificationEcart
{
    /** Types d'écart historiques qui désignaient une cause (ADR 0032) : jamais réécrits. */
    private const TYPES_HERITES_CAUSE = ['casse' => MotifEcart::CASSE, 'perte' => MotifEcart::PERTE];

    /**
     * @param  list<array<string, mixed>>  $parts  motif choisi (une part au plus) : motif, quantite, commentaire
     * @param  ?int  $plafond  quantité saisissable maximale ; null sans plafond
     * @param  int  $excedent  excédent physique de la réception d'un transfert : surplus saisi dans la quantité reçue (au-delà du plafond) ou déclaré à part par une ancienne application (ECLOG-010)
     * @param  ?SurplusSaisi  $surplus  motif choisi et traitement proposé pour ce surplus ; null pour l'ancien format (« Excédent constaté », sans proposition)
     * @param  int  $nonPrepare  part demandée − préparée d'une précommande, créée par le serveur (ECLOG-006)
     *
     * @throws ValidationException si la saisie ne respecte pas les règles ECLOG
     */
    public static function qualifier(
        EtapeEcart $etape,
        string $article,
        int $reference,
        ?int $saisie,
        array $parts = [],
        ?int $plafond = null,
        int $excedent = 0,
        ?string $commentaireExcedent = null,
        int $nonPrepare = 0,
        ?SurplusSaisi $surplus = null,
    ): EcartQualifie {
        [$erreurs, $resultat] = self::analyser($etape, $article, $reference, $saisie, $parts, $plafond, $excedent, $commentaireExcedent, $nonPrepare, $surplus);

        if ($erreurs !== []) {
            throw ValidationException::withMessages(['statut' => $erreurs]);
        }

        return $resultat;
    }

    /**
     * Mêmes règles que qualifier(), sans exception : pour regrouper les erreurs de plusieurs lignes.
     *
     * @param  list<array<string, mixed>>  $parts
     * @return list<string>
     */
    public static function erreurs(
        EtapeEcart $etape,
        string $article,
        int $reference,
        ?int $saisie,
        array $parts = [],
        ?int $plafond = null,
        int $excedent = 0,
        ?string $commentaireExcedent = null,
        int $nonPrepare = 0,
        ?SurplusSaisi $surplus = null,
    ): array {
        return self::analyser($etape, $article, $reference, $saisie, $parts, $plafond, $excedent, $commentaireExcedent, $nonPrepare, $surplus)[0];
    }

    /**
     * Mêmes règles, résultat et erreurs ensemble : pour qualifier chaque ligne d'une opération en
     * regroupant les refus de toutes ses lignes.
     *
     * @param  list<array<string, mixed>>  $parts
     * @return array{0: list<string>, 1: ?EcartQualifie}
     */
    public static function evaluer(
        EtapeEcart $etape,
        string $article,
        int $reference,
        ?int $saisie,
        array $parts = [],
        ?int $plafond = null,
        int $excedent = 0,
        ?string $commentaireExcedent = null,
        int $nonPrepare = 0,
        ?SurplusSaisi $surplus = null,
    ): array {
        return self::analyser($etape, $article, $reference, $saisie, $parts, $plafond, $excedent, $commentaireExcedent, $nonPrepare, $surplus);
    }

    /** Refus d'une ligne qui envoie plusieurs motifs choisis (D8 révisée le 20/12/2026). */
    public static function messageUnSeulMotif(string $article): string
    {
        return "« {$article} » : un seul motif par ligne ; choisissez le motif de l'écart dans la liste.";
    }

    /**
     * Saisie des écrans et de l'API d'avant l'ADR 0081 (un type, un motif en texte libre), convertie
     * en parts. Le type n'est jamais cru : seul « casse » ou « perte » sur un manquant devient le
     * motif correspondant ; tout autre texte devient « Autre ».
     *
     * @return list<array{motif: string, quantite: int, commentaire: ?string}>
     */
    public static function partsHeritees(int $ecart, ?string $type, ?string $texte): array
    {
        $texte = PartEcart::commentaire($texte);

        if ($ecart === 0) {
            return [];
        }

        $motif = $ecart < 0 ? (self::TYPES_HERITES_CAUSE[$type] ?? null) : null;

        if ($motif === null && $texte === null) {
            return [];
        }

        return [['motif' => ($motif ?? MotifEcart::AUTRE)->value, 'quantite' => abs($ecart), 'commentaire' => $texte]];
    }

    /**
     * D1 : une casse ou une perte n'est jamais « comptée comme reçue ». Un ancien client qui déclare
     * ce type sans écart est refusé au lieu de voir sa déclaration disparaître.
     */
    public static function erreurSaisieHeritee(string $article, int $ecart, ?string $type): ?string
    {
        if ($ecart === 0 && array_key_exists((string) $type, self::TYPES_HERITES_CAUSE)) {
            return "« {$article} » : saisissez la quantité reçue en bon état ; la marchandise cassée ou perdue n'est pas comptée comme reçue.";
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $parts
     * @return array{0: list<string>, 1: ?EcartQualifie}
     */
    private static function analyser(
        EtapeEcart $etape,
        string $article,
        int $reference,
        ?int $saisie,
        array $parts,
        ?int $plafond,
        int $excedent,
        ?string $commentaireExcedent,
        int $nonPrepare,
        ?SurplusSaisi $surplus = null,
    ): array {
        if ($reference < 0) {
            throw new LogicException("Quantité de référence négative pour « {$article} ».");
        }
        if ($nonPrepare < 0 || ($nonPrepare > 0 && $etape !== EtapeEcart::CHARGEMENT_VENTE)) {
            throw new LogicException('La part non préparée ne concerne que le chargement d\'une précommande.');
        }

        if ($saisie === null) {
            return [["« {$article} » : saisissez la quantité (0 est accepté)."], null];
        }
        if ($saisie < 0) {
            return [["« {$article} » : la quantité ne peut pas être négative."], null];
        }
        if ($plafond !== null && $saisie > $plafond) {
            return [["« {$article} » : {$saisie} saisis, mais au plus {$plafond} sont possibles."], null];
        }

        $erreurs = [];

        if ($excedent < 0) {
            $erreurs[] = "« {$article} » : l'excédent ne peut pas être négatif.";
        } elseif ($excedent > 0 && ! self::surplusHorsQuantite($etape, $surplus)) {
            $erreurs[] = "« {$article} » : un excédent ne se déclare qu'à la réception d'un transfert.";
        }

        $ecart = $saisie - $reference;
        $sens = SensEcart::depuis($ecart);

        if ($nonPrepare > max(0, -$ecart)) {
            throw new LogicException("La part non préparée de « {$article} » dépasse le manquant : le plafond de la quantité préparée n'a pas été appliqué.");
        }

        $qualifiees = $nonPrepare > 0
            ? [new PartEcart(MotifEcart::NON_PREPARE_PRECOMMANDE, $nonPrepare, null, TraitementEcart::DOCUMENTE)]
            : [];

        if ($sens === SensEcart::CONFORME && $parts !== []) {
            $erreurs[] = "« {$article} » : aucun motif n'est attendu sans écart.";
        } elseif (count($parts) > 1) {
            // D8 révisée : jamais de répartition manuelle, même envoyée par un client ancien ou modifié.
            $erreurs[] = self::messageUnSeulMotif($article);
        } else {
            [$erreursParts, $partsSaisies] = self::analyserParts($etape, $sens, $article, $parts);
            $erreurs = [...$erreurs, ...$erreursParts];
            $qualifiees = [...$qualifiees, ...$partsSaisies];

            $attendu = abs($ecart);
            $couvert = array_sum(array_map(fn (PartEcart $p) => $p->quantite, $qualifiees));
            if ($erreursParts === [] && $attendu > 0 && $couvert !== $attendu) {
                $signe = $ecart > 0 ? '+' : '';
                $erreurs[] = $couvert === $nonPrepare
                    ? "« {$article} » : indiquez le motif de l'écart ({$signe}{$ecart})."
                    : "« {$article} » : les motifs couvrent {$couvert} sur un écart de {$signe}{$ecart}.";
            }
        }

        if ($excedent > 0 && self::surplusHorsQuantite($etape, $surplus)) {
            [$erreursSurplus, $partSurplus] = self::partSurplus($etape, $article, $excedent, $commentaireExcedent, $surplus);
            $erreurs = [...$erreurs, ...$erreursSurplus];
            if ($partSurplus !== null) {
                $qualifiees[] = $partSurplus;
            }
        }

        if ($erreurs !== []) {
            return [$erreurs, null];
        }

        return [[], new EcartQualifie($etape, $reference, $saisie, $ecart, $sens, $qualifiees, max(0, $excedent))];
    }

    /**
     * Surplus porté à part de la quantité de la ligne : excédent d'une réception de transfert (saisi
     * dans le reçu ou déclaré par une ancienne application), ou surplus refusé par le client à la
     * réception d'une vente (révision du 20/12/2026).
     */
    private static function surplusHorsQuantite(EtapeEcart $etape, ?SurplusSaisi $surplus): bool
    {
        return $etape === EtapeEcart::RECEPTION_TRANSFERT
            || ($etape === EtapeEcart::RECEPTION_VENTE && $surplus !== null);
    }

    /**
     * Part du surplus d'une réception de transfert : toujours hors stock et à régulariser, quel que
     * soit son motif (révision du 20/12/2026). Saisi dans la quantité reçue, il porte le motif choisi
     * dans la liste des surplus et le traitement proposé par le réceptionnaire ; déclaré à part par
     * une ancienne application, il reste « Excédent constaté », sans proposition.
     *
     * @return array{0: list<string>, 1: ?PartEcart}
     */
    private static function partSurplus(EtapeEcart $etape, string $article, int $quantite, ?string $commentaireExcedent, ?SurplusSaisi $surplus): array
    {
        if ($surplus === null) {
            return [[], new PartEcart(MotifEcart::EXCEDENT_CONSTATE, $quantite, PartEcart::commentaire($commentaireExcedent), TraitementEcart::A_REGULARISER, excedent: true)];
        }

        $erreurs = [];
        $motif = MotifEcart::tryFrom((string) $surplus->motif);
        if ($motif === null) {
            $erreurs[] = "« {$article} » : indiquez le motif du surplus (+{$quantite}).";
        } elseif (! in_array($motif, MotifEcart::proposes($etape, SensEcart::SURPLUS), true)) {
            $erreurs[] = "« {$article} » : le motif « {$motif->label()} » n'est pas possible pour un surplus (".$etape->label().').';
        }

        $traitement = TraitementSurplus::tryFrom((string) $surplus->traitement);
        $commentaireTraitement = PartEcart::commentaire($surplus->commentaireTraitement);
        if ($traitement === null || ! in_array($traitement, TraitementSurplus::pour($etape), true)) {
            $erreurs[] = "« {$article} » : choisissez le traitement du surplus (+{$quantite}) : ".TraitementSurplus::choix($etape).'.';
        } elseif ($traitement->commentaireObligatoire() && $commentaireTraitement === null) {
            $erreurs[] = "« {$article} » : justifiez le classement sans suite du surplus.";
        }

        if ($erreurs !== []) {
            return [$erreurs, null];
        }

        return [[], new PartEcart(
            $motif,
            $quantite,
            PartEcart::commentaire($commentaireExcedent),
            TraitementEcart::A_REGULARISER,
            excedent: true,
            traitementPropose: $traitement,
            commentairePropose: $commentaireTraitement,
        )];
    }

    /**
     * @param  list<array<string, mixed>>  $parts
     * @return array{0: list<string>, 1: list<PartEcart>}
     */
    private static function analyserParts(EtapeEcart $etape, SensEcart $sens, string $article, array $parts): array
    {
        $erreurs = [];
        $qualifiees = [];

        foreach ($parts as $part) {
            $motif = MotifEcart::tryFrom((string) ($part['motif'] ?? ''));
            if ($motif === null) {
                $erreurs[] = "« {$article} » : motif d'écart inconnu.";

                continue;
            }
            if ($motif->estAutomatique()) {
                $erreurs[] = "« {$article} » : le motif « {$motif->label()} » est fixé par le serveur.";

                continue;
            }

            $traitement = $motif->traitement($etape);
            if ($traitement === null || ! $motif->permisPourSens($sens, $etape)) {
                $erreurs[] = "« {$article} » : le motif « {$motif->label()} » n'est pas possible pour un {$sens->label()} ({$etape->label()}).";

                continue;
            }
            $quantite = $part['quantite'] ?? null;
            if (! is_int($quantite) && ! (is_string($quantite) && ctype_digit($quantite))) {
                $quantite = null;
            }
            if ($quantite === null || (int) $quantite <= 0) {
                $erreurs[] = "« {$article} » : la quantité du motif « {$motif->label()} » doit être un nombre entier positif.";

                continue;
            }

            // ECLOG-005 révisée le 20/12/2026 : le motif suffit, « Autre » compris. Un commentaire
            // encore envoyé par une ancienne application est gardé tel quel.
            $commentaire = PartEcart::commentaire(isset($part['commentaire']) ? (string) $part['commentaire'] : null);

            $qualifiees[] = new PartEcart($motif, (int) $quantite, $commentaire, $traitement, $motif->inventaireAFaire($etape, $sens));
        }

        return [$erreurs, $qualifiees];
    }
}
