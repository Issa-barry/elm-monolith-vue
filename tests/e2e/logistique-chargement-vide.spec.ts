import { expect, test, type Locator, type Page } from '@playwright/test';
import {
    ensureModuleEnabled,
    login,
    selectOptionFromCombobox,
} from './helpers';

/**
 * Un transfert ne part jamais vide (ADR 0081, ECLOG-015) : tout à zéro bloque le départ avec sa
 * raison, une seule ligne chargée suffit, et rien n'est jamais annulé automatiquement.
 */
test.setTimeout(240_000);

const MESSAGE =
    "Aucune marchandise n'a été chargée. Vous ne pouvez pas valider le départ de ce transfert. Si aucun produit ne doit être transféré, veuillez annuler le transfert.";

test.beforeEach(async ({ page }) => {
    await login(page);
    await ensureModuleEnabled(page, 'module.logistique');
});

/** Transfert de deux produits (1 demandé chacun), chargement démarré. */
async function demarrerChargement(page: Page): Promise<void> {
    await page.goto('/backoffice/logistique/creer');
    const form = page.locator('#logistique-form');
    await expect(form).toBeVisible({ timeout: 20_000 });

    const source = form.getByTestId('site-source-field').getByRole('combobox');
    if ((await source.count()) > 0) {
        await selectOptionFromCombobox(
            page,
            source,
            /cba|lansanaya|lambagny|dabompa/i,
        );
    }
    await selectOptionFromCombobox(
        page,
        form.getByTestId('site-destination-field').getByRole('combobox'),
    );
    await selectOptionFromCombobox(
        page,
        form.getByTestId('vehicule-field').getByRole('combobox'),
    );

    await form.getByRole('button', { name: 'Ajouter une ligne' }).click();
    const lignes = form.locator('table tbody tr');
    await expect(lignes).toHaveCount(2);
    for (const [i, produit] of [/500ml/, /350ml/].entries()) {
        const ligne = lignes.nth(i);
        await selectOptionFromCombobox(
            page,
            ligne.getByRole('combobox'),
            produit,
        );
        await ligne.getByRole('spinbutton').fill('1');
        await ligne.getByRole('spinbutton').blur();
    }

    const creer = form.getByRole('button', { name: 'Créer le transfert' });
    await expect(creer).toBeEnabled({ timeout: 15_000 });
    await creer.click();
    await expect(page).toHaveURL(/\/logistique\/[a-z0-9]{26}$/, {
        timeout: 30_000,
    });

    await page.getByRole('button', { name: /démarrer le chargement/i }).click();
    await expect(boutonChargement(page)).toBeVisible({ timeout: 20_000 });
}

const boutonChargement = (page: Page) =>
    page.getByRole('button', { name: 'Valider le chargement' });

const boutonDepart = (dialog: Locator) =>
    dialog.getByRole('button', { name: 'Valider et partir en livraison' });

async function ouvrirChargement(page: Page): Promise<Locator> {
    await boutonChargement(page).click();
    const dialog = page.getByRole('dialog', { name: 'Valider le chargement' });
    await expect(dialog.getByRole('spinbutton')).toHaveCount(2);

    return dialog;
}

async function charger(
    dialog: Locator,
    ligne: number,
    quantite: string,
): Promise<void> {
    const champ = dialog.getByRole('spinbutton').nth(ligne);
    await champ.fill(quantite);
    await champ.blur();
    await expect(champ).toHaveValue(quantite);
}

test('tout à zéro : départ bloqué avec la raison, transfert toujours en chargement puis annulable', async ({
    page,
}) => {
    await demarrerChargement(page);
    const dialog = await ouvrirChargement(page);

    await charger(dialog, 0, '0');
    await expect(dialog.getByTestId('tout-a-zero')).toHaveCount(0);
    await charger(dialog, 1, '0');

    // Même avec un motif sur chaque ligne, le départ reste bloqué.
    for (const motif of await dialog
        .getByRole('combobox', { name: /^Motif/ })
        .all()) {
        await selectOptionFromCombobox(page, motif, 'Casse');
    }
    await expect(dialog.getByTestId('tout-a-zero')).toHaveText(MESSAGE);
    await expect(boutonDepart(dialog)).toBeDisabled();
    await expect(boutonDepart(dialog)).toHaveAttribute('title', MESSAGE);

    // Rien n'a été validé ni annulé : l'annulation reste un geste explicite.
    await dialog.getByRole('button', { name: 'Annuler' }).click();
    await expect(dialog).toBeHidden();
    await page.reload();
    await expect(boutonChargement(page)).toBeVisible({ timeout: 20_000 });

    await page.getByRole('button', { name: 'Annuler', exact: true }).click();
    await page.getByRole('button', { name: 'Confirmer l’annulation' }).click();
    await expect(boutonChargement(page)).toBeHidden({ timeout: 20_000 });
    await expect(page.locator('body')).toContainText('Annulé');
});

test('une seule ligne chargée : le transfert part, l’autre ligne reste à zéro avec son motif', async ({
    page,
}) => {
    await demarrerChargement(page);
    const dialog = await ouvrirChargement(page);

    await charger(dialog, 0, '0');
    await charger(dialog, 1, '0');
    await expect(boutonDepart(dialog)).toBeDisabled();

    await charger(dialog, 1, '1');
    await expect(dialog.getByTestId('tout-a-zero')).toHaveCount(0);
    await selectOptionFromCombobox(
        page,
        dialog.getByRole('combobox', { name: /^Motif/ }).first(),
        'Non préparé',
    );
    await expect(boutonDepart(dialog)).toBeEnabled();
    await boutonDepart(dialog).click();

    await expect(dialog).toBeHidden({ timeout: 20_000 });
    await expect(boutonChargement(page)).toBeHidden();
    await expect(
        page.getByRole('button', { name: 'Valider la réception' }).first(),
    ).toBeVisible({ timeout: 20_000 });
});
