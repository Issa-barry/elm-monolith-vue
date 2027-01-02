import SortieShow from '@/pages/Stock/Sorties/Show.vue';
import { router } from '@inertiajs/vue3';
import { mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

const formulaires = vi.hoisted(
    () =>
        [] as {
            cles: string[];
            post: ReturnType<typeof vi.fn>;
            patch: ReturnType<typeof vi.fn>;
            form: Record<string, unknown>;
        }[],
);

vi.mock('@/composables/useFlashToast', () => ({ useFlashToast: vi.fn() }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        Head: { template: '<span />' },
        Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
        router: { patch: vi.fn() },
        useForm: (donnees: Record<string, unknown>) => {
            const post = vi.fn();
            const patch = vi.fn();
            const form: Record<string, unknown> = reactive({
                ...donnees,
                errors: {},
                processing: false,
                post,
                patch,
                reset: vi.fn(),
                clearErrors: vi.fn(),
                data: () =>
                    Object.fromEntries(
                        Object.keys(donnees).map((cle) => [cle, form[cle]]),
                    ),
            });
            formulaires.push({ cles: Object.keys(donnees), post, patch, form });

            return form;
        },
    };
});
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const HISTORIQUE = [
    {
        id: 'h3',
        le: '19/12/2026 à 11:00',
        par: 'Mamadou DIALLO',
        action: 'Validation',
        statut_avant: 'Demandée',
        statut_apres: 'Validée',
        detail: 'Demande validée, valeur estimée 720 000 GNF',
    },
    {
        id: 'h2',
        le: '19/12/2026 à 10:30',
        par: 'Issa BARRY',
        action: 'Modification',
        statut_avant: 'Demandée',
        statut_apres: 'Demandée',
        detail: 'Pièces : Pneu Michelin × 1 → Pneu Michelin × 2',
    },
    {
        id: 'h1',
        le: '19/12/2026 à 10:15',
        par: 'Issa BARRY',
        action: 'Création',
        statut_avant: null,
        statut_apres: 'Demandée',
        detail: 'Demande créée : Pneu Michelin × 1 — Matoto → Abarry — AA1176',
    },
];

const LIGNE = {
    id: 'l1',
    libelle: 'Pneu Michelin',
    reference: null,
    quantite: 2,
    qte_retournee: 0,
    retournable: 2,
    numero_serie: null,
    repere: null,
    categorie_nom: null,
    valeur_unitaire: 360000,
    montant: 720000,
    disponible: null,
};

const monter = (
    actions: Partial<Record<string, boolean>> = {},
    surcharges: Record<string, unknown> = {},
) =>
    mount(SortieShow, {
        props: {
            sortie: {
                id: 's1',
                numero: 'BS-191226-001',
                statut: 'validee',
                statut_label: 'Validée',
                etat_retour_label: null,
                date_intervention: '19/12/2026',
                date_remise: null,
                date_validation: null,
                site_nom: 'Matoto',
                destination: 'vehicule',
                destination_label: 'Véhicule',
                beneficiaire: 'Abarry — AA1176',
                proprietaire_nom: 'Saoudatou KEITA',
                motif_label: 'Remplacement (usure)',
                observations: null,
                imputation_label: null,
                retenue_label: null,
                montant: 720000,
                montant_estime: 720000,
                montant_estime_partiel: false,
                montant_retourne: null,
                regle_validation: null,
                journal: [],
                historique: HISTORIQUE,
                lignes: [],
                retours: [],
                actions: {
                    modifier: false,
                    valider: false,
                    motif_non_validable: null,
                    remettre: false,
                    annuler: false,
                    retour: false,
                    ...actions,
                },
                ...surcharges,
            },
        },
        global: {
            stubs: {
                Dialog: {
                    props: ['visible', 'header'],
                    template:
                        '<div v-if="visible" data-testid="fenetre">{{ header }}<slot /><slot name="footer" /></div>',
                },
                ListeDeroulante: true,
                Select: true,
                Textarea: true,
            },
        },
    });

const cleDe = (appel: unknown[]) =>
    (appel[appel.length - 1] as { headers: Record<string, string> }).headers[
        'Idempotency-Key'
    ];

const cliquer = async (page: VueWrapper, libelle: string) => {
    const bouton = page
        .get('[data-testid="fenetre"]')
        .findAll('button')
        .find((b) => b.text().includes(libelle))!;
    await bouton.trigger('click');
};

const ouvrirAvec = (action: string) =>
    window.history.replaceState(
        {},
        '',
        `/backoffice/stock/sorties/s1?action=${action}`,
    );

describe('Fiche d’une sortie de stock', () => {
    afterEach(() => window.history.replaceState({}, '', '/'));

    it('sortie entièrement retournée : statut « Remise », mention « Retour intégral », valeur remise et valeur retournée', () => {
        const page = monter(
            {},
            {
                statut: 'remise',
                statut_label: 'Remise',
                etat_retour_label: 'Retour intégral',
                montant: 360000,
                montant_retourne: 360000,
            },
        );

        expect(page.get('h1').text()).toContain('Remise');
        expect(page.get('[data-testid="sortie-etat-retour"]').text()).toBe(
            'Retour intégral',
        );
        expect(page.text()).toContain('Valeur remise');
        expect(page.get('[data-testid="sortie-valeur-retours"]').text()).toBe(
            'Retournée : 360 000 GNF · net après retours : 0 GNF',
        );
    });

    it('sortie remise sans retour : ni mention ni valeur retournée', () => {
        const page = monter(
            {},
            { statut: 'remise', statut_label: 'Remise', montant: 360000 },
        );

        expect(page.find('[data-testid="sortie-etat-retour"]').exists()).toBe(
            false,
        );
        expect(
            page.find('[data-testid="sortie-valeur-retours"]').exists(),
        ).toBe(false);
    });

    it('historique : du plus récent au plus ancien, avec utilisateur, action, statut et détail', () => {
        const lignes = monter()
            .get('[data-testid="historique-sortie"]')
            .findAll('tbody tr')
            .map((tr) => tr.findAll('td').map((td) => td.text()));

        expect(lignes).toEqual([
            [
                '19/12/2026 à 11:00',
                'Mamadou DIALLO',
                'Validation',
                'Demandée → Validée',
                'Demande validée, valeur estimée 720 000 GNF',
            ],
            [
                '19/12/2026 à 10:30',
                'Issa BARRY',
                'Modification',
                'Demandée',
                'Pièces : Pneu Michelin × 1 → Pneu Michelin × 2',
            ],
            [
                '19/12/2026 à 10:15',
                'Issa BARRY',
                'Création',
                'Demandée',
                'Demande créée : Pneu Michelin × 1 — Matoto → Abarry — AA1176',
            ],
        ]);
    });

    it('le menu de la liste ouvre l’action choisie quand elle est permise', async () => {
        ouvrirAvec('remettre');
        const page = monter({ remettre: true });
        await nextTick();

        expect(page.get('[data-testid="fenetre"]').text()).toContain(
            'Remettre les pièces',
        );
    });

    it('un double clic sur « Enregistrer le retour » envoie deux fois la même clé ; une nouvelle fenêtre en donne une autre', async () => {
        formulaires.length = 0;
        const page = monter(
            { retour: true },
            { statut: 'remise', statut_label: 'Remise', lignes: [LIGNE] },
        );
        const retour = formulaires.find((f) => f.cles.includes('ligne_id'))!;
        const envoyer = async () => {
            const bouton = page
                .get('[data-testid="fenetre"]')
                .findAll('button')
                .find((b) => b.text().includes('Enregistrer le retour'))!;
            await bouton.trigger('click');
        };
        const cle = (appel: number) =>
            retour.post.mock.calls[appel][1].headers['Idempotency-Key'];

        await page.get('[data-testid="action-retour"]').trigger('click');
        retour.form.motif = 'Pièce non montée';
        await nextTick();
        await envoyer();
        await envoyer();
        expect(retour.post).toHaveBeenCalledTimes(2);
        expect(retour.post.mock.calls[0][0]).toBe(
            '/backoffice/stock/sorties/s1/retours',
        );
        expect(cle(0)).toMatch(/^[0-9a-f-]{36}$/);
        expect(cle(1)).toBe(cle(0));

        await page.get('[data-testid="action-retour"]').trigger('click');
        retour.form.motif = 'Pièce non montée';
        await nextTick();
        await envoyer();
        expect(cle(2)).not.toBe(cle(0));
    });

    it('« Valider » : un seul envoi tant que la requête est en cours, même clé au nouvel essai, nouvelle clé à la réouverture', async () => {
        const patch = vi.mocked(router.patch);
        patch.mockClear();
        const page = monter({ valider: true }, { statut: 'demandee' });

        await page.get('[data-testid="action-valider"]').trigger('click');
        await cliquer(page, 'Valider');
        await cliquer(page, 'Valider');
        expect(patch).toHaveBeenCalledTimes(1);
        expect(patch.mock.calls[0][0]).toBe(
            '/backoffice/stock/sorties/s1/valider',
        );
        expect(cleDe(patch.mock.calls[0])).toMatch(/^[0-9a-f-]{36}$/);

        // Fin de la requête sans réponse (coupure réseau) : le nouvel essai garde la clé.
        (patch.mock.calls[0][2] as { onFinish: () => void }).onFinish();
        await nextTick();
        await cliquer(page, 'Valider');
        expect(patch).toHaveBeenCalledTimes(2);
        expect(cleDe(patch.mock.calls[1])).toBe(cleDe(patch.mock.calls[0]));

        (patch.mock.calls[1][2] as { onFinish: () => void }).onFinish();
        await nextTick();
        await cliquer(page, 'Fermer');
        expect(page.find('[data-testid="fenetre"]').exists()).toBe(false);
        await page.get('[data-testid="action-valider"]').trigger('click');
        await cliquer(page, 'Valider');
        expect(cleDe(patch.mock.calls[2])).not.toBe(cleDe(patch.mock.calls[0]));
    });

    it('« Remettre » : un double clic envoie deux fois la même clé ; une autre date ou une nouvelle fenêtre en donne une autre', async () => {
        formulaires.length = 0;
        const page = monter({ remettre: true });
        const remise = formulaires.find((f) => f.cles.includes('date_remise'))!;

        await page.get('[data-testid="action-remettre"]').trigger('click');
        await cliquer(page, 'Remettre');
        await cliquer(page, 'Remettre');
        expect(remise.patch).toHaveBeenCalledTimes(2);
        expect(remise.patch.mock.calls[0][0]).toBe(
            '/backoffice/stock/sorties/s1/remettre',
        );
        expect(cleDe(remise.patch.mock.calls[1])).toBe(
            cleDe(remise.patch.mock.calls[0]),
        );

        remise.form.date_remise = '2026-12-01';
        await cliquer(page, 'Remettre');
        expect(cleDe(remise.patch.mock.calls[2])).not.toBe(
            cleDe(remise.patch.mock.calls[0]),
        );

        await cliquer(page, 'Fermer');
        await page.get('[data-testid="action-remettre"]').trigger('click');
        await cliquer(page, 'Remettre');
        const derniere = remise.patch.mock.calls.length - 1;
        expect(cleDe(remise.patch.mock.calls[derniere])).not.toBe(
            cleDe(remise.patch.mock.calls[0]),
        );
    });

    it('« Annuler » : un double clic envoie deux fois la même clé ; une nouvelle fenêtre en donne une autre', async () => {
        formulaires.length = 0;
        const page = monter({ annuler: true });
        const annulation = formulaires.find((f) => f.cles.includes('motif'))!;

        await page.get('[data-testid="action-annuler"]').trigger('click');
        annulation.form.motif = 'Pièce trouvée ailleurs';
        await nextTick();
        await cliquer(page, 'Annuler la sortie');
        await cliquer(page, 'Annuler la sortie');
        expect(annulation.patch).toHaveBeenCalledTimes(2);
        expect(annulation.patch.mock.calls[0][0]).toBe(
            '/backoffice/stock/sorties/s1/annuler',
        );
        expect(cleDe(annulation.patch.mock.calls[1])).toBe(
            cleDe(annulation.patch.mock.calls[0]),
        );

        await cliquer(page, 'Fermer');
        await page.get('[data-testid="action-annuler"]').trigger('click');
        annulation.form.motif = 'Pièce trouvée ailleurs';
        await nextTick();
        await cliquer(page, 'Annuler la sortie');
        expect(cleDe(annulation.patch.mock.calls[2])).not.toBe(
            cleDe(annulation.patch.mock.calls[0]),
        );
    });

    it('une action non permise n’ouvre rien, même demandée dans l’adresse', async () => {
        ouvrirAvec('annuler');
        const page = monter({ annuler: false });
        await nextTick();

        expect(page.find('[data-testid="fenetre"]').exists()).toBe(false);
    });
});
