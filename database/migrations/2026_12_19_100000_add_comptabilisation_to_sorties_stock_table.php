<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * État comptable d'un bon de sortie (ADR 0079, lot 4, STK-071) : une sortie remise vers un véhicule
 * n'entre dans la file des retenues du propriétaire qu'une fois comptabilisée. La comptabilisation
 * attend le compte de contrepartie (P-CPT, décision du comptable) : tant qu'elle n'existe pas, ces
 * colonnes restent vides et aucune retenue n'est portée sur une fiche. Colonnes nullables, aucune
 * donnée existante touchée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sorties_stock', function (Blueprint $table) {
            $table->timestamp('comptabilisee_at')->nullable()->after('montant');
            $table->text('comptabilisation_erreur')->nullable()->after('comptabilisee_at');
        });
    }

    public function down(): void
    {
        Schema::table('sorties_stock', function (Blueprint $table) {
            $table->dropColumn(['comptabilisee_at', 'comptabilisation_erreur']);
        });
    }
};
