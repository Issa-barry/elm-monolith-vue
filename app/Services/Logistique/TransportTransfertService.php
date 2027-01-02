<?php

namespace App\Services\Logistique;

use App\Enums\ModeTransportTransfert;
use App\Jobs\NotifierLivreursTransfertJob;
use App\Models\EquipeLivraison;
use App\Models\TransfertLigne;
use App\Models\TransfertLogistique;
use App\Models\Vehicule;
use App\Services\TransfertActiviteService;
use App\Services\Vehicules\BlocageChargementVehiculeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Transport d'un transfert (ADR 0084, TRL-007 à TRL-009), commun au web et à l'API : véhicule de la
 * flotte avec son équipe, ou autre moyen avec le nom du transporteur. Facultatif à la demande,
 * obligatoire pour démarrer le chargement, modifiable jusqu'à l'expédition.
 */
final class TransportTransfertService
{
    public const MESSAGE_TRANSPORT_REQUIS = 'Choisissez le moyen de transport (véhicule de la flotte ou autre moyen) avant de démarrer le chargement.';

    public const MESSAGE_VEHICULE_REQUIS = 'Un véhicule doit être assigné avant de démarrer le chargement.';

    public const MESSAGE_TRANSPORTEUR_REQUIS = 'Le nom du transporteur ou du porteur est obligatoire.';

    public const MESSAGE_NON_MODIFIABLE = 'Le transport ne se modifie plus : la marchandise est partie ou le transfert est terminé. Actualisez la page.';

    /** Colonnes du transfert écrites par resoudre(). */
    private const COLONNES = ['mode_transport', 'vehicule_id', 'equipe_livraison_id', 'transporteur_nom', 'transporteur_telephone', 'transport_reference'];

    public function __construct(private readonly ControleChargeTransfertService $charges) {}

    /** @return array<string, list<mixed>> */
    public static function regles(string $orgId): array
    {
        return [
            'mode_transport' => ['nullable', Rule::enum(ModeTransportTransfert::class)],
            'vehicule_id' => ['nullable', 'required_if:mode_transport,'.ModeTransportTransfert::FLOTTE->value, 'string', Rule::exists('vehicules', 'id')->where('organization_id', $orgId)->where('livraison_logistique', true)],
            'transporteur_nom' => ['nullable', 'required_if:mode_transport,'.ModeTransportTransfert::AUTRE->value, 'string', 'max:150'],
            'transporteur_telephone' => ['nullable', 'string', 'max:30'],
            'transport_reference' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'mode_transport.enum' => 'Le moyen de transport choisi n\'est pas valide.',
            'mode_transport.required' => 'Choisissez le moyen de transport.',
            'vehicule_id.required_if' => 'Le véhicule est obligatoire.',
            'vehicule_id.exists' => 'Seuls les véhicules autorisés pour la logistique peuvent réaliser un transfert.',
            'transporteur_nom.required_if' => self::MESSAGE_TRANSPORTEUR_REQUIS,
            'transporteur_nom.max' => 'Le nom du transporteur ne peut pas dépasser 150 caractères.',
            'transporteur_telephone.max' => 'Le téléphone ne peut pas dépasser 30 caractères.',
            'transport_reference.max' => 'La référence ne peut pas dépasser 100 caractères.',
        ];
    }

    /**
     * Colonnes de transport cohérentes : jamais de véhicule hors flotte, ni de transporteur en mode
     * flotte ; l'équipe est toujours celle du véhicule. Un véhicule sans mode précisé vaut flotte.
     *
     * @param  array<string, mixed>  $data
     * @return array{transport: array<string, mixed>, vehicule: ?Vehicule}
     *
     * @throws ValidationException
     */
    public function resoudre(string $orgId, array $data): array
    {
        $vide = array_fill_keys(self::COLONNES, null);
        $vehiculeId = $data['vehicule_id'] ?? null;
        $mode = ModeTransportTransfert::tryFrom((string) ($data['mode_transport'] ?? ''))
            ?? ($vehiculeId ? ModeTransportTransfert::FLOTTE : null);

        if ($mode === null) {
            return ['transport' => $vide, 'vehicule' => null];
        }

        if ($mode === ModeTransportTransfert::AUTRE) {
            $nom = self::texte($data['transporteur_nom'] ?? null);
            if ($nom === null) {
                throw ValidationException::withMessages(['transporteur_nom' => self::MESSAGE_TRANSPORTEUR_REQUIS]);
            }

            return ['transport' => [
                ...$vide,
                'mode_transport' => $mode,
                'transporteur_nom' => $nom,
                'transporteur_telephone' => self::texte($data['transporteur_telephone'] ?? null),
                'transport_reference' => self::texte($data['transport_reference'] ?? null),
            ], 'vehicule' => null];
        }

        $vehicule = $vehiculeId ? Vehicule::where('organization_id', $orgId)->find($vehiculeId) : null;
        if ($vehicule === null) {
            throw ValidationException::withMessages(['vehicule_id' => 'Le véhicule est obligatoire.']);
        }
        if ($erreur = self::erreurVehicule($vehicule)) {
            throw ValidationException::withMessages(['vehicule_id' => $erreur]);
        }

        return ['transport' => [
            ...$vide,
            'mode_transport' => $mode,
            'vehicule_id' => $vehicule->id,
            'equipe_livraison_id' => EquipeLivraison::idPourVehicule($vehicule->id),
        ], 'vehicule' => $vehicule];
    }

    /** TRL-008 : véhicule actif, autorisé pour la logistique, avec une équipe. */
    public static function erreurVehicule(Vehicule $vehicule): ?string
    {
        return match (true) {
            ! $vehicule->livraison_logistique => "Le véhicule « {$vehicule->nom_vehicule} » n'est pas autorisé pour la logistique.",
            EquipeLivraison::idPourVehicule($vehicule->id) === null => "Le véhicule « {$vehicule->nom_vehicule} » n'a pas d'équipe de livraison : affectez-lui une équipe ou choisissez un autre transport.",
            ! $vehicule->is_active => "Le véhicule « {$vehicule->nom_vehicule} » est inactif : il ne peut pas réaliser un transfert.",
            default => null,
        };
    }

    /**
     * Conditions du démarrage du chargement (TRL-007, TRL-008). Le blocage du véhicule est recontrôlé
     * ici, il a pu apparaître depuis l'affectation ; il ne l'est plus jamais au départ.
     *
     * @return list<string>
     */
    public static function erreursDemarrage(TransfertLogistique $transfert): array
    {
        if ($transfert->isHorsFlotte()) {
            return self::texte($transfert->transporteur_nom) === null ? [self::MESSAGE_TRANSPORTEUR_REQUIS] : [];
        }

        if ($transfert->mode_transport === null) {
            return [self::MESSAGE_TRANSPORT_REQUIS];
        }

        $vehicule = $transfert->vehicule_id ? $transfert->vehicule()->first() : null;
        if ($vehicule === null) {
            return [self::MESSAGE_VEHICULE_REQUIS];
        }

        return array_values(array_filter([
            self::erreurVehicule($vehicule) ?? BlocageChargementVehiculeService::message($transfert->organization_id, $vehicule->id),
        ]));
    }

    /**
     * Organise ou change le transport avant l'expédition, sous le verrou du transfert. La capacité est
     * contrôlée sur les quantités demandées ; blocage et partage de commission à l'affectation d'un
     * autre véhicule seulement.
     *
     * @param  array<string, mixed>  $data  données validées par regles()
     *
     * @throws ValidationException
     */
    public function changer(TransfertLogistique $transfert, array $data, CreationTransfertService $creation): void
    {
        DB::transaction(function () use ($transfert, $data, $creation) {
            $verrouille = TransfertLogistique::whereKey($transfert->getKey())->lockForUpdate()->firstOrFail();
            if (! $verrouille->isTransportModifiable()) {
                throw ValidationException::withMessages(['statut' => self::MESSAGE_NON_MODIFIABLE]);
            }

            ['transport' => $transport, 'vehicule' => $vehicule] = $this->resoudre($verrouille->organization_id, $data);
            if ($transport['mode_transport'] === null) {
                throw ValidationException::withMessages(['mode_transport' => self::messages()['mode_transport.required']]);
            }

            if ($vehicule !== null) {
                $lignes = $verrouille->lignes()->with('variante')->get()->map(fn (TransfertLigne $l) => [
                    'produit_id' => $l->variante?->produit_id,
                    'variante_id' => $l->variante_id,
                    'quantite_demandee' => (int) $l->quantite_demandee,
                ])->values()->all();

                if ($vehicule->id !== $verrouille->vehicule_id) {
                    BlocageChargementVehiculeService::exigerChargeable($verrouille->organization_id, $vehicule->id);
                    $creation->verifierPartageLivraison(['vehicule_id' => $vehicule->id, 'lignes' => $lignes], $verrouille->organization_id);
                }
                $this->charges->exigerAffectation($vehicule, $lignes);
            }

            $avant = self::description($verrouille);
            $ancienneEquipe = $verrouille->equipe_livraison_id;
            $verrouille->fill($transport);
            if (! $verrouille->isDirty()) {
                return;
            }
            $verrouille->save();
            $verrouille->unsetRelation('vehicule');

            TransfertActiviteService::log($verrouille, 'transport_modifie', [
                'ancien_transport' => $avant,
                'nouveau_transport' => self::description($verrouille),
            ]);

            if ($verrouille->equipe_livraison_id !== null && $verrouille->equipe_livraison_id !== $ancienneEquipe) {
                NotifierLivreursTransfertJob::dispatch($verrouille->id, $verrouille->reference)->afterCommit();
            }
        });

        $transfert->refresh();
    }

    /** Transport en clair : véhicule, ou transporteur avec son téléphone et sa référence. */
    public static function description(TransfertLogistique $transfert): ?string
    {
        if ($transfert->isHorsFlotte()) {
            return implode(' · ', array_filter([$transfert->transporteur_nom, $transfert->transporteur_telephone, $transfert->transport_reference]));
        }

        return $transfert->vehicule === null ? null : trim($transfert->vehicule->nom_vehicule.' '.$transfert->vehicule->immatriculation);
    }

    private static function texte(mixed $valeur): ?string
    {
        $texte = trim((string) ($valeur ?? ''));

        return $texte === '' ? null : $texte;
    }
}
