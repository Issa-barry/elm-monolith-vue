<?php

namespace App\Support\Rh;

use App\Enums\StatutEmploye;
use App\Models\FonctionRh;
use App\Models\ServiceRh;
use App\Models\Site;

/**
 * Listes de choix du dossier salarié, communes à la liste, à la création, à la modification et à la
 * validation du formulaire (statuts saisissables).
 */
final class OptionsEmploye
{
    public static function siteOptions(string $orgId): array
    {
        return Site::where('organization_id', $orgId)
            ->orderBy('nom')
            ->get(['id', 'nom', 'code'])
            ->map(fn ($s) => ['value' => $s->id, 'label' => "{$s->nom} ({$s->code})"])
            ->values()
            ->all();
    }

    public static function fonctionOptions(string $orgId): array
    {
        return FonctionRh::where('organization_id', $orgId)
            ->where('is_active', true)
            ->orderBy('libelle')
            ->get(['id', 'libelle', 'code'])
            ->map(fn (FonctionRh $f) => ['value' => $f->id, 'label' => $f->libelle])
            ->values()
            ->all();
    }

    /** Filtre de la liste : fonctions actives, plus celles encore portées par un salarié. */
    public static function fonctionFiltreOptions(string $orgId): array
    {
        return FonctionRh::where('organization_id', $orgId)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereHas('employes'))
            ->orderBy('libelle')
            ->get(['id', 'libelle'])
            ->map(fn (FonctionRh $f) => ['value' => $f->id, 'label' => $f->libelle])
            ->values()
            ->all();
    }

    public static function serviceOptions(string $orgId, ?string $serviceActuelId = null): array
    {
        // Services actifs, plus le service actuel de l'employé même s'il a été désactivé depuis.
        return ServiceRh::where('organization_id', $orgId)
            ->where(fn ($q) => $q->where('is_active', true)->when($serviceActuelId, fn ($q2) => $q2->orWhere('id', $serviceActuelId)))
            ->orderBy('libelle')
            ->get(['id', 'libelle'])
            ->map(fn (ServiceRh $s) => ['value' => $s->id, 'label' => $s->libelle])
            ->values()
            ->all();
    }

    /** Statuts choisis dans le formulaire : « Sorti » s'obtient par l'action de départ. */
    public static function statutsSaisissables(): array
    {
        return array_values(array_filter(
            StatutEmploye::options(),
            fn (array $o) => $o['value'] !== StatutEmploye::SORTI->value,
        ));
    }
}
