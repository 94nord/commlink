import { expect, test, type Page } from '@playwright/test';
import { seedCustomer } from './fixtures';

// The suite shares one database (reset only in auth.setup), so the tests
// here build on each other in order: the projekt and tags made first are
// used by the ones after.

async function createTag(page: Page, region: string, name: string) {
    await page.getByRole('region', { name: region }).getByRole('button', { name: 'New tag' }).click();
    await page.getByRole('dialog').getByLabel('Name').fill(name);
    await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click();
    await expect(page.getByRole('region', { name: region }).getByText(name, { exact: true })).toBeVisible();
}

async function pickTag(page: Page, search: string, option: string) {
    await page.getByRole('button', { name: 'Tag', exact: true }).click();
    await page.getByPlaceholder('Find or create a tag…').fill(search);
    await page.getByRole('option', { name: option }).click();
}

test('projects and tags are set up from the corporation page', async ({ page }) => {
    await page.goto('/corporation');
    await page.getByRole('link', { name: /Tags and projects/ }).click();
    await page.waitForURL('/corporation/tags');

    await page.getByRole('button', { name: 'New project' }).click();
    await page.getByRole('dialog').getByLabel('Name').fill('Harbour Housing');
    await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click();
    await expect(page.getByRole('region', { name: 'Harbour Housing' })).toBeVisible();

    await createTag(page, 'Harbour Housing', 'Block 12');
    await createTag(page, 'Tags without a project', 'VIP');

    // A name is unique within its project.
    await page.getByRole('region', { name: 'Harbour Housing' }).getByRole('button', { name: 'New tag' }).click();
    await page.getByRole('dialog').getByLabel('Name').fill('block 12');
    await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click();
    await expect(page.getByRole('dialog').getByText('The project already has a tag with that name.')).toBeVisible();
});

test('a customer is tagged from their page, and a tag can be created on the spot', async ({ page, request }) => {
    await seedCustomer(request, 'Tagged Tenant', 'tagged-tenant@example.com');

    await page.goto('/customers');
    await page.getByRole('link', { name: /Tagged Tenant/ }).click();

    await pickTag(page, 'Block', 'Harbour Housing / Block 12');
    await expect(page.getByRole('button', { name: 'Remove tag Harbour Housing / Block 12' })).toBeVisible();

    // Nothing matches, so creating is offered — standalone by default.
    await page.getByRole('button', { name: 'Tag', exact: true }).click();
    await page.getByPlaceholder('Find or create a tag…').fill('Key holder');
    await page.getByRole('button', { name: 'Create "Key holder"' }).click();
    await expect(page.getByRole('button', { name: 'Remove tag Key holder' })).toBeVisible();

    // And off again.
    await page.getByRole('button', { name: 'Remove tag Key holder' }).click();
    await expect(page.getByRole('button', { name: 'Remove tag Key holder' })).not.toBeVisible();
});

test('the customer list filters by tag and tags several at once', async ({ page, request }) => {
    await seedCustomer(request, 'Bulk One', 'bulk-one@example.com');
    await seedCustomer(request, 'Bulk Two', 'bulk-two@example.com');

    await page.goto('/customers');
    await page.getByRole('checkbox', { name: 'Select Bulk One' }).click();
    await page.getByRole('checkbox', { name: 'Select Bulk Two' }).click();
    await expect(page.getByText('2 selected')).toBeVisible();

    await page.getByRole('button', { name: 'Add tag' }).click();
    await page.getByPlaceholder('Find or create a tag…').fill('VIP');
    await page.getByRole('option', { name: 'VIP' }).click();
    await expect(page.getByText('2 selected')).not.toBeVisible();

    await page.getByRole('button', { name: 'Filter by tag' }).click();
    await page.getByPlaceholder('Find or create a tag…').fill('VIP');
    await page.getByRole('option', { name: 'VIP' }).click();

    await expect(page).toHaveURL(/tag=\d+/);
    await expect(page.getByRole('link', { name: /Bulk One/ })).toBeVisible();
    await expect(page.getByRole('link', { name: /Bulk Two/ })).toBeVisible();
    await expect(page.getByRole('link', { name: /Tagged Tenant/ })).not.toBeVisible();
});

test('a case carries its own tags', async ({ page, request }) => {
    await seedCustomer(request, 'Case Tag Owner', 'case-tag-owner@example.com');

    await page.goto('/customers');
    await page.getByRole('link', { name: /Case Tag Owner/ }).click();
    await page.getByRole('button', { name: 'New case' }).click();
    await page.getByRole('dialog').getByLabel('Title').fill('Tagged case');
    await page.getByRole('dialog').getByRole('button', { name: 'Create case' }).click();
    await page.waitForURL(/\/cases\/\d+/);
    await page.getByRole('tab', { name: 'Details' }).click();

    await pickTag(page, 'Block', 'Harbour Housing / Block 12');
    await expect(page.getByRole('button', { name: 'Remove tag Harbour Housing / Block 12' })).toBeVisible();

    await page.goto('/cases');
    await page.getByRole('button', { name: 'Filter by tag' }).click();
    await page.getByPlaceholder('Find or create a tag…').fill('Block');
    await page.getByRole('option', { name: 'Harbour Housing / Block 12' }).click();
    await expect(page.getByRole('link', { name: /Tagged case/ })).toBeVisible();
});

test('a case belongs to a project directly, and the project lists it', async ({ page, request }) => {
    await seedCustomer(request, 'Project Case Owner', 'project-case@example.com');
    await page.goto('/customers');
    await page.getByRole('link', { name: /Project Case Owner/ }).click();
    await page.getByRole('button', { name: 'New case' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Title').fill('Stairwell repaint');
    await dialog.getByRole('combobox', { name: 'Project' }).click();
    await page.getByRole('option', { name: 'Harbour Housing' }).click();
    await dialog.getByRole('button', { name: 'Create case' }).click();
    await page.waitForURL(/\/cases\/\d+/);
    await page.getByRole('tab', { name: 'Details' }).click();
    await expect(page.getByRole('link', { name: 'Harbour Housing' })).toBeVisible();

    // The project counts its cases and leads to them.
    await page.goto('/corporation/tags');
    await page.getByRole('region', { name: 'Harbour Housing' }).getByRole('link', { name: '1 case' }).click();
    await expect(page).toHaveURL(/project=\d+/);
    await expect(page.getByRole('link', { name: /Stairwell repaint/ })).toBeVisible();
});

test('archiving a project takes its tags out of the pickers', async ({ page, request }) => {
    await page.goto('/corporation/tags');
    await page.getByRole('button', { name: 'Actions for Harbour Housing' }).click();
    await page.getByRole('menuitem', { name: 'Archive' }).click();
    await expect(page.getByRole('button', { name: 'Show 1 archived project' })).toBeVisible();

    await seedCustomer(request, 'After Archive', 'after-archive@example.com');
    await page.goto('/customers');
    await page.getByRole('link', { name: /After Archive/ }).click();
    await page.getByRole('button', { name: 'Tag', exact: true }).click();
    await page.getByPlaceholder('Find or create a tag…').fill('Block');
    await expect(page.getByRole('option', { name: /Block 12/ })).not.toBeVisible();
    await page.keyboard.press('Escape');

    // Records that had it keep it.
    await page.goto('/customers');
    await page.getByRole('link', { name: /Tagged Tenant/ }).click();
    await expect(page.getByText('Block 12')).toBeVisible();

    await page.goto('/corporation/tags');
    await page.getByRole('button', { name: 'Show 1 archived project' }).click();
    await page.getByRole('button', { name: 'Actions for Harbour Housing' }).click();
    await page.getByRole('menuitem', { name: 'Reopen' }).click();
    await expect(page.getByRole('region', { name: 'Harbour Housing' }).getByText('Archived')).not.toBeVisible();
});

test('a duplicate tag is merged into the one to keep', async ({ page }) => {
    await page.goto('/corporation/tags');
    await createTag(page, 'Tags without a project', 'V.I.P.');

    await page.getByRole('button', { name: 'Actions for V.I.P.' }).click();
    await page.getByRole('menuitem', { name: 'Merge into…' }).click();
    await page.getByRole('dialog').getByLabel('Merge into…').selectOption({ label: 'VIP' });
    await page.getByRole('dialog').getByRole('button', { name: 'Merge' }).click();

    const standalone = page.getByRole('region', { name: 'Tags without a project' });
    await expect(standalone.getByText('V.I.P.', { exact: true })).not.toBeVisible();
    await expect(standalone.getByText('VIP', { exact: true })).toBeVisible();
});
