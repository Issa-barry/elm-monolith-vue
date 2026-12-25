import { expect, test, type Browser, type Page } from '@playwright/test';
import {
    fillLoginIdentifier,
    login,
    selectOptionFromCombobox,
} from './helpers';

/**
 * Plafonds de validation des sorties de stock (ADR 0079, SOR-006, standards A14), depuis les
 * écrans. Données : SortiesStockE2eSeeder (base E2E seulement) — rôle « Responsable sorties E2E »
 * (consulter, demander, valider), compte rattaché à Matoto, « Pneu E2E sorties » valorisé à
 * 100 000 GNF. L'administrateur règle la règle du rôle dans Paramètres › Sorties de stock ; le
 * responsable, dans un second navigateur, demande puis tente de valider.
 */

const ROLE = 'Responsable sorties E2E';
const TELEPHONE = '+224600000301';
const MOT_DE_PASSE = 'Staff@2025';
const PRODUIT = /Pneu E2E sorties/;

test.setTimeout(300_000);

type Reglage =
    | { valide: false }
    | { valide: true; plafond: string }
    | { valide: true; sansLimite: true };

async function reglerResponsable(page: Page, reglage: Reglage): Promise<void> {
    await page.goto('/settings/sorties-stock');
    const ligne = page
        .locator('[data-testid^="regle-"]')
        .filter({ hasText: ROLE });
    await expect(ligne).toBeVisible({ timeout: 15_000 });
    await ligne
        .getByLabel(`${ROLE} valide les sorties`)
        .setChecked(reglage.valide);

    if (reglage.valide) {
        await ligne
            .getByLabel(`Agences couvertes — ${ROLE}`)
            .selectOption('son_agence');
        const sansLimite = 'sansLimite' in reglage;
        await ligne.getByLabel('Sans limite').setChecked(sansLimite);
        if (!sansLimite) {
            const plafond = ligne.getByTestId('plafond-regle');
            await plafond.fill(reglage.plafond);
            await plafond.blur();
        }
    }

    const enregistrer = page.getByTestId('enregistrer-regles');
    await expect(enregistrer).toBeEnabled();
    await Promise.all([
        page.waitForResponse(
            (r) =>
                r.url().includes('/settings/sorties-stock/validation') &&
                r.request().method() === 'PUT',
        ),
        enregistrer.click(),
    ]);
    await expect(page.getByTestId('regles-a-completer')).toHaveCount(0);
}

async function connecterResponsable(
    browser: Browser,
    baseURL: string,
): Promise<Page> {
    const context = await browser.newContext({
        baseURL,
        storageState: { cookies: [], origins: [] },
    });
    const page = await context.newPage();
    await page.goto('/login');
    await page.waitForSelector('input[name="password"]', { timeout: 20_000 });
    await fillLoginIdentifier(page, { phone: TELEPHONE });
    await page.locator('input[name="password"]').fill(MOT_DE_PASSE);
    await page
        .getByRole('button', { name: /se connecter/i })
        .first()
        .click();
    await expect(page).not.toHaveURL(/\/login(?:\?.*)?$/, { timeout: 15_000 });

    return page;
}

/** Demande de sortie Matoto → premier véhicule, `quantite` pneus ; ouvre la fiche créée. */
async function demander(page: Page, quantite: number): Promise<void> {
    await page.goto('/backoffice/stock/sorties/create');
    await selectOptionFromCombobox(
        page,
        page.locator('#sortie-site'),
        'Matoto',
    );
    await selectOptionFromCombobox(page, page.locator('#sortie-vehicule'));
    await selectOptionFromCombobox(
        page,
        page.locator('#sortie-motif'),
        /Remplacement/,
    );
    await selectOptionFromCombobox(
        page,
        page.locator('#ligne-variante-0'),
        PRODUIT,
    );
    await expect(page.getByTestId('disponible-ligne')).toBeVisible();
    const qte = page.locator('#ligne-qte-0');
    await qte.fill(String(quantite));
    await qte.press('Tab');

    await page.getByTestId('sortie-enregistrer').click();
    await expect(page).toHaveURL(/\/stock\/sorties\/[0-9a-z]+$/i, {
        timeout: 15_000,
    });
    await expect(page.getByRole('heading', { level: 1 })).toContainText(
        'Demandée',
    );
}

async function valider(page: Page): Promise<void> {
    await page.getByTestId('action-valider').click();
    const fenetre = page
        .locator('[role="dialog"]')
        .filter({ hasText: 'Valider la sortie' });
    await fenetre.getByRole('button', { name: 'Valider', exact: true }).click();
    await expect(fenetre).toBeHidden({ timeout: 10_000 });
    await expect(page.getByRole('heading', { level: 1 })).toContainText(
        'Validée',
    );
}

test('plafond de validation des sorties : sans règle, plafond inclus, dépassement, sans limite', async ({
    page,
    browser,
    baseURL,
}) => {
    await login(page);

    // 1. Aucune règle pour le rôle : la permission seule ne suffit pas.
    await reglerResponsable(page, { valide: false });
    const responsable = await connecterResponsable(browser, baseURL!);
    await demander(responsable, 1);
    await expect(responsable.getByTestId('motif-non-validable')).toHaveText(
        "Aucun plafond de validation n'est configuré pour votre rôle.",
    );
    await expect(responsable.getByTestId('action-valider')).toHaveCount(0);

    // 2. Rôle coché sans plafond : « Enregistrer » reste grisé et dit ce qui manque (A14).
    await page.goto('/settings/sorties-stock');
    const ligne = page
        .locator('[data-testid^="regle-"]')
        .filter({ hasText: ROLE });
    await ligne.getByLabel(`${ROLE} valide les sorties`).check();
    await expect(page.getByTestId('enregistrer-regles')).toBeDisabled();
    await expect(page.getByTestId('regles-a-completer')).toContainText(
        `plafond de « ${ROLE} »`,
    );

    // 3. Plafond de 150 000 GNF : la demande d'un pneu (100 000) se valide.
    await reglerResponsable(page, { valide: true, plafond: '150000' });
    await responsable.reload();
    await expect(responsable.getByTestId('motif-non-validable')).toHaveCount(0);
    await valider(responsable);

    // 4. Deux pneus (200 000) : au-delà du plafond, pas de bouton Valider et la raison est affichée.
    await demander(responsable, 2);
    await expect(responsable.getByTestId('motif-non-validable')).toHaveText(
        'Montant supérieur à votre plafond de validation (150 000 GNF).',
    );
    await expect(responsable.getByTestId('action-valider')).toHaveCount(0);

    // 5. « Sans limite » : la même demande se valide.
    await reglerResponsable(page, { valide: true, sansLimite: true });
    await responsable.reload();
    await valider(responsable);

    // Ménage : le rôle repart sans règle pour le prochain passage.
    await reglerResponsable(page, { valide: false });
    await responsable.context().close();
});
