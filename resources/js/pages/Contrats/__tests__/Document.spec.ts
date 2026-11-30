import ContratDocument from '@/pages/Contrats/Document.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    usePage: () => ({ props: { errors: {} } }),
    useForm: (data: Record<string, unknown>) => ({
        ...data,
        processing: false,
        errors: {},
        post: vi.fn(),
        clearErrors: vi.fn(),
    }),
}));
vi.mock('@/composables/useFlashToast', () => ({ useFlashToast: vi.fn() }));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

const version = (surcharge: Record<string, unknown> = {}) => ({
    id: '01JVERSION1',
    version: 1,
    statut: 'a_signer',
    statut_label: 'À signer',
    genere_le: '29/11/2026 à 18:40',
    genere_le_iso: '2026-11-29',
    genere_par: 'Mamadou BAH',
    signe_le: null,
    signature_enregistree_par: null,
    modele_revision: 1,
    ...surcharge,
});

const monter = (surcharge: Record<string, unknown> = {}) =>
    mount(ContratDocument, {
        props: {
            contrat: {
                id: '01JCONTRAT',
                employe_id: '01JEMPLOYE',
                employe_nom_complet: 'Moussa SIDIBÉ',
                employe_matricule: '487149',
                type_contrat: 'cdi',
                type_contrat_label: 'CDI',
                statut_contrat: 'actif',
                statut_contrat_label: 'Actif',
                est_actif: true,
                date_debut: '01/01/2026',
                date_fin: null,
            },
            modele: {
                titre: 'Contrat',
                statut: 'actif',
                statut_label: 'Actif',
                actif: true,
                revision: 1,
            },
            etat: {
                code: 'a_jour',
                message:
                    'Le PDF correspond aux informations actuelles du contrat.',
            },
            versions: [version()],
            peut_generer: true,
            conditions: {
                fonction: 'Chauffeur',
                lieu_travail: 'Agence Principale, Conakry',
                salaire_base: '1 000 000 GNF',
                periode_essai: 'aucune',
                horaires: null,
                motif_cdd: null,
                nombre_avantages: 4,
            },
            ...surcharge,
        },
        global: { stubs: { Dialog: true } },
    });

describe('Contrat de travail — page simplifiée', () => {
    it("met l'employé, le matricule, le type, le début et le statut en tête", () => {
        const w = monter();

        expect(w.get('[data-testid="contrat-employe"]').text()).toBe(
            'Moussa SIDIBÉ',
        );
        expect(w.text()).toContain('487149');
        expect(w.get('[data-testid="contrat-periode"]').text()).toBe(
            'CDI du 01/01/2026',
        );
        expect(w.text()).toContain('Actif');
    });

    it('propose Voir le PDF et Modifier en tête, sans bouton Télécharger', () => {
        const w = monter();

        expect(w.find('[data-testid="voir-pdf"]').exists()).toBe(true);
        expect(
            w.get('[data-testid="modifier-contrat"]').attributes('href'),
        ).toBe('/backoffice/contrats/01JCONTRAT/edit');
        expect(w.text()).not.toContain('Télécharger');
        // Aucun lien de téléchargement direct (sans ?preview) sur la page.
        expect(w.find('a[href$="/pdf"]').exists()).toBe(false);
    });

    it('ouvre le PDF dans un nouvel onglet, affiché par le navigateur', () => {
        const w = monter({
            versions: [
                version({ id: 'v2', version: 2 }),
                version({
                    id: 'v1',
                    version: 1,
                    statut: 'remplace',
                    statut_label: 'Remplacée',
                }),
            ],
        });
        const liens = [
            w.get('[data-testid="voir-pdf"]').element.closest('a')!,
            ...w
                .findAll('[data-testid="voir-version"]')
                .map((l) => l.element as HTMLAnchorElement),
        ];

        expect(liens.map((l) => l.getAttribute('href'))).toEqual([
            '/backoffice/contrats/01JCONTRAT/pdf?preview=1',
            '/backoffice/contrats/01JCONTRAT/documents/v2/pdf?preview=1',
            '/backoffice/contrats/01JCONTRAT/documents/v1/pdf?preview=1',
        ]);
        for (const lien of liens) {
            expect(lien.getAttribute('target')).toBe('_blank');
            expect(lien.getAttribute('rel')).toBe('noopener noreferrer');
            expect(lien.hasAttribute('download')).toBe(false);
        }
    });

    it('masque Modifier et Marquer comme signé en lecture seule', () => {
        const w = monter({ peut_generer: false });

        expect(w.find('[data-testid="voir-pdf"]').exists()).toBe(true);
        expect(w.find('[data-testid="modifier-contrat"]').exists()).toBe(false);
        expect(w.find('[data-testid="marquer-signe"]').exists()).toBe(false);
    });

    it('résume les conditions sans le détail repris automatiquement', () => {
        const w = monter();
        const conditions = w.get('[data-testid="conditions-contrat"]');

        expect(conditions.findAll('dd')).toHaveLength(6);
        expect(w.get('[data-testid="condition-salaire_base"]').text()).toBe(
            '1 000 000 GNF',
        );
        expect(w.get('[data-testid="condition-avantages"]').text()).toBe(
            '4 primes ou avantages',
        );
        expect(w.get('[data-testid="condition-horaires"]').text()).toBe(
            'Non renseigné',
        );
        expect(w.text()).not.toContain('Représentant de l’employeur');
        expect(w.text()).not.toContain('Informations reprises');
    });

    it('ajoute le motif pour un CDD', () => {
        const w = monter({
            contrat: {
                ...monter().props('contrat'),
                type_contrat: 'cdd',
                type_contrat_label: 'CDD',
                date_fin: '31/12/2026',
            },
        });

        expect(w.find('[data-testid="condition-motif_cdd"]').exists()).toBe(
            true,
        );
        expect(w.get('[data-testid="contrat-periode"]').text()).toBe(
            'CDD du 01/01/2026 au 31/12/2026',
        );
    });

    it("n'affiche pas de bandeau quand le PDF est à jour", () => {
        expect(monter().find('[data-testid="etat-pdf"]').exists()).toBe(false);
    });

    it('affiche le bandeau et son action quand il y a quelque chose à faire', () => {
        const w = monter({
            etat: {
                code: 'a_mettre_a_jour',
                message: 'Les informations ont changé.',
            },
        });

        expect(w.get('[data-testid="etat-pdf"]').text()).toContain(
            'Les informations ont changé.',
        );
        expect(w.find('[data-testid="mettre-a-jour-pdf"]').exists()).toBe(true);
    });

    it('ne propose Marquer comme signé que sur la dernière version à signer', () => {
        const w = monter({
            versions: [
                version({ id: 'v2', version: 2 }),
                version({
                    id: 'v1',
                    version: 1,
                    statut: 'remplace',
                    statut_label: 'Remplacée',
                }),
            ],
        });

        expect(
            w
                .get('[data-testid="version-2"]')
                .find('[data-testid="marquer-signe"]')
                .exists(),
        ).toBe(true);
        expect(
            w
                .get('[data-testid="version-1"]')
                .find('[data-testid="marquer-signe"]')
                .exists(),
        ).toBe(false);
    });

    it('ne propose plus Marquer comme signé une fois la version signée', () => {
        const w = monter({
            versions: [
                version({
                    statut: 'signe',
                    statut_label: 'Signé',
                    signe_le: '30/11/2026',
                }),
            ],
        });

        expect(w.find('[data-testid="marquer-signe"]').exists()).toBe(false);
        expect(w.text()).toContain('signée le 30/11/2026');
    });
});

describe('Contrat de travail — Marquer comme signé en tête', () => {
    const entete = (w: ReturnType<typeof monter>) =>
        w.find('[data-testid="marquer-signe-entete"]');

    it('est proposé quand la dernière version attend sa signature', async () => {
        const w = monter();

        expect(entete(w).exists()).toBe(true);
        // L'action reste aussi sur la ligne de la version.
        expect(
            w
                .get('[data-testid="version-1"]')
                .find('[data-testid="marquer-signe"]')
                .exists(),
        ).toBe(true);

        await entete(w).trigger('click');
        expect(w.findComponent({ name: 'Dialog' }).attributes('visible')).toBe(
            'true',
        );
    });

    it('n’est pas proposé en lecture seule', () => {
        expect(entete(monter({ peut_generer: false })).exists()).toBe(false);
    });

    it('n’est plus proposé une fois la version signée', () => {
        const w = monter({
            versions: [version({ statut: 'signe', statut_label: 'Signé' })],
        });
        expect(entete(w).exists()).toBe(false);
    });

    it('n’est pas proposé sans PDF', () => {
        expect(entete(monter({ versions: [] })).exists()).toBe(false);
    });
});
