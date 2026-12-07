import { router } from '@inertiajs/vue3';
import { mount, type VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, type Component } from 'vue';
import ChangerDestinationDialog from '../ChangerDestinationDialog.vue';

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
const SiteStub = champ('SiteStub');
const MotifStub = champ('MotifStub');
const DateStub = champ('DateStub');

const PROPS = {
    visible: true,
    transfertId: 't1',
    reference: 'TRF-071226-001',
    siteSourceNom: 'Matoto',
    destinationActuelleId: 'site-sonfonia',
    destinationActuelleNom: 'Sonfonia',
    dateArriveePrevue: '10/12/2026',
    dateDuJour: '2026-12-07',
    destinations: [
        { id: 'site-lambanyi', nom: 'Lambanyi', statut_label: null },
        { id: 'site-kipe', nom: 'Kipé', statut_label: 'Inactive' },
    ],
};

function monter(props: Record<string, unknown> = {}) {
    return mount(ChangerDestinationDialog, {
        props: { ...PROPS, ...props },
        global: {
            stubs: {
                Dialog: DialogStub,
                Select: SiteStub,
                Textarea: MotifStub,
                InputText: DateStub,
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

async function cliquer(wrapper: VueWrapper, libelle: string): Promise<void> {
    await wrapper
        .findAll('button')
        .find((b) => b.text().includes(libelle))!
        .trigger('click');
}

async function remplir(wrapper: VueWrapper, date = ''): Promise<void> {
    await saisir(wrapper, SiteStub, 'site-lambanyi');
    await saisir(wrapper, MotifStub, '  Route coupée à Sonfonia  ');
    await saisir(wrapper, DateStub, date);
}

describe('ChangerDestinationDialog', () => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    it("affiche le transfert en lecture seule, l'avertissement, et s'ouvre sans motif prérempli", () => {
        const wrapper = monter();

        expect(wrapper.text()).toContain('TRF-071226-001');
        expect(wrapper.text()).toContain('Matoto');
        expect(wrapper.text()).toContain('Sonfonia');
        expect(
            wrapper
                .find('[data-testid="changer-destination-avertissement"]')
                .text(),
        ).toContain('perd son droit de réceptionner');
        expect(wrapper.findComponent(MotifStub).props('modelValue')).toBe('');
        expect(wrapper.findComponent(SiteStub).props('modelValue')).toBeNull();
    });

    it('propose les sites inactifs avec leur statut', () => {
        const wrapper = monter();

        const options = (wrapper.findComponent(SiteStub).vm.$attrs.options ??
            []) as { value: string; label: string }[];
        expect(options).toEqual([
            { value: 'site-lambanyi', label: 'Lambanyi' },
            { value: 'site-kipe', label: 'Kipé (Inactive)' },
        ]);
    });

    it("refuse une destination vide, un motif fait d'espaces et une date passée, sans rien envoyer", async () => {
        const wrapper = monter();

        await saisir(wrapper, MotifStub, '    ');
        await saisir(wrapper, DateStub, '2026-12-06');
        await cliquer(wrapper, 'Continuer');

        expect(wrapper.text()).toContain('Choisissez la nouvelle destination.');
        expect(wrapper.text()).toContain(
            'Le motif du changement est obligatoire.',
        );
        expect(wrapper.text()).toContain(
            "ne peut pas être antérieure à aujourd'hui",
        );
        expect(router.post).not.toHaveBeenCalled();
    });

    it("demande une confirmation explicite avant d'envoyer", async () => {
        const wrapper = monter();
        await remplir(wrapper);

        await cliquer(wrapper, 'Continuer');

        expect(router.post).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('Route coupée à Sonfonia');
        expect(wrapper.text()).toContain('Inchangée (10/12/2026)');
    });

    it("envoie la destination affichée, le motif nettoyé, et aucune date quand elle n'est pas modifiée", async () => {
        const wrapper = monter();
        await remplir(wrapper);
        await cliquer(wrapper, 'Continuer');

        await cliquer(wrapper, 'Confirmer le changement');

        expect(router.post).toHaveBeenCalledTimes(1);
        const [url, donnees] = vi.mocked(router.post).mock.calls[0];
        expect(url).toBe('/backoffice/logistique/t1/destination');
        expect(donnees).toEqual({
            destination_attendue_id: 'site-sonfonia',
            nouvelle_destination_id: 'site-lambanyi',
            motif: 'Route coupée à Sonfonia',
            date_arrivee_prevue: null,
        });
    });

    it('envoie la nouvelle date prévue quand elle est saisie', async () => {
        const wrapper = monter();
        await remplir(wrapper, '2026-12-09');
        await cliquer(wrapper, 'Continuer');
        await cliquer(wrapper, 'Confirmer le changement');

        expect(
            (vi.mocked(router.post).mock.calls[0][1] as Record<string, unknown>)
                .date_arrivee_prevue,
        ).toBe('2026-12-09');
    });

    it("n'envoie qu'une fois en cas de double clic", async () => {
        const wrapper = monter();
        await remplir(wrapper);
        await cliquer(wrapper, 'Continuer');

        const { confirmer } = wrapper.vm as unknown as {
            confirmer: () => void;
        };
        confirmer();
        confirmer();

        expect(router.post).toHaveBeenCalledTimes(1);
    });

    it('revient à la saisie en gardant les valeurs quand le serveur refuse', async () => {
        const wrapper = monter();
        await remplir(wrapper);
        await cliquer(wrapper, 'Continuer');
        await cliquer(wrapper, 'Confirmer le changement');

        const options = vi.mocked(router.post).mock.calls[0][2] as {
            onError: (errors: Record<string, string>) => void;
            onFinish: () => void;
            preserveState: unknown;
        };
        expect(options.preserveState).toBe('errors');
        options.onError({
            nouvelle_destination_id:
                "La destination de ce transfert a changé entre-temps : rien n'a été enregistré. Actualisez la page.",
        });
        options.onFinish();
        await nextTick();

        expect(wrapper.text()).toContain('a changé entre-temps');
        expect(wrapper.findComponent(SiteStub).props('modelValue')).toBe(
            'site-lambanyi',
        );
        expect(wrapper.findComponent(MotifStub).props('modelValue')).toBe(
            '  Route coupée à Sonfonia  ',
        );
    });
});
