<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Réglage « Sorties autorisées » des catégories (ADR 0079, STK-001). Vide pour toutes les catégories
 * existantes : elles héritent de leur parent, et une racine sans réglage n'autorise aucune sortie
 * (STK-002). Aucun produit ne change donc de comportement tant que l'organisation ne règle rien.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->string('sorties_autorisees', 20)->nullable()->after('capacite_vehicule_obligatoire');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('sorties_autorisees');
        });
    }
};
