<?php

namespace App\Services\Stock;

use App\Models\EcartRegularisation;
use App\Models\EcartRepartition;
use App\Models\MouvementStock;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Models\TransfertLogistique;
use App\Models\TransfertRetourLigne;
use App\Models\VarianteValorisation;
use App\Services\MouvementStockService;
use App\Support\Stock\Ecarts\DecisionRegularisation;
use App\Support\Stock\Valorisation\ContexteValorisation;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Effet de l'annulation d'une régularisation sur le stock et sa valeur (ADR 0084, TRL-035) : présenté
 * avant confirmation, puis recalculé sous verrou par RegularisationEcartsService::compenser(), qui
 * refuse une valeur devenue négative ou incohérente avec la quantité. Lecture seule : les
 * contre-mouvements restent écrits par MouvementStockService, avec le même calcul
 * (ValorisationStockService::effetAnnulation()).
 */
final class EffetCompensationService
{
    public const MESSAGE_VALEUR_INCOHERENTE = 'Annulation impossible : le stock restant aurait une valeur négative ou incohérente avec sa quantité, car le coût moyen a changé depuis cette décision. Rien n\'a été modifié.';

    /** Écart d'arrondi toléré, en GNF. */
    private const TOLERANCE = 1;

    /**
     * @return array{
     *     mouvements: list<array{cote: 'source'|'destination', site: ?string, sens: 'entree'|'sortie', quantite: int}>,
     *     valorisation: ?array{quantite_avant: int, quantite_apres: int, valeur_avant: float, valeur_apres: float, cout_moyen_avant: float, cout_moyen_apres: float},
     *     refus: ?string,
     * } `valorisation` est null quand la variante n'est pas valorisée ou quand rien ne bouge
     */
    public static function apercu(TransfertLogistique $transfert, EcartRegularisation $decision, EcartRepartition $part): array
    {
        $effet = self::calculer($transfert, $decision, $part, verrou: false);

        foreach ($effet['mouvements'] as $mouvement) {
            if ($mouvement['sens'] !== 'sortie') {
                continue;
            }

            $siteId = $mouvement['cote'] === 'source' ? $transfert->site_source_id : $transfert->site_destination_id;
            $disponible = MouvementStockService::quantiteDisponible($part->saisie->produit_variante_id, $siteId);
            if ($disponible < $mouvement['quantite']) {
                $effet['refus'] = "Annulation impossible : {$mouvement['quantite']} à retirer de {$mouvement['site']}, {$disponible} disponible(s). Corrigez d'abord le stock du site par un ajustement d'inventaire.";
            }
        }

        return $effet;
    }

    /**
     * À appeler dans la transaction de l'annulation, après le verrou des stocks concernés et avant les
     * contre-mouvements.
     *
     * @throws ValidationException si la valeur devenait négative ou incohérente
     */
    public static function verifierSousVerrou(TransfertLogistique $transfert, EcartRegularisation $decision, EcartRepartition $part): array
    {
        $effet = self::calculer($transfert, $decision, $part, verrou: true);

        if ($effet['refus'] !== null) {
            throw ValidationException::withMessages(['regularisation' => $effet['refus']]);
        }

        return $effet;
    }

    private static function calculer(TransfertLogistique $transfert, EcartRegularisation $decision, EcartRepartition $part, bool $verrou): array
    {
        $mouvements = [];
        foreach ($decision->decision->mouvements() as $cote => $sens) {
            $mouvements[] = [
                'cote' => $cote,
                'site' => $cote === 'source' ? $transfert->siteSource?->nom : $transfert->siteDestination?->nom,
                'sens' => $sens === 'entree' ? 'sortie' : 'entree',
                'quantite' => $decision->quantite,
            ];
        }

        $valorisation = $mouvements === [] ? null : self::valorisation($part->saisie->produit_variante_id, $verrou);
        if ($valorisation === null) {
            return ['mouvements' => $mouvements, 'valorisation' => null, 'refus' => null];
        }

        $quantiteAvant = $quantite = $valorisation->quantite;
        $valeurAvant = $valeur = BigDecimal::of((string) $valorisation->valeur);
        $cumpAvant = $cump = BigDecimal::of((string) $valorisation->cump);

        foreach (self::contextes($transfert, $decision) as [$contexte, $delta]) {
            [$variation, $ecart] = ValorisationStockService::effetAnnulation($contexte, $delta, $cump);
            $quantite += $variation;
            $valeur = $valeur->plus($ecart);
            if ($quantite > 0) {
                $cump = $valeur->dividedBy($quantite, 4, RoundingMode::HalfUp);
            }
        }

        $change = $quantite !== $quantiteAvant || ! $valeur->isEqualTo($valeurAvant);

        return [
            'mouvements' => $mouvements,
            'valorisation' => [
                'quantite_avant' => $quantiteAvant,
                'quantite_apres' => $quantite,
                'valeur_avant' => $valeurAvant->toFloat(),
                'valeur_apres' => $valeur->toScale(2, RoundingMode::HalfUp)->toFloat(),
                'cout_moyen_avant' => $cumpAvant->toFloat(),
                'cout_moyen_apres' => $cump->toFloat(),
            ],
            'refus' => $change && self::incoherente($quantite, $valeur, $valeurAvant) ? self::MESSAGE_VALEUR_INCOHERENTE : null,
        ];
    }

    /** Une quantité ou une valeur négative, un reste de valeur sans stock, ou un stock valorisé devenu sans valeur. */
    private static function incoherente(int $quantite, BigDecimal $valeur, BigDecimal $valeurAvant): bool
    {
        if ($quantite < 0 || $valeur->isLessThan(-self::TOLERANCE)) {
            return true;
        }

        return $quantite === 0
            ? $valeur->isGreaterThan(self::TOLERANCE)
            : $valeur->isLessThanOrEqualTo(0) && $valeurAvant->isGreaterThan(0);
    }

    /** Même ordre de verrous que ValorisationStockService::valoriser() : produit, puis valorisation. */
    private static function valorisation(string $varianteId, bool $verrou): ?VarianteValorisation
    {
        if ($verrou) {
            Produit::whereKey(ProduitVariante::whereKey($varianteId)->value('produit_id'))->lockForUpdate()->value('id');
        }

        return VarianteValorisation::where('produit_variante_id', $varianteId)
            ->when($verrou, fn ($q) => $q->lockForUpdate())
            ->first();
    }

    /**
     * Contexte de chaque contre-mouvement et variation du stock du site, tels que les écrira
     * l'annulation.
     *
     * @return Collection<int, array{ContexteValorisation, int}>
     */
    private static function contextes(TransfertLogistique $transfert, EcartRegularisation $decision): Collection
    {
        if ($decision->decision === DecisionRegularisation::RETOUR_SITE_SOURCE) {
            return collect([[self::contexteRetour($transfert, $decision) ?? ContexteValorisation::standard(), -$decision->quantite]]);
        }

        return MouvementStock::where('source_type', EcartRegularisation::class)
            ->where('source_id', $decision->id)
            ->whereNull('annule_par_id')
            ->get()
            ->map(fn (MouvementStock $m) => [
                ContexteValorisation::annulation($m),
                $m->type === 'entree' ? -$m->quantite : $m->quantite,
            ]);
    }

    /**
     * Retour au site source : sortie à la valeur unitaire de l'entrée du retour, pas au CUMP du
     * moment, pour retirer exactement la valeur que le retour a ajoutée (ADR 0079).
     */
    public static function contexteRetour(TransfertLogistique $transfert, EcartRegularisation $decision): ?ContexteValorisation
    {
        $entree = MouvementStock::where('source_type', TransfertRetourLigne::class)
            ->where('source_id', $decision->source_id)
            ->where('site_id', $transfert->site_source_id)
            ->where('type', 'entree')
            ->whereNull('annule_par_id')
            ->first();

        return $entree ? ContexteValorisation::annulationPartielle($entree) : null;
    }
}
