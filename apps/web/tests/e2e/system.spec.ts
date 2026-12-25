import { expect, test, type APIRequestContext, type Page } from '@playwright/test';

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

/** Waits for the worker to deliver an email, then returns its first link. */
async function linkSentTo(request: APIRequestContext, address: string) {
  let id = '';
  await expect
    .poll(
      async () => {
        const found = await request.get(`${MAIL}/api/v1/search?query=to:${address}`);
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

test('register, set up, invite, join and reset a password', async ({ page, browser }, testInfo) => {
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
  await expect(page.getByRole('heading', { name: 'Harbour Homes' })).toBeVisible();
  await expect(page.getByTestId('count-Members')).toHaveText('1');

  await go(page, 'Company settings');
  await page.getByLabel('Branch name').fill('Ikeja');
  await page.getByRole('button', { name: 'Add branch' }).click();
  await expect(page.getByRole('listitem').filter({ hasText: 'Ikeja' })).toBeVisible();
  await expectNoSidewaysScroll(page);
  await shot('settings');

  await go(page, 'Team');
  await page.getByLabel('Email').fill(colleague);
  await page.getByRole('checkbox', { name: 'Accountant' }).check();
  await page.getByRole('button', { name: 'Send invitation' }).click();
  await expect(page.getByRole('cell', { name: colleague })).toBeVisible();
  await expectNoSidewaysScroll(page);
  await shot('team');

  const invitee = await browser.newContext();
  const joining = await invitee.newPage();
  await joining.goto(await linkSentTo(page.request, colleague));
  await joining.getByLabel('Your name').fill('Bola Accountant');
  await joining.getByLabel('Password', { exact: true }).fill(PASSWORD);
  await joining.getByLabel('Confirm password').fill(PASSWORD);
  await joining.getByRole('button', { name: 'Accept invitation' }).click();
  await expect(joining.getByRole('heading', { name: 'Harbour Homes' })).toBeVisible();
  // An accountant has no team access.
  await openMenu(joining);
  await expect(joining.getByRole('link', { name: 'Team' })).toHaveCount(0);
  await invitee.close();

  await openMenu(page);
  await page.getByRole('button', { name: 'Sign out' }).click();
  await page.getByRole('link', { name: 'Forgot your password?' }).click();
  // Wait for the new page, so the next fill cannot land in the old form.
  await expect(page.getByRole('heading', { name: 'Forgot your password?' })).toBeVisible();
  await page.getByLabel('Email').fill(owner);
  await page.getByRole('button', { name: 'Send reset link' }).click();
  await expect(page.getByText('reset link is on its way')).toBeVisible();
  await page.goto(await linkSentTo(page.request, owner));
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
  await expect(page.getByRole('heading', { name: 'Harbour Homes' })).toBeVisible();
  await shot('overview');
});

test('unknown addresses show the not-found page', async ({ page }) => {
  await page.goto('/nothing-here');
  await expect(page.getByRole('heading', { name: 'Page not found' })).toBeVisible();
});
