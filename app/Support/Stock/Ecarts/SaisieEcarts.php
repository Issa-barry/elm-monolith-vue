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
     * Excédent physique d'un transfert, déclaré à part de la quantité reçue (ECLOG-010).
     *
     * @return array<string, list<string>>
     */
    public static function reglesExcedent(string $prefixe = 'lignes.*'): array
    {
        return [
            "{$prefixe}.quantite_excedent" => ['sometimes', 'nullable', 'integer', 'min:0'],
            "{$prefixe}.commentaire_excedent" => ['sometimes', 'nullable', 'string', 'max:500'],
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
