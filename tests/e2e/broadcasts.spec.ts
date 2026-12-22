import { expect, test, type Page } from '@playwright/test';
import { seedCustomer, setModule } from './fixtures';

// Sager on messages, the inbox's sidebar views and customer box, and
// udsendelser (slices 3–5 of docs/cases-plan.md). They all write email, so
// email is switched on for this file's run and off again afterwards — the
// seeded firm is an SMS firm, and other specs assert on exactly that.
//
// The suite shares one database (reset only in auth.setup), so the tests
// here build on each other in order.

const conversation = (page: Page) => page.getByRole('region', { name: 'Conversation' });

async function addRecipient(page: Page, name: string) {
    await page.getByRole('button', { name: 'Add recipients' }).click();
    const picker = page.getByRole('dialog', { name: 'Add recipients' });
    await picker.getByRole('checkbox', { name: `Pick ${name}` }).click();
    await picker.getByRole('button', { name: 'Add 1' }).click();
    await expect(page.getByRole('button', { name: `Remove ${name}` })).toBeVisible();
}

test.beforeAll(async ({ request }) => {
    await setModule(request, 'email', true);
});

test.afterAll(async ({ request }) => {
    await setModule(request, 'email', false);
});

test('a thread linked to a case is listed on it', async ({ page, request }) => {
    await seedCustomer(request, 'Sag Sender', 'sag-sender@example.com');

    await page.goto('/customers');
    await page.getByRole('link', { name: /Sag Sender/ }).click();
    await page.getByRole('button', { name: 'New case' }).click();
    await page.getByRole('dialog').getByLabel('Title').fill('Leaking roof');
    await page.getByRole('dialog').getByLabel('Case number').fill('2001');
    await page.getByRole('dialog').getByRole('button', { name: 'Create case' }).click();
    await page.waitForURL(/\/cases\/\d+/);
    const casePath = new URL(page.url()).pathname;
    const customerPath = await page.getByRole('link', { name: 'Sag Sender' }).getAttribute('href');
    const customerId = customerPath?.split('/').pop() ?? '';

    await page.getByRole('tab', { name: /Communication/ }).click();
    await expect(page).toHaveURL(/tab=threads/);
    await expect(page.getByText('No messages about this case yet.')).toBeVisible();
    // The sag offers no way to write from it: a thread is linked to it from
    // the inbox.
    await expect(page.getByRole('link', { name: 'Send message' })).toBeHidden();

    await page.goto(`/inbox/new?customerId=${customerId}&label=Sag%20Sender`);
    await page.getByRole('textbox', { name: 'Reply' }).fill('We will look at the roof on Monday.');
    await page.getByRole('button', { name: 'Send', exact: true }).click();
    await page.waitForURL(/\/inbox\/\d+/);
    await page.getByRole('combobox', { name: 'Case for this thread' }).click();
    await page.getByRole('option', { name: '2001 · Leaking roof' }).click();

    await page.goto(`${casePath}?tab=threads`);
    // One row for the thread, with the last word.
    await expect(page.getByText('We will look at the roof on Monday.')).toBeVisible();
    // Messages are about it now, so it is closed rather than deleted.
    await expect(page.getByRole('button', { name: 'Delete case' })).toBeHidden();
});

test('the inbox views sit in the sidebar and the customer box shows open cases', async ({ page }) => {
    const views = page.getByRole('list', { name: 'Inbox views' });

    await page.goto('/inbox');
    await views.getByRole('link', { name: /^Open/ }).click();
    await expect(page).toHaveURL(/\/inbox$/);
    await expect(page.getByRole('heading', { name: 'Open', level: 1 })).toBeVisible();

    await page.getByRole('link', { name: /Sag Sender/ }).click();
    await page.waitForURL(/\/inbox\/\d+$/);

    // The customer opens as a panel from the right; its open case is a link.
    await page.getByRole('button', { name: 'Customer', exact: true }).click();
    const sheet = page.getByRole('dialog', { name: 'Sag Sender' });
    await expect(sheet.getByRole('link', { name: '2001 · Leaking roof' })).toBeVisible();
    await expect(sheet.getByRole('link', { name: 'Open the customer' })).toBeVisible();
});

test('a broadcast goes to everyone carrying a tag, each in their own conversation', async ({ page, request }) => {
    await seedCustomer(request, 'Broadcast Anna', 'broadcast-anna@example.com');
    await seedCustomer(request, 'Broadcast Bo', 'broadcast-bo@example.com');

    // A tag, on both of them.
    await page.goto('/corporation/tags');
    await page.getByRole('region', { name: 'Tags without a project' }).getByRole('button', { name: 'New tag' }).click();
    await page.getByRole('dialog').getByLabel('Name').fill('Newsletter');
    await page.getByRole('dialog').getByRole('button', { name: 'Save' }).click();
    await expect(page.getByRole('region', { name: 'Tags without a project' }).getByText('Newsletter', { exact: true })).toBeVisible();

    await page.goto('/customers');
    await page.getByRole('checkbox', { name: 'Select Broadcast Anna' }).click();
    await page.getByRole('checkbox', { name: 'Select Broadcast Bo' }).click();
    await page.getByRole('button', { name: 'Add tag' }).click();
    await page.getByPlaceholder('Find or create a tag…').fill('Newsletter');
    await page.getByRole('option', { name: 'Newsletter' }).click();
    await expect(page.getByText('2 selected')).not.toBeVisible();

    // Filtered to the tag, the list offers to send to the group: a new
    // broadcast with its picker open on the same list, filtered the same way.
    await page.getByRole('button', { name: 'Filter by tag' }).click();
    await page.getByPlaceholder('Find or create a tag…').fill('Newsletter');
    await page.getByRole('option', { name: 'Newsletter' }).click();
    await page.getByRole('link', { name: 'Send to group' }).click();
    await page.waitForURL(/\/inbox\/broadcasts\/new\?audience=customers&tag=\d+/);
    const picker = page.getByRole('dialog', { name: 'Add recipients' });
    await expect(picker.getByText('2 shown')).toBeVisible();

    // A search narrows the list; what is picked stays picked.
    await picker.getByRole('textbox', { name: 'Search…' }).fill('Anna');
    await picker.getByRole('checkbox', { name: 'Pick Broadcast Anna' }).click();
    await picker.getByRole('textbox', { name: 'Search…' }).fill('');
    await picker.getByRole('checkbox', { name: 'Pick all shown' }).click();
    await picker.getByRole('button', { name: 'Add 2' }).click();
    // Nothing is saved yet.
    await expect(page).toHaveURL(/\/inbox\/broadcasts\/new/);
    await expect(page.getByRole('heading', { name: '2 recipients' })).toBeVisible();

    // One taken off before sending.
    await page.getByRole('button', { name: 'Remove Broadcast Bo' }).click();
    await expect(page.getByRole('heading', { name: '1 recipient' })).toBeVisible();

    // Customers only, so nothing about a sag can be put in the message.
    await expect(page.getByRole('button', { name: '{navn}' })).toBeVisible();
    await expect(page.getByRole('button', { name: '{sag}' })).toBeHidden();

    // A sag added to the same list: customers and sager mix.
    await page.getByRole('button', { name: 'Add recipients' }).click();
    await picker.getByRole('tab', { name: 'Cases' }).click();
    await picker.getByRole('checkbox', { name: 'Pick 2001 · Leaking roof' }).click();
    await picker.getByRole('button', { name: 'Add 1' }).click();
    await expect(page.getByRole('heading', { name: '2 recipients' })).toBeVisible();

    await expect(page.getByRole('button', { name: '{sag}' })).toBeVisible();

    // A placeholder goes where the cursor last was: here the subject.
    await page.getByLabel('Subject').fill('Hi ');
    await page.getByRole('button', { name: '{navn}' }).click();
    await expect(page.getByLabel('Subject')).toHaveValue('Hi {navn}');

    // {sag} without a fallback would leave Anna, who is about no sag, a gap.
    await page.getByLabel('Subject').fill('Spring service');
    await page.getByRole('textbox', { name: 'Message' }).fill('Hello {navn}, about {sag}.');
    await page.getByRole('button', { name: 'Send to 2' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Send' }).click();
    await expect(page.getByText(/so give \{sag\} a fallback/)).toBeVisible();

    await page.getByRole('textbox', { name: 'Message' }).fill('Hello {navn}, about {sag|your home}.');
    await page.getByRole('button', { name: 'Send to 2' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Send' }).click();

    await page.waitForURL(/\/inbox\/broadcasts\/\d+$/);
    await expect(page.getByRole('heading', { name: 'Spring service', level: 1 })).toBeVisible();
    await expect(page.getByText('Sent', { exact: true }).first()).toBeVisible();

    // Into Anna's conversation: the email, marked as part of the broadcast.
    await page.getByRole('link', { name: /Broadcast Anna/ }).click();
    await page.waitForURL(/\/inbox\/\d+/);
    await expect(conversation(page).getByRole('link', { name: 'Broadcast: Spring service' })).toBeVisible();
    await expect(conversation(page).getByText('Hello Broadcast Anna, about your home.')).toBeVisible();

    // Listed with its count under Broadcasts in the sidebar.
    await page.getByRole('list', { name: 'Inbox views' }).getByRole('link', { name: 'Broadcasts' }).click();
    const row = page.locator('table tbody tr').filter({ hasText: 'Spring service' });
    await expect(row.getByRole('link', { name: /Spring service/ })).toBeVisible();
    // Subject, sent, recipients.
    await expect(row.getByRole('cell').nth(2)).toHaveText('2');
});

test('leaving a new broadcast asks whether to keep it as a draft', async ({ page }) => {
    const views = page.getByRole('list', { name: 'Inbox views' });
    const leave = page.getByRole('dialog', { name: 'Save as a draft?' });

    await page.goto('/inbox/broadcasts/new');
    await addRecipient(page, 'Broadcast Bo');
    await page.getByLabel('Subject').fill('Half written');

    await views.getByRole('link', { name: 'Broadcasts' }).click();
    await leave.getByRole('button', { name: 'Stay here' }).click();
    await expect(page.getByLabel('Subject')).toHaveValue('Half written');

    await views.getByRole('link', { name: 'Broadcasts' }).click();
    await leave.getByRole('button', { name: 'Save draft' }).click();
    await expect(page).toHaveURL(/\/inbox\/broadcasts$/);
    await page.getByRole('link', { name: /Half written/ }).click();

    // Saved and untouched, the draft lets go without asking.
    await expect(page.getByLabel('Subject')).toHaveValue('Half written');
    await views.getByRole('link', { name: 'Broadcasts' }).click();
    await expect(page).toHaveURL(/\/inbox\/broadcasts$/);

    // Changed, it asks; leaving without saving keeps the draft as it was.
    await page.getByRole('link', { name: /Half written/ }).click();
    await page.getByLabel('Subject').fill('Something else');
    await views.getByRole('link', { name: 'Broadcasts' }).click();
    await leave.getByRole('button', { name: 'Leave without saving' }).click();
    await expect(page.getByRole('link', { name: /Half written/ })).toBeVisible();
});

test('a draft is deleted from its row in the list; a sent one cannot be', async ({ page }) => {
    await page.goto('/inbox/broadcasts/new');
    await addRecipient(page, 'Broadcast Anna');
    await page.getByRole('button', { name: 'Save draft' }).click();
    await page.waitForURL(/\/inbox\/broadcasts\/\d+$/);

    await page.goto('/inbox/broadcasts');
    await page.getByRole('button', { name: 'Actions for Spring service' }).click();
    await expect(page.getByRole('menuitem', { name: 'Open' })).toBeVisible();
    await expect(page.getByRole('menuitem', { name: 'Delete' })).toBeHidden();
    await page.keyboard.press('Escape');

    await page.getByRole('button', { name: 'Actions for Untitled' }).click();
    await page.getByRole('menuitem', { name: 'Delete' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click();

    await expect(page.getByRole('button', { name: 'Actions for Untitled' })).toBeHidden();
    // The click in the menu did not open the row.
    await expect(page).toHaveURL(/\/inbox\/broadcasts$/);
});
