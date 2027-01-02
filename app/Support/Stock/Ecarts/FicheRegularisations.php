<?php

namespace App\Support\Stock\Ecarts;

use App\Models\EcartRegularisation;
use App\Models\EcartRepartition;
use App\Models\ProduitVariante;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Models\Vehicule;
use App\Services\Stock\EffetCompensationService;
use App\Services\Stock\RegularisationEcartsService;

/**
 * Section « Écarts à régulariser » de la fiche du transfert (ADR 0081, REGUL-001) : parts à
 * régulariser des réceptions actives, décisions déjà prises (compensations comprises) et actions
 * permises à l'utilisateur. Une part en attente reste visible après la clôture (REGUL-007).
 * Lecture seule : le serveur revérifie tout à la décision.
 */
final class FicheRegularisations
{
    /**
     * @return array{
     *     parts: list<array<string, mixed>>,
     *     raison_decision_impossible: ?string,
     *     raison_invalidation_impossible: ?string,
     * }
     */
    public static function pour(TransfertLogistique $transfert, User $user): array
    {
        $parts = RegularisationEcartsService::partsDuTransfert($transfert)
            ->with([
                'saisie.auteur.personne',
                'regularisations' => fn ($q) => $q->orderBy('decide_at')->orderBy('created_at'),
                'regularisations.auteur.personne',
            ])
            ->get()
            ->sortBy(fn (EcartRepartition $p) => [$p->saisie->constate_at?->timestamp, $p->rang])
            ->values();

        $produits = ProduitVariante::with('produit:id,nom')
            ->whereIn('id', $parts->pluck('saisie.produit_variante_id')->unique())
            ->get()
            ->mapWithKeys(fn (ProduitVariante $v) => [$v->id => $v->produit?->nom]);

        $vehicules = Vehicule::whereIn('id', $parts->pluck('saisie.vehicule_id')->filter()->unique())
            ->pluck('nom_vehicule', 'id');

        $raisonDecision = RegularisationEcartsService::raisonDecisionImpossible($transfert);

        $decisionsPermises = $raisonDecision === null
            ? array_values(array_filter(
                DecisionRegularisation::deFiche(),
                fn (DecisionRegularisation $d) => $user->can('deciderRegularisation', [$transfert, $d]),
            ))
            : [];

        return [
            'parts' => $parts->map(fn (EcartRepartition $part) => self::part($part, $transfert, $user, $produits, $vehicules, $decisionsPermises))->all(),
            'raison_decision_impossible' => $raisonDecision,
            'raison_invalidation_impossible' => RegularisationEcartsService::raisonInvalidationImpossible($transfert),
            'traitements_surplus' => TraitementSurplus::options(),
        ];
    }

    /** @param  list<DecisionRegularisation>  $decisionsPermises */
    private static function part(EcartRepartition $part, TransfertLogistique $transfert, User $user, $produits, $vehicules, array $decisionsPermises): array
    {
        $enAttente = $part->quantiteEnAttente();
        $saisie = $part->saisie;

        return [
            'id' => $part->id,
            'produit' => $produits->get($saisie->produit_variante_id) ?? 'Produit',
            'motif' => $part->motif->value,
            'motif_label' => $part->motif->label(),
            'quantite' => $part->quantite,
            'quantite_en_attente' => $enAttente,
            'commentaire' => $part->commentaire,
            // Surplus de réception : traitement proposé par le réceptionnaire, exécuté à l'accord.
            'est_excedent' => $part->est_excedent,
            'traitement_propose' => $part->traitement_propose?->value,
            'traitement_propose_label' => $part->traitement_propose?->label(),
            'traitement_propose_commentaire' => $part->traitement_propose_commentaire,
            'statut' => $part->regularisation_statut,
            'statut_label' => $part->statutRegularisationLabel(),
            'constate_par' => self::nom($saisie->auteur),
            'constate_at' => $saisie->constate_at?->format('d/m/Y H:i'),
            'vehicule' => $saisie->vehicule_id ? $vehicules->get($saisie->vehicule_id) : null,
            // Équipe du constat : identifiant conservé pour la traçabilité, sans nom affichable.
            'equipe_livraison_id' => $saisie->equipe_livraison_id,
            'decisions_possibles' => $enAttente > 0
                ? array_values(array_map(
                    fn (DecisionRegularisation $d) => [
                        'value' => $d->value,
                        'label' => $d->label(),
                        'commentaire_obligatoire' => $d->commentaireObligatoire(),
                    ],
                    array_filter($decisionsPermises, fn (DecisionRegularisation $d) => $d->applicableA($part->motif, $part->est_excedent)),
                ))
                : [],
            'decisions' => $part->regularisations
                ->map(fn (EcartRegularisation $r) => self::decision($r, $part, $transfert, $user, $vehicules))
                ->values()
                ->all(),
        ];
    }

    /**
     * Ce que l'annulation de la décision produira, affiché avant confirmation (ADR 0084, TRL-035,
     * TRL-037) : mouvements, effet sur la valeur, statut du transfert et véhicule de nouveau bloqué.
     *
     * @return array<string, mixed>
     */
    private static function apercu(EcartRegularisation $r, EcartRepartition $part, TransfertLogistique $transfert, $vehicules): array
    {
        $effet = EffetCompensationService::apercu($transfert, $r, $part);

        return [
            'mouvements' => $effet['mouvements'],
            'valorisation' => $effet['valorisation'],
            'refus' => $effet['refus'],
            'rouvre_transfert' => $transfert->isCloture(),
            'vehicule_bloque' => $part->est_excedent && $part->saisie->vehicule_id
                ? $vehicules->get($part->saisie->vehicule_id)
                : null,
        ];
    }

    private static function decision(EcartRegularisation $r, EcartRepartition $part, TransfertLogistique $transfert, User $user, $vehicules): array
    {
        $peutCompenser = $r->decision !== DecisionRegularisation::COMPENSATION
            && ! $r->estCompensee()
            && $user->can('compenserRegularisation', [$transfert, $r]);
        $compensation = $r->compensee_par_id !== null
            ? $part->regularisations->firstWhere('id', $r->compensee_par_id)
            : null;

        return [
            'id' => $r->id,
            'decision' => $r->decision->value,
            'decision_label' => $r->decision->label(),
            'quantite' => $r->quantite,
            'commentaire' => $r->commentaire,
            'auteur' => self::nom($r->auteur),
            'decide_at' => $r->decide_at?->format('d/m/Y H:i'),
            'compensee' => $r->estCompensee(),
            'compensee_at' => $r->compensee_at?->format('d/m/Y H:i'),
            'compensation_motif' => $compensation?->commentaire,
            'compensation_auteur' => $compensation ? self::nom($compensation->auteur) : null,
            'peut_compenser' => $peutCompenser,
            'apercu_compensation' => $peutCompenser ? self::apercu($r, $part, $transfert, $vehicules) : null,
            'arrivee_confirmee_at' => $r->arrivee_confirmee_at?->format('d/m/Y H:i'),
            'peut_confirmer_arrivee' => $r->decision === DecisionRegularisation::RETOUR_SURPLUS
                && ! $r->estCompensee()
                && $r->arrivee_confirmee_at === null
                && $user->can('confirmerArriveeSurplus', $transfert),
        ];
    }

    private static function nom(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $nom = trim($user->prenom.' '.$user->nom);

        return $nom !== '' ? $nom : null;
    }
}
