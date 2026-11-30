import EcartsCartesWidget from '@/components/dashboard/ecarts/EcartsCartesWidget.vue';
import EcartsDetailWidget from '@/components/dashboard/ecarts/EcartsDetailWidget.vue';
import type { LigneEcart } from '@/types/dashboard-ecarts';
import { mount } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import { afterEach, describe, expect, it, vi } from 'vitest';

const { routerGet, routerReload } = vi.hoisted(() => ({
    routerGet: vi.fn(),
    routerReload: vi.fn(),
}));
vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent: definir, h: rendu } = await import('vue');

    return {
        router: { get: routerGet, reload: routerReload },
        Link: definir({
            props: ['href'],
            setup:
                (props: { href: string }, { slots }) =>
                () =>
                    rendu('a', { href: props.href }, slots.default?.()),
        }),
    };
});

const texte = (s: string) => s.replace(/\s+/g, ' ').trim();

afterEach(() => {
    routerGet.mockReset();
    routerReload.mockReset();
});

const ligne = (surcharge: Partial<LigneEcart> = {}): LigneEcart => ({
    id: 'l1',
    transfert_id: 't1',
    reference: 'TRF-151126-012',
    date_arrivee: '15/11/2026',
    source: 'Kouria',
    destination: 'Matoto',
    article: 'Pack de 25 Sachets',
    demandee: 1700,
    chargee: 1700,
    recue: 1612,
    retournee: 0,
    ecart: -88,
    ecart_type: 'manquant',
    ecart_type_label: 'Manquant',
    ecart_motif: null,
    validation_motif: null,
    vehicule: 'Alphadjo (BC3448)',
    livreurs: ['Convoyeur-2 ALPHADJO'],
    charge_par: 'Moussa SIDIBE',
    recu_par: 'Moussa SIDIBE',
    valide_par: 'Moussa SIDIBE',
    validation: 'Approuvée',
    invalidations: 0,
    anomalies: [],
    historique: [],
    mouvements: [],
    ...surcharge,
});

const pagination = {
    page: 1,
    par_page: 25,
    total: 1,
    derniere_page: 1,
    tri: null,
    sens: null,
};

describe('EcartsCartesWidget', () => {
    it('affiche manquants et surplus de l’article et signale les anomalies', () => {
        const wrapper = mount(EcartsCartesWidget, {
            props: {
                cartes: {
                    transferts: 67,
                    lignes: 67,
                    manquants: 175,
                    surplus: 1096,
                    informatiques: 2,
                    transferts_informatiques: 2,
                },
                article: 'Pack de 25 Sachets',
            },
        });

        expect(
            texte(wrapper.get('[data-testid="kpi-ecarts-manquants"]').text()),
        ).toContain('175');
        expect(
            texte(wrapper.get('[data-testid="kpi-ecarts-surplus"]').text()),
        ).toContain('1 096');
        expect(
            texte(
                wrapper.get('[data-testid="kpi-ecarts-informatiques"]').text(),
            ),
        ).toContain('2 transferts concerné(s)');
        expect(texte(wrapper.text())).toContain('Pack de 25 Sachets');
    });
});

describe('EcartsDetailWidget', () => {
    const monter = (lignes: LigneEcart[]) =>
        mount(EcartsDetailWidget, {
            global: { plugins: [PrimeVue], stubs: { Select: true } },
            props: {
                lignes,
                pagination,
                type: null,
                url: '/backoffice/tableau-de-bord/ecarts',
                parametres: { periode: 'ce_mois' },
            },
        });

    it('montre l’écart signé, l’absence de motif et les intervenants', () => {
        const wrapper = monter([ligne()]);
        const contenu = texte(
            wrapper.get('[data-testid="ecarts-detail"]').text(),
        );

        expect(contenu).toContain('TRF-151126-012');
        expect(contenu).toContain('Kouria → Matoto');
        expect(contenu).toContain('-88');
        expect(contenu).toContain('Sans motif');
        expect(contenu).toContain('Réception : Moussa SIDIBE');
        expect(contenu).toContain('Convoyeur-2 ALPHADJO');
        expect(
            wrapper.find('a[href="/backoffice/logistique/t1"]').exists(),
        ).toBe(true);
        expect(wrapper.find('[data-testid="ecart-anomalie"]').exists()).toBe(
            false,
        );
        expect(
            wrapper
                .get('[data-testid="ecarts-filtre-type"]')
                .attributes('placeholder'),
        ).toBe('Tous les écarts');
    });

    it('signale une anomalie informatique', () => {
        const wrapper = monter([
            ligne({
                ecart: 54,
                anomalies: [
                    'Entrée à la réception : 0 au journal pour 1704 reçus',
                ],
            }),
        ]);

        expect(
            wrapper.get('[data-testid="ecart-anomalie"]').attributes('title'),
        ).toBe('Entrée à la réception : 0 au journal pour 1704 reçus');
        expect(texte(wrapper.text())).toContain('+54');
    });
});
