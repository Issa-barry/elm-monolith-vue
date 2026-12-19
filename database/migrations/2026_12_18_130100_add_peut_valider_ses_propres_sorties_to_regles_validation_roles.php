<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * « Peut valider ses propres sorties » (ADR 0079, STK-044) : réglage propre au domaine
 * `sorties_stock`, distinct de `peut_valider_ses_propres_bons` (bons de commande d'achat). Faux par
 * défaut pour toutes les règles, existantes comprises : P-DEF exclut l'auto-validation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('regles_validation_roles', function (Blueprint $table) {
            $table->boolean('peut_valider_ses_propres_sorties')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('regles_validation_roles', function (Blueprint $table) {
            $table->dropColumn('peut_valider_ses_propres_sorties');
        });
    }
};
