import { expect, test } from '@playwright/test';
import { login, selectOptionFromCombobox } from './helpers';

test.setTimeout(150_000);

test.beforeEach(async ({ page }) => {
    await login(page);
});

/**
 * Transfert de stock entre sites (ADR 0079, lot 5) : demande → validation (réservation) →
 * expédition (transit) → réception, depuis les écrans. Le matériel « Rouleau » (ProduitsSeeder)
 * a du stock sur chaque site actif ; l'administrateur agit sur toutes les agences, donc sur le
 * site de départ comme sur le site destinataire.
 */
test('transfert de stock : demande, validation, expédition et réception', async ({
    page,
}) => {
    await page.goto('/backoffice/stock/transferts');
    await expect(
        page.getByRole('heading', { name: 'Transferts de stock' }),
    ).toBeVisible();

    await page.goto('/backoffice/stock/transferts/create');
    await selectOptionFromCombobox(page, page.locator('#transfert-source'));
    await selectOptionFromCombobox(
        page,
        page.locator('#transfert-destination'),
    );
    await selectOptionFromCombobox(
        page,
        page.locator('#ligne-variante-0'),
        /Rouleau/,
    );
    await expect(page.getByTestId('disponible-ligne')).toBeVisible();
    await page.locator('#ligne-qte-0').fill('1');
    await page.getByRole('button', { name: 'Enregistrer la demande' }).click();

    await expect(page).toHaveURL(/\/stock\/transferts\/[0-9A-Z]+$/i, {
        timeout: 15_000,
    });
    await expect(page.getByRole('heading', { level: 1 })).toContainText(
        'TS-',
    );

    // Validation : réservation au site de départ.
    await page.getByTestId('action-valider').click();
    const validation = page
        .locator('[role="dialog"]')
        .filter({ hasText: 'Valider le transfert' });
    await validation.getByRole('button', { name: 'Valider' }).click();
    await expect(validation).toBeHidden({ timeout: 10_000 });
    await expect(page.getByTestId('action-expedier')).toBeVisible();

    // Expédition : quantités préremplies avec la quantité validée.
    await page.getByTestId('action-expedier').click();
    await page.getByTestId('confirmer-expedition').click();
    await expect(page.getByTestId('action-receptionner')).toBeVisible({
        timeout: 10_000,
    });
    await expect(page.getByRole('heading', { level: 1 })).toContainText(
        'En transit',
    );

    // Réception complète : le transfert est clos.
    await page.getByTestId('action-receptionner').click();
    await page.getByTestId('confirmer-reception').click();
    await expect(page.getByRole('heading', { level: 1 })).toContainText(
        'Reçu',
        { timeout: 10_000 },
    );
    await expect(page.getByTestId('journal-transfert')).toContainText('Reçu');
});
