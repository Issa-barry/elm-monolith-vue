import TransmissionsPaieShow from '@/pages/TransmissionsPaie/Show.vue';
import { shallowMount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@/composables/usePermissions', () => ({
    usePermissions: () => ({ can: () => true }),
}));
vi.mock('@/composables/useFlashToast', () => ({ useFlashToast: vi.fn() }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));
const { envoyer } = vi.hoisted(() => ({ envoyer: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { post: vi.fn() },
    // Comme Inertia : la fonction de transform() prépare les données envoyées par post().
    useForm: (data: Record<string, unknown>) => {
        let preparer = (d: Record<string, unknown>) => d;
        const form: Record<string, unknown> = {
            ...data,
            errors: {},
            processing: false,
        };
        form.transform = (f: typeof preparer) => {
            preparer = f;
            return form;
        };
        form.post = (url: string) => envoyer(url, preparer(form));
        return form;
    },
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const ligne = {
    id: 'ligne-1',
    origine: 'contrat' as const,
    code: null,
    libelle: 'Salaire de base',
    categorie_label: 'Salaire',
    versement: 'verse' as const,
    du: '01/10/2026',
    au: '31/10/2026',
    jours: 31,
    jours_mois: 31,
    montant_reference: 2500000,
    base_calcul: null,
    taux: null,
    montant: 2248400,
    detail_calcul: 'Mois entier',
    source: 'Contrat',
};

type Salaries = InstanceType<
    typeof TransmissionsPaieShow
>['$props']['salaries'];

const SALARIES: Salaries = [
    {
        employe_id: '01JEMPLOYE',
        salarie: 'Moussa SIDIBE',
        matricule: '751450',
        site: 'Matoto',
        fonction: null,
        total_verse: 3950013,
        total_primes_avantages: 250000,
        lignes: [ligne],
    },
];

const monter = (
    salaries: Salaries = SALARIES,
    surcharge: { quinzaine?: number; libelle_mois?: string } = {},
) =>
    shallowMount(TransmissionsPaieShow, {
        props: {
            transmission: {
                id: '01JTRANSMISSION',
                annee: 2026,
                mois: 10,
                quinzaine: 0,
                libelle_mois: 'Octobre 2026',
                version: 2,
                statut: 'transmise',
                statut_label: 'Validée et figée par les RH',
                motif: null,
                nb_salaries: 1,
                nb_bloquantes: 0,
                nb_avertissements: 0,
                preparee_par: null,
                preparee_le: null,
                validee_par: null,
                validee_le: null,
                transmise_par: null,
                transmise_le: null,
                prise_en_charge_le: null,
                prise_en_charge_reference: null,
                statut_comptabilite: null,
                version_precedente: 1,
                est_figee: true,
                integre: true,
                empreinte: 'abc',
                organisation_complete: true,
                total_verse_organisation: 3950013,
                total_primes_avantages_organisation: 0,
                a_jour: null,
                peut_annuler_validation: false,
                ...surcharge,
            },
            salaries,
            recapitulatif: [
                {
                    cle: 'salaire',
                    element: 'Salaire de base',
                    code: null,
                    categorie_label: 'Salaire',
                    versement: 'verse',
                    nb_salaries: 1,
                    total: 100000000,
                },
            ],
            totaux_visibles: {
                verse: 3950013,
                primes_avantages: 0,
                nb_salaries: 1,
            },
            anomalies: [],
            versions: [],
            ecarts_precedente: [
                {
                    salarie: 'Moussa SIDIBE',
                    element: 'Prime',
                    avant: null,
                    apres: 250000,
                    ecart: -1702300,
                },
            ],
            changements_depuis: [],
            filters: {},
            sites: [],
            peut_agir_toutes_agences: true,
        },
        global: { renderStubDefaultSlot: true },
    });

describe('Transmission de paie — détail', () => {
    it('formate tous les montants avec des espaces normales visibles', () => {
        const texte = monter().text();

        for (const attendu of [
            '3 950 013 GNF',
            '2 500 000 GNF',
            '2 248 400 GNF',
            '100 000 000 GNF',
            'Primes et avantages : 250 000 GNF',
            '0 GNF',
        ]) {
            expect(texte).toContain(attendu);
        }
        // Aucune espace fine ou insécable ne subsiste dans un montant.
        expect(texte).not.toMatch(/\d[  ]\d/);
    });

    it('garde « — » pour un côté d’écart sans montant, et le signe d’un écart négatif', () => {
        const wrapper = monter();
        const cellules = wrapper
            .findAll('table')[0]
            .findAll('tbody td')
            .map((td) => td.text());

        expect(cellules).toEqual([
            'Moussa SIDIBE',
            'Prime',
            '—',
            '250 000 GNF',
            '-1 702 300 GNF',
        ]);
    });

    it('présente le détail par salarié dans un seul tableau, un groupe de lignes par salarié', () => {
        const prime = {
            ...ligne,
            id: 'ligne-2',
            origine: 'affectation' as const,
            libelle: 'vacance',
            categorie_label: 'Prime',
            montant_reference: 200,
            montant: 13,
            detail_calcul: '200 GNF × 2/31 jours',
            source: 'Affectation',
        };
        const wrapper = monter([
            {
                ...SALARIES[0],
                total_verse: 750013,
                total_primes_avantages: 0,
                lignes: [ligne, prime],
            },
            {
                ...SALARIES[0],
                employe_id: '01JAUTRE',
                salarie: 'Fatoumata SIDIBÉ',
                total_verse: 700000,
                total_primes_avantages: 0,
                lignes: [{ ...ligne, id: 'ligne-3' }],
            },
        ]);

        const tableaux = wrapper.findAll(
            '[data-testid="detail-salaries"] table',
        );
        expect(tableaux).toHaveLength(1);

        const groupe = wrapper.find('[data-testid="salarie-01JEMPLOYE"]');
        expect(groupe.findAll('tr')).toHaveLength(2);
        expect(groupe.find('td').attributes('rowspan')).toBe('2');
        expect(groupe.find('td').text()).toContain('Moussa SIDIBE');
        expect(groupe.find('[data-testid="total-salarie"]').text()).toBe(
            '750 013 GNF',
        );

        expect(
            wrapper
                .find(
                    '[data-testid="salarie-01JAUTRE"] [data-testid="total-salarie"]',
                )
                .text(),
        ).toBe('700 000 GNF');
        expect(wrapper.findAll('[data-testid="total-salarie"]')).toHaveLength(
            2,
        );
    });

    it('affiche le total « Primes et avantages » sans l’ajouter au total à verser (ADR 0067)', () => {
        const wrapper = monter();
        const props = wrapper.props();
        wrapper.setProps({
            totaux_visibles: {
                ...props.totaux_visibles,
                primes_avantages: 700000,
            },
        });

        return wrapper.vm.$nextTick().then(() => {
            expect(
                wrapper.find('[data-testid="total-primes-avantages"]').text(),
            ).toBe('700 000 GNF');
            expect(wrapper.text()).toContain('Primes et avantages');
            expect(wrapper.text()).not.toContain('Avantages en nature');
            expect(wrapper.text()).toContain(
                'les deux totaux ne s’additionnent pas',
            );
            // Le total à verser reste celui du serveur, inchangé.
            expect(wrapper.text()).toContain('3 950 013 GNF');
        });
    });

    it.each([0, 1, 2])(
        'ouvre la nouvelle version sur la même période (quinzaine %d, ADR 0073)',
        async (quinzaine) => {
            envoyer.mockClear();
            const wrapper = monter(SALARIES, { quinzaine });
            await wrapper.find('#nv-motif').setValue('Salaire corrigé');
            await wrapper
                .find('[data-testid="transmission-nouvelle-version"]')
                .trigger('submit');

            expect(envoyer).toHaveBeenCalledWith(
                '/backoffice/transmissions-paie',
                { annee: 2026, mois: 10, quinzaine, motif: 'Salaire corrigé' },
            );
        },
    );

    it('parle de la quinzaine, pas du mois, dans une transmission par quinzaine (ADR 0073)', () => {
        const salaire = {
            ...ligne,
            du: '16/10/2026',
            jours: 16,
            jours_mois: 16,
        };
        const texte = monter(
            [
                {
                    ...SALARIES[0],
                    lignes: [salaire, { ...ligne, id: 'prime-du-mois' }],
                },
            ],
            { quinzaine: 2 },
        ).text();

        for (const attendu of [
            'Quinzaine entière',
            'Mois entier',
            'Montant de la quinzaine',
            'Total de la quinzaine',
        ]) {
            expect(texte).toContain(attendu);
        }
        expect(texte).not.toContain('Montant du mois');

        const mensuel = monter().text();
        expect(mensuel).toContain('Montant du mois');
        expect(mensuel).not.toContain('quinzaine');
    });

    it('n’affiche pas la mention par salarié quand il n’a ni prime ni avantage', () => {
        const wrapper = monter([{ ...SALARIES[0], total_primes_avantages: 0 }]);

        expect(
            wrapper.find('[data-testid="primes-avantages-salarie"]').exists(),
        ).toBe(false);
    });
});
