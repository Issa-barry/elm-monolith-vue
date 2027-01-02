<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transferts de stock entre sites (ADR 0079, lot 5, STK-030 à STK-036) : demande, validation
 * (réservation au site source), expédition (sortie, mise en transit), réception (entrée au site
 * destinataire, une seule, qui clôt), clôture d'un transfert non reçu, annulation avant expédition.
 * Tables nouvelles, aucune donnée existante touchée. Aucun véhicule, aucune équipe, aucune commission :
 * ce n'est pas un transfert logistique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transferts_stock', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('numero', 30);
            $table->foreignUlid('site_source_id')->constrained('sites');
            $table->foreignUlid('site_destination_id')->constrained('sites');
            $table->string('statut', 20);
            $table->text('observations')->nullable();

            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('contenu_modifie_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('contenu_modifie_at')->nullable();
            $table->foreignUlid('validee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validee_at')->nullable();
            $table->foreignUlid('expediee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expediee_at')->nullable();
            $table->date('date_expedition')->nullable();
            $table->text('motif_reliquat')->nullable();
            $table->foreignUlid('recue_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recue_at')->nullable();
            $table->date('date_reception')->nullable();
            $table->foreignUlid('cloturee_non_recue_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cloturee_non_recue_at')->nullable();
            $table->text('motif_non_recu')->nullable();
            $table->foreignUlid('annulee_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('annulee_at')->nullable();
            $table->text('motif_annulation')->nullable();

            $table->timestamps();

            $table->unique(['organization_id', 'numero']);
            $table->index(['organization_id', 'statut']);
        });

        Schema::create('transfert_stock_lignes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('transfert_stock_id')->constrained('transferts_stock')->cascadeOnDelete();
            $table->foreignUlid('produit_variante_id')->constrained('produit_variantes');
            $table->string('libelle_snapshot', 255)->nullable();
            $table->unsignedInteger('qte_demandee');
            $table->unsignedInteger('qte_validee')->nullable();
            $table->unsignedInteger('qte_expediee')->nullable();
            $table->unsignedInteger('qte_recue')->nullable();
            $table->text('motif_ecart')->nullable();
            // Valeur unitaire du départ (CUMP du moment) : nulle si la variante n'est pas valorisée.
            $table->decimal('valeur_unitaire', 15, 4)->nullable();
            $table->foreignUlid('mouvement_sortie_id')->nullable()->constrained('mouvements_stock')->nullOnDelete();
            $table->foreignUlid('mouvement_entree_id')->nullable()->constrained('mouvements_stock')->nullOnDelete();
            $table->timestamps();

            $table->index(['transfert_stock_id']);
            $table->index(['organization_id', 'produit_variante_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transfert_stock_lignes');
        Schema::dropIfExists('transferts_stock');
    }
};
