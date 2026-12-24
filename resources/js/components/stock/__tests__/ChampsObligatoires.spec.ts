/**
 * Standard A13 sur le rendu réel des fenêtres logistiques : champs PrimeVue réels (InputNumber,
 * Select, InputText), seul le Dialog est remplacé pour éviter la téléportation. On vérifie le DOM
 * produit, pas seulement les propriétés : astérisque rouge au bon niveau (en-tête de colonne ou
 * ligne), attribut `required` / `aria-required` sur le champ, et condition des champs
 * conditionnels (motif d'un écart, traitement d'un surplus, justification d'un classement).
 */
import IndicateurObligatoire from '@/components/IndicateurObligatoire.vue';
import { Label } from '@/components/ui/label';
import type { CatalogueMotifsEcart } from '@/lib/saisieQuantites';
import ChargementTransfertDialog from '@/pages/Logistique/partials/ChargementDialog.vue';
import ReceptionTransfertDialog from '@/pages/Logistique/partials/ReceptionDialog.vue';
import ChargementVenteDialog from '@/pages/Ventes/partials/ChargementDialog.vue';
import ReceptionVenteDialog from '@/pages/Ventes/partials/ReceptionDialog.vue';
import {
    champsObligatoiresSansIndicateur,
    indicateursSansChampObligatoire,
} from '@/test-utils/champsObligatoires';
import { mount, type VueWrapper } from '@vue/test-utils';
import PrimeVue from 'primevue/config';
import InputNumber from 'primevue/inputnumber';
import Select from 'primevue/select';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, type Component } from 'vue';

vi.mock('@inertiajs/vue3', () => ({ router: { post: vi.fn() } }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));

// Le Select réel écoute l'orientation de l'écran ; jsdom ne fournit pas matchMedia.
window.matchMedia ??= ((requete: string) => ({
    matches: false,
    media: requete,
    onchange: null,
    addEventListener: () => {},
    removeEventListener: () => {},
    addListener: () => {},
    removeListener: () => {},
    dispatchEvent: () => false,
})) as typeof window.matchMedia;

const DialogStub = defineComponent({
    props: { visible: Boolean },
    setup:
        (props, { slots }) =>
        () =>
            props.visible
                ? h('div', [slots.default?.(), h('footer', slots.footer?.())])
                : null,
});

const option = (value: string) => ({ value, label: value });
const CATALOGUE: CatalogueMotifsEcart = {
    chargement_vente: {
        manquant: [option('casse'), option('autre')],
        surplus: [option('ajout_demande'), option('autre')],
    },
    chargement_transfert: {
        manquant: [option('casse'), option('autre')],
        surplus: [option('ajout_demande'), option('autre')],
    },
    reception_vente: {
        manquant: [option('refus_client'), option('autre')],
        surplus: [option('erreur_comptage'), option('autre')],
    },
    reception_transfert: {
        manquant: [option('casse'), option('autre')],
        surplus: [option('erreur_chargement'), option('autre')],
    },
};

const LIGNE_VENTE = {
    id: 'l1',
    produit_nom: 'Pack',
    quantite_demandee: 10,
    quantite_chargee: 10,
    quantite_livree: null,
};

const FENETRES: { nom: string; composant: Component; props: object }[] = [
    {
        nom: 'chargement de vente',
        composant: ChargementVenteDialog,
        props: { commandeId: 'c1', lignes: [LIGNE_VENTE] },
    },
    {
        nom: 'réception de vente',
        composant: ReceptionVenteDialog,
        props: { commandeId: 'c1', lignes: [LIGNE_VENTE] },
    },
    {
        nom: 'chargement de transfert',
        composant: ChargementTransfertDialog,
        props: {
            transfertId: 1,
            lignes: [{ id: 'l1', produit_nom: 'Pack', quantite_demandee: 10 }],
        },
    },
    {
        nom: 'réception de transfert',
        composant: ReceptionTransfertDialog,
        props: {
            transfertId: 1,
            destinationAttendueId: 'site-a',
            traitementsSurplus: [
                { value: 'conserver', label: 'Conserver à destination' },
                { value: 'retourner', label: 'Retourner au site source' },
                { value: 'classer', label: 'Classer sans suite' },
            ],
            lignes: [
                {
                    id: 'l1',
                    produit_nom: 'Pack',
                    quantite_chargee: 10,
                    quantite_recue: null,
                    quantite_retournee: 0,
                },
            ],
        },
    },
];

function monter(fenetre: (typeof FENETRES)[number]) {
    return mount(fenetre.composant, {
        props: { visible: true, motifsEcart: CATALOGUE, ...fenetre.props },
        global: { plugins: [PrimeVue], stubs: { Dialog: DialogStub } },
    });
}

/** Le DOM respecte A13 dans les deux sens : aucun champ obligatoire muet, aucun astérisque orphelin. */
function conforme(wrapper: VueWrapper) {
    expect(champsObligatoiresSansIndicateur(wrapper.element)).toEqual([]);
    expect(indicateursSansChampObligatoire(wrapper.element)).toEqual([]);
}

async function saisirQuantite(wrapper: VueWrapper, valeur: number) {
    wrapper.findComponent(InputNumber).vm.$emit('update:modelValue', valeur);
    await nextTick();
}

async function choisirMotif(wrapper: VueWrapper, motif: string) {
    wrapper.findComponent(Select).vm.$emit('update:modelValue', motif);
    await nextTick();
}

const champQuantite = (wrapper: VueWrapper) =>
    wrapper.find('td[data-label] input[aria-label$=": Pack"]');
const comboMotif = (wrapper: VueWrapper) =>
    wrapper.find('[aria-label="Motif : Pack"][role="combobox"]');
const champCommentaireGeneral = (wrapper: VueWrapper) =>
    wrapper.find('#commentaire-general');
const indicateurMotif = (wrapper: VueWrapper) =>
    wrapper.find('[data-indicateur-obligatoire][title="Motif obligatoire"]');

describe('IndicateurObligatoire', () => {
    it('affiche un astérisque rouge, masqué aux lecteurs d’écran', () => {
        const span = mount(IndicateurObligatoire).find('span');

        expect(span.text()).toBe('*');
        expect(span.classes()).toContain('text-destructive');
        expect(span.attributes('aria-hidden')).toBe('true');
        expect(span.attributes('title')).toBe('Champ obligatoire');
    });
});

describe('Label', () => {
    it('required : astérisque après le libellé, sans attribut required sur le libellé', () => {
        const label = mount(Label, {
            props: { for: 'nom', required: true },
            slots: { default: 'Nom' },
        });

        expect(label.text()).toBe('Nom*');
        expect(label.find('[data-indicateur-obligatoire]').exists()).toBe(true);
        expect(label.attributes('required')).toBeUndefined();
    });

    it('sans required : aucun astérisque', () => {
        const label = mount(Label, { slots: { default: 'Surnom' } });

        expect(label.find('[data-indicateur-obligatoire]').exists()).toBe(
            false,
        );
    });

    it('relie l’astérisque au champ par for/id', () => {
        const formulaire = mount({
            components: { Label },
            template:
                '<div><Label for="nom" required>Nom</Label><input id="nom" required /><Label for="surnom">Surnom</Label><input id="surnom" /></div>',
        });

        conforme(formulaire);
    });

    it('un champ obligatoire sans astérisque est détecté', () => {
        const formulaire = mount({
            components: { Label },
            template:
                '<div><Label for="nom">Nom</Label><input id="nom" aria-label="Nom" required /></div>',
        });

        expect(champsObligatoiresSansIndicateur(formulaire.element)).toEqual([
            'Nom',
        ]);
    });

    it('un astérisque sur un champ facultatif est détecté', () => {
        const formulaire = mount({
            components: { Label },
            template:
                '<div><Label for="surnom" required>Surnom</Label><input id="surnom" /></div>',
        });

        expect(
            indicateursSansChampObligatoire(formulaire.element),
        ).toHaveLength(1);
    });
});

describe.each(FENETRES)('$nom', (fenetre) => {
    it('quantité obligatoire : astérisque dans l’en-tête de colonne et sur la carte mobile', () => {
        const wrapper = monter(fenetre);

        expect(champQuantite(wrapper).attributes('required')).toBeDefined();
        const enTete = wrapper
            .findAll('th')
            .find((th) => th.find('[data-indicateur-obligatoire]').exists());
        expect(enTete).toBeDefined();
        expect(
            wrapper
                .find('td[data-libelle-visible] [data-indicateur-obligatoire]')
                .exists(),
        ).toBe(true);
        // Les autres colonnes ne sont pas saisies : aucun astérisque.
        expect(
            wrapper.findAll('th [data-indicateur-obligatoire]'),
        ).toHaveLength(1);
        conforme(wrapper);
    });

    it('motif : ni obligatoire ni astérisque sans écart, obligatoire sur la ligne dès qu’un écart existe', async () => {
        const wrapper = monter(fenetre);

        expect(comboMotif(wrapper).attributes('aria-required')).toBeUndefined();
        expect(indicateurMotif(wrapper).exists()).toBe(false);

        await saisirQuantite(wrapper, 8);
        expect(comboMotif(wrapper).attributes('aria-required')).toBe('true');
        expect(indicateurMotif(wrapper).exists()).toBe(true);
        // Le motif dépend de la ligne : l'en-tête « Motif » ne porte pas d'astérisque.
        const enTeteMotif = wrapper
            .findAll('th')
            .find((th) => th.text().startsWith('Motif'))!;
        expect(enTeteMotif.find('[data-indicateur-obligatoire]').exists()).toBe(
            false,
        );
        conforme(wrapper);

        await saisirQuantite(wrapper, 10);
        expect(comboMotif(wrapper).attributes('aria-required')).toBeUndefined();
        expect(indicateurMotif(wrapper).exists()).toBe(false);
        conforme(wrapper);
    });

    it('« Autre » ne fait apparaître aucun commentaire obligatoire ; le commentaire général reste facultatif', async () => {
        const wrapper = monter(fenetre);
        await saisirQuantite(wrapper, 8);
        await choisirMotif(wrapper, 'autre');

        // Aucun commentaire par ligne (ECLOG-005 révisée le 20/12/2026).
        expect(
            wrapper.find('input[aria-label^="Commentaire : "]').exists(),
        ).toBe(false);
        const general = champCommentaireGeneral(wrapper);
        expect(general.exists()).toBe(true);
        expect(general.attributes('required')).toBeUndefined();
        expect(general.attributes('aria-required')).toBeUndefined();
        expect(
            wrapper
                .find('label[for="commentaire-general"]')
                .find('[data-indicateur-obligatoire]')
                .exists(),
        ).toBe(false);
        conforme(wrapper);
    });
});

describe('un seul motif par ligne (D8 révisée)', () => {
    it('une ligne en écart n’a qu’une liste de motifs obligatoire et aucun « Ajouter un motif »', async () => {
        const wrapper = monter(FENETRES[0]);
        await saisirQuantite(wrapper, 6);
        await choisirMotif(wrapper, 'casse');

        expect(wrapper.findAll('[role="combobox"]')).toHaveLength(1);
        expect(comboMotif(wrapper).attributes('aria-required')).toBe('true');
        expect(
            wrapper
                .findAll('button')
                .some((b) => b.text().includes('Ajouter un motif')),
        ).toBe(false);
        expect(wrapper.find('[data-testid="part-ecart"]').exists()).toBe(false);
        conforme(wrapper);
    });
});

describe('surplus de la réception d’un transfert', () => {
    it('traitement obligatoire sur le bloc du surplus ; justification seulement pour un classement', async () => {
        const wrapper = monter(FENETRES[3]);
        await saisirQuantite(wrapper, 12);
        await choisirMotif(wrapper, 'erreur_chargement');
        conforme(wrapper);

        await wrapper.find('[data-testid="etape-suivante"]').trigger('click');
        await nextTick();

        const bloc = wrapper.find('[data-testid="traitement-surplus-l1"]');
        const radios = bloc.findAll('input[type="radio"]');
        expect(radios).toHaveLength(3);
        radios.forEach((radio) =>
            expect(radio.attributes('required')).toBeDefined(),
        );
        expect(bloc.find('legend [data-indicateur-obligatoire]').exists()).toBe(
            true,
        );
        expect(wrapper.find('#justification-l1').exists()).toBe(false);
        conforme(wrapper);

        await bloc.find('input[value="classer"]').setValue();
        const justification = wrapper.find('#justification-l1');
        expect(justification.attributes('required')).toBeDefined();
        expect(wrapper.find('label[for="justification-l1"]').text()).toBe(
            'Justification du classement*',
        );
        conforme(wrapper);

        // Autre traitement : la justification et son astérisque disparaissent.
        await bloc.find('input[value="retourner"]').setValue();
        expect(wrapper.find('#justification-l1').exists()).toBe(false);
        conforme(wrapper);
    });
});
