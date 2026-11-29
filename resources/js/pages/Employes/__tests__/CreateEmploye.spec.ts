import Create from '@/pages/Employes/Create.vue';
import { flushPromises, shallowMount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

vi.mock('@/composables/useFlashToast', () => ({ useFlashToast: vi.fn() }));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { name: 'AppLayout', template: '<div><slot /></div>' },
}));
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: { template: '<a><slot /></a>' },
    useForm: (donnees: Record<string, unknown>) =>
        reactive({
            ...donnees,
            errors: {},
            processing: false,
            reset: vi.fn(),
            clearErrors: vi.fn(),
            post: vi.fn(),
        }),
}));

const sites = [
    { value: 'S1', label: 'Matoto (MAT)' },
    { value: 'S2', label: 'Kaloum (KAL)' },
];

function monter() {
    return shallowMount(Create, {
        props: {
            type_employe_options: [],
            statut_options: [],
            sites,
            fonctions: [],
            services: [],
            civilite_options: [],
            nationalite_options: [],
            lien_contact_options: [],
        },
    });
}

function reponseRecherche(siteId: string | null) {
    vi.stubGlobal(
        'fetch',
        vi.fn().mockResolvedValue({
            ok: true,
            json: async () => ({
                statut: 'personne',
                telephone: '+224622602693',
                pays: 'Guinée',
                code_pays: 'GN',
                employes: [],
                dossiers_archives: 0,
                personne: {
                    prenom: 'Moussa',
                    nom: 'SIDIBE',
                    nom_complet: 'Moussa SIDIBE',
                    email: null,
                    site_id: siteId,
                    roles: ['utilisateur de l’application'],
                },
            }),
        }),
    );
}

// Accès aux variables du <script setup> (exposées par Vue Test Utils).
type Etat = {
    telephoneSaisi: string;
    telephoneValide: boolean;
    rechercher: () => Promise<void>;
    form: { site_id: string | null };
};

async function rechercher(wrapper: ReturnType<typeof monter>) {
    const vm = wrapper.vm as unknown as Etat;
    vm.telephoneSaisi = '+224622602693';
    vm.telephoneValide = true;
    await vm.rechercher();
    await flushPromises();

    return vm;
}

describe('Nouvel employé — site prérempli', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('reprend le site actuel du compte de la personne', async () => {
        reponseRecherche('S2');
        const vm = await rechercher(monter());

        expect(vm.form.site_id).toBe('S2');
    });

    it('laisse le champ vide sans site connu', async () => {
        reponseRecherche(null);
        const vm = await rechercher(monter());

        expect(vm.form.site_id).toBeNull();
    });

    it('ignore un site absent de la liste proposée', async () => {
        reponseRecherche('INCONNU');
        const vm = await rechercher(monter());

        expect(vm.form.site_id).toBeNull();
    });
});
