import { expect, test, type Page } from '@playwright/test';

async function expectNoSidewaysScroll(page: Page) {
  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
  );
  expect(overflow).toBeLessThanOrEqual(0);
}

test('status page shows live results from every service', async ({ page }) => {
  await page.goto('/');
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

test('unknown addresses show the not-found page', async ({ page }) => {
  await page.goto('/nothing-here');
  await expect(page.getByRole('heading', { name: 'Page not found' })).toBeVisible();
});
