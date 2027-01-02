import { expect, test, type Locator, type Page } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import path from 'node:path';

// Vrai bundle, données fictives et POST interceptés : aucun transfert modifié en base.
const photo = `data:image/svg+xml,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80"><rect width="80" height="80" fill="#2563eb"/></svg>')}`;
const transfert = {
    id: 17,
    reference: 'TRF-070926-002',
    site_source_nom: 'Kouria',
    site_source_id: 1,
    site_destination_nom: 'Matoto',
    site_destination_id: 2,
    vehicule_id: 3,
    vehicule_nom: 'Alphadjo',
    immatriculation: 'BC3448',
    mode_transport: 'flotte',
    mode_transport_label: 'Véhicule de la flotte',
    transporteur_nom: null,
    transporteur_telephone: null,
    transport_reference: null,
    controle_charge: null,
    commission_attendue: true,
    equipe_livraison_id: 4,
    equipe_nom: 'Alphadjo',
    statut: 'reception',
    statut_label: 'Réceptionné',
    statut_dot_class: 'bg-emerald-500',
    date_depart_prevue: '07/09/2026',
    date_depart_reelle: '07/09/2026',
    date_arrivee_prevue: '07/09/2026',
    date_arrivee_reelle: '07/09/2026',
    notes: 'Contacter le responsable à l’arrivée.',
    createur: 'Moussa SIDIBÉ',
    validation_reception: 'accord',
    validated_by_nom: 'Moussa SIDIBÉ',
    validated_at: '07/09/2026',
    validation_motif: null,
    commission: null,
    commission_generique_genere: true,
    commission_generique_montant_total: 80000,
    commission_statut: 'impaye',
    commission_statut_label: 'Impayé',
    commission_generique_livreurs: [
        {
            id: 'livreur-1',
            nom: 'Saa Fodé',
            montant_unitaire: 1000,
            montant: 30000,
            statut_label: 'Impayé',
            statut_dot_class: 'bg-orange-500',
        },
    ],
    is_brouillon: false,
    is_cloture: false,
    is_terminal: false,
    is_annule: false,
    is_editable: false,
    created_at: '07/09/2026',
    lignes: Array.from({ length: 4 }, (_, i) => ({
        id: i + 1,
        produit_id: i + 1,
        produit_nom: i
            ? `Pack de bouteilles ${i}`
            : 'Pack Bouteille de 1500ml avec un nom particulièrement long',
        produit_code: `10000${i}`,
        produit_image_url: i ? null : photo,
        quantite_demandee: 1000,
        quantite_chargee: 1000,
        quantite_recue: 900,
        ecart: -100,
        ecart_type: 'manquant',
        ecart_label: 'Manquant',
        ecart_dot_class: 'bg-orange-500',
        ecart_motif: 'Écart constaté à la réception',
        notes: null,
        est_reception_complete: false,
    })),
    // Retours au site source (ADR 0029) : la fiche lit toujours la liste, vide ici.
    retours: [],
};

async function ouvrir(
    page: Page,
    options: {
        transfert?: Partial<typeof transfert>;
        admin?: boolean;
        advance?: boolean;
        receive?: boolean;
        cancel?: boolean;
        update?: boolean;
        dark?: boolean;
        activites?: Record<string, unknown>[];
    } = {},
) {
    const manifest = JSON.parse(
        await readFile('public/build/manifest.json', 'utf8'),
    );
    const entry = manifest['resources/js/app.ts'];
    const initialPage = {
        component: 'Logistique/Show',
        url: '/backoffice/logistique/17',
        version: null,
        props: {
            errors: {},
            flash: {},
            name: 'ELM',
            sidebarOpen: false,
            auth: {
                user: {
                    id: 'preview',
                    name: 'Aperçu UI',
                    email: 'preview@example.test',
                },
                roles: [],
                sites: [],
                permissions: { 'logistique.read': true },
            },
            theme: {
                active: { preset: 'aura', primary: 'blue', surface: 'slate' },
                allowed: {},
                locked: {},
            },
            transfert: { ...transfert, ...options.transfert },
            contexte: 'transferts',
            // Toujours envoyé par le serveur (FicheRegularisations, ADR 0081) : aucun écart à régulariser.
            regularisations: {
                parts: [],
                raison_decision_impossible: null,
                raison_invalidation_impossible: null,
            },
            // Motifs proposés par étape et par sens (ADR 0081, MotifEcart::catalogue()).
            motifs_ecart: {
                chargement_vente: { manquant: [], surplus: [] },
                chargement_transfert: {
                    manquant: [
                        { value: 'non_prepare', label: 'Non préparé' },
                        { value: 'autre', label: 'Autre' },
                    ],
                    surplus: [{ value: 'autre', label: 'Autre' }],
                },
                reception_transfert: {
                    manquant: [
                        { value: 'casse', label: 'Casse' },
                        { value: 'autre', label: 'Autre' },
                    ],
                    surplus: [],
                },
                reception_vente: { manquant: [], surplus: [] },
            },
            can_avancer: options.advance ?? false,
            can_valider_reception: options.receive ?? false,
            can_annuler: options.cancel ?? false,
            can_update: options.update ?? false,
            can_valider_reception_admin: options.admin ?? false,
            activites:
                options.activites ??
                Array.from({ length: 25 }, (_, i) => ({
                    id: i,
                    action: i ? 'statut_avance' : 'creation',
                    action_label: i
                        ? 'a validé une étape du transfert'
                        : 'a créé le transfert',
                    user_nom: 'Moussa SIDIBÉ',
                    details: null,
                    created_at: `07/09/2026 ${10 + Math.floor(i / 6)}:00`,
                })),
        },
    };
    await page.addInitScript(
        (appearance) => localStorage.setItem('appearance', appearance),
        options.dark ? 'dark' : 'light',
    );
    const data = JSON.stringify(initialPage)
        .replaceAll('&', '&amp;')
        .replaceAll('"', '&quot;')
        .replaceAll('<', '&lt;');
    const html = `<!doctype html><html lang="fr"><head><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">${entry.css.map((file: string) => `<link rel="stylesheet" href="/build/${file}">`).join('')}</head><body><div id="app" data-page="${data}"></div><script type="module" src="/build/${entry.file}"></script></body></html>`;
    const publicRoot = path.resolve('public');
    const payloads: { url: string; body: Record<string, unknown> }[] = [];
    await page.route('**/*', async (route) => {
        const request = route.request();
        const pathname = new URL(request.url()).pathname;
        if (pathname.startsWith('/backoffice/logistique')) {
            if (request.method() === 'POST')
                payloads.push({ url: pathname, body: request.postDataJSON() });
            return request.headers()['x-inertia']
                ? route.fulfill({
                      headers: { 'X-Inertia': 'true' },
                      json: initialPage,
                  })
                : route.fulfill({
                      contentType: 'text/html; charset=utf-8',
                      body: html,
                  });
        }
        const file = path.resolve(publicRoot, `.${pathname}`);
        if (!file.startsWith(publicRoot + path.sep)) return route.abort();
        try {
            return route.fulfill({
                contentType: file.endsWith('.js')
                    ? 'text/javascript'
                    : file.endsWith('.css')
                      ? 'text/css'
                      : 'application/octet-stream',
                body: await readFile(file),
            });
        } catch {
            return route.fulfill({ status: 404, body: '' });
        }
    });
    await page.goto('http://ui-preview.test/backoffice/logistique/17');
    await expect(page.getByRole('tab', { name: 'Informations' })).toBeVisible();
    return payloads;
}

async function sansDebordement(page: Page) {
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth,
        ),
    ).toBe(true);
}

async function panneauStable(dialog: Locator) {
    await expect(dialog).toBeVisible();
    await dialog.evaluate(async (el) => {
        await Promise.allSettled(
            el.getAnimations().map((animation) => animation.finished),
        );
    });
}

for (const width of [360, 390, 413, 440]) {
    test(`mobile ${width} : jalons défilables, onglets et cartes produits`, async ({
        page,
    }, info) => {
        const errors: string[] = [];
        page.on('pageerror', (e) => errors.push(e.message));
        await page.setViewportSize({ width, height: 802 });
        await ouvrir(page);
        await expect(
            page.getByTestId('logistique-mobile-header'),
        ).toBeVisible();
        expect(
            (await page
                .getByRole('button', { name: 'Actions du transfert' })
                .boundingBox())!.height,
        ).toBeGreaterThanOrEqual(44);
        const scroller = page.getByTestId('logistique-jalons');
        await expect
            .poll(() => scroller.evaluate((el) => el.scrollLeft))
            .toBeGreaterThan(0);
        const current = (await page
            .getByTestId('stepper-step-commission')
            .boundingBox())!;
        const box = (await scroller.boundingBox())!;
        expect(current.x).toBeGreaterThanOrEqual(box.x);
        expect(current.x + current.width).toBeLessThanOrEqual(
            box.x + box.width,
        );
        await sansDebordement(page);
        await page.screenshot({ path: info.outputPath('informations.png') });
        await scroller.evaluate((el) => {
            el.scrollLeft = 0;
        });
        await expect
            .poll(() => scroller.evaluate((el) => el.scrollLeft))
            .toBe(0);
        await scroller.evaluate((el) => {
            el.scrollLeft = el.scrollWidth;
        });
        const last = (await page
            .getByTestId('stepper-step-cloture')
            .boundingBox())!;
        expect(last.x + last.width).toBeLessThanOrEqual(box.x + box.width);
        await page.getByRole('tab', { name: 'Produits', exact: true }).click();
        const rows = page.getByRole('tabpanel').locator('tbody tr');
        await expect(rows).toHaveCount(4);
        expect(
            await rows.first().evaluate((el) => getComputedStyle(el).display),
        ).toBe('grid');
        await sansDebordement(page);
        await page
            .getByRole('button', { name: /^Voir la photo/ })
            .first()
            .click();
        await expect(
            page.getByRole('button', { name: 'Fermer la photo' }),
        ).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(
            page.getByRole('button', { name: 'Fermer la photo' }),
        ).toHaveCount(0);
        await page.screenshot({ path: info.outputPath('produits.png') });
        await page
            .getByRole('tab', { name: 'Commission', exact: true })
            .click();
        await expect(page.getByRole('tabpanel')).toContainText('30 000 GNF');
        await expect(page.getByRole('tabpanel')).toContainText('80 000 GNF');
        await sansDebordement(page);
        await page.screenshot({ path: info.outputPath('commission.png') });
        expect(errors).toEqual([]);
    });
}

test('historique : panneau mobile, contenu défilant et fermeture accessible', async ({
    page,
}, info) => {
    await page.setViewportSize({ width: 413, height: 500 });
    await ouvrir(page);
    await page.getByRole('button', { name: 'Actions du transfert' }).click();
    await page.getByRole('menuitem', { name: /Historique/ }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText('Historique du transfert');
    await panneauStable(dialog);
    await expect
        .poll(async () => (await dialog.boundingBox())?.width)
        .toBe(413);
    const box = (await dialog.boundingBox())!;
    expect(box.y + box.height).toBeLessThanOrEqual(500);
    expect(box.height).toBeLessThanOrEqual(450);
    await dialog.getByText('a créé le transfert').scrollIntoViewIfNeeded();
    await page.screenshot({ path: info.outputPath('historique.png') });
    const close = dialog.locator('.p-dialog-header-actions button');
    expect((await close.boundingBox())!.height).toBeGreaterThanOrEqual(44);
    await close.click();
    await expect(dialog).toHaveCount(0);
});

test('historique : quantités, écarts et motifs du chargement, de la réception, de l’invalidation et du retour', async ({
    page,
}, info) => {
    const ligne = (
        quantite: number,
        reference: number,
        motifs: { code: string; motif: string; quantite: number }[] = [],
    ) => ({
        produit: 'Bidon 20 L',
        reference,
        quantite,
        ecart: quantite - reference,
        sens: quantite < reference ? 'manquant' : 'conforme',
        excedent: 0,
        motifs: motifs.map((m) => ({ ...m, commentaire: null })),
    });
    const activite = (
        id: number,
        action: string,
        action_label: string,
        details: Record<string, unknown>,
    ) => ({
        id,
        action,
        action_label,
        user_nom: 'Moussa SIDIBÉ',
        details,
        created_at: `17/12/2026 1${id}:00`,
    });
    await page.setViewportSize({ width: 413, height: 800 });
    await ouvrir(page, {
        activites: [
            activite(1, 'chargement_valide', 'a validé le chargement', {
                etape: 'chargement_transfert',
                quantite: 535,
                lignes: [
                    ligne(535, 540, [
                        {
                            code: 'non_prepare',
                            motif: 'Non préparé',
                            quantite: 5,
                        },
                    ]),
                ],
            }),
            activite(2, 'reception_validee', 'a validé la réception', {
                etape: 'reception_transfert',
                quantite: 525,
                commentaire: 'Réception contrôlée avec le chauffeur',
                lignes: [
                    ligne(525, 535, [
                        { code: 'casse', motif: 'Casse', quantite: 10 },
                    ]),
                ],
            }),
            activite(3, 'reception_invalidee', 'a invalidé la réception', {
                etape: 'reception_transfert',
                motif: 'Réception renvoyée en livraison',
                quantite: 525,
                lignes: [ligne(525, 535)],
            }),
            activite(4, 'retour_enregistre', 'a enregistré un retour', {
                motif: 'Refus à la réception',
                commentaire: 'Client absent',
                quantite: 30,
                lignes: [
                    {
                        produit: 'Bidon 20 L',
                        quantite: 30,
                        quantite_chargee: 535,
                    },
                ],
            }),
        ],
    });
    await page.getByRole('button', { name: 'Actions du transfert' }).click();
    await page.getByRole('menuitem', { name: /Historique/ }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText('Historique du transfert');

    const details = dialog.getByTestId('activite-detail-etape');
    await expect(details).toHaveCount(3);
    for (const d of await details.all()) {
        await d.locator('summary').click();
    }
    await expect(dialog).toContainText(
        'Bidon 20 L : 535 chargées sur 540 demandées',
    );
    await expect(dialog).toContainText('Écart −5 : Non préparé 5');
    await expect(dialog).toContainText(
        'Bidon 20 L : 525 reçues sur 535 attendues',
    );
    await expect(dialog).toContainText('Écart −10 : Casse 10');
    // Commentaire général (ECLOG-005 révisée) : sous l'étape qui le porte seulement, jamais
    // repris pour une autre entrée (le retour garde son propre commentaire).
    await expect(dialog.getByTestId('activite-commentaire-etape')).toHaveCount(
        1,
    );
    await expect(dialog.getByTestId('activite-commentaire-etape')).toHaveText(
        'Commentaire : Réception contrôlée avec le chauffeur',
    );
    await expect(dialog).toContainText(
        'Bidon 20 L : 525 reçues annulées sur 535 attendues',
    );
    await expect(dialog.getByTestId('activite-detail-retour')).toContainText(
        'Bidon 20 L : 30 retournées sur 535 chargées',
    );
    await expect(dialog.getByTestId('activite-detail-retour')).toContainText(
        'Motif : Refus à la réception',
    );
    await page.screenshot({ path: info.outputPath('historique-etapes.png') });
});

test('annulation : confirmation et POST seulement après accord explicite', async ({
    page,
}) => {
    const payloads = await ouvrir(page, {
        cancel: true,
        advance: true,
        update: true,
        transfert: {
            statut: 'brouillon',
            statut_label: 'Brouillon',
            is_brouillon: true,
            is_editable: true,
            commission_generique_genere: false,
        },
    });
    await expect(page.getByTestId('logistique-primary-action')).toHaveCount(1);
    await page.getByRole('button', { name: 'Actions du transfert' }).click();
    await expect(
        page.getByRole('menuitem', { name: 'Modifier' }),
    ).toHaveAttribute('href', '/backoffice/logistique/17/editer');
    await page.getByRole('menuitem', { name: 'Annuler le transfert' }).click();
    expect(payloads).toHaveLength(0);
    await page.getByRole('button', { name: 'Conserver le transfert' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await page.getByRole('button', { name: 'Actions du transfert' }).click();
    await page.getByRole('menuitem', { name: 'Annuler le transfert' }).click();
    await page.getByRole('button', { name: 'Confirmer l’annulation' }).click();
    await expect.poll(() => payloads.length).toBe(1);
    expect(payloads[0]).toEqual({
        url: '/backoffice/logistique/17/statut/annuler',
        body: {},
    });
});

test('chargement : cartes de saisie, bouton visible et quantités transmises', async ({
    page,
}, info) => {
    await page.setViewportSize({ width: 360, height: 500 });
    const payloads = await ouvrir(page, {
        advance: true,
        transfert: {
            statut: 'chargement',
            statut_label: 'Chargement',
            commission_generique_genere: false,
        },
    });
    await page.getByTestId('logistique-primary-action').click();
    const dialog = page.getByRole('dialog');
    const input = dialog.locator('#chargement-qte-1');
    await panneauStable(dialog);
    // Vide malgré 1 000 déjà en base : la quantité est toujours saisie (ADR 0074).
    await expect(input).toHaveValue('');
    await input.fill('850');
    await input.blur();
    expect((await input.boundingBox())!.height).toBeGreaterThanOrEqual(44);
    const submit = dialog.getByRole('button', {
        name: 'Valider et partir en livraison',
    });
    expect(
        (await submit.boundingBox())!.y + (await submit.boundingBox())!.height,
    ).toBeLessThanOrEqual(500);
    expect(
        await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth),
    ).toBe(true);
    await page.screenshot({ path: info.outputPath('chargement.png') });
    const quantites = dialog.getByRole('spinbutton');
    for (let i = 1; i < (await quantites.count()); i++) {
        await quantites.nth(i).fill('1000');
        await quantites.nth(i).blur();
    }
    // Écart sans motif : bouton désactivé, la raison est dans son infobulle.
    await expect(submit).toBeDisabled();
    await expect(submit).toHaveAttribute(
        'title',
        /indiquez le motif de l'écart \(-150\)/,
    );
    expect(payloads).toHaveLength(0);
    // Le type est calculé (ADR 0081) : seul le motif se choisit, dans la liste de l'étape.
    await expect(dialog).toContainText('Manquant');
    await dialog
        .getByRole('combobox', { name: /^Motif/ })
        .first()
        .click();
    await page.getByRole('option', { name: 'Non préparé' }).click();
    await submit.click();
    await expect.poll(() => payloads.length).toBe(1);
    expect((payloads[0].body.lignes as Record<string, unknown>[])[0]).toEqual({
        id: 1,
        quantite_chargee: 850,
        ecarts: [{ motif: 'non_prepare', quantite: 150 }],
    });
    // Commentaire général vide : jamais envoyé.
    expect(payloads[0].body).not.toHaveProperty('commentaire');
});

test('réception : saisie mobile, motif et valeurs métier conservés', async ({
    page,
}, info) => {
    await page.setViewportSize({ width: 390, height: 500 });
    const payloads = await ouvrir(page, {
        receive: true,
        transfert: {
            statut: 'transit',
            statut_label: 'En livraison',
            commission_generique_genere: false,
        },
    });
    await page.getByTestId('logistique-primary-action').click();
    const dialog = page.getByRole('dialog');
    await panneauStable(dialog);
    const quantites = dialog.getByRole('spinbutton');
    // Vide malgré 900 déjà en base (réception invalidée, brouillon).
    await expect(quantites.first()).toHaveValue('');
    for (let i = 1; i < (await quantites.count()); i++) {
        await quantites.nth(i).fill('1000');
        await quantites.nth(i).blur();
    }
    await dialog.locator('#reception-qte-1').fill('950');
    await dialog.locator('#reception-qte-1').blur();
    await dialog
        .getByRole('combobox', { name: /^Motif/ })
        .first()
        .click();
    await page.getByRole('option', { name: 'Casse' }).click();
    // Un seul motif par ligne et aucun commentaire par ligne (D8 et ECLOG-005 révisées) : la
    // précision passe par le commentaire général, en bas de la fenêtre.
    await expect(
        dialog.getByRole('button', { name: /Ajouter un motif/ }),
    ).toHaveCount(0);
    await expect(
        dialog.getByRole('textbox', { name: /^Commentaire : / }),
    ).toHaveCount(0);
    const commentaire = dialog.getByLabel('Commentaire général (facultatif)');
    await commentaire.scrollIntoViewIfNeeded();
    await commentaire.fill('Dix cartons non réceptionnés');
    await expect(
        dialog.getByRole('button', {
            name: 'Valider la réception',
            exact: true,
        }),
    ).toBeInViewport();
    expect(
        await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth),
    ).toBe(true);
    await page.screenshot({ path: info.outputPath('reception.png') });
    await dialog
        .getByRole('button', { name: 'Valider la réception', exact: true })
        .click();
    await expect.poll(() => payloads.length).toBe(1);
    expect((payloads[0].body.lignes as Record<string, unknown>[])[0]).toEqual({
        id: 1,
        quantite_recue: 950,
        ecarts: [{ motif: 'casse', quantite: 50 }],
    });
    expect(payloads[0].body.commentaire).toBe('Dix cartons non réceptionnés');
});

test('approbation : action unique, données reçues et décision serveur', async ({
    page,
}, info) => {
    await page.setViewportSize({ width: 413, height: 500 });
    const payloads = await ouvrir(page, {
        admin: true,
        transfert: {
            validation_reception: null,
            commission_generique_genere: false,
        },
    });
    await page.getByTestId('logistique-primary-action').click();
    const dialog = page.getByRole('dialog');
    await panneauStable(dialog);
    await expect(dialog).toContainText('900');
    await expect(dialog).toContainText('Manquant');
    await page.screenshot({ path: info.outputPath('approbation.png') });
    await dialog.getByRole('button', { name: 'Oui, approuver' }).click();
    await expect.poll(() => payloads.length).toBe(1);
    expect(payloads[0]).toEqual({
        url: '/backoffice/logistique/17/validation-reception',
        body: { decision: 'accord' },
    });
});

test('lecture seule et onglets au clavier : aucune action métier ajoutée', async ({
    page,
}) => {
    await ouvrir(page, {
        transfert: {
            statut: 'transit',
            statut_label: 'En livraison',
            commission_generique_genere: false,
        },
    });
    await expect(page.getByTestId('logistique-primary-action')).toHaveCount(0);
    await expect(
        page.getByRole('tab', { name: 'Commission', exact: true }),
    ).toBeDisabled();
    const tab = page.getByRole('tab', { name: 'Informations' });
    await tab.focus();
    await tab.press('ArrowRight');
    await expect(
        page.getByRole('tab', { name: 'Produits', exact: true }),
    ).toBeFocused();
    await page.getByRole('button', { name: 'Actions du transfert' }).click();
    await expect(
        page.getByRole('menuitem', { name: /Annuler|Modifier/ }),
    ).toHaveCount(0);
});

for (const width of [768, 1440]) {
    test(`tablette / bureau ${width} : jalons complets et tableau conservés`, async ({
        page,
    }, info) => {
        await page.setViewportSize({ width, height: 900 });
        await ouvrir(page);
        await expect(page.getByTestId('logistique-mobile-header')).toBeHidden();
        const steps = page.getByTestId('logistique-jalons');
        expect(
            await steps.evaluate((el) => el.scrollWidth <= el.clientWidth),
        ).toBe(true);
        await page
            .getByRole('tab', { name: 'Lignes produits', exact: true })
            .click();
        expect(
            await page
                .getByRole('tabpanel')
                .locator('tbody tr')
                .first()
                .evaluate((el) => getComputedStyle(el).display),
        ).toBe('table-row');
        await sansDebordement(page);
        await page.screenshot({ path: info.outputPath('bureau.png') });
    });
}

test('mobile sombre, clôture et retour de tablette : jalons et statut conservés', async ({
    page,
}, info) => {
    await ouvrir(page, {
        dark: true,
        transfert: {
            statut: 'cloture',
            statut_label: 'Clôturé',
            is_cloture: true,
            is_terminal: true,
            commission_statut: 'paye',
            commission_statut_label: 'Payé',
        },
    });
    await expect(page.locator('html')).toHaveClass(/dark/);
    await page.setViewportSize({ width: 768, height: 900 });
    await page.setViewportSize({ width: 390, height: 844 });
    const steps = page.getByTestId('logistique-jalons');
    await expect
        .poll(() => steps.evaluate((el) => el.scrollLeft))
        .toBeGreaterThan(0);
    await expect(page.getByTestId('logistique-primary-action')).toHaveCount(0);
    await sansDebordement(page);
    await page.screenshot({ path: info.outputPath('sombre.png') });
});
