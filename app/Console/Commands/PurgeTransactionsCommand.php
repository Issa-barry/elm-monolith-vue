<?php

namespace App\Console\Commands;

use App\Enums\StatutReservationStock;
use App\Models\CashbackSolde;
use App\Models\CashbackTransaction;
use App\Models\CommandeAchat;
use App\Models\CommandeAchatLigne;
use App\Models\CommandeVente;
use App\Models\CommandeVenteLigne;
use App\Models\CommandeVenteRetourLigne;
use App\Models\CommissionEnveloppe;
use App\Models\CommissionLogistique;
use App\Models\CommissionPayment;
use App\Models\EcartRepartition;
use App\Models\EcartSaisie;
use App\Models\MouvementStock;
use App\Models\Organization;
use App\Models\PieceComptable;
use App\Models\ReceptionAchatLigne;
use App\Models\SortieStock;
use App\Models\SortieStockLigne;
use App\Models\SortieStockRetour;
use App\Models\StockReservation;
use App\Models\ValorisationOuverture;
use App\Models\VarianteStock;
use App\Models\VarianteValorisation;
use App\Services\StockReservationService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Efface les ventes, achats, commissions (vente + logistique), bons de sortie de stock et leurs
 * données dérivées (cashback, stock, écritures comptables) — sans jamais toucher aux
 * comptes, sites, produits, véhicules, livreurs, propriétaires, clients, dépenses
 * ni à la paie/RH.
 *
 * Conçu pour formation.eau-la-maman.com (préprod) : cet environnement tourne
 * volontairement avec APP_ENV=production (iso prod, cf. .env.preprod.example),
 * donc app()->environment('production') NE PEUT PAS servir de garde-fou
 * automatique ici — il vaudrait "true" aussi bien sur formation que sur la
 * vraie prod. La seule protection est humaine : la confirmation affiche l'URL
 * et SENTRY_ENVIRONMENT pour que l'opérateur vérifie qu'il est sur la bonne
 * base avant de taper la phrase de confirmation.
 */
class PurgeTransactionsCommand extends Command
{
    protected $signature = 'transactions:purge
        {--organization= : ID ou slug d\'organisation ; toutes si omis}
        {--force : Ne pas demander de confirmation interactive}';

    protected $description = 'Efface ventes, achats, commissions, bons de sortie et données dérivées (cashback, stock, écritures comptables) — conserve comptes/sites/produits/véhicules/livreurs/propriétaires/clients/dépenses/RH';

    /**
     * Événements compta (compta_pieces.type_evenement) générés par les sources que cette
     * commande efface (ventes, commission logistique directe, cashback) — dépenses, fiches
     * propriétaire/livreur/site/consultant et paie ne sont jamais touchées par cette commande,
     * donc leurs événements n'apparaissent pas ici.
     */
    private const EVENEMENTS_COMPTA_A_EFFACER = [
        'vente_facturee',
        'vente_retour',
        'encaissement_vente_recu',
        'paiement_commission_logistique_direct',
        'versement_cashback',
    ];

    /** Sources (mouvements_stock.source_type) à effacer : uniquement vente/achat, jamais transfert. */
    private const SOURCES_STOCK_A_EFFACER = [
        CommandeVenteLigne::class,
        CommandeVenteRetourLigne::class,
        CommandeAchatLigne::class,
        ReceptionAchatLigne::class,
        // Bons de sortie de stock (ADR 0079) : remises et retours.
        SortieStockLigne::class,
        SortieStockRetour::class,
    ];

    public function handle(): int
    {
        $organizationId = null;
        if ($value = $this->option('organization')) {
            $organization = Organization::query()->where('id', $value)->orWhere('slug', $value)->first();
            if (! $organization) {
                $this->error("Organisation « {$value} » introuvable.");

                return self::FAILURE;
            }
            $organizationId = $organization->id;
        }

        $scoped = fn ($query) => $organizationId ? $query->where('organization_id', $organizationId) : $query;

        $counts = [
            'commandes_ventes' => $scoped(CommandeVente::query())->count(),
            'commandes_achats' => $scoped(CommandeAchat::query())->count(),
            'commissions_logistiques' => $scoped(CommissionLogistique::query())->count(),
            'commission_enveloppes' => $scoped(CommissionEnveloppe::query())->count(),
            'commission_payments' => $scoped(CommissionPayment::query())->count(),
            'cashback_transactions' => $scoped(CashbackTransaction::query())->count(),
            'sorties_stock' => $scoped(SortieStock::query())->count(),
            'mouvements_stock (vente/achat)' => $scoped(MouvementStock::whereIn('source_type', self::SOURCES_STOCK_A_EFFACER))->count(),
            'mouvements_stock (pertes au chargement des ventes)' => $scoped(self::mouvementsPertesVentes())->count(),
            'ecarts_saisies (ventes)' => $scoped(self::saisiesEcartsVentes())->count(),
            'compta_pieces (vente/commission/cashback)' => $scoped(PieceComptable::whereIn('type_evenement', self::EVENEMENTS_COMPTA_A_EFFACER))->count(),
        ];

        $this->table(['Table', 'Lignes concernées'], collect($counts)->map(fn ($n, $label) => [$label, $n])->values()->all());

        if (array_sum($counts) === 0) {
            $this->info('Rien à effacer.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->warn('IRRÉVERSIBLE. Ne touche pas aux comptes/sites/produits/véhicules/livreurs/propriétaires/clients/dépenses/RH.');
        $this->line('URL de cette instance : '.config('app.url'));
        $this->line('SENTRY_ENVIRONMENT   : '.(env('SENTRY_ENVIRONMENT') ?: '(non défini)'));
        $this->line('Base de données      : '.config('database.connections.'.config('database.default').'.database'));

        if (! $this->option('force')) {
            if ($this->ask('Vérifiez bien que c\'est la bonne instance ci-dessus. Tapez SUPPRIMER pour confirmer') !== 'SUPPRIMER') {
                $this->info('Annulé.');

                return self::SUCCESS;
            }
        }

        DB::transaction(function () use ($organizationId, $scoped) {
            // forceDelete() impératif : CommandeVente utilise SoftDeletes, un ->delete() se
            // contenterait de poser deleted_at sans jamais émettre de vrai DELETE SQL — ce qui
            // ne déclenche PAS les ON DELETE CASCADE ci-dessous (constaté en test : lignes,
            // factures, commissions restaient toutes en base après un ->delete() classique).
            // Cascade DB (ON DELETE CASCADE) : lignes, activités, factures_ventes,
            // encaissements_ventes. commission_enveloppes n'a PAS de contrainte FK vers
            // commandes_ventes (source polymorphe) : effacé explicitement ci-dessous.
            $scoped(CommandeVente::query())->forceDelete();

            // forceDelete() impératif : CommandeAchat utilise aussi SoftDeletes (même raison).
            // Cascade DB : commande_achat_lignes, receptions_achats, reception_achat_lignes.
            $scoped(CommandeAchat::query())->forceDelete();

            // Cascade DB : commission_logistique_parts, versements_commission_logistique,
            // commission_payment_items. Ne touche pas transferts_logistiques (parent, pas enfant).
            $scoped(CommissionLogistique::query())->delete();

            // Cascade DB : commission_enveloppe_parts, commission_enveloppe_lignes.
            $scoped(CommissionEnveloppe::query())->delete();

            // Headers non cascadés depuis ce qui précède (leurs lignes/items le sont, pas eux).
            $scoped(CommissionPayment::query())->delete();

            // Cascade DB : cashback_versements.
            $scoped(CashbackTransaction::query())->delete();

            // Solde client remis à zéro plutôt que supprimé (une ligne par client, unique
            // organization_id+client_id — on garde la ligne pour ne pas casser ce qui compte dessus).
            $scoped(CashbackSolde::query())->update([
                'cumul_achats' => 0,
                'cashback_en_attente' => 0,
                'total_cashback_gagne' => 0,
                'total_cashback_verse' => 0,
            ]);

            // Historique de mouvements de stock issus des ventes/achats uniquement — les
            // mouvements de transferts logistiques (source_type=TransfertLigne) ne sont pas
            // concernés, transferts_logistiques reste intact.
            $scoped(MouvementStock::whereIn('source_type', self::SOURCES_STOCK_A_EFFACER))->delete();

            // Bons de sortie de stock (ADR 0079) : réservations encore actives libérées (compteur
            // réservé du site), puis bons effacés ; lignes, retours et opérations des étapes
            // (sortie_stock_operations) suivent (ON DELETE CASCADE).
            // Les lignes des fiches de paiement qui les retiennent restent, comme celles des
            // commissions effacées ci-dessus.
            $scoped(StockReservation::query())
                ->where('source_type', SortieStockLigne::class)
                ->where('statut', StatutReservationStock::ACTIVE->value)
                ->get(['source_type', 'source_id', 'site_id', 'organization_id'])
                ->each(fn (StockReservation $r) => StockReservationService::liberer($r->source_type, $r->source_id, $r->site_id, $r->organization_id));
            $scoped(StockReservation::query())->where('source_type', SortieStockLigne::class)->delete();
            $scoped(SortieStock::query())->delete();

            // Pertes déclarées au chargement des ventes (ADR 0081, ECLOG-008), puis le journal des
            // écarts des ventes (requêtes groupées : le modèle interdit la suppression unitaire,
            // seule cette purge efface). Le journal et les pertes des transferts restent intacts.
            $scoped(self::mouvementsPertesVentes())->delete();
            $scoped(EcartRepartition::whereIn('ecart_saisie_id', $scoped(self::saisiesEcartsVentes())->select('id')))->delete();
            $scoped(self::saisiesEcartsVentes())->delete();

            // Quantités en stock remises à zéro — conséquence logique de l'effacement de
            // l'historique des ventes/achats qui les faisait bouger.
            $scoped(VarianteStock::query())->update(['qte_stock' => 0]);

            // Valorisation au CUMP (ADR 0079) : elle décrit les stocks remis à zéro ci-dessus,
            // elle est effacée avec eux. Une variante redevient non valorisée.
            $scoped(VarianteValorisation::query())->delete();
            $scoped(ValorisationOuverture::query())->delete();

            // Compteurs de numérotation des commandes (périodes YYYY-MM) — partagés entre
            // toutes les organisations, donc uniquement remis à zéro sur une purge globale
            // (sinon on décale la numérotation d'une organisation non purgée).
            if (! $organizationId) {
                DB::table('commande_sequences')->delete();
            }

            // Écritures comptables générales : uniquement celles des événements listés
            // ci-dessus (vente, commission logistique directe, cashback) — dépenses, fiches
            // propriétaire/livreur/site/consultant et paie restent intactes (compta_ecritures
            // cascade via piece_comptable_id).
            $scoped(PieceComptable::whereIn('type_evenement', self::EVENEMENTS_COMPTA_A_EFFACER))->delete();
        });

        $this->info('Ventes, achats, commissions, bons de sortie et données dérivées effacés.');

        return self::SUCCESS;
    }

    /** @return Builder<EcartSaisie> saisies du journal des écarts dont l'opération est une vente */
    private static function saisiesEcartsVentes(): Builder
    {
        return EcartSaisie::query()->where('operation_type', (new CommandeVente)->getMorphClass());
    }

    /** @return Builder<MouvementStock> sorties des pertes déclarées au chargement d'une vente et leurs annulations */
    private static function mouvementsPertesVentes(): Builder
    {
        return MouvementStock::query()
            ->where('source_type', EcartRepartition::class)
            ->whereIn('source_id', EcartRepartition::query()
                ->whereIn('ecart_saisie_id', self::saisiesEcartsVentes()->select('id'))
                ->select('id'));
    }
}
