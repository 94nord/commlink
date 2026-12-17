import { expect, test } from '@playwright/test';
import { receiveSms } from './fixtures';

// Server-side search (slice 6 of docs/cases-plan.md). Saved visninger are
// put away for now (docs/todo.md).
// Runs after broadcasts.spec.ts, whose Broadcast Anna's conversation it
// uses: the suite shares one database.

test('the list is searched on the server', async ({ page, request }) => {
    await receiveSms(request, '+4561234567', 'The boiler is making a strange noise');

    await page.goto('/inbox?view=open');

    // Words in a message find the conversation they are in.
    await page.getByRole('textbox', { name: 'Search…' }).fill('boiler');
    await expect(page).toHaveURL(/q=boiler/);
    await expect(page.getByRole('link', { name: /\+4561234567/ })).toBeVisible();
    await expect(page.getByRole('link', { name: /Broadcast Anna/ })).toBeHidden();
});
