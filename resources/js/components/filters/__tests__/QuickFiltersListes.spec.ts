import type { FilterField } from '@/components/filters/DataFilters.vue';
import QuickFilters from '@/components/filters/QuickFilters.vue';
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';

const routerGet = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    router: { get: routerGet },
}));

// Liste factice : expose les props reçues et émet le choix comme FilterMultiSelect.
const ListeFactice = defineComponent({
    name: 'FilterMultiSelect',
    props: {
        modelValue: { type: Array, default: () => [] },
        options: { type: Array, default: () => [] },
        placeholder: { type: String, default: '' },
        disabled: { type: Boolean, default: false },
        singleSelect: { type: Boolean, default: false },
        appendTo: { type: String, default: 'self' },
    },
    emits: ['update:modelValue'],
    setup: (props) => () =>
        h('span', {
            'data-liste': props.placeholder,
            'data-valeur': (props.modelValue as string[]).join(','),
            'data-unique': String(props.singleSelect),
            'data-desactivee': String(props.disabled),
            'data-ouverture': props.appendTo,
        }),
});

const agences = [
    { value: 'site-a', label: 'Matoto' },
    { value: 'site-b', label: 'Cba' },
    { value: 'site-c', label: 'Kouriah' },
];

const champs = (agenceVerrouillee = false): FilterField[] => [
    {
        key: 'recherche',
        label: 'Rechercher dans le stock',
        type: 'text',
        placeholder: 'Rechercher dans le stock…',
        inline: true,
    },
    {
        key: 'site_ids',
        label: 'Agence',
        type: 'multi-select',
        inline: true,
        disabled: agenceVerrouillee,
        options: agences,
    },
    { key: 'search', label: 'Produit ou SKU', type: 'text', inline: true },
    {
        key: 'categorie_id',
        label: 'Catégorie',
        type: 'select',
        inline: true,
        options: [
            { value: 'cat-1', label: 'Boissons' },
            { value: 'cat-2', label: 'Emballages' },
        ],
    },
];

const monter = (
    values: Record<string, unknown> = {},
    agenceVerrouillee = false,
) =>
    mount(QuickFilters, {
        props: {
            url: '/backoffice/produits/stock',
            fields: champs(agenceVerrouillee),
            searchKey: 'recherche',
            values,
            savedFilterScope: 'stock',
            debounce: 0,
        },
        global: { stubs: { FilterMultiSelect: ListeFactice } },
    });

const liste = (wrapper: ReturnType<typeof monter>, libelle: string) =>
    wrapper
        .findAllComponents(ListeFactice)
        .find((l) => l.props('placeholder') === libelle)!;

const dernierAppel = () => routerGet.mock.calls.at(-1)!;

describe('QuickFilters — listes de la barre rapide (Stock)', () => {
    beforeEach(() => routerGet.mockClear());

    it('affiche Agence, Produit ou SKU et Catégorie, puis la recherche à droite', () => {
        const wrapper = monter();

        const ordre = wrapper
            .findAll('[data-testid^="quick-filter-"]')
            .map((el) => el.attributes('data-testid'));
        expect(ordre).toEqual([
            'quick-filter-site_ids',
            'quick-filter-search',
            'quick-filter-categorie_id',
            'quick-filter-recherche',
        ]);
        expect(liste(wrapper, 'Agence').props('singleSelect')).toBe(false);
        expect(liste(wrapper, 'Catégorie').props('singleSelect')).toBe(true);
        // Ouverte dans la page : le cadre arrondi du tableau ne la coupe pas.
        expect(liste(wrapper, 'Agence').props('appendTo')).toBe('body');
    });

    it('restitue les agences et la catégorie appliquées par le serveur', () => {
        const wrapper = monter({
            site_ids: ['site-b'],
            categorie_id: 'cat-2',
        });

        expect(liste(wrapper, 'Agence').props('modelValue')).toEqual([
            'site-b',
        ]);
        expect(liste(wrapper, 'Catégorie').props('modelValue')).toEqual([
            'cat-2',
        ]);
    });

    it('applique un choix d’agences tout de suite, en gardant les autres filtres', async () => {
        const wrapper = monter({ stock_statut: 'rupture', search: 'EAU' });

        liste(wrapper, 'Agence').vm.$emit('update:modelValue', [
            'site-a',
            'site-c',
        ]);
        await nextTick();

        expect(routerGet).toHaveBeenCalledTimes(1);
        const [url, params] = dernierAppel();
        expect(url).toBe('/backoffice/produits/stock');
        expect(params).toEqual({
            stock_statut: 'rupture',
            search: 'EAU',
            site_ids: ['site-a', 'site-c'],
            all: '1',
        });
    });

    it('envoie une seule catégorie', async () => {
        const wrapper = monter();

        liste(wrapper, 'Catégorie').vm.$emit('update:modelValue', ['cat-1']);
        await nextTick();

        expect(dernierAppel()[1]).toEqual({ categorie_id: 'cat-1', all: '1' });
    });

    it('toutes les agences cochées = aucun filtre Agence', async () => {
        const wrapper = monter({ site_ids: ['site-a'] });

        liste(wrapper, 'Agence').vm.$emit('update:modelValue', [
            'site-a',
            'site-b',
            'site-c',
        ]);
        await nextTick();

        expect(dernierAppel()[1]).toEqual({ all: '1' });
    });

    it('« Effacer » vide aussi les listes', async () => {
        const wrapper = monter({
            site_ids: ['site-b'],
            categorie_id: 'cat-1',
            stock_statut: 'rupture',
        });

        await wrapper
            .get('[data-testid="quick-filters-reset"]')
            .trigger('click');

        expect(dernierAppel()[1]).toEqual({
            stock_statut: 'rupture',
            all: '1',
        });
    });

    it('n’affiche « Effacer » que si une liste ou un texte filtre réellement', () => {
        expect(
            monter({ site_ids: [] })
                .find('[data-testid="quick-filters-reset"]')
                .exists(),
        ).toBe(false);
        expect(
            monter({ categorie_id: 'cat-1' })
                .find('[data-testid="quick-filters-reset"]')
                .exists(),
        ).toBe(true);
    });

    it('verrouille la liste Agence quand le serveur impose les agences', () => {
        const wrapper = monter({}, true);

        expect(liste(wrapper, 'Agence').props('disabled')).toBe(true);
    });

    it('ne renvoie rien quand le choix ne change pas', async () => {
        const wrapper = monter({ categorie_id: 'cat-1' });

        liste(wrapper, 'Catégorie').vm.$emit('update:modelValue', ['cat-1']);
        await nextTick();

        expect(routerGet).not.toHaveBeenCalled();
    });
});
