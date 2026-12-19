import SaisieQuantitesDialog from '@/components/stock/SaisieQuantitesDialog.vue';
import type { CatalogueMotifsEcart } from '@/lib/saisieQuantites';
import ChargementTransfertDialog from '@/pages/Logistique/partials/ChargementDialog.vue';
import ReceptionTransfertDialog from '@/pages/Logistique/partials/ReceptionDialog.vue';
import { router } from '@inertiajs/vue3';
import { mount, type VueWrapper } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, type Component } from 'vue';
import ChargementDialog from '../ChargementDialog.vue';
import ReceptionVenteDialog from '../ReceptionDialog.vue';

vi.mock('@inertiajs/vue3', () => ({ router: { post: vi.fn() } }));
vi.mock('primevue/usetoast', () => ({ useToast: () => ({ add: vi.fn() }) }));

const DialogStub = defineComponent({
    props: { visible: Boolean },
    setup:
        (props, { slots }) =>
        () =>
            props.visible
                ? h('div', [slots.default?.(), h('footer', slots.footer?.())])
                : null,
});

const QuantiteStub = defineComponent({
    name: 'QuantiteStub',
    props: { modelValue: { type: null, default: null } },
    emits: ['update:modelValue'],
    setup: () => () => h('span'),
});

const TexteStub = defineComponent({
    name: 'TexteStub',
    props: { modelValue: { type: null, default: null } },
    emits: ['update:modelValue'],
    setup: () => () => h('input'),
});

/** Motif : seul champ à choisir (ADR 0081) ; reçoit la liste de l'étape et du sens. */
const MotifStub = defineComponent({
    name: 'MotifStub',
    props: {
        motif: { type: null, default: null },
        commentaire: { type: String, default: '' },
        options: { type: Array, default: () => [] },
        obligatoire: Boolean,
        article: { type: String, default: '' },
    },
    emits: ['update:motif', 'update:commentaire'],
    setup: () => () => h('span'),
});

/** Listes distinctes par étape et par sens : le composant doit choisir la bonne. */
const option = (value: string) => ({ value, label: value });
const CATALOGUE: CatalogueMotifsEcart = {
    chargement_vente: {
        manquant: [option('casse'), option('autre')],
        surplus: [option('ajout_demande'), option('autre')],
    },
    chargement_transfert: {
        manquant: [option('non_prepare'), option('casse'), option('autre')],
        surplus: [option('ajout_demande'), option('autre')],
    },
    reception_vente: {
        manquant: [option('refus_client'), option('casse'), option('autre')],
        surplus: [
            option('erreur_chargement'),
            option('erreur_comptage'),
            option('autre'),
        ],
    },
    reception_transfert: {
        manquant: [
            option('ramene_site_source'),
            option('casse'),
            option('autre'),
        ],
        surplus: [],
    },
};

// Les quantités et motifs déjà en base (réception invalidée, brouillon) ne doivent jamais être repris.
const VENTE = {
    id: 'l1',
    produit_nom: 'Pack',
    quantite_demandee: 10,
    quantite_chargee: 10,
    quantite_livree: 9,
    type_ecart: 'manquant',
    commentaire_ecart: 'Ancien motif',
    type_ecart_reception: 'manquant',
    commentaire_ecart_reception: 'Ancien motif',
};

interface Cas {
    nom: string;
    composant: Component;
    props: Record<string, unknown>;
    libelle: string;
    champQuantite: string;
    /** Motif attendu pour un manquant à cette étape (premier de la liste). */
    motifManquant: string;
    /**
     * Motifs proposés pour un surplus ; null quand la quantité est plafonnée (réception d'un
     * transfert, D3). La réception d'une vente accepte un surplus (D2 révisée le 17/12/2026).
     */
    motifsSurplus: string[] | null;
    /** Champs envoyés en plus des lignes (destination vue, ADR 0077). */
    envoiEnPlus?: Record<string, unknown>;
}

const CAS: Cas[] = [
    {
        nom: 'chargement de vente',
        composant: ChargementDialog,
        props: { commandeId: 'c1', lignes: [VENTE] },
        libelle: 'Valider le chargement',
        champQuantite: 'quantite_chargee',
        motifManquant: 'casse',
        motifsSurplus: ['ajout_demande', 'autre'],
    },
    {
        nom: 'réception de vente',
        composant: ReceptionVenteDialog,
        props: { commandeId: 'c1', lignes: [VENTE] },
        libelle: 'Valider la réception',
        champQuantite: 'quantite_livree',
        motifManquant: 'refus_client',
        motifsSurplus: ['erreur_chargement', 'erreur_comptage', 'autre'],
    },
    {
        nom: 'réception de transfert',
        composant: ReceptionTransfertDialog,
        props: {
            transfertId: 1,
            destinationAttendueId: 'site-sonfonia',
            // 12 chargés, 2 déjà revenus au site source : 10 attendus.
            lignes: [
                {
                    id: 'l1',
                    produit_nom: 'Pack',
                    quantite_chargee: 12,
                    quantite_recue: 9,
                    quantite_retournee: 2,
                    ecart_type: 'manquant',
                    ecart_motif: 'Ancien motif',
                },
            ],
        },
        libelle: 'Valider la réception',
        champQuantite: 'quantite_recue',
        motifManquant: 'ramene_site_source',
        motifsSurplus: null,
        envoiEnPlus: { destination_attendue_id: 'site-sonfonia' },
    },
    {
        nom: 'chargement de transfert',
        composant: ChargementTransfertDialog,
        props: {
            transfertId: 1,
            lignes: [{ id: 'l1', produit_nom: 'Pack', quantite_demandee: 10 }],
        },
        libelle: 'Valider et partir en livraison',
        champQuantite: 'quantite_chargee',
        motifManquant: 'non_prepare',
        motifsSurplus: ['ajout_demande', 'autre'],
    },
];

function monter(cas: Cas) {
    return mount(cas.composant, {
        props: { visible: true, motifsEcart: CATALOGUE, ...cas.props },
        global: {
            stubs: {
                Dialog: DialogStub,
                InputNumber: QuantiteStub,
                InputText: TexteStub,
                MotifEcartSelect: MotifStub,
            },
        },
    });
}

async function saisirQuantite(wrapper: VueWrapper, valeur: unknown) {
    wrapper.findComponent(QuantiteStub).vm.$emit('update:modelValue', valeur);
    await nextTick();
}

async function choisirMotif(
    wrapper: VueWrapper,
    motif: string | null,
    commentaire = '',
) {
    const champ = wrapper.findComponent(MotifStub);
    champ.vm.$emit('update:motif', motif);
    champ.vm.$emit('update:commentaire', commentaire);
    await nextTick();
}

const sens = (wrapper: VueWrapper) =>
    wrapper.find('[data-testid="sens-ecart"]').text();

/** Bouton de validation : actif ou non, et raison affichée en infobulle quand il est désactivé. */
function etatBouton(wrapper: VueWrapper, cas: Cas) {
    const b = bouton(wrapper, cas.libelle)!;
    return {
        actif: b.attributes('disabled') === undefined,
        raison: b.attributes('title'),
    };
}

async function valider(wrapper: VueWrapper, cas: Cas): Promise<void> {
    await wrapper
        .findAll('button')
        .find((b) => b.text().includes(cas.libelle))!
        .trigger('click');
}

describe.each(CAS)('$nom', (cas) => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    it("s'ouvre vide, même avec une saisie précédente en base", () => {
        const wrapper = monter(cas);

        expect(
            wrapper.findComponent(QuantiteStub).props('modelValue'),
        ).toBeNull();
        expect(wrapper.findComponent(MotifStub).props('motif')).toBeNull();
        expect(wrapper.findComponent(MotifStub).props('obligatoire')).toBe(
            false,
        );
        expect(sens(wrapper)).toBe('—');
    });

    it('le type est calculé et affiché, jamais sélectionnable', async () => {
        const wrapper = monter(cas);

        // Aucune liste en dehors du motif : le type n'est plus un champ.
        expect(wrapper.findAllComponents({ name: 'Select' })).toHaveLength(0);
        expect(wrapper.findAllComponents({ name: 'Dropdown' })).toHaveLength(0);

        await saisirQuantite(wrapper, 10);
        expect(sens(wrapper)).toBe('Conforme');

        await saisirQuantite(wrapper, 7);
        expect(sens(wrapper)).toBe('Manquant');

        if (cas.motifsSurplus) {
            await saisirQuantite(wrapper, 12);
            expect(sens(wrapper)).toBe('Surplus');
        }
    });

    it("propose les motifs de l'étape et du sens calculé", async () => {
        const wrapper = monter(cas);
        const motifs = () =>
            (
                wrapper.findComponent(MotifStub).props('options') as {
                    value: string;
                }[]
            ).map((o) => o.value);

        await saisirQuantite(wrapper, 10);
        expect(motifs()).toEqual([]);

        await saisirQuantite(wrapper, 7);
        expect(motifs()[0]).toBe(cas.motifManquant);
        expect(wrapper.findComponent(MotifStub).props('obligatoire')).toBe(
            true,
        );

        if (cas.motifsSurplus) {
            await saisirQuantite(wrapper, 12);
            expect(motifs()).toEqual(cas.motifsSurplus);
        }
    });

    it("bouton désactivé dès l'ouverture, sans quantité, sans motif, ni « Autre » sans commentaire", async () => {
        const wrapper = monter(cas);
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: '« Pack » : saisissez la quantité (0 est accepté).',
        });

        await saisirQuantite(wrapper, 0);
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: "« Pack » : indiquez le motif de l'écart (-10).",
        });

        await choisirMotif(wrapper, 'autre', '   ');
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: '« Pack » : précisez le motif « Autre » par un commentaire.',
        });

        await valider(wrapper, cas);
        expect(router.post).not.toHaveBeenCalled();

        await choisirMotif(wrapper, 'autre', 'Erreur de préparation');
        expect(etatBouton(wrapper, cas).actif).toBe(true);
    });

    it('écart avec un motif valide : bouton actif ; redevient désactivé si la saisie ne vaut plus', async () => {
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 7);
        expect(etatBouton(wrapper, cas).actif).toBe(false);

        await choisirMotif(wrapper, cas.motifManquant);
        expect(etatBouton(wrapper, cas).actif).toBe(true);

        // Quantité conforme : aucun motif n'est exigé.
        await saisirQuantite(wrapper, 10);
        expect(etatBouton(wrapper, cas).actif).toBe(true);

        await saisirQuantite(wrapper, null);
        expect(etatBouton(wrapper, cas).actif).toBe(false);
    });

    it('envoie la répartition sans type, une seule fois malgré un double clic', async () => {
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 0);
        await choisirMotif(wrapper, cas.motifManquant, '  Rien reçu  ');

        // Deux appels dans le même tour : le bouton n'a pas encore été désactivé à l'écran.
        const { submit } = wrapper.findComponent(SaisieQuantitesDialog)
            .vm as unknown as { submit: () => void };
        submit();
        submit();

        expect(router.post).toHaveBeenCalledTimes(1);
        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            ...cas.envoiEnPlus,
            lignes: [
                {
                    id: 'l1',
                    [cas.champQuantite]: 0,
                    ecarts: [
                        {
                            motif: cas.motifManquant,
                            quantite: 10,
                            commentaire: 'Rien reçu',
                        },
                    ],
                },
            ],
        });
    });

    it('accepte une quantité conforme sans motif', async () => {
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 10);
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: true,
            raison: undefined,
        });
        await valider(wrapper, cas);

        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            ...cas.envoiEnPlus,
            lignes: [{ id: 'l1', [cas.champQuantite]: 10, ecarts: [] }],
        });
    });

    it('une quantité effacée redevient vide, pas 0', async () => {
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 10);
        await saisirQuantite(wrapper, null);
        await valider(wrapper, cas);

        expect(sens(wrapper)).toBe('—');
        expect(etatBouton(wrapper, cas).actif).toBe(false);
        expect(router.post).not.toHaveBeenCalled();
    });
});

describe('plusieurs lignes', () => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    it('le bouton ne s’active que lorsque toutes les lignes sont valides', async () => {
        const cas = {
            ...CAS[3],
            props: {
                transfertId: 1,
                lignes: [
                    { id: 'l1', produit_nom: 'Pack', quantite_demandee: 10 },
                    { id: 'l2', produit_nom: 'Bidon', quantite_demandee: 5 },
                ],
            },
        };
        const wrapper = monter(cas);

        await saisirQuantiteN(wrapper, 0, 10);
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: '« Bidon » : saisissez la quantité (0 est accepté).',
        });

        await saisirQuantiteN(wrapper, 1, 3);
        expect(etatBouton(wrapper, cas).actif).toBe(false);

        await choisirMotifN(wrapper, 1, 'casse');
        expect(etatBouton(wrapper, cas).actif).toBe(true);
    });
});

describe('réception d’une vente', () => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    it('accepte plus que le chargé et envoie le surplus avec son motif', async () => {
        // 10 chargés, 12 trouvés chez le client et acceptés : aucun plafond à la saisie.
        const wrapper = monter(CAS[1]);
        expect(
            wrapper.findComponent(QuantiteStub).attributes('max'),
        ).toBeUndefined();

        await saisirQuantite(wrapper, 12);
        expect(etatBouton(wrapper, CAS[1]).raison).toBe(
            "« Pack » : indiquez le motif de l'écart (+2).",
        );

        await choisirMotif(wrapper, 'erreur_chargement');
        await valider(wrapper, CAS[1]);

        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            lignes: [
                {
                    id: 'l1',
                    quantite_livree: 12,
                    ecarts: [
                        {
                            motif: 'erreur_chargement',
                            quantite: 2,
                            commentaire: null,
                        },
                    ],
                },
            ],
        });
    });
});

describe('chargement d’une précommande', () => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    it('laisse au serveur la part non préparée et ne qualifie que le reste', async () => {
        // ECLOG-006 : 540 demandés, 500 préparés, 490 chargés → 40 posés par le serveur + 10.
        const wrapper = monter({
            ...CAS[0],
            props: {
                commandeId: 'c1',
                lignes: [
                    {
                        ...VENTE,
                        quantite_demandee: 540,
                        quantite_preparee: 500,
                    },
                ],
            },
        });

        await saisirQuantite(wrapper, 500);
        expect(wrapper.findComponent(MotifStub).props('obligatoire')).toBe(
            false,
        );

        await saisirQuantite(wrapper, 490);
        await choisirMotif(wrapper, 'casse');
        await valider(wrapper, CAS[0]);

        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            lignes: [
                {
                    id: 'l1',
                    quantite_chargee: 490,
                    ecarts: [
                        { motif: 'casse', quantite: 10, commentaire: null },
                    ],
                },
            ],
        });
    });
});

function bouton(wrapper: VueWrapper, texte: string) {
    return wrapper.findAll('button').find((b) => b.text().includes(texte));
}

async function saisirQuantiteN(
    wrapper: VueWrapper,
    n: number,
    valeur: unknown,
) {
    wrapper
        .findAllComponents(QuantiteStub)
        [n].vm.$emit('update:modelValue', valeur);
    await nextTick();
}

async function choisirMotifN(
    wrapper: VueWrapper,
    n: number,
    motif: string,
    commentaire = '',
) {
    const champ = wrapper.findAllComponents(MotifStub)[n];
    champ.vm.$emit('update:motif', motif);
    champ.vm.$emit('update:commentaire', commentaire);
    await nextTick();
}

describe.each(CAS)('répartition entre plusieurs motifs — $nom', (cas) => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    it('un motif couvre tout l’écart ; « Ajouter un motif » répartit et contrôle la somme', async () => {
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 0);
        expect(bouton(wrapper, 'Ajouter un motif')).toBeUndefined();

        await choisirMotif(wrapper, cas.motifManquant);
        await bouton(wrapper, 'Ajouter un motif')!.trigger('click');

        // Deux parts : la première garde tout l'écart, la seconde est à compléter.
        const parts = wrapper.findAllComponents(MotifStub);
        expect(parts).toHaveLength(2);
        expect(
            (parts[1].props('options') as { value: string }[]).map(
                (o) => o.value,
            ),
        ).not.toContain(cas.motifManquant);
        // La part ajoutée est vide : elle est signalée, pas « entièrement réparti ».
        expect(wrapper.find('[data-testid="reste-a-repartir"]').text()).toBe(
            'Motif 2 incomplet : indiquez sa quantité et son motif, ou retirez-le.',
        );

        await choisirMotifN(wrapper, 1, 'autre', 'Erreur de saisie');
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: '« Pack » : indiquez la quantité de chaque motif (au moins 1).',
        });

        // Répartition qui ne couvre pas exactement l'écart : bouton désactivé.
        await saisirQuantiteN(wrapper, 2, 3);
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: '« Pack » : les motifs couvrent 13 sur 10 à qualifier (écart -10).',
        });
        await valider(wrapper, cas);
        expect(router.post).not.toHaveBeenCalled();

        await saisirQuantiteN(wrapper, 1, 7);
        expect(wrapper.find('[data-testid="reste-a-repartir"]').text()).toBe(
            'Écart entièrement réparti (10).',
        );
        await valider(wrapper, cas);

        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            ...cas.envoiEnPlus,
            lignes: [
                {
                    id: 'l1',
                    [cas.champQuantite]: 0,
                    ecarts: [
                        {
                            motif: cas.motifManquant,
                            quantite: 7,
                            commentaire: null,
                        },
                        {
                            motif: 'autre',
                            quantite: 3,
                            commentaire: 'Erreur de saisie',
                        },
                    ],
                },
            ],
        });
    });

    it('un seul motif suffit ; une part ajoutée puis laissée vide bloque jusqu’à son retrait', async () => {
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 0);
        await choisirMotif(wrapper, cas.motifManquant);

        // Un seul motif couvre tout l'écart : aucune seconde part n'est créée d'office.
        expect(wrapper.findAllComponents(MotifStub)).toHaveLength(1);
        expect(etatBouton(wrapper, cas).actif).toBe(true);

        await bouton(wrapper, 'Ajouter un motif')!.trigger('click');
        expect(etatBouton(wrapper, cas).actif).toBe(false);

        await wrapper
            .find('button[aria-label="Retirer le motif 2 : Pack"]')
            .trigger('click');
        expect(wrapper.findAllComponents(MotifStub)).toHaveLength(1);
        expect(etatBouton(wrapper, cas).actif).toBe(true);

        // Deux motifs qui couvrent exactement l'écart (6 + 4 = 10) : bouton actif.
        await bouton(wrapper, 'Ajouter un motif')!.trigger('click');
        await choisirMotifN(wrapper, 1, 'autre', 'Erreur de saisie');
        await saisirQuantiteN(wrapper, 1, 6);
        await saisirQuantiteN(wrapper, 2, 4);
        expect(wrapper.find('[data-testid="reste-a-repartir"]').text()).toBe(
            'Écart entièrement réparti (10).',
        );
        expect(etatBouton(wrapper, cas).actif).toBe(true);
    });

    it('revient à un seul motif quand le sens change ou qu’une part est retirée', async () => {
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 0);
        await choisirMotif(wrapper, cas.motifManquant);
        await bouton(wrapper, 'Ajouter un motif')!.trigger('click');
        expect(wrapper.findAllComponents(MotifStub)).toHaveLength(2);

        await wrapper
            .find('button[aria-label="Retirer le motif 2 : Pack"]')
            .trigger('click');
        expect(wrapper.findAllComponents(MotifStub)).toHaveLength(1);

        await bouton(wrapper, 'Ajouter un motif')!.trigger('click');
        await saisirQuantite(wrapper, 10);
        expect(wrapper.findAllComponents(MotifStub)).toHaveLength(1);
        expect(wrapper.find('[data-testid="reste-a-repartir"]').exists()).toBe(
            false,
        );
    });

    it('une ligne conforme n’a qu’un seul champ de quantité (parcours Playwright)', async () => {
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 10);

        expect(wrapper.findAllComponents(QuantiteStub)).toHaveLength(1);
    });
});

describe('excédent', () => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    it.each(CAS.filter((c) => c !== CAS[2]))(
        'ne se déclare pas au $nom',
        (cas) => {
            expect(bouton(monter(cas), 'Déclarer un excédent')).toBeUndefined();
        },
    );

    it('se déclare à part à la réception d’un transfert, commentaire facultatif', async () => {
        const cas = CAS[2];
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 10);
        await bouton(wrapper, 'Déclarer un excédent')!.trigger('click');

        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: "« Pack » : indiquez la quantité de l'excédent (au moins 1), ou retirez-le.",
        });

        await saisirQuantiteN(wrapper, 1, 3);
        await valider(wrapper, cas);

        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            ...cas.envoiEnPlus,
            lignes: [
                {
                    id: 'l1',
                    quantite_recue: 10,
                    ecarts: [],
                    quantite_excedent: 3,
                    commentaire_excedent: null,
                },
            ],
        });

        // Avec un commentaire, il est envoyé sans les espaces autour.
        vi.mocked(router.post).mockReset();
        const autre = monter(cas);
        await saisirQuantite(autre, 10);
        await bouton(autre, 'Déclarer un excédent')!.trigger('click');
        await saisirQuantiteN(autre, 1, 3);
        autre
            .findComponent(TexteStub)
            .vm.$emit('update:modelValue', '  Trois bidons en trop  ');
        await nextTick();
        await valider(autre, cas);
        expect(
            (
                vi.mocked(router.post).mock.calls[0][1] as {
                    lignes: Record<string, unknown>[];
                }
            ).lignes[0].commentaire_excedent,
        ).toBe('Trois bidons en trop');
    });

    it('retiré, il n’est pas envoyé', async () => {
        const cas = CAS[2];
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 10);
        await bouton(wrapper, 'Déclarer un excédent')!.trigger('click');
        await saisirQuantiteN(wrapper, 1, 3);
        await wrapper
            .find('button[aria-label="Retirer l\'excédent : Pack"]')
            .trigger('click');
        await valider(wrapper, cas);

        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            ...cas.envoiEnPlus,
            lignes: [{ id: 'l1', quantite_recue: 10, ecarts: [] }],
        });
    });
});
