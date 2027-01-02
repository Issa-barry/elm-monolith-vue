<?php

namespace App\Services\Stock;

use App\Enums\AuditEvent;
use App\Enums\DestinationSortie;
use App\Enums\MotifSortieStock;
use App\Enums\StatutSortieStock;
use App\Models\ProduitVariante;
use App\Models\RegleValidationRole;
use App\Models\Site;
use App\Models\SortieStock;
use App\Models\SortieStockLigne;
use App\Models\SortieStockOperation;
use App\Models\SortieStockRetour;
use App\Models\User;
use App\Models\VarianteStock;
use App\Models\VarianteValorisation;
use App\Models\Vehicule;
use App\Services\AuditLogService;
use App\Services\MouvementStockService;
use App\Services\ReferenceNumeroService;
use App\Services\SiteScopeService;
use App\Services\StockReservationService;
use App\Services\Validation\ValidationParPlafondService;
use App\Support\Stock\Catalogue\ResolutionDestinationSortie;
use App\Support\Stock\Sorties\ContenuSortieStock;
use App\Support\Stock\Sorties\OperationSortieStock;
use App\Support\Stock\Valorisation\ContexteValorisation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Circuit des bons de sortie de stock (ADR 0079, lot 3, STK-040 à STK-050) :
 * demande → validation (réservation) → remise (sortie physique, valeur figée) ; annulation avant la
 * remise ; retours après la remise.
 *
 * Seul point d'écriture des sorties. Chaque étape relit la sortie sous verrou, puis, ligne par
 * ligne, le stock du site, le produit et la chaîne de catégories (STK-013) et la valorisation : même
 * ordre que tout mouvement de stock (site → produit → valorisation, STK-026).
 *
 * Validation (P-DEF, 18/12/2026) : permission `sorties-stock.valider` ET règle de rôle du domaine
 * `sorties_stock` couvrant le site et le montant ; le demandeur et le dernier modificateur ne
 * valident pas, sauf réglage « Peut valider ses propres sorties ». Aucun passe-droit de rôle.
 */
final class SortieStockService
{
    public function __construct(
        private readonly ReferenceNumeroService $references,
        private readonly ValidationParPlafondService $plafonds,
        private readonly SiteScopeService $perimetre,
        private readonly AuditLogService $audit,
    ) {}

    /** Règles de saisie communes à la demande et à sa modification. */
    public static function reglesSaisie(): array
    {
        return [
            'site_id' => ['required', 'string'],
            'destination' => ['required', Rule::in([DestinationSortie::VEHICULE->value, DestinationSortie::INTERNE->value])],
            'vehicule_id' => ['nullable', 'required_if:destination,vehicule', 'string'],
            'site_beneficiaire_id' => ['nullable', 'required_if:destination,interne', 'string'],
            'motif' => ['required', Rule::in(MotifSortieStock::values())],
            'motif_precision' => ['nullable', 'required_if:motif,autre', 'string', 'max:255'],
            'date_intervention' => ['required', 'date', 'before_or_equal:today'],
            'observations' => ['nullable', 'string', 'max:2000'],
            'lignes' => ['required', 'array', 'min:1'],
            'lignes.*.variante_id' => ['required', 'string', 'distinct'],
            'lignes.*.quantite' => ['required', 'integer', 'min:1'],
            'lignes.*.numero_serie' => ['nullable', 'string', 'max:100'],
            'lignes.*.repere' => ['nullable', 'string', 'max:100'],
        ];
    }

    public static function messagesSaisie(): array
    {
        return [
            'site_id.required' => 'Le site de sortie est obligatoire.',
            'destination.required' => 'La destination est obligatoire.',
            'destination.in' => 'La destination doit être un véhicule ou un usage interne.',
            'vehicule_id.required_if' => 'Le véhicule est obligatoire pour une sortie vers un véhicule.',
            'site_beneficiaire_id.required_if' => 'Le site utilisateur est obligatoire pour un usage interne.',
            'motif.required' => 'Le motif est obligatoire.',
            'motif.in' => 'Le motif est invalide.',
            'motif_precision.required_if' => 'Précisez le motif « Autre ».',
            'date_intervention.required' => 'La date d’intervention est obligatoire.',
            'date_intervention.before_or_equal' => 'La date d’intervention ne peut pas être dans le futur.',
            'lignes.required' => 'Au moins une ligne est requise.',
            'lignes.min' => 'Au moins une ligne est requise.',
            'lignes.*.variante_id.required' => 'Le produit est obligatoire.',
            'lignes.*.variante_id.distinct' => 'Ce produit figure déjà sur une autre ligne.',
            'lignes.*.quantite.required' => 'La quantité est obligatoire.',
            'lignes.*.quantite.min' => 'La quantité doit être supérieure à 0.',
        ];
    }

    // ── Demande ───────────────────────────────────────────────────────────────

    /**
     * Avec une opération (ADR 0069) : le bon déjà créé par la même clé est rendu tel quel
     * (`wasRecentlyCreated` faux), avant tout contrôle qui dépend de l'état actuel (stock, circuit),
     * sinon le rejeu d'une demande réussie serait signalé en erreur. Deux envois simultanés : l'index
     * unique `sorties_stock_operation_unique` refuse le second, qui rend alors le bon du premier.
     */
    public function creer(User $user, array $data, ?OperationSortieStock $operation = null): SortieStock
    {
        if ($operation !== null && ($existante = $this->sortieDeLOperation($user->organization_id, $operation)) !== null) {
            return $existante;
        }
        $this->exigerCircuitActif($user->organization_id);

        try {
            return $this->creerSortie($user, $data, $operation);
        } catch (UniqueConstraintViolationException $e) {
            return ($operation !== null ? $this->sortieDeLOperation($user->organization_id, $operation) : null) ?? throw $e;
        }
    }

    /** @throws ValidationException clé déjà utilisée pour une autre saisie */
    private function sortieDeLOperation(string $organizationId, OperationSortieStock $operation): ?SortieStock
    {
        $sortie = SortieStock::where('organization_id', $organizationId)->where('operation_id', $operation->cle)->first();
        if ($sortie !== null) {
            $operation->exigerMemeSaisie($sortie->operation_empreinte);
        }

        return $sortie;
    }

    private function creerSortie(User $user, array $data, ?OperationSortieStock $operation): SortieStock
    {
        return DB::transaction(function () use ($user, $data, $operation) {
            $entete = $this->entete($user, $data);
            $variantes = $this->controlerLignesSaisies($user->organization_id, $entete['destination'], $data['lignes']);
            $this->controlerDisponible($user->organization_id, $entete['site_id'], $data['lignes']);

            [$numero] = $this->references->generer($user->organization_id, SortieStock::PREFIXE_NUMERO);

            $sortie = SortieStock::create($entete + [
                'organization_id' => $user->organization_id,
                'numero' => $numero,
                'statut' => StatutSortieStock::DEMANDEE,
                'created_by' => $user->id,
                'operation_id' => $operation?->cle,
                'operation_empreinte' => $operation?->empreinte,
            ]);
            $this->creerLignes($sortie, $data['lignes'], $variantes);

            $this->journaliser($sortie, AuditEvent::CREATED, $user, 'demande', ['contenu' => ContenuSortieStock::resume($sortie)]);

            return $sortie;
        });
    }

    /** Une demande se modifie tant qu'elle n'est pas validée (STK-047). */
    public function modifier(SortieStock $sortie, User $user, array $data): SortieStock
    {
        return DB::transaction(function () use ($sortie, $user, $data) {
            $sortie = $this->verrouiller($sortie, $user);
            if (! $sortie->estDemandee()) {
                throw ValidationException::withMessages(['sortie' => 'Seule une demande non validée peut être modifiée.']);
            }

            $entete = $this->entete($user, $data);
            $variantes = $this->controlerLignesSaisies($user->organization_id, $entete['destination'], $data['lignes']);
            $this->controlerDisponible($user->organization_id, $entete['site_id'], $data['lignes']);
            $contenuAvant = ContenuSortieStock::resume($sortie);

            $sortie->update($entete + ['contenu_modifie_par' => $user->id, 'contenu_modifie_at' => now()]);
            $sortie->lignes()->delete();
            $this->creerLignes($sortie, $data['lignes'], $variantes);

            [$avant, $apres] = ContenuSortieStock::differences($contenuAvant, ContenuSortieStock::resume($sortie));
            $this->journaliser($sortie, AuditEvent::UPDATED, $user, 'modification', ['contenu' => $apres], StatutSortieStock::DEMANDEE, ['contenu' => $avant]);

            return $sortie;
        });
    }

    // ── Validation ────────────────────────────────────────────────────────────

    /**
     * Pourquoi cet utilisateur ne peut pas valider cette sortie (message affiché tel quel), ou null
     * s'il le peut. Seule source de ces règles : la fiche s'en sert pour afficher le bouton,
     * valider() pour refuser.
     */
    public function motifNonValidable(SortieStock $sortie, User $user): ?string
    {
        if ($sortie->organization_id !== $user->organization_id) {
            return 'Cette sortie n’appartient pas à votre organisation.';
        }
        if (! $sortie->estDemandee()) {
            return 'Cette sortie n’est pas en attente de validation.';
        }
        // checkPermissionTo() lit les permissions réelles des rôles, jamais un Gate::before.
        if (! $user->checkPermissionTo('sorties-stock.valider')) {
            return 'Votre rôle n’a pas la permission de valider les sorties de stock.';
        }

        $sortie->loadMissing('lignes');
        [$montant, $inconnu] = $this->montantEstime($sortie->lignes);
        $refus = $this->plafonds->motifRefus($user, RegleValidationRole::DOMAINE_SORTIES_STOCK, $sortie->site_id, $montant);
        if ($refus !== null) {
            return $refus;
        }

        // Le demandeur ou le dernier modificateur valide comme tout autre détenteur de la permission
        // (décision du 20/12/2026) : seule la trace « sa propre demande » est conservée.
        // Une valeur inconnue (variante non valorisée, usage interne) ne se compare pas à un plafond.
        $regle = $this->plafonds->regleAppliquee($user, RegleValidationRole::DOMAINE_SORTIES_STOCK, $sortie->site_id, $montant);
        if ($inconnu && $regle !== null && ! $regle->plafond_illimite) {
            return 'Une partie des produits n’a pas de valeur connue : seul un rôle sans limite de plafond peut valider cette sortie.';
        }

        return null;
    }

    /**
     * Valide la demande : lignes revérifiées sous verrou (STK-042, STK-013), quantités réservées au
     * site (STK-045), montant estimé au CUMP et règle appliquée figés (STK-044).
     */
    public function valider(SortieStock $sortie, User $user, ?OperationSortieStock $operation = null): SortieStock
    {
        return $this->etapeIdempotente($sortie, $user, 'validation', $operation, function (SortieStock $sortie) use ($user) {
            $this->exigerCircuitActif($sortie->organization_id);

            $refus = $this->motifNonValidable($sortie, $user);
            if ($refus !== null) {
                throw ValidationException::withMessages(['validation' => $refus]);
            }
            $this->controlerBeneficiaire($sortie);

            foreach ($this->lignesOrdonnees($sortie) as $ligne) {
                StockReservationService::reserverOuReactiver(
                    $ligne->produit_variante_id, $sortie->site_id, $sortie->organization_id, $ligne->quantite,
                    SortieStockLigne::class, $ligne->id, $user->id,
                );
                $this->controlerLigneVerrouillee($sortie, $ligne);
            }

            [$montant] = $this->montantEstime($sortie->lignes, verrouiller: true);
            $auteur = $this->auteur($sortie, $user) !== null;
            $regle = $this->plafonds->regleAppliquee($user, RegleValidationRole::DOMAINE_SORTIES_STOCK, $sortie->site_id, $montant);

            $sortie->update([
                'statut' => StatutSortieStock::VALIDEE,
                'validee_par' => $user->id,
                'validee_at' => now(),
                'montant_estime_validation' => $montant,
                'regle_validation_snapshot' => [
                    'role' => $regle->role_name,
                    'role_label' => Role::where('name', $regle->role_name)->value('label') ?: $regle->role_name,
                    'plafond' => $regle->plafond_illimite ? null : (float) $regle->plafond,
                    'plafond_illimite' => (bool) $regle->plafond_illimite,
                    'perimetre' => $regle->perimetre,
                    'sites' => $regle->sites,
                    'sa_propre_demande' => $auteur,
                ],
            ]);

            $this->journaliser($sortie, AuditEvent::VALIDATED, $user, 'validation', ['montant_estime' => $montant], StatutSortieStock::DEMANDEE);

            return ['sortie' => $sortie];
        });
    }

    // ── Remise ────────────────────────────────────────────────────────────────

    /**
     * Remise physique (STK-046), en une transaction : statut, chaîne de catégories et valorisation
     * relus sous verrou ; montant recalculé au CUMP du moment. S'il dépasse le plafond de la règle
     * figée à la validation, la sortie revient à « Demandée » (réservations libérées) et la remise
     * est refusée. Sinon : sortie de stock datée de la remise, valeur et bénéficiaire figés. La date de
     * remise n'est jamais antérieure au jour de la validation (décision du 25/12/2026).
     */
    public function remettre(SortieStock $sortie, User $user, string $dateRemise, ?OperationSortieStock $operation = null): SortieStock
    {
        return $this->etapeIdempotente($sortie, $user, 'remise', $operation, function (SortieStock $sortie) use ($user, $dateRemise) {
            if (! $sortie->estValidee()) {
                throw ValidationException::withMessages(['remise' => 'Seule une sortie validée peut être remise.']);
            }
            if ($sortie->validee_at !== null && Carbon::parse($dateRemise)->toDateString() < $sortie->validee_at->toDateString()) {
                throw ValidationException::withMessages(['date_remise' => 'La date de remise ne peut pas précéder la validation du '.$sortie->validee_at->format('d/m/Y').'.']);
            }
            $this->exigerCircuitActif($sortie->organization_id);
            $this->exigerPerimetreEcriture($user, $sortie->site_id);
            $beneficiaire = $this->controlerBeneficiaire($sortie);

            $lignes = $this->lignesOrdonnees($sortie);
            $resolutions = [];
            foreach ($lignes as $ligne) {
                VarianteStock::lockOuCreer($ligne->produit_variante_id, $sortie->site_id, $sortie->organization_id);
                $resolutions[$ligne->id] = $this->controlerLigneVerrouillee($sortie, $ligne);
            }

            [$montant, $inconnu] = $this->montantEstime($lignes, verrouiller: true);
            $regle = $sortie->regle_validation_snapshot ?? [];
            $plafond = ($regle['plafond_illimite'] ?? false) ? null : ($regle['plafond'] ?? null);
            if ($plafond !== null && ($inconnu || $montant > (float) $plafond)) {
                $this->revenirADemandee($sortie, $user, $montant, (float) $plafond, $inconnu);

                return ['refus' => $inconnu
                    ? 'Une partie des produits n’a plus de valeur connue : la sortie revient à « Demandée » pour une nouvelle validation.'
                    : 'Le montant au coût moyen du jour ('.ValidationParPlafondService::formaterMontant($montant).') dépasse le plafond de la validation ('
                        .ValidationParPlafondService::formaterMontant((float) $plafond).') : la sortie revient à « Demandée » pour une nouvelle validation.'];
            }

            $total = 0.0;
            $valeurConnue = true;
            foreach ($lignes as $ligne) {
                StockReservationService::consommer(SortieStockLigne::class, $ligne->id, $sortie->site_id, $sortie->organization_id);
                $mouvement = MouvementStockService::appliquer(
                    $ligne->produit_variante_id, $sortie->site_id, $sortie->organization_id, 'sortie', $ligne->quantite,
                    SortieStockLigne::class, $ligne->id, $user->id,
                    date: $dateRemise,
                );

                $resolution = $resolutions[$ligne->id];
                $variante = $ligne->variante;
                $ligne->update([
                    'libelle_snapshot' => self::libelleVariante($variante),
                    'reference_snapshot' => $variante?->sku,
                    'categorie_id' => $resolution->categorieId,
                    'categorie_nom' => $resolution->categorieNom,
                    'destination_resolue' => $resolution->destination->value,
                    'valeur_unitaire' => $mouvement->valeur_unitaire,
                    'montant' => $mouvement->valeur_totale,
                    'mouvement_stock_id' => $mouvement->id,
                ]);

                if ($mouvement->valeur_totale === null) {
                    $valeurConnue = false;
                } else {
                    $total += (float) $mouvement->valeur_totale;
                }
            }

            $sortie->update($beneficiaire + [
                'statut' => StatutSortieStock::REMISE,
                'date_remise' => $dateRemise,
                'remise_par' => $user->id,
                'remise_at' => now(),
                'site_nom' => $sortie->site?->nom,
                'imputation' => $sortie->versVehicule() ? SortieStock::IMPUTATION_RETENUE_PROPRIETAIRE : SortieStock::IMPUTATION_CHARGE_INTERNE,
                'montant' => $valeurConnue ? round($total, 2) : null,
            ]);

            $this->journaliser($sortie, AuditEvent::STATUS_CHANGED, $user, 'remise', ['montant' => $sortie->montant, 'date_remise' => $dateRemise], StatutSortieStock::VALIDEE);

            return ['sortie' => $sortie];
        });
    }

    // ── Étapes rejouables (ADR 0069, STK-052) ─────────────────────────────────

    /**
     * Exécute une étape de la sortie (validation, remise, annulation) dans une transaction, sous le
     * verrou de la sortie, avec sa clé d'opération. Une clé déjà enregistrée rend le résultat
     * d'origine sans rien refaire : succès, ou refus enregistré (remise au-delà du plafond). Sans clé
     * connue, l'étape et tous ses contrôles s'appliquent ; un refus levé par l'étape annule tout, clé
     * comprise. Deux envois simultanés : le verrou les sérialise, l'index unique est le dernier filet.
     *
     * @param  callable(SortieStock): array{sortie?: SortieStock, refus?: string}  $etape
     *
     * @throws ValidationException
     */
    private function etapeIdempotente(SortieStock $sortie, User $user, string $action, ?OperationSortieStock $operation, callable $etape): SortieStock
    {
        try {
            $resultat = DB::transaction(function () use ($sortie, $user, $action, $operation, $etape) {
                $sortie = $this->verrouiller($sortie, $user);
                if ($operation !== null && ($deja = $this->operationDeLEtape($sortie->organization_id, $operation)) !== null) {
                    return ['sortie' => $sortie, 'refus' => $deja->refus];
                }
                $resultat = $etape($sortie) + ['sortie' => $sortie];
                if ($operation !== null) {
                    SortieStockOperation::create([
                        'organization_id' => $sortie->organization_id,
                        'sortie_stock_id' => $sortie->id,
                        'action' => $action,
                        'operation_id' => $operation->cle,
                        'operation_empreinte' => $operation->empreinte,
                        'refus' => $resultat['refus'] ?? null,
                        'created_by' => $user->id,
                    ]);
                }

                return $resultat;
            });
        } catch (UniqueConstraintViolationException $e) {
            $deja = $operation !== null ? $this->operationDeLEtape($sortie->organization_id, $operation) : null;
            if ($deja === null) {
                throw $e;
            }
            $resultat = ['sortie' => $sortie->fresh(), 'refus' => $deja->refus];
        }

        if (($resultat['refus'] ?? null) !== null) {
            throw ValidationException::withMessages([$action => $resultat['refus']]);
        }

        return $resultat['sortie'];
    }

    /** @throws ValidationException clé déjà utilisée pour une autre étape ou une autre saisie */
    private function operationDeLEtape(string $organizationId, OperationSortieStock $operation): ?SortieStockOperation
    {
        $deja = SortieStockOperation::where('organization_id', $organizationId)->where('operation_id', $operation->cle)->first();
        if ($deja !== null) {
            $operation->exigerMemeSaisie($deja->operation_empreinte);
        }

        return $deja;
    }

    // ── Annulation et retours ─────────────────────────────────────────────────

    /** Annulation motivée avant la remise (STK-047) : réservations libérées, rien n'est sorti. */
    public function annuler(SortieStock $sortie, User $user, string $motif, ?OperationSortieStock $operation = null): SortieStock
    {
        return $this->etapeIdempotente($sortie, $user, 'annulation', $operation, function (SortieStock $sortie) use ($user, $motif) {
            if (! $sortie->estDemandee() && ! $sortie->estValidee()) {
                throw ValidationException::withMessages(['annulation' => 'Une sortie remise ou déjà annulée ne peut pas être annulée : enregistrez un retour.']);
            }
            $this->exigerPerimetreEcriture($user, $sortie->site_id);

            $statutAvant = $sortie->statut;
            $this->libererReservations($sortie);
            $sortie->update([
                'statut' => StatutSortieStock::ANNULEE,
                'annulee_par' => $user->id,
                'annulee_at' => now(),
                'motif_annulation' => $motif,
            ]);

            $this->journaliser($sortie, AuditEvent::CANCELLED, $user, 'annulation', ['motif' => $motif], $statutAvant);

            return ['sortie' => $sortie];
        });
    }

    /**
     * Retour d'une partie d'une ligne remise (STK-048) : entrée au site de la sortie, à la valeur
     * unitaire figée de la ligne (nature « retour » de la valorisation). Quantité au plus égale à ce
     * qui reste à retourner.
     */
    public function retourner(SortieStock $sortie, User $user, string $ligneId, int $quantite, string $date, string $motif, ?OperationSortieStock $operation = null): SortieStockRetour
    {
        try {
            return $this->enregistrerRetour($sortie, $user, $ligneId, $quantite, $date, $motif, $operation);
        } catch (UniqueConstraintViolationException $e) {
            // Dernier filet (index sortie_stock_retours_operation_unique) : l'envoi jumeau est passé.
            return ($operation !== null ? $this->retourDeLOperation($sortie->organization_id, $operation) : null) ?? throw $e;
        }
    }

    /** @throws ValidationException clé déjà utilisée pour une autre saisie */
    private function retourDeLOperation(string $organizationId, OperationSortieStock $operation): ?SortieStockRetour
    {
        $retour = SortieStockRetour::where('organization_id', $organizationId)->where('operation_id', $operation->cle)->first();
        if ($retour !== null) {
            $operation->exigerMemeSaisie($retour->operation_empreinte);
        }

        return $retour;
    }

    private function enregistrerRetour(SortieStock $sortie, User $user, string $ligneId, int $quantite, string $date, string $motif, ?OperationSortieStock $operation): SortieStockRetour
    {
        return DB::transaction(function () use ($sortie, $user, $ligneId, $quantite, $date, $motif, $operation) {
            $sortie = $this->verrouiller($sortie, $user);
            // Relu sous le verrou de la sortie (ADR 0069) : un double envoi rend le retour d'origine,
            // sans nouveau mouvement de stock ni seconde réduction de la retenue, avant les contrôles
            // de quantité que le premier retour a déjà consommée.
            if ($operation !== null && ($existant = $this->retourDeLOperation($sortie->organization_id, $operation)) !== null) {
                return $existant;
            }
            if (! $sortie->estRemise()) {
                throw ValidationException::withMessages(['retour' => 'Un retour ne s’enregistre que sur une sortie remise.']);
            }
            $this->exigerPerimetreEcriture($user, $sortie->site_id);

            $ligne = SortieStockLigne::where('sortie_stock_id', $sortie->id)->whereKey($ligneId)->lockForUpdate()->first();
            if ($ligne === null) {
                throw ValidationException::withMessages(['ligne_id' => 'Cette ligne n’appartient pas à la sortie.']);
            }
            if ($quantite < 1 || $quantite > $ligne->quantiteRetournable()) {
                throw ValidationException::withMessages(['quantite' => "La quantité retournée doit être comprise entre 1 et {$ligne->quantiteRetournable()}."]);
            }
            if ($sortie->date_remise !== null && Carbon::parse($date)->lt($sortie->date_remise)) {
                throw ValidationException::withMessages(['date' => 'La date du retour ne peut pas précéder la date de remise.']);
            }

            $retour = SortieStockRetour::create([
                'organization_id' => $sortie->organization_id,
                'sortie_stock_id' => $sortie->id,
                'sortie_stock_ligne_id' => $ligne->id,
                'quantite' => $quantite,
                'date' => $date,
                'motif' => $motif,
                'created_by' => $user->id,
                'operation_id' => $operation?->cle,
                'operation_empreinte' => $operation?->empreinte,
            ]);

            $mouvement = MouvementStockService::appliquer(
                $ligne->produit_variante_id, $sortie->site_id, $sortie->organization_id, 'entree', $quantite,
                SortieStockRetour::class, $retour->id, $user->id,
                date: $date,
                valorisation: ContexteValorisation::retour(SortieStockLigne::class, $ligne->id, $sortie->site_id),
            );

            $retour->update([
                'valeur_unitaire' => $mouvement->valeur_unitaire,
                'montant' => $mouvement->valeur_totale,
                'mouvement_stock_id' => $mouvement->id,
            ]);
            $ligne->update(['qte_retournee' => $ligne->qte_retournee + $quantite]);

            $this->journaliser($sortie, AuditEvent::UPDATED, $user, 'retour', [
                'ligne' => $ligne->libelle_snapshot, 'quantite' => $quantite, 'motif' => $motif,
            ], StatutSortieStock::REMISE);

            return $retour;
        });
    }

    // ── Lecture ───────────────────────────────────────────────────────────────

    /**
     * Coût moyen courant de chaque variante des lignes (null : variante non valorisée), pour
     * afficher la valeur estimée ligne par ligne avec la même source que montantEstime().
     *
     * @param  Collection<int, SortieStockLigne>  $lignes
     * @return array<string, float|null>
     */
    public function coutsMoyensCourants(Collection $lignes): array
    {
        $couts = [];
        foreach ($lignes as $ligne) {
            $cump = VarianteValorisation::where('produit_variante_id', $ligne->produit_variante_id)
                ->where('organization_id', $ligne->organization_id)
                ->value('cump');
            $couts[(string) $ligne->produit_variante_id] = $cump === null ? null : (float) $cump;
        }

        return $couts;
    }

    /**
     * Montant estimé au CUMP courant (Σ quantité × CUMP) et présence d'une ligne sans valeur connue
     * (variante non valorisée). Avec $verrouiller, chaque valorisation est relue sous verrou.
     *
     * @param  Collection<int, SortieStockLigne>  $lignes
     * @return array{0: float, 1: bool}
     */
    public function montantEstime(Collection $lignes, bool $verrouiller = false): array
    {
        $montant = 0.0;
        $inconnu = false;
        foreach ($lignes as $ligne) {
            $requete = VarianteValorisation::where('produit_variante_id', $ligne->produit_variante_id)
                ->where('organization_id', $ligne->organization_id);
            if ($verrouiller) {
                $requete->lockForUpdate();
            }
            $cump = $requete->value('cump');
            if ($cump === null) {
                $inconnu = true;

                continue;
            }
            $montant += $ligne->quantite * (float) $cump;
        }

        return [round($montant, 2), $inconnu];
    }

    /**
     * Sites sur lesquels l'utilisateur peut demander, remettre, annuler ou retourner : null = tous
     * (administrateur ou superviseur), liste vide = aucun (utilisateur rattaché à aucune agence).
     */
    public function sitesEcriture(User $user): ?array
    {
        if ($user->agitSurToutesLesAgences()) {
            return null;
        }

        return $this->perimetre->assignedSiteIds($user)->values()->all();
    }

    public static function libelleVariante(?ProduitVariante $variante): string
    {
        if ($variante === null) {
            return '—';
        }
        $nom = (string) $variante->produit?->nom;

        return $variante->libelle !== '' ? "{$nom} — {$variante->libelle}" : $nom;
    }

    // ── Contrôles ─────────────────────────────────────────────────────────────

    private function exigerCircuitActif(string $organizationId): void
    {
        if (! ActivationSortiesStockService::estActive($organizationId)) {
            throw ValidationException::withMessages(['circuit' => 'Le circuit des sorties de stock n’est pas activé pour votre organisation.']);
        }
    }

    private function exigerPerimetreEcriture(User $user, string $siteId): void
    {
        $sites = $this->sitesEcriture($user);
        if ($sites !== null && ! in_array($siteId, $sites, true)) {
            throw ValidationException::withMessages(['site_id' => 'Ce site n’est pas dans votre périmètre : vous n’y êtes pas rattaché.']);
        }
    }

    /**
     * En-tête validé (STK-040, STK-041) : site de l'organisation dans le périmètre d'écriture,
     * bénéficiaire obligatoire et cohérent avec la destination.
     *
     * @return array<string, mixed>
     */
    private function entete(User $user, array $data): array
    {
        $orgId = $user->organization_id;
        if (! Site::where('organization_id', $orgId)->whereKey($data['site_id'])->exists()) {
            throw ValidationException::withMessages(['site_id' => 'Le site de sortie est invalide.']);
        }
        $this->exigerPerimetreEcriture($user, $data['site_id']);

        $destination = DestinationSortie::from($data['destination']);
        $vehiculeId = null;
        $siteBeneficiaireId = null;

        if ($destination === DestinationSortie::VEHICULE) {
            $vehicule = Vehicule::where('organization_id', $orgId)->whereKey($data['vehicule_id'] ?? '')->first();
            if ($vehicule === null) {
                throw ValidationException::withMessages(['vehicule_id' => 'Le véhicule est introuvable dans votre organisation.']);
            }
            if ($vehicule->proprietaire_id === null) {
                throw ValidationException::withMessages(['vehicule_id' => 'Ce véhicule n’a pas de propriétaire : la sortie ne peut pas lui être imputée.']);
            }
            $vehiculeId = $vehicule->id;
        } else {
            if (! Site::where('organization_id', $orgId)->whereKey($data['site_beneficiaire_id'] ?? '')->exists()) {
                throw ValidationException::withMessages(['site_beneficiaire_id' => 'Le site utilisateur est invalide.']);
            }
            $siteBeneficiaireId = $data['site_beneficiaire_id'];
        }

        $motif = MotifSortieStock::from($data['motif']);

        return [
            'site_id' => $data['site_id'],
            'destination' => $destination,
            'vehicule_id' => $vehiculeId,
            'site_beneficiaire_id' => $siteBeneficiaireId,
            'motif' => $motif,
            'motif_precision' => $motif === MotifSortieStock::AUTRE ? trim((string) ($data['motif_precision'] ?? '')) : null,
            'date_intervention' => $data['date_intervention'],
            'observations' => $data['observations'] ?? null,
        ];
    }

    /**
     * Lignes saisies (STK-042) : variante de l'organisation, produit géré en stock et autorisé pour la
     * destination (catalogue, lot 2), valorisée si la sortie va vers un véhicule (STK-024).
     *
     * @return Collection<string, ProduitVariante>
     */
    private function controlerLignesSaisies(string $orgId, DestinationSortie $destination, array $lignes): Collection
    {
        $variantes = ProduitVariante::with('produit')
            ->whereIn('id', array_column($lignes, 'variante_id'))
            ->whereHas('produit', fn ($q) => $q->where('organization_id', $orgId))
            ->get()
            ->keyBy('id');

        foreach (array_values($lignes) as $i => $ligne) {
            $variante = $variantes->get($ligne['variante_id']);
            if ($variante === null) {
                throw ValidationException::withMessages(["lignes.{$i}.variante_id" => 'Ce produit est introuvable dans votre organisation.']);
            }
            $message = $this->motifLigneRefusee(
                $variante,
                DestinationsSortieService::resoudrePourProduit($variante->produit),
                $destination,
            );
            if ($message !== null) {
                throw ValidationException::withMessages(["lignes.{$i}.variante_id" => $message]);
            }
        }

        return $variantes;
    }

    /**
     * Disponible au site de sortie (stock − réservé), contrôlé à la demande et à chaque
     * modification. Une demande ne réserve rien : la validation relit le disponible sous verrou
     * et réserve (STK-045), ce qui départage deux demandes acceptées sur le même stock.
     */
    private function controlerDisponible(string $orgId, string $siteId, array $lignes): void
    {
        $disponibles = VarianteStock::where('organization_id', $orgId)
            ->where('site_id', $siteId)
            ->whereIn('produit_variante_id', array_column($lignes, 'variante_id'))
            ->get(['produit_variante_id', 'qte_stock', 'qte_reservee'])
            ->mapWithKeys(fn (VarianteStock $stock) => [
                $stock->produit_variante_id => max(0, (int) $stock->qte_stock - (int) $stock->qte_reservee),
            ]);

        foreach (array_values($lignes) as $i => $ligne) {
            $disponible = (int) $disponibles->get($ligne['variante_id'], 0);
            $demande = (int) $ligne['quantite'];
            if ($demande > $disponible) {
                $site = Site::whereKey($siteId)->value('nom');
                throw ValidationException::withMessages([
                    "lignes.{$i}.quantite" => "Stock insuffisant à {$site} : {$disponible} disponible".($disponible > 1 ? 's' : '').", {$demande} demandé".($demande > 1 ? 's' : '').'.',
                ]);
            }
        }
    }

    /**
     * Revérification d'une ligne dans la transaction d'une étape (STK-013, STK-042) : produit et
     * chaîne de catégories relus sous verrou, après le stock du site.
     */
    private function controlerLigneVerrouillee(SortieStock $sortie, SortieStockLigne $ligne): ResolutionDestinationSortie
    {
        $variante = $ligne->variante;
        if ($variante === null || $variante->produit === null) {
            throw ValidationException::withMessages(['lignes' => 'Un produit de la sortie n’existe plus.']);
        }

        $resolution = DestinationsSortieService::resoudrePourProduit($variante->produit, verrouiller: true);
        $message = $this->motifLigneRefusee($variante, $resolution, $sortie->destination);
        if ($message !== null) {
            throw ValidationException::withMessages(['lignes' => $message.' La demande peut être annulée.']);
        }

        return $resolution;
    }

    private function motifLigneRefusee(ProduitVariante $variante, ResolutionDestinationSortie $resolution, DestinationSortie $destination): ?string
    {
        $nom = self::libelleVariante($variante);
        $autorise = $destination === DestinationSortie::VEHICULE
            ? $resolution->destination->autoriseVehicule()
            : $resolution->destination->autoriseInterne();

        if (! $autorise) {
            $categorie = $resolution->categorieNom ? "rangé dans « {$resolution->categorieNom} »" : 'sans catégorie';
            $vers = $destination === DestinationSortie::VEHICULE ? 'un véhicule' : 'un usage interne';

            return "« {$nom} » ({$categorie}, sorties autorisées : {$resolution->destination->label()}, {$resolution->explication()}) ne peut pas sortir vers {$vers}.";
        }

        if ($destination === DestinationSortie::VEHICULE && ! ValorisationStockService::estOuverte($variante->id)) {
            return "« {$nom} » n’a pas de valeur connue (valorisation non ouverte) : sa sortie vers un véhicule est refusée tant que son stock n’est pas valorisé.";
        }

        return null;
    }

    /**
     * Bénéficiaire encore valide (STK-041) et valeurs à figer à la remise : véhicule non supprimé avec
     * son propriétaire et sa catégorie, ou site bénéficiaire.
     *
     * @return array<string, mixed>
     */
    private function controlerBeneficiaire(SortieStock $sortie): array
    {
        if ($sortie->versVehicule()) {
            $vehicule = Vehicule::with('proprietaire')->where('organization_id', $sortie->organization_id)->whereKey($sortie->vehicule_id)->first();
            if ($vehicule === null) {
                throw ValidationException::withMessages(['vehicule_id' => 'Le véhicule de cette sortie n’existe plus. La demande peut être annulée.']);
            }
            if ($vehicule->proprietaire === null) {
                throw ValidationException::withMessages(['vehicule_id' => 'Ce véhicule n’a plus de propriétaire : la sortie ne peut pas lui être imputée.']);
            }

            return [
                'vehicule_immatriculation' => $vehicule->immatriculation,
                'vehicule_categorie' => $vehicule->categorie?->value,
                'proprietaire_id' => $vehicule->proprietaire->id,
                'proprietaire_nom' => $vehicule->proprietaire->nom_affichage,
            ];
        }

        $site = Site::where('organization_id', $sortie->organization_id)->whereKey($sortie->site_beneficiaire_id)->first();
        if ($site === null) {
            throw ValidationException::withMessages(['site_beneficiaire_id' => 'Le site utilisateur de cette sortie n’existe plus. La demande peut être annulée.']);
        }

        return ['site_beneficiaire_nom' => $site->nom];
    }

    // ── Outils ────────────────────────────────────────────────────────────────

    /** Relit la sortie sous verrou ; jamais celle d'une autre organisation (aucun passe-droit de rôle). */
    private function verrouiller(SortieStock $sortie, User $user): SortieStock
    {
        return SortieStock::whereKey($sortie->id)
            ->where('organization_id', $user->organization_id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Lignes dans un ordre stable (identifiant de variante) : deux étapes concurrentes sur des sorties
     * qui partagent des variantes prennent les verrous de stock dans le même ordre.
     *
     * @return Collection<int, SortieStockLigne>
     */
    private function lignesOrdonnees(SortieStock $sortie): Collection
    {
        $sortie->load('lignes.variante.produit');

        return $sortie->lignes->sortBy('produit_variante_id')->values();
    }

    /** @param  Collection<string, ProduitVariante>  $variantes */
    private function creerLignes(SortieStock $sortie, array $lignes, Collection $variantes): void
    {
        foreach ($lignes as $ligne) {
            $variante = $variantes->get($ligne['variante_id']);
            SortieStockLigne::create([
                'organization_id' => $sortie->organization_id,
                'sortie_stock_id' => $sortie->id,
                'produit_variante_id' => $variante->id,
                'quantite' => (int) $ligne['quantite'],
                'numero_serie' => ($ligne['numero_serie'] ?? '') !== '' ? $ligne['numero_serie'] : null,
                'repere' => ($ligne['repere'] ?? '') !== '' ? $ligne['repere'] : null,
                'libelle_snapshot' => self::libelleVariante($variante),
                'reference_snapshot' => $variante->sku,
            ]);
        }
    }

    private function libererReservations(SortieStock $sortie): void
    {
        foreach ($sortie->lignes()->get() as $ligne) {
            StockReservationService::liberer(SortieStockLigne::class, $ligne->id, $sortie->site_id, $sortie->organization_id);
        }
    }

    private function revenirADemandee(SortieStock $sortie, User $user, float $montant, float $plafond, bool $valeurInconnue): void
    {
        $this->libererReservations($sortie);
        $sortie->update([
            'statut' => StatutSortieStock::DEMANDEE,
            'validee_par' => null,
            'validee_at' => null,
            'montant_estime_validation' => null,
            'regle_validation_snapshot' => null,
        ]);
        $this->journaliser($sortie, AuditEvent::STATUS_CHANGED, $user, 'retour_a_demandee', ['montant' => $montant, 'plafond' => $plafond, 'valeur_inconnue' => $valeurInconnue], StatutSortieStock::VALIDEE);
    }

    /** 'demandeur', 'modificateur' ou null si l'utilisateur n'est pas l'auteur de la demande. */
    private function auteur(SortieStock $sortie, User $user): ?string
    {
        if ($sortie->created_by !== null && $sortie->created_by === $user->id) {
            return 'demandeur';
        }
        if ($sortie->contenu_modifie_par !== null && $sortie->contenu_modifie_par === $user->id) {
            return 'modificateur';
        }

        return null;
    }

    /**
     * Étape du journal d'audit de la sortie (historique de la fiche) : statut avant et après,
     * détails de l'étape, et pour une modification le contenu avant et après (champs changés).
     *
     * @param  array<string, mixed>  $details
     * @param  array<string, mixed>  $ancien
     */
    private function journaliser(SortieStock $sortie, AuditEvent $evenement, User $user, string $action, array $details = [], ?StatutSortieStock $avant = null, array $ancien = []): void
    {
        $anciennes = ($avant !== null ? ['statut' => $avant->value] : []) + $ancien;
        $this->audit->record($sortie, $evenement, $user, $anciennes ?: null, ['statut' => $sortie->statut?->value] + $details, ['action' => $action]);
    }
}
