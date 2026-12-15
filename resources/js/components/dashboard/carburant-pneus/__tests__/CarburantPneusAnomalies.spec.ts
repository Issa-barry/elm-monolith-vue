import CarburantPneusAnomaliesDetailWidget from '@/components/dashboard/carburant-pneus/CarburantPneusAnomaliesDetailWidget.vue';
import CarburantPneusAnomaliesWidget from '@/components/dashboard/carburant-pneus/CarburantPneusAnomaliesWidget.vue';
import type { LigneIndicateurs } from '@/components/dashboard/shared/indicateurs';
import LignesIndicateursApollo from '@/components/dashboard/shared/LignesIndicateursApollo.vue';
import type {
    AnomaliesRavitaillement,
    DetailAnomaliesRavitaillement,
    LigneAnomalieRavitaillement,
} from '@/types/dashboard-carburant-pneus';
import { mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

const router = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Link: defineComponent({
            props: ['href'],
            setup:
                (props, { slots, attrs }) =>
                () =>
                    h('a', { href: props.href, ...attrs }, slots.default?.()),
        }),
        router,
        usePage: () => ({
            url: '/backoffice/tableau-de-bord/carburant-pneus?periode=ce_mois',
            props: {
                auth: { permissions: { 'vehicules.read': true }, roles: [] },
            },
        }),
    };
});

const Passe = defineComponent({
    setup:
        (_, { slots }) =>
        () =>
            h('span', slots.default?.()),
});

const stats: AnomaliesRavitaillement = {
    etat: 'ok',
    seuil: 3,
    seuil_historise: false,
    controle_actif: true,
    controle_depuis: '2026-12-13',
    vehicules: 48,
    pleins_sous_seuil: 322,
    averees: 0,
    potentielles: 322,
    indeterminees: 400,
    evaluables: 1996,
    pleins: 2534,
    agences: [
        { label: 'Matoto', nombre: 200 },
        { label: 'CBA', nombre: 122 },
    ],
    vehicules_exclus: false,
};

function ligne(
    attributs: Partial<LigneAnomalieRavitaillement>,
): LigneAnomalieRavitaillement {
    return {
        depense_id: 'd1',
        date: '2026-12-03',
        montant: 200_000,
        statut: 'valide',
        statut_label: 'Validé',
        vehicule: {
            id: 'v1',
            nom: 'MACKA',
            immatriculation: 'AG9794',
            supprime: false,
        },
        agence: 'Matoto',
        reference: 'VTE-031226-002',
        compte: 1,
        seuil: 3,
        ecart: 2,
        classe: 'potentielle',
        motif: null,
        ...attributs,
    };
}

const detail: DetailAnomaliesRavitaillement = {
    lignes: [
        ligne({}),
        ligne({ depense_id: 'd2', classe: 'averee', compte: 2, ecart: 1 }),
        ligne({
            depense_id: 'd3',
            classe: 'indeterminee',
            compte: null,
            ecart: null,
            reference: null,
            motif: 'sans_commande',
        }),
    ],
    page: 1,
    par_page: 20,
    total: 45,
};

function monter(anomalies: AnomaliesRavitaillement = stats) {
    return mount(CarburantPneusAnomaliesWidget, {
        props: {
            anomalies,
            detail,
            url: '/backoffice/tableau-de-bord/carburant-pneus',
        },
        global: { plugins: [PrimeVue], stubs: { InfoTooltip: Passe } },
    });
}

const texte = (wrapper: ReturnType<typeof monter>, testid: string) =>
    wrapper.find(`[data-testid="${testid}"]`).text().replace(/\s+/g, ' ');

describe('CarburantPneusAnomaliesWidget', () => {
    it('met en avant les véhicules distincts, puis les pleins, la règle et les indéterminés', () => {
        const wrapper = monter();

        expect(
            wrapper
                .findAll('[data-testid^="kpi-anomalies-"]')
                .map((c) => c.attributes('data-testid')),
        ).toEqual([
            'kpi-anomalies-vehicules',
            'kpi-anomalies-pleins',
            'kpi-anomalies-regle',
            'kpi-anomalies-indetermines',
        ]);
        expect(texte(wrapper, 'kpi-anomalies-vehicules')).toContain(
            'écarts potentiels à la règle',
        );
        expect(texte(wrapper, 'kpi-anomalies-regle')).toContain('3 commandes');
        expect(texte(wrapper, 'kpi-anomalies-regle')).toContain(
            'contrôlée depuis le 13/12/2026',
        );
    });

    it('rapporte la part aux pleins évaluables, pas à tous les pleins', () => {
        const wrapper = monter();
        expect(texte(wrapper, 'kpi-anomalies-pleins')).toContain(
            '16,1 % des pleins évaluables',
        );
        // Le dénominateur exact est dans la définition de la carte (infobulle).
        const [ligne] = wrapper
            .findComponent(LignesIndicateursApollo)
            .props('lignes') as LigneIndicateurs[];
        expect(ligne.cartes[1].definition).toContain(
            'calculée sur les 1 996 pleins évaluables (compte établi), pas sur les 2 534 pleins de la période',
        );
        // Le rouge est réservé aux anomalies avérées (carte des véhicules).
        expect(ligne.cartes[1].ton).toBe('avertissement');
    });

    it('signale en rouge les anomalies avérées', () => {
        const wrapper = monter({
            ...stats,
            averees: 3,
        } as AnomaliesRavitaillement);
        const detailCarte = wrapper
            .find('[data-testid="kpi-anomalies-vehicules"]')
            .find('.text-red-600');

        expect(detailCarte.text()).toBe('dont 3 anomalies avérées');
    });

    it('répartit les pleins sous le seuil par agence', () => {
        const lignes = monter()
            .find('[data-testid="anomalies-agences"]')
            .findAll('tbody tr')
            .map((tr) => tr.findAll('td').map((td) => td.text()));

        expect(lignes).toEqual([
            ['Matoto', '200', '62,1 %'],
            ['CBA', '122', '37,9 %'],
        ]);
    });

    it('n’affiche qu’une explication sans les droits, aucun chiffre', () => {
        const wrapper = monter({ etat: 'droits' });

        expect(wrapper.find('[data-testid="anomalies-droits"]').exists()).toBe(
            true,
        );
        expect(wrapper.find('[data-testid^="kpi-anomalies-"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-testid="anomalies-detail"]').exists()).toBe(
            false,
        );
    });

    it('signale les véhicules exclus du périmètre sans les compter', () => {
        expect(
            texte(
                monter({
                    ...stats,
                    vehicules_exclus: true,
                } as AnomaliesRavitaillement),
                'anomalies-vehicules-exclus',
            ),
        ).toBe(
            'Les véhicules ravitaillés ou ayant roulé dans des agences hors de votre périmètre ne sont pas analysés.',
        );
    });
});

describe('CarburantPneusAnomaliesDetailWidget', () => {
    function monterDetail() {
        return mount(CarburantPneusAnomaliesDetailWidget, {
            props: {
                detail,
                url: '/backoffice/tableau-de-bord/carburant-pneus',
            },
            global: { plugins: [PrimeVue] },
        });
    }

    it('distingue les classes par leur couleur et explique les indéterminés', () => {
        const classes = monterDetail().findAll(
            '[data-testid="anomalie-classe"]',
        );

        expect(classes.map((c) => c.text())).toEqual([
            'Écart potentiel',
            'Anomalie avérée',
            'Indéterminé',
        ]);
        expect(classes[0].classes()).toContain('text-amber-600');
        expect(classes[1].classes()).toContain('text-red-600');
        expect(monterDetail().text()).toContain(
            'plein sans commande rattachée',
        );
    });

    it('montre la commande rattachée, le compte, le seuil, l’écart et renvoie à la dépense', () => {
        const wrapper = monterDetail();
        const premiere = wrapper.findAll('tbody tr')[0].text();

        expect(premiere).toContain('VTE-031226-002');
        expect(premiere).toContain('2 manquantes');
        expect(
            wrapper.find('[data-testid="anomalie-depense"]').attributes('href'),
        ).toBe('/backoffice/depenses/d1');
    });

    it('change de page par le serveur en ne rechargeant que le détail', async () => {
        await monterDetail().find('.p-paginator-next').trigger('click');

        expect(router.get).toHaveBeenCalledWith(
            '/backoffice/tableau-de-bord/carburant-pneus',
            { periode: 'ce_mois', page_anomalies: '2' },
            expect.objectContaining({ only: ['anomalies_detail'] }),
        );
    });
});
