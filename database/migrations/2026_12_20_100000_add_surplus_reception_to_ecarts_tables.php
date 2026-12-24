<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Surplus de réception saisi dans la quantité reçue et traité dès la réception (ADR 0081, révision
 * du 20/12/2026) : la part garde son caractère d'excédent, le traitement proposé par le
 * réceptionnaire et, pour un retour au site source, la confirmation de l'arrivée. Colonnes
 * ajoutées seulement ; les excédents déjà déclarés à part (« Excédent constaté ») sont marqués.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ecarts_repartitions', function (Blueprint $table) {
            $table->boolean('est_excedent')->default(false)->after('traitement');
            $table->string('traitement_propose', 20)->nullable()->after('est_excedent');
            $table->string('traitement_propose_commentaire', 500)->nullable()->after('traitement_propose');
        });

        DB::table('ecarts_repartitions')->where('motif', 'excedent_constate')->update(['est_excedent' => true]);

        Schema::table('ecarts_regularisations', function (Blueprint $table) {
            $table->timestamp('arrivee_confirmee_at')->nullable()->after('decide_at');
            $table->foreignUlid('arrivee_confirmee_par_id')->nullable()->after('arrivee_confirmee_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ecarts_regularisations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('arrivee_confirmee_par_id');
            $table->dropColumn('arrivee_confirmee_at');
        });

        Schema::table('ecarts_repartitions', function (Blueprint $table) {
            $table->dropColumn(['est_excedent', 'traitement_propose', 'traitement_propose_commentaire']);
        });
    }
};
