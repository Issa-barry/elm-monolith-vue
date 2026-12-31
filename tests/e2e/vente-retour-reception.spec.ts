import { expect, test, type Page } from '@playwright/test';
import {
    creerCommande,
    demarrerEtValiderChargement,
} from './commissions/vente-workflow';
import { loginAsElmV2Demo } from './helpers';

/**
 * Retour de livraison déclaré puis réceptionné à l'agence (ADR 0082) : la déclaration recalcule la
 * facture sans entrée de stock et bloque le véhicule ; la réception répartit la quantité déclarée
 * et libère le véhicule.
 *
 * Tricycle de démo (ElmV2DemoCommissionSmokeFixturesSeeder) : aucun autre scénario ne l'utilise,
 * le blocage pendant la déclaration ne gêne donc pas les scénarios de commissions (V2-DEMO-01)
 * qui tournent en parallèle. Un seul compte de démo : la dérogation de l'organisation l'autorise à
 * réceptionner son propre retour, puis elle est retirée.
 */

test.setTimeout(240_000);

const VEHICULE_MATCH = /V2-DEMO-TRI-01/i;

async function reglerDerogation(page: Page, active: boolean): Promise<void> {
    await page.goto('/settings/ventes');
    const caseDerogation = page.locator('#retour-reception-par-declarant');
    await expect(caseDerogation).toBeEnabled({ timeout: 20_000 });
    if ((await caseDerogation.isChecked()) !== active) {
        await caseDerogation.setChecked(active);
        await page
            .getByRole('button', { name: /enregistrer/i })
            .last()
            .click();
        await expect(page.locator('body')).toContainText(
            /paramétrage ventes mis à jour/i,
            { timeout: 15_000 },
        );
    }
}

test.beforeEach(async ({ page }) => {
    await loginAsElmV2Demo(page);
});

test('déclarer un retour, voir le véhicule bloqué, puis réceptionner le retour', async ({
    page,
}) => {
    await reglerDerogation(page, true);

    try {
        const commandeId = await creerCommande(page, VEHICULE_MATCH);
        await demarrerEtValiderChargement(page);

        // ── Déclaration ──────────────────────────────────────────────────────
        await page
            .getByRole('button', { name: /^retour$/i })
            .first()
            .click();
        const declaration = page
            .locator('[role="dialog"]')
            .filter({ hasText: /déclarer un retour de livraison/i });
        await expect(declaration).toBeVisible({ timeout: 10_000 });
        await expect(
            declaration.getByRole('button', { name: /déclarer le retour/i }),
        ).toBeDisabled();

        const quantite = declaration
            .locator('tbody tr')
            .first()
            .getByRole('spinbutton');
        // La commande de démo ne compte qu'une unité : le retour est donc total.
        await quantite.fill('1');
        await quantite.blur();
        await declaration.locator('#retour-motif').click();
        await page
            .locator('[role="option"]:visible', {
                hasText: /quantité non acceptée/i,
            })
            .first()
            .click();
        await declaration
            .getByRole('button', { name: /déclarer le retour/i })
            .click();
        await expect(declaration).toBeHidden({ timeout: 30_000 });

        // Les retours de livraison sont dans l'onglet « Produits » de la fiche.
        await page.getByRole('tab', { name: /^produits$/i }).click();
        const bloc = page.getByTestId(/^retour-reception-/).first();
        await expect(page.locator('body')).toContainText(
            /en attente de réception/i,
        );
        await expect(bloc).toContainText(/pas encore entrée en stock/i);

        // ── Véhicule bloqué pour une nouvelle vente ──────────────────────────
        await page.goto('/backoffice/ventes/create');
        const vehicule = page.locator('#vente-form .p-autocomplete').first();
        await expect(vehicule).toBeVisible({ timeout: 15_000 });
        await vehicule.locator('button').first().click();
        await page
            .locator('[role="option"]:visible', { hasText: VEHICULE_MATCH })
            .first()
            .click();
        await expect(page.locator('body')).toContainText(
            /ce véhicule a un retour de la vente .* qui n'a pas encore été réceptionné/i,
            { timeout: 15_000 },
        );

        // ── Réception ────────────────────────────────────────────────────────
        await page.goto(`/backoffice/ventes/${commandeId}`);
        await page.getByRole('tab', { name: /^produits$/i }).click();
        await page
            .getByTestId(/^receptionner-retour-/)
            .first()
            .click();
        const reception = page
            .locator('[role="dialog"]')
            .filter({ hasText: /réceptionner le retour/i });
        await expect(reception).toBeVisible({ timeout: 10_000 });
        const valider = reception.getByTestId('reception-retour-valider');
        await expect(valider).toBeDisabled();
        await expect(reception.getByTestId('reception-reste-0')).toHaveText(
            'reste à répartir : 1',
        );

        await reception.locator('#reception-0-quantite_recue_saine').fill('1');
        await expect(reception.getByTestId('reception-reste-0')).toHaveText(
            'reste à répartir : 0',
        );
        await expect(
            reception.getByTestId('reception-entree-stock'),
        ).toContainText('1');
        await expect(valider).toBeEnabled();
        await valider.click();
        await expect(reception).toBeHidden({ timeout: 30_000 });

        await page.getByRole('tab', { name: /^produits$/i }).click();
        await expect(bloc).toContainText(/réceptionné par/i, {
            timeout: 15_000,
        });
        await expect(page.locator('body')).toContainText(/reçu : 1 saine/i);
    } finally {
        await reglerDerogation(page, false);
    }
});
