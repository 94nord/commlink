import { expect, test } from '@playwright/test';
import { API_BASE_URL, seedBookingLink, setModule } from './fixtures';

/**
 * The recipient's booking page (docs/invitations-plan.md, slice 5): no
 * account, just the link. Each test sends its own invitation, with two free
 * times — 10:00 and 11:00, ten days out.
 */
test.describe('booking page', () => {
    // Each test sends an invitation, which goes out by email; the seeded
    // firm has email off.
    test.beforeEach(async ({ request }) => {
        await setModule(request, 'invitations', true);
        await setModule(request, 'email', true);
    });

    test.afterEach(async ({ request }) => {
        await setModule(request, 'invitations', false);
        await setModule(request, 'email', false);
    });

    test('books, changes, cancels and books again', async ({ page, request }) => {
        const token = await seedBookingLink(request);
        await page.goto(`/b/${token}`);

        await expect(page.getByRole('heading', { name: 'Book a time' })).toBeVisible();
        await expect(page.getByText('Vestergade 4, 2. tv')).toBeVisible();

        await page.getByRole('button', { name: '10:00' }).click();
        await page.getByRole('button', { name: /^Book .* at 10:00$/ }).click();
        await expect(page.getByRole('status')).toContainText('Your time is booked');
        await expect(page.getByText('10:00–11:00')).toBeVisible();

        await page.getByRole('button', { name: 'Change time' }).click();
        await page.getByRole('button', { name: '11:00' }).click();
        await page.getByRole('button', { name: /^Book .* at 11:00$/ }).click();
        await expect(page.getByRole('status')).toContainText('Your time is changed');
        await expect(page.getByText('11:00–12:00')).toBeVisible();

        await page.getByRole('button', { name: 'Cancel the time' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Cancel the time' }).click();
        await expect(page.getByRole('status')).toContainText('Your time is cancelled');

        await page.getByRole('button', { name: '10:00' }).click();
        await page.getByRole('button', { name: /^Book .* at 10:00$/ }).click();
        await expect(page.getByText('10:00–11:00')).toBeVisible();
    });

    test('refuses a time taken meanwhile and shows the fresh list', async ({ page, request }) => {
        const token = await seedBookingLink(request);
        const other = await seedBookingLink(request, { same_day_as_last: true });
        await page.goto(`/b/${token}`);
        await page.getByRole('button', { name: '10:00' }).click();

        // Somebody else books 10:00 while this page has it picked. Both
        // invitations share the one inspector, so 10:00 is gone for both.
        const state = await (await request.get(`${API_BASE_URL}/api/b/${other}`)).json();
        const tenOClock = state.days[0].times[0];
        expect((await request.post(`${API_BASE_URL}/api/b/${other}/booking`, { data: { starts_at: tenOClock } })).ok()).toBeTruthy();

        await page.getByRole('button', { name: /^Book .* at 10:00$/ }).click();
        await expect(page.getByRole('alert')).toContainText('The times have changed');
        await expect(page.getByRole('button', { name: '10:00' })).toBeHidden();
        await expect(page.getByRole('button', { name: '11:00' })).toBeVisible();
    });

    test('offers no change within the notice', async ({ page, request }) => {
        const token = await seedBookingLink(request, { book_first: true, then_notice_hours: 9999 });
        await page.goto(`/b/${token}`);

        await expect(page.getByText('10:00–11:00')).toBeVisible();
        await expect(page.getByText(/cannot be changed here/)).toBeVisible();
        await expect(page.getByRole('button', { name: 'Change time' })).toBeHidden();
        await expect(page.getByRole('button', { name: 'Cancel the time' })).toBeHidden();
    });

    test('is read-only after the deadline', async ({ page, request }) => {
        const token = await seedBookingLink(request, { book_first: true, deadline_passed: true });
        await page.goto(`/b/${token}`);

        await expect(page.getByText('10:00–11:00')).toBeVisible();
        await expect(page.getByText('The deadline has passed')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Change time' })).toBeHidden();
        await expect(page.getByRole('button', { name: '11:00' })).toBeHidden();
    });

    test('says so when the link does not work', async ({ page }) => {
        await page.goto('/b/not-a-real-token');

        await expect(page.getByRole('heading', { name: 'This link no longer works' })).toBeVisible();
    });
});
