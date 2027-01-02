import SortiesIndex from '@/pages/Stock/Sorties/Index.vue';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, inject, provide } from 'vue';

vi.mock('@/composables/usePermissions', () => ({
    usePermissions: () => ({ can: () => true }),
}));
vi.mock('@/composables/useFlashToast', () => ({ useFlashToast: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { get: vi.fn(), post: vi.fn() },
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

// Le tableau factice rend chaque ligne ; chaque colonne affiche son contenu pour cette ligne.
const LIGNE = Symbol('ligne');
const Ligne = defineComponent({
    props: { donnees: { type: Object, required: true } },
    setup(props, { slots }) {
        provide(LIGNE, props.donnees);
        return () => h('tr', slots.default?.());
    },
});
const TableauFactice = defineComponent({
    props: { value: { type: Array, default: () => [] } },
    setup:
        (props, { slots }) =>
        () =>
            h(
                'table',
                props.value.map((donnees) =>
                    h(Ligne, { donnees: donnees as object }, () =>
                        slots.default?.(),
                    ),
                ),
            ),
});
const ColonneFactice = defineComponent({
    props: { header: { type: String, default: '' }, field: String },
    setup(props, { slots }) {
        const donnees = inject<Record<string, unknown>>(LIGNE, {});
        return () =>
            h(
                'td',
                { 'data-colonne': props.header },
                slots.body
                    ? slots.body({ data: donnees })
                    : String(donnees[props.field ?? ''] ?? ''),
            );
    },
});

const sortie = (surcharge: Record<string, unknown> = {}) => ({
    id: 's1',
    numero: 'BS-191226-001',
    statut: 'demandee',
    statut_label: 'Demandée',
    etat_retour_label: null,
    qte_remise: null,
    qte_retournee: null,
    date_intervention: '19/12/2026',
    date_remise: null,
    site_nom: 'Matoto',
    destination: 'vehicule',
    destination_label: 'Véhicule',
    beneficiaire: 'Abarry — AA1176',
    motif_label: 'Remplacement (usure)',
    montant: null,
    demandeur: 'Issa BARRY',
    demandee_le: '19/12/2026 à 22:40',
    validateur: null,
    validee_le: null,
    produits: [{ libelle: 'Pneu Michelin — 185/65 R15', quantite: 1 }],
    actions: {
        modifier: false,
        valider: false,
        remettre: false,
        annuler: false,
        retour: false,
    },
    ...surcharge,
});

const monter = (lignes: ReturnType<typeof sortie>[]) =>
    mount(SortiesIndex, {
        props: {
            sorties: {
                data: lignes,
                total: lignes.length,
                par_page: 30,
                page: 1,
            },
            circuit_actif: true,
            filters: {},
            statuts: [],
            destinations: [],
            sites: [],
        },
        global: {
            stubs: {
                DataTable: TableauFactice,
                Column: ColonneFactice,
                DataFilters: true,
                Dialog: true,
                Paginator: true,
                DropdownMenu: { template: '<div><slot /></div>' },
                DropdownMenuTrigger: { template: '<div><slot /></div>' },
                DropdownMenuContent: {
                    template: '<div data-testid="menu"><slot /></div>',
                },
                DropdownMenuItem: { template: '<div><slot /></div>' },
                DropdownMenuSeparator: { template: '<hr />' },
            },
        },
    });

const cellule = (
    page: ReturnType<typeof monter>,
    ligne: number,
    colonne: string,
) => page.findAll('tr')[ligne].get(`[data-colonne="${colonne}"]`).text();

describe('Liste des sorties de stock', () => {
    it('une colonne par information, dans l’ordre attendu', () => {
        const entetes = monter([sortie()])
            .findAll('tr')[0]
            .findAll('td')
            .map((c) => c.attributes('data-colonne'));

        expect(entetes).toEqual([
            'Bon',
            'Date',
            'Produit',
            'Site',
            'Bénéficiaire',
            'Motif',
            'Statut',
            'Valeur',
            'Demandé par',
            'Validé par',
            'Actions',
        ]);
    });

    it('sortie remise : la mention de retour s’ajoute sous le statut, qui reste « Remise »', () => {
        const page = monter([
            sortie({
                statut: 'remise',
                statut_label: 'Remise',
                montant: 360000,
                etat_retour_label: 'Retour intégral',
                qte_remise: 1,
                qte_retournee: 1,
            }),
            sortie({
                statut: 'remise',
                statut_label: 'Remise',
                montant: 900000,
                etat_retour_label: 'Retour partiel',
                qte_remise: 3,
                qte_retournee: 1,
            }),
            sortie({
                statut: 'remise',
                statut_label: 'Remise',
                qte_remise: 2,
                qte_retournee: 0,
            }),
        ]);

        expect(cellule(page, 0, 'Statut')).toBe(
            'RemiseRetour intégral · 1 / 1',
        );
        expect(cellule(page, 1, 'Statut')).toBe('RemiseRetour partiel · 1 / 3');
        expect(cellule(page, 2, 'Statut')).toBe('Remise');
        expect(cellule(page, 0, 'Valeur')).toBe('360 000 GNF');
    });

    it('demande non validée : date et heure, produit × quantité, véhicule sans propriétaire, « — » en validé par', () => {
        const page = monter([sortie()]);

        expect(cellule(page, 0, 'Date')).toBe('19/12/2026 à 22:40');
        expect(cellule(page, 0, 'Produit')).toBe(
            'Pneu Michelin — 185/65 R15 × 1',
        );
        expect(cellule(page, 0, 'Bénéficiaire')).toBe(
            'Abarry — AA1176Véhicule',
        );
        expect(cellule(page, 0, 'Demandé par')).toBe('Issa BARRY');
        expect(cellule(page, 0, 'Validé par')).toBe('—');
    });

    it('sortie validée pour un usage interne, avec plusieurs produits', () => {
        const page = monter([
            sortie({
                destination: 'interne',
                destination_label: 'Usage interne',
                beneficiaire: 'CBA',
                validateur: 'Mariama DIALLO',
                validee_le: '20/12/2026 à 08:15',
                produits: [
                    { libelle: 'Ramette A4', quantite: 2 },
                    { libelle: 'Chiffon', quantite: 5 },
                    { libelle: 'Stylo', quantite: 10 },
                    { libelle: 'Classeur', quantite: 1 },
                ],
            }),
        ]);

        expect(cellule(page, 0, 'Bénéficiaire')).toBe('CBAUsage interne');
        expect(cellule(page, 0, 'Validé par')).toBe(
            'Mariama DIALLO20/12/2026 à 08:15',
        );
        expect(page.findAll('[data-testid="sortie-produit"]')).toHaveLength(2);
        expect(cellule(page, 0, 'Produit')).toContain('+ 2 autres produits');
    });

    it('menu Actions : seules les actions permises par le serveur, chacune vers la fiche', () => {
        const page = monter([
            sortie({
                actions: {
                    modifier: true,
                    valider: true,
                    remettre: false,
                    annuler: true,
                    retour: false,
                },
            }),
            sortie({
                id: 's2',
                statut: 'remise',
                actions: {
                    modifier: false,
                    valider: false,
                    remettre: false,
                    annuler: false,
                    retour: true,
                },
            }),
        ]);
        const menus = page.findAll('[data-testid="menu"]');
        const liens = (i: number) =>
            menus[i].findAll('a').map((a) => [a.text(), a.attributes('href')]);

        expect(liens(0)).toEqual([
            ['Voir les détails', '/backoffice/stock/sorties/s1'],
            ['Modifier', '/backoffice/stock/sorties/s1/edit'],
            ['Valider', '/backoffice/stock/sorties/s1?action=valider'],
            ['Bon PDF', '/backoffice/stock/sorties/s1/pdf?preview=1'],
            ['Annuler', '/backoffice/stock/sorties/s1?action=annuler'],
        ]);
        expect(liens(1)).toEqual([
            ['Voir les détails', '/backoffice/stock/sorties/s2'],
            [
                'Enregistrer un retour',
                '/backoffice/stock/sorties/s2?action=retour',
            ],
            ['Bon PDF', '/backoffice/stock/sorties/s2/pdf?preview=1'],
        ]);
    });

    it('le numéro du bon mène à la fiche', () => {
        const lien = monter([sortie()]).get('[data-colonne="Bon"] a');
        expect(lien.attributes('href')).toBe('/backoffice/stock/sorties/s1');
    });
});
