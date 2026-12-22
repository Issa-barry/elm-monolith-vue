<?php

namespace App\Support\Stock\Ecarts;

use App\Enums\TypeEcartLogistique;

/**
 * Passerelle entre la saisie d'une ligne (écran web ou API) et la qualification (ADR 0081). Lit le
 * motif choisi `ecarts[]` (un élément au plus, D8 révisée le 20/12/2026) ou, tant qu'un écran ou une
 * application ne l'envoie pas, convertit l'ancienne saisie (type + motif en texte libre). Donne aussi les valeurs des colonnes d'écart existantes
 * (JOURNAL-005). Aucune lecture ni écriture en base.
 */
final class SaisieEcarts
{
    /**
     * Règles de format du motif d'une ligne : `ecarts[]` garde la forme d'une liste pour le contrat
     * d'API, avec un seul élément (D8 révisée le 20/12/2026). Le fond (motifs permis, quantité,
     * plafonds) est contrôlé par la qualification, avec des messages qui nomment l'article.
     *
     * @return array<string, list<string>>
     */
    public static function regles(string $prefixe = 'lignes.*'): array
    {
        return [
            "{$prefixe}.ecarts" => ['sometimes', 'nullable', 'array', 'max:1'],
            "{$prefixe}.ecarts.*" => ['array'],
            "{$prefixe}.ecarts.*.motif" => ['nullable', 'string', 'max:40'],
            "{$prefixe}.ecarts.*.quantite" => ['nullable', 'integer'],
            "{$prefixe}.ecarts.*.commentaire" => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Messages des règles de format, à passer avec regles().
     *
     * @return array<string, string>
     */
    public static function messages(string $prefixe = 'lignes.*'): array
    {
        return [
            "{$prefixe}.ecarts.max" => 'Un seul motif par ligne : choisissez le motif de l\'écart dans la liste.',
        ];
    }

    /**
     * Commentaire général facultatif de l'opération (chargement ou réception), écrit dans sa trace
     * d'activité (ECLOG-005 révisée le 20/12/2026). Il ne qualifie aucun écart : chaque ligne garde
     * son motif.
     *
     * @return array<string, list<string>>
     */
    public static function reglesCommentaireGeneral(): array
    {
        return ['commentaire' => ['sometimes', 'nullable', 'string', 'max:500']];
    }

    public static function commentaireGeneral(mixed $valeur): ?string
    {
        return is_string($valeur) ? PartEcart::commentaire($valeur) : null;
    }

    /**
     * Surplus de la réception d'un transfert : traitement proposé quand il est saisi dans la quantité
     * reçue (révision du 20/12/2026), ou excédent déclaré à part par une ancienne application
     * (ECLOG-010, toujours accepté).
     *
     * @return array<string, list<string>>
     */
    public static function reglesExcedent(string $prefixe = 'lignes.*'): array
    {
        return [
            "{$prefixe}.quantite_excedent" => ['sometimes', 'nullable', 'integer', 'min:0'],
            "{$prefixe}.commentaire_excedent" => ['sometimes', 'nullable', 'string', 'max:500'],
            ...self::reglesTraitementSurplus($prefixe),
        ];
    }

    /**
     * Traitement d'un surplus saisi dans la quantité de la ligne (révision du 20/12/2026) : réception
     * d'un transfert ou d'une vente. Sa cohérence avec l'étape est contrôlée par la qualification.
     *
     * @return array<string, list<string>>
     */
    public static function reglesTraitementSurplus(string $prefixe = 'lignes.*'): array
    {
        return [
            "{$prefixe}.traitement_surplus" => ['sometimes', 'nullable', 'string', 'in:'.implode(',', array_column(TraitementSurplus::cases(), 'value'))],
            "{$prefixe}.commentaire_surplus" => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Qualifie la saisie d'une ligne. Un refus est ajouté à $erreurs, que l'appelant regroupe pour
     * toutes les lignes de l'opération ; la ligne refusée renvoie null.
     *
     * @param  array<string, mixed>  $donnees  saisie de la ligne : `ecarts`, `quantite_excedent`, `commentaire_excedent`
     * @param  ?string  $typeHerite  ancien type d'écart : jamais cru (seuls casse et perte nomment une cause)
     * @param  ?string  $texteHerite  ancien motif en texte libre
     * @param  list<string>  $erreurs
     */
    public static function qualifier(
        EtapeEcart $etape,
        string $article,
        ReferenceEcart $reference,
        ?int $saisie,
        array $donnees,
        ?string $typeHerite,
        ?string $texteHerite,
        array &$erreurs,
    ): ?EcartQualifie {
        $parts = self::partsEnvoyees($donnees);

        if ($parts === null && $saisie !== null) {
            $ecart = $saisie - $reference->reference;

            $refus = $etape->estChargement() ? null : QualificationEcart::erreurSaisieHeritee($article, $ecart, $typeHerite);
            if ($refus !== null) {
                $erreurs[] = $refus;

                return null;
            }

            // La part non préparée d'une précommande est posée par le serveur : l'ancien motif ne
            // couvre que le reste (ECLOG-006).
            $parts = QualificationEcart::partsHeritees($ecart + $reference->nonPrepare, $typeHerite, $texteHerite);
        }

        $excedent = $donnees['quantite_excedent'] ?? null;
        $surplus = $reference->plafond !== null && $saisie !== null ? max(0, $saisie - $reference->plafond) : 0;

        // Surplus saisi dans la quantité reçue d'un transfert : la part au-delà du plafond entre au
        // journal comme excédent, hors stock ; la quantité reçue reste plafonnée (révision du 20/12/2026).
        if ($surplus > 0 && $etape === EtapeEcart::RECEPTION_TRANSFERT) {
            if (is_numeric($excedent) && (int) $excedent > 0) {
                $erreurs[] = "« {$article} » : le surplus est déjà compris dans la quantité reçue ; ne le déclarez pas une seconde fois comme excédent.";

                return null;
            }

            [$refus, $resultat] = QualificationEcart::evaluer(
                $etape,
                $article,
                $reference->reference,
                $reference->plafond,
                [],
                $reference->plafond,
                $surplus,
                isset($donnees['commentaire_excedent']) ? (string) $donnees['commentaire_excedent'] : null,
                $reference->nonPrepare,
                SurplusSaisi::depuis($donnees),
            );

            array_push($erreurs, ...$refus);

            return $resultat;
        }

        // Surplus refusé par le client à la réception d'une vente : la quantité livrée reste celle du
        // chargé net ; le surplus entre au journal à part, ni facturé ni sorti du stock, son retour au
        // site restant à confirmer. Sans traitement (ancienne application) ou accepté, il est facturé
        // comme avant (D2 révisée le 17/12/2026).
        $surplusVente = $saisie !== null ? max(0, $saisie - $reference->reference) : 0;
        $traitementVente = $donnees['traitement_surplus'] ?? null;
        if ($surplusVente > 0 && $etape === EtapeEcart::RECEPTION_VENTE && $traitementVente !== null
            && ! in_array(TraitementSurplus::tryFrom((string) $traitementVente), TraitementSurplus::pour($etape), true)) {
            $erreurs[] = "« {$article} » : choisissez le traitement du surplus (+{$surplusVente}) : ".TraitementSurplus::choix($etape).'.';

            return null;
        }
        if ($surplusVente > 0 && $etape === EtapeEcart::RECEPTION_VENTE && $traitementVente === TraitementSurplus::REFUSER->value) {
            [$refus, $resultat] = QualificationEcart::evaluer(
                $etape,
                $article,
                $reference->reference,
                $reference->reference,
                [],
                null,
                $surplusVente,
                null,
                $reference->nonPrepare,
                SurplusSaisi::depuis($donnees),
            );

            array_push($erreurs, ...$refus);

            return $resultat;
        }

        [$refus, $resultat] = QualificationEcart::evaluer(
            $etape,
            $article,
            $reference->reference,
            $saisie,
            $parts ?? [],
            $reference->plafond,
            is_numeric($excedent) ? (int) $excedent : 0,
            isset($donnees['commentaire_excedent']) ? (string) $donnees['commentaire_excedent'] : null,
            $reference->nonPrepare,
        );

        array_push($erreurs, ...$refus);

        return $resultat;
    }

    /** Sens calculé, écrit dans la colonne de type d'écart de la ligne. */
    public static function type(EcartQualifie $ecart): TypeEcartLogistique
    {
        return TypeEcartLogistique::pourSens($ecart->sens);
    }

    /**
     * Motif écrit sur la ligne : le texte de l'ancienne saisie tel quel, sinon le résumé des parts
     * (« Casse 3 ; Non préparé 2 »).
     *
     * @param  array<string, mixed>  $donnees
     */
    public static function motif(EcartQualifie $ecart, array $donnees, ?string $texteHerite): ?string
    {
        $texte = PartEcart::commentaire($texteHerite);

        if (self::partsEnvoyees($donnees) === null && $texte !== null) {
            return $texte;
        }

        $resume = $ecart->resume();

        return $resume !== null ? mb_substr($resume, 0, 500) : null;
    }

    /**
     * @param  array<string, mixed>  $donnees
     * @return ?list<array<string, mixed>> null quand la ligne n'envoie pas le nouveau format
     */
    private static function partsEnvoyees(array $donnees): ?array
    {
        $parts = $donnees['ecarts'] ?? null;

        return is_array($parts) ? array_values(array_filter($parts, 'is_array')) : null;
    }
}
