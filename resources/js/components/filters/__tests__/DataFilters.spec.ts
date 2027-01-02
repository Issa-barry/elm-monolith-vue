import FilterDrawer from '@/components/FilterDrawer.vue';
import DataFilters, {
    type FilterField,
} from '@/components/filters/DataFilters.vue';
import FilterMultiSelect from '@/components/filters/FilterMultiSelect.vue';
import FilterSearchSelect from '@/components/filters/FilterSearchSelect.vue';
import SavedViews from '@/components/filters/SavedViews.vue';
import { shallowMount } from '@vue/test-utils';
import Select from 'primevue/select';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

const routerGet = vi.hoisted(() => vi.fn());
const auth = vi.hoisted(() => ({
    valeur: {
        roles: ['admin_entreprise'],
        voit_toutes_agences: true,
    } as Record<string, unknown>,
}));

// Props partagées par le serveur : choix standard de période et erreurs de validation.
const partage = vi.hoisted(() => ({
    periodes: [
        { value: 'aujourd_hui', label: "Aujourd'hui" },
        { value: 'ce_mois', label: 'Ce mois' },
        { value: 'tout', label: 'Toutes les périodes' },
        { value: 'personnalisee', label: 'Période personnalisée' },
    ],
    errors: {} as Record<string, string>,
}));

vi.mock('@inertiajs/vue3', () => ({
    router: { get: routerGet },
    usePage: () => ({
        props: {
            auth: auth.valeur,
            org_sites: [],
            periodes: partage.periodes,
            errors: partage.errors,
        },
    }),
}));

// FilterBar rend ses deux slots (champs + actions) : sans ça, le stub de shallowMount
// n'afficherait pas le bouton « Appliquer », qui vit dans le slot #actions.
const barreComplete = {
    template: '<div><slot /><slot name="actions" /></div>',
};

const montantMin = '[data-testid="filter-inline-montant_min"]';
const montantMax = '[data-testid="filter-inline-montant_max"]';
const appliquer = '[data-testid="filters-search"]';
const reinitialiser = '[data-testid="filters-reset"]';

const champs: FilterField[] = [
    {
        key: 'montant_min',
        label: 'Montant min',
        type: 'number',
        inline: true,
        placeholder: '0',
    },
    {
        key: 'montant_max',
        label: 'Montant max',
        type: 'number',
        inline: true,
        placeholder: '0',
    },
];

const monter = (values: Record<string, unknown> = {}) =>
    shallowMount(DataFilters, {
        props: { url: '/liste', values, fields: champs, resultCount: 3 },
        global: { stubs: { FilterBar: barreComplete } },
    });

const valeur = (wrapper: ReturnType<typeof monter>, selecteur: string) =>
    (wrapper.get(selecteur).element as HTMLInputElement).value;

describe('DataFilters — bouton seul', () => {
    it('garde le tiroir accessible quand Agence est le seul filtre et transmet site_ids', async () => {
        routerGet.mockClear();
        const wrapper = shallowMount(DataFilters, {
            props: {
                url: '/liste',
                fields: [],
                values: {},
                triggerOnly: true,
                sites: [
                    { id: 'cba', nom: 'Cba' },
                    { id: 'matoto', nom: 'Matoto' },
                ],
                resultCount: 0,
            },
            global: { renderStubDefaultSlot: true },
        });
        expect(wrapper.findComponent(FilterDrawer).exists()).toBe(true);
        wrapper
            .getComponent(FilterMultiSelect)
            .vm.$emit('update:modelValue', ['cba']);
        await nextTick();
        wrapper.getComponent(FilterDrawer).vm.$emit('apply');
        expect(routerGet).toHaveBeenCalledWith(
            '/liste',
            { site_ids: ['cba'] },
            expect.anything(),
        );
    });

    it('verrouille le filtre Agence sur le périmètre serveur, quel que soit le nom du rôle', async () => {
        routerGet.mockClear();
        const precedent = auth.valeur;
        // Seul auth.voit_toutes_agences ouvre le filtre (ADR 0025) : un nom de rôle ne suffit pas.
        auth.valeur = {
            roles: ['admin_entreprise'],
            voit_toutes_agences: false,
            user_sites: [{ id: 'matoto', nom: 'Matoto' }],
        };
        try {
            const wrapper = shallowMount(DataFilters, {
                props: {
                    url: '/liste',
                    fields: [],
                    values: { site_ids: ['cba'] },
                    triggerOnly: true,
                    sites: [
                        { id: 'cba', nom: 'Cba' },
                        { id: 'matoto', nom: 'Matoto' },
                    ],
                    resultCount: 0,
                },
                global: { renderStubDefaultSlot: true },
            });
            const agence = wrapper.getComponent(FilterMultiSelect);
            expect(agence.props('options')).toEqual([
                { value: 'matoto', label: 'Matoto' },
            ]);
            expect(agence.props('modelValue')).toEqual(['matoto']);
            wrapper.getComponent(FilterDrawer).vm.$emit('apply');
            await nextTick();
            expect(routerGet).toHaveBeenCalledWith(
                '/liste',
                {},
                expect.anything(),
            );
        } finally {
            auth.valeur = precedent;
        }
    });

    it('ne crée pas de tiroir sans aucun filtre disponible', () => {
        const wrapper = shallowMount(DataFilters, {
            props: {
                url: '/liste',
                fields: [],
                values: {},
                triggerOnly: true,
                resultCount: 0,
            },
            global: { renderStubDefaultSlot: true },
        });
        expect(wrapper.findComponent(FilterDrawer).exists()).toBe(false);
    });

    it('déplace aussi un champ inline dans le tiroir en mode bouton seul', () => {
        const wrapper = shallowMount(DataFilters, {
            props: {
                url: '/liste',
                fields: champs,
                values: {},
                triggerOnly: true,
                resultCount: 0,
            },
            global: { renderStubDefaultSlot: true },
        });
        expect(wrapper.findComponent(FilterDrawer).exists()).toBe(true);
        expect(wrapper.find(montantMin).exists()).toBe(false);
    });
});

describe('DataFilters — périmètre d’agences propre à la page (toutes-agences)', () => {
    const monterPerimetre = (
        toutesAgences: boolean,
        values: Record<string, unknown> = {},
    ) =>
        shallowMount(DataFilters, {
            props: {
                url: '/backoffice/depenses',
                fields: [],
                values,
                triggerOnly: true,
                toutesAgences,
                sites: [
                    { id: 'cba', nom: 'Cba' },
                    { id: 'matoto', nom: 'Matoto' },
                ],
                resultCount: 0,
            },
            global: { renderStubDefaultSlot: true },
        });

    it('limité à ses agences : sélecteur libre parmi les agences du serveur, malgré le périmètre global', async () => {
        routerGet.mockClear();
        const precedent = auth.valeur;
        auth.valeur = {
            voit_toutes_agences: false,
            user_sites: [{ id: 'matoto', nom: 'Matoto' }],
        };
        try {
            const wrapper = monterPerimetre(false);
            const agence = wrapper.getComponent(FilterMultiSelect);
            expect(agence.props('options')).toEqual([
                { value: 'cba', label: 'Cba' },
                { value: 'matoto', label: 'Matoto' },
            ]);
            expect(agence.props('disabled')).toBe(false);
            expect(agence.props('modelValue')).toEqual([]);
            expect(agence.props('placeholder')).toBe('Toutes mes agences');

            agence.vm.$emit('update:modelValue', ['cba']);
            await nextTick();
            wrapper.getComponent(FilterDrawer).vm.$emit('apply');
            expect(routerGet).toHaveBeenCalledWith(
                '/backoffice/depenses',
                { site_ids: ['cba'] },
                expect.anything(),
            );
        } finally {
            auth.valeur = precedent;
        }
    });

    it('toutes les agences : sélection multiple, et vide = toutes les agences', async () => {
        routerGet.mockClear();
        const precedent = auth.valeur;
        // La permission propre à la page prime sur le périmètre global.
        auth.valeur = { voit_toutes_agences: false, user_sites: [] };
        try {
            const wrapper = monterPerimetre(true, { site_ids: ['cba'] });
            const agence = wrapper.getComponent(FilterMultiSelect);
            expect(agence.props('modelValue')).toEqual(['cba']);
            expect(agence.props('placeholder')).toBe('Toutes les agences');
            expect(agence.props('emptyMeansAll')).toBe(true);

            agence.vm.$emit('update:modelValue', []);
            await nextTick();
            wrapper.getComponent(FilterDrawer).vm.$emit('apply');
            expect(routerGet).toHaveBeenCalledWith(
                '/backoffice/depenses',
                {},
                expect.anything(),
            );
        } finally {
            auth.valeur = precedent;
        }
    });
});

describe('DataFilters — champ numérique inline', () => {
    beforeEach(() => routerGet.mockClear());

    it('affiche un champ numérique par filtre, directement dans la barre, avec son libellé', () => {
        const wrapper = monter();
        const min = wrapper.get(montantMin);

        expect(min.attributes('type')).toBe('number');
        expect(min.attributes('placeholder')).toBe('0');
        expect(wrapper.text()).toContain('Montant min');
        expect(wrapper.text()).toContain('Montant max');
    });

    it('restitue la valeur déjà filtrée', () => {
        const wrapper = monter({ montant_min: '200000' });

        expect(valeur(wrapper, montantMin)).toBe('200000');
        expect(valeur(wrapper, montantMax)).toBe('');
    });

    it('n’active « Appliquer » qu’une fois une valeur saisie', async () => {
        const wrapper = monter();

        expect(wrapper.get(appliquer).attributes('disabled')).toBeDefined();

        await wrapper.get(montantMin).setValue('500000');

        expect(wrapper.get(appliquer).attributes('disabled')).toBeUndefined();
    });

    it('envoie la borne saisie au clic sur Appliquer et omet celle laissée vide', async () => {
        const wrapper = monter();

        await wrapper.get(montantMin).setValue('500000');
        await wrapper.get(appliquer).trigger('click');

        expect(routerGet).toHaveBeenCalledWith(
            '/liste',
            { montant_min: 500000 },
            expect.objectContaining({ replace: true }),
        );
    });

    it('envoie les deux bornes ensemble', async () => {
        const wrapper = monter();

        await wrapper.get(montantMin).setValue('200000');
        await wrapper.get(montantMax).setValue('900000');
        await wrapper.get(appliquer).trigger('click');

        expect(routerGet).toHaveBeenCalledWith(
            '/liste',
            { montant_min: 200000, montant_max: 900000 },
            expect.anything(),
        );
    });

    it('applique aussi avec la touche Entrée', async () => {
        const wrapper = monter();

        await wrapper.get(montantMax).setValue('900000');
        await wrapper.get(montantMax).trigger('keydown.enter');

        expect(routerGet).toHaveBeenCalledWith(
            '/liste',
            { montant_max: 900000 },
            expect.anything(),
        );
    });

    it('vide les champs et recharge sans paramètre au clic sur Réinitialiser', async () => {
        const wrapper = monter({ montant_min: '200000' });

        await wrapper.get(reinitialiser).trigger('click');

        expect(valeur(wrapper, montantMin)).toBe('');
        expect(routerGet).toHaveBeenCalledWith('/liste', {}, expect.anything());
    });
});

describe('DataFilters — bouton « Filtres » déplacé hors de la barre (triggerTarget)', () => {
    // Tiroir factice : un bouton qui affiche le titre et le nombre de filtres actifs, et applique au clic.
    const tiroir = {
        props: ['title', 'activeCount'],
        emits: ['apply', 'reset'],
        template:
            '<button data-testid="filters-trigger" @click="$emit(\'apply\')">{{ title }} {{ activeCount }}</button>',
    };
    const bouton = '[data-testid="filters-trigger"]';

    const champsMixtes: FilterField[] = [
        { key: 'search', label: 'Référence', type: 'text', inline: true },
        {
            key: 'statut',
            label: 'Statut',
            type: 'select',
            options: [{ value: 'envoye', label: 'Envoyé' }],
        },
        { key: 'montant_min', label: 'Montant min', type: 'number' },
    ];

    let hote: HTMLElement;
    let wrapper: ReturnType<typeof monterMixte>;

    const monterMixte = (
        values: Record<string, unknown> = {},
        triggerTarget: HTMLElement | null = hote,
    ) =>
        shallowMount(DataFilters, {
            props: {
                url: '/liste',
                values,
                fields: champsMixtes,
                resultCount: 3,
                triggerTarget,
            },
            global: {
                // shallowMount stubbe aussi Teleport : on veut le vrai, c'est lui qu'on teste.
                stubs: {
                    FilterBar: barreComplete,
                    FilterDrawer: tiroir,
                    teleport: false,
                },
            },
            attachTo: document.body,
        });

    beforeEach(() => {
        routerGet.mockClear();
        hote = document.createElement('div');
        document.body.appendChild(hote);
    });

    afterEach(() => {
        wrapper.unmount();
        hote.remove();
    });

    it('rend le bouton dans l’emplacement fourni, et plus dans la barre', () => {
        wrapper = monterMixte();

        expect(hote.querySelector(bouton)).not.toBeNull();
        expect(wrapper.element.querySelector(bouton)).toBeNull();
    });

    it('laisse les champs inline dans la barre et le reste dans le tiroir', () => {
        wrapper = monterMixte();

        expect(
            wrapper.find('[data-testid="filter-inline-search"]').exists(),
        ).toBe(true);
        expect(
            wrapper.find('[data-testid="filter-inline-statut"]').exists(),
        ).toBe(false);
        expect(wrapper.find(montantMin).exists()).toBe(false);
    });

    it('garde le bouton dans la barre quand aucun emplacement n’est fourni', () => {
        wrapper = monterMixte({}, null);

        expect(wrapper.element.querySelector(bouton)).not.toBeNull();
        expect(hote.children).toHaveLength(0);
    });

    it('suit l’emplacement quand il n’existe qu’après le premier rendu (ref posé au montage de la page)', async () => {
        wrapper = monterMixte({}, null);

        await wrapper.setProps({ triggerTarget: hote });

        expect(hote.querySelector(bouton)).not.toBeNull();
        expect(wrapper.element.querySelector(bouton)).toBeNull();
    });

    it('ne compte dans le badge que les filtres du tiroir, pas ceux de la barre', () => {
        wrapper = monterMixte({
            search: 'MVT-1',
            statut: 'envoye',
            montant_min: 5000,
        });

        expect(hote.querySelector(bouton)?.textContent?.trim()).toBe(
            'Filtres 2',
        );
    });

    it('applique depuis le tiroir avec les champs de la barre : un seul état de filtres', async () => {
        wrapper = monterMixte({
            search: 'MVT-1',
            statut: 'envoye',
            montant_min: 5000,
        });

        (hote.querySelector(bouton) as HTMLElement).click();

        expect(routerGet).toHaveBeenCalledWith(
            '/liste',
            { search: 'MVT-1', statut: 'envoye', montant_min: 5000 },
            expect.objectContaining({ replace: true }),
        );
    });
});

describe('DataFilters — liste avec recherche par nom (searchable)', () => {
    beforeEach(() => routerGet.mockClear());

    const caisses = [
        { value: 'c1', label: 'Caisse Moussa sidibé' },
        { value: 'c2', label: 'Caisse Agence' },
    ];

    const monterCaisse = (
        values: Record<string, unknown> = {},
        surcharge: Partial<FilterField> = {},
    ) =>
        shallowMount(DataFilters, {
            props: {
                url: '/liste',
                values,
                resultCount: 2,
                fields: [
                    {
                        key: 'caisse_id',
                        label: 'Caisse',
                        type: 'select',
                        inline: true,
                        searchable: true,
                        placeholder: 'Rechercher une caisse…',
                        options: caisses,
                        ...surcharge,
                    },
                    {
                        key: 'nature',
                        label: 'Nature',
                        type: 'select',
                        inline: true,
                        options: [
                            { value: 'inter_sites', label: 'Entre agences' },
                        ],
                    },
                ],
            },
            global: { stubs: { FilterBar: barreComplete } },
        });

    it('affiche la liste avec recherche pour un champ searchable, la liste classique pour les autres', () => {
        const wrapper = monterCaisse();
        const recherche = wrapper.findComponent(FilterSearchSelect);

        expect(wrapper.findAllComponents(FilterSearchSelect)).toHaveLength(1);
        expect(wrapper.findAllComponents(FilterMultiSelect)).toHaveLength(1);
        expect(recherche.props('options')).toEqual(caisses);
        expect(recherche.props('placeholder')).toBe('Rechercher une caisse…');
    });

    it('restitue la caisse déjà filtrée', () => {
        const wrapper = monterCaisse({ caisse_id: 'c1' });

        expect(
            wrapper.findComponent(FilterSearchSelect).props('modelValue'),
        ).toEqual(['c1']);
    });

    it('envoie l’identifiant de la caisse choisie (pas son nom) au serveur', async () => {
        const wrapper = monterCaisse();

        wrapper
            .findComponent(FilterSearchSelect)
            .vm.$emit('update:modelValue', ['c2']);
        // « Appliquer » n'est actif qu'après le rendu qui constate le changement en attente.
        await nextTick();
        await wrapper.get(appliquer).trigger('click');

        expect(routerGet).toHaveBeenCalledWith(
            '/liste',
            { caisse_id: 'c2' },
            expect.objectContaining({ replace: true }),
        );
    });

    it('retire le paramètre quand le filtre est effacé', async () => {
        const wrapper = monterCaisse({ caisse_id: 'c1' });

        wrapper
            .findComponent(FilterSearchSelect)
            .vm.$emit('update:modelValue', []);
        await nextTick();
        await wrapper.get(appliquer).trigger('click');

        expect(routerGet).toHaveBeenCalledWith('/liste', {}, expect.anything());
    });

    it('élargit le champ avec `wide` (280 px), sinon 180 px', () => {
        const largeur = (wrapper: ReturnType<typeof monterCaisse>) =>
            wrapper
                .get('[data-testid="filter-inline-caisse_id"] > div')
                .classes();

        expect(largeur(monterCaisse())).toContain('w-[180px]');
        expect(largeur(monterCaisse({}, { wide: true }))).toContain(
            'w-[280px]',
        );
    });
});

describe('DataFilters — champ période (raccourcis résolus côté serveur)', () => {
    const periode: FilterField[] = [
        {
            key: 'periode',
            label: 'Période',
            type: 'period',
            inline: true,
            defaultValue: 'aujourd_hui',
            startKey: 'date_from',
            endKey: 'date_to',
            options: [
                { value: 'aujourd_hui', label: "Aujourd'hui" },
                { value: 'hier', label: 'Hier' },
                { value: 'personnalisee', label: 'Période personnalisée' },
            ],
        },
    ];

    const monterPeriode = (values: Record<string, unknown> = {}) =>
        shallowMount(DataFilters, {
            props: { url: '/rapport', values, fields: periode, resultCount: 0 },
            global: { stubs: { FilterBar: barreComplete } },
        });

    beforeEach(() => routerGet.mockClear());

    it('envoie le raccourci choisi, sans dates', async () => {
        const wrapper = monterPeriode({ periode: 'aujourd_hui' });

        wrapper.findComponent(Select).vm.$emit('update:modelValue', 'hier');
        await nextTick();
        await wrapper.get(appliquer).trigger('click');

        expect(routerGet).toHaveBeenCalledWith(
            '/rapport',
            { periode: 'hier' },
            expect.anything(),
        );
    });

    it('affiche les deux dates pour une période personnalisée et les envoie', async () => {
        const wrapper = monterPeriode({ periode: 'aujourd_hui' });

        expect(
            wrapper
                .find('[data-testid="filter-inline-periode-debut"]')
                .exists(),
        ).toBe(false);

        wrapper
            .findComponent(Select)
            .vm.$emit('update:modelValue', 'personnalisee');
        await nextTick();
        await wrapper
            .get('[data-testid="filter-inline-periode-debut"]')
            .setValue('2026-09-01');
        await wrapper
            .get('[data-testid="filter-inline-periode-fin"]')
            .setValue('2026-09-15');
        await wrapper.get(appliquer).trigger('click');

        expect(routerGet).toHaveBeenCalledWith(
            '/rapport',
            { date_from: '2026-09-01', date_to: '2026-09-15' },
            expect.anything(),
        );
    });

    it('ne compte pas la période par défaut comme un filtre actif', () => {
        const parDefaut = monterPeriode({ periode: 'aujourd_hui' });
        expect(parDefaut.find(reinitialiser).exists()).toBe(false);

        const hier = monterPeriode({ periode: 'hier' });
        expect(hier.find(reinitialiser).exists()).toBe(true);
    });
});

describe('DataFilters — période standard (ADR 0057)', () => {
    const standard: FilterField[] = [
        {
            key: 'periode',
            label: 'Période',
            type: 'period',
            inline: true,
            defaultValue: 'tout',
        },
    ];

    const monterStandard = (values: Record<string, unknown> = {}) =>
        shallowMount(DataFilters, {
            props: { url: '/liste', values, fields: standard, resultCount: 0 },
            global: { stubs: { FilterBar: barreComplete } },
        });

    const choisirPersonnalisee = async (
        wrapper: ReturnType<typeof monterStandard>,
    ) => {
        wrapper
            .findComponent(Select)
            .vm.$emit('update:modelValue', 'personnalisee');
        await nextTick();
    };

    beforeEach(() => {
        routerGet.mockClear();
        for (const cle of Object.keys(partage.errors))
            delete partage.errors[cle];
    });

    it('reprend les choix standard partagés par le serveur', () => {
        // Select est remplacé par un bouchon : ses options arrivent en attributs.
        const options =
            monterStandard().findComponent(Select).vm.$attrs.options;

        expect(options).toEqual(partage.periodes);
    });

    it('envoie date_debut et date_fin pour une période personnalisée', async () => {
        const wrapper = monterStandard();
        await choisirPersonnalisee(wrapper);
        await wrapper
            .get('[data-testid="filter-inline-periode-debut"]')
            .setValue('2026-11-01');
        await wrapper
            .get('[data-testid="filter-inline-periode-fin"]')
            .setValue('2026-11-04');
        await wrapper.get(appliquer).trigger('click');

        expect(routerGet).toHaveBeenCalledWith(
            '/liste',
            { date_debut: '2026-11-01', date_fin: '2026-11-04' },
            expect.anything(),
        );
    });

    it("bloque l'application et explique tant que la date de début manque", async () => {
        const wrapper = monterStandard();
        await choisirPersonnalisee(wrapper);
        await wrapper
            .get('[data-testid="filter-inline-periode-fin"]')
            .setValue('2026-11-04');

        expect(
            wrapper.get('[data-testid="filter-periode-erreur"]').text(),
        ).toBe('Renseignez la date de début.');
        expect(wrapper.get(appliquer).attributes('disabled')).toBeDefined();
        await wrapper.get(appliquer).trigger('click');
        expect(routerGet).not.toHaveBeenCalled();
    });

    it("envoie la date de début seule : le serveur prend aujourd'hui comme fin", async () => {
        const wrapper = monterStandard();
        await choisirPersonnalisee(wrapper);
        await wrapper
            .get('[data-testid="filter-inline-periode-debut"]')
            .setValue('2026-11-01');

        expect(
            wrapper.find('[data-testid="filter-periode-erreur"]').exists(),
        ).toBe(false);
        await wrapper.get(appliquer).trigger('click');
        expect(routerGet).toHaveBeenCalledWith(
            '/liste',
            { date_debut: '2026-11-01' },
            expect.anything(),
        );
    });

    it('refuse une date de fin antérieure à la date de début', async () => {
        const wrapper = monterStandard();
        await choisirPersonnalisee(wrapper);
        await wrapper
            .get('[data-testid="filter-inline-periode-debut"]')
            .setValue('2026-11-04');
        await wrapper
            .get('[data-testid="filter-inline-periode-fin"]')
            .setValue('2026-11-01');

        expect(
            wrapper.get('[data-testid="filter-periode-erreur"]').text(),
        ).toBe(
            'La date de fin doit être postérieure ou égale à la date de début.',
        );
        expect(wrapper.get(appliquer).attributes('disabled')).toBeDefined();
    });

    it('affiche l’erreur renvoyée par le serveur sous le champ', () => {
        partage.errors.date_debut =
            "Sans date de fin, la date de début ne peut pas dépasser aujourd'hui.";

        const wrapper = monterStandard({ periode: 'tout' });

        expect(
            wrapper.get('[data-testid="filter-periode-erreur"]').text(),
        ).toBe(
            "Sans date de fin, la date de début ne peut pas dépasser aujourd'hui.",
        );
    });
});

describe('DataFilters — période dans le panneau Filtres', () => {
    const champPeriode = (options?: FilterField['options']): FilterField[] => [
        {
            key: 'periode',
            label: 'Période',
            type: 'period',
            defaultValue: 'tout',
            ...(options ? { options } : {}),
        },
    ];

    const monterPanneau = (
        values: Record<string, unknown> = {},
        options?: FilterField['options'],
    ) =>
        shallowMount(DataFilters, {
            props: {
                url: '/backoffice/ventes',
                values,
                fields: champPeriode(options),
                resultCount: 0,
                triggerOnly: true,
            },
            global: { renderStubDefaultSlot: true },
        });

    beforeEach(() => routerGet.mockClear());

    it('ouvre la liste dans le panneau, sinon ses choix ne sont pas cliquables', () => {
        const select = monterPanneau().findComponent(Select);

        expect(select.vm.$attrs['append-to']).toBe('self');
    });

    it('affiche Du / Au directement et passe en période personnalisée à la saisie', async () => {
        const wrapper = monterPanneau({ periode: 'tout' });
        const [debut, fin] = wrapper.findAllComponents({ name: 'Input' });

        debut.vm.$emit('update:modelValue', '2026-11-01');
        fin.vm.$emit('update:modelValue', '2026-11-04');
        await nextTick();

        expect(wrapper.findComponent(Select).vm.$attrs['model-value']).toBe(
            'personnalisee',
        );
        wrapper.getComponent(FilterDrawer).vm.$emit('apply');
        expect(routerGet).toHaveBeenCalledWith(
            '/backoffice/ventes',
            { date_debut: '2026-11-01', date_fin: '2026-11-04' },
            expect.anything(),
        );
    });

    it('efface les dates quand on choisit un raccourci', async () => {
        const wrapper = monterPanneau({
            periode: 'personnalisee',
            date_debut: '2026-11-01',
            date_fin: '2026-11-04',
        });

        wrapper.findComponent(Select).vm.$emit('update:modelValue', 'ce_mois');
        await nextTick();
        wrapper.getComponent(FilterDrawer).vm.$emit('apply');

        expect(routerGet).toHaveBeenCalledWith(
            '/backoffice/ventes',
            { periode: 'ce_mois' },
            expect.anything(),
        );
    });

    it('revient au défaut quand les deux dates sont vidées', async () => {
        const wrapper = monterPanneau({
            periode: 'personnalisee',
            date_debut: '2026-11-01',
            date_fin: '2026-11-04',
        });
        const [debut, fin] = wrapper.findAllComponents({ name: 'Input' });

        debut.vm.$emit('update:modelValue', '');
        fin.vm.$emit('update:modelValue', '');
        await nextTick();

        expect(wrapper.findComponent(Select).vm.$attrs['model-value']).toBe(
            'tout',
        );
    });

    it("n'affiche pas de dates quand l'écran ne propose que des raccourcis", () => {
        const wrapper = monterPanneau({}, [
            { value: 'aujourd_hui', label: "Aujourd'hui" },
            { value: 'hier', label: 'Hier' },
        ]);

        expect(
            wrapper.find('[data-testid="filter-field-periode-debut"]').exists(),
        ).toBe(false);
    });
});

describe('DataFilters — date précise (une journée)', () => {
    const options = [
        { value: 'aujourd_hui', label: "Aujourd'hui" },
        { value: 'date_precise', label: 'Date précise' },
        { value: 'personnalisee', label: 'Période personnalisée' },
    ];
    const champ = (inline: boolean): FilterField[] => [
        {
            key: 'periode',
            label: 'Période',
            type: 'period',
            inline,
            defaultValue: 'aujourd_hui',
            options,
        },
    ];

    beforeEach(() => routerGet.mockClear());

    it('affiche une seule date dans la barre et envoie le même jour en début et en fin', async () => {
        const wrapper = shallowMount(DataFilters, {
            props: {
                url: '/rapport',
                values: { periode: 'aujourd_hui' },
                fields: champ(true),
                resultCount: 0,
            },
            global: { stubs: { FilterBar: barreComplete } },
        });

        wrapper
            .findComponent(Select)
            .vm.$emit('update:modelValue', 'date_precise');
        await nextTick();
        expect(
            wrapper
                .find('[data-testid="filter-inline-periode-debut"]')
                .exists(),
        ).toBe(false);
        await wrapper
            .get('[data-testid="filter-inline-periode-date"]')
            .setValue('2026-11-13');
        await wrapper.get(appliquer).trigger('click');

        expect(routerGet).toHaveBeenCalledWith(
            '/rapport',
            { date_debut: '2026-11-13', date_fin: '2026-11-13' },
            expect.anything(),
        );
    });

    it('dans le panneau, remplace Du / Au par une seule date et bloque Appliquer sans date', async () => {
        const wrapper = shallowMount(DataFilters, {
            props: {
                url: '/rapport',
                values: { periode: 'aujourd_hui' },
                fields: champ(false),
                resultCount: 0,
                triggerOnly: true,
            },
            global: { renderStubDefaultSlot: true },
        });

        wrapper
            .findComponent(Select)
            .vm.$emit('update:modelValue', 'date_precise');
        await nextTick();
        expect(wrapper.findAllComponents({ name: 'Input' })).toHaveLength(1);
        expect(wrapper.text()).toContain('Renseignez la date.');
        expect(wrapper.getComponent(FilterDrawer).props('applyDisabled')).toBe(
            true,
        );

        wrapper
            .getComponent({ name: 'Input' })
            .vm.$emit('update:modelValue', '2026-11-12');
        await nextTick();
        wrapper.getComponent(FilterDrawer).vm.$emit('apply');

        expect(routerGet).toHaveBeenCalledWith(
            '/rapport',
            { date_debut: '2026-11-12', date_fin: '2026-11-12' },
            expect.anything(),
        );
    });

    it('réaffiche la date précise renvoyée par le serveur', () => {
        const wrapper = shallowMount(DataFilters, {
            props: {
                url: '/rapport',
                values: {
                    periode: 'date_precise',
                    date_debut: '2026-11-12',
                    date_fin: '2026-11-12',
                },
                fields: champ(true),
                resultCount: 0,
            },
            global: { stubs: { FilterBar: barreComplete } },
        });

        expect(
            (
                wrapper.get('[data-testid="filter-inline-periode-date"]')
                    .element as HTMLInputElement
            ).value,
        ).toBe('2026-11-12');
    });
});

describe('DataFilters — options dépendantes (optionsFrom)', () => {
    beforeEach(() => routerGet.mockClear());

    const vehicules = [
        { value: 'fanta', label: 'FANTA — JA473', proprietaire_id: 'diallo' },
        { value: 'toyota', label: 'TOYOTA — RC125', proprietaire_id: 'diallo' },
        { value: 'moto', label: 'MOTO — XX001', proprietaire_id: 'bah' },
    ];

    const monterParc = (values: Record<string, unknown> = {}) =>
        shallowMount(DataFilters, {
            props: {
                url: '/depenses',
                values,
                resultCount: 0,
                fields: [
                    {
                        key: 'proprietaire_id',
                        label: 'Propriétaire',
                        type: 'select',
                        inline: true,
                        searchable: true,
                        options: [
                            { value: 'diallo', label: 'Mamadou DIALLO' },
                            { value: 'bah', label: 'Alpha BAH' },
                        ],
                    },
                    {
                        key: 'vehicule_ids',
                        label: 'Véhicule',
                        type: 'multi-select',
                        inline: true,
                        searchable: true,
                        optionsFrom: (v) => {
                            const p = (v.proprietaire_id as string[])?.[0];
                            return p
                                ? vehicules.filter(
                                      (x) => x.proprietaire_id === p,
                                  )
                                : vehicules;
                        },
                    },
                ],
            },
            global: { stubs: { FilterBar: barreComplete } },
        });

    const listeVehicules = (wrapper: ReturnType<typeof monterParc>) =>
        wrapper.findComponent(FilterMultiSelect);

    it('propose tous les véhicules sans propriétaire, puis seulement ceux du propriétaire choisi', async () => {
        const wrapper = monterParc();
        expect(listeVehicules(wrapper).props('options')).toHaveLength(3);
        expect(listeVehicules(wrapper).props('filter')).toBe(true);

        wrapper
            .findComponent(FilterSearchSelect)
            .vm.$emit('update:modelValue', ['diallo']);
        await nextTick();

        expect(
            listeVehicules(wrapper)
                .props('options')
                .map((o) => o.value),
        ).toEqual(['fanta', 'toyota']);
    });

    it('retire un véhicule déjà coché qui n’appartient pas au propriétaire choisi', async () => {
        const wrapper = monterParc({ vehicule_ids: ['fanta', 'moto'] });

        wrapper
            .findComponent(FilterSearchSelect)
            .vm.$emit('update:modelValue', ['diallo']);
        await nextTick();
        await nextTick();
        await wrapper.get(appliquer).trigger('click');

        expect(routerGet).toHaveBeenCalledWith(
            '/depenses',
            { proprietaire_id: 'diallo', vehicule_ids: ['fanta'] },
            expect.anything(),
        );
    });
});

describe('DataFilters — panneau à côté d’une barre rapide (trigger-only + quickBar)', () => {
    const champsBarre: FilterField[] = [
        {
            key: 'statut',
            label: 'Statut',
            type: 'select',
            options: [{ value: 'livree', label: 'Livrée' }],
        },
        { key: 'client', label: 'Client', type: 'text' },
        { key: 'recherche', label: 'Recherche', type: 'text', inline: true },
        { key: 'livreur', label: 'Livreur', type: 'text', inline: true },
    ];

    const valeursAppliquees = {
        statut: 'livree',
        recherche: 'VTE-1',
        livreur: 'Diallo',
    };

    const monterPanneau = (quickBar = true) =>
        shallowMount(DataFilters, {
            props: {
                url: '/backoffice/ventes',
                values: valeursAppliquees,
                fields: champsBarre,
                resultCount: 3,
                triggerOnly: true,
                quickBar,
                savedFilterScope: 'ventes',
            },
            global: { renderStubDefaultSlot: true },
        });

    beforeEach(() => routerGet.mockClear());

    it('garde le libellé exact « Filtres » sur le bouton du panneau', () => {
        expect(monterPanneau().getComponent(FilterDrawer).props('title')).toBe(
            'Filtres',
        );
    });

    it('n’affiche pas dans le panneau les champs de la barre rapide', () => {
        const wrapper = monterPanneau();

        expect(
            wrapper.find('[data-testid="filter-field-statut"]').exists(),
        ).toBe(true);
        expect(
            wrapper.find('[data-testid="filter-field-client"]').exists(),
        ).toBe(true);
        expect(
            wrapper.find('[data-testid="filter-field-recherche"]').exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-testid="filter-field-livreur"]').exists(),
        ).toBe(false);
    });

    it('les garde dans le panneau sans barre rapide (comportement inchangé)', () => {
        const wrapper = monterPanneau(false);

        expect(
            wrapper.find('[data-testid="filter-field-livreur"]').exists(),
        ).toBe(true);
        expect(wrapper.getComponent(FilterDrawer).props('activeCount')).toBe(3);
    });

    it('ne compte dans le badge que les critères du panneau', () => {
        expect(
            monterPanneau().getComponent(FilterDrawer).props('activeCount'),
        ).toBe(1);
    });

    it('conserve les filtres rapides en appliquant le panneau', () => {
        monterPanneau().getComponent(FilterDrawer).vm.$emit('apply');

        expect(routerGet).toHaveBeenCalledWith(
            '/backoffice/ventes',
            {
                statut: 'livree',
                recherche: 'VTE-1',
                livreur: 'Diallo',
                all: '1',
            },
            expect.anything(),
        );
    });

    it('« Réinitialiser » du panneau n’efface pas les filtres rapides', () => {
        monterPanneau().getComponent(FilterDrawer).vm.$emit('reset');

        expect(routerGet).toHaveBeenCalledWith(
            '/backoffice/ventes',
            { recherche: 'VTE-1', livreur: 'Diallo', all: '1' },
            expect.anything(),
        );
    });

    it('retirer la vue enregistrée efface tout, barre rapide comprise', () => {
        monterPanneau().getComponent(SavedViews).vm.$emit('clear');

        expect(routerGet).toHaveBeenCalledWith(
            '/backoffice/ventes',
            { all: '1' },
            expect.anything(),
        );
    });
});

describe('DataFilters — Agence déclarée comme champ de la barre rapide (Stock)', () => {
    const sites = [
        { id: 'site-a', nom: 'Matoto' },
        { id: 'site-b', nom: 'Cba' },
    ];
    const champs: FilterField[] = [
        {
            key: 'site_ids',
            label: 'Agence',
            type: 'multi-select',
            inline: true,
            options: sites.map((s) => ({ value: s.id, label: s.nom })),
        },
        {
            key: 'stock_statut',
            label: 'État du stock',
            type: 'select',
            options: [{ value: 'rupture', label: 'Rupture de stock' }],
        },
    ];

    const monterPanneau = (values: Record<string, unknown>) =>
        shallowMount(DataFilters, {
            props: {
                url: '/backoffice/produits/stock',
                values,
                sites,
                fields: champs,
                resultCount: 3,
                triggerOnly: true,
                quickBar: true,
                hideAgenceSelector: true,
                savedFilterScope: 'stock',
            },
            global: { renderStubDefaultSlot: true },
        });

    beforeEach(() => routerGet.mockClear());

    it('ne compte pas dans le badge l’agence choisie dans la barre', () => {
        const wrapper = monterPanneau({
            site_ids: ['site-b'],
            stock_statut: 'rupture',
        });

        expect(wrapper.getComponent(FilterDrawer).props('activeCount')).toBe(1);
    });

    it('conserve l’agence de la barre en appliquant le panneau', () => {
        monterPanneau({ site_ids: ['site-b'] })
            .getComponent(FilterDrawer)
            .vm.$emit('apply');

        expect(routerGet).toHaveBeenCalledWith(
            '/backoffice/produits/stock',
            { site_ids: ['site-b'], all: '1' },
            expect.anything(),
        );
    });
});

describe('DataFilters — aide d’un champ du tiroir', () => {
    const tiroirOuvert = {
        props: ['title', 'activeCount', 'applyDisabled'],
        template: '<div><slot /></div>',
    };
    const aide = {
        props: ['label'],
        template:
            '<span data-testid="aide-champ" :aria-label="label"><slot /></span>',
    };

    const monterAvecAide = (texte?: string) =>
        shallowMount(DataFilters, {
            props: {
                url: '/liste',
                values: {},
                resultCount: 0,
                triggerOnly: true,
                fields: [
                    {
                        key: 'proprietaire_id',
                        label: 'Propriétaire',
                        type: 'select',
                        options: [{ value: 'p1', label: 'Diallo' }],
                        aide: texte,
                    },
                ],
            },
            global: {
                stubs: {
                    FilterBar: barreComplete,
                    FilterDrawer: tiroirOuvert,
                    InfoTooltip: aide,
                    // Teleport désactivé (sans cible) : le tiroir reste dans le composant.
                    teleport: false,
                },
            },
        });

    it('affiche l’infobulle à côté du libellé, hors de l’élément label', () => {
        const wrapper = monterAvecAide('Règle propre à chaque famille.');

        const bulle = wrapper.get('[data-testid="aide-champ"]');
        expect(bulle.text()).toBe('Règle propre à chaque famille.');
        expect(bulle.attributes('aria-label')).toBe('Aide : Propriétaire');
        // Un bouton dans un <label> sans `for` serait activé par un clic sur le libellé.
        expect(bulle.element.closest('label')).toBeNull();
    });

    it('n’affiche aucune infobulle sans aide', () => {
        expect(
            monterAvecAide().find('[data-testid="aide-champ"]').exists(),
        ).toBe(false);
    });
});
