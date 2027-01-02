import CommandeCarburantField, {
    type BlocageFrequence,
    type CommandeCandidate,
} from '@/components/Depenses/CommandeCarburantField.vue';
import { flushPromises, mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { afterEach, describe, expect, it, vi } from 'vitest';

const vente: CommandeCandidate = {
    type: 'vente',
    id: 'v1',
    reference: 'VTE-161026-002',
    code_abrege: '16-002',
    nature_label: 'Vente',
    date: '2026-10-16',
    statut: 'livree',
    statut_label: 'Livrée',
    detail: 'Thierno',
    depenses_liees: 0,
};
const transfert: CommandeCandidate = {
    ...vente,
    type: 'transfert',
    id: 't1',
    reference: 'TRF-161026-001',
    code_abrege: '16-001',
    nature_label: 'Transfert logistique',
    detail: 'Matoto → Kipé',
};

function repondre(
    candidats: CommandeCandidate[],
    message: string | null = null,
    blocage_frequence: BlocageFrequence | null = null,
) {
    const fetchMock = vi.fn().mockResolvedValue({
        ok: true,
        json: async () => ({ candidats, message, blocage_frequence }),
    });
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

function monter(props: Record<string, unknown> = {}) {
    return mount(CommandeCarburantField, {
        props: {
            vehiculeId: 'veh-1',
            dateDepense: '2026-10-16',
            siteId: 'site-1',
            selection: null,
            ...props,
        },
        attachTo: document.body,
        global: {
            plugins: [PrimeVue],
            stubs: {
                IconField: { template: '<div><slot /></div>' },
                InputIcon: { template: '<span><slot /></span>' },
                InputText: {
                    props: ['modelValue'],
                    emits: ['update:modelValue'],
                    template:
                        '<input :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
                },
                StatusDot: {
                    props: ['status', 'label'],
                    template: '<span>{{ label }}</span>',
                },
            },
        },
    });
}

const resultats = (wrapper: ReturnType<typeof monter>) =>
    wrapper.findAll('[role="option"]').map((o) => o.attributes('data-cle'));

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('CommandeCarburantField', () => {
    it('charge les commandes du véhicule, du jour et de l’agence', async () => {
        const fetchMock = repondre([vente]);
        monter();
        await flushPromises();

        const url = fetchMock.mock.calls[0][0] as string;
        expect(url).toContain('vehicule_id=veh-1');
        expect(url).toContain('date_depense=2026-10-16');
        expect(url).toContain('site_id=site-1');
    });

    it('affiche toutes les commandes dès le focus du champ de recherche', async () => {
        repondre([vente, transfert]);
        const wrapper = monter();
        await flushPromises();

        await wrapper.find('#dep-commande').trigger('focus');

        expect(resultats(wrapper)).toEqual(['vente:v1', 'transfert:t1']);
    });

    it('filtre pendant la saisie par code abrégé, référence ou client', async () => {
        repondre([vente, transfert]);
        const wrapper = monter();
        await flushPromises();
        const champ = wrapper.find('#dep-commande');

        await champ.setValue('16-001');
        expect(resultats(wrapper)).toEqual(['transfert:t1']);

        await champ.setValue('vte-161026');
        expect(resultats(wrapper)).toEqual(['vente:v1']);

        await champ.setValue('thierno');
        expect(resultats(wrapper)).toEqual(['vente:v1']);

        await champ.setValue('zzz');
        expect(resultats(wrapper)).toEqual([]);
        expect(
            wrapper.find('[data-testid="commande-carburant-resultats"]').text(),
        ).toContain('Aucun résultat pour');
    });

    it('cliquer un résultat choisit la commande, sans choix automatique avant', async () => {
        repondre([vente]);
        const wrapper = monter();
        await flushPromises();
        expect(wrapper.emitted('update:selection')).toBeUndefined();

        await wrapper.find('#dep-commande').trigger('focus');
        await wrapper.find('[data-cle="vente:v1"]').trigger('click');

        expect(wrapper.emitted('update:selection')?.at(-1)).toEqual([vente]);
    });

    it('choisit au clavier (flèches + Entrée)', async () => {
        repondre([vente, transfert]);
        const wrapper = monter();
        await flushPromises();
        const champ = wrapper.find('#dep-commande');

        await champ.trigger('focus');
        await champ.trigger('keydown', { key: 'ArrowDown' });
        await champ.trigger('keydown', { key: 'Enter' });

        expect(wrapper.emitted('update:selection')?.at(-1)).toEqual([
            transfert,
        ]);
    });

    it('affiche une aide courte quand le véhicule n’a aucune commande', async () => {
        repondre(
            [],
            'Aucune commande de ce véhicule le 17/10/2026 pour l’agence Matoto.',
        );
        const wrapper = monter();
        await flushPromises();

        expect(
            wrapper.find('[data-testid="commande-carburant-message"]').text(),
        ).toContain('Aucune commande ne correspond à cette sélection.');
    });

    it('conserve la commande déjà rattachée à l’ouverture de la modification', async () => {
        repondre([]);
        const wrapper = monter({ selection: vente });
        await flushPromises();

        expect(wrapper.emitted('update:selection')).toBeUndefined();
        expect(
            wrapper.find('[data-testid="commande-carburant-selection"]').text(),
        ).toContain('VTE-161026-002');
    });

    it('retire la commande quand l’agence change et qu’elle n’y figure plus', async () => {
        const fetchMock = repondre([vente]);
        const wrapper = monter({ selection: vente });
        await flushPromises();

        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({ candidats: [], message: null }),
        });
        await wrapper.setProps({ siteId: 'site-2' });
        await flushPromises();

        expect(fetchMock.mock.calls.at(-1)?.[0]).toContain('site_id=site-2');
        expect(wrapper.emitted('update:selection')?.at(-1)).toEqual([null]);
    });

    it('garde la commande si elle reste rattachable', async () => {
        repondre([vente]);
        const wrapper = monter({ selection: vente });
        await flushPromises();

        await wrapper.setProps({ siteId: 'site-1b' });
        await flushPromises();

        expect(wrapper.emitted('update:selection')).toBeUndefined();
    });

    it('sans agence, n’envoie pas de filtre agence', async () => {
        const fetchMock = repondre([]);
        monter({ siteId: '' });
        await flushPromises();

        expect(fetchMock.mock.calls[0][0]).not.toContain('site_id');
    });

    it('ne propose aucune option « sans commande » : la commande est obligatoire', async () => {
        repondre([]);
        const wrapper = monter();
        await flushPromises();

        expect(wrapper.find('#dep-sans-commande').exists()).toBe(false);
        expect(wrapper.find('#dep-motif-sans-commande').exists()).toBe(false);
        expect(
            wrapper.find('[data-testid="commande-carburant-message"]').text(),
        ).toContain('Vérifiez le véhicule, la date et l’agence.');
    });

    it('une commande déjà rattachée à une autre dépense est grisée et non sélectionnable', async () => {
        repondre([{ ...vente, depenses_liees: 1 }, transfert]);
        const wrapper = monter();
        await flushPromises();
        const champ = wrapper.find('#dep-commande');

        await champ.trigger('focus');
        const prise = wrapper.find('[data-cle="vente:v1"]');
        expect(prise.attributes('disabled')).toBeDefined();
        expect(prise.text()).toContain('Déjà rattachée à une autre dépense');

        await prise.trigger('click');
        await champ.trigger('keydown', { key: 'Enter' });
        expect(wrapper.emitted('update:selection')).toBeUndefined();

        await wrapper.find('[data-cle="transfert:t1"]').trigger('click');
        expect(wrapper.emitted('update:selection')?.at(-1)).toEqual([
            transfert,
        ]);
    });

    it('une commande trop proche d’un autre plein est grisée avec le motif du serveur', async () => {
        const motif =
            'Le véhicule doit faire encore 2 commandes avant son prochain plein (dernier plein le 13/12/2026 sur VTE-131226-001 ; 3 commandes entre deux pleins).';
        repondre([{ ...vente, blocage_frequence: motif }, transfert]);
        const wrapper = monter();
        await flushPromises();
        await wrapper.find('input').trigger('focus');

        const bloquee = wrapper.find('[data-cle="vente:v1"]');
        expect(bloquee.attributes('disabled')).toBeDefined();
        expect(
            bloquee
                .find('[data-testid="commande-carburant-blocage-frequence"]')
                .text(),
        ).toBe(motif);
        expect(bloquee.text()).not.toContain('Déjà rattachée');

        await bloquee.trigger('click');
        expect(wrapper.emitted('update:selection')).toBeUndefined();
    });

    it('aucune commande sélectionnable à cause de la fréquence : bloc « Plein bloqué » à la place du champ', async () => {
        const motif =
            'Le véhicule doit faire encore 2 commandes avant son prochain plein.';
        repondre([{ ...vente, blocage_frequence: motif }], null, {
            cas: 'precedent',
            message: motif,
            plein: { date: '15/12/2026', reference: 'VTE-151226-001' },
            commandes: 1,
            seuil: 3,
            restantes: 2,
        });
        const wrapper = monter();
        await flushPromises();

        const bloc = wrapper.find('[data-testid="commande-carburant-blocage"]');
        expect(bloc.exists()).toBe(true);
        expect(bloc.text()).toContain('Plein bloqué');
        expect(bloc.text()).toContain('VTE-151226-001');
        expect(bloc.text()).toContain('1 / 3');
        expect(bloc.text()).toContain('Encore à faire');
        expect(wrapper.find('input').exists()).toBe(false);
    });

    it('un plein déjà enregistré après ces commandes : bloc avec le motif du serveur', async () => {
        const motif =
            'Un plein est déjà enregistré le 15/12/2026 sur VTE-151226-004, moins de 3 commandes après celle-ci.';
        repondre([{ ...vente, blocage_frequence: motif }], null, {
            cas: 'suivant',
            message: motif,
            plein: { date: '15/12/2026', reference: 'VTE-151226-004' },
            commandes: 1,
            seuil: 3,
            restantes: 0,
        });
        const wrapper = monter();
        await flushPromises();

        const bloc = wrapper.find('[data-testid="commande-carburant-blocage"]');
        expect(bloc.text()).toContain('un plein suit déjà ces commandes');
        expect(bloc.text()).toContain(motif);
    });

    it('en modification, transmet la dépense pour ne pas griser sa propre commande', async () => {
        const fetchMock = repondre([]);
        monter({ depenseId: 'dep-1' });
        await flushPromises();

        expect(fetchMock.mock.calls[0][0]).toContain('depense_id=dep-1');
    });
});
