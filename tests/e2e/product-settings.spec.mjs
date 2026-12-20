// A store product's Module Settings show what it has saved, and a save leaves it as it was. WHMCS selects an option by
// its key and shows the first one where none matches, so an id the access manager lists in another form than the one
// saved would change what the product sells, with no word of it.
import { test, expect } from '@playwright/test';
import { setState } from './lib/state.mjs';
import { adminLogin } from './lib/admin-login.mjs';

const ID_OPTIONS = [1, 3, 5, 6]; // the farm, the profile, the group and the brand

/** Opens a product's Module Settings; WHMCS asks for the admin's password once on the way to its configuration. */
async function openModuleSettings(page, productId) {
  await page.goto(`/admin/configproducts.php?action=edit&id=${productId}`);
  const confirm = page.getByRole('button', { name: 'Confirm Password' });
  if (await confirm.isVisible()) {
    await page.locator('input[type="password"]').first().fill(process.env.E2E_ADMIN_PASSWORD);
    await Promise.all([page.waitForLoadState('domcontentloaded'), confirm.click()]);
  }
  await page.locator('a[data-toggle="tab"], a[role="tab"]').filter({ hasText: /^\s*Module Settings\s*$/ }).first().click();
  await expect(page.locator('select[name="packageconfigoption[3]"]')).toBeVisible({ timeout: 30_000 });
}

test('a store product keeps its saved ids', async ({ page }) => {
  const products = setState('store-products');
  expect(products.length).toBeGreaterThan(0);
  await adminLogin(page);
  for (const product of products) {
    await openModuleSettings(page, product.id);
    const select = option => page.locator(`select[name="packageconfigoption[${option}]"]`);
    for (const option of ID_OPTIONS) {
      const saved = product[`configoption${option}`];
      // an empty group is None, whose key is 0
      await expect(select(option), `product ${product.id}, option ${option}`).toHaveValue(saved === '' && option === 5 ? '0' : saved);
      await expect(select(option).locator('option:checked')).not.toHaveText(/unavailable/);
    }
    if (process.env.E2E_SHOTS) await page.screenshot({ path: `${process.env.E2E_SHOTS}/product-${product.id}.png` });
  }

  // saved as it stands, the first one sells the same
  await openModuleSettings(page, products[0].id);
  await Promise.all([
    page.waitForLoadState('domcontentloaded'),
    page.locator('input[type="submit"][value="Save Changes"], button[type="submit"]:has-text("Save Changes")').first().click()
  ]);
  await expect(page.getByText('Changes Saved Successfully').first()).toBeVisible({ timeout: 30_000 });
  expect(setState('store-products').find(x => x.id === products[0].id)).toEqual(products[0]);
});
