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

        // The sidebar's link — the breadcrumb says "Inbox" too, and the logo
        // links to /inbox as well.
        await expect(page.locator('a[href="/inbox"]').filter({ hasText: 'Inbox' })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Invitations' })).toBeHidden();

        // A typed-in URL lands back in the inbox rather than on a dead page.
        await page.goto('/invitations');
        await page.waitForURL(/\/inbox/);
    });

    test('shows the menu item and the active list once switched on', async ({ page, request }) => {
        await setModule(request, 'invitations', true);

        await page.goto('/inbox');
        await page.getByRole('link', { name: 'Invitations' }).click();
        await page.waitForURL(/\/invitations$/);

        await expect(page.getByRole('heading', { name: 'Invitations' })).toBeVisible();
        // Other suites send invitations into the same database, so the list
        // is not necessarily empty — only that it is there.
        await expect(page.getByRole('tab', { name: 'Active' })).toHaveAttribute('aria-selected', 'true');
    });

    test('disappears again when switched off', async ({ page, request }) => {
        await setModule(request, 'invitations', true);
        await setModule(request, 'invitations', false);

        await page.goto('/inbox');

        // The sidebar's link — the breadcrumb says "Inbox" too, and the logo
        // links to /inbox as well.
        await expect(page.locator('a[href="/inbox"]').filter({ hasText: 'Inbox' })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Invitations' })).toBeHidden();
    });
});

/**
 * Slice 3: drafting an invitation through the four-step form. Sending is a
 * later slice, so a draft is as far as it goes.
 */
test.describe('drafting an invitation', () => {
    // Email is how an invitation goes out; the seeded firm has it off.
    test.beforeEach(async ({ request }) => {
        await setModule(request, 'invitations', true);
        await setModule(request, 'email', true);
    });

    test.afterEach(async ({ request }) => {
        await setModule(request, 'invitations', false);
        await setModule(request, 'email', false);
    });

    test('is saved as a draft with its schedule and recipients', async ({ page }) => {
        await page.goto('/invitations');
        await page.getByRole('link', { name: 'New invitation' }).click();
        await page.waitForURL(/\/invitations\/new$/);

        // ① Content
        await page.getByLabel('Title', { exact: true }).fill('E2E inspection');
        await page.getByLabel('Subject').fill('Inspection of {adresse}');
        await page.getByRole('textbox', { name: 'Text' }).click();
        await page.keyboard.type('Dear ');
        await page.getByRole('button', { name: '{navn}' }).click();
        await expect(page.getByRole('textbox', { name: 'Text' })).toContainText('Dear {navn}');

        // ② Schedule — far enough ahead that no time is in the past.
        await page.getByRole('button', { name: '2. Schedule' }).click();
        await page.getByLabel('Date', { exact: true }).fill('2030-01-15');
        await page.getByRole('button', { name: 'Add day' }).click();
        await page.getByRole('checkbox', { name: 'E2E Admin' }).check();
        await expect(page.getByRole('complementary', { name: 'Summary' })).toContainText('1 inspector');

        // ③ Recipients — a new person, typed in.
        await page.getByRole('button', { name: '3. Recipients' }).click();
        await page.getByRole('tab', { name: 'New recipients' }).click();
        await page.locator('#new-email').fill('ole@example.com');
        await page.locator('#new-address').fill('Vestergade 4, 3. th');
        await page.locator('#new-name').fill('Ole Madsen');
        await page.getByRole('button', { name: 'Add', exact: true }).click();
        await expect(page.getByText('1 recipient', { exact: true })).toBeVisible();

        await page.getByRole('button', { name: 'Save draft' }).first().click();
        await page.waitForURL(/\/invitations\/\d+\/edit$/);
        await expect(page.getByRole('heading', { name: 'Edit draft' })).toBeVisible();

        // ④ Review shows the email as Ole will get it.
        await page.getByRole('button', { name: '4. Review' }).click();
        await expect(page.frameLocator('iframe[title="What the email looks like"]').getByText('Dear Ole Madsen')).toBeVisible();

        await page.goto('/invitations');
        await page.getByRole('tab', { name: 'Drafts' }).click();
        await expect(page.getByRole('link', { name: /E2E inspection/ })).toBeVisible();
    });

    test('a new invitation does not take over the name of the draft before it', async ({ page }) => {
        // Uses the draft saved above. New, list, draft — then straight back
        // to New, with no list in between to clear the form.
        await page.goto('/invitations');
        await page.getByRole('link', { name: 'New invitation' }).click();
        await page.waitForURL(/\/invitations\/new$/);
        await page.getByRole('navigation', { name: 'breadcrumb' }).getByRole('link', { name: 'Invitations' }).click();
        await page.getByRole('tab', { name: 'Drafts' }).click();
        await page.getByRole('link', { name: /E2E inspection/ }).click();
        await expect(page.getByLabel('Title', { exact: true })).toHaveValue('E2E inspection');

        await page.evaluate(() => window.history.go(-2));
        await page.waitForURL(/\/invitations\/new$/);
        await expect(page.getByLabel('Title', { exact: true })).toHaveValue('');
    });

    test('is sent by email and shows up in the inbox', async ({ page }) => {
        await page.goto('/invitations/new');
        await page.getByLabel('Title', { exact: true }).fill('E2E send');
        await page.getByLabel('Subject').fill('Inspection of {adresse}');
        await page.getByRole('textbox', { name: 'Text' }).click();
        await page.keyboard.type('Please book a time.');

        await page.getByRole('button', { name: '2. Schedule' }).click();
        await page.getByLabel('Date', { exact: true }).fill('2030-01-15');
        await page.getByRole('button', { name: 'Add day' }).click();
        await page.getByRole('checkbox', { name: 'E2E Admin' }).check();

        await page.getByRole('button', { name: '3. Recipients' }).click();
        await page.getByRole('tab', { name: 'New recipients' }).click();
        await page.locator('#new-email').fill('sara.send@example.com');
        await page.locator('#new-address').fill('Vestergade 4, 1. tv');
        await page.locator('#new-name').fill('Sara Send');
        await page.getByRole('button', { name: 'Add', exact: true }).click();

        await page.getByRole('button', { name: '4. Review' }).click();
        await page.getByRole('button', { name: 'Send invitation' }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toContainText('Send to 1 recipient?');
        await dialog.getByRole('button', { name: 'Send invitation' }).click();

        // Sent: on the active tab, no longer a draft.
        await page.waitForURL(/\/invitations$/);
        await expect(page.getByText('E2E send')).toBeVisible();

        // It opens as what was sent, not as the draft it was a moment ago.
        await page.getByRole('link', { name: /E2E send/ }).click();
        await expect(page.getByRole('heading', { name: 'E2E send' })).toBeVisible();
        await expect(page).toHaveURL(/\/invitations\/\d+$/);

        // The email sits in Sara's conversation, marked as the invitation —
        // under Open, since sending puts nothing in Awaiting us.
        await page.goto('/inbox');
        await expect(page.getByRole('link', { name: /Sara Send/ })).toBeHidden();
        await page.getByRole('list', { name: 'Inbox views' }).getByRole('link', { name: /^Open/ }).click();
        await page.getByRole('link', { name: /Sara Send/ }).click();
        await expect(page.getByText('Invitation: E2E send')).toBeVisible();
        // In the bubble, not the list's preview of it.
        await expect(page.locator('.rich-body').filter({ hasText: 'Please book a time.' })).toBeVisible();
    });

    test('marks pasted rows that are duplicates or incomplete', async ({ page }) => {
        await page.goto('/invitations/new');
        await page.getByRole('button', { name: '3. Recipients' }).click();
        await page.getByRole('tab', { name: 'New recipients' }).click();

        await page
            .getByLabel('Paste from a spreadsheet')
            .fill(['Email;Address;Name', 'a@example.com;Street 1;A', 'a@example.com;street  1;A again', 'not-an-email;Street 2;B'].join('\n'));
        await page.getByRole('button', { name: 'Add rows' }).click();

        await expect(page.getByText('3 recipients', { exact: true })).toBeVisible();
        await expect(page.getByText('Duplicate — skipped')).toBeVisible();
        await expect(page.getByText('Missing: Email')).toBeVisible();
    });
});
