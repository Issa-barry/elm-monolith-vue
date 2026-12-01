<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rang d'un mouvement parmi ceux d'une même source, d'un même site et d'un même type. L'unicité
 * (source_type, source_id, site_id, type) empêchait de rejouer une opération annulée : une
 * réception de transfert invalidée puis ressaisie n'entrait jamais en stock (TRF-141126-009,
 * TRF-151126-003). Tous les mouvements existants gardent le rang 0, l'unicité reste vraie pour
 * eux ; seul un mouvement qui succède à des mouvements annulés de même clé prend un rang supérieur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mouvements_stock', function (Blueprint $table) {
            $table->unsignedSmallInteger('occurrence')->default(0)->after('source_id');
        });

        Schema::table('mouvements_stock', function (Blueprint $table) {
            $table->unique(['source_type', 'source_id', 'site_id', 'type', 'occurrence'], 'mouvements_source_occurrence_unique');
            $table->dropUnique('mouvements_source_unique');
        });
    }

    public function down(): void
    {
        Schema::table('mouvements_stock', function (Blueprint $table) {
            $table->unique(['source_type', 'source_id', 'site_id', 'type'], 'mouvements_source_unique');
            $table->dropUnique('mouvements_source_occurrence_unique');
        });

        Schema::table('mouvements_stock', function (Blueprint $table) {
            $table->dropColumn('occurrence');
        });
    }
};
