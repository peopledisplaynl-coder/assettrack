import { test, expect } from '@playwright/test';
import { login } from './helpers.js';

test('pages fit a phone screen', async ({ page }) => {
  await login(page);
  const wide = [];
  for (const path of ['/dashboard.php', '/modules/assets/index.php', '/modules/assets/view.php?id=1', '/modules/assets/edit.php?id=1',
    '/modules/assets/import.php', '/modules/kb/index.php', '/modules/kb/article.php?id=1', '/modules/kb/article_edit.php?id=1',
    '/modules/kb/categories.php', '/modules/reports/index.php', '/modules/reports/generate.php?type=warranty', '/modules/users/index.php', '/modules/users/edit.php?id=2',
    '/modules/settings/index.php', '/modules/settings/appearance.php', '/modules/settings/asset_types.php', '/modules/settings/custom_fields.php',
    '/modules/settings/lists.php', '/modules/settings/system.php', '/modules/settings/locations.php?action=organisations',
    '/modules/settings/locations.php?action=locations', '/modules/settings/locations.php?action=rooms', '/modules/settings/backup.php', '/modules/settings/reminders.php',
    '/modules/labels/', '/modules/labels/stick.php', '/modules/inventory/', '/modules/inventory/round.php?id=1', '/modules/settings/service.php',
    '/modules/loans/', '/modules/loans/loan.php?asset=1', '/modules/loans/return.php?id=2', '/modules/loans/receipt.php?id=2',
    '/modules/issues/', '/modules/issues/issue.php?id=1', '/modules/issues/report.php?id=1']) {
    await page.goto(path);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    if (overflow > 2) wide.push(`${path}: ${overflow}`);
  }
  expect(wide).toEqual([]);
});
