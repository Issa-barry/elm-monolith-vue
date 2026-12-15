import ReceptionTransfertDialog from '@/pages/Logistique/partials/ReceptionDialog.vue';
import { router } from '@inertiajs/vue3';
import { mount, type VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, type Component } from 'vue';
import ChargementDialog from '../ChargementDialog.vue';
import ReceptionVenteDialog from '../ReceptionDialog.vue';

vi.mock('@inertiajs/vue3', () => ({ router: { post: vi.fn() } }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));

const DialogStub = defineComponent({
    props: { visible: Boolean },
    setup:
        (props, { slots }) =>
        () =>
            props.visible
                ? h('div', [slots.default?.(), h('footer', slots.footer?.())])
                : null,
});

const champ = (nom: string) =>
    defineComponent({
        name: nom,
        props: { modelValue: { type: null, default: null } },
        emits: ['update:modelValue'],
        setup: () => () => h('span'),
    });
const QuantiteStub = champ('QuantiteStub');
const MotifStub = champ('MotifStub');
const TypeStub = champ('TypeStub');

// Les quantités et motifs déjà en base (réception invalidée, brouillon) ne doivent jamais être repris.
const VENTE = {
    id: 'l1',
    produit_nom: 'Pack',
    quantite_demandee: 10,
    quantite_chargee: 10,
    quantite_livree: 9,
    type_ecart: 'manquant',
    commentaire_ecart: 'Ancien motif',
    type_ecart_reception: 'manquant',
    commentaire_ecart_reception: 'Ancien motif',
};

interface Cas {
    nom: string;
    composant: Component;
    props: Record<string, unknown>;
    libelle: string;
    champQuantite: string;
    champType: string;
    champMotif: string;
    /** Champs envoyés en plus des lignes (destination vue, ADR 0077). */
    envoiEnPlus?: Record<string, unknown>;
}

const CAS: Cas[] = [
    {
        nom: 'chargement de vente',
        composant: ChargementDialog,
        props: { commandeId: 'c1', lignes: [VENTE] },
        libelle: 'Valider le chargement',
        champQuantite: 'quantite_chargee',
        champType: 'type_ecart',
        champMotif: 'commentaire_ecart',
    },
    {
        nom: 'réception de vente',
        composant: ReceptionVenteDialog,
        props: { commandeId: 'c1', lignes: [VENTE] },
        libelle: 'Valider la réception',
        champQuantite: 'quantite_livree',
        champType: 'type_ecart_reception',
        champMotif: 'commentaire_ecart_reception',
    },
    {
        nom: 'réception de transfert',
        composant: ReceptionTransfertDialog,
        props: {
            transfertId: 1,
            destinationAttendueId: 'site-sonfonia',
            // 12 chargés, 2 déjà revenus au site source : 10 attendus.
            lignes: [
                {
                    id: 'l1',
                    produit_nom: 'Pack',
                    quantite_chargee: 12,
                    quantite_recue: 9,
                    quantite_retournee: 2,
                    quantite_recevable_max: 10,
                    ecart_type: 'manquant',
                    ecart_motif: 'Ancien motif',
                },
            ],
        },
        libelle: 'Valider la réception',
        champQuantite: 'quantite_recue',
        champType: 'ecart_type',
        champMotif: 'ecart_motif',
        envoiEnPlus: { destination_attendue_id: 'site-sonfonia' },
    },
];

function monter(cas: Cas) {
    return mount(cas.composant, {
        props: { visible: true, typesEcart: [], ...cas.props },
        global: {
            stubs: {
                Dialog: DialogStub,
                InputNumber: QuantiteStub,
                InputText: MotifStub,
                Dropdown: TypeStub,
                Select: TypeStub,
            },
        },
    });
}

async function saisir(
    wrapper: VueWrapper,
    stub: Component,
    valeur: unknown,
): Promise<void> {
    wrapper.findComponent(stub).vm.$emit('update:modelValue', valeur);
    await nextTick();
}

async function valider(wrapper: VueWrapper, cas: Cas): Promise<void> {
    await wrapper
        .findAll('button')
        .find((b) => b.text().includes(cas.libelle))!
        .trigger('click');
}

describe.each(CAS)('$nom', (cas) => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    it("s'ouvre vide, même avec une saisie précédente en base", () => {
        const wrapper = monter(cas);

        expect(
            wrapper.findComponent(QuantiteStub).props('modelValue'),
        ).toBeNull();
        expect(wrapper.findComponent(TypeStub).props('modelValue')).toBeNull();
        expect(wrapper.findComponent(MotifStub).props('modelValue')).toBe('');
        expect(wrapper.text()).toContain('—');
    });

    it("n'envoie rien sans quantité, ni avec un écart sans motif", async () => {
        const wrapper = monter(cas);

        await valider(wrapper, cas);
        expect(wrapper.text()).toContain('saisissez la quantité');

        await saisir(wrapper, QuantiteStub, 0);
        await valider(wrapper, cas);
        expect(wrapper.text()).toContain("indiquez le motif de l'écart (-10)");

        expect(router.post).not.toHaveBeenCalled();
    });

    it('envoie 0 et son motif, une seule fois malgré un double clic', async () => {
        const wrapper = monter(cas);
        await saisir(wrapper, QuantiteStub, 0);
        await saisir(wrapper, MotifStub, '  Rien reçu  ');

        // Deux appels dans le même tour : le bouton n'a pas encore été désactivé à l'écran.
        const { submit } = wrapper.vm as unknown as { submit: () => void };
        submit();
        submit();

        expect(router.post).toHaveBeenCalledTimes(1);
        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            ...cas.envoiEnPlus,
            lignes: [
                {
                    id: 'l1',
                    [cas.champQuantite]: 0,
                    [cas.champType]: 'manquant',
                    [cas.champMotif]: 'Rien reçu',
                },
            ],
        });
    });

    it('accepte une quantité conforme sans motif', async () => {
        const wrapper = monter(cas);
        await saisir(wrapper, QuantiteStub, 10);
        await valider(wrapper, cas);

        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            ...cas.envoiEnPlus,
            lignes: [
                {
                    id: 'l1',
                    [cas.champQuantite]: 10,
                    [cas.champType]: 'conforme',
                    [cas.champMotif]: null,
                },
            ],
        });
    });

    it('une quantité effacée redevient vide, pas 0', async () => {
        const wrapper = monter(cas);
        await saisir(wrapper, QuantiteStub, 10);
        await saisir(wrapper, QuantiteStub, null);
        await valider(wrapper, cas);

        expect(wrapper.findComponent(TypeStub).props('modelValue')).toBeNull();
        expect(router.post).not.toHaveBeenCalled();
    });
});
