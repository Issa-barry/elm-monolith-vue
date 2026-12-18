<?php

namespace App\Console\Commands;

use App\Models\ProduitVariante;
use App\Services\Stock\RapprochementValorisationService;
use Illuminate\Console\Command;

/**
 * Rapprochement de la valorisation au CUMP (ADR 0079, STK-027). Lecture seule : liste les écarts
 * entre quantité valorisée, stocks des sites, transit et journal des mouvements valorisés, sans
 * jamais rien corriger. Code de sortie 1 s'il existe au moins un écart.
 */
class StockRapprocherValorisationCommand extends Command
{
    protected $signature = 'stock:rapprocher-valorisation {--organization= : ID d\'organisation ; toutes si omis}';

    protected $description = 'Contrôle la cohérence de la valorisation du stock au coût moyen (lecture seule).';

    public function handle(RapprochementValorisationService $service): int
    {
        $lignes = $service->rapprocher($this->option('organization') ?: null);

        if ($lignes->isEmpty()) {
            $this->info('Aucune variante valorisée.');

            return self::SUCCESS;
        }

        $libelles = ProduitVariante::with('produit:id,nom')
            ->whereIn('id', $lignes->pluck('produit_variante_id'))
            ->get()
            ->mapWithKeys(fn (ProduitVariante $v) => [$v->id => trim(($v->produit?->nom ?? '').' '.($v->libelle ?? ''))]);

        $this->table(
            ['Variante', 'Qté valorisée', 'Sites + transit', 'dont transit', 'Qté journal', 'Valeur', 'Valeur journal', 'Écarts'],
            $lignes->map(fn (array $l) => [
                $libelles->get($l['produit_variante_id'], $l['produit_variante_id']),
                $l['quantite_valorisee'],
                $l['quantite_physique'],
                $l['quantite_transit'],
                $l['quantite_journal'],
                number_format($l['valeur'], 2, ',', ' '),
                number_format($l['valeur_journal'], 2, ',', ' '),
                $l['ecarts'] === [] ? 'aucun' : implode(' ; ', $l['ecarts']),
            ]),
        );

        $enEcart = $lignes->filter(fn (array $l) => $l['ecarts'] !== [])->count();
        if ($enEcart > 0) {
            $this->error("{$enEcart} variante(s) en écart. Rien n'a été corrigé.");

            return self::FAILURE;
        }

        $this->info("{$lignes->count()} variante(s) valorisée(s), aucun écart.");

        return self::SUCCESS;
    }
}
