<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Valeur des mouvements de stock (ADR 0079, STK-022). Toutes les colonnes sont nullables et
 * restent vides pour l'historique et pour toute variante dont la valorisation n'est pas ouverte :
 * aucune valeur n'est reconstituée.
 *
 * - `nature_valorisation` : achat, retour, annulation, transfert ou standard ;
 * - `valeur_unitaire` / `valeur_totale` : valeur du mouvement (quantité × valeur unitaire) ;
 * - `valorisation_quantite` / `valorisation_valeur` : effet du mouvement sur la quantité et la
 *   valeur valorisées de l'organisation (nul pour un départ de transfert, perte à la réception
 *   d'un transfert incomplet…). La commande de rapprochement (STK-027) les additionne.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mouvements_stock', function (Blueprint $table) {
            $table->string('nature_valorisation', 20)->nullable()->after('notes');
            $table->decimal('valeur_unitaire', 20, 4)->nullable()->after('nature_valorisation');
            $table->decimal('valeur_totale', 20, 2)->nullable()->after('valeur_unitaire');
            $table->integer('valorisation_quantite')->nullable()->after('valeur_totale');
            $table->decimal('valorisation_valeur', 20, 2)->nullable()->after('valorisation_quantite');
        });
    }

    public function down(): void
    {
        Schema::table('mouvements_stock', function (Blueprint $table) {
            $table->dropColumn([
                'nature_valorisation',
                'valeur_unitaire',
                'valeur_totale',
                'valorisation_quantite',
                'valorisation_valeur',
            ]);
        });
    }
};
