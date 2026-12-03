<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Suivi et report des retenues de paie (ADR 0075) :
 * - `montant_retenu` : part réellement retenue, figée à la validation de la période. Vide = période
 *   ouverte, ou validée avant ce suivi ;
 * - `reste_reportable` : solde à reporter, figé à la validation de la période. Zéro pour
 *   l'historique : un ancien excédent n'est jamais prélevé automatiquement ;
 * - `date_origine` : date de la retenue d'origine (les plus anciennes sont récupérées d'abord) ;
 * - `reportee_de_id` : retenue dont celle-ci reprend le solde. L'index unique garantit qu'un solde
 *   n'est repris qu'une fois ;
 * - `origine_id` : première retenue de la chaîne de reports.
 *
 * Non destructive : aucune donnée existante n'est modifiée. Le retour arrière est refusé dès qu'un
 * solde ou un report existe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paie_variables', function (Blueprint $table) {
            $table->decimal('montant_retenu', 15, 2)->nullable()->after('montant');
            $table->decimal('reste_reportable', 15, 2)->default(0)->after('montant_retenu');
            $table->date('date_origine')->nullable()->after('reste_reportable');
            $table->ulid('reportee_de_id')->nullable()->after('date_origine');
            $table->ulid('origine_id')->nullable()->after('reportee_de_id');

            $table->unique('reportee_de_id', 'paie_variables_reportee_de_unique');
            $table->index('origine_id', 'paie_variables_origine_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('paie_variables')->where('reste_reportable', '>', 0)->orWhereNotNull('reportee_de_id')->exists()) {
            throw new RuntimeException('Retour arrière refusé : des soldes de retenues sont suivis ou reportés. Les supprimer ferait perdre leur historique.');
        }

        Schema::table('paie_variables', function (Blueprint $table) {
            $table->dropUnique('paie_variables_reportee_de_unique');
            $table->dropIndex('paie_variables_origine_idx');
            $table->dropColumn(['montant_retenu', 'reste_reportable', 'date_origine', 'reportee_de_id', 'origine_id']);
        });
    }
};
