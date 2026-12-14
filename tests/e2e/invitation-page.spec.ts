import { expect, test } from '@playwright/test';
import { API_BASE_URL, seedSentInvitation, setModule } from './fixtures';

/**
 * An invitation's own page after sending (docs/invitations-plan.md, the
 * first half of slice 6): counts and recipients, closing and reopening,
 * removing a recipient.
 */
test.describe('a sent invitation', () => {
    // The seed sends by email; the seeded firm has email off.
    test.beforeEach(async ({ request }) => {
        await setModule(request, 'invitations', true);
        await setModule(request, 'email', true);
    });

    test.afterEach(async ({ request }) => {
        await setModule(request, 'invitations', false);
        await setModule(request, 'email', false);
    });

    test('shows who has booked, closes and reopens', async ({ page, request }) => {
        const { token, invitationId } = await seedSentInvitation(request, { book_first: true });
        await page.goto(`/invitations/${invitationId}`);

        await expect(page.getByRole('heading', { name: 'E2E booking' })).toBeVisible();
        await expect(page.getByText('1 / 1')).toBeVisible();
        await page.getByRole('tab', { name: 'Recipients' }).click();
        const row = page.getByRole('list', { name: 'Recipients' }).getByRole('listitem').filter({ hasText: 'Bo Booker' });
        await expect(row.getByText('Booked')).toBeVisible();
        await expect(row.getByRole('link', { name: 'Conversation' })).toBeVisible();

        await page.getByRole('button', { name: 'More actions' }).click();
        await page.getByRole('menuitem', { name: 'Close invitation' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Close invitation' }).click();
        await expect(page.getByText('The invitation is closed.')).toBeVisible();

        const closed = await request.get(`${API_BASE_URL}/api/b/${token}`);
        expect((await closed.json()).state).toBe('closed');

        await page.getByRole('button', { name: 'More actions' }).click();
        await page.getByRole('menuitem', { name: 'Reopen invitation' }).click();
        await expect(page.getByText('The invitation is closed.')).toBeHidden();
    });

    test('the customer’s page lists the invitation and their booking', async ({ page, request }) => {
        const { invitationId, customerId } = await seedSentInvitation(request, { book_first: true });
        await page.goto(`/customers/${customerId}`);

        const card = page.getByRole('region', { name: 'Invitations' });
        const row = card.getByRole('listitem').filter({ hasText: 'E2E booking' });
        await expect(row).toContainText('Booked');
        await expect(row).toContainText('Vestergade 4, 2. tv');

        await row.getByRole('link', { name: 'E2E booking' }).click();
        await expect(page).toHaveURL(new RegExp(`/invitations/${invitationId}$`));
    });

    test('removes a recipient, which frees their time and kills their link', async ({ page, request }) => {
        const { token, invitationId } = await seedSentInvitation(request, { book_first: true });
        await page.goto(`/invitations/${invitationId}`);
        await page.getByRole('tab', { name: 'Recipients' }).click();

        await page.getByRole('button', { name: 'Remove Bo Booker' }).click();
        await expect(page.getByRole('dialog')).toContainText('their booked time is cancelled');
        await page.getByRole('dialog').getByRole('button', { name: 'Remove recipient' }).click();

        await expect(page.getByText('No recipients here.')).toBeVisible();
        await expect(page.getByText('0 / 0')).toBeVisible();

        await page.getByRole('combobox', { name: 'Show recipients' }).click();
        await page.getByRole('option', { name: 'Removed' }).click();
        await expect(page.getByRole('listitem').filter({ hasText: 'Bo Booker' }).getByText('Removed')).toBeVisible();

        expect((await request.get(`${API_BASE_URL}/api/b/${token}`)).status()).toBe(404);
    });
});
