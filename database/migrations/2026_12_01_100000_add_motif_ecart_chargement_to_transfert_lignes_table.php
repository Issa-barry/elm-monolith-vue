<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Motif de l'écart de chargement d'un transfert (chargé ≠ demandé, ADR 0074). `ecart_motif` reste
 * celui de la réception. Les lignes existantes restent à null : aucun motif n'est exigé après coup.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfert_lignes', function (Blueprint $table) {
            $table->string('motif_ecart_chargement', 500)->nullable()->after('quantite_chargee');
        });
    }

    public function down(): void
    {
        Schema::table('transfert_lignes', function (Blueprint $table) {
            $table->dropColumn('motif_ecart_chargement');
        });
    }
};
