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
const SelectStub = champ('SelectStub');
const CommentaireStub = champ('CommentaireStub');
const DateStub = champ('DateStub');

const MOTIFS = [
    {
        value: 'erreur_destination_initiale',
        label: 'Erreur de destination initiale',
    },
    {
        value: 'demande_site_destinataire',
        label: 'Demande du site destinataire',
    },
    { value: 'demande_direction', label: 'Demande de la direction' },
    { value: 'autre', label: 'Autre' },
];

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
    motifs: MOTIFS,
};

function monter(props: Record<string, unknown> = {}) {
    return mount(ChangerDestinationDialog, {
        props: { ...PROPS, ...props },
        global: {
            stubs: {
                Dialog: DialogStub,
                Select: SelectStub,
                Textarea: CommentaireStub,
                InputText: DateStub,
            },
        },
    });
}

/** Les deux listes de la fenêtre, dans l'ordre : nouvelle destination, puis motif. */
function site(wrapper: VueWrapper) {
    return wrapper.findAllComponents(SelectStub)[0];
}

function motif(wrapper: VueWrapper) {
    return wrapper.findAllComponents(SelectStub)[1];
}

async function choisir(
    champ: ReturnType<typeof site>,
    valeur: unknown,
): Promise<void> {
    champ.vm.$emit('update:modelValue', valeur);
    await nextTick();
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

async function remplir(
    wrapper: VueWrapper,
    {
        code = 'demande_direction',
        commentaire = '',
        date = '',
    }: { code?: string; commentaire?: string; date?: string } = {},
): Promise<void> {
    await choisir(site(wrapper), 'site-lambanyi');
    await choisir(motif(wrapper), code);
    await saisir(wrapper, CommentaireStub, commentaire);
    await saisir(wrapper, DateStub, date);
}

function libelleCommentaire(wrapper: VueWrapper): string {
    return wrapper
        .find('[data-testid="changer-destination-commentaire-label"]')
        .text();
}

function donneesEnvoyees(): Record<string, unknown> {
    return vi.mocked(router.post).mock.calls[0][1] as Record<string, unknown>;
}

describe('ChangerDestinationDialog', () => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    it("affiche le transfert en lecture seule, sans l'avertissement, et s'ouvre sans motif présélectionné", () => {
        const wrapper = monter();

        expect(wrapper.text()).toContain('TRF-071226-001');
        expect(wrapper.text()).toContain('Matoto');
        expect(wrapper.text()).toContain('Sonfonia');
        expect(
            wrapper
                .find('[data-testid="changer-destination-avertissement"]')
                .exists(),
        ).toBe(false);
        expect(site(wrapper).props('modelValue')).toBeNull();
        expect(motif(wrapper).props('modelValue')).toBeNull();
        expect(wrapper.findComponent(CommentaireStub).props('modelValue')).toBe(
            '',
        );
        expect(libelleCommentaire(wrapper)).toBe('Commentaire (facultatif)');
    });

    it('propose les sites inactifs avec leur statut', () => {
        const wrapper = monter();

        expect(site(wrapper).vm.$attrs.options).toEqual([
            { value: 'site-lambanyi', label: 'Lambanyi' },
            { value: 'site-kipe', label: 'Kipé (Inactive)' },
        ]);
    });

    it('propose exactement les quatre motifs du serveur, dans leur ordre', () => {
        const wrapper = monter();

        expect(motif(wrapper).vm.$attrs.options).toEqual(MOTIFS);
    });

    it('remet le motif et le commentaire à zéro à chaque ouverture', async () => {
        const wrapper = monter();
        await remplir(wrapper, { code: 'autre', commentaire: 'Texte' });

        await wrapper.setProps({ visible: false });
        await wrapper.setProps({ visible: true });

        expect(motif(wrapper).props('modelValue')).toBeNull();
        expect(wrapper.findComponent(CommentaireStub).props('modelValue')).toBe(
            '',
        );
    });

    it('refuse une destination vide, un motif absent et une date passée, sans rien envoyer', async () => {
        const wrapper = monter();

        await saisir(wrapper, DateStub, '2026-12-06');
        await cliquer(wrapper, 'Continuer');

        expect(wrapper.text()).toContain('Choisissez la nouvelle destination.');
        expect(wrapper.text()).toContain('Choisissez le motif du changement.');
        expect(wrapper.text()).toContain(
            "ne peut pas être antérieure à aujourd'hui",
        );
        expect(wrapper.text()).not.toContain('Confirmer le changement');
        expect(router.post).not.toHaveBeenCalled();
    });

    it.each(['', '    '])(
        'avec « Autre », exige un commentaire (saisie %j)',
        async (commentaire) => {
            const wrapper = monter();
            await remplir(wrapper, { code: 'autre', commentaire });

            expect(libelleCommentaire(wrapper)).toBe('Commentaire *');
            await cliquer(wrapper, 'Continuer');

            expect(wrapper.text()).toContain(
                'Précisez la raison du changement de destination.',
            );
            expect(wrapper.text()).not.toContain('Confirmer le changement');
            expect(router.post).not.toHaveBeenCalled();
        },
    );

    it("rend le commentaire facultatif quand on quitte « Autre », et retire l'erreur", async () => {
        const wrapper = monter();
        await remplir(wrapper, { code: 'autre' });
        await cliquer(wrapper, 'Continuer');
        expect(wrapper.text()).toContain('Précisez la raison');

        await choisir(motif(wrapper), 'erreur_destination_initiale');

        expect(libelleCommentaire(wrapper)).toBe('Commentaire (facultatif)');
        expect(wrapper.text()).not.toContain('Précisez la raison');
        await cliquer(wrapper, 'Continuer');
        expect(wrapper.text()).toContain('Confirmer le changement');
    });

    it.each([
        'erreur_destination_initiale',
        'demande_site_destinataire',
        'demande_direction',
    ])(
        'envoie le motif %s sans commentaire, et aucune date quand elle n’est pas modifiée',
        async (code) => {
            const wrapper = monter();
            await remplir(wrapper, { code });
            await cliquer(wrapper, 'Continuer');
            await cliquer(wrapper, 'Confirmer le changement');

            expect(router.post).toHaveBeenCalledTimes(1);
            const [url] = vi.mocked(router.post).mock.calls[0];
            expect(url).toBe('/backoffice/logistique/t1/destination');
            expect(donneesEnvoyees()).toEqual({
                destination_attendue_id: 'site-sonfonia',
                nouvelle_destination_id: 'site-lambanyi',
                motif: code,
                commentaire: null,
                date_arrivee_prevue: null,
            });
        },
    );

    it('envoie « Autre » avec le commentaire nettoyé, affiché à la confirmation', async () => {
        const wrapper = monter();
        await remplir(wrapper, {
            code: 'autre',
            commentaire: '  Route coupée à Sonfonia  ',
        });
        await cliquer(wrapper, 'Continuer');

        expect(router.post).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('Autre');
        expect(wrapper.text()).toContain('Route coupée à Sonfonia');
        expect(wrapper.text()).toContain('Inchangée (10/12/2026)');

        await cliquer(wrapper, 'Confirmer le changement');

        expect(donneesEnvoyees()).toMatchObject({
            motif: 'autre',
            commentaire: 'Route coupée à Sonfonia',
        });
    });

    it('affiche le libellé du motif et le commentaire facultatif à la confirmation', async () => {
        const wrapper = monter();
        await remplir(wrapper, {
            code: 'demande_site_destinataire',
            commentaire: 'Stock bas à Lambanyi',
        });
        await cliquer(wrapper, 'Continuer');

        expect(wrapper.text()).toContain('Demande du site destinataire');
        expect(wrapper.text()).toContain('Stock bas à Lambanyi');
        expect(wrapper.text()).not.toContain('demande_site_destinataire');
    });

    it("n'affiche l'avertissement qu'à la confirmation, et le retire au retour à la saisie", async () => {
        const wrapper = monter();
        const avertissement = () =>
            wrapper.find('[data-testid="changer-destination-avertissement"]');
        await remplir(wrapper);

        await cliquer(wrapper, 'Continuer');
        expect(avertissement().text()).toContain('Avant de confirmer');
        expect(avertissement().text()).toContain(
            'La nouvelle destination devient responsable de la réception.',
        );
        expect(avertissement().text()).toContain(
            'perd son droit de réceptionner',
        );
        expect(avertissement().text()).toContain(
            "enregistré définitivement dans l'historique",
        );

        await cliquer(wrapper, 'Modifier');
        expect(avertissement().exists()).toBe(false);
    });

    it("ne montre pas l'avertissement quand la saisie est refusée", async () => {
        const wrapper = monter();

        await cliquer(wrapper, 'Continuer');

        expect(
            wrapper
                .find('[data-testid="changer-destination-avertissement"]')
                .exists(),
        ).toBe(false);
    });

    it('envoie la nouvelle date prévue quand elle est saisie', async () => {
        const wrapper = monter();
        await remplir(wrapper, { date: '2026-12-09' });
        await cliquer(wrapper, 'Continuer');
        await cliquer(wrapper, 'Confirmer le changement');

        expect(donneesEnvoyees().date_arrivee_prevue).toBe('2026-12-09');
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
        await remplir(wrapper, {
            code: 'autre',
            commentaire: '  Route coupée à Sonfonia  ',
        });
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
            commentaire: 'Précisez la raison du changement de destination.',
        });
        options.onFinish();
        await nextTick();

        expect(wrapper.text()).toContain('a changé entre-temps');
        expect(wrapper.text()).toContain('Précisez la raison');
        expect(site(wrapper).props('modelValue')).toBe('site-lambanyi');
        expect(motif(wrapper).props('modelValue')).toBe('autre');
        expect(wrapper.findComponent(CommentaireStub).props('modelValue')).toBe(
            '  Route coupée à Sonfonia  ',
        );
    });
});
