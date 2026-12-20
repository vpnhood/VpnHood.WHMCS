# Browser (e2e) tooling — dev WHMCS

Playwright-driven scripts against the dev WHMCS, which `<Vh root>/.user/whmcs/dev.env` names
(`lib/dev-server.mjs` reads it). Two kinds live here:

- **Visual prep scripts** (`*-configure.mjs`) — open a headed browser, drive the admin
  UI up to a point, then **stop and leave the browser open** so a human reviews and
  confirms (they never click Save themselves).
- **Automated e2e tests** (`*.spec.mjs`, run through `run-e2e.sh`) — the checkout
  warning (`cart-notice`), reseller CSV delivery (`reseller-csv`), a single code shown in
  groups of four, left to right (`single-code`), and the email
  verification checkout hold, twice: `verify-checkout` (a held client — fresh,
  unconfirmed, one unpaid order, created by the state driver — signs in and finds the
  confirmation page naming the waiting invoice, with the invoice itself gated) and
  `verify-checkout-cart` (a new customer registers at checkout through the real cart, is
  held, confirms the address through the mailed link and finds the invoice open). The
  hook that does the holding is covered by `tests/integration/verify-checkout.test.sh`.
  `refund` refunds two paid keys in full through the admin Refund form: Reverse Payment
  unticked keeps the key enabled and the service Active, ticked ends both. It signs in to the
  admin area with `adminUser`/`adminPassword`. `ticket-ip` opens a ticket from the client area
  with Clear Ticket IP Addresses off (WHMCS keeps the IP and shows it) and on (none kept, none
  shown). `restricted-group` opens a restricted product group's page as a visitor, a customer and a
  reseller, and asks WHMCS's feeds for its products; it sets the two restriction settings for its run
  and puts them back. `product-settings` opens each store product's Module Settings, finds every saved id
  selected, and saves one as it stands to see nothing change.

  A cart test must order a product whose group leaves at least one payment method, since
  WHMCS refuses an order whose product group disables every gateway.

## Setup

```bash
cd tests/e2e
npm install
```

Admin credentials go in the secrets file `<Vh root>/.user/whmcs/dev.env` names (outside the
repo, like the SSH key):

```json
{ "adminUser": "…", "adminPassword": "…" }
```

Env overrides: `WHMCS_ADMIN_USER`, `WHMCS_ADMIN_PASSWORD`, `WHMCS_DEV_URL`.

## Scripts

| Command | What it does |
| --- | --- |
| `node hub-admin-configure.mjs` | Log in → Addon Modules → activate **VpnHood! Partner Hub** if needed → open Configure → uncheck *Require IP Allowlist*, fill *Order Payment Gateway* (`HUB_ORDER_GATEWAY`, default `banktransfer`), check *Full Administrator* → **waits without saving**; after you click *Save Changes* it asserts the WHMCS **“Changes Saved Successfully”** banner and prints PASS. |

**Pass criterion for admin saves:** WHMCS shows a “Changes Saved Successfully”
banner at the top of the page after a successful save — assert that banner in
any admin-side e2e check.

Deploy first (`scripts/deploy-dev.sh hub`) so the admin UI reflects the working tree.
