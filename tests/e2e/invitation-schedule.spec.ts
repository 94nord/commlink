import { expect, test } from '@playwright/test';
import { seedSentInvitation, setModule } from './fixtures';

/**
 * Editing a sent invitation's rules (docs/invitations-plan.md, slice 6,
 * Tidsplan): the effect is shown before saving, the booking stays, and the
 * page warns about it until it is moved inside the window.
 */
test.describe('a sent invitation’s schedule', () => {
    // The seed sends by email; the seeded firm has email off.
    test.beforeEach(async ({ request }) => {
        await setModule(request, 'invitations', true);
        await setModule(request, 'email', true);
    });

    test.afterEach(async ({ request }) => {
        await setModule(request, 'invitations', false);
        await setModule(request, 'email', false);
    });

    test('a break over a booking warns until the booking is moved', async ({ page, request }) => {
        // Bo has booked 10:00; the day runs 10:00–12:00.
        const { invitationId } = await seedSentInvitation(request, { book_first: true });
        await page.goto(`/invitations/${invitationId}`);

        await page.getByRole('tab', { name: 'Schedule' }).click();
        const breaks = page.getByRole('region', { name: 'Breaks' });
        await breaks.getByRole('button', { name: 'Add break' }).click();
        await breaks.getByLabel('From').fill('10:00');
        await breaks.getByLabel('To', { exact: true }).fill('11:00');
        await page.getByRole('button', { name: 'Save schedule' }).click();

        const dialog = page.getByRole('dialog');
        await expect(dialog).toContainText('1 booking is outside the window');
        await expect(dialog).toContainText('Bo Booker');
        await dialog.getByRole('button', { name: 'Save', exact: true }).click();

        const banner = page.getByRole('alert').filter({ hasText: 'outside the window' });
        await expect(banner).toContainText('Bo Booker');

        await page.getByRole('tab', { name: 'Calendar' }).click();
        await page.getByRole('button', { name: /Bo Booker/ }).click();
        await page.getByRole('button', { name: 'Move or change inspector' }).click();
        await page.getByRole('dialog').getByLabel('Time', { exact: true }).fill('11:00');
        await page.getByRole('dialog').getByRole('checkbox', { name: 'Send a message to the resident' }).uncheck();
        await page.getByRole('dialog').getByRole('button', { name: 'Move', exact: true }).click();

        await expect(banner).toBeHidden();
    });
});
