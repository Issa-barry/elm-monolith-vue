<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Date de la toute première réception d'un transfert (ADR 0077). Écrite à la première réception,
 * jamais effacée par une invalidation : elle interdit définitivement le changement de destination
 * d'un transfert déjà réceptionné une fois. Colonne nullable, aucune donnée existante modifiée ici
 * (la reprise est faite par la migration suivante).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transferts_logistiques', function (Blueprint $table) {
            $table->timestamp('premiere_reception_at')->nullable()->after('date_arrivee_reelle');
        });
    }

    public function down(): void
    {
        Schema::table('transferts_logistiques', function (Blueprint $table) {
            $table->dropColumn('premiere_reception_at');
        });
    }
};
