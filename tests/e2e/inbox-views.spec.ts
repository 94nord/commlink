import { expect, test } from '@playwright/test';
import { receiveSms } from './fixtures';

// Filters, server-side search and visninger (slice 6 of docs/cases-plan.md).
// Runs after broadcasts.spec.ts, whose Broadcast Anna's conversation it
// uses: the suite shares one database.

test('the list is searched on the server and saved as a visning', async ({ page, request }) => {
    await receiveSms(request, '+4561234567', 'The boiler is making a strange noise');
    const views = page.getByRole('list', { name: 'Inbox views' });

    await page.goto('/inbox?view=open');

    // Words in a message find the conversation they are in.
    await page.getByRole('textbox', { name: 'Search…' }).fill('boiler');
    await expect(page).toHaveURL(/q=boiler/);
    await expect(page.getByRole('link', { name: /\+4561234567/ })).toBeVisible();
    await expect(page.getByRole('link', { name: /Broadcast Anna/ })).toBeHidden();

    // Saved for the whole firm, and listed under Inbox.
    await page.getByRole('button', { name: 'Save as view' }).click();
    await page.getByRole('dialog').getByLabel('Name').fill('Boiler talk');
    await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click();
    await expect(page.getByRole('heading', { name: 'Boiler talk', level: 1 })).toBeVisible();
    await expect(views.getByRole('link', { name: /^Boiler talk/ })).toHaveAttribute('aria-current', 'page');

    // Opened again from the sidebar, it brings its filters with it.
    await views.getByRole('link', { name: /^Open/ }).click();
    await expect(page.getByRole('link', { name: /Broadcast Anna/ })).toBeVisible();
    await views.getByRole('link', { name: /^Boiler talk/ }).click();
    await expect(page.getByRole('link', { name: /\+4561234567/ })).toBeVisible();
    await expect(page.getByRole('link', { name: /Broadcast Anna/ })).toBeHidden();

    // Renamed, then deleted.
    await page.getByRole('button', { name: 'Actions for view Boiler talk' }).click();
    await page.getByRole('menuitem', { name: 'Rename view' }).click();
    await page.getByRole('dialog').getByLabel('Name').fill('Boiler');
    await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click();
    await expect(page.getByRole('heading', { name: 'Boiler', level: 1 })).toBeVisible();

    await page.getByRole('button', { name: 'Actions for view Boiler' }).click();
    await page.getByRole('menuitem', { name: 'Delete view' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Delete view' }).click();
    await expect(views.getByRole('link', { name: /^Boiler/ })).toBeHidden();
    await expect(page.getByRole('heading', { name: 'Open', level: 1 })).toBeVisible();
});
