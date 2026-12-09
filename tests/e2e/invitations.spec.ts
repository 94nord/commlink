import { expect, test } from '@playwright/test';
import { setModule } from './fixtures';

/**
 * Slice 1 of docs/invitations-plan.md: the Invitations menu item exists only
 * for a firm switched on for the module.
 *
 * The module is off by default, and the whole suite shares one database, so
 * every test here switches it back off before it finishes.
 */
test.describe('the invitations module', () => {
    test.afterEach(async ({ request }) => {
        await setModule(request, 'invitations', false);
    });

    test('is hidden from a firm that is not switched on', async ({ page }) => {
        await page.goto('/inbox');

        await expect(page.getByRole('link', { name: 'Inbox' })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Invitations' })).toBeHidden();

        // A typed-in URL lands back in the inbox rather than on a dead page.
        await page.goto('/invitations');
        await page.waitForURL(/\/inbox/);
    });

    test('shows the menu item and an empty list once switched on', async ({ page, request }) => {
        await setModule(request, 'invitations', true);

        await page.goto('/inbox');
        await page.getByRole('link', { name: 'Invitations' }).click();
        await page.waitForURL(/\/invitations$/);

        await expect(page.getByRole('heading', { name: 'Invitations' })).toBeVisible();
        await expect(page.getByText('No invitations yet.')).toBeVisible();
    });

    test('disappears again when switched off', async ({ page, request }) => {
        await setModule(request, 'invitations', true);
        await setModule(request, 'invitations', false);

        await page.goto('/inbox');

        await expect(page.getByRole('link', { name: 'Inbox' })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Invitations' })).toBeHidden();
    });
});
