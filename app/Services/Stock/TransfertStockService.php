<?php

namespace App\Services\Stock;

use App\Enums\AuditEvent;
use App\Enums\SiteStatut;
use App\Enums\StatutTransfertStock;
use App\Models\MouvementStock;
use App\Models\Produit;
use App\Models\ProduitVariante;
use App\Models\Site;
use App\Models\TransfertStock;
use App\Models\TransfertStockLigne;
use App\Models\User;
use App\Models\VarianteStock;
use App\Services\AuditLogService;
use App\Services\MouvementStockService;
use App\Services\ReferenceNumeroService;
use App\Services\SiteScopeService;
use App\Services\StockReservationService;
use App\Support\Commission\EligibiliteCommissionTransfert;
use App\Support\Stock\Valorisation\ContexteValorisation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Circuit des transferts de stock entre sites (ADR 0079, lot 5, STK-030 à STK-036) :
 * demande → validation (réservation au site source) → expédition (sortie, mise en transit, une
 * seule, reliquat clos) → réception (entrée au site destinataire, une seule, qui clôt ; l'écart est
 * une perte). Un transfert expédié jamais reçu se clôt « non reçu » (perte) ; annulation avant
 * l'expédition.
 *
 * Seul point d'écriture des transferts. Chaque étape relit le transfert sous verrou, puis les lignes
 * dans un ordre stable (site → produit → valorisation, STK-026).
 *
 * Autorisation : permission de l'action ET rattachement réel au site concerné — site source pour
 * demander, modifier, valider, expédier, annuler et clore ; site destinataire pour réceptionner
 * (STK-036). Indépendant de l'activation du circuit des sorties (décision du 19/12/2026).
 */
final class TransfertStockService
{
    public const PERMISSIONS = [
        'creer' => 'transferts-stock.create',
        'modifier' => 'transferts-stock.update',
        'valider' => 'transferts-stock.valider',
        'expedier' => 'transferts-stock.expedier',
        'receptionner' => 'transferts-stock.receptionner',
        'annuler' => 'transferts-stock.annuler',
        'cloturer' => 'transferts-stock.cloturer',
    ];

    public const MESSAGE_CREATION_FERMEE = 'La création de transferts de stock est fermée. Les transferts déjà créés peuvent être terminés ou annulés.';

    public function __construct(
        private readonly ReferenceNumeroService $references,
        private readonly SiteScopeService $perimetre,
        private readonly AuditLogService $audit,
    ) {}

    /** Règles de saisie communes à la demande et à sa modification. */
    public static function reglesSaisie(): array
    {
        return [
            'site_source_id' => ['required', 'string'],
            'site_destination_id' => ['required', 'string', 'different:site_source_id'],
            'observations' => ['nullable', 'string', 'max:2000'],
            'lignes' => ['required', 'array', 'min:1'],
            'lignes.*.variante_id' => ['required', 'string', 'distinct'],
            'lignes.*.quantite' => ['required', 'integer', 'min:1'],
        ];
    }

    public static function messagesSaisie(): array
    {
        return [
            'site_source_id.required' => 'Le site de départ est obligatoire.',
            'site_destination_id.required' => 'Le site destinataire est obligatoire.',
            'site_destination_id.different' => 'Le site destinataire doit être différent du site de départ.',
            'lignes.required' => 'Au moins une ligne est requise.',
            'lignes.min' => 'Au moins une ligne est requise.',
            'lignes.*.variante_id.required' => 'Le produit est obligatoire.',
            'lignes.*.variante_id.distinct' => 'Ce produit figure déjà sur une autre ligne.',
            'lignes.*.quantite.required' => 'La quantité est obligatoire.',
            'lignes.*.quantite.min' => 'La quantité doit être supérieure à 0.',
        ];
    }

    /** Création fermée par l'ADR 0084 (lot 0), pour tous les rôles, super administrateur compris. */
    public static function creationOuverte(): bool
    {
        return (bool) config('stock.creation_transferts_stock', false);
    }

    // ── Demande ───────────────────────────────────────────────────────────────

    public function creer(User $user, array $data): TransfertStock
    {
        $this->exigerPermission($user, 'creer');
        if (! self::creationOuverte()) {
            throw ValidationException::withMessages(['permission' => self::MESSAGE_CREATION_FERMEE]);
        }

        return DB::transaction(function () use ($user, $data) {
            $entete = $this->entete($user, $data);
            $variantes = $this->variantesSaisies($user->organization_id, $data['lignes']);
            [$numero] = $this->references->generer($user->organization_id, TransfertStock::PREFIXE_NUMERO);

            $transfert = TransfertStock::create($entete + [
                'organization_id' => $user->organization_id,
                'numero' => $numero,
                'statut' => StatutTransfertStock::DEMANDE,
                'created_by' => $user->id,
            ]);
            $this->creerLignes($transfert, $data['lignes'], $variantes);
            $this->journaliser($transfert, AuditEvent::CREATED, $user, 'demande');

            return $transfert;
        });
    }

    /** Une demande se modifie tant qu'elle n'est pas validée. */
    public function modifier(TransfertStock $transfert, User $user, array $data): TransfertStock
    {
        $this->exigerPermission($user, 'modifier');

        return DB::transaction(function () use ($transfert, $user, $data) {
            $transfert = $this->verrouiller($transfert, $user);
            $this->exigerStatut($transfert, StatutTransfertStock::DEMANDE, 'Seule une demande non validée peut être modifiée.');
            $this->exigerSite($user, $transfert->site_source_id, 'de départ');

            $entete = $this->entete($user, $data);
            $variantes = $this->variantesSaisies($user->organization_id, $data['lignes']);
            $transfert->update($entete + ['contenu_modifie_par' => $user->id, 'contenu_modifie_at' => now()]);
            $transfert->lignes()->delete();
            $this->creerLignes($transfert, $data['lignes'], $variantes);
            $this->journaliser($transfert, AuditEvent::UPDATED, $user, 'modification');

            return $transfert;
        });
    }

    // ── Validation ────────────────────────────────────────────────────────────

    /** Valide la demande : quantités réservées au site source (STK-030), refus si le disponible manque. */
    public function valider(TransfertStock $transfert, User $user): TransfertStock
    {
        $this->exigerPermission($user, 'valider');

        return DB::transaction(function () use ($transfert, $user) {
            $transfert = $this->verrouiller($transfert, $user);
            $this->exigerStatut($transfert, StatutTransfertStock::DEMANDE, 'Ce transfert n’est pas en attente de validation.');
            $this->exigerSite($user, $transfert->site_source_id, 'de départ');
            $this->exigerSitesActifs($transfert);

            foreach ($this->lignesOrdonnees($transfert) as $ligne) {
                StockReservationService::reserverOuReactiver(
                    $ligne->produit_variante_id, $transfert->site_source_id, $transfert->organization_id, $ligne->qte_demandee,
                    TransfertStockLigne::class, $ligne->id, $user->id,
                );
                $ligne->update(['qte_validee' => $ligne->qte_demandee]);
            }

            $transfert->update([
                'statut' => StatutTransfertStock::VALIDE,
                'validee_par' => $user->id,
                'validee_at' => now(),
            ]);
            $this->journaliser($transfert, AuditEvent::VALIDATED, $user, 'validation');

            return $transfert;
        });
    }

    // ── Expédition ────────────────────────────────────────────────────────────

    /**
     * Expédition, une seule par transfert (STK-030) : quantités expédiées saisies ligne par ligne
     * (0 à la quantité validée). Une quantité inférieure exige un motif : le reliquat est clos et sa
     * réservation libérée. La quantité expédiée sort du site source et passe en transit (STK-031).
     *
     * @param  array<string, int>  $quantites  identifiant de ligne => quantité expédiée
     */
    public function expedier(TransfertStock $transfert, User $user, array $quantites, string $dateExpedition, ?string $motifReliquat): TransfertStock
    {
        $this->exigerPermission($user, 'expedier');

        return DB::transaction(function () use ($transfert, $user, $quantites, $dateExpedition, $motifReliquat) {
            $transfert = $this->verrouiller($transfert, $user);
            $this->exigerStatut($transfert, StatutTransfertStock::VALIDE, 'Seul un transfert validé peut être expédié.');
            $this->exigerSite($user, $transfert->site_source_id, 'de départ');
            $this->exigerSitesActifs($transfert);

            $lignes = $this->lignesOrdonnees($transfert);
            $saisies = $this->quantitesSaisies($lignes, $quantites, fn (TransfertStockLigne $l) => (int) $l->qte_validee, 'expédiée', 'validée');
            if (array_sum($saisies) === 0) {
                throw ValidationException::withMessages(['quantites' => 'Au moins une quantité expédiée doit être supérieure à 0. Pour renoncer au transfert, annulez-le.']);
            }
            $reliquat = $lignes->contains(fn (TransfertStockLigne $l) => $saisies[$l->id] < (int) $l->qte_validee);
            $motifReliquat = trim((string) $motifReliquat);
            if ($reliquat && $motifReliquat === '') {
                throw ValidationException::withMessages(['motif_reliquat' => 'Une quantité expédiée inférieure à la quantité validée exige un motif : le reliquat sera clos.']);
            }

            foreach ($lignes as $ligne) {
                // La réservation est libérée en entier ; seule la quantité expédiée sort (le reliquat
                // redevient disponible au site source).
                StockReservationService::consommer(TransfertStockLigne::class, $ligne->id, $transfert->site_source_id, $transfert->organization_id);
                $quantite = $saisies[$ligne->id];
                $mouvement = null;
                if ($quantite > 0) {
                    $mouvement = MouvementStockService::appliquer(
                        varianteId: $ligne->produit_variante_id,
                        siteId: $transfert->site_source_id,
                        orgId: $transfert->organization_id,
                        type: 'sortie',
                        quantite: $quantite,
                        sourceType: TransfertStockLigne::class,
                        sourceId: $ligne->id,
                        userId: $user->id,
                        notes: null,
                        date: $dateExpedition,
                        valorisation: ContexteValorisation::transfert($quantite),
                    );
                }
                $ligne->update([
                    'qte_expediee' => $quantite,
                    'valeur_unitaire' => $mouvement?->valeur_unitaire,
                    'mouvement_sortie_id' => $mouvement?->id,
                ]);
            }

            $transfert->update([
                'statut' => StatutTransfertStock::EXPEDIE,
                'expediee_par' => $user->id,
                'expediee_at' => now(),
                'date_expedition' => $dateExpedition,
                'motif_reliquat' => $reliquat ? $motifReliquat : null,
            ]);
            $this->journaliser($transfert, AuditEvent::STATUS_CHANGED, $user, 'expedition', ['reliquat' => $reliquat]);

            return $transfert;
        });
    }

    // ── Réception ─────────────────────────────────────────────────────────────

    /**
     * Réception, une seule, qui clôt le transfert (STK-032) : quantités reçues saisies (0 à la
     * quantité expédiée). Un écart exige un motif par ligne : la quantité non reçue sort du transit
     * comme une perte valorisée au coût moyen, jamais remise en stock automatiquement.
     *
     * @param  array<string, int>  $quantites  identifiant de ligne => quantité reçue
     * @param  array<string, string|null>  $motifs  identifiant de ligne => motif de l'écart
     */
    public function receptionner(TransfertStock $transfert, User $user, array $quantites, array $motifs, string $dateReception): TransfertStock
    {
        $this->exigerPermission($user, 'receptionner');

        return DB::transaction(function () use ($transfert, $user, $quantites, $motifs, $dateReception) {
            $transfert = $this->verrouiller($transfert, $user);
            $this->exigerStatut($transfert, StatutTransfertStock::EXPEDIE, 'Seul un transfert en transit peut être réceptionné.');
            $this->exigerSite($user, $transfert->site_destination_id, 'destinataire');
            if ($dateReception < $transfert->date_expedition->toDateString()) {
                throw ValidationException::withMessages(['date_reception' => 'La date de réception ne peut pas précéder la date d’expédition.']);
            }

            $lignes = $this->lignesOrdonnees($transfert)->filter(fn (TransfertStockLigne $l) => (int) $l->qte_expediee > 0)->values();
            $saisies = $this->quantitesSaisies($lignes, $quantites, fn (TransfertStockLigne $l) => (int) $l->qte_expediee, 'reçue', 'expédiée');
            $erreurs = [];
            foreach ($lignes as $ligne) {
                if ($saisies[$ligne->id] < (int) $ligne->qte_expediee && trim((string) ($motifs[$ligne->id] ?? '')) === '') {
                    $erreurs["motifs.{$ligne->id}"] = 'Un écart entre la quantité reçue et la quantité expédiée exige un motif.';
                }
            }
            if ($erreurs !== []) {
                throw ValidationException::withMessages($erreurs);
            }

            foreach ($lignes as $ligne) {
                $recue = $saisies[$ligne->id];
                $mouvement = $this->entrerOuConstaterPerte($transfert, $ligne, $recue, $user, $dateReception);
                $ligne->update([
                    'qte_recue' => $recue,
                    'motif_ecart' => $recue < (int) $ligne->qte_expediee ? trim((string) $motifs[$ligne->id]) : null,
                    'mouvement_entree_id' => $mouvement?->id,
                ]);
            }

            $transfert->update([
                'statut' => StatutTransfertStock::RECU,
                'recue_par' => $user->id,
                'recue_at' => now(),
                'date_reception' => $dateReception,
            ]);
            $this->journaliser($transfert, AuditEvent::STATUS_CHANGED, $user, 'reception', [
                'ecart' => $lignes->contains(fn (TransfertStockLigne $l) => $saisies[$l->id] < (int) $l->qte_expediee),
            ]);

            return $transfert;
        });
    }

    /**
     * Clôture d'un transfert expédié jamais reçu (STK-033) : toute la quantité en transit sort de la
     * valorisation comme une perte. Réservée à `transferts-stock.cloturer`, motif obligatoire.
     */
    public function cloturerNonRecu(TransfertStock $transfert, User $user, string $motif): TransfertStock
    {
        $this->exigerPermission($user, 'cloturer');
        $motif = trim($motif);
        if ($motif === '') {
            throw ValidationException::withMessages(['motif' => 'Le motif de la clôture est obligatoire.']);
        }

        return DB::transaction(function () use ($transfert, $user, $motif) {
            $transfert = $this->verrouiller($transfert, $user);
            $this->exigerStatut($transfert, StatutTransfertStock::EXPEDIE, 'Seul un transfert en transit peut être clos comme non reçu.');
            $this->exigerSite($user, $transfert->site_source_id, 'de départ');

            foreach ($this->lignesOrdonnees($transfert) as $ligne) {
                if ((int) $ligne->qte_expediee <= 0) {
                    continue;
                }
                $mouvement = $this->entrerOuConstaterPerte($transfert, $ligne, 0, $user, now()->toDateString());
                $ligne->update(['qte_recue' => 0, 'motif_ecart' => $motif, 'mouvement_entree_id' => $mouvement?->id]);
            }

            $transfert->update([
                'statut' => StatutTransfertStock::NON_RECU,
                'cloturee_non_recue_par' => $user->id,
                'cloturee_non_recue_at' => now(),
                'motif_non_recu' => $motif,
            ]);
            $this->journaliser($transfert, AuditEvent::STATUS_CHANGED, $user, 'cloture_non_recu', ['motif' => $motif]);

            return $transfert;
        });
    }

    // ── Annulation ────────────────────────────────────────────────────────────

    /** Annulation avec motif tant que le transfert n'est pas expédié (STK-030) ; réservations libérées. */
    public function annuler(TransfertStock $transfert, User $user, string $motif): TransfertStock
    {
        $this->exigerPermission($user, 'annuler');
        $motif = trim($motif);
        if ($motif === '') {
            throw ValidationException::withMessages(['motif' => 'Le motif de l’annulation est obligatoire.']);
        }

        return DB::transaction(function () use ($transfert, $user, $motif) {
            $transfert = $this->verrouiller($transfert, $user);
            if (! $transfert->estDemande() && ! $transfert->estValide()) {
                throw ValidationException::withMessages(['transfert' => 'Un transfert expédié ne peut plus être annulé.']);
            }
            $this->exigerSite($user, $transfert->site_source_id, 'de départ');

            foreach ($this->lignesOrdonnees($transfert) as $ligne) {
                StockReservationService::liberer(TransfertStockLigne::class, $ligne->id, $transfert->site_source_id, $transfert->organization_id);
            }

            $transfert->update([
                'statut' => StatutTransfertStock::ANNULE,
                'annulee_par' => $user->id,
                'annulee_at' => now(),
                'motif_annulation' => $motif,
            ]);
            $this->journaliser($transfert, AuditEvent::CANCELLED, $user, 'annulation', ['motif' => $motif]);

            return $transfert;
        });
    }

    // ── Lecture ───────────────────────────────────────────────────────────────

    /**
     * Actions que l'utilisateur peut mener sur ce transfert (affichage des boutons) : mêmes contrôles
     * que les écritures, hors stock disponible, revérifié à l'exécution.
     *
     * @return array<string, bool>
     */
    public function actionsPossibles(TransfertStock $transfert, User $user): array
    {
        $source = $this->couvre($user, $transfert->site_source_id);
        $peut = fn (string $action) => $user->checkPermissionTo(self::PERMISSIONS[$action]);

        return [
            'modifier' => $transfert->estDemande() && $source && $peut('modifier'),
            'valider' => $transfert->estDemande() && $source && $peut('valider'),
            'expedier' => $transfert->estValide() && $source && $peut('expedier'),
            'receptionner' => $transfert->estExpedie() && $this->couvre($user, $transfert->site_destination_id) && $peut('receptionner'),
            'cloturer' => $transfert->estExpedie() && $source && $peut('cloturer'),
            'annuler' => ($transfert->estDemande() || $transfert->estValide()) && $source && $peut('annuler'),
        ];
    }

    /**
     * L'utilisateur est-il rattaché à ce site, ou agit-il sur toutes les agences (administrateur,
     * superviseur) ? Un utilisateur rattaché à aucun site ne couvre rien.
     */
    public function couvre(User $user, string $siteId): bool
    {
        return $user->agitSurToutesLesAgences() || $this->perimetre->assignedSiteIds($user)->contains($siteId);
    }

    /** Sites d'où l'utilisateur peut demander un transfert ; null = tous les sites de l'organisation. */
    public function sitesEcriture(User $user): ?array
    {
        return $user->agitSurToutesLesAgences() ? null : $this->perimetre->assignedSiteIds($user)->values()->all();
    }

    /**
     * Un produit se transfère s'il est géré en stock et n'est pas fabriqué : les produits
     * fabriqués circulent par les transferts logistiques, qui portent les commissions (ADR 0078) ;
     * le transfert de stock est réservé au matériel (ADR 0079, section 4).
     */
    public static function produitTransferable(?Produit $produit): bool
    {
        return $produit !== null
            && (bool) $produit->produitType?->gere_stock
            && $produit->produitType->code !== EligibiliteCommissionTransfert::TYPE_PRODUIT_ELIGIBLE;
    }

    // ── Interne ───────────────────────────────────────────────────────────────

    /**
     * Entrée de la quantité reçue au site destinataire, qui retire du transit toute la quantité
     * expédiée : l'écart est la perte. Une réception à 0 d'une variante valorisée laisse un mouvement
     * de 0 qui porte la perte ; sans valorisation, elle n'écrit rien.
     */
    private function entrerOuConstaterPerte(TransfertStock $transfert, TransfertStockLigne $ligne, int $recue, User $user, string $date): ?MouvementStock
    {
        $expediee = (int) $ligne->qte_expediee;
        if ($recue === 0 && ! ValorisationStockService::estOuverte($ligne->produit_variante_id)) {
            return null;
        }

        return MouvementStockService::appliquer(
            varianteId: $ligne->produit_variante_id,
            siteId: $transfert->site_destination_id,
            orgId: $transfert->organization_id,
            type: 'entree',
            quantite: $recue,
            sourceType: TransfertStockLigne::class,
            sourceId: $ligne->id,
            userId: $user->id,
            notes: null,
            date: $date,
            valorisation: ContexteValorisation::transfert(-$expediee),
        );
    }

    /**
     * Quantités saisies pour chaque ligne, entre 0 et le maximum de la ligne.
     *
     * @param  Collection<int, TransfertStockLigne>  $lignes
     * @param  array<string, mixed>  $quantites
     * @return array<string, int>
     */
    private function quantitesSaisies(Collection $lignes, array $quantites, callable $maximum, string $nature, string $reference): array
    {
        $saisies = [];
        $erreurs = [];
        foreach ($lignes as $ligne) {
            $valeur = $quantites[$ligne->id] ?? null;
            if ($valeur === null || $valeur === '' || ! is_numeric($valeur) || (int) $valeur != $valeur || (int) $valeur < 0) {
                $erreurs["quantites.{$ligne->id}"] = "Saisissez la quantité {$nature} (0 ou plus).";

                continue;
            }
            if ((int) $valeur > $maximum($ligne)) {
                $erreurs["quantites.{$ligne->id}"] = "La quantité {$nature} ne peut pas dépasser la quantité {$reference} ({$maximum($ligne)}).";

                continue;
            }
            $saisies[$ligne->id] = (int) $valeur;
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        return $saisies;
    }

    /** @return array<string, mixed> en-tête validé : deux sites actifs de l'organisation, source dans le périmètre */
    private function entete(User $user, array $data): array
    {
        if ($data['site_source_id'] === $data['site_destination_id']) {
            throw ValidationException::withMessages(['site_destination_id' => 'Le site destinataire doit être différent du site de départ.']);
        }
        $sites = Site::where('organization_id', $user->organization_id)
            ->whereIn('id', [$data['site_source_id'], $data['site_destination_id']])
            ->get(['id', 'statut'])
            ->keyBy('id');
        foreach (['site_source_id' => 'de départ', 'site_destination_id' => 'destinataire'] as $champ => $libelle) {
            $site = $sites->get($data[$champ]);
            if ($site === null) {
                throw ValidationException::withMessages([$champ => "Le site {$libelle} est introuvable."]);
            }
            if ($site->statut !== SiteStatut::ACTIVE) {
                throw ValidationException::withMessages([$champ => "Le site {$libelle} n’est pas actif."]);
            }
        }
        $this->exigerSite($user, $data['site_source_id'], 'de départ', 'site_source_id');

        return [
            'site_source_id' => $data['site_source_id'],
            'site_destination_id' => $data['site_destination_id'],
            'observations' => $data['observations'] ?? null,
        ];
    }

    /** @return Collection<string, ProduitVariante> */
    private function variantesSaisies(string $organizationId, array $lignes): Collection
    {
        $ids = array_column($lignes, 'variante_id');
        $variantes = ProduitVariante::whereIn('id', $ids)
            ->whereHas('produit', fn ($q) => $q->where('organization_id', $organizationId))
            ->with('produit.produitType')
            ->get()
            ->keyBy('id');
        foreach ($lignes as $i => $ligne) {
            $variante = $variantes->get($ligne['variante_id']);
            if ($variante === null) {
                throw ValidationException::withMessages(["lignes.{$i}.variante_id" => 'Ce produit est introuvable.']);
            }
            if (! self::produitTransferable($variante->produit)) {
                throw ValidationException::withMessages(["lignes.{$i}.variante_id" => 'Ce produit ne se transfère pas par un transfert de stock : seuls les produits gérés en stock et non fabriqués le peuvent (les produits fabriqués passent par la logistique).']);
            }
        }

        return $variantes;
    }

    /** @param  Collection<string, ProduitVariante>  $variantes */
    private function creerLignes(TransfertStock $transfert, array $lignes, Collection $variantes): void
    {
        foreach ($lignes as $ligne) {
            TransfertStockLigne::create([
                'organization_id' => $transfert->organization_id,
                'transfert_stock_id' => $transfert->id,
                'produit_variante_id' => $ligne['variante_id'],
                'libelle_snapshot' => SortieStockService::libelleVariante($variantes->get($ligne['variante_id'])),
                'qte_demandee' => (int) $ligne['quantite'],
            ]);
        }
    }

    private function verrouiller(TransfertStock $transfert, User $user): TransfertStock
    {
        return TransfertStock::whereKey($transfert->id)
            ->where('organization_id', $user->organization_id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Lignes dans un ordre stable (identifiant de variante) : deux étapes concurrentes qui partagent
     * des variantes prennent les verrous de stock dans le même ordre.
     *
     * @return Collection<int, TransfertStockLigne>
     */
    private function lignesOrdonnees(TransfertStock $transfert): Collection
    {
        $transfert->load('lignes', 'siteSource:id,nom', 'siteDestination:id,nom');
        $lignes = $transfert->lignes->sortBy('produit_variante_id')->values();
        foreach ($lignes as $ligne) {
            VarianteStock::lockOuCreer($ligne->produit_variante_id, $transfert->site_source_id, $transfert->organization_id);
        }

        return $lignes;
    }

    private function exigerPermission(User $user, string $action): void
    {
        if (! $user->checkPermissionTo(self::PERMISSIONS[$action])) {
            throw ValidationException::withMessages(['permission' => 'Votre rôle n’a pas la permission de mener cette action sur les transferts de stock.']);
        }
    }

    private function exigerStatut(TransfertStock $transfert, StatutTransfertStock $attendu, string $message): void
    {
        if ($transfert->statut !== $attendu) {
            throw ValidationException::withMessages(['transfert' => $message]);
        }
    }

    private function exigerSite(User $user, string $siteId, string $libelle, string $champ = 'site'): void
    {
        if (! $this->couvre($user, $siteId)) {
            throw ValidationException::withMessages([$champ => "Le site {$libelle} n’est pas dans votre périmètre : vous n’y êtes pas rattaché."]);
        }
    }

    private function exigerSitesActifs(TransfertStock $transfert): void
    {
        $inactif = Site::whereIn('id', [$transfert->site_source_id, $transfert->site_destination_id])
            ->get(['id', 'statut'])
            ->first(fn (Site $s) => $s->statut !== SiteStatut::ACTIVE);
        if ($inactif !== null) {
            throw ValidationException::withMessages(['site' => 'Un des deux sites du transfert n’est plus actif.']);
        }
    }

    private function journaliser(TransfertStock $transfert, AuditEvent $evenement, User $user, string $action, array $details = []): void
    {
        $this->audit->record($transfert, $evenement, $user, null, ['statut' => $transfert->statut?->value] + $details, ['action' => $action]);
    }
}
