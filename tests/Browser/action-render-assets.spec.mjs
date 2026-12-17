import { test, expect } from '@playwright/test';
import { login } from './helpers.mjs';

const sidebarStyles = 'link[rel="stylesheet"][href*="/sidebar.css"]';

test('keeps sidebar assets when a failed save renders the page again', async ({ page }) => {
  await login(page);
  await page.goto('/admin/settings/sites/1');
  await expect(page.locator(sidebarStyles)).toHaveCount(1);

  await page.locator('input#name').fill('');
  await page.locator('#main-form button[type="submit"]').first().click();
  await page.waitForLoadState('load');

  await expect(page.locator('#name-errors, ul.errors').first()).toBeVisible();
  await expect(page.locator(sidebarStyles)).toHaveCount(1);
});
