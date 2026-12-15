<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Migration de DONNÉES (ADR 0077) : renseigne `premiere_reception_at` des transferts déjà
 * réceptionnés au moins une fois, y compris ceux dont la réception a été invalidée depuis (ils sont
 * revenus en « Livraison en cours » et rien d'autre ne les distingue d'un transfert jamais arrivé).
 *
 * Date retenue : la plus ancienne des traces HORODATÉES d'une réception :
 *  - une activité qui n'existe qu'après une réception (réception validée ou invalidée, décision
 *    d'approbation, versement de commission, clôture) ;
 *  - une entrée de stock écrite par une ligne du transfert, annulée comprise (seule la réception en
 *    écrit une : le retour au site source a sa propre source, TransfertRetourLigne) ;
 *  - la date de décision d'approbation, encore présente tant que la réception n'a pas été invalidée.
 * La date d'arrivée réelle (un jour, sans heure) ne sert qu'en l'absence de toute trace horodatée :
 * elle donnerait sinon 00:00 au lieu de l'heure réelle (décision du 07/12/2026, C2).
 * Aucune date n'est inventée : un transfert sans aucune de ces traces reste à null.
 *
 * Non destructive et idempotente : seules les lignes encore à null sont écrites.
 */
return new class extends Migration
{
    private const ACTIONS_APRES_RECEPTION = [
        'reception_validee',
        'reception_invalidee',
        'validation_admin_accord',
        'validation_admin_refus',
        'validation_admin_auto',
        'validation_accord',
        'validation_refus',
        'versement_effectue',
        'cloture',
    ];

    private const SOURCE_LIGNE = 'App\\Models\\TransfertLigne';

    public function up(): void
    {
        $activites = DB::table('transfert_activites')
            ->whereIn('action', self::ACTIONS_APRES_RECEPTION)
            ->groupBy('transfert_logistique_id')
            ->selectRaw('transfert_logistique_id, MIN(created_at) as premiere')
            ->pluck('premiere', 'transfert_logistique_id');

        $entrees = DB::table('mouvements_stock as m')
            ->join('transfert_lignes as tl', 'tl.id', '=', 'm.source_id')
            ->where('m.source_type', self::SOURCE_LIGNE)
            ->where('m.type', 'entree')
            ->groupBy('tl.transfert_logistique_id')
            ->selectRaw('tl.transfert_logistique_id, MIN(m.created_at) as premiere')
            ->pluck('premiere', 'transfert_logistique_id');

        DB::table('transferts_logistiques')
            ->whereNull('premiere_reception_at')
            ->select(['id', 'date_arrivee_reelle', 'validated_at'])
            // Par identifiant, pas par page : les lignes écrites sortent du filtre whereNull.
            ->chunkById(500, function ($transferts) use ($activites, $entrees) {
                foreach ($transferts as $transfert) {
                    $premiere = collect([
                        $activites[$transfert->id] ?? null,
                        $entrees[$transfert->id] ?? null,
                        $transfert->validated_at,
                    ])
                        ->filter()
                        ->map(fn ($date) => Carbon::parse($date))
                        ->min();

                    if ($premiere === null && $transfert->date_arrivee_reelle !== null) {
                        $premiere = Carbon::parse($transfert->date_arrivee_reelle)->startOfDay();
                    }

                    if ($premiere !== null) {
                        DB::table('transferts_logistiques')
                            ->where('id', $transfert->id)
                            ->whereNull('premiere_reception_at')
                            ->update(['premiere_reception_at' => $premiere->format('Y-m-d H:i:s')]);
                    }
                }
            });
    }

    /** Pas de rollback de données : la colonne disparaît avec le rollback de la migration de schéma. */
    public function down(): void
    {
        //
    }
};
