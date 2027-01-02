import { mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import TransportDialog from '../partials/TransportDialog.vue';

const envoi = vi.hoisted(() => ({
    put: vi.fn(),
    erreurs: {} as Record<string, string>,
}));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (donnees: Record<string, unknown>) =>
        reactive({
            ...donnees,
            data() {
                return Object.fromEntries(
                    Object.keys(donnees).map((c) => [
                        c,
                        (this as Record<string, unknown>)[c],
                    ]),
                );
            },
            errors: envoi.erreurs,
            processing: false,
            put: envoi.put,
            clearErrors: vi.fn(),
        }),
}));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));

const monter = (transport: Record<string, unknown> = {}) =>
    mount(TransportDialog, {
        props: {
            visible: true,
            transfertId: 9,
            transport: {
                mode_transport: null,
                vehicule_id: null,
                transporteur_nom: '',
                transporteur_telephone: '',
                transport_reference: '',
                ...transport,
            },
            modes: [
                { value: 'flotte', label: 'Véhicule de la flotte' },
                { value: 'autre', label: 'Autre moyen de transport' },
            ],
            vehicules: [],
        },
        global: {
            plugins: [PrimeVue],
            stubs: {
                Dialog: {
                    template: '<div><slot /><slot name="footer" /></div>',
                },
                AutoComplete: true,
                RadioButton: true,
            },
        },
    });

const bouton = (page: ReturnType<typeof monter>) =>
    page.get('[data-testid="transport-enregistrer"]');

describe('fenêtre « Transport du transfert »', () => {
    beforeEach(() => {
        envoi.put.mockReset();
        envoi.erreurs = {};
    });

    it('le moyen de transport est obligatoire ici', () => {
        const page = monter();

        expect(bouton(page).attributes('disabled')).toBeDefined();
        expect(page.get('[data-testid="transport-manques"]').text()).toContain(
            'le moyen de transport',
        );
        expect(page.find('[data-testid="mode-plus-tard"]').exists()).toBe(
            false,
        );
    });

    it('envoie le transport complet au serveur', async () => {
        const page = monter({ mode_transport: 'autre' });
        expect(bouton(page).attributes('disabled')).toBeDefined();

        await page.get('#transporteur-nom').setValue('Porteur Kindia');
        await bouton(page).trigger('click');

        expect(envoi.put).toHaveBeenCalledOnce();
        expect(envoi.put.mock.calls[0][0]).toBe(
            '/backoffice/logistique/9/transport',
        );
    });

    it('affiche le refus de capacité renvoyé par le serveur', () => {
        envoi.erreurs = { lignes: 'Charge totale 1 050 kg' };

        expect(monter().get('[role="alert"]').text()).toContain('1 050 kg');
    });
});
