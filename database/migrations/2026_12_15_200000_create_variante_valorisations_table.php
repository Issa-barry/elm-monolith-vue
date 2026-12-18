<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Valorisation au CUMP d'une variante, à l'échelle de l'organisation (ADR 0079, STK-020 à STK-027).
 * Une ligne n'existe que pour une variante « ouverte » (ouverture déclarée ou première réception
 * d'achat sur un stock nul ou négatif) : aucune ligne n'est créée pour les variantes existantes.
 *
 * - `quantite` : quantité valorisée = somme des stocks des sites + quantité en transit ;
 * - `valeur` : valeur de cette quantité (GNF, 2 décimales) ;
 * - `cump` : coût unitaire moyen pondéré (4 décimales), arrondi seulement à l'affichage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('variante_valorisations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('produit_variante_id')->constrained('produit_variantes')->restrictOnDelete();
            $table->integer('quantite');
            $table->decimal('valeur', 20, 2);
            $table->decimal('cump', 20, 4);
            $table->timestamp('ouverte_le');
            $table->timestamps();

            $table->unique(['organization_id', 'produit_variante_id'], 'variante_valorisations_org_variante_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variante_valorisations');
    }
};
