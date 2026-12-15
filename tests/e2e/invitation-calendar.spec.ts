import { expect, test } from '@playwright/test';
import { seedSentInvitation, setModule } from './fixtures';

/**
 * An invitation's calendar (docs/invitations-plan.md, slice 6): booking a
 * recipient on a free time, moving the booking (by dialog and by dragging),
 * cancelling it.
 */
test.describe('the invitation calendar', () => {
    // The seed sends by email; the seeded firm has email off.
    test.beforeEach(async ({ request }) => {
        await setModule(request, 'invitations', true);
        await setModule(request, 'email', true);
    });

    test.afterEach(async ({ request }) => {
        await setModule(request, 'invitations', false);
        await setModule(request, 'email', false);
    });

    test('books, moves and cancels by hand', async ({ page, request }) => {
        const { invitationId } = await seedSentInvitation(request);
        await page.goto(`/invitations/${invitationId}`);

        // The calendar is the first tab; the seeded day has 10:00 and 11:00.
        await page.getByRole('button', { name: /^Free at 10:00/ }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByRole('combobox', { name: 'Recipient' }).click();
        await page.getByRole('option', { name: /Bo Booker/ }).click();
        await expect(dialog.getByRole('checkbox', { name: 'Send a message to the resident' })).toBeChecked();
        await dialog.getByRole('button', { name: 'Book', exact: true }).click();

        const booking = page.getByRole('button', { name: /Bo Booker/ });
        await expect(booking).toContainText('10:00');
        await expect(page.getByRole('button', { name: /^Free at 10:00/ })).toBeHidden();

        await booking.click();
        await expect(page.getByRole('dialog')).toContainText('Booked by');
        await page.getByRole('button', { name: 'Move or change inspector' }).click();
        await page.getByRole('dialog').getByLabel('Time', { exact: true }).fill('11:00');
        await page.getByRole('dialog').getByRole('button', { name: 'Move', exact: true }).click();

        await expect(booking).toContainText('11:00');
        await expect(page.getByRole('button', { name: /^Free at 10:00/ })).toBeVisible();

        await booking.click();
        await page.getByRole('dialog').getByRole('button', { name: 'Cancel the time' }).click();
        await page.getByRole('dialog').getByRole('checkbox', { name: 'Send a message to the resident' }).uncheck();
        await page.getByRole('dialog').getByRole('button', { name: 'Cancel the time' }).click();

        await expect(booking).toBeHidden();
        await expect(page.getByRole('button', { name: /^Free at 11:00/ })).toBeVisible();
    });

    test('a booking dragged to another time moves there through the move dialog', async ({ page, request }) => {
        const { invitationId } = await seedSentInvitation(request, { book_first: true });
        await page.goto(`/invitations/${invitationId}`);

        // Seeded booked at 10:00; picked up near its top and dropped near
        // the top of the free 11:00 slot, so it snaps to 11:00.
        const booking = page.getByRole('button', { name: /^10:00 / });
        await booking.dragTo(page.getByRole('button', { name: /^Free at 11:00/ }), {
            sourcePosition: { x: 10, y: 4 },
            targetPosition: { x: 10, y: 4 },
        });

        const dialog = page.getByRole('dialog');
        await expect(dialog.getByLabel('Time', { exact: true })).toHaveValue('11:00');
        await dialog.getByRole('checkbox', { name: 'Send a message to the resident' }).uncheck();
        await dialog.getByRole('button', { name: 'Move', exact: true }).click();

        await expect(page.getByRole('button', { name: /^11:00 / })).toBeVisible();
        await expect(page.getByRole('button', { name: /^Free at 10:00/ })).toBeVisible();
    });
});
