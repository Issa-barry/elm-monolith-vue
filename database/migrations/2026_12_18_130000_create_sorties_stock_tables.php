<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bons de sortie de stock (ADR 0079, lot 3, STK-040 à STK-050) : demande, validation, remise,
 * annulation et retours. Tables nouvelles, aucune donnée existante touchée.
 *
 * Les colonnes « figées » (catégorie et propriétaire du véhicule, imputation, montant, catégorie et
 * destination de chaque ligne) ne sont renseignées qu'à la remise : elles décrivent la sortie telle
 * qu'elle a eu lieu, quels que soient les changements ultérieurs du véhicule ou du catalogue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sorties_stock', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('numero', 30);
            $table->foreignUlid('site_id')->constrained('sites');
            $table->string('destination', 20);
            $table->foreignUlid('vehicule_id')->nullable()->constrained('vehicules');
            $table->foreignUlid('site_beneficiaire_id')->nullable()->constrained('sites');
            $table->string('motif', 30);
            $table->string('motif_precision', 255)->nullable();
            $table->date('date_intervention');
            $table->date('date_remise')->nullable();
            $table->text('observations')->nullable();
            $table->string('statut', 20);

            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('contenu_modifie_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('contenu_modifie_at')->nullable();
            $table->foreignUlid('validee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validee_at')->nullable();
            $table->decimal('montant_estime_validation', 15, 2)->nullable();
            $table->json('regle_validation_snapshot')->nullable();
            $table->foreignUlid('remise_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('remise_at')->nullable();
            $table->foreignUlid('annulee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('annulee_at')->nullable();
            $table->text('motif_annulation')->nullable();

            // Figés à la remise (STK-046).
            $table->string('site_nom', 255)->nullable();
            $table->string('vehicule_immatriculation', 50)->nullable();
            $table->string('vehicule_categorie', 20)->nullable();
            $table->ulid('proprietaire_id')->nullable();
            $table->string('proprietaire_nom', 255)->nullable();
            $table->string('site_beneficiaire_nom', 255)->nullable();
            $table->string('imputation', 30)->nullable();
            $table->decimal('montant', 15, 2)->nullable();

            $table->timestamps();

            $table->unique(['organization_id', 'numero']);
            $table->index(['organization_id', 'statut']);
            $table->index(['organization_id', 'site_id']);
        });

        Schema::create('sortie_stock_lignes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('sortie_stock_id')->constrained('sorties_stock')->cascadeOnDelete();
            $table->foreignUlid('produit_variante_id')->constrained('produit_variantes');
            $table->unsignedInteger('quantite');
            $table->unsignedInteger('qte_retournee')->default(0);
            $table->string('numero_serie', 100)->nullable();
            $table->string('repere', 100)->nullable();

            // Figés à la remise (STK-046) : produit, catégorie et destination résolue, valeur.
            $table->string('libelle_snapshot', 255)->nullable();
            $table->string('reference_snapshot', 100)->nullable();
            $table->ulid('categorie_id')->nullable();
            $table->string('categorie_nom', 255)->nullable();
            $table->string('destination_resolue', 20)->nullable();
            $table->decimal('valeur_unitaire', 15, 4)->nullable();
            $table->decimal('montant', 15, 2)->nullable();
            $table->foreignUlid('mouvement_stock_id')->nullable()->constrained('mouvements_stock')->nullOnDelete();

            $table->timestamps();

            $table->unique(['sortie_stock_id', 'produit_variante_id']);
        });

        Schema::create('sortie_stock_retours', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('sortie_stock_id')->constrained('sorties_stock')->cascadeOnDelete();
            $table->foreignUlid('sortie_stock_ligne_id')->constrained('sortie_stock_lignes')->cascadeOnDelete();
            $table->unsignedInteger('quantite');
            $table->date('date');
            $table->text('motif');
            $table->decimal('valeur_unitaire', 15, 4)->nullable();
            $table->decimal('montant', 15, 2)->nullable();
            $table->foreignUlid('mouvement_stock_id')->nullable()->constrained('mouvements_stock')->nullOnDelete();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sortie_stock_retours');
        Schema::dropIfExists('sortie_stock_lignes');
        Schema::dropIfExists('sorties_stock');
    }
};
