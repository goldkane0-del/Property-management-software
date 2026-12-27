import { expect, test, type APIRequestContext, type Page } from '@playwright/test';
import { createHmac } from 'node:crypto';

const MAIL = process.env.MAIL_URL ?? 'http://localhost:8025';
const PASSWORD = 'correct horse battery';

async function expectNoSidewaysScroll(page: Page) {
  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
  );
  expect(overflow).toBeLessThanOrEqual(0);
}

async function openMenu(page: Page) {
  const menu = page.getByRole('button', { name: 'Menu' });
  if (await menu.isVisible()) {
    await menu.focus();
    await page.keyboard.press('Enter');
  }
}

async function go(page: Page, link: string) {
  await openMenu(page);
  await page.getByRole('link', { name: link, exact: true }).click();
}

/** What an authenticator app would show for this key now. */
function authenticatorCode(secret: string) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  const bits = [...secret].map((c) => alphabet.indexOf(c).toString(2).padStart(5, '0')).join('');
  const key = Buffer.from(bits.match(/.{8}/g)!.map((byte) => parseInt(byte, 2)));
  const step = Buffer.alloc(8);
  step.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30_000)));
  const hash = createHmac('sha1', key).update(step).digest();
  const number = hash.readUInt32BE(hash[19]! & 0x0f) & 0x7fffffff;
  return String(number % 1_000_000).padStart(6, '0');
}

/** Finance roles must do this before the company opens. Returns one recovery code. */
async function turnOnTwoSteps(page: Page, password: string) {
  await expect(page.getByRole('heading', { name: 'Two-step sign-in' })).toBeVisible();
  await page.getByLabel('Password').fill(password);
  await page.getByRole('button', { name: 'Set up two-step sign-in' }).click();
  const secret = await page.getByTestId('mfa-secret').innerText();
  await page.getByLabel('6-digit code').fill(authenticatorCode(secret));
  await page.getByRole('button', { name: 'Verify' }).click();
  return page.getByTestId('recovery-code').first().innerText();
}

/** Waits for the worker to deliver an email, then returns its first link. */
async function linkSentTo(request: APIRequestContext, address: string, subject: string) {
  let id = '';
  await expect
    .poll(
      async () => {
        const query = encodeURIComponent(`to:${address} subject:"${subject}"`);
        const found = await request.get(`${MAIL}/api/v1/search?query=${query}`);
        id = ((await found.json()) as { messages: { ID: string }[] }).messages[0]?.ID ?? '';
        return id;
      },
      { timeout: 30_000 },
    )
    .not.toBe('');
  const message = (await (await request.get(`${MAIL}/api/v1/message/${id}`)).json()) as {
    HTML: string;
  };
  const link = /href="(http[^"]+#[^"]+)"/.exec(message.HTML)?.[1];
  expect(link).toBeTruthy();
  return link!.replaceAll('&amp;', '&');
}

test('status page shows live results from every service', async ({ page }) => {
  await page.goto('/status');
  for (const service of ['database', 'redis', 'queue', 'scheduler', 'storage']) {
    await expect(page.getByTestId(`check-${service}`)).toHaveText('Working');
  }
  await expectNoSidewaysScroll(page);
});

test('gallery dialog and form work from the keyboard', async ({ page }) => {
  await page.goto('/gallery');
  await expect(page.getByRole('heading', { name: 'Component gallery' })).toBeVisible();

  await page.getByRole('button', { name: 'Open dialog' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog')).toBeHidden();

  await page.getByRole('button', { name: 'Check form' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByText('Enter a name.')).toBeVisible();
  await expectNoSidewaysScroll(page);
});

test('register, verify, invite, join, reset a password and use two steps', async ({
  page,
  browser,
}, testInfo) => {
  const run = `${testInfo.project.name}-${testInfo.retry}-${Date.now()}`;
  const owner = `owner-${run}@example.test`;
  const colleague = `colleague-${run}@example.test`;
  const shot = (name: string) =>
    page.screenshot({
      path: `screenshots/${name}-${testInfo.project.name}.png`,
      fullPage: true,
    });

  await page.goto('/');
  await expect(page.getByRole('heading', { name: 'Sign in' })).toBeVisible();
  await page.getByRole('link', { name: 'Register a company' }).click();
  // Wait for the new page, so the next fill cannot land in the old form.
  await expect(page.getByRole('heading', { name: 'Create your company account' })).toBeVisible();
  await page.getByLabel('Company name').fill('Harbour Homes');
  await page.getByLabel('Your name').fill('Ada Owner');
  await page.getByLabel('Email').fill(owner);
  await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
  await page.getByLabel('Confirm password').fill(PASSWORD);
  await page.getByRole('button', { name: 'Create account' }).click();
  const recovery = await turnOnTwoSteps(page, PASSWORD);
  await expectNoSidewaysScroll(page);
  await shot('security');
  await go(page, 'Overview');
  await page.getByRole('link', { name: 'Finish guided setup' }).click();
  await expect(page.getByRole('heading', { name: 'Get your company ready' })).toBeVisible();
  await page.getByLabel('Legal entity name').fill('Harbour Homes Ltd');
  await page.getByLabel('Country').fill('NG');
  await page.getByLabel('Currency').fill('NGN');
  await page.getByRole('button', { name: 'Next' }).click();
  await page.getByLabel('Branch name').fill('Head office');
  await expectNoSidewaysScroll(page);
  await shot('onboarding');
  await page.getByRole('button', { name: 'Finish setup' }).click();
  await expect(page.getByRole('heading', { name: 'Harbour Homes' })).toBeVisible();
  await expect(page.getByTestId('count-Members')).toHaveText('1');

  await page.goto(await linkSentTo(page.request, owner, 'Confirm your email address'));
  await page.getByRole('button', { name: 'Confirm email address' }).click();
  await page.getByRole('link', { name: 'Continue' }).click();
  await expect(page.getByRole('heading', { name: 'Harbour Homes' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Send the link again' })).toHaveCount(0);

  await go(page, 'Properties');
  await page.getByRole('button', { name: 'Add property' }).click();
  const form = page.getByRole('dialog');
  await form.getByLabel('Property name').fill('Marina Court');
  await form.getByLabel('Street address').fill('1 Marina Road');
  await form.getByLabel('City').fill('Lagos');
  await form.getByRole('button', { name: 'Save' }).click();
  await page.getByRole('link', { name: 'Marina Court' }).click();
  await page.getByRole('button', { name: 'Add unit' }).click();
  await form.getByLabel('Unit number').fill('A1');
  await form.getByLabel('Unit type').fill('Flat');
  await form.getByRole('button', { name: 'Save' }).click();
  await expect(page.getByRole('cell', { name: 'A1' })).toBeVisible();
  await expectNoSidewaysScroll(page);
  await page.getByRole('button', { name: 'Upload document' }).click();
  await form.getByLabel('File').setInputFiles({
    name: 'deed.pdf',
    mimeType: 'application/pdf',
    buffer: Buffer.from('%PDF-1.4\ndeed\n%%EOF\n'),
  });
  await form.getByLabel('Title').fill('Title deed');
  await form.getByRole('button', { name: 'Save' }).click();
  const deed = page.getByRole('row').filter({ hasText: 'Title deed' });
  await expect(deed).toContainText('deed.pdf');
  const downloading = page.waitForEvent('download');
  await deed.getByRole('button', { name: 'Download' }).click();
  expect((await downloading).suggestedFilename()).toBe('deed.pdf');
  await expectNoSidewaysScroll(page);
  await page.getByLabel('Photo', { exact: true }).setInputFiles({
    name: 'front.png',
    mimeType: 'image/png',
    buffer: Buffer.from(
      'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
      'base64',
    ),
  });
  await page.getByLabel('Caption').fill('Front view');
  await page.getByRole('button', { name: 'Upload photo' }).click();
  await expect(page.getByRole('img', { name: 'Front view' })).toBeVisible();
  await page.getByLabel('Value (NGN)').fill('2500000');
  await page.getByLabel('Valuation date').fill('2026-01-31');
  await page.getByRole('button', { name: 'Add valuation' }).click();
  await expect(page.getByText('2,500,000.00')).toBeVisible();
  await expectNoSidewaysScroll(page);
  await shot('property');

  await go(page, 'Owners');
  await page.getByRole('button', { name: 'Add owner' }).click();
  await form.getByLabel('Full name').fill('Chidi Owner');
  await form.getByRole('button', { name: 'Save' }).click();
  await expect(page.getByRole('link', { name: 'Chidi Owner' })).toBeVisible();

  await go(page, 'Properties');
  await page.getByRole('link', { name: 'Marina Court' }).click();
  await page.getByRole('button', { name: 'Add share' }).click();
  await form.getByLabel('Share (%)').fill('100');
  await form.getByLabel('Start date').fill('2026-01-01');
  await form.getByRole('button', { name: 'Save' }).click();
  await expect(page.getByTestId('structure')).toContainText('one owner');
  await expectNoSidewaysScroll(page);

  await go(page, 'Tenants');
  await page.getByRole('button', { name: 'Add tenant' }).click();
  await form.getByLabel('Full name').fill('Tola Tenant');
  await form.getByRole('button', { name: 'Save' }).click();
  await expect(page.getByRole('link', { name: 'Tola Tenant' })).toBeVisible();

  await go(page, 'Applications');
  await page.getByRole('button', { name: 'New application' }).click();
  await form.getByLabel('Property').selectOption({ label: 'Marina Court' });
  await form.getByLabel('Applicant').selectOption({ label: 'Tola Tenant' });
  await form.getByRole('button', { name: 'Save' }).click();
  await page.getByRole('checkbox', { name: 'agreed to be screened' }).check();
  await page.getByRole('button', { name: 'Run screening' }).click();
  await expect(page.getByText('Test only.')).toBeVisible();
  await page.getByRole('button', { name: 'Approve' }).click();
  await expect(page.getByText('No applications.')).toBeVisible();
  await expectNoSidewaysScroll(page);
  await shot('applications');

  await go(page, 'Leases');
  await page.getByRole('button', { name: 'New lease' }).click();
  await form.getByLabel('Property').selectOption({ label: 'Marina Court' });
  await form.getByLabel('Primary tenant').selectOption({ label: 'Tola Tenant' });
  await form.getByLabel('Lease start').fill('2026-01-01');
  await form.getByLabel('Rent (NGN)').fill('100,000');
  await form.getByRole('button', { name: 'Save' }).click();
  await expect(page.getByTestId('lease-state')).toHaveText('Draft');
  await page.getByRole('button', { name: 'Activate lease' }).click();
  await expect(page.getByTestId('lease-state')).toHaveText('Active');
  await page.getByRole('button', { name: 'Request signatures' }).click();
  await expect(page.getByText('nothing was sent')).toBeVisible();
  await expectNoSidewaysScroll(page);
  await shot('lease');

  await go(page, 'Portfolios');
  await page.getByRole('button', { name: 'Add portfolio' }).click();
  await form.getByLabel('Portfolio name').fill('Island');
  await form.getByRole('button', { name: 'Save' }).click();
  await page.getByRole('button', { name: 'Choose properties' }).click();
  await form.getByRole('checkbox', { name: 'Marina Court' }).check();
  await form.getByRole('button', { name: 'Save' }).click();
  await expect(page.getByRole('row').filter({ hasText: 'Island' })).toContainText('1 / 1');
  await expectNoSidewaysScroll(page);

  await go(page, 'Company settings');
  await page.getByLabel('Branch name').fill('Ikeja');
  await page.getByRole('button', { name: 'Add branch' }).click();
  await expect(page.getByRole('listitem').filter({ hasText: 'Ikeja' })).toBeVisible();
  await expectNoSidewaysScroll(page);
  await shot('settings');

  await go(page, 'Team');
  await page.getByRole('button', { name: 'Add role' }).click();
  const dialog = page.getByRole('dialog');
  await dialog.getByLabel('Role name').fill('Bookkeeper');
  await dialog.getByRole('checkbox', { name: 'View activity' }).check();
  await dialog.getByRole('button', { name: 'Save' }).click();
  await expect(page.getByRole('cell', { name: 'Bookkeeper' })).toBeVisible();
  await page.getByLabel('Email').fill(colleague);
  await page.getByRole('checkbox', { name: 'Accountant' }).check();
  await page.getByRole('checkbox', { name: 'Bookkeeper' }).check();
  await page.getByRole('button', { name: 'Send invitation' }).click();
  await expect(page.getByRole('cell', { name: colleague })).toBeVisible();
  await expectNoSidewaysScroll(page);
  await shot('team');

  const invitee = await browser.newContext();
  const joining = await invitee.newPage();
  await joining.goto(await linkSentTo(page.request, colleague, 'Invitation to join'));
  await joining.getByLabel('Your name').fill('Bola Accountant');
  await joining.getByLabel('Password', { exact: true }).fill(PASSWORD);
  await joining.getByLabel('Confirm password').fill(PASSWORD);
  await joining.getByRole('button', { name: 'Accept invitation' }).click();
  await turnOnTwoSteps(joining, PASSWORD);
  await go(joining, 'Overview');
  await expect(joining.getByRole('heading', { name: 'Harbour Homes' })).toBeVisible();
  // An accountant has no team access.
  await openMenu(joining);
  await expect(joining.getByRole('link', { name: 'Team' })).toHaveCount(0);
  // The custom role adds exactly its own permission.
  await expect(joining.getByRole('link', { name: 'Activity' })).toBeVisible();

  // The accountant sets up the books, posts an entry and reverses it.
  await joining.getByRole('link', { name: 'Accounting' }).click();
  await joining.getByRole('button', { name: 'Set up books' }).click();
  await joining.getByRole('button', { name: 'New entry' }).click();
  const entry = joining.getByRole('dialog');
  await entry.getByLabel('Description').fill('Opening capital');
  const first = entry.getByRole('group', { name: 'Line 1' });
  await first.getByLabel('Account').selectOption({ label: '1010 Operating bank' });
  await first.getByLabel('Amount').fill('2500');
  const second = entry.getByRole('group', { name: 'Line 2' });
  await second.getByLabel('Account').selectOption({ label: '3000 Retained earnings' });
  await second.getByLabel('Amount').fill('2500');
  await entry.getByRole('button', { name: 'Post entry' }).click();
  await expect(joining.getByText('JE-000001')).toBeVisible();
  await expectNoSidewaysScroll(joining);
  await joining.getByRole('button', { name: 'Reverse entry' }).click();
  await entry.getByLabel('Reason').fill('Entered twice');
  await entry.getByRole('button', { name: 'Reverse entry' }).click();
  await expect(joining.getByText('JE-000002')).toBeVisible();
  for (const view of ['Accounts', 'Periods', 'Rates and tax', 'Posting setup']) {
    await joining.getByRole('button', { name: view, exact: true }).click();
    await expectNoSidewaysScroll(joining);
  }

  // They bill the lease, then record the rent received.
  await go(joining, 'Billing');
  await joining.getByRole('button', { name: 'Run billing' }).click();
  await expect(
    joining.getByRole('status').filter({ hasText: 'Invoices created: 1' }),
  ).toBeVisible();
  await joining.getByRole('button', { name: 'Record payment' }).click();
  await entry.getByLabel('Lease').selectOption({ index: 1 });
  await entry.getByLabel('Amount').fill('100000');
  await entry.getByRole('button', { name: 'Record payment' }).click();
  await expect(joining.getByText(/Settled/)).toBeVisible();
  await joining.getByRole('button', { name: 'Payments', exact: true }).click();
  await expect(joining.getByText(/RCT-000001/)).toBeVisible();
  await expectNoSidewaysScroll(joining);
  await invitee.close();

  await page.reload();
  const row = page.getByRole('row').filter({ hasText: colleague });
  await row.getByRole('button', { name: 'Profile' }).click();
  await dialog.getByLabel('Job title').fill('Senior accountant');
  await dialog.getByLabel('Branch').selectOption({ label: 'Ikeja' });
  await dialog.getByRole('button', { name: 'Save' }).click();
  await expect(row).toContainText('Senior accountant · Ikeja');

  await page.getByRole('button', { name: 'Add team' }).click();
  await dialog.getByLabel('Team name').fill('Finance');
  await dialog.getByRole('checkbox', { name: 'Bola Accountant' }).check();
  await dialog.getByRole('button', { name: 'Save' }).click();
  await expect(page.getByRole('row').filter({ hasText: 'Finance' })).toContainText(
    'Bola Accountant',
  );
  await expectNoSidewaysScroll(page);

  await openMenu(page);
  await page.getByRole('button', { name: 'Sign out' }).click();
  await page.getByRole('link', { name: 'Forgot your password?' }).click();
  // Wait for the new page, so the next fill cannot land in the old form.
  await expect(page.getByRole('heading', { name: 'Forgot your password?' })).toBeVisible();
  await page.getByLabel('Email').fill(owner);
  await page.getByRole('button', { name: 'Send reset link' }).click();
  await expect(page.getByText('reset link is on its way')).toBeVisible();
  await page.goto(await linkSentTo(page.request, owner, 'Reset'));
  await page.getByLabel('New password').fill('a brand new password');
  await page.getByLabel('Confirm password').fill('a brand new password');
  await page.getByRole('button', { name: 'Save password' }).click();
  await expect(page.getByText('Password saved')).toBeVisible();
  await page.getByRole('link', { name: 'Sign in' }).click();
  // Wait for the new page, so the next fill cannot land in the old form.
  await expect(page.getByRole('heading', { name: 'Sign in' })).toBeVisible();
  await page.getByLabel('Email').fill(owner);
  await page.getByLabel('Password').fill('a brand new password');
  await page.getByRole('button', { name: 'Sign in' }).click();
  await page.getByRole('button', { name: 'Use a recovery code' }).click();
  await page.getByLabel('Recovery code').fill(recovery);
  await page.getByRole('button', { name: 'Verify' }).click();
  await expect(page.getByRole('heading', { name: 'Harbour Homes' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Set up your company' })).toBeVisible();
  await expect(page.getByTestId('step-branch')).toContainText('Done');
  await expect(page.getByTestId('step-mfa')).toContainText('Done');
  await shot('overview');
});

test('unknown addresses show the not-found page', async ({ page }) => {
  await page.goto('/nothing-here');
  await expect(page.getByRole('heading', { name: 'Page not found' })).toBeVisible();
});
