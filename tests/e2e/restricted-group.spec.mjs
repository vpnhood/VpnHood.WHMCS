// A restricted product group (VpnHood! MANAGER Configuration) is for the allowed client groups
// alone: its page and its products' feeds show nobody else a name or a price
// (includes/hooks/vpnhoodstore-restrict-user-group-products.php).
import { test, expect } from '@playwright/test';
import { setState } from './lib/state.mjs';
import { E2E_EMAIL, login } from './lib/login.mjs';

test.describe.configure({ mode: 'serial' });

let group;      // the restricted group
let product;    // a product in it
let open;       // a product anyone may see, and its group's slug

test.beforeAll(() => {
  setState('clean');
  ({ group, product, public: open } = setState('restrict-group'));
});
test.afterAll(() => { setState('clean'); }); // puts the settings and the client's group back

/** Every way WHMCS lets a visitor name the group's page. */
const addresses = () => [
  `/store/${group.slug}`,
  `/store/${group.slug.toUpperCase()}`,
  `/index.php?rp=/store/${group.slug}`,
  `/index.php/store/${group.slug}`,
  `/cart.php?gid=${group.id}`
];

test('a visitor is asked to sign in and sees no product', async ({ page }) => {
  for (const address of addresses()) {
    await page.goto(address);
    await expect(page, address).toHaveURL(/login/i);
    await expect(page.locator('body'), address).not.toContainText(product.name);
  }
});

test('no redirect on the way carries the page', async ({ request }) => {
  for (const address of addresses()) {
    const response = await request.get(address, { maxRedirects: 0 });
    expect(response.status(), address).toBe(302);
    expect(await response.text(), address).not.toContain(product.name);
  }
});

test("a visitor's cart takes none of its products", async ({ page }) => {
  await page.goto(`/cart.php?a=add&pid=${product.id}`);
  await page.goto('/cart.php?a=view');
  await expect(page.locator('body')).not.toContainText(product.name);
});

test('a customer who is not a reseller goes to the client area', async ({ page }) => {
  await login(page);
  await page.goto(`/store/${group.slug}`);
  await expect(page).toHaveURL(/clientarea/i);
  await expect(page.locator('body')).not.toContainText(product.name);
});

test('a reseller who signs in on the way lands on the page', async ({ page }) => {
  setState('reseller-client on');
  await page.goto(`/store/${group.slug}`);
  await expect(page).toHaveURL(/login/i);
  await page.locator('#inputEmail, input[name="username"]').first().fill(E2E_EMAIL);
  await page.locator('#inputPassword, input[name="password"]').first().fill(process.env.E2E_CLIENT_PASSWORD);
  await Promise.all([
    page.waitForURL(new RegExp(group.slug, 'i'), { timeout: 30_000 }),
    page.locator('#login, button[type="submit"]').first().click()
  ]);
  await expect(page.locator('body')).toContainText(product.name);
});

test('the feeds know none of its products, and still answer for a public one', async ({ request }) => {
  const ask = async (query) => (await request.get(`/feeds/${query}`)).text();
  const unknown = await ask('productsinfo.php?pid=99999999&get=name');

  for (const pid of [product.id, `0${product.id}`, `${product.id}x`, `%20${product.id}`, `${product.id}%00`]) {
    expect(await ask(`productsinfo.php?pid=${pid}&get=name`), pid).toBe(unknown);
    expect(await ask(`productsinfo.php?pid=${pid}&get=price&billingcycle=monthly`), pid).toBe(unknown);
    expect(await ask(`productpricing.php?pid=${pid}&currency=1`), pid).toBe(unknown);
  }
  const posted = await request.post('/feeds/productsinfo.php', { form: { pid: product.id, get: 'name' } });
  expect(await posted.text()).toBe(unknown);

  expect(await ask(`productsinfo.php?pid=${open.id}&get=name`)).toContain(open.name.slice(0, 5));
  expect(await ask(`productpricing.php?pid=${open.id}&currency=1`)).toContain('<form');
});

test('a public group stays open to everyone', async ({ page }) => {
  await page.goto(`/store/${open.slug}`);
  await expect(page).not.toHaveURL(/login/i);
  await expect(page.locator('body')).toContainText(open.name);
});
