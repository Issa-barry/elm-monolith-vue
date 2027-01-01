import { expect, test } from '@playwright/test';
import { login } from './helpers';

test.setTimeout(150_000);

test.beforeEach(async ({ page }) => {
    await login(page);
});

/**
 * Transferts de stock entre sites (ADR 0079, lot 5), dont la création est fermée (ADR 0084, lot 0).
 * Les demandes créées avant la fermeture viennent de TransfertsStockE2eSeeder ; l'administrateur
 * agit sur toutes les agences, donc sur le site de départ comme sur le site destinataire.
 */
test('transfert de stock : création fermée, même au super administrateur', async ({
    page,
}) => {
    await page.goto('/backoffice/stock/transferts');
    await expect(
        page.getByRole('heading', { name: 'Transferts de stock' }),
    ).toBeVisible();
    await expect(
        page.getByRole('link', { name: 'Nouveau transfert' }),
    ).toHaveCount(0);

    const reponse = await page.goto('/backoffice/stock/transferts/create');
    expect(reponse?.status()).toBe(403);
});

test('transfert de stock existant : validation, expédition et réception', async ({
    page,
}) => {
    await page.goto('/backoffice/stock/transferts?statut=demande');
    await page.getByRole('link', { name: /^TS-/ }).first().click();

    await expect(page).toHaveURL(/\/stock\/transferts\/[0-9A-Z]+$/i, {
        timeout: 15_000,
    });
    await expect(page.getByRole('heading', { level: 1 })).toContainText('TS-');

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
