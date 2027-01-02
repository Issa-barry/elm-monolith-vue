import type { FilterField } from '@/components/filters/DataFilters.vue';
import DepensesIndex from '@/pages/Depenses/Index.vue';
import MobileDepenseList from '@/pages/Depenses/partials/MobileDepenseList.vue';
import type {
    LigneDepenseSaisie,
    LigneImputationStock,
    OrigineDepenses,
} from '@/types/depense';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

// ADR 0083, lot 2 : filtre Origine, colonnes des imputations, lignes issues du stock en lecture
// seule et indicateurs jamais additionnés. Le serveur fait foi (droits, calculs) ; ces tests
// vérifient que l'écran présente fidèlement ce qu'il renvoie.

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
    router: { get: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('@/composables/usePermissions', () => ({
    usePermissions: () => ({ can: () => true }),
}));

window.matchMedia ??= ((requete: string) => ({
    matches: false,
    media: requete,
    onchange: null,
    addListener: () => {},
    removeListener: () => {},
    addEventListener: () => {},
    removeEventListener: () => {},
    dispatchEvent: () => false,
})) as typeof window.matchMedia;

const saisie = (
    surcharge: Partial<LigneDepenseSaisie> = {},
): LigneDepenseSaisie => ({
    id: 'd1',
    montant: 120000,
    date_depense: '2026-12-20',
    statut: 'valide',
    statut_label: 'Validée',
    commentaire: null,
    type: {
        id: 't1',
        libelle: 'PNEUS',
        categorie: 'vehicule',
        categorie_label: 'Véhicule',
    },
    beneficiaire_type: 'vehicule',
    beneficiaire_id: 'v1',
    beneficiaire_label: 'AA1176',
    beneficiaire_telephone: null,
    vehicule_id: 'v1',
    vehicule_nom: 'Camion 1',
    vehicule_immatriculation: 'AA1176',
    commande_reference: null,
    sans_commande: false,
    site: { id: 'k', nom: 'Kaloum' },
    user: { id: 'u1', name: 'Agent Saisie' },
    validateur: null,
    can_valider: false,
    can_rejeter: false,
    ...surcharge,
});

const imputation = (
    surcharge: Partial<LigneImputationStock> = {},
): LigneImputationStock => ({
    id: 'stock-s1',
    cle: 'stock-s1',
    origine: 'stock',
    origine_label: 'Sortie de stock',
    sortie_stock_id: 's1',
    numero: 'BS-191226-001',
    date_depense: '2026-12-19',
    date_remise: '2026-12-19',
    date_intervention: '2026-12-18',
    montant: null,
    statut: 'remise',
    statut_label: 'Remise',
    type: {
        id: null,
        libelle: 'Sortie de stock',
        categorie: 'vehicule',
        categorie_label: 'Véhicule',
    },
    beneficiaire_type: 'proprietaire',
    beneficiaire_id: 'p1',
    beneficiaire_label: 'Mamadou Diallo',
    beneficiaire_telephone: null,
    vehicule_id: 'v1',
    vehicule_nom: 'Camion 1',
    vehicule_immatriculation: 'AA1176',
    site: { id: 'k', nom: 'Kaloum' },
    user: { id: 'u2', name: 'Demandeur Stock' },
    nombre_produits: 2,
    materiel: 'Pneu 185 et 1 autre',
    quantite_remise: null,
    quantite_retournee: null,
    etat_retour: 'Retour partiel',
    valeur_remise: 360000,
    valeur_retournee: 120000,
    net_imputable: 240000,
    statut_imputation: 'non_comptabilisee',
    statut_imputation_label:
        'Non comptabilisée : retenue en attente du paramétrage comptable',
    statut_comptable: 'non_comptabilisee',
    statut_comptable_label: 'En attente du paramétrage comptable',
    ...surcharge,
});

const DataFiltersFactice = {
    name: 'DataFilters',
    props: ['fields', 'values', 'url', 'sites', 'toutesAgences', 'resultCount'],
    template: '<div data-testid="data-filters" />',
};

function monter(
    origine: OrigineDepenses,
    lignes: (LigneDepenseSaisie | LigneImputationStock)[],
    options: { peutVoir?: boolean; canCreate?: boolean } = {},
) {
    return mount(DepensesIndex, {
        props: {
            depenses: {
                data: lignes,
                links: [],
                current_page: 1,
                last_page: 1,
                total: lignes.length,
            },
            types: [],
            sites: [],
            voit_toutes_agences: true,
            proprietaires: [],
            vehicules: [],
            categories: [],
            statuts: [],
            filters: origine === 'saisies' ? {} : { origine },
            stats: {
                total: 2,
                montant_total: 150000,
                en_attente: 1,
                validees: 1,
            },
            can_create: options.canCreate ?? true,
            origine,
            peut_voir_imputations_stock: options.peutVoir ?? true,
            statuts_imputation: [
                { value: 'non_comptabilisee', label: 'Non comptabilisée' },
                { value: 'en_attente', label: 'En attente de retenue' },
                { value: 'retenue', label: 'Retenue sur une fiche' },
            ],
            stats_imputations_stock:
                origine === 'saisies'
                    ? null
                    : {
                          total: 1,
                          valeur_remise: 360000,
                          valeur_retournee: 120000,
                          net_imputable: 240000,
                      },
        },
        global: {
            stubs: {
                DataFilters: DataFiltersFactice,
                DepenseActions: {
                    template: '<button data-testid="depense-actions" />',
                },
                AuditDrawer: true,
                ConcerneDetailDialog: true,
                VehiculeDetailDialog: true,
            },
        },
    });
}

const entetes = (wrapper: ReturnType<typeof monter>) =>
    wrapper
        .get('[data-testid="depenses-table"]')
        .findAll('thead th')
        .map((th) => th.text());

const champs = (wrapper: ReturnType<typeof monter>) =>
    wrapper.getComponent(DataFiltersFactice).props('fields') as FilterField[];

const lignesTableau = (wrapper: ReturnType<typeof monter>) =>
    wrapper.get('[data-testid="depenses-table"]').findAll('tbody tr');

describe('Dépenses — origine « Dépenses saisies » (par défaut)', () => {
    it('garde les colonnes, les indicateurs et le total actuels', () => {
        const wrapper = monter('saisies', [saisie()]);

        expect(entetes(wrapper)).toEqual([
            'Date',
            'Type',
            'Concerné',
            'Véhicule',
            'Montant',
            'Site',
            'Saisi par',
            'Statut',
            'Actions',
        ]);
        // La largeur de la colonne Type ne change qu'en vue consolidée.
        expect(
            lignesTableau(wrapper)[0].findAll('td')[1].classes(),
        ).not.toContain('min-w-36');
        expect(wrapper.get('[data-testid="depenses-total"]').text()).toBe(
            '1 dépense',
        );
        const indicateurs = wrapper.get('[data-testid="depenses-indicateurs"]');
        expect(indicateurs.text()).toContain('Total dépenses');
        expect(indicateurs.text()).not.toContain('saisies');
        expect(
            wrapper.find('[data-testid="depenses-indicateurs-stock"]').exists(),
        ).toBe(false);
        expect(wrapper.find('[data-testid="depense-actions"]').exists()).toBe(
            true,
        );
    });

    it('ne propose ni l’origine ni le statut d’imputation sans la permission des bons', () => {
        const cles = champs(monter('saisies', [], { peutVoir: false })).map(
            (c) => c.key,
        );

        expect(cles).not.toContain('origine');
        expect(cles).not.toContain('statut_imputation');
        expect(
            champs(monter('saisies', [], { peutVoir: false })).find(
                (c) => c.key === 'proprietaire_id',
            )?.aide,
        ).toBeUndefined();
    });

    it('place l’Origine après la Période et le Statut d’imputation à la fin', () => {
        const cles = champs(monter('saisies', [])).map((c) => c.key);

        expect(cles.indexOf('origine')).toBe(cles.indexOf('periode') + 1);
        expect(cles.at(-1)).toBe('statut_imputation');
    });

    it('laisse l’origine vide par défaut, pour une adresse inchangée', () => {
        const wrapper = monter('saisies', []);

        expect(
            wrapper.getComponent(DataFiltersFactice).props('values').origine,
        ).toBe('');
    });

    it('explique la règle du filtre Propriétaire, différente pour les sorties de stock', () => {
        const aide = champs(monter('saisies', [])).find(
            (c) => c.key === 'proprietaire_id',
        )?.aide;

        expect(aide).toContain('aujourd’hui');
        expect(aide).toContain('moment de la remise');
    });

    it('ne propose les statuts d’imputation qu’avec l’origine Issues du stock ou Toutes', () => {
        const champ = champs(monter('saisies', [])).find(
            (c) => c.key === 'statut_imputation',
        )!;

        expect(champ.optionsFrom!({ origine: [] })).toEqual([]);
        expect(champ.optionsFrom!({ origine: [''] })).toEqual([]);
        expect(
            champ.optionsFrom!({ origine: ['stock'] }).map((o) => o.value),
        ).toEqual(['', 'non_comptabilisee', 'en_attente', 'retenue']);
        expect(champ.optionsFrom!({ origine: ['toutes'] })).toHaveLength(4);
    });
});

describe('Dépenses — origine « Issues du stock »', () => {
    it('ajoute les colonnes des imputations, sans colonne Origine', () => {
        // Net imputable et Document source juste après le Montant ; toutes les lignes ont la
        // même origine, la colonne Origine n'apparaît qu'en « Toutes ».
        expect(entetes(monter('stock', [imputation()]))).toEqual([
            'Date',
            'Type',
            'Concerné',
            'Véhicule',
            'Montant',
            'Net imputable',
            'Document source',
            'Valeur remise',
            'Valeur retournée',
            "Statut d'imputation",
            'Site',
            'Saisi par',
            'Statut',
            'Actions',
        ]);
    });

    it('réserve Valeur remise et Valeur retournée aux écrans de 1 920 px et élargit le Type', () => {
        const wrapper = monter('stock', [imputation()]);
        const th = wrapper
            .get('[data-testid="depenses-table"]')
            .findAll('thead th');
        const classes = (texte: string) =>
            th.find((t) => t.text() === texte)?.classes() ?? [];

        expect(classes('Valeur remise')).toEqual(
            expect.arrayContaining(['hidden', 'min-[1920px]:table-cell']),
        );
        expect(classes('Valeur retournée')).toEqual(
            expect.arrayContaining(['hidden', 'min-[1920px]:table-cell']),
        );
        expect(classes('Net imputable')).not.toContain('hidden');
        expect(classes('Document source')).not.toContain('hidden');
        expect(classes('Type')).toContain('min-w-36');
        expect(lignesTableau(wrapper)[0].findAll('td')[1].classes()).toContain(
            'min-w-36',
        );
    });

    it('présente une sortie en lecture seule, avec un lien vers son bon', () => {
        const wrapper = monter('stock', [imputation()]);
        const ligne = lignesTableau(wrapper)[0];

        expect(ligne.attributes('data-origine')).toBe('stock');
        // Aucune action de dépense (DEPIMP-009).
        expect(ligne.find('[data-testid="depense-actions"]').exists()).toBe(
            false,
        );
        const liens = ligne
            .findAll('a')
            .filter(
                (a) => a.attributes('href') === '/backoffice/stock/sorties/s1',
            );
        expect(liens.length).toBe(2);
        expect(
            liens.some(
                (a) =>
                    a.attributes('aria-label') ===
                    'Voir le bon de sortie BS-191226-001',
            ),
        ).toBe(true);
        expect(ligne.text()).toContain('BS-191226-001');
        expect(ligne.text()).toContain('2 produits');
        expect(ligne.text()).toContain('Pneu 185 et 1 autre');
        // Date de remise, puis la date d'intervention et l'agence sous elle (vue consolidée).
        const date = ligne.findAll('td')[0];
        expect(date.text()).toContain('Intervention :');
        expect(date.text()).toContain('2026-12-18');
        expect(date.get('[data-testid="depense-site-sous-date"]').text()).toBe(
            'Kaloum',
        );
        // « Saisi par » ne disparaît jamais : sous la date tant que sa colonne est masquée.
        const saisiPar = date.get(
            '[data-testid="depense-saisi-par-sous-date"]',
        );
        expect(saisiPar.text()).toBe('Saisi par Demandeur Stock');
        expect(saisiPar.classes()).toContain('min-[1920px]:hidden');
        const colonne = wrapper
            .get('[data-testid="depenses-table"]')
            .findAll('thead th')
            .find((th) => th.text() === 'Saisi par');
        expect(colonne?.classes()).toContain('min-[1920px]:table-cell');
        expect(ligne.text()).toContain(
            'Non comptabilisée : retenue en attente du paramétrage comptable',
        );
    });

    it('laisse le Montant vide et affiche les valeurs dans leurs colonnes', () => {
        const cellules = lignesTableau(monter('stock', [imputation()]))[0]
            .findAll('td')
            .map((td) => td.text());

        expect(cellules[4]).toBe('—');
        expect(cellules[5]).toBe('240 000 GNF');
        expect(cellules[7]).toBe('360 000 GNF');
        expect(cellules[8]).toBe('120 000 GNF');
    });

    it('affiche un net de 0 pour une sortie intégralement retournée', () => {
        const cellules = lignesTableau(
            monter('stock', [
                imputation({
                    valeur_retournee: 360000,
                    net_imputable: 0,
                    etat_retour: 'Retour intégral',
                }),
            ]),
        )[0]
            .findAll('td')
            .map((td) => td.text());

        expect(cellules[5]).toBe('0 GNF');
    });

    it('montre les quantités seulement pour un bon d’un seul produit', () => {
        const unProduit = lignesTableau(
            monter('stock', [
                imputation({
                    nombre_produits: 1,
                    materiel: 'Pneu 185',
                    quantite_remise: 2,
                    quantite_retournee: 0,
                }),
            ]),
        )[0];
        expect(unProduit.text()).toContain('Remis : 2 · Retourné : 0');
        expect(unProduit.text()).toContain('1 produit');

        expect(
            lignesTableau(monter('stock', [imputation()]))[0].text(),
        ).not.toContain('Remis :');
    });

    it('reprend les quatre emplacements d’indicateurs avec les valeurs du stock', () => {
        const wrapper = monter('stock', [imputation()]);
        const indicateurs = wrapper.get(
            '[data-testid="depenses-indicateurs-stock"]',
        );

        expect(indicateurs.findAll(':scope > div')).toHaveLength(4);
        expect(indicateurs.text()).toContain('Sorties');
        expect(indicateurs.text()).toContain('360 000 GNF');
        expect(indicateurs.text()).toContain('120 000 GNF');
        expect(indicateurs.text()).toContain('240 000 GNF');
        expect(
            wrapper.find('[data-testid="depenses-indicateurs"]').exists(),
        ).toBe(false);
        expect(wrapper.get('[data-testid="depenses-total"]').text()).toBe(
            '1 sortie de stock',
        );
        expect(
            wrapper.get('[data-testid="depenses-mobile-summary"]').text(),
        ).toContain('Net imputable');
    });

    it('ne propose pas de créer une dépense depuis la liste vide du stock', () => {
        const vide = lignesTableau(monter('stock', []))[0];

        expect(vide.text()).toContain('Aucune sortie de stock imputée');
        expect(
            vide.find('a[href="/backoffice/depenses/create"]').exists(),
        ).toBe(false);
        expect(vide.get('td').attributes('colspan')).toBe('14');
    });

    it('transmet l’origine choisie au tiroir de filtres', () => {
        expect(
            monter('stock', []).getComponent(DataFiltersFactice).props('values')
                .origine,
        ).toBe('stock');
    });
});

describe('Dépenses — origine « Toutes »', () => {
    it('ajoute la colonne Origine après la Date', () => {
        expect(entetes(monter('toutes', [saisie(), imputation()]))).toEqual([
            'Date',
            'Origine',
            'Type',
            'Concerné',
            'Véhicule',
            'Montant',
            'Net imputable',
            'Document source',
            'Valeur remise',
            'Valeur retournée',
            "Statut d'imputation",
            'Site',
            'Saisi par',
            'Statut',
            'Actions',
        ]);
        expect(
            lignesTableau(monter('toutes', []))[0]
                .get('td')
                .attributes('colspan'),
        ).toBe('15');
    });

    it('précise que les indicateurs portent sur les dépenses saisies', () => {
        const indicateurs = monter('toutes', [saisie(), imputation()]).get(
            '[data-testid="depenses-indicateurs"]',
        );

        expect(indicateurs.text()).toContain('Total dépenses saisies');
        expect(indicateurs.text()).toContain(
            'Montant total des dépenses saisies',
        );
    });

    it('affiche le net d’une dépense saisie seulement si elle est imputée', () => {
        const wrapper = monter('toutes', [
            saisie({
                id: 'd1',
                net_imputable: 120000,
                origine: 'saisie',
                origine_label: 'Saisie',
            }),
            saisie({
                id: 'd2',
                statut: 'soumis',
                statut_label: 'Soumise',
                net_imputable: null,
                origine: 'saisie',
                origine_label: 'Saisie',
            }),
            imputation(),
        ]);
        const [validee, soumise, sortie] = lignesTableau(wrapper);

        expect(validee.get('[data-colonne="net-imputable"]').text()).toBe(
            '120 000 GNF',
        );
        expect(soumise.get('[data-colonne="net-imputable"]').text()).toBe('—');
        expect(sortie.get('[data-colonne="net-imputable"]').text()).toBe(
            '240 000 GNF',
        );
        expect(validee.findAll('td')[1].text()).toBe('Saisie');
        expect(sortie.findAll('td')[1].text()).toBe('Sortie de stock');
        // Les actions de dépense restent sur les dépenses saisies seulement.
        expect(validee.find('[data-testid="depense-actions"]').exists()).toBe(
            true,
        );
        expect(sortie.find('[data-testid="depense-actions"]').exists()).toBe(
            false,
        );
        expect(wrapper.get('[data-testid="depenses-total"]').text()).toBe(
            '3 lignes',
        );
    });
});

describe('Dépenses — liste sur téléphone', () => {
    const monterListe = (
        lignes: (LigneDepenseSaisie | LigneImputationStock)[],
        consolidee: boolean,
    ) =>
        mount(MobileDepenseList, {
            props: { depenses: lignes, consolidee },
            global: {
                stubs: {
                    DepenseActions: {
                        template: '<button data-testid="depense-actions" />',
                    },
                },
            },
        });

    it('ouvre le bon depuis la carte d’une sortie, sans action de dépense', () => {
        const wrapper = monterListe([imputation()], true);
        const carte = wrapper.get('[data-testid="imputation-stock-card"]');

        expect(carte.get('a').attributes('href')).toBe(
            '/backoffice/stock/sorties/s1',
        );
        expect(carte.find('[data-testid="depense-actions"]').exists()).toBe(
            false,
        );
        expect(carte.text()).toContain('BS-191226-001');
        expect(carte.text()).toContain('240 000 GNF');
        expect(carte.text()).toContain('360 000 GNF');
        expect(carte.text()).toContain('Remise le 19/12/2026');
    });

    it('ajoute l’origine et le net aux cartes des dépenses saisies en vue consolidée', () => {
        const consolidee = monterListe(
            [saisie({ net_imputable: 120000, origine: 'saisie' })],
            true,
        );
        expect(
            consolidee.get('[data-testid="depense-card-net"]').text(),
        ).toContain('Saisie · Net imputable : 120 000 GNF');

        const saisies = monterListe([saisie()], false);
        expect(saisies.find('[data-testid="depense-card-net"]').exists()).toBe(
            false,
        );
        expect(saisies.find('[data-testid="depense-actions"]').exists()).toBe(
            true,
        );
    });
});
