import ContratsCreate from '@/pages/Contrats/Create.vue';
import { shallowMount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

const permissions = new Set<string>();
vi.mock('@/composables/usePermissions', () => ({
    usePermissions: () => ({ can: (p: string) => permissions.has(p) }),
}));
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    useForm: (donnees: Record<string, unknown>) =>
        reactive({
            ...donnees,
            errors: {},
            processing: false,
            transform: () => ({ post: vi.fn() }),
            clearErrors: vi.fn(),
        }),
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const employes = [
    { value: 'E1', label: 'Aissatou BAH (000001)', contrat_actif: null },
    {
        value: 'E2',
        label: 'Fatoumata SIDIBÉ (653228)',
        contrat_actif: {
            id: 'C2',
            type_contrat_label: 'CDI',
            date_debut: '01/11/2026',
        },
    },
];

const monter = (
    employeId: string,
    modelesAbsents: Record<string, string> = {},
) =>
    shallowMount(ContratsCreate, {
        props: {
            employes,
            type_contrat_options: [],
            statut_contrat_options: [],
            unites_periode_essai: [],
            employe_id_prefill: employeId,
            pdg: {
                nom: 'Moussa SIDIBE',
                qualite: 'Président-directeur général',
            },
            message_pdg_absent: '',
            modeles_absents: modelesAbsents,
            primes_contrat: null,
        },
        global: { renderStubDefaultSlot: true },
    });

describe('Contrats — création, contrat actif existant', () => {
    beforeEach(() => permissions.clear());

    it('signale le contrat actif dès le choix et masque le reste du formulaire', () => {
        permissions.add('rh-contrats.update');
        const wrapper = monter('E2');

        const alerte = wrapper.find('[data-testid="contrat-actif-existant"]');
        expect(alerte.exists()).toBe(true);
        expect(alerte.text()).toContain('CDI depuis le 01/11/2026');
        expect(alerte.html()).toContain('/backoffice/contrats/C2/edit');
        expect(wrapper.text()).not.toContain('Date de début');
        expect(
            wrapper
                .find('[data-testid="creer-contrat"]')
                .attributes('disabled'),
        ).toBe('true');
    });

    it('ne propose pas le lien vers le contrat sans le droit de le modifier', () => {
        const alerte = monter('E2').find(
            '[data-testid="contrat-actif-existant"]',
        );
        expect(alerte.html()).not.toContain('/backoffice/contrats/C2/edit');
    });

    it('laisse le formulaire complet pour un employé sans contrat actif', () => {
        const wrapper = monter('E1');

        expect(
            wrapper.find('[data-testid="contrat-actif-existant"]').exists(),
        ).toBe(false);
        expect(wrapper.text()).toContain('Date de début');
        expect(
            wrapper
                .find('[data-testid="creer-contrat"]')
                .attributes('disabled'),
        ).toBe('false');
    });
});

describe('Contrats — création, modèle de contrat absent', () => {
    const message =
        'Aucun modèle de CDI actif : un administrateur doit le relire et l’activer dans Paramètres → RH → Modèles de contrat.';

    beforeEach(() => permissions.clear());

    it('signale dès l’ouverture le modèle absent du type choisi et bloque la saisie', () => {
        permissions.add('rh-referentiels.gerer');
        const wrapper = monter('', { cdi: message });

        const alerte = wrapper.find('[data-testid="modele-absent"]');
        expect(alerte.exists()).toBe(true);
        expect(alerte.text()).toContain(message);
        expect(alerte.html()).toContain('/backoffice/modeles-contrat');
        expect(wrapper.text()).not.toContain('Date de début');
        expect(
            wrapper
                .find('[data-testid="creer-contrat"]')
                .attributes('disabled'),
        ).toBe('true');
    });

    it('ne propose pas le lien vers les modèles sans le droit de les gérer', () => {
        const alerte = monter('', { cdi: message }).find(
            '[data-testid="modele-absent"]',
        );
        expect(alerte.html()).not.toContain('/backoffice/modeles-contrat');
    });

    it('laisse la saisie ouverte quand seul un autre type n’a pas de modèle', () => {
        const wrapper = monter('E1', { cdd: 'Aucun modèle de CDD actif' });

        expect(wrapper.find('[data-testid="modele-absent"]').exists()).toBe(
            false,
        );
        expect(wrapper.text()).toContain('Date de début');
    });
});
