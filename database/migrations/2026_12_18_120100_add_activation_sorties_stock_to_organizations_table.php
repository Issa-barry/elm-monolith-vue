<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Activation du circuit des sorties de stock par organisation (ADR 0079, STK-003) : tant qu'elle est
 * vide, les ajustements gardent tous leurs motifs. Aucune organisation n'est activée ici.
 * L'auteur n'a pas de clé étrangère, pour ne pas reconstruire la table sous SQLite : il est aussi
 * enregistré au journal d'audit de l'activation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->timestamp('sorties_stock_activees_le')->nullable();
            $table->ulid('sorties_stock_activees_par')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['sorties_stock_activees_le', 'sorties_stock_activees_par']);
        });
    }
};
