import { expect, test, type Page } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import path from 'node:path';

// Vrai bundle, données fictives : aucun accès à la base, aucune opération créée. Vérifie qu'un
// véhicule bloqué par un surplus (ADR 0081, ECLOG-014) reste sélectionnable et explique le refus.
const MESSAGE =
    "Chargement impossible : ce véhicule possède un surplus provenant du transfert TRF-201226-001 qui n'a pas encore été régularisé. Veuillez régulariser cet écart avant de procéder à un nouveau chargement.";

const vehicule = (id: number, blocage_surplus: string | null) => ({
    id,
    nom_vehicule: `Camion ${id}`,
    immatriculation: `RC-000${id}`,
    type_vehicule_nom: null,
    capacites: [],
    capacites_manquantes: [],
    livreur_nom: null,
    livreur_telephone: null,
    equipe_livraison_id: null,
    equipe_nom: null,
    equipe_membres: [],
    blocage_surplus,
});
const VEHICULES = [vehicule(1, MESSAGE), vehicule(2, null)];

async function ouvrir(
    page: Page,
    component: string,
    url: string,
    props: Record<string, unknown>,
) {
    const manifest = JSON.parse(
        await readFile('public/build/manifest.json', 'utf8'),
    );
    const entry = manifest['resources/js/app.ts'];
    const data = JSON.stringify({
        component,
        url,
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
                permissions: {
                    'ventes.read': true,
                    'ventes.update': true,
                    'pdv.read': true,
                    'pdv.create': true,
                },
            },
            theme: {
                active: { preset: 'aura', primary: 'blue', surface: 'slate' },
                allowed: {},
                locked: {},
            },
            ...props,
        },
    })
        .replaceAll('&', '&amp;')
        .replaceAll('"', '&quot;')
        .replaceAll('<', '&lt;');
    const html = `<!doctype html><html lang="fr"><head><meta name="viewport" content="width=device-width,initial-scale=1">${entry.css.map((file: string) => `<link rel="stylesheet" href="/build/${file}">`).join('')}</head><body><div id="app" data-page="${data}"></div><script type="module" src="/build/${entry.file}"></script></body></html>`;
    const publicRoot = path.resolve('public');
    await page.route('**/*', async (route) => {
        const pathname = new URL(route.request().url()).pathname;
        if (route.request().method() !== 'GET') return route.abort();
        if (pathname === url)
            return route.fulfill({
                contentType: 'text/html; charset=utf-8',
                body: html,
            });
        const file = path.resolve(publicRoot, `.${pathname}`);
        if (!file.startsWith(publicRoot + path.sep)) return route.abort();
        try {
            await route.fulfill({
                contentType: file.endsWith('.js')
                    ? 'text/javascript'
                    : file.endsWith('.css')
                      ? 'text/css'
                      : 'application/octet-stream',
                body: await readFile(file),
            });
        } catch {
            await route.fulfill({ status: 404, body: '' });
        }
    });
    await page.goto(`http://ui-preview.test${url}`);
}

/** Erreurs de page et envois au serveur, relevés pendant tout le test. */
function surveiller(page: Page) {
    const releve = { erreurs: [] as string[], envois: [] as string[] };
    page.on('pageerror', (error) => releve.erreurs.push(error.message));
    page.on('request', (request) => {
        if (request.method() !== 'GET') releve.envois.push(request.url());
    });
    return releve;
}

test("modification d'une vente : véhicule bloqué, enregistrement impossible", async ({
    page,
}) => {
    const releve = surveiller(page);
    await page.setViewportSize({ width: 1280, height: 900 });
    await ouvrir(page, 'Ventes/Edit', '/backoffice/ventes/9/editer', {
        commande: {
            id: 9,
            reference: 'VTE-211226-001',
            vehicule_id: 2,
            client_id: null,
            client_vehicule_id: null,
            lignes: [{ produit_id: 1, qte: 5, prix_vente: 20000 }],
        },
        produits: [
            {
                id: 1,
                nom: 'Pack Bouteille',
                categorie_id: 1,
                prix_vente: 20000,
                prix_usine: 18000,
                is_fabricable: false,
                prix_externe: null,
                prix_revendeur: null,
                prix_distributeur: null,
            },
        ],
        vehicules: VEHICULES,
        vehicules_grossiste: [],
        clients: [],
        user_site: { id: 1, nom: 'Matoto', label: 'Agence de Matoto' },
        can_modifier_qte: true,
        autoriser_saisie_dessous_qte_max: true,
    });
    const champ = page.locator('#vente-edit-vehicule');
    const alerte = page.getByTestId('blocage-surplus-vehicule');
    const enregistrer = page.locator('button[type="submit"]');
    await expect(enregistrer).toBeEnabled();

    await champ.fill('Camion 1');
    await page.getByRole('option').filter({ hasText: 'Camion 1' }).click();
    await expect(alerte).toContainText(MESSAGE);
    await expect(enregistrer).toBeDisabled();

    await champ.clear();
    await champ.pressSequentially('Camion 2', { delay: 60 });
    await page.getByRole('option').filter({ hasText: 'Camion 2' }).click();
    await expect(alerte).toHaveCount(0);
    await expect(enregistrer).toBeEnabled();
    expect(releve).toEqual({ erreurs: [], envois: [] });
});

test('vente au comptoir : véhicule bloqué, message affiché et aucune vente envoyée', async ({
    page,
}, testInfo) => {
    const releve = surveiller(page);
    await page.setViewportSize({ width: 1440, height: 900 });
    await ouvrir(page, 'PDV/Index', '/backoffice/pdv', {
        produits: [
            {
                id: 1,
                code: 'P1',
                name: 'Pack Bouteille',
                subtitle: '',
                category: 'Packs',
                stock: 100,
                unitPrice: 20000,
            },
        ],
        vehicules: VEHICULES,
        clients: [],
    });
    await page
        .locator('article')
        .filter({ hasText: 'Pack Bouteille' })
        .getByRole('button')
        .last()
        .click();
    await page.getByRole('button', { name: 'Livreur', exact: true }).click();
    const champ = page.getByPlaceholder('Choisir un vehicule...');
    const alerte = page.getByTestId('blocage-surplus-vehicule');

    await champ.fill('Camion 1');
    await page.getByRole('option').filter({ hasText: 'Camion 1' }).click();
    await expect(alerte).toContainText(MESSAGE);
    await page.screenshot({ path: testInfo.outputPath('comptoir.png') });

    const encaisser = page.getByRole('button', {
        name: 'Encaisser',
        exact: true,
    });
    await expect(encaisser).toBeEnabled();
    await encaisser.click();
    await expect(
        page.getByText('Véhicule bloqué', { exact: true }),
    ).toBeVisible();
    expect(releve).toEqual({ erreurs: [], envois: [] });

    await champ.fill('Camion 2');
    await page.getByRole('option').filter({ hasText: 'Camion 2' }).click();
    await expect(alerte).toHaveCount(0);
});

test('vente au comptoir : véhicule bloqué entre-temps, le refus du serveur est affiché', async ({
    page,
}) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    const props = {
        produits: [
            {
                id: 1,
                code: 'P1',
                name: 'Pack Bouteille',
                subtitle: '',
                category: 'Packs',
                stock: 100,
                unitPrice: 20000,
            },
        ],
        vehicules: VEHICULES,
        clients: [],
    };
    await ouvrir(page, 'PDV/Index', '/backoffice/pdv', props);
    await page.route('**/backoffice/pdv/checkout', (route) =>
        route.fulfill({
            contentType: 'application/json',
            headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' },
            body: JSON.stringify({
                component: 'PDV/Index',
                url: '/backoffice/pdv',
                version: null,
                props: { ...props, errors: { vehicule_id: MESSAGE } },
            }),
        }),
    );
    await page
        .locator('article')
        .filter({ hasText: 'Pack Bouteille' })
        .getByRole('button')
        .last()
        .click();
    await page.getByRole('button', { name: 'Livreur', exact: true }).click();
    await page.getByPlaceholder('Choisir un vehicule...').fill('Camion 2');
    await page.getByRole('option').filter({ hasText: 'Camion 2' }).click();
    await page.getByRole('button', { name: 'Encaisser', exact: true }).click();

    await expect(page.locator('.p-toast')).toContainText(MESSAGE);
});
