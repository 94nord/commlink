import { expect, test } from '@playwright/test';

test('erasing a customer scrubs their PII', async ({ page }) => {
    await page.goto('/customers');
    await page.getByRole('button', { name: 'New customer' }).click();
    await page.getByLabel('Name').fill('Erase Person');
    await page.getByLabel('Email').fill('erase@example.com');
    await page.getByLabel('Phone').fill('20 12 34 56');
    await page.getByRole('button', { name: 'Create customer' }).click();
    await expect(page.getByText('Erase Person')).toBeVisible();
    // Stored canonically, the same way an inbox address is.
    await expect(page.getByText('+4520123456')).toBeVisible();

    await page.getByRole('link', { name: /Erase Person/ }).click();
    await expect(page.getByRole('heading', { name: 'Erase Person' })).toBeVisible();

    await page.getByRole('button', { name: 'Erase customer' }).click();
    await expect(page.getByRole('heading', { name: 'Erase customer?' })).toBeVisible();
    await page.getByRole('dialog').getByRole('button', { name: 'Erase customer' }).click();

    // Lands on the customer list; the person is gone
    await page.waitForURL('/customers');
    // The URL changes a render before the page does; wait for the list
    // itself, or the customer's own heading is still there to be found.
    await expect(page.getByRole('heading', { name: 'Customers', level: 1 })).toBeVisible();
    await expect(page.getByText('Erase Person')).not.toBeVisible();
    await expect(page.getByText('+4520123456')).not.toBeVisible();
});

test('removing an address asks first', async ({ page }) => {
    await page.goto('/customers');
    await page.getByRole('button', { name: 'New customer' }).click();
    await page.getByLabel('Name').fill('Number Owner');
    await page.getByLabel('Phone').fill('31 23 45 67');
    await page.getByRole('button', { name: 'Create customer' }).click();

    await page.getByRole('link', { name: /Number Owner/ }).click();
    await expect(page.getByText('+4531234567')).toBeVisible();

    // Every chip carries its own value in its label — a bare "Remove" would
    // be ambiguous the moment a mailbox sits beside the number.
    await page.getByRole('button', { name: 'Remove +4531234567' }).click();

    // Nothing was ever sent on it, so it just goes — and the dialog says so.
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByRole('heading', { name: 'Remove +4531234567?' })).toBeVisible();
    await expect(dialog.getByText('simply removed')).toBeVisible();

    await dialog.getByRole('button', { name: 'Remove address' }).click();

    await expect(page.getByText('No phone number or email yet')).toBeVisible();
});

test('an email can be added to a customer and taken off again', async ({ page }) => {
    await page.goto('/customers');
    await page.getByRole('button', { name: 'New customer' }).click();
    await page.getByLabel('Name').fill('Mailbox Owner');
    await page.getByRole('button', { name: 'Create customer' }).click();

    await page.getByRole('link', { name: /Mailbox Owner/ }).click();
    await expect(page.getByText('No phone number or email yet')).toBeVisible();

    // One field for both kinds — what you type says which it is.
    await page.getByRole('button', { name: 'Add address' }).click();
    await page.getByLabel('Phone number or email').fill('post@kunde.test');
    await page.getByRole('dialog').getByRole('button', { name: 'Add', exact: true }).click();

    await expect(page.getByText('post@kunde.test')).toBeVisible();

    await page.getByRole('button', { name: 'Remove post@kunde.test' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Remove address' }).click();

    await expect(page.getByText('No phone number or email yet')).toBeVisible();
});
