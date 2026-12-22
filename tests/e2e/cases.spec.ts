import { expect, test } from '@playwright/test';
import { seedCustomer } from './fixtures';

// The suite shares one database (reset only in auth.setup), so each test
// uses its own customer and titles.

test('a case is opened from the customer, listed, closed and reopened', async ({ page, request }) => {
    await seedCustomer(request, 'Case Owner', 'case-owner@example.com');

    await page.goto('/customers');
    await page.getByRole('link', { name: /Case Owner/ }).click();
    await expect(page.getByText('No cases for this customer yet.')).toBeVisible();

    await page.getByRole('button', { name: 'New case' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Title').fill('Water damage in the kitchen');
    await dialog.getByLabel('Case number').fill('1042');
    await dialog.getByLabel('Address').fill('Harbour Street 1, 2nd floor');
    await dialog.getByRole('button', { name: 'Create case' }).click();

    // Lands on the case itself.
    await page.waitForURL(/\/cases\/\d+/);
    await expect(page.getByRole('heading', { name: 'Water damage in the kitchen' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Case Owner' })).toBeVisible();
    // Details are the first tab.
    await expect(page.getByText('Harbour Street 1, 2nd floor')).toBeVisible();

    // The breadcrumb leads back up to the firm's list of open cases, number
    // first there.
    await page.getByRole('navigation', { name: 'breadcrumb' }).getByRole('link', { name: 'Cases' }).click();
    await page.waitForURL(/\/cases$/);
    await expect(page.getByRole('link', { name: /1042 · Water damage in the kitchen/ })).toBeVisible();

    await page.getByRole('link', { name: /1042 · Water damage in the kitchen/ }).click();
    await page.getByRole('button', { name: 'Close case' }).click();
    await expect(page.getByRole('button', { name: 'Reopen case' })).toBeVisible();

    // Closed cases leave the default list and sit behind the filter.
    await page.goto('/cases');
    await expect(page.getByRole('link', { name: /Water damage in the kitchen/ })).not.toBeVisible();
    await page.getByRole('button', { name: /^Closed/ }).click();
    await expect(page.getByRole('link', { name: /Water damage in the kitchen/ })).toBeVisible();

    await page.getByRole('link', { name: /Water damage in the kitchen/ }).click();
    await page.getByRole('button', { name: 'Reopen case' }).click();
    await expect(page.getByRole('button', { name: 'Close case' })).toBeVisible();
});

test('a case opened from the case list picks its customer', async ({ page, request }) => {
    await seedCustomer(request, 'Picked Customer', 'picked@example.com');

    await page.goto('/cases');
    await page.getByRole('button', { name: 'New case' }).click();

    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Customer').fill('Picked');
    await dialog.getByRole('button', { name: /Picked Customer/ }).click();
    await dialog.getByLabel('Title').fill('Annual inspection');
    await dialog.getByRole('button', { name: 'Create case' }).click();

    await page.waitForURL(/\/cases\/\d+/);
    await expect(page.getByRole('heading', { name: 'Annual inspection' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Picked Customer' })).toBeVisible();

    // And the customer's page lists it.
    await page.getByRole('link', { name: 'Picked Customer' }).click();
    await expect(page.getByRole('link', { name: 'Annual inspection' })).toBeVisible();
});

test('a case can be edited and deleted', async ({ page, request }) => {
    await seedCustomer(request, 'Edit Case Owner', 'edit-case@example.com');

    await page.goto('/customers');
    await page.getByRole('link', { name: /Edit Case Owner/ }).click();
    await page.getByRole('button', { name: 'New case' }).click();
    await page.getByRole('dialog').getByLabel('Title').fill('Draft title');
    await page.getByRole('dialog').getByRole('button', { name: 'Create case' }).click();
    await page.waitForURL(/\/cases\/\d+/);

    await page.getByRole('button', { name: 'Edit case' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Title').fill('Final title');
    await dialog.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByRole('heading', { name: 'Final title' })).toBeVisible();

    await page.getByRole('button', { name: 'Delete case' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Delete case' }).click();
    await page.waitForURL('/cases');
    await expect(page.getByRole('link', { name: /Final title/ })).not.toBeVisible();
});
