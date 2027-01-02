<?php

namespace App\Support\Logistique;

use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Support\Stock\Ecarts\EtapeEcart;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Contrat des écarts d'un transfert par l'API (ADR 0081, lot 6). Les applications à jour envoient
 * seulement des quantités aux enregistrements intermédiaires, puis la répartition `ecarts[]` avec
 * la validation. L'ancien format (type d'écart choisi, motif en texte libre) reste accepté et tracé
 * tant que le contrôle strict est désactivé ; activé, il est refusé avec un code stable. Le contenu
 * de `ecarts[]` est toujours contrôlé par la qualification, quel que soit le réglage.
 */
final class SaisieEcartsApi
{
    /** Code stable de la réponse 422 : l'application doit être mise à jour. */
    public const CODE_APPLICATION_A_METTRE_A_JOUR = 'application_a_mettre_a_jour';

    /** Trace d'un envoi à l'ancien format : contrôle avant d'activer le réglage. */
    public const TRACE_ANCIEN_FORMAT = 'Écart de transfert envoyé par l\'API à l\'ancien format (application non mise à jour)';

    public const MESSAGE_BROUILLON = 'Mettez à jour l\'application : les motifs d\'un écart se déclarent à la validation, avec leur quantité, et ne s\'enregistrent plus avec les quantités.';

    /** Champs de l'ancien format aux enregistrements intermédiaires, par étape. */
    private const CHAMPS_HERITES = [
        'chargement' => ['motif_ecart_chargement'],
        'reception' => ['ecart_type', 'ecart_motif'],
    ];

    public static function strict(): bool
    {
        return (bool) config('logistique.ecarts_api_stricts', false);
    }

    public static function messageValidation(string $article, int $ecart): string
    {
        $signe = $ecart > 0 ? '+' : '';

        return "« {$article} » : mettez à jour l'application pour déclarer les motifs de cet écart ({$signe}{$ecart}), puis rouvrez le transfert.";
    }

    /**
     * Enregistrement intermédiaire (PUT des quantités) : un motif ou un type d'écart envoyé est
     * l'ancien format. Refusé si le contrôle strict est activé (réponse 422 levée), sinon tracé.
     *
     * @param  'chargement'|'reception'  $etape
     * @param  list<array<string, mixed>>  $lignes
     */
    public static function controlerBrouillon(Request $request, TransfertLogistique $transfert, string $etape, array $lignes): void
    {
        $heritees = array_values(array_filter($lignes, fn (array $ligne) => self::porteAncienFormat($ligne, $etape)));
        if ($heritees === []) {
            return;
        }

        if (self::strict()) {
            throw new HttpResponseException(response()->json(['message' => self::MESSAGE_BROUILLON, 'code' => self::CODE_APPLICATION_A_METTRE_A_JOUR], 422));
        }

        self::tracer($transfert, $etape, array_column($heritees, 'id'), $request);
    }

    /**
     * Validation : une ligne avec un écart et sans `ecarts[]` est à l'ancien format. Le contrôle
     * strict ajoute son refus à $erreurs et renvoie true ; sinon l'envoi est tracé et converti.
     * Une ligne conforme n'est jamais concernée.
     *
     * @param  list<string>  $erreurs
     */
    public static function controlerValidation(TransfertLogistique $transfert, TransfertLigne $ligne, EtapeEcart $etape, string $article, int $ecart, array &$erreurs): bool
    {
        if ($ecart === 0) {
            return false;
        }

        if (self::strict()) {
            $erreurs[] = self::messageValidation($article, $ecart);

            return true;
        }

        self::tracer($transfert, $etape === EtapeEcart::RECEPTION_TRANSFERT ? 'reception' : 'chargement', [$ligne->id], request());

        return false;
    }

    /** Refus de la validation en réponse 422, avec le code stable quand l'application est en cause. */
    public static function refus(ValidationException $e): JsonResponse
    {
        $reponse = ['message' => implode(' ', $e->errors()['statut'] ?? [])];
        if (self::concerne($e)) {
            $reponse['code'] = self::CODE_APPLICATION_A_METTRE_A_JOUR;
        }

        return response()->json($reponse, 422);
    }

    public static function concerne(ValidationException $e): bool
    {
        return in_array(self::CODE_APPLICATION_A_METTRE_A_JOUR, $e->errors()['code'] ?? [], true);
    }

    /** @param array<string, mixed> $ligne */
    private static function porteAncienFormat(array $ligne, string $etape): bool
    {
        foreach (self::CHAMPS_HERITES[$etape] as $champ) {
            $valeur = $ligne[$champ] ?? null;
            if ($champ === 'ecart_type' ? ! in_array($valeur, [null, '', 'conforme'], true) : trim((string) $valeur) !== '') {
                return true;
            }
        }

        return false;
    }

    /** @param list<mixed> $lignes */
    private static function tracer(TransfertLogistique $transfert, string $etape, array $lignes, ?Request $request): void
    {
        Log::warning(self::TRACE_ANCIEN_FORMAT, [
            'transfert_id' => $transfert->id,
            'etape' => $etape,
            'lignes' => $lignes,
            'user_id' => $request?->user()?->id,
            'route' => $request?->route()?->getName(),
            'user_agent' => $request?->userAgent(),
        ]);
    }
}
