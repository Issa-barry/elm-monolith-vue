{{-- Imputations issues du stock (ADR 0083, DEPIMP-034) : lues depuis les bons de sortie remis, en
     lecture seule. Totaux par agence propres à cette partie, jamais additionnés aux dépenses saisies. --}}
@forelse($sites_stock as $siteData)
<div class="site-section{{ ($avec_depenses_saisies || !$loop->first) ? ' new-page' : '' }}">

    <div class="header">
        <div>
            <div class="org-name">{{ $org?->name ?? 'ELM' }}</div>
        </div>
        <div class="doc-title">
            <div class="doc-type">Imputations issues du stock{{ $siteData['site_nom'] ? ' — '.$siteData['site_nom'] : '' }}</div>
            <div class="doc-date">Imprimé le {{ $generated_at->format('d/m/Y à H:i') }} par {{ $printed_by }}</div>
        </div>
    </div>

    <div class="meta">
        @if(!empty($filters['date_debut']) || !empty($filters['date_fin']))
        <div>Période (date de remise) :
            <span>
                {{ !empty($filters['date_debut']) ? \Carbon\Carbon::parse($filters['date_debut'])->format('d/m/Y') : '—' }}
                →
                {{ !empty($filters['date_fin']) ? \Carbon\Carbon::parse($filters['date_fin'])->format('d/m/Y') : '—' }}
            </span>
        </div>
        @endif
        @if($statut_imputation_affiche !== '')
        <div>Statut d'imputation : <span>{{ $statut_imputation_affiche }}</span></div>
        @endif
        @if(!empty($filters['search']))
        <div>Recherche : <span>{{ $filters['search'] }}</span></div>
        @endif
        <div>Total : <span>{{ $siteData['rows']->count() }} sortie(s) de stock</span></div>
    </div>

    <table>
        <thead>
            <tr>
                <th style="width:8%">Remise</th>
                <th style="width:10%">Bon</th>
                <th style="width:17%">Matériel</th>
                <th style="width:13%">Concerné</th>
                <th style="width:9%">Véhicule</th>
                <th class="right" style="width:10%; white-space:normal">Valeur remise (GNF)</th>
                <th class="right" style="width:10%; white-space:normal">Valeur retournée (GNF)</th>
                <th class="right" style="width:10%; white-space:normal">Net imputable (GNF)</th>
                <th style="width:13%; white-space:normal">Statut d'imputation</th>
            </tr>
        </thead>
        <tbody>
            @foreach($siteData['rows'] as $row)
            <tr>
                <td class="mono">{{ \Carbon\Carbon::parse($row['date_remise'])->format('d/m/Y') }}</td>
                <td class="mono">
                    {{ $row['numero'] }}
                    <br><small style="color:#555; font-size:7px;">{{ $row['nombre_produits'] }} produit{{ $row['nombre_produits'] !== 1 ? 's' : '' }}</small>
                </td>
                <td>
                    {{ $row['materiel'] ?? '—' }}
                    @if(!empty($row['etat_retour']))
                    <br><small style="color:#555; font-size:7px;">{{ $row['etat_retour'] }}</small>
                    @endif
                </td>
                <td>
                    {{ $row['proprietaire_nom'] ?? '—' }}
                    @if(!empty($row['beneficiaire_telephone']))
                    <br><small style="color:#555; font-size:7px;">{{ \App\Support\PhoneFormatter::display($row['beneficiaire_telephone']) }}</small>
                    @endif
                </td>
                <td class="mono">{{ $row['vehicule_immatriculation'] ?? '—' }}</td>
                <td class="right">{{ number_format((float) $row['valeur_remise'], 0, ',', ' ') }}</td>
                <td class="right">{{ number_format((float) $row['valeur_retournee'], 0, ',', ' ') }}</td>
                <td class="right">{{ number_format((float) $row['net_imputable'], 0, ',', ' ') }}</td>
                <td>{{ $row['statut_imputation_label'] ?? '—' }}</td>
            </tr>
            @endforeach

            <tr class="total-row">
                <td colspan="5" style="text-align:right; padding-right:6px; font-size:8.5px;">TOTAUX DES SORTIES DE STOCK :</td>
                <td class="right">{{ number_format($siteData['valeur_remise'], 0, ',', ' ') }} GNF</td>
                <td class="right">{{ number_format($siteData['valeur_retournee'], 0, ',', ' ') }} GNF</td>
                <td class="right">{{ number_format($siteData['net_imputable'], 0, ',', ' ') }} GNF</td>
                <td></td>
            </tr>
        </tbody>
    </table>

    <div class="footer">
        <span>{{ $org?->name ?? 'ELM' }} — Document confidentiel</span>
        <span class="footer-page"></span>
        <span>{{ $generated_at->format('d/m/Y H:i') }}{{ $siteData['site_nom'] ? ' — '.$siteData['site_nom'] : '' }}</span>
    </div>

</div>
@empty
<div class="site-section{{ $avec_depenses_saisies ? ' new-page' : '' }}">
    <div class="header">
        <div><div class="org-name">{{ $org?->name ?? 'ELM' }}</div></div>
        <div class="doc-title"><div class="doc-type">Imputations issues du stock</div></div>
    </div>
    <table>
        <tbody>
            <tr>
                <td style="text-align:center; color:#444; padding:20px;">
                    Aucune sortie de stock imputée pour ces critères.
                </td>
            </tr>
        </tbody>
    </table>
</div>
@endforelse
