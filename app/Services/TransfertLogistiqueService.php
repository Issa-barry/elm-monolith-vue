<?php

namespace App\Services;

use App\Enums\StatutTransfert;
use App\Models\EquipeLivraison;
use App\Models\Parametre;
use App\Models\ProduitVariante;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\User;
use App\Services\Logistique\ClotureTransfertService;
use App\Services\Logistique\ControleChargeTransfertService;
use App\Services\Logistique\SurplusReceptionService;
use App\Services\Logistique\TracabiliteEtapesTransfert;
use App\Services\Logistique\TransportTransfertService;
use App\Services\Stock\JournalEcartsService;
use App\Services\Stock\PertesChargementService;
use App\Services\Stock\RegularisationEcartsService;
use App\Support\Commission\EligibiliteCommissionTransfert;
use App\Support\Logistique\SaisieEcartsApi;
use App\Support\Stock\Ecarts\EcartQualifie;
use App\Support\Stock\Ecarts\EtapeEcart;
use App\Support\Stock\Ecarts\ReferenceEcart;
use App\Support\Stock\Ecarts\SaisieEcarts;
use App\Support\Stock\SaisieQuantites;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransfertLogistiqueService
{
    public const MESSAGE_DESTINATION_CHANGEE = 'La destination de ce transfert a changé : la réception n\'a pas été enregistrée. Actualisez la page.';

    /** Départ refusé quand rien n'est chargé (ECLOG-015) ; repris à l'identique par la fenêtre de chargement. */
    public const MESSAGE_AUCUNE_MARCHANDISE_CHARGEE = 'Aucune marchandise n\'a été chargée. Vous ne pouvez pas valider le départ de ce transfert. Si aucun produit ne doit être transféré, veuillez annuler le transfert.';

    /**
     * Workflow : BROUILLON → CHARGEMENT → TRANSIT → RECEPTION → CLOTURE (TRANSIT → RETOURNE quand
     * toute la marchandise revient au site source, cf. TransfertRetourService). La clôture est toujours
     * automatique (cf. ClotureTransfertService).
     *
     * Saisie et transition sont enregistrées ensemble ou pas du tout (ADR 0074) : une étape refusée
     * ne laisse aucune quantité, et une saisie concurrente ne remplace jamais celle qui est validée.
     *
     * @param  ?StatutTransfert  $statutAttendu  statut vu par l'appelant : l'étape est refusée s'il a changé entre-temps, au lieu de valider l'étape suivante à la place
     * @param  ?array<int, array<string, mixed>>  $saisie  quantités saisies à l'écran, exigées pour chaque ligne au chargement et à la réception ; null quand elles ont déjà été enregistrées par l'API
     * @param  ?string  $destinationAttendueId  destination vue par l'appelant : la réception est refusée si elle a changé entre-temps (ADR 0077)
     * @param  ?User  $receptionnaire  auteur de la réception : ses droits sont revérifiés sous verrou, sur la destination en cours (ADR 0077)
     * @param  ?array<int, array<string, mixed>>  $ecarts  motif des écarts (un seul par ligne) envoyé par l'API avec la validation (ADR 0081, ECLOG-012) : `id`, `ecarts[]`, `quantite_excedent`, `commentaire_excedent` par ligne ; l'écran web l'envoie dans la saisie
     * @param  bool  $viaApi  appel d'une application : un écart sans `ecarts[]` est l'ancien format, tracé ou refusé selon le contrôle strict (ADR 0081, lot 6)
     * @param  ?string  $commentaire  commentaire général facultatif du chargement ou de la réception, écrit dans sa trace d'activité
     *
     * @throws ValidationException si le statut ou la destination a changé, si la saisie est incomplète ou si les pré-conditions ne sont pas satisfaites
     */
    public static function avancerStatut(
        TransfertLogistique $transfert,
        ?StatutTransfert $statutAttendu = null,
        ?array $saisie = null,
        ?string $destinationAttendueId = null,
        ?User $receptionnaire = null,
        ?array $ecarts = null,
        bool $viaApi = false,
        ?string $commentaire = null,
    ): TransfertLogistique {
        $resultat = DB::transaction(function () use ($transfert, $statutAttendu, $saisie, $destinationAttendueId, $receptionnaire, $ecarts, $viaApi, $commentaire) {
            // Relecture sous verrou (ADR 0029) : un retour concurrent (TransfertRetourService) et
            // une double soumission de la même étape se sérialisent. Le statut, les lignes et les
            // quantités retournées contrôlés ci-dessous sont ceux écrits par l'opération précédente.
            $transfert = TransfertLogistique::whereKey($transfert->id)->lockForUpdate()->firstOrFail();

            if ($statutAttendu !== null && $transfert->statut !== $statutAttendu) {
                SaisieQuantites::refuser(SaisieQuantites::MESSAGE_ETAPE_CHANGEE);
            }

            $suivant = match ($transfert->statut) {
                StatutTransfert::BROUILLON => StatutTransfert::CHARGEMENT,
                StatutTransfert::CHARGEMENT => StatutTransfert::TRANSIT,
                StatutTransfert::TRANSIT => StatutTransfert::RECEPTION,
                default => null,
            };

            if ($suivant === null) {
                return $transfert;
            }

            if ($suivant === StatutTransfert::RECEPTION) {
                self::verifierReceptionnaire($transfert, $destinationAttendueId, $receptionnaire);
            }

            if ($saisie !== null) {
                self::enregistrerSaisie($transfert, $saisie);
            }

            // Avant les motifs : inutile de qualifier l'écart d'un départ impossible.
            if ($suivant === StatutTransfert::TRANSIT) {
                self::exigerMarchandiseChargee($transfert);
            }

            $etape = match ($suivant) {
                StatutTransfert::TRANSIT => EtapeEcart::CHARGEMENT_TRANSFERT,
                StatutTransfert::RECEPTION => EtapeEcart::RECEPTION_TRANSFERT,
                default => null,
            };
            $qualifies = $etape !== null ? self::qualifierEcarts($transfert, $etape, [...($ecarts ?? []), ...($saisie ?? [])], $viaApi) : [];

            // Pertes déclarées au chargement : contrôlées contre le disponible avec le chargé (ECLOG-008).
            self::validerPreconditions($transfert, $suivant, PertesChargementService::quantitesParLigne($qualifies));

            $updates = ['statut' => $suivant->value];
            $controleCharge = null;

            // L'équipe du véhicule charge le transfert depuis son application : elle est rattachée au
            // plus tard ici, si le transfert a été enregistré sans elle.
            if ($suivant === StatutTransfert::CHARGEMENT && $transfert->equipe_livraison_id === null) {
                $updates['equipe_livraison_id'] = EquipeLivraison::idPourVehicule($transfert->vehicule_id);
            }

            // Départ réel enregistré quand le camion part (TRANSIT)
            if ($suivant === StatutTransfert::TRANSIT) {
                $updates['date_depart_reelle'] = now()->toDateString();
                // TRL-010 : l'équipe qui part est celle qui recevra la commission, même si l'équipe du
                // véhicule change ou est supprimée ensuite.
                $equipeId = EquipeLivraison::idPourVehicule($transfert->vehicule_id);
                if ($equipeId !== null) {
                    $updates['equipe_livraison_id'] = $equipeId;
                    $updates['equipe_figee_at'] = now();
                }
                // TRL-017 : poids, volume et résultat du contrôle figés au départ (mode flotte).
                $controleCharge = app(ControleChargeTransfertService::class)->controleDepart($transfert)?->toArray();
                if ($controleCharge !== null) {
                    $updates['poids_depart_kg'] = $controleCharge['poids']['total'];
                    $updates['volume_depart_m3'] = $controleCharge['volume']['total'];
                    $updates['controle_charge'] = $controleCharge;
                }
            }

            // Arrivée réelle enregistrée à la RECEPTION. La première réception reste datée même si
            // celle-ci est invalidée puis ressaisie : elle interdit le changement de destination (ADR 0077).
            if ($suivant === StatutTransfert::RECEPTION) {
                $updates['date_arrivee_reelle'] = now()->toDateString();
                $updates['premiere_reception_at'] = $transfert->premiere_reception_at ?? now();
            }

            $transfert->update($updates);

            // Journal des écarts avant le signalement de réception, qui y lit l'excédent déclaré.
            if ($etape !== null) {
                self::journaliserEcarts($transfert, $etape, $qualifies, $receptionnaire?->id ?? Auth::id());
                // Historique du transfert : détail figé de l'étape, une seule fois (verrou ci-dessus).
                TracabiliteEtapesTransfert::tracer($transfert, $etape, $qualifies, $receptionnaire?->id ?? Auth::id(), $commentaire, $controleCharge);
            }

            // Sortie stock source : marchandises physiquement parties (TRANSIT)
            if ($suivant === StatutTransfert::TRANSIT) {
                MouvementStockService::enregistrerSortieSource($transfert);

                // Chargement validé — génère la commission logistique si le paramètre
                // organisation est CHARGEMENT_VALIDE (cf. CommissionTriggerService).
                // Sous RECEPTION_EFFECTUEE (défaut), n'a aucun effet : la génération
                // reste portée par la validation admin de la réception.
                CommissionTriggerService::onTransfertChargementValide($transfert);
            }

            // Entrée stock destination : marchandises reçues (RECEPTION)
            if ($suivant === StatutTransfert::RECEPTION) {
                MouvementStockService::enregistrerEntreeDestination($transfert);

                // Approbation admin non requise (réglage du SITE DESTINATION si dérogation
                // explicite, sinon repli sur le paramètre organisation — défaut = requise, cf.
                // Site::approbationReceptionObligatoireEffective()) : la réception vaut
                // directement accord, sans clic manuel "Approuver la réception". validated_by
                // reste null pour distinguer cette auto-approbation d'une décision humaine. Le
                // déclenchement réel de la commission suit ensuite exactement la même règle que
                // l'accord manuel (cf. CommissionTriggerService::onTransfertReceptionEffectuee(),
                // no-op sous CHARGEMENT_VALIDE puisque la commission existe déjà depuis le départ).
                //
                // Aucun produit Fabricable (ADR 0084, TRL-024) : sans écart, accord automatique quel que
                // soit le réglage, aucune commission n'étant en jeu ; avec écart, approbation manuelle.
                $sansFabricable = ! EligibiliteCommissionTransfert::contientProduitEligible($transfert);
                $accordAutomatique = $sansFabricable
                    ? ! self::aUnEcartDeReception($qualifies)
                    : ! self::approbationReceptionObligatoire($transfert);
                if ($accordAutomatique) {
                    $transfert->update([
                        'validation_reception' => 'accord',
                        'validated_by' => null,
                        'validated_at' => now(),
                        'cloture_automatique' => true,
                    ]);

                    CommissionTriggerService::onTransfertReceptionEffectuee($transfert);

                    TransfertActiviteService::log($transfert, $sansFabricable ? 'validation_admin_auto_sans_ecart' : 'validation_admin_auto');

                    // Accord automatique : les traitements de surplus proposés s'exécutent aussitôt,
                    // avec les droits du réceptionnaire (révision du 20/12/2026).
                    SurplusReceptionService::executerApresAccord($transfert, $receptionnaire ?? Auth::user());
                }

                // Signalement seulement (ADR 0032), envoyé après le commit : l'écart reste traité
                // manuellement, ni le stock ni la commission ne sont touchés.
                TransfertEcartReceptionService::signalerApresReception($transfert);

                // Sans effet tant que la réception n'est pas approuvée (ADR 0084, TRL-026).
                ClotureTransfertService::cloturerSiPossible($transfert);
            }

            return $transfert->fresh();
        });

        // Les appelants relisent l'instance qu'ils ont passée (statut, lignes) : elle reflète l'état
        // écrit sous verrou, comme avant que la transition ne travaille sur une copie verrouillée.
        $transfert->refresh();

        return $resultat;
    }

    /**
     * Réception relue sous le verrou du transfert (ADR 0077) : une redirection enregistrée entre
     * l'ouverture de la réception et sa validation la fait refuser, au lieu de faire entrer en stock
     * à la nouvelle destination une marchandise réceptionnée par l'ancienne. La destination vue par
     * l'appelant et les droits du réceptionnaire sont contrôlés sur la copie verrouillée.
     *
     * @throws ValidationException
     */
    public static function verifierReceptionnaire(TransfertLogistique $transfert, ?string $destinationAttendueId, ?User $receptionnaire): void
    {
        if ($destinationAttendueId !== null && $transfert->site_destination_id !== $destinationAttendueId) {
            SaisieQuantites::refuser(self::MESSAGE_DESTINATION_CHANGEE);
        }

        if ($receptionnaire !== null && ! $receptionnaire->can('validerReception', $transfert)) {
            SaisieQuantites::refuser(self::MESSAGE_DESTINATION_CHANGEE);
        }
    }

    /**
     * Enregistre la saisie de l'étape en cours, sous le verrou du transfert : quantité chargée au
     * CHARGEMENT, réception en TRANSIT, rien aux autres étapes. Une quantité chargée modifiée après
     * le départ fausserait la sortie de stock déjà passée et les quantités retournables (ADR 0029).
     * Le motif et le type d'une saisie précédente sont remplacés, jamais conservés.
     *
     * @param  array<int, array<string, mixed>>  $saisie
     */
    private static function enregistrerSaisie(TransfertLogistique $transfert, array $saisie): void
    {
        $chargement = $transfert->statut === StatutTransfert::CHARGEMENT;
        if (! $chargement && $transfert->statut !== StatutTransfert::TRANSIT) {
            return;
        }

        $transfert->load('lignes');
        $parLigne = $chargement
            ? SaisieQuantites::exiger($transfert->lignes, $saisie, 'quantite_chargee', 'quantite_recue', 'Toutes les lignes doivent avoir une quantité chargée renseignée.')
            : SaisieQuantites::exiger($transfert->lignes, $saisie, 'quantite_recue', 'quantite_chargee', 'Toutes les lignes doivent avoir une quantité reçue renseignée.');

        foreach ($transfert->lignes as $ligne) {
            $donnees = $parLigne->get($ligne->id);

            $ligne->update($chargement ? [
                'quantite_chargee' => $donnees['quantite_chargee'],
                'motif_ecart_chargement' => SaisieQuantites::motif($donnees['motif_ecart_chargement'] ?? null),
            ] : [
                'quantite_recue' => $donnees['quantite_recue'],
                'ecart_type' => $donnees['ecart_type'] ?? null,
                'ecart_motif' => SaisieQuantites::motif($donnees['ecart_motif'] ?? null),
            ]);
        }
    }

    /**
     * Un transfert ne part jamais vide (ADR 0081, ECLOG-015) : au moins une ligne chargée au-dessus de
     * zéro, sur le web comme par l'API. Le transfert reste en chargement, son annulation est toujours
     * un geste explicite. Une quantité absente est laissée aux pré-conditions, avec leur message.
     *
     * @throws ValidationException
     */
    private static function exigerMarchandiseChargee(TransfertLogistique $transfert): void
    {
        $quantites = $transfert->lignes()->pluck('quantite_chargee');

        if (! $quantites->containsStrict(null) && (int) $quantites->sum() === 0) {
            SaisieQuantites::refuser(self::MESSAGE_AUCUNE_MARCHANDISE_CHARGEE);
        }
    }

    /**
     * Qualifie l'écart de chaque ligne à la validation (ADR 0081), sous le verrou du transfert :
     * sens calculé, plafond chargé − revenu au site source à la réception (D3), un seul motif choisi
     * par écart (D8 révisée), surplus de réception saisi dans la quantité reçue ou déclaré à part par
     * une ancienne application (ECLOG-010), toujours hors stock. L'ancien motif libre
     * et l'ancien type déjà enregistrés sur la ligne (écran, brouillon de l'API) sont convertis quand
     * le motif n'est pas envoyé. Les colonnes d'écart reçoivent le sens calculé et le motif (JOURNAL-005).
     * Une quantité absente est laissée aux pré-conditions, qui la refusent avec leur message.
     *
     * @param  list<array<string, mixed>>  $envois  lignes envoyées (saisie de l'écran, motif envoyé par l'API)
     * @param  bool  $viaApi  un écart sans motif `ecarts[]` envoyé par une application est l'ancien format (SaisieEcartsApi)
     * @return array<string, EcartQualifie> indexés par ligne
     *
     * @throws ValidationException
     */
    private static function qualifierEcarts(TransfertLogistique $transfert, EtapeEcart $etape, array $envois, bool $viaApi = false): array
    {
        $transfert->load('lignes.variante.produit');
        $reception = $etape === EtapeEcart::RECEPTION_TRANSFERT;

        if ($transfert->lignes->contains(fn (TransfertLigne $l) => ($reception ? $l->quantite_recue : $l->quantite_chargee) === null)) {
            return [];
        }

        $parLigne = [];
        foreach ($envois as $envoi) {
            if (is_array($envoi) && isset($envoi['id'])) {
                $parLigne[$envoi['id']] = [...($parLigne[$envoi['id']] ?? []), ...$envoi];
            }
        }

        $erreurs = [];
        $ecarts = [];
        $ancienFormatRefuse = false;

        foreach ($transfert->lignes as $ligne) {
            $reference = $reception ? ReferenceEcart::receptionTransfert($ligne) : ReferenceEcart::chargementTransfert($ligne);
            if ($reference === null) {
                continue;
            }

            $saisie = (int) ($reception ? $ligne->quantite_recue : $ligne->quantite_chargee);
            if ($viaApi && ! is_array($parLigne[$ligne->id]['ecarts'] ?? null)
                && SaisieEcartsApi::controlerValidation($transfert, $ligne, $etape, self::nomArticle($ligne), $saisie - $reference->reference, $erreurs)) {
                $ancienFormatRefuse = true;

                continue;
            }

            $ecart = SaisieEcarts::qualifier(
                $etape,
                self::nomArticle($ligne),
                $reference,
                $reception ? $ligne->quantite_recue : $ligne->quantite_chargee,
                $parLigne[$ligne->id] ?? [],
                $reception ? $ligne->ecart_type?->value : null,
                $reception ? $ligne->ecart_motif : $ligne->motif_ecart_chargement,
                $erreurs,
            );

            if ($ecart !== null) {
                $ecarts[$ligne->id] = $ecart;
            }
        }

        if ($erreurs !== []) {
            throw ValidationException::withMessages(['statut' => $erreurs, ...($ancienFormatRefuse ? ['code' => [SaisieEcartsApi::CODE_APPLICATION_A_METTRE_A_JOUR]] : [])]);
        }

        foreach ($transfert->lignes as $ligne) {
            if (! isset($ecarts[$ligne->id])) {
                continue;
            }

            $donnees = $parLigne[$ligne->id] ?? [];
            $ligne->update($reception ? [
                // Surplus saisi dans la quantité reçue : seule la quantité plafonnée entre en stock,
                // le surplus est au journal comme excédent, hors stock (révision du 20/12/2026).
                'quantite_recue' => $ecarts[$ligne->id]->saisie,
                'ecart_type' => SaisieEcarts::type($ecarts[$ligne->id]),
                'ecart_motif' => SaisieEcarts::motif($ecarts[$ligne->id], $donnees, $ligne->ecart_motif),
            ] : [
                'motif_ecart_chargement' => SaisieEcarts::motif($ecarts[$ligne->id], $donnees, $ligne->motif_ecart_chargement),
            ]);
        }

        return $ecarts;
    }

    /**
     * Journal des écarts (ADR 0081, ECLOG-011), dans la transaction de l'étape : constat au site
     * source au chargement, à la destination à la réception.
     *
     * @param  array<string, EcartQualifie>  $ecarts
     */
    private static function journaliserEcarts(TransfertLogistique $transfert, EtapeEcart $etape, array $ecarts, ?string $auteurId): void
    {
        $reception = $etape === EtapeEcart::RECEPTION_TRANSFERT;

        foreach ($transfert->lignes as $ligne) {
            if (! isset($ecarts[$ligne->id])) {
                continue;
            }

            $saisie = JournalEcartsService::enregistrer($ecarts[$ligne->id], $ligne, $transfert, [
                'organization_id' => $transfert->organization_id,
                'produit_variante_id' => $ligne->variante_id,
                'site_id' => $reception ? $transfert->site_destination_id : $transfert->site_source_id,
                'site_origine_id' => $reception ? $transfert->site_source_id : null,
                'auteur_id' => $auteurId,
                'equipe_livraison_id' => $transfert->equipe_livraison_id,
                'vehicule_id' => $transfert->vehicule_id,
            ]);

            // Pertes du chargement sorties du stock du site source, jamais en négatif pour un
            // transfert (ECLOG-008) ; la réception ne sort rien (ECLOG-009).
            if (! $reception) {
                PertesChargementService::sortir($saisie, allowNegative: false);
            }
        }
    }

    /**
     * Renvoie une réception en livraison pour une nouvelle saisie (web et API), sous le verrou du
     * transfert : entrée à destination retirée, signalements retirés, saisies de réception passées
     * au statut remplacé (ADR 0081, JOURNAL-002). Les retours faits pendant la livraison restent acquis
     * (ADR 0029, A2) : la nouvelle réception est bornée à chargé − retourné. Refusée tant qu'une
     * régularisation avec mouvement, retour après la réception compris, n'est pas compensée (REGUL-006).
     *
     * @return bool false si le transfert n'est plus en réception (statut relu sous verrou)
     *
     * @throws ValidationException si une régularisation avec mouvement n'est pas compensée
     */
    public static function invaliderReception(TransfertLogistique $transfert, ?string $auteurId): bool
    {
        return DB::transaction(function () use ($transfert, $auteurId) {
            $verrouille = TransfertLogistique::whereKey($transfert->id)->lockForUpdate()->firstOrFail();
            if (! $verrouille->isReception()) {
                return false;
            }

            // REGUL-006 (tranché le 18/12/2026) : une régularisation avec mouvement, retour au site
            // source compris, se compense d'abord ; la réception n'est jamais invalidée par-dessus.
            RegularisationEcartsService::refuserInvalidationSiRegularisee($verrouille);

            MouvementStockService::supprimerEntreeDestination($verrouille);
            TransfertEcartReceptionService::retirerSignalements($verrouille);

            foreach ($verrouille->lignes()->get() as $ligne) {
                JournalEcartsService::remplacer($ligne, EtapeEcart::RECEPTION_TRANSFERT, $auteurId, 'Réception renvoyée en livraison');
            }

            // Quantités annulées figées avant la nouvelle saisie ; la réception annulée garde sa trace.
            TracabiliteEtapesTransfert::tracerInvalidation($verrouille, $auteurId, 'Réception renvoyée en livraison');

            $verrouille->update([
                'statut' => StatutTransfert::TRANSIT,
                // La première réception reste datée : plus aucun changement de destination (ADR 0077)
                'premiere_reception_at' => $verrouille->premiereReceptionAConserver(),
                'date_arrivee_reelle' => null,
                'validation_reception' => null,
                'validated_by' => null,
                'validated_at' => null,
                'validation_motif' => null,
                'cloture_automatique' => false,
            ]);

            return true;
        });
    }

    /** @param  array<string, EcartQualifie>  $ecarts */
    private static function aUnEcartDeReception(array $ecarts): bool
    {
        foreach ($ecarts as $ecart) {
            if ($ecart->ecart !== 0 || $ecart->excedent > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Résout si l'approbation admin de la réception est obligatoire pour CE transfert —
     * dérogation du site destination si explicitement configurée, sinon repli sur le paramètre
     * organisation (cf. Site::approbationReceptionObligatoireEffective()). `?? Parametre::...`
     * en filet de sécurité pur (site_destination_id ne devrait jamais être null à ce stade du
     * workflow, cf. checkChargement()), jamais un cas réellement atteint en pratique.
     */
    private static function approbationReceptionObligatoire(TransfertLogistique $transfert): bool
    {
        $transfert->loadMissing('siteDestination');

        return $transfert->siteDestination?->approbationReceptionObligatoireEffective()
            ?? Parametre::isApprobationReceptionLogistiqueObligatoire($transfert->organization_id);
    }

    /**
     * Annuler un transfert — autorisé uniquement en BROUILLON ou CHARGEMENT.
     * Silently no-op si le statut n'est pas éligible (la policy devrait déjà avoir bloqué).
     */
    public static function annuler(TransfertLogistique $transfert): TransfertLogistique
    {
        if (! $transfert->isAnnulable()) {
            return $transfert;
        }

        $transfert->update(['statut' => StatutTransfert::ANNULE->value]);

        return $transfert->fresh();
    }

    // ── Pré-conditions ────────────────────────────────────────────────────────

    /** @param  array<string, int>  $pertes  quantité perdue au chargement, par ligne (ECLOG-008) */
    public static function validerPreconditions(TransfertLogistique $transfert, StatutTransfert $cible, array $pertes = []): void
    {
        $errors = [];

        match ($cible) {
            StatutTransfert::CHARGEMENT => self::checkChargement($transfert, $errors),
            StatutTransfert::TRANSIT => self::checkTransit($transfert, $errors, $pertes),
            StatutTransfert::RECEPTION => self::checkReception($transfert, $errors),
            default => null,
        };

        if (! empty($errors)) {
            throw ValidationException::withMessages(['statut' => $errors]);
        }
    }

    /**
     * BROUILLON → CHARGEMENT : au moins une ligne et un transport complet (ADR 0084, TRL-007 à TRL-009).
     * En mode flotte, le véhicule n'est pas bloqué (surplus de réception non régularisé, ADR 0081 ;
     * retour de vente non réceptionné, ADR 0082).
     */
    private static function checkChargement(TransfertLogistique $t, array &$errors): void
    {
        $t->loadMissing('lignes');

        if ($t->lignes->isEmpty()) {
            $errors[] = 'Le transfert doit contenir au moins une ligne produit.';
        }

        $errors = [...$errors, ...TransportTransfertService::erreursDemarrage($t)];
    }

    /**
     * CHARGEMENT → TRANSIT : toutes les quantités chargées doivent être renseignées, puis
     * (uniquement si c'est le cas) tout écart motivé et chaque ligne vérifiée contre le stock
     * disponible du site source — cf. checkDisponibiliteStockSource().
     *
     * @param  array<string, int>  $pertes
     */
    private static function checkTransit(TransfertLogistique $t, array &$errors, array $pertes = []): void
    {
        $t->loadMissing('lignes.variante.produit');

        $manquantes = $t->lignes->filter(fn ($l) => $l->quantite_chargee === null);

        if ($manquantes->isNotEmpty()) {
            $errors[] = 'Toutes les lignes doivent avoir une quantité chargée renseignée.';

            return;
        }

        foreach ($t->lignes as $ligne) {
            $erreur = SaisieQuantites::erreurMotif(self::nomArticle($ligne), $ligne->ecart_chargement, $ligne->motif_ecart_chargement);
            if ($erreur !== null) {
                $errors[] = $erreur;
            }
        }

        self::checkDisponibiliteStockSource($t, $errors, $pertes);

        // Capacité à deux niveaux, sur les quantités réellement chargées (ADR 0084, TRL-017).
        $errors = [...$errors, ...app(ControleChargeTransfertService::class)->erreursDepart($t)];
    }

    private static function nomArticle(TransfertLigne $ligne): string
    {
        return $ligne->designation;
    }

    /**
     * Vérifie, ligne par ligne, que la quantité chargée ne dépasse pas le stock disponible du
     * site source — cf. verifierDisponibiliteLignes() ci-dessous, point d'entrée unique
     * réutilisé par TransfertLogistiqueController::store()/update() (création/modification,
     * 04/09/2026 — avant ce correctif, un transfert pouvait être créé avec une quantité
     * demandée supérieure au stock, le seul contrôle existant intervenait au chargement) ET ce
     * contrôle au chargement. Le stock a pu changer entre les deux étapes (autre transfert/vente
     * entre-temps) : chaque contrôle reste indispensable même si le précédent a déjà validé le
     * transfert à son étape.
     */
    private static function checkDisponibiliteStockSource(TransfertLogistique $t, array &$errors, array $pertes = []): void
    {
        $t->loadMissing('lignes');

        // Une perte déclarée au chargement sort aussi du stock du site source (ECLOG-008).
        $lignes = $t->lignes->map(fn ($l) => [
            'variante_id' => $l->variante_id,
            'quantite' => (int) $l->quantite_chargee + ($pertes[$l->id] ?? 0),
        ])->all();

        $avant = count($errors);
        self::verifierDisponibiliteLignes($t->site_source_id, $lignes, $errors);

        if ($pertes !== [] && count($errors) > $avant) {
            $errors[] = PertesChargementService::MESSAGE_DISPONIBILITE;
        }
    }

    /**
     * Cœur RÉUTILISABLE du contrôle de disponibilité — jamais dupliqué en logique dans les
     * contrôleurs. Vérifie que chaque ligne (variante_id => quantité) ne dépasse pas le stock
     * disponible du site source donné. Contrairement à l'équivalent côté vente
     * (CommandeVenteService::verifierDisponibiliteLignes()), AUCUN court-circuit
     * Parametre::isVentesAutoriseesSansStock() ici : ce paramètre est réservé au PDV et aux
     * commandes vente (décision produit du 23/08/2026), jamais aux transferts — un transfert
     * déplace un stock qui doit déjà exister physiquement ailleurs, contrairement à une vente
     * client. Avant le correctif du 23/08/2026, aucun contrôle n'existait au chargement :
     * MouvementStockService::appliquer() clampait silencieusement la sortie source à 0 (cf.
     * audit stock du 23/08/2026). Ignore les lignes dont le produit ne gère pas de stock (type
     * service). Appelée par :
     *  - TransfertLogistiqueController::store()/update() (création/modification, 04/09/2026) ;
     *  - checkDisponibiliteStockSource() ci-dessus (chargement).
     *
     * @param  array<int, array{variante_id: string, quantite: int}>  $lignes
     * @param  array<int, string>  $errors  Passé par référence, une entrée par ligne en anomalie.
     */
    public static function verifierDisponibiliteLignes(string $siteSourceId, array $lignes, array &$errors): void
    {
        if (empty($lignes)) {
            return;
        }

        $varianteIds = array_column($lignes, 'variante_id');
        $variantes = ProduitVariante::with('produit.produitType')
            ->whereIn('id', $varianteIds)
            ->get()
            ->keyBy('id');

        foreach ($lignes as $ligne) {
            $variante = $variantes->get($ligne['variante_id']);
            $produit = $variante?->produit;
            if (! $produit?->produitType?->gere_stock) {
                continue;
            }

            $disponible = MouvementStockService::quantiteDisponible($ligne['variante_id'], $siteSourceId);

            if ($ligne['quantite'] > $disponible) {
                $errors[] = "Stock insuffisant pour « {$produit->nom} » sur le site source : {$ligne['quantite']} demandés, {$disponible} disponibles.";
            }
        }
    }

    /**
     * TRANSIT → RECEPTION : toutes les quantités reçues requises, et un motif pour tout écart (ADR
     * 0074). Le type d'écart est le sens calculé par qualifierEcarts(), qui borne aussi la quantité
     * reçue à chargé − retourné (ADR 0081, D3 : plus de surplus, l'excédent se déclare à part) ; le
     * contrôle ci-dessous reste un garde-fou.
     */
    private static function checkReception(TransfertLogistique $t, array &$errors): void
    {
        $t->loadMissing('lignes.variante.produit');

        $incompletes = $t->lignes->filter(
            fn ($l) => $l->quantite_recue === null || $l->ecart_type === null
        );

        if ($incompletes->isNotEmpty()) {
            $errors[] = 'Toutes les lignes doivent avoir une quantité reçue et un type d\'écart renseigné.';

            return;
        }

        foreach ($t->lignes as $ligne) {
            $nom = self::nomArticle($ligne);
            $max = $ligne->quantite_recevable_max;
            $erreur = $max !== null && $ligne->quantite_recue > $max
                ? "« {$nom} » : {$ligne->quantite_recue} reçus, mais seulement {$max} peuvent l'être (chargé : {$ligne->quantite_chargee}, retourné au site source : {$ligne->quantite_retournee})."
                : SaisieQuantites::erreurMotif($nom, $ligne->ecart, $ligne->ecart_motif);
            if ($erreur !== null) {
                $errors[] = $erreur;
            }
        }
    }
}
