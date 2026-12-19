<?php

namespace App\Services;

use App\Enums\StatutCommission;
use App\Enums\StatutDepense;
use App\Enums\StatutFichePaiement;
use App\Enums\StatutPeriodePaiement;
use App\Enums\TypeLignePaiement;
use App\Enums\TypePeriodePaiement;
use App\Models\CommissionCibleType;
use App\Models\CommissionEnveloppePart;
use App\Models\CommissionLogistiquePart;
use App\Models\Depense;
use App\Models\Livreur;
use App\Models\PaieLigne;
use App\Models\PaiementFiche;
use App\Models\PaiementFicheLigne;
use App\Models\PaiementPeriode;
use App\Models\PaieVariable;
use App\Models\Parrain;
use App\Models\Prestataire;
use App\Models\Proprietaire;
use App\Models\Site;
use App\Models\SortieStock;
use App\Models\SortieStockRetour;
use App\Services\Commission\AgencePayeuseCommissionService;
use App\Services\Commission\FicheSiteResponsableService;
use App\Services\Comptabilite\ReportRetenuesService;
use App\Services\Stock\RetenuesSortiesStockService;
use App\Support\Fiches\BeneficiaireFiche;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PeriodeCalculatorService
{
    /** @var Collection<string, true> sources ("type:id") déjà portées par une fiche figée */
    private Collection $lignesFigees;

    /** @var Collection<string, Collection<int, PaiementFiche>> fiches figées par "type:bénéficiaire" */
    private Collection $figeesParBeneficiaire;

    /** @var Collection<int, string> fiches ouvertes de la période en cours de recalcul */
    private Collection $ficheIdsEnRecalcul;

    /** @var list<array{attributs: array<string, mixed>, lignes: Collection<int, array<string, mixed>>, report: float}> */
    private array $fichesPrevues = [];

    public function calculer(PaiementPeriode $periode): array
    {
        $resultat = $this->recalculerFiches($periode);

        // Des commissions déjà validées (ex. propriétaire/site/consultant, validées à la
        // génération) peuvent rendre la période complète dès son calcul.
        app(PeriodeValidationService::class)->validerSiComplete($periode->refresh());

        return $resultat;
    }

    /**
     * Recalcule les fiches sans validation automatique : la réouverture d'une période validée
     * l'appelle dans sa propre transaction (PeriodeValidationService::rouvrirSiDesynchronisee).
     *
     * Seules les fiches ouvertes dont le contenu change sont remplacées : leur pièce « fiche
     * validée » est contrepassée, puis elles sont recréées. Une fiche identique est conservée avec
     * sa pièce. Sans cette comparaison, chaque commission arrivée dans une période en cours
     * contrepassait et recomptabilisait toutes les fiches de la période (incident du 12/11/2026 :
     * 310 000 paires de pièces en un mois, base de production presque pleine).
     *
     * @return array{nb_fiches: int}
     */
    public function recalculerFiches(PaiementPeriode $periode, ?string $motifContrepassation = null): array
    {
        if ($periode->isValidee() || $periode->isCloturee()) {
            throw new \LogicException('Impossible de recalculer une période validée ou clôturée.');
        }

        $nbFiches = 0;
        $hash = $this->signatureSource($periode);

        DB::transaction(function () use ($periode, $hash, $motifContrepassation, &$nbFiches) {
            // ADR 0010 : une fiche figée (paiement reçu, même partiel, ou déduction reportée)
            // n'est jamais supprimée ni recréée — seules les fiches encore ouvertes sont
            // recalculées.
            $fiches = $periode->fiches()->with('lignes')->get();
            $figees = $fiches->filter(fn (PaiementFiche $f) => $f->estFigee());
            $ouvertes = $fiches->reject(fn (PaiementFiche $f) => $f->estFigee());

            $this->ficheIdsEnRecalcul = $ouvertes->pluck('id');
            $this->fichesPrevues = [];
            $this->lignesFigees = $figees->flatMap(fn (PaiementFiche $f) => $f->lignes)
                ->mapWithKeys(fn (PaiementFicheLigne $l) => ["{$l->source_type}:{$l->source_id}" => true]);
            $this->figeesParBeneficiaire = $figees->groupBy(fn (PaiementFiche $f) => "{$f->beneficiaire_type}:{$f->beneficiaire_id}");

            $nbFiches = $figees->count() + match ($periode->type) {
                TypePeriodePaiement::LIVREUR => $this->calculerLivreurs($periode),
                TypePeriodePaiement::PROPRIETAIRE => $this->calculerProprietaires($periode),
                TypePeriodePaiement::SALARIE => $this->calculerSalaries($periode),
                TypePeriodePaiement::SITE => $this->calculerSites($periode),
                TypePeriodePaiement::CONSULTANT => $this->calculerConsultants($periode),
                TypePeriodePaiement::PARRAIN => $this->calculerParrains($periode),
            };

            $this->appliquerFichesPrevues($periode, $ouvertes, $motifContrepassation ?? "Recalcul de la période {$periode->reference}");

            // Le hash/horodatage sont enregistrés même à 0 fiche : sans données source, on ne
            // veut pas retenter le calcul à chaque ouverture de la page (cf. needsRecalcul()).
            $periode->update([
                'statut' => $nbFiches > 0 ? StatutPeriodePaiement::CALCULEE : $periode->statut,
                'calcul_hash' => $hash,
                'calculated_at' => now(),
            ]);
        });

        return ['nb_fiches' => $nbFiches];
    }

    /**
     * Conserve les fiches ouvertes identiques à leur calcul, remplace les autres. Les fiches
     * remplacées sont supprimées avant la création des nouvelles (unicité période/bénéficiaire/
     * rang) ; forceDelete() car la contrainte d'unicité inclut les fiches supprimées en douceur.
     *
     * @param  Collection<int, PaiementFiche>  $ouvertes
     */
    private function appliquerFichesPrevues(PaiementPeriode $periode, Collection $ouvertes, string $motifContrepassation): void
    {
        $ouvertesParBeneficiaire = $ouvertes->groupBy(fn (PaiementFiche $f) => "{$f->beneficiaire_type}:{$f->beneficiaire_id}");
        $conservees = [];
        $aCreer = [];

        foreach ($this->fichesPrevues as $prevue) {
            $existantes = $ouvertesParBeneficiaire->get("{$prevue['attributs']['beneficiaire_type']}:{$prevue['attributs']['beneficiaire_id']}", collect());

            if ($existantes->count() === 1 && $this->signatureFiche($existantes->first()) === $this->signaturePrevue($prevue)) {
                $conservees[] = $existantes->first()->id;

                continue;
            }

            $aCreer[] = $prevue;
        }

        $aRemplacer = $ouvertes->reject(fn (PaiementFiche $f) => in_array($f->id, $conservees, true));
        if ($aRemplacer->isNotEmpty()) {
            app(PeriodeValidationService::class)->contrepasserPiecesFiches($periode, $aRemplacer->pluck('id'), $motifContrepassation);
            $aRemplacer->each(fn (PaiementFiche $f) => $f->forceDelete());
        }

        foreach ($aCreer as $prevue) {
            $fiche = PaiementFiche::create([
                ...$prevue['attributs'],
                'reference' => $this->genererReferenceFiche($periode),
                'montant_paye' => 0,
            ]);

            $fiche->lignes()->createMany($prevue['lignes']->toArray());

            // Posé après les lignes : une fiche portant un report est figée, ses lignes aussi.
            if ($prevue['report'] > 0) {
                $fiche->update(['report_a_deduire' => $prevue['report']]);
            }
        }

        $this->fichesPrevues = [];
    }

    /** @param  array{attributs: array<string, mixed>, lignes: Collection<int, array<string, mixed>>, report: float}  $prevue */
    private function signaturePrevue(array $prevue): string
    {
        $a = $prevue['attributs'];

        return $this->signature(
            [$a['beneficiaire_nom'], $a['rang'], $a['fiche_origine_id'], $a['site_id'], $a['site_rattachement_id'],
                $a['montant_brut'], $a['total_deductions'], $a['montant_net'], $a['statut'], $prevue['report']],
            $prevue['lignes']->map(fn (array $l) => [
                $l['source_type'], $l['source_id'], $l['type_ligne'], $l['libelle'], $l['montant'], $l['ordre'],
            ]),
        );
    }

    private function signatureFiche(PaiementFiche $fiche): string
    {
        return $this->signature(
            [$fiche->beneficiaire_nom, $fiche->rang, $fiche->fiche_origine_id, $fiche->site_id, $fiche->site_rattachement_id,
                $fiche->montant_brut, $fiche->total_deductions, $fiche->montant_net, $fiche->statut?->value, (float) $fiche->report_a_deduire],
            $fiche->lignes->map(fn (PaiementFicheLigne $l) => [
                $l->source_type, $l->source_id, $l->type_ligne?->value, $l->libelle, $l->montant, $l->ordre,
            ]),
        );
    }

    /**
     * Montants arrondis au centime (colonnes decimal:2), lignes triées par ordre puis source.
     *
     * @param  list<mixed>  $entete
     * @param  Collection<int, list<mixed>>  $lignes
     */
    private function signature(array $entete, Collection $lignes): string
    {
        $normaliser = fn (array $valeurs) => array_map(
            fn ($v) => is_numeric($v) ? round((float) $v, 2) : $v,
            $valeurs,
        );

        return md5(json_encode([
            $normaliser($entete),
            $lignes->map($normaliser)
                ->sortBy(fn (array $l) => sprintf('%05d|%s|%s', (int) $l[5], $l[0], $l[1]))
                ->values()
                ->all(),
        ]));
    }

    /**
     * Calcule (ou recalcule) la période uniquement si nécessaire : fiches jamais générées, ou
     * données source (commissions/dépenses/paie) modifiées depuis le dernier calcul. Pensée
     * pour être appelée à chaque ouverture de la page détail sans jamais déclencher de recalcul
     * superflu ni de doublons (le calcul lui-même est idempotent, cf. `calculer()`).
     *
     * @return array{recalcule: bool, nb_fiches: int}
     */
    public function calculerSiNecessaire(PaiementPeriode $periode): array
    {
        if (! $this->needsRecalcul($periode)) {
            return ['recalcule' => false, 'nb_fiches' => $periode->fiches()->count()];
        }

        $result = $this->calculer($periode);

        return ['recalcule' => true, 'nb_fiches' => $result['nb_fiches']];
    }

    /**
     * Point d'entrée appelé dès qu'une donnée impactante change (commission créée/ajustée,
     * dépense validée...) : recalcule immédiatement toute période de l'org couvrant cette date,
     * sans attendre qu'un utilisateur rouvre la page détail. Sans effet si aucune période
     * n'existe encore sur cette fenêtre, et sans risque de doublon/surcoût : `calculerSiNecessaire`
     * ne relance `calculer()` que si le hash source a réellement changé, et jamais sur une
     * période validée/clôturée (cf. needsRecalcul).
     */
    /**
     * Commissions (vente + logistique) qui entreraient dans cette période au calcul mais ne
     * figurent sur aucune de ses fiches — typiquement générées après la validation (une
     * commande encaissée tard mais datée dans la période) : les fiches d'une période validée
     * sont figées (cf. needsRecalcul), ces commissions n'y sont donc jamais payées. Même
     * périmètre que calculerLivreurs()/calculerProprietaires() ; sans objet pour les autres types.
     *
     * @return array{nombre: int, montant: float}
     */
    public function commissionsHorsFiches(PaiementPeriode $periode): array
    {
        // [type de part vente, cible d'enveloppe imposée, type logistique, colonne logistique] —
        // sites et consultants filtrent aussi sur la cible de l'enveloppe (comme calculerSites()/
        // calculerConsultants()) et n'ont pas de commission logistique.
        [$typeVente, $cible, $typeLogistique, $colonneLogistique] = match ($periode->type) {
            TypePeriodePaiement::LIVREUR => [CommissionEnveloppePart::TYPE_LIVREUR, null, 'livreur', 'livreur_id'],
            TypePeriodePaiement::PROPRIETAIRE => [CommissionEnveloppePart::TYPE_PROPRIETAIRE, null, 'proprietaire', 'proprietaire_id'],
            TypePeriodePaiement::SITE => [CommissionEnveloppePart::TYPE_SITE, CommissionCibleType::CODE_SITE, null, null],
            TypePeriodePaiement::CONSULTANT => [CommissionEnveloppePart::TYPE_PRESTATAIRE, CommissionCibleType::CODE_CONSULTANT, null, null],
            TypePeriodePaiement::PARRAIN => [CommissionEnveloppePart::TYPE_PARRAIN, null, null, null],
            default => [null, null, null, null],
        };

        if ($typeVente === null) {
            return ['nombre' => 0, 'montant' => 0.0];
        }

        $orgId = $periode->organization_id;
        $exclus = [StatutCommission::ANNULEE->value, StatutCommission::PAYE->value];

        $surFiches = PaiementFicheLigne::whereIn('fiche_id', $periode->fiches()->select('id'))
            ->get(['source_type', 'source_id'])
            ->map(fn (PaiementFicheLigne $l) => "{$l->source_type}:{$l->source_id}")
            ->flip();

        $vente = CommissionEnveloppePart::where('beneficiaire_type', $typeVente)
            ->whereNotIn('statut', $exclus)
            ->whereHas('enveloppe', fn ($q) => $q->where('organization_id', $orgId)
                ->when($cible, fn ($q) => $q->where('cible_type', $cible))
                ->whereBetween('earned_at', [$periode->date_debut, $periode->date_fin]))
            ->get()
            ->reject(fn (CommissionEnveloppePart $p) => $surFiches->has(CommissionEnveloppePart::class.":{$p->id}"));

        $logistique = $typeLogistique === null ? collect() : CommissionLogistiquePart::where('type_beneficiaire', $typeLogistique)
            ->whereNotNull($colonneLogistique)
            ->whereNotIn('statut', $exclus)
            ->whereHas('commission', fn ($q) => $q->where('organization_id', $orgId))
            ->whereBetween('earned_at', [$periode->date_debut, $periode->date_fin])
            ->get()
            ->reject(fn (CommissionLogistiquePart $p) => $surFiches->has(CommissionLogistiquePart::class.":{$p->id}"));

        $parts = $vente->concat($logistique);

        return [
            'nombre' => $parts->count(),
            'montant' => round((float) $parts->sum(fn ($p) => $p->montant_a_payer), 2),
        ];
    }

    /**
     * Dépenses validées après la validation de la période, à retenir sur la fiche d'un de ses
     * bénéficiaires mais absentes de toute fiche (ADR 0008 révisé le 03/11/2026). Seuls les
     * bénéficiaires ayant déjà une fiche dans la période comptent : le recalcul ne crée de fiche
     * qu'à partir des commissions, une dépense seule n'y figurerait jamais. La borne `validated_at`
     * (quand elle est connue) évite de rouvrir deux fois pour la même dépense.
     */
    public function depensesHorsFiches(PaiementPeriode $periode): int
    {
        $types = match ($periode->type) {
            TypePeriodePaiement::LIVREUR => ['livreur'],
            TypePeriodePaiement::PROPRIETAIRE => ['proprietaire', 'vehicule'],
            TypePeriodePaiement::SITE => [CommissionEnveloppePart::TYPE_SITE],
            TypePeriodePaiement::CONSULTANT => [CommissionEnveloppePart::TYPE_PRESTATAIRE],
            TypePeriodePaiement::PARRAIN => [CommissionEnveloppePart::TYPE_PARRAIN],
            default => [],
        };

        $fiches = $periode->fiches()->get(['id', 'beneficiaire_id']);
        if ($types === [] || $fiches->isEmpty()) {
            return 0;
        }

        $beneficiaires = $fiches->pluck('beneficiaire_id')->flip();
        $surFiches = PaiementFicheLigne::whereIn('fiche_id', $fiches->pluck('id'))
            ->where('source_type', Depense::class)
            ->pluck('source_id')
            ->flip();

        return Depense::where('organization_id', $periode->organization_id)
            ->where('statut', StatutDepense::VALIDE)
            ->whereIn('beneficiaire_type', $types)
            ->whereNotNull('beneficiaire_id')
            ->whereBetween('date_depense', [$periode->date_debut, $periode->date_fin])
            ->when($periode->validated_at, fn ($q, $validee) => $q->where('updated_at', '>=', $validee))
            ->with('vehiculeBeneficiaire:id,proprietaire_id')
            ->get()
            ->reject(fn (Depense $d) => $surFiches->has($d->id))
            ->filter(fn (Depense $d) => $beneficiaires->has(
                $d->beneficiaire_type === 'vehicule' ? $d->vehiculeBeneficiaire?->proprietaire_id : $d->beneficiaire_id,
            ))
            ->count();
    }

    // DateTimeInterface : les appelants passent indifféremment Carbon\Carbon ou
    // Illuminate\Support\Carbon (un typage strict faisait échouer l'appel du générateur).
    public function recalculerPeriodesConcernees(string $organizationId, \DateTimeInterface $date): void
    {
        $this->traiterPeriodesPourDates($organizationId, collect([$date]));
    }

    /**
     * Pour chaque période couvrant l'une de ces dates : réouverture si des commissions sont
     * arrivées après sa validation, recalcul si nécessaire, puis validation automatique si
     * toutes ses commissions sont validées (cf. PeriodeValidationService::validerSiComplete).
     *
     * @param  Collection<int, mixed>  $dates
     */
    public function traiterPeriodesPourDates(string $organizationId, Collection $dates, bool $strict = false): void
    {
        $jours = $dates->map(fn ($d) => Carbon::parse($d)->toDateString())->unique()->values();
        if ($jours->isEmpty()) {
            return;
        }

        $periodes = PaiementPeriode::where('organization_id', $organizationId)
            ->where(function ($q) use ($jours) {
                foreach ($jours as $jour) {
                    $q->orWhere(fn ($w) => $w->whereDate('date_debut', '<=', $jour)->whereDate('date_fin', '>=', $jour));
                }
            })
            ->get();

        $validation = app(PeriodeValidationService::class);

        foreach ($periodes as $periode) {
            $validation->rouvrirSiDesynchronisee($periode, $strict);
            $this->calculerSiNecessaire($periode->refresh());
            $validation->validerSiComplete($periode->refresh());

            // Mode strict (PARRAIN-023) : une période restée validée sur des fiches périmées
            // ferait payer d'anciens montants — refus, l'appelant annule toute l'opération.
            if ($strict && $validation->estDesynchronisee($periode->refresh())) {
                throw new \RuntimeException("les fiches de la période {$periode->reference} n'ont pas pu être mises à jour.");
            }
        }
    }

    /**
     * Une période validée/clôturée n'est jamais recalculée automatiquement (les montants sont
     * figés) : seul un recalcul manuel explicite pourrait le faire, et `calculer()` l'interdit
     * de toute façon tant qu'elle n'a pas été repassée en brouillon.
     */
    public function needsRecalcul(PaiementPeriode $periode): bool
    {
        if (! $periode->peutEtreCalculee()) {
            return false;
        }

        if ($periode->calculated_at === null) {
            return true;
        }

        return $periode->calcul_hash !== $this->signatureSource($periode);
    }

    /**
     * Empreinte légère des données source dont dépend le calcul de la période, sans jamais
     * charger les lignes en mémoire. On combine un comptage/somme des montants réellement dus
     * (COALESCE montant_actuel/montant_net) à la dernière modification : la somme seule
     * suffirait à détecter un ajustement, mais `updated_at` couvre aussi les cas où un montant
     * ajusté reviendrait par coïncidence à sa valeur théorique d'origine.
     */
    private function signatureSource(PaiementPeriode $periode): string
    {
        $orgId = $periode->organization_id;

        if ($periode->type === TypePeriodePaiement::SALARIE) {
            $paieLignes = PaieLigne::whereHas('periode', function ($q) use ($orgId, $periode) {
                $q->where('organization_id', $orgId)
                    ->whereYear('created_at', $periode->date_debut->year)
                    ->whereMonth('created_at', $periode->date_debut->month);
            })->selectRaw('COUNT(*) as n, SUM(net) as s, MAX(updated_at) as m')->first();

            $paieVariables = PaieVariable::whereHas('ligne.periode', function ($q) use ($orgId, $periode) {
                $q->where('organization_id', $orgId)
                    ->whereYear('created_at', $periode->date_debut->year)
                    ->whereMonth('created_at', $periode->date_debut->month);
            })->selectRaw('COUNT(*) as n, SUM(montant) as s, MAX(updated_at) as m')->first();

            return md5(json_encode([$paieLignes, $paieVariables]));
        }

        $type = match ($periode->type) {
            TypePeriodePaiement::LIVREUR => 'livreur',
            TypePeriodePaiement::SITE => CommissionEnveloppePart::TYPE_SITE,
            TypePeriodePaiement::CONSULTANT => CommissionEnveloppePart::TYPE_PRESTATAIRE,
            TypePeriodePaiement::PARRAIN => CommissionEnveloppePart::TYPE_PARRAIN,
            default => 'proprietaire',
        };

        $commPartsQuery = CommissionEnveloppePart::where('beneficiaire_type', $type)
            ->whereHas('enveloppe', function ($q) use ($orgId, $periode) {
                $q->where('organization_id', $orgId)
                    ->whereBetween('earned_at', [$periode->date_debut, $periode->date_fin]);
                // beneficiaire_type=prestataire pourrait un jour recouvrir un autre usage que
                // "consultant" — la cible de l'enveloppe seule distingue les deux, même
                // convention que site (cf. CommissionSiteController).
                if ($periode->type === TypePeriodePaiement::SITE) {
                    $q->where('cible_type', CommissionCibleType::CODE_SITE);
                } elseif ($periode->type === TypePeriodePaiement::CONSULTANT) {
                    $q->where('cible_type', CommissionCibleType::CODE_CONSULTANT);
                }
            });
        $commParts = $commPartsQuery
            ->selectRaw('COUNT(*) as n, SUM(COALESCE(montant_actuel, montant_net)) as s, MAX(updated_at) as m')->first();

        // Ni un site ni un consultant n'ont jamais de commission logistique (transfert), au même
        // titre qu'un gérant de dépôt n'en avait jamais — cf. calculerSites()/calculerConsultants().
        $logParts = in_array($periode->type, [TypePeriodePaiement::SITE, TypePeriodePaiement::CONSULTANT, TypePeriodePaiement::PARRAIN], true)
            ? null
            : CommissionLogistiquePart::where('type_beneficiaire', $type)
                ->whereNotNull("{$type}_id")
                ->whereHas('commission', fn ($q) => $q->where('organization_id', $orgId))
                ->whereBetween('earned_at', [$periode->date_debut, $periode->date_fin])
                ->selectRaw('COUNT(*) as n, SUM(COALESCE(montant_actuel, montant_net)) as s, MAX(updated_at) as m')->first();

        $depenses = Depense::where('organization_id', $orgId)
            ->where('statut', StatutDepense::VALIDE)
            ->where('beneficiaire_type', $type)
            ->whereNotNull('beneficiaire_id')
            ->whereBetween('date_depense', [$periode->date_debut, $periode->date_fin])
            ->selectRaw('COUNT(*) as n, SUM(montant) as s, MAX(updated_at) as m')->first();

        $depensesVehicule = null;
        if ($periode->type === TypePeriodePaiement::PROPRIETAIRE) {
            $depensesVehicule = Depense::where('organization_id', $orgId)
                ->where('statut', StatutDepense::VALIDE)
                ->where('beneficiaire_type', 'vehicule')
                ->whereNotNull('beneficiaire_id')
                ->whereBetween('date_depense', [$periode->date_debut, $periode->date_fin])
                ->selectRaw('COUNT(*) as n, SUM(montant) as s, MAX(updated_at) as m')->first();
        }

        // Retenues des bons de sortie (ADR 0079) : prises en compte seulement quand il y en a, pour
        // ne pas changer l'empreinte des périodes existantes (sinon toutes seraient recalculées).
        // Empreinte de détection de changement, sans usage de sécurité.
        $sorties = $periode->type === TypePeriodePaiement::PROPRIETAIRE
            ? app(RetenuesSortiesStockService::class)->empreinte($periode)
            : [];
        if (collect($sorties)->contains(fn (?array $e) => (int) ($e['n'] ?? 0) > 0)) {
            return hash('xxh128', json_encode([$commParts, $logParts, $depenses, $depensesVehicule, $sorties]));
        }

        return md5(json_encode([$commParts, $logParts, $depenses, $depensesVehicule]));
    }

    private function calculerLivreurs(PaiementPeriode $periode): int
    {
        $orgId = $periode->organization_id;

        $commParts = CommissionEnveloppePart::where('beneficiaire_type', CommissionEnveloppePart::TYPE_LIVREUR)
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->whereHas('enveloppe', fn ($q) => $q->where('organization_id', $orgId)
                ->whereBetween('earned_at', [$periode->date_debut, $periode->date_fin]))
            ->with(['enveloppe.source.vehicule'])
            ->get()
            ->groupBy('beneficiaire_id');

        $logParts = CommissionLogistiquePart::where('type_beneficiaire', 'livreur')
            ->whereNotNull('livreur_id')
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->whereHas('commission', fn ($q) => $q->where('organization_id', $orgId))
            ->whereBetween('earned_at', [$periode->date_debut, $periode->date_fin])
            ->with(['commission.transfert.vehicule', 'livreur'])
            ->get()
            ->groupBy('livreur_id');

        $depenses = Depense::where('organization_id', $orgId)
            ->where('statut', StatutDepense::VALIDE)
            ->where('beneficiaire_type', 'livreur')
            ->whereNotNull('beneficiaire_id')
            ->whereBetween('date_depense', [$periode->date_debut, $periode->date_fin])
            ->with('depenseType')
            ->get()
            ->groupBy('beneficiaire_id');

        $livreurIds = $commParts->keys()->merge($logParts->keys())->unique();

        $count = 0;

        foreach ($livreurIds as $livreurId) {
            $livreur = Livreur::find($livreurId);
            if (! $livreur) {
                continue;
            }

            $ordre = 1;
            $lignes = collect();
            $montantParSite = [];

            foreach ($commParts->get($livreurId, collect()) as $part) {
                // Cf. calculerLivreurs() : une part déjà intégralement versée ne doit
                // plus jamais réapparaître dans une fiche.
                if ($part->isPaye()) {
                    continue;
                }
                $ref = $part->enveloppe->source?->reference ?? '—';
                $montant = $part->montant_a_payer;
                $lignes->push([
                    'source_type' => CommissionEnveloppePart::class,
                    'source_id' => $part->id,
                    'type_ligne' => TypeLignePaiement::COMMISSION_VENTE->value,
                    'libelle' => 'Commission vente '.$ref,
                    'montant' => $montant,
                    'ordre' => $ordre++,
                ]);
                $this->accumulerSite($montantParSite, $part->enveloppe->siteResponsableId(), $montant);
            }

            foreach ($logParts->get($livreurId, collect()) as $part) {
                if ($part->isPaye()) {
                    continue;
                }
                $ref = $part->commission->transfert->reference ?? '—';
                $montant = $part->montant_a_payer;
                $lignes->push([
                    'source_type' => CommissionLogistiquePart::class,
                    'source_id' => $part->id,
                    'type_ligne' => TypeLignePaiement::COMMISSION_LOGISTIQUE->value,
                    'libelle' => 'Commission logistique '.$ref,
                    'montant' => $montant,
                    'ordre' => $ordre++,
                ]);
                $site = $part->commission->transfert ? CommissionLogistiqueService::resolveSiteResponsable($part->commission->transfert) : null;
                $this->accumulerSite($montantParSite, $site, $montant);
            }

            foreach ($depenses->get($livreurId, collect()) as $dep) {
                $lignes->push([
                    'source_type' => Depense::class,
                    'source_id' => $dep->id,
                    'type_ligne' => TypeLignePaiement::DEPENSE->value,
                    'libelle' => $dep->depenseType?->libelle ?? 'Dépense',
                    'montant' => -(float) $dep->montant,
                    'ordre' => $ordre++,
                ]);
            }

            if ($lignes->isEmpty()) {
                continue;
            }

            if ($this->prevoirFiche($periode, 'livreur', $livreurId, $livreur->libelleAffichage(), $this->resolveSitePrincipal($montantParSite), $lignes)) {
                $count++;
            }
        }

        return $count;
    }

    private function calculerProprietaires(PaiementPeriode $periode): int
    {
        $orgId = $periode->organization_id;

        $commParts = CommissionEnveloppePart::where('beneficiaire_type', CommissionEnveloppePart::TYPE_PROPRIETAIRE)
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->whereHas('enveloppe', fn ($q) => $q->where('organization_id', $orgId)
                ->whereBetween('earned_at', [$periode->date_debut, $periode->date_fin]))
            ->with(['enveloppe.source.vehicule'])
            ->get()
            ->groupBy('beneficiaire_id');

        $logParts = CommissionLogistiquePart::where('type_beneficiaire', 'proprietaire')
            ->whereNotNull('proprietaire_id')
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->whereHas('commission', fn ($q) => $q->where('organization_id', $orgId))
            ->whereBetween('earned_at', [$periode->date_debut, $periode->date_fin])
            ->with(['commission.transfert.vehicule', 'proprietaire'])
            ->get()
            ->groupBy('proprietaire_id');

        $depensesProprietaire = Depense::where('organization_id', $orgId)
            ->where('statut', StatutDepense::VALIDE)
            ->where('beneficiaire_type', 'proprietaire')
            ->whereNotNull('beneficiaire_id')
            ->whereBetween('date_depense', [$periode->date_debut, $periode->date_fin])
            ->with('depenseType')
            ->get()
            ->groupBy('beneficiaire_id');

        $depensesVehicule = Depense::where('organization_id', $orgId)
            ->where('statut', StatutDepense::VALIDE)
            ->where('beneficiaire_type', 'vehicule')
            ->whereNotNull('beneficiaire_id')
            ->whereBetween('date_depense', [$periode->date_debut, $periode->date_fin])
            ->with(['vehiculeBeneficiaire', 'depenseType'])
            ->get()
            ->groupBy(fn ($d) => $d->vehiculeBeneficiaire?->proprietaire_id);

        // Retenues des bons de sortie (ADR 0079, STK-060 à STK-064) : P-HF, un propriétaire qui n'a
        // qu'une retenue en attente reçoit quand même sa fiche.
        $retenues = app(RetenuesSortiesStockService::class)->pourPeriode($periode)->groupBy('proprietaire_id');
        // Retours d'une pièce dont la retenue est déjà figée : compensés sur cette période (STK-065).
        $retoursSorties = app(RetenuesSortiesStockService::class)->retoursACompenser($periode)->groupBy('sortie.proprietaire_id');

        $proprietaireIds = $commParts->keys()->merge($logParts->keys())->merge($retenues->keys())->merge($retoursSorties->keys())->unique();

        $count = 0;

        foreach ($proprietaireIds as $proprietaireId) {
            $proprietaire = Proprietaire::find($proprietaireId);
            if (! $proprietaire) {
                continue;
            }

            $ordre = 1;
            $lignes = collect();
            $montantParSite = [];

            foreach ($commParts->get($proprietaireId, collect()) as $part) {
                if ($part->isPaye()) {
                    continue;
                }
                $ref = $part->enveloppe->source?->reference ?? '—';
                $montant = $part->montant_a_payer;
                $lignes->push([
                    'source_type' => CommissionEnveloppePart::class,
                    'source_id' => $part->id,
                    'type_ligne' => TypeLignePaiement::COMMISSION_VENTE->value,
                    'libelle' => 'Commission vente '.$ref,
                    'montant' => $montant,
                    'ordre' => $ordre++,
                ]);
                $this->accumulerSite($montantParSite, $part->enveloppe->siteResponsableId(), $montant);
            }

            foreach ($logParts->get($proprietaireId, collect()) as $part) {
                if ($part->isPaye()) {
                    continue;
                }
                $ref = $part->commission->transfert->reference ?? '—';
                $montant = $part->montant_a_payer;
                $lignes->push([
                    'source_type' => CommissionLogistiquePart::class,
                    'source_id' => $part->id,
                    'type_ligne' => TypeLignePaiement::COMMISSION_LOGISTIQUE->value,
                    'libelle' => 'Commission logistique '.$ref,
                    'montant' => $montant,
                    'ordre' => $ordre++,
                ]);
                $site = $part->commission->transfert ? CommissionLogistiqueService::resolveSiteResponsable($part->commission->transfert) : null;
                $this->accumulerSite($montantParSite, $site, $montant);
            }

            foreach ($depensesProprietaire->get($proprietaireId, collect()) as $dep) {
                $lignes->push([
                    'source_type' => Depense::class,
                    'source_id' => $dep->id,
                    'type_ligne' => TypeLignePaiement::DEPENSE->value,
                    'libelle' => $dep->depenseType?->libelle ?? 'Dépense',
                    'montant' => -(float) $dep->montant,
                    'ordre' => $ordre++,
                ]);
            }

            foreach ($depensesVehicule->get($proprietaireId, collect()) as $dep) {
                $lignes->push([
                    'source_type' => Depense::class,
                    'source_id' => $dep->id,
                    'type_ligne' => TypeLignePaiement::DEPENSE->value,
                    'libelle' => $dep->depenseType?->libelle ?? 'Dépense véhicule',
                    'montant' => -(float) $dep->montant,
                    'ordre' => $ordre++,
                ]);
            }

            $siteRetenue = null;
            foreach ($retenues->get($proprietaireId, collect()) as $sortie) {
                $montant = app(RetenuesSortiesStockService::class)->montantRetenu($sortie);
                if ($montant <= 0) {
                    continue;
                }
                $lignes->push([
                    'source_type' => SortieStock::class,
                    'source_id' => $sortie->id,
                    'type_ligne' => TypeLignePaiement::SORTIE_STOCK->value,
                    'libelle' => "Sortie {$sortie->numero} — {$sortie->vehicule_immatriculation}",
                    'montant' => -$montant,
                    'ordre' => $ordre++,
                ]);
                $siteRetenue ??= $sortie->vehicule?->site_id;
            }

            foreach ($retoursSorties->get($proprietaireId, collect()) as $retour) {
                $lignes->push([
                    'source_type' => SortieStockRetour::class,
                    'source_id' => $retour->id,
                    'type_ligne' => TypeLignePaiement::SORTIE_STOCK_RETOUR->value,
                    'libelle' => "Retour sortie {$retour->sortie->numero} — {$retour->sortie->vehicule_immatriculation}",
                    'montant' => (float) $retour->montant,
                    'ordre' => $ordre++,
                ]);
                $siteRetenue ??= $retour->sortie->vehicule?->site_id;
            }

            if ($lignes->isEmpty()) {
                continue;
            }

            if ($this->prevoirFiche($periode, 'proprietaire', $proprietaireId, $proprietaire->nom_complet, $this->resolveSitePrincipal($montantParSite) ?? $siteRetenue, $lignes)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Mirroring calculerLivreurs() : pas de CommissionLogistiquePart (un site n'a jamais de
     * commission logistique), filtré par cible_type=site sur l'enveloppe pour rester cohérent
     * même si beneficiaire_type=site n'est aujourd'hui utilisé par aucun autre mécanisme. Le
     * bénéficiaire de la fiche EST le site (jamais un employé/gérant) : il est aussi son agence de
     * rattachement — pas besoin de resolveSitePrincipal()/accumulerSite() ici. L'agence qui paie
     * vient de la politique de paiement (ADR 0061).
     */
    private function calculerSites(PaiementPeriode $periode): int
    {
        $orgId = $periode->organization_id;

        $commParts = CommissionEnveloppePart::where('beneficiaire_type', CommissionEnveloppePart::TYPE_SITE)
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->whereHas('enveloppe', fn ($q) => $q->where('organization_id', $orgId)
                ->where('cible_type', CommissionCibleType::CODE_SITE)
                ->whereBetween('earned_at', [$periode->date_debut, $periode->date_fin]))
            ->with(['enveloppe.source'])
            ->get()
            ->groupBy('beneficiaire_id');

        $depenses = Depense::where('organization_id', $orgId)
            ->where('statut', StatutDepense::VALIDE)
            ->where('beneficiaire_type', CommissionEnveloppePart::TYPE_SITE)
            ->whereNotNull('beneficiaire_id')
            ->whereBetween('date_depense', [$periode->date_debut, $periode->date_fin])
            ->with('depenseType')
            ->get()
            ->groupBy('beneficiaire_id');

        $siteIds = $commParts->keys();

        $count = 0;

        foreach ($siteIds as $siteId) {
            $site = Site::find($siteId);
            if (! $site) {
                continue;
            }

            $ordre = 1;
            $lignes = collect();

            foreach ($commParts->get($siteId, collect()) as $part) {
                if ($part->isPaye()) {
                    continue;
                }
                $ref = $part->enveloppe->source?->reference ?? '—';
                $lignes->push([
                    'source_type' => CommissionEnveloppePart::class,
                    'source_id' => $part->id,
                    'type_ligne' => TypeLignePaiement::COMMISSION_VENTE->value,
                    'libelle' => 'Commission site '.$ref,
                    'montant' => $part->montant_a_payer,
                    'ordre' => $ordre++,
                ]);
            }

            foreach ($depenses->get($siteId, collect()) as $dep) {
                $lignes->push([
                    'source_type' => Depense::class,
                    'source_id' => $dep->id,
                    'type_ligne' => TypeLignePaiement::DEPENSE->value,
                    'libelle' => $dep->depenseType?->libelle ?? 'Dépense',
                    'montant' => -(float) $dep->montant,
                    'ordre' => $ordre++,
                ]);
            }

            if ($lignes->isEmpty()) {
                continue;
            }

            if ($this->prevoirFiche($periode, CommissionEnveloppePart::TYPE_SITE, $siteId, $site->nom, $siteId, $lignes)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Mirroring calculerSites() : le bénéficiaire de la fiche EST le prestataire désigné au
     * moment de chaque commission (snapshotté, jamais recalculé rétroactivement si le consultant
     * courant change depuis) — filtré par cible_type=consultant sur l'enveloppe pour rester
     * cohérent même si beneficiaire_type=prestataire venait à couvrir un autre usage un jour. Un
     * consultant n'est rattaché à aucun site (désignation au niveau organisation, cf.
     * CommissionConsultantAffectation) : aucune agence de rattachement, l'agence qui paie vient de
     * la politique de paiement (ADR 0061), à défaut la trésorerie principale au décaissement.
     */
    private function calculerConsultants(PaiementPeriode $periode): int
    {
        $orgId = $periode->organization_id;

        $commParts = CommissionEnveloppePart::where('beneficiaire_type', CommissionEnveloppePart::TYPE_PRESTATAIRE)
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->whereHas('enveloppe', fn ($q) => $q->where('organization_id', $orgId)
                ->where('cible_type', CommissionCibleType::CODE_CONSULTANT)
                ->whereBetween('earned_at', [$periode->date_debut, $periode->date_fin]))
            ->with(['enveloppe.source'])
            ->get()
            ->groupBy('beneficiaire_id');

        $depenses = Depense::where('organization_id', $orgId)
            ->where('statut', StatutDepense::VALIDE)
            ->where('beneficiaire_type', CommissionEnveloppePart::TYPE_PRESTATAIRE)
            ->whereNotNull('beneficiaire_id')
            ->whereBetween('date_depense', [$periode->date_debut, $periode->date_fin])
            ->with('depenseType')
            ->get()
            ->groupBy('beneficiaire_id');

        $prestataireIds = $commParts->keys();

        $count = 0;

        foreach ($prestataireIds as $prestataireId) {
            $prestataire = Prestataire::find($prestataireId);
            if (! $prestataire) {
                continue;
            }

            $ordre = 1;
            $lignes = collect();

            foreach ($commParts->get($prestataireId, collect()) as $part) {
                if ($part->isPaye()) {
                    continue;
                }
                $ref = $part->enveloppe->source?->reference ?? '—';
                $lignes->push([
                    'source_type' => CommissionEnveloppePart::class,
                    'source_id' => $part->id,
                    'type_ligne' => TypeLignePaiement::COMMISSION_VENTE->value,
                    'libelle' => 'Commission consultant '.$ref,
                    'montant' => $part->montant_a_payer,
                    'ordre' => $ordre++,
                ]);
            }

            foreach ($depenses->get($prestataireId, collect()) as $dep) {
                $lignes->push([
                    'source_type' => Depense::class,
                    'source_id' => $dep->id,
                    'type_ligne' => TypeLignePaiement::DEPENSE->value,
                    'libelle' => $dep->depenseType?->libelle ?? 'Dépense',
                    'montant' => -(float) $dep->montant,
                    'ordre' => $ordre++,
                ]);
            }

            if ($lignes->isEmpty()) {
                continue;
            }

            if ($this->prevoirFiche($periode, CommissionEnveloppePart::TYPE_PRESTATAIRE, $prestataireId, $prestataire->nom_complet ?? $prestataire->reference, null, $lignes)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Fiches des parrains (ADR 0035) : leurs parts sortent de l'enveloppe de l'équipe de livraison,
     * jamais d'une commission logistique legacy. Les dépenses validées imputées au parrain sur la
     * quinzaine y sont déduites (PARRAIN-026), comme sur la fiche du livreur. Agence de paiement =
     * site du véhicule (ADR 0020), comme le livreur dont il partage l'enveloppe.
     */
    private function calculerParrains(PaiementPeriode $periode): int
    {
        $orgId = $periode->organization_id;

        $commParts = CommissionEnveloppePart::where('beneficiaire_type', CommissionEnveloppePart::TYPE_PARRAIN)
            ->where('statut', '!=', StatutCommission::ANNULEE->value)
            ->whereHas('enveloppe', fn ($q) => $q->where('organization_id', $orgId)
                ->whereBetween('earned_at', [$periode->date_debut, $periode->date_fin]))
            ->with(['enveloppe.source.vehicule'])
            ->get()
            ->groupBy('beneficiaire_id');

        $depenses = Depense::where('organization_id', $orgId)
            ->where('statut', StatutDepense::VALIDE)
            ->where('beneficiaire_type', CommissionEnveloppePart::TYPE_PARRAIN)
            ->whereNotNull('beneficiaire_id')
            ->whereBetween('date_depense', [$periode->date_debut, $periode->date_fin])
            ->with('depenseType')
            ->get()
            ->groupBy('beneficiaire_id');

        $count = 0;

        foreach ($commParts as $parrainId => $parts) {
            $parrain = Parrain::with('personne')->find($parrainId);
            if (! $parrain) {
                continue;
            }

            $ordre = 1;
            $lignes = collect();
            $montantParSite = [];

            foreach ($parts as $part) {
                if ($part->isPaye()) {
                    continue;
                }
                $ref = $part->enveloppe->source?->reference ?? '—';
                $montant = $part->montant_a_payer;
                $lignes->push([
                    'source_type' => CommissionEnveloppePart::class,
                    'source_id' => $part->id,
                    'type_ligne' => TypeLignePaiement::COMMISSION_VENTE->value,
                    'libelle' => 'Commission parrain '.$ref,
                    'montant' => $montant,
                    'ordre' => $ordre++,
                ]);
                $this->accumulerSite($montantParSite, $part->enveloppe->siteResponsableId(), $montant);
            }

            foreach ($depenses->get($parrainId, collect()) as $dep) {
                $lignes->push([
                    'source_type' => Depense::class,
                    'source_id' => $dep->id,
                    'type_ligne' => TypeLignePaiement::DEPENSE->value,
                    'libelle' => $dep->depenseType?->libelle ?? 'Dépense',
                    'montant' => -(float) $dep->montant,
                    'ordre' => $ordre++,
                ]);
            }

            if ($lignes->isEmpty()) {
                continue;
            }

            if ($this->prevoirFiche($periode, CommissionEnveloppePart::TYPE_PARRAIN, $parrainId, BeneficiaireFiche::nomParrain($parrain), $this->resolveSitePrincipal($montantParSite), $lignes)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Une seule fiche par salarié (index unique), même si plusieurs paies ont été créées le même mois :
     * deux quinzaines (ADR 0073) ou deux mois. Cette période est recalculée avec celles des commissions
     * et des dépenses : une erreur ici les bloquerait aussi.
     */
    private function calculerSalaries(PaiementPeriode $periode): int
    {
        $orgId = $periode->organization_id;

        $paieLines = PaieLigne::whereHas('periode', function ($q) use ($orgId, $periode) {
            $q->where('organization_id', $orgId)
                ->whereYear('created_at', $periode->date_debut->year)
                ->whereMonth('created_at', $periode->date_debut->month);
        })
            ->with(['employe', 'variables', 'periode'])
            ->get();

        $count = 0;

        foreach ($paieLines->filter(fn (PaieLigne $l) => $l->employe !== null)->groupBy('employe_id') as $paies) {
            $employe = $paies->first()->employe;
            $lignesData = $paies
                ->sortBy(fn (PaieLigne $l) => $l->periode->periode()->rang())
                ->flatMap(fn (PaieLigne $l) => $this->lignesDeFicheSalarie($l, $paies->count() > 1))
                ->values()
                ->map(fn (array $ligne, int $i) => [...$ligne, 'ordre' => $i + 1]);

            if ($this->prevoirFiche($periode, 'salarie', $employe->id, $employe->nom_complet, $employe->site_id, $lignesData)) {
                $count++;
            }
        }

        return $count;
    }

    /** @return list<array<string, mixed>> */
    private function lignesDeFicheSalarie(PaieLigne $ligne, bool $plusieursPaies): array
    {
        $lignes = [[
            'source_type' => PaieLigne::class,
            'source_id' => $ligne->id,
            'type_ligne' => TypeLignePaiement::SALAIRE->value,
            'libelle' => 'Salaire de base'.($plusieursPaies ? " — {$ligne->periode->labelPeriode()}" : ''),
            'montant' => (float) $ligne->salaire_base,
        ]];

        $deduits = ReportRetenuesService::montantsDeduits($ligne);

        foreach ($ligne->variables as $variable) {
            $typeLigne = match ($variable->type?->value) {
                'prime' => TypeLignePaiement::PRIME->value,
                'avance' => TypeLignePaiement::AVANCE->value,
                'retenue' => TypeLignePaiement::RETENUE->value,
                'autre_gain' => TypeLignePaiement::PRIME->value,
                default => TypeLignePaiement::AJUSTEMENT->value,
            };
            $isDeduction = $variable->type?->estDeduction() ?? false;
            $lignes[] = [
                'source_type' => PaieVariable::class,
                'source_id' => $variable->id,
                'type_ligne' => $typeLigne,
                'libelle' => $variable->libelle,
                'montant' => $isDeduction ? -$deduits[$variable->id] : (float) $variable->montant,
            ];
        }

        return $lignes;
    }

    /** @param  array<string, float>  $montantParSite */
    private function accumulerSite(array &$montantParSite, ?string $siteId, float $montant): void
    {
        if ($siteId === null || $montant <= 0) {
            return;
        }

        $montantParSite[$siteId] = ($montantParSite[$siteId] ?? 0.0) + $montant;
    }

    /**
     * Agence de rattachement de la fiche d'un livreur, propriétaire ou parrain : le site actuel de
     * chaque véhicule (CommissionEnveloppe::siteResponsableId()), le site majoritaire en montant
     * départageant un bénéficiaire passé sur deux véhicules d'agences différentes. Règle unique :
     * FicheSiteResponsableService, qui réaligne aussi les fiches non payées quand un véhicule
     * change de site.
     *
     * @param  array<string, float>  $montantParSite
     */
    private function resolveSitePrincipal(array $montantParSite): ?string
    {
        return FicheSiteResponsableService::sitePrincipal($montantParSite);
    }

    /**
     * Prévoit la fiche ouverte d'un bénéficiaire (ADR 0010), créée ou conservée ensuite par
     * appliquerFichesPrevues(). $siteId est son agence de rattachement ;
     * l'agence qui paie suit la politique de l'organisation (AgencePayeuseCommissionService, ADR 0061). Les lignes déjà portées par une de
     * ses fiches figées sont écartées ; s'il en reste, elles vont sur une fiche de rang
     * suivant (fiche complémentaire), rattachée à la fiche d'origine. Les déductions reportées
     * encore en attente pour ce bénéficiaire y sont imputées. Un solde négatif sur une fiche
     * complémentaire (ou portant un report) est à son tour reporté, jamais perdu.
     *
     * @return bool true si une fiche est prévue
     */
    private function prevoirFiche(PaiementPeriode $periode, string $type, string $beneficiaireId, string $nom, ?string $siteId, $lignes): bool
    {
        $lignes = collect($lignes)
            ->reject(fn (array $l) => $this->lignesFigees->has("{$l['source_type']}:{$l['source_id']}"))
            ->values();

        if ($lignes->isEmpty()) {
            return false;
        }

        $reports = $this->reportsEnAttente($periode->organization_id, $type, $beneficiaireId);
        $ordre = (int) $lignes->max('ordre') + 1;
        foreach ($reports as $ficheReport) {
            $lignes->push([
                'source_type' => PaiementFiche::class,
                'source_id' => $ficheReport->id,
                'type_ligne' => TypeLignePaiement::REPORT->value,
                'libelle' => "Report de la fiche {$ficheReport->reference}",
                'montant' => -(float) $ficheReport->report_a_deduire,
                'ordre' => $ordre++,
            ]);
        }

        $figees = $this->figeesParBeneficiaire->get("{$type}:{$beneficiaireId}", collect());
        $estComplement = $figees->isNotEmpty();

        ['brut' => $brut, 'deductions' => $deductions] = TypeLignePaiement::totaux($lignes);
        $net = $brut - $deductions;
        $aReporter = $net < 0 && ($estComplement || $reports->isNotEmpty()) ? round(-$net, 2) : 0.0;

        $this->fichesPrevues[] = ['attributs' => [
            'organization_id' => $periode->organization_id,
            'periode_id' => $periode->id,
            'beneficiaire_type' => $type,
            'beneficiaire_id' => $beneficiaireId,
            'beneficiaire_nom' => $nom,
            'rang' => $estComplement ? (int) $figees->max('rang') + 1 : 1,
            'fiche_origine_id' => $estComplement ? $figees->sortBy('rang')->first()->id : null,
            'site_id' => in_array($type, AgencePayeuseCommissionService::TYPES, true)
                ? app(AgencePayeuseCommissionService::class)->sitePayeur($periode->organization_id, $type, $siteId)
                : $siteId,
            'site_rattachement_id' => $siteId,
            'montant_brut' => $brut,
            'total_deductions' => $deductions,
            'montant_net' => max(0, $net),
            // Rien à payer quand tout le solde est reporté sur la fiche suivante.
            'statut' => $aReporter > 0 ? StatutFichePaiement::PAYE->value : StatutFichePaiement::A_PAYER->value,
        ], 'lignes' => $lignes, 'report' => $aReporter];

        return true;
    }

    /**
     * Déductions reportées par des fiches du bénéficiaire et pas encore imputées : une
     * imputation est une ligne REPORT pointant la fiche d'origine ; une imputation par une fiche
     * ouverte en cours de recalcul ne compte pas (la fiche est reconstruite ou reprend la même
     * ligne).
     *
     * @return Collection<int, PaiementFiche>
     */
    private function reportsEnAttente(string $organizationId, string $type, string $beneficiaireId): Collection
    {
        return PaiementFiche::where('organization_id', $organizationId)
            ->where('beneficiaire_type', $type)
            ->where('beneficiaire_id', $beneficiaireId)
            ->where('report_a_deduire', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('paiement_fiche_lignes')
                ->where('paiement_fiche_lignes.source_type', PaiementFiche::class)
                ->whereColumn('paiement_fiche_lignes.source_id', 'paiement_fiches.id')
                ->whereNotIn('paiement_fiche_lignes.fiche_id', $this->ficheIdsEnRecalcul))
            ->orderBy('created_at')
            ->get();
    }

    /** Numéro suivant le plus grand déjà utilisé : les fiches figées conservent le leur. */
    private function genererReferenceFiche(PaiementPeriode $periode): string
    {
        $prefixe = 'FICHE-'.$periode->reference.'-';
        $max = PaiementFiche::withTrashed()
            ->where('periode_id', $periode->id)
            ->pluck('reference')
            ->map(fn (string $ref) => str_starts_with($ref, $prefixe) ? (int) substr($ref, strlen($prefixe)) : 0)
            ->max() ?? 0;

        return $prefixe.str_pad($max + 1, 4, '0', STR_PAD_LEFT);
    }
}
