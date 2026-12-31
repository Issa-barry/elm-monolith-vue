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

/** Commentaire général de l'opération (facultatif, en bas de la fenêtre). */
const CommentaireStub = defineComponent({
    name: 'CommentaireStub',
    props: { modelValue: { type: null, default: null } },
    emits: ['update:modelValue'],
    setup: () => () => h('textarea'),
});

/** Motif : seul champ à choisir (ADR 0081) ; reçoit la liste de l'étape et du sens. */
const MotifStub = defineComponent({
    name: 'MotifStub',
    props: {
        motif: { type: null, default: null },
        options: { type: Array, default: () => [] },
        obligatoire: Boolean,
        article: { type: String, default: '' },
    },
    emits: ['update:motif'],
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
        // Révision du 20/12/2026 : même liste que la réception d'une vente.
        surplus: [
            option('erreur_chargement'),
            option('erreur_comptage'),
            option('autre'),
        ],
    },
};

const TRAITEMENTS = [
    { value: 'conserver', label: 'Conserver à destination' },
    { value: 'retourner', label: 'Retourner au site source' },
    { value: 'classer', label: 'Classer sans suite' },
];
const TRAITEMENTS_VENTE = [
    { value: 'accepter', label: 'Accepté par le client' },
    { value: 'refuser', label: 'Refusé par le client' },
];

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
     * Motifs proposés pour un surplus. Les réceptions acceptent un surplus (vente : D2 révisée le
     * 17/12/2026 ; transfert : révision du 20/12/2026, traité ensuite en seconde étape).
     */
    motifsSurplus: string[];
    /** Quantité d'un manquant accepté : 0, sauf au chargement d'un transfert, qui ne part jamais vide (ECLOG-015). */
    quantiteManquante: number;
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
        quantiteManquante: 0,
    },
    {
        nom: 'réception de vente',
        composant: ReceptionVenteDialog,
        props: {
            commandeId: 'c1',
            lignes: [VENTE],
            traitementsSurplus: TRAITEMENTS_VENTE,
        },
        libelle: 'Valider la réception',
        champQuantite: 'quantite_livree',
        motifManquant: 'refus_client',
        motifsSurplus: ['erreur_chargement', 'erreur_comptage', 'autre'],
        quantiteManquante: 0,
    },
    {
        nom: 'réception de transfert',
        composant: ReceptionTransfertDialog,
        props: {
            transfertId: 1,
            destinationAttendueId: 'site-sonfonia',
            traitementsSurplus: TRAITEMENTS,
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
        motifsSurplus: ['erreur_chargement', 'erreur_comptage', 'autre'],
        quantiteManquante: 0,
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
        quantiteManquante: 1,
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
                Textarea: CommentaireStub,
                MotifEcartSelect: MotifStub,
            },
        },
    });
}

async function saisirQuantite(wrapper: VueWrapper, valeur: unknown) {
    wrapper.findComponent(QuantiteStub).vm.$emit('update:modelValue', valeur);
    await nextTick();
}

async function choisirMotif(wrapper: VueWrapper, motif: string | null) {
    wrapper.findComponent(MotifStub).vm.$emit('update:motif', motif);
    await nextTick();
}

async function saisirCommentaire(wrapper: VueWrapper, texte: string) {
    wrapper.findComponent(CommentaireStub).vm.$emit('update:modelValue', texte);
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

        await saisirQuantite(wrapper, 12);
        expect(sens(wrapper)).toBe('Surplus');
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

        await saisirQuantite(wrapper, 12);
        expect(motifs()).toEqual(cas.motifsSurplus);
    });

    it("bouton désactivé dès l'ouverture, sans quantité ni motif ; « Autre » suffit (ECLOG-005 révisée)", async () => {
        const wrapper = monter(cas);
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: '« Pack » : saisissez la quantité (0 est accepté).',
        });

        await saisirQuantite(wrapper, cas.quantiteManquante);
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: `« Pack » : indiquez le motif de l'écart (${cas.quantiteManquante - 10}).`,
        });

        await valider(wrapper, cas);
        expect(router.post).not.toHaveBeenCalled();

        // Aucun commentaire n'est exigé, ni par ligne ni en général.
        await choisirMotif(wrapper, 'autre');
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: true,
            raison: undefined,
        });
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

    it('envoie le motif sans type et le commentaire général, une seule fois malgré un double clic', async () => {
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, cas.quantiteManquante);
        await choisirMotif(wrapper, cas.motifManquant);
        await saisirCommentaire(wrapper, '  Rien reçu  ');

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
                    [cas.champQuantite]: cas.quantiteManquante,
                    ecarts: [
                        {
                            motif: cas.motifManquant,
                            quantite: 10 - cas.quantiteManquante,
                        },
                    ],
                },
            ],
            commentaire: 'Rien reçu',
        });
    });

    it('propose un seul commentaire général facultatif, après les lignes', async () => {
        const wrapper = monter(cas);
        const champ = wrapper.find('[data-testid="commentaire-general"]');

        expect(wrapper.findAllComponents(CommentaireStub)).toHaveLength(1);
        expect(champ.attributes('required')).toBeUndefined();
        expect(champ.attributes('aria-required')).toBeUndefined();
        expect(wrapper.find('label[for="commentaire-general"]').text()).toBe(
            'Commentaire général (facultatif)',
        );
        // Placé après le tableau des produits.
        const html = wrapper.html();
        expect(html.indexOf('commentaire-general')).toBeGreaterThan(
            html.indexOf('</table>'),
        );

        // Un commentaire fait d'espaces n'est pas envoyé.
        await saisirQuantite(wrapper, 10);
        await saisirCommentaire(wrapper, '   ');
        await valider(wrapper, cas);
        expect(
            vi.mocked(router.post).mock.calls[0][1] as Record<string, unknown>,
        ).not.toHaveProperty('commentaire');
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

/** Un transfert ne part jamais vide (ADR 0081, ECLOG-015). */
describe('chargement d’un transfert entièrement à zéro', () => {
    beforeEach(() => vi.mocked(router.post).mockReset());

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
    const alerte = (wrapper: VueWrapper) =>
        wrapper.find('[data-testid="tout-a-zero"]');

    it('bouton désactivé avec la raison affichée, même avec des motifs', async () => {
        const wrapper = monter(cas);
        await saisirQuantiteN(wrapper, 0, 0);
        // La seconde ligne n'est pas encore saisie : rien ne dit que tout est à zéro.
        expect(alerte(wrapper).exists()).toBe(false);

        await saisirQuantiteN(wrapper, 1, 0);
        await choisirMotifN(wrapper, 0, 'casse');
        await choisirMotifN(wrapper, 1, 'casse');

        expect(alerte(wrapper).text()).toBe(
            "Aucune marchandise n'a été chargée. Vous ne pouvez pas valider le départ de ce transfert. Si aucun produit ne doit être transféré, veuillez annuler le transfert.",
        );
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: alerte(wrapper).text(),
        });
        await valider(wrapper, cas);
        expect(router.post).not.toHaveBeenCalled();
    });

    it('une seule ligne chargée suffit, l’autre reste à zéro avec son motif', async () => {
        const wrapper = monter(cas);
        await saisirQuantiteN(wrapper, 0, 0);
        await saisirQuantiteN(wrapper, 1, 0);
        await choisirMotifN(wrapper, 0, 'casse');
        await saisirQuantiteN(wrapper, 1, 5);

        expect(alerte(wrapper).exists()).toBe(false);
        expect(etatBouton(wrapper, cas).actif).toBe(true);
        await valider(wrapper, cas);
        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            lignes: [
                {
                    id: 'l1',
                    quantite_chargee: 0,
                    ecarts: [{ motif: 'casse', quantite: 10 }],
                },
                { id: 'l2', quantite_chargee: 5, ecarts: [] },
            ],
        });
    });
});

/**
 * Réception d'une vente (D2 révisée le 17/12/2026, révision du 20/12/2026) : aucun plafond à la
 * saisie ; un surplus est qualifié par son motif puis accepté ou refusé par le client à une seconde
 * étape.
 */
describe('réception d’une vente', () => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    async function jusquAuTraitement(wrapper: VueWrapper) {
        expect(
            wrapper.findComponent(QuantiteStub).attributes('max'),
        ).toBeUndefined();
        await saisirQuantite(wrapper, 12);
        expect(
            wrapper.find('[data-testid="etape-suivante"]').attributes('title'),
        ).toBe("« Pack » : indiquez le motif de l'écart (+2).");
        await choisirMotif(wrapper, 'erreur_chargement');
        await wrapper.find('[data-testid="etape-suivante"]').trigger('click');
        await nextTick();
    }

    it('surplus accepté par le client : envoyé avec son motif et « accepter »', async () => {
        const wrapper = monter(CAS[1]);
        await jusquAuTraitement(wrapper);

        const bloc = wrapper.find('[data-testid="traitement-surplus-l1"]');
        expect(
            bloc
                .findAll('input[type="radio"]')
                .map((r) => r.attributes('value')),
        ).toEqual(['accepter', 'refuser']);
        expect(
            wrapper.find('[data-testid="traitements-surplus"]').text(),
        ).toContain('Indiquez si le client accepte chaque surplus.');
        expect(etatBouton(wrapper, CAS[1]).raison).toBe(
            '« Pack » : choisissez le traitement du surplus (+2).',
        );

        await bloc.find('input[value="accepter"]').setValue();
        await valider(wrapper, CAS[1]);

        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            lignes: [
                {
                    id: 'l1',
                    quantite_livree: 12,
                    ecarts: [{ motif: 'erreur_chargement', quantite: 2 }],
                    traitement_surplus: 'accepter',
                },
            ],
        });
    });

    it('surplus refusé par le client : aucune justification exigée', async () => {
        const wrapper = monter(CAS[1]);
        await jusquAuTraitement(wrapper);

        await wrapper
            .find(
                '[data-testid="traitement-surplus-l1"] input[value="refuser"]',
            )
            .setValue();
        expect(wrapper.find('#justification-l1').exists()).toBe(false);
        expect(etatBouton(wrapper, CAS[1]).actif).toBe(true);
        await valider(wrapper, CAS[1]);

        expect(
            (
                vi.mocked(router.post).mock.calls[0][1] as {
                    lignes: Record<string, unknown>[];
                }
            ).lignes[0].traitement_surplus,
        ).toBe('refuser');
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
                    ecarts: [{ motif: 'casse', quantite: 10 }],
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

/** Motif de la n-ième ligne (une ligne n'a qu'un motif). */
async function choisirMotifN(wrapper: VueWrapper, n: number, motif: string) {
    wrapper.findAllComponents(MotifStub)[n].vm.$emit('update:motif', motif);
    await nextTick();
}

/**
 * Un seul motif choisi par ligne (ADR 0081, D8 révisée le 20/12/2026) : ni « Ajouter un motif », ni
 * répartition ; le motif choisi couvre tout l'écart et un seul élément est envoyé dans `ecarts`.
 */
describe.each(CAS)('un seul motif par ligne — $nom', (cas) => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    it('ne propose jamais d’ajouter un deuxième motif', async () => {
        const wrapper = monter(cas);
        const aucuneRepartition = () => {
            expect(bouton(wrapper, 'Ajouter un motif')).toBeUndefined();
            expect(wrapper.findAllComponents(MotifStub)).toHaveLength(1);
            expect(wrapper.find('[data-testid="part-ecart"]').exists()).toBe(
                false,
            );
            expect(
                wrapper.find('[data-testid="reste-a-repartir"]').exists(),
            ).toBe(false);
        };

        aucuneRepartition();
        await saisirQuantite(wrapper, 0);
        aucuneRepartition();
        await choisirMotif(wrapper, cas.motifManquant);
        aucuneRepartition();
        await choisirMotif(wrapper, 'autre');
        aucuneRepartition();
    });

    it('le motif choisi couvre tout l’écart : un seul élément envoyé, remplacé si le motif change', async () => {
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, cas.quantiteManquante);
        await choisirMotif(wrapper, cas.motifManquant);
        await choisirMotif(wrapper, 'autre');
        await valider(wrapper, cas);

        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            ...cas.envoiEnPlus,
            lignes: [
                {
                    id: 'l1',
                    [cas.champQuantite]: cas.quantiteManquante,
                    ecarts: [
                        {
                            motif: 'autre',
                            quantite: 10 - cas.quantiteManquante,
                        },
                    ],
                },
            ],
        });
    });

    it('une ligne conforme n’a qu’un seul champ de quantité et aucun motif (parcours Playwright)', async () => {
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 10);

        expect(wrapper.findAllComponents(QuantiteStub)).toHaveLength(1);
        expect(wrapper.findComponent(MotifStub).props('obligatoire')).toBe(
            false,
        );
    });
});

/**
 * Surplus de la réception d'un transfert (révision du 20/12/2026) : le reçu peut dépasser l'attendu,
 * le surplus est calculé sans ressaisie, qualifié par son motif puis traité dans une seconde étape.
 * Plus aucune déclaration d'excédent à part.
 */
describe('surplus de la réception d’un transfert', () => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    const etapeSuivante = (wrapper: VueWrapper) =>
        wrapper.find('[data-testid="etape-suivante"]');
    const etapeTraitement = (wrapper: VueWrapper) =>
        wrapper.find('[data-testid="traitements-surplus"]');

    async function choisirTraitement(
        wrapper: VueWrapper,
        id: string,
        traitement: string,
    ) {
        await wrapper
            .find(`input[name="traitement-${id}"][value="${traitement}"]`)
            .setValue();
    }

    async function passerALaSuite(wrapper: VueWrapper) {
        await etapeSuivante(wrapper).trigger('click');
        await nextTick();
    }

    it.each(CAS)('aucune déclaration d’excédent au $nom', (cas) => {
        expect(bouton(monter(cas), 'Déclarer un excédent')).toBeUndefined();
    });

    it.each(CAS.filter((c) => c !== CAS[1] && c !== CAS[2]))(
        'aucune seconde étape au $nom, même avec un surplus',
        async (cas) => {
            const wrapper = monter(cas);
            await saisirQuantite(wrapper, 12);
            expect(etapeSuivante(wrapper).exists()).toBe(false);
            expect(wrapper.find('[data-testid="etape-saisie"]').exists()).toBe(
                false,
            );
        },
    );

    it('sans surplus, la réception se valide en une seule étape', async () => {
        const wrapper = monter(CAS[2]);
        await saisirQuantite(wrapper, 10);

        expect(etapeSuivante(wrapper).exists()).toBe(false);
        expect(etatBouton(wrapper, CAS[2]).actif).toBe(true);
    });

    it('reçu 12 pour 10 attendus : motif exigé, puis traitement, puis envoi', async () => {
        const cas = CAS[2];
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 12);

        // Étape 1 : le surplus est calculé et qualifié ; le bouton de validation laisse la place à « Suivant ».
        expect(wrapper.find('[data-testid="etape-saisie"]').text()).toContain(
            'Étape 1 sur 2',
        );
        expect(bouton(wrapper, cas.libelle)).toBeUndefined();
        expect(etapeSuivante(wrapper).attributes('disabled')).toBeDefined();
        expect(etapeSuivante(wrapper).attributes('title')).toBe(
            "« Pack » : indiquez le motif de l'écart (+2).",
        );

        await choisirMotif(wrapper, 'erreur_chargement');
        expect(etapeSuivante(wrapper).attributes('disabled')).toBeUndefined();
        expect(etapeTraitement(wrapper).exists()).toBe(false);

        // Étape 2 : seul le surplus est à traiter, le tableau des quantités est masqué.
        await passerALaSuite(wrapper);
        expect(wrapper.find('[data-testid="etape-saisie"]').text()).toContain(
            'Étape 2 sur 2',
        );
        expect(etapeTraitement(wrapper).text()).toContain('surplus de 2');
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: '« Pack » : choisissez le traitement du surplus (+2).',
        });

        await choisirTraitement(wrapper, 'l1', 'retourner');
        expect(etatBouton(wrapper, cas).actif).toBe(true);
        await valider(wrapper, cas);

        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            ...cas.envoiEnPlus,
            lignes: [
                {
                    id: 'l1',
                    quantite_recue: 12,
                    ecarts: [{ motif: 'erreur_chargement', quantite: 2 }],
                    traitement_surplus: 'retourner',
                },
            ],
        });
    });

    it('classer sans suite exige une justification, envoyée sans espaces autour', async () => {
        const cas = CAS[2];
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 13);
        await choisirMotif(wrapper, 'autre');
        await passerALaSuite(wrapper);
        await choisirTraitement(wrapper, 'l1', 'classer');

        const justification = () =>
            wrapper
                .findAllComponents(CommentaireStub)
                .find((c) => c.attributes('id') === 'justification-l1')!;
        expect(justification().attributes('required')).toBeDefined();
        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: '« Pack » : justifiez le classement sans suite du surplus.',
        });

        justification().vm.$emit('update:modelValue', '  Bidons offerts  ');
        await nextTick();
        await valider(wrapper, cas);

        expect(
            (
                vi.mocked(router.post).mock.calls[0][1] as {
                    lignes: Record<string, unknown>[];
                }
            ).lignes[0],
        ).toEqual({
            id: 'l1',
            quantite_recue: 13,
            ecarts: [{ motif: 'autre', quantite: 3 }],
            traitement_surplus: 'classer',
            commentaire_surplus: 'Bidons offerts',
        });
    });

    it('retour aux quantités : un surplus corrigé supprime la seconde étape', async () => {
        const cas = CAS[2];
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 12);
        await choisirMotif(wrapper, 'erreur_comptage');
        await passerALaSuite(wrapper);
        await choisirTraitement(wrapper, 'l1', 'conserver');

        await bouton(wrapper, 'Retour aux quantités')!.trigger('click');
        await saisirQuantite(wrapper, 10);

        expect(etapeSuivante(wrapper).exists()).toBe(false);
        expect(etapeTraitement(wrapper).exists()).toBe(false);
        await valider(wrapper, cas);
        // Aucun traitement envoyé sans surplus, même choisi auparavant.
        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            ...cas.envoiEnPlus,
            lignes: [{ id: 'l1', quantite_recue: 10, ecarts: [] }],
        });
    });

    it('plusieurs produits : conforme, manquant et surplus, seul le surplus est à traiter', async () => {
        const cas: Cas = {
            ...CAS[2],
            props: {
                ...CAS[2].props,
                lignes: [
                    { id: 'l1', produit_nom: 'Pack', quantite_chargee: 10 },
                    { id: 'l2', produit_nom: 'Bidon', quantite_chargee: 5 },
                    { id: 'l3', produit_nom: 'Fontaine', quantite_chargee: 4 },
                ],
            },
        };
        const wrapper = monter(cas);
        await saisirQuantiteN(wrapper, 0, 10);
        await saisirQuantiteN(wrapper, 1, 3);
        await saisirQuantiteN(wrapper, 2, 6);

        // Seuls les écarts exigent un motif : la ligne conforme n'en demande pas.
        const motifs = wrapper.findAllComponents(MotifStub);
        expect(motifs.map((m) => m.props('obligatoire'))).toEqual([
            false,
            true,
            true,
        ]);
        await choisirMotifN(wrapper, 1, 'casse');
        await choisirMotifN(wrapper, 2, 'erreur_chargement');
        await passerALaSuite(wrapper);

        expect(
            wrapper.find('[data-testid="traitement-surplus-l3"]').exists(),
        ).toBe(true);
        expect(
            wrapper.find('[data-testid="traitement-surplus-l1"]').exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-testid="traitement-surplus-l2"]').exists(),
        ).toBe(false);

        await choisirTraitement(wrapper, 'l3', 'conserver');
        await valider(wrapper, cas);

        expect(vi.mocked(router.post).mock.calls[0][1]).toEqual({
            ...cas.envoiEnPlus,
            lignes: [
                { id: 'l1', quantite_recue: 10, ecarts: [] },
                {
                    id: 'l2',
                    quantite_recue: 3,
                    ecarts: [{ motif: 'casse', quantite: 2 }],
                },
                {
                    id: 'l3',
                    quantite_recue: 6,
                    ecarts: [{ motif: 'erreur_chargement', quantite: 2 }],
                    traitement_surplus: 'conserver',
                },
            ],
        });
    });
});

/**
 * Attendu de la réception d'un transfert (chargé − retourné, ECLOG-003) : une saisie au-delà n'est ni
 * refusée ni ramenée en silence à l'attendu ; elle reste affichée et l'écart devient un surplus
 * (révision du 20/12/2026). Les autres plafonds (préparé d'une précommande) restent bloquants.
 */
describe('plafond de l’étape', () => {
    beforeEach(() => vi.mocked(router.post).mockReset());

    const reception = (chargee: number, retournee = 0): Cas => ({
        ...CAS[2],
        props: {
            ...CAS[2].props,
            lignes: [
                {
                    id: 'l1',
                    produit_nom: 'Pack',
                    quantite_chargee: chargee,
                    quantite_recue: null,
                    quantite_retournee: retournee,
                },
            ],
        },
    });

    const message = (wrapper: VueWrapper) =>
        wrapper.find('[data-testid="plafond-depasse"]');

    it('chargé 5, reçu 5 : conforme, sans message', async () => {
        const cas = reception(5);
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 5);

        expect(sens(wrapper)).toBe('Conforme');
        expect(message(wrapper).exists()).toBe(false);
        expect(etatBouton(wrapper, cas).actif).toBe(true);
    });

    it.each([
        [7, 2],
        [10, 5],
    ])(
        'chargé 5, reçu %s : surplus de %s, saisie conservée, aucun refus',
        async (recu, surplus) => {
            const cas = reception(5);
            const wrapper = monter(cas);
            expect(
                wrapper.findComponent(QuantiteStub).attributes('max'),
            ).toBeUndefined();
            await saisirQuantite(wrapper, recu);

            expect(
                wrapper.findComponent(QuantiteStub).props('modelValue'),
            ).toBe(recu);
            expect(sens(wrapper)).toBe('Surplus');
            expect(message(wrapper).exists()).toBe(false);
            expect(
                wrapper
                    .find('[data-testid="etape-suivante"]')
                    .attributes('title'),
            ).toBe(`« Pack » : indiquez le motif de l'écart (+${surplus}).`);
        },
    );

    it('chargé 10, retour 3, reçu 8 : surplus de 1 ; 7 est conforme', async () => {
        const cas = reception(10, 3);
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 8);

        expect(sens(wrapper)).toBe('Surplus');
        expect(
            wrapper.find('[data-testid="etape-suivante"]').attributes('title'),
        ).toBe("« Pack » : indiquez le motif de l'écart (+1).");

        await saisirQuantite(wrapper, 7);
        expect(sens(wrapper)).toBe('Conforme');
        expect(message(wrapper).exists()).toBe(false);
        expect(etatBouton(wrapper, cas).actif).toBe(true);
    });

    it('chargement d’une précommande : au-delà du préparé, refusé sans proposer d’excédent', async () => {
        const cas: Cas = {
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
        };
        const wrapper = monter(cas);
        await saisirQuantite(wrapper, 510);

        expect(etatBouton(wrapper, cas)).toEqual({
            actif: false,
            raison: '« Pack » : 510 saisis, au plus 500 autorisés (préparé 500).',
        });
    });
});
