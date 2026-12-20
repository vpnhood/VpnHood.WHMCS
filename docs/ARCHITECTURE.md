# VpnHood.WHMCS — Architecture & Developer Guide

Developer-facing documentation for this repository. End-user/admin install steps live
in the per-module `README.md` files; this document explains **how the pieces fit
together and how to extend them**.

## Repositories

There are two repos in this product:

| Repo | Runs on | Contains | Audience |
|------|---------|----------|----------|
| **VpnHood.WHMCS** (this repo) | **our** WHMCS | `vpnhoodstore`, `vpnhoodconfig`, `vpnhoodpartnerhub`, `vpnhoodverify` | internal |
| **VpnHood.WHMCS.Partner** | a **partner's** WHMCS | `vpnhoodpartner` (connector) | external partners |

The connector is a **separate repo** on purpose: it ships to outside parties, must not
contain our access-server internals, and versions independently. See that repo's
`docs/DEVELOPMENT.md`.

## The two integration models

```
Model A (retail):   Our WHMCS ─ vpnhoodstore ─▶ VpnHood Access Server
Model B (wholesale): Partner WHMCS ─ vpnhoodpartner ─▶ Our WHMCS ─ vpnhoodpartnerhub ─ vpnhoodstore ─▶ Access Server
                                                          (paid from partner's native WHMCS credit)
```

Model B reuses Model A's provisioning path — it never re-implements access-server calls.

## Modules in this repo

### `modules/servers/vpnhoodstore/` (server/provisioning)
Provisions VpnHood access tokens directly against the access server. Core pieces:
- `vpnhoodstore.php` — WHMCS lifecycle hooks (`_CreateAccount`, `_Renew`, `_SuspendAccount`,
  `_UnsuspendAccount`, `_TerminateAccount`, `_ClientArea`) and `_ConfigOptions`.
- `lib/ApiService.php` — REST calls to MANAGER (token CRUD, access code, CSV export, lookups). Reads the API key,
  project id and API address from the `vpnhoodconfig` addon settings; an empty address is `https://api.vpnhood.com/api`.
- `lib/Helper.php` — business logic: create/update tokens, renew/suspend, fetch access code/CSV.
  Stores the created token id in the service's `serviceProperties['accessTokenId']`. A
  recurring token expires on the service's `nextduedate` at the time of day its order was
  placed, in UTC (`Helper::expirationTime`), not at the date's midnight: an app store renews at
  the hour of the original purchase. A one-time token has no expiry until first use.
- `lib/AsyncApiClientFactory.php` — cURL client (Bearer auth) singleton.

**Product config options** are stored positionally by WHMCS in `tblproducts.configoptionN`,
in the order `_ConfigOptions` declares them:

| Slot | Field | Notes |
|---|---|---|
| `configoption1` | Server Farm | serverFarmId |
| `configoption2` | Access Token Name | free text |
| `configoption3` | Access Token Profile | accessTokenProfileId |
| `configoption4` | Token Delivery Method | `0` = Normal, `1` = CSV |
| `configoption5` | Access Token Groups | accessTokenGroupId, `0` = None |
| `configoption6` | Brand | Manager brand ID; blank uses the project default |

The profile, group and brand ids are the Manager's GUIDs. Products set up before it gave GUIDs have its older numbers
saved, which it still takes. WHMCS selects a dropdown's option by its key, shows the first option where none matches, and
saves that with the product, so `vpnhoodstore_keepSavedOption` puts a saved number in the place of its GUID in the list,
and lists an id the Manager no longer has as unavailable. Compare such an id only after
`ApiService::currentBrandId` (or its two siblings) has turned it into the id the lists give.

> **Inserting or reordering a field shifts every slot after it.** WHMCS does not migrate
> existing rows, so any product saved under the old layout keeps its old values in the old
> slots and must be re-saved in the admin UI. `configoption4`/`configoption5` were introduced
> by the Token Delivery Method field — before it, the access token group lived in
> `configoption4`. Prefer appending new fields last.

**Delivery mode** is decided by `Helper::isCsvTokenDelivery($deliveryType, $count, $allowQty)` —
the single source of truth, also called by `vpnhoodpartnerhub`. CSV (bulk) applies when the
product is explicitly set to CSV, or implicitly for Scaling Service products (`allowqty` 2)
ordered with more than one unit. Normal delivery stores an `accessTokenId` on the service;
CSV delivery does **not** — bulk keys are read back by `customerId` + `orderId`.

**Reuse contract:** `ApiService` and `Helper` are the reusable provisioning primitives.
`vpnhoodpartnerhub` calls them directly — do not duplicate access-server logic elsewhere.

### `modules/addons/vpnhoodconfig/` (addon)
Global settings store (API Key, Project ID, API Address, reseller restriction settings) in
`tbladdonmodules`. Also drives the product-visibility hook
`includes/hooks/vpnhoodstore-restrict-user-group-products.php`, the refund memory's months and
the ticket-IP option below.

### `includes/hooks/vpnhoodstore-restrict-user-group-products.php` — products for some clients only
The product groups in **Restricted Product Group Names** (VpnHood! MANAGER Configuration) are for the
**Allowed Client Groups** alone, such as resellers. Everyone else sees none of their products or prices:

- the store's menus leave the groups out;
- the cart drops their products (`PreCalculateCartTotals`; see *The cart guard must not fire on a Hub
  order*);
- the groups' pages are closed (`ClientAreaPage`, by the page's `gid`, so every form of the address is
  covered): a visitor gets WHMCS's sign-in, which brings them back to the page, and a customer goes to
  the client area;
- WHMCS's feeds (`feeds/productsinfo.php`, `feeds/productpricing.php`) answer for their products as for
  an unknown id. Feeds run no client-area hook, so this is decided as the file loads.

WHMCS 9's storefront API (`/api/v2/`) also lists products and is not covered: an install that does not
use it should refuse that path. Covered by `tests/e2e/restricted-group.spec.mjs`.

### `includes/hooks/` — the refund hooks
Two `InvoiceRefunded` hooks, which ship with every hub install:

- `vpnhoodstore-refund-terminate.php` — a FULL refund follows WHMCS's Refund form (lifecycle
  §8): *Reverse Payment* ticked ends every `vpnhoodstore` service on the invoice, unticked (the
  default) keeps them. The hook gets only the invoice id but runs inside the form's request, so
  it reads the box from `$_POST` (`sub=refund`, `id`, `reverse` 0/1); `tests/e2e/refund.spec.mjs`
  drives the real form, so a WHMCS update that renames the field shows there. A refund from
  outside the form (a gateway reported it, a gateway callback marked the invoice Refunded, the
  API) keeps a subscription to the end of its paid cycle, but never more than one month
  (`vpnhoodstore_refundKeepUntil()`): it adds an *End of Billing Period* cancellation request
  (or turns the customer's own request into one), then moves the due date, and the key's expiry
  through the module's Renew, to that day when the cycle runs longer. WHMCS invoices no service
  with such a request, cancels its open renewal invoice when the request is added ("cancel
  invoices on cancellation", on in production), and the daily cron terminates it on the due
  date. A one-time code is a reseller's and is still terminated at once. A partial refund always
  keeps the key. "In full" is `vpnhoodstore_isRefundedInFull()`: WHMCS marked the invoice
  Refunded, or the refunds booked against it (`gateway_funds_out` rows) reach its total.
- `vpnhood-refund-memory.php` — a full refund of a website invoice (not the `vpnhoodiappay`
  gateway: a store refund is the store's decision and record) remembers the client's address as
  a one-way hash with the date, one row per address (`mod_vpnhood_refund_memory`), for the months
  the install's privacy policy names: `RefundMemoryMonths` in VpnHood! MANAGER Configuration, 24
  while unset (the daily cron prunes). Its `AdminInvoicesControlsOutput` hook warns on a Paid website invoice
  whose client's address is remembered; it blocks nothing — WHMCS has no hook that runs before a
  refund — so the admin decides. Covered by `tests/integration/refund-memory.test.sh`; the
  terminate hook by `default-key.test.sh`.

### `includes/hooks/vpnhood-ticket-ip.php` — Clear Ticket IP Addresses
WHMCS records the client's IP on the message that opens a ticket from the client area
(`tbltickets.ipaddress`; one opened through the API carries none), shows it under that message to
the client and in the admin area, and keeps one on each ticket rating (`tblticketfeedback.ip`);
no WHMCS setting turns it off. With **Clear Ticket IP Addresses** on in VpnHood! MANAGER
Configuration (off while unset), `TicketOpen` and `TicketOpenAdmin` clear the new ticket's IP, and
the daily cron clears what is left: ratings, which no hook announces, and tickets stored before.
No localAPI command writes either column, so both are written directly. The partner connector
carries the same option in its config addon's `hooks.php`, under its own function names, as an
install can run both packages. Covered by `tests/integration/ticket-ip.test.sh` (both packages'
hooks and daily runs) and `tests/e2e/ticket-ip.spec.mjs` (a ticket opened from the client area,
where WHMCS records the IP).

### `includes/hooks/vpnhoodstore-welcome-code.php` — the code in the purchase email
A website buyer's way back to a code, after deleting their account or on a device that never saw
it, is the copy the purchase delivered (lifecycle §5, §7), so the purchase email carries the code.
`EmailPreSend` gives the product's welcome email (the template set as a `vpnhoodstore` product's
Welcome Email) the merge field `{$premium_code}`, read from the access manager by the service's
`accessTokenId` as the mail goes out; the code is never stored here. It is written as the app
shows a code (`AccessCodeUtils.Format`: a dash after every four characters, which the app drops
when it reads one), and the template puts it on a line of its own with `dir="ltr"`: inside
right-to-left text a code's groups can show in the wrong order. The client area's **Get Premium
Code** (`assets/ajax-request.js`) shows it the same way. A bulk (CSV) service gets
none: its codes are downloaded from the client area. A code that cannot be read leaves the mail
without it, and the reason goes to the activity and module logs: holding back the purchase mail
would leave the buyer with less.

The template has to show the field. `scripts/welcome-code-template.php` adds the block
(`{if $premium_code}…{/if}`) to the welcome email of every `vpnhoodstore` product, in every
language; it replaces an older version of the block and leaves the current one as it is, so run it
on each install whenever the block changes:
`ssh <user>@… 'cd <webroot> && php' < scripts/welcome-code-template.php`. Covered by
`tests/integration/welcome-code.test.sh`.

### `modules/addons/vpnhoodverify/` (addon) — forced email verification
Makes email verification mandatory for the client area. WHMCS's own
`EnableEmailVerification` (General Settings → Security) mails the link and records the
result in `tblusers.email_verified_at`, but is **deliberately non-blocking** — an
unverified client browses the portal normally. This addon supplies only the missing
enforcement: it owns no tables, keeps no verified-flag of its own, and treats
`tblusers.email_verified_at` as the sole authority.

- `vpnhoodverify.php` — settings, `_activate` (stamps the new-client cutoff), `_output`
  (admin status + "clients currently gated" count), `_clientarea` (the gate page).
- `hooks.php` — three holds: as the file loads, before any page's own code runs, a held
  client's request to one of WHMCS's root-folder scripts goes to the gate page
  (`VerifyGate::loadTimeHoldUrl`: a gateway may start a payment while WHMCS builds the
  invoice page or the cart's finish page, and the client area takes its forms before any
  client-area hook fires); the `ClientAreaPage` gate as a second line (the only one for a
  GET of an `index.php` route); and the `AfterShoppingCartCheckout` hold that sends an
  unverified client to the gate page instead of the payment gateway. Who is confirmed is
  read from the account's owner user (`tblusers_clients.owner`), never from the account's
  contact address, which Account Details can change. An addon's page (`index.php?m=<addon>`) is
  decided at load, as its code runs before any hook. The gate page's resend is limited to one
  link every five minutes and five a day per client, and WHMCS's banner button (whose route the
  gate holds) is hidden for a held client. A request's lookups (scope, owner, confirmation) are
  made once per request. **Lives
  inside the addon, not `includes/hooks/`, on purpose:** WHMCS loads an addon's `hooks.php`
  only while that addon is active, which makes deactivation a real kill switch for a module
  whose failure mode is locking every client out of the portal.
- `lib/VerifyGate.php` — settings reader, scope check, verified check, resend, gate URL,
  and `checkoutHoldUrl()` — the whole checkout-hold decision, kept out of the hook so
  `tests/integration/verify-checkout.test.php` can exercise it in-process.
- `templates/verify-email.tpl` — the gate page (invoice-aware when reached from checkout).

Scope is either `Every client` or `New clients only`, the latter keyed on
`tblclients.datecreated >= CutoffDate` (stamped at activation). The cutoff exists because
switching `EnableEmailVerification` on does **not** mail existing clients — gating them
would bar people who were never sent a link.

**Gates client-area pages, and holds the payment after checkout.** With WHMCS's
*Automatically redirect to gateway*, a fresh checkout goes straight to an off-site gateway
page no client-area hook can reach, so the checkout hook redirects an unverified client to
the gate page before the gateway link is built. The order and invoice are still created
(register-and-order-in-one-step keeps working); the unpaid invoice becomes payable once the
address is confirmed. Not gated: registration (WHMCS creates the client *then* mails the
link — there is nothing to hook), the admin area, API/`localAPI` orders and `vpnhoodiap`'s
`api.php` — `AfterShoppingCartCheckout` fires for *every* order WHMCS creates, so the hold
checks it is on `cart.php` with the order's owner logged in before acting. The whitelist
(`logout`, `verifyemail`,
`password-reset`, WHMCS's `/user/verify`, this addon's page) is
read from what WHMCS serves, never from text in the URL (this addon's page is
`index.php?m=vpnhoodverify` itself; `viewinvoice.php?id=N&m=vpnhoodverify` is the invoice
page, gated), and it is
load-bearing: WHMCS's link expires after 60 minutes and its own recovery advice is to log
in and request a new one. Any exception fails open.

### `modules/addons/vpnhoodpartnerhub/` (addon) — wholesale gateway
Turns our WHMCS into a partner-scoped wholesale API. **It adds only partner management +
a secured API; it does not own credit or provisioning.**

- `vpnhoodpartnerhub.php` — addon config, `_activate`/`_deactivate` (table create/drop),
  `_output` (admin UI for partners + product mappings + brands + credentials + purchases
  needing attention).
- `api.php` — public POST/JSON endpoint. Bootstraps WHMCS via `init.php`, authenticates,
  dispatches, logs; sends `X-Vpnhood-Hub-Features` on every response.
- `hooks.php` — the daily API-log prune, a recurring key's first-term day (`PreModuleCreate`,
  see *Renewals*), no payment reminder for an unfinished purchase's invoice (`EmailPreSend`, see
  *Purchases needing attention*), and the cron's catch-up on an unrecorded upgrade.
- `lib/Auth.php` — key/secret auth (`X-Vpnhood-Key` / `X-Vpnhood-Secret`), status + IP gating.
- `lib/PartnerApiController.php` — the actions: request validation and dispatch.
- `lib/PurchaseProcessor.php` — ordering as a sequence of confirmed steps: `AddOrder`,
  payment from **native WHMCS credit**, `AcceptOrder`, then the access code read back through
  `ApiService`/`Helper`; resume, `linkOrder`, and the admin Retry/Release.
- `lib/PurchaseRepository.php` — `mod_vpnhood_partner_purchases` and its creation, the named
  locks, and the footprint queries.
- `lib/RefundPolicy.php` — whether an order may be refunded through the API, decided from facts
  the caller reads; no database, so `tests/unit` checks every rule (see *Service actions and
  refunds*).
- `lib/LowCreditAlert.php` — the low-credit email (the addon `README.md`, *Low-credit alert*):
  which payment crosses the threshold (unit-tested in `tests/unit`), its template, and its send
  at the end of the request.
- `lib/PartnerRepository.php` — data access + native credit reads.
- `lib/LocalApi.php` — `localAPI` with failures turned into readable 422s (see below).
- `lib/ApiException.php` — carries an HTTP status, and optionally a machine-readable `code`
  and `details`, for structured error responses.

## Data model (Partner Hub)

Created by `vpnhoodpartnerhub_activate()`, besides the General email template of the low-credit
alert (`LowCreditAlert::createTemplate`, run by hand on an install activated before it):

```
mod_vpnhood_partners
  id, client_id (→ tblclients.id, holds native credit),
  name, api_key (unique), api_secret_hash (password_hash),
  status (active|suspended), ip_allowlist (csv), created_at, updated_at

mod_vpnhood_partner_products
  id, partner_id (→ mod_vpnhood_partners.id),
  downstream_ref (partner-facing product key), whmcs_product_id (→ tblproducts.id),
  billing_cycle_months, enabled
  UNIQUE(partner_id, downstream_ref)

  The admin UI adds a mapping from just a product picker: downstream_ref is set to the
  whmcs_product_id (as a string), billing_cycle_months is derived from the product's
  pricing (PartnerRepository::productBillingCycleMonths), and enabled defaults to 1.
  The columns remain in the schema/API for forward compatibility.

mod_vpnhood_partner_brands
  id, partner_id (→ mod_vpnhood_partners.id), brand_id (the access server's brand), created_at
  — brand_id stays as it was granted: an older grant has the brand's number from before the Manager gave GUIDs
  UNIQUE(partner_id, brand_id) — a brand may be granted to any number of partners
  getBrands lists only the partner's grants that still exist in the Manager project.
  Names and the default brand identity come from the Manager.

mod_vpnhood_partner_log
  id, partner_id, action, remote_ip, http_status, request, response, created_at
  No delivered key: PartnerRepository::log masks every accessCode and csv batch in a body.
  Kept for PartnerLogRetentionDays (90 while unset): the addon's hooks.php prunes it daily
  (PartnerRepository::pruneLog), once WHMCS loads that file: an install that activated the hub
  before 1.2.20 presses Save Changes once in Addon Modules ("Versioning & releases").

mod_vpnhood_partner_purchases
  id, partner_id, client_id,
  idempotency_key (nullable, ascii_bin), customer_reference (≤191, nullable),
  product_id, billing_cycle, brand_id  — brand chosen for the purchase (null on older default purchases)
  order_id, invoice_id, service_id     — once AddOrder ran
  state, last_error, created_at, updated_at
  UNIQUE(partner_id, idempotency_key), UNIQUE(order_id), INDEX(partner_id, customer_reference), INDEX(state)
```

**Credit is NOT stored here** — it is the native WHMCS client credit
(`tblclients.credit`, history in `tblcredit`). This is intentional.

`mod_vpnhood_partner_purchases` has one row per Hub order, keyed or not (a keyless order of
quantity N is N rows). `state` is the last step whose result is **confirmed**:
`created → ordered → paid → provisioned → delivered`, or `rolled_back`, `needs_reconciliation`.
`_activate` creates the table (`PurchaseRepository::createTable()`). The index names are
explicit because Laravel's generated ones exceed MariaDB's 64 characters; a creation that fails
midway drops the table so the next activation starts over. At provisioning, `_CreateAccount`
looks up the Hub purchase by the service's order ID and uses its chosen brand. Historical
Hub purchases without a brand keep the Manager project default. Direct orders use the product's
Brand setting. On a Hub before the schema upgrade, omitted-brand orders continue through the
legacy path. The addon's README documents the database update and existing partners' default grants.

## Request lifecycle — `order` action

1. `api.php` authenticates the partner (key/secret → status → IP allowlist).
2. `PartnerApiController::order` resolves `downstreamRef` → mapped, enabled product, then
   `resolveBillingCycle` picks the cycle: the connector's requested `billingCycle` when it is
   one of the product's available cycles, else the mapping's default (an unsupported requested
   cycle is rejected with `422`).
3. **With an `idempotencyKey`** (`PurchaseProcessor::orderKeyed`; the unit is always one):
   under a MariaDB named lock on (partner, key) — `GET_LOCK`, 20 s, else `409 in_progress` —
   look the key up.
   - No purchase: unless `confirmNewPurchase`, the **legacy guard** refuses with `409 reconcile`
     when live keyless orders of this partner carry the same `customerReference` (a response
     lost under an older connector). Otherwise create the row and run the steps below.
   - A purchase: the request must match it (product, cycle, reference — else `409
     key_mismatch`). `delivered` replays its current delivery (`replayed: true`) while the
     service is Active or Suspended, `409 key_spent` once it is terminated or cancelled;
     `rolled_back` starts over; `needs_reconciliation` answers `409`; any other state **resumes**.
4. **Without a key**, each unit gets a row and runs the steps — every call buys, as before.
5. The steps, each saving its result before the next starts:
   1. `AddOrder` → `ordered`. The request carries the purchase id in the admin-only product
      custom field `hubPurchaseId` (created on first use per product), so WHMCS itself writes it
      onto the service — the footprint that finds the order if this request dies before saving
      its ids. A rejected `AddOrder` → `rolled_back` and `422`, once nothing it may have created
      is left: an order of the client since the purchase began that no purchase accounts for →
      `needs_reconciliation`. **A half-made order** — WHMCS 9.1.0's `AddOrder` can fail after
      creating the order, its service and its invoice, before the order names that invoice — is
      never continued: what else `AddOrder` left undone is unknown. Its ids are saved and the
      purchase parked first; then, under the client's credit lock, when it is provably this
      purchase's only live attempt and untouched (order and its one service Pending, nothing
      provisioned or queued, exactly one invoice billing only that service, Unpaid, with no
      transaction at all), it is removed — the invoice cancelled first, since `DeleteOrder` leaves
      an invoice its order does not name, then `CancelOrder` + `DeleteOrder`; complete means order
      and service gone, the invoice Cancelled, the credit unchanged — and the purchase orders
      again, once per request (a second half-made order is removed the same way → `rolled_back`
      and `422`). Anything else stays `needs_reconciliation` with the ids recorded.
   2. **Payment**, under the credit lock of the WHMCS client (`GET_LOCK`, shared with `renew`):
      re-read the credit and the invoice balance, and apply the **full** balance or nothing.
      WHMCS 9 books applied credit as a credit note plus a payment in `tblaccounts`, so
      `invoiceBalance()` sees it. Not enough → **rollback**: `CancelOrder` + `DeleteOrder`, then
      verify the order is gone or cancelled, the invoice cancelled with no gateway payment, and
      the credit equal to its value under the lock → `rolled_back` (the key is free again) and
      `402`; anything else → `needs_reconciliation` and `409`. Applied but not Paid, or a
      negative balance → `needs_reconciliation`. A payment that takes the credit below the
      *Low Credit Alert Threshold* emails the partner once, after the answer under PHP-FPM
      (`LowCreditAlert`); renewals pay through the same `applyCredit`, so they alert too.
   3. **Provisioning** → `provisioned` when the service is Active or Suspended with its delivery
      footprint: `accessTokenId` (normal delivery) or the `bulkDelivery` mark (CSV — a product
      configured for CSV delivers a batch even at quantity 1). **There is exactly one attempt.**
      A product set to provision *on payment* was provisioned by WHMCS itself while
      the invoice was paid in step 2; the Hub then only accepts the order (`AcceptOrder`,
      `autosetup` off) and never runs the module again. Only a product provisioned on *accept*
      gets its attempt from `AcceptOrder` (`autosetup` on). No footprint → `needs_reconciliation`
      and `409 not_provisioned`, with WHMCS's own error from its Module Queue in `last_error`:
      **the order is kept** — it is paid — and a person finishes it (below). A Hub product must
      never provision *on order*: WHMCS would create the token before any payment. Just before
      the module creates the token, the addon's `PreModuleCreate` hook gives a recurring key's
      **first term** its extra day (see *Renewals*), so the token is created with its final
      expiry.
   4. Read the delivery → `delivered`. A failed read leaves it `provisioned` and answers
      `409 not_delivered`; reading has no side effect, so a repeat or `getAccessCode` retries it.
6. Response: `{ replayed, keys: [{ upstreamOrderId, customerReference, deliveryType, accessTokenId + accessCode | csv }] }`.

Why keys: a gateway timeout, or two concurrent Creates of one service, could buy a second key.
The connector learns `upstreamOrderId` only from the `order` response, so a lost response — a
`504` from the web gateway while the Hub still places and provisions the order — leaves its
service Pending, and Create again places a new order. A reference cannot fix this — service ids
repeat across installs, reinstalls and restored backups — a key saved per purchase can.

**Resume** (`PurchaseProcessor::resume`): the saved state proves only what finished; the next
step may have run before the request died. Its footprint decides, and only a provably absent
step is redone. From `created`: the marker on a service → adopt its order, whose payment is then
checked as from `ordered` (an order that does not name its invoice is a half-made one, removed or
parked as in step 5.1); no marker and no order of the client since that no purchase accounts
for → order now; otherwise a person. An order without an invoice is free only when it charges
0.00 and no invoice bills its service; otherwise a person.
From `ordered`: invoice Paid → `paid`, and provisioning goes on exactly as in step 3 (for a
product provisioned on payment, WHMCS's run during that payment was the attempt; `AcceptOrder`
never ran — the state after payment is saved first); Unpaid with nothing applied → pay;
anything else → a person. From `paid`:
a recorded token (or batch) on a live service → `provisioned`; otherwise a person —
**provisioning is never redone automatically**, because the token request can outlive the
request that sent it (the Hub's access-server client has no timeout) and a second
`AcceptOrder` could mint a second token.

**`linkOrder`** binds a keyless order the admin names to a key, under the key lock: the key
must be free (or already bound to that very order — the lost-response case, answered again),
the order this partner's, keyless, `delivered`, with the same product, cycle and reference, its
service Active or Suspended. The brand must also match, with an omitted brand equivalent to the
project default. Then `UPDATE … SET idempotency_key WHERE … idempotency_key IS NULL`
must match exactly one row (`409 already_claimed` otherwise), and the order's delivery is
returned. It never buys; a Hub without the action answers `404`.

New orders and unpaid resumes require a current grant and a brand in the Manager project before
the Hub orders or applies credit. A non-default brand also requires the mapped product to use
`vpnhoodstore` so the requested identity reaches the Manager. Existing paid purchases can be
finished, linked or replayed after revocation. `orderForBrand` and `linkOrderForBrand` require
an explicit ID and fail on older Hubs that might ignore the brand field on `order`.

**Purchases needing attention** (the partner's page in the addon): `needs_reconciliation` rows,
and rows left in a step for more than ten minutes (a keyless request that died). Both buttons
first record what the row lacks: the marked order, and the invoice of an order that does not
name it (the only invoice billing its service). **Retry** re-checks the footprints and, when the
service is provisioned and the invoice paid, reads the key and marks it delivered, accepting a
still-Pending order with `autosetup` off; **Release** closes an unfinished purchase as
`rolled_back` once no order, service or Unpaid invoice of any attempt WHMCS holds is live, nor a
live order of the client placed while the purchase was ordering that no purchase accounts for —
never waived — and no payment remains, or the admin confirms its refund. Neither orders, pays or
provisions.

**No payment reminder while a purchase is unfinished.** The addon's `EmailPreSend` hook
(`vpnhoodpartnerhub_hold_payment_reminder`) stops WHMCS's *Invoice Payment Reminder* and its
three *Invoice Overdue Notice*s for an invoice that a purchase in `needs_reconciliation`, or still
in a step, names (`PurchaseRepository::isUnfinishedPurchaseInvoice`). The Hub pays its orders'
invoices from credit, so the notice would ask the partner to pay what the Hub pays, or what
support is cancelling. The invoice still goes overdue, and *Overdue Invoice Cancellations*
cancels it, which Release accepts.
Renewal invoices, which no purchase names, mail as standard (*Renewals*), and every other invoice
mail goes. A failed check sends the mail and logs why.

**Paid but not provisioned — the support procedure** (also on that page). Create may run again
only after a confirmed failure *before* token creation, or confirmation that the creation
ended without a token. Elapsed time, an empty token list or "an error was logged" prove
nothing on their own: the module can create the token and then fail reading its code or
saving its id. Establish, for this purchase's creation request (customer id + order id, never
a service id):

1. **The access server's tokens** for this customer and order
   (`GET /api/projects/{projectId}/access-keys?customerId=…&orderId=…&shopId=WHMCS`, or
   VpnHood! MANAGER): a token there is the outcome.
2. **Nothing listed?** That is final only once no creation request is still running. The access
   server's request log settles it: each `POST …/projects/{projectId}/access-keys` (or
   `…/access-tokens`, as older modules call it) since the
   order was placed needs its `Request finished` line (or the service restarted since, which
   ended it).
3. **Why it failed** — context, not proof: WHMCS's Activity Log (`Module Create Failed - Service
   ID: …`) and Utilities → Module Queue record the module's error even with module debug
   logging off; the Module Log has the call's details when it is on. The purchase's
   `last_error` repeats the queue's error. The Module Queue's **Retry** is a Create — never use
   it before this procedure.

A token exists → store its id on the service (`accessTokenId`; `bulkDelivery` = `yes` for a
batch) and set the service Active — never press Create then. Confirmed none and every request
finished → press Create on the service. Then Retry. Unresolved → it stays in the list.

**`upstreamOrderId` is the connector-facing handle** for every subsequent action (`renew`,
`suspend`, `unsuspend`, `terminate`, `refund`, `getOrder`, `getAccessCode`). It is the WHMCS **order id**;
`ownedServiceByOrder()` resolves it to the service *and* scopes on `partner.client_id` in the
same query, so another partner's order simply returns `404`. `getAccessCode` re-reads the code
live from the access server, resolving `accessTokenId` from the partner's own service rather
than accepting it from the request.

It is deliberately **not** the service id, even though one Hub order maps to exactly one
service. Both ids are dense integer sequences over different tables, so the same number is
live in both for different customers, and a lookup that accepted either would silently act on
the wrong key. One handle, therefore: the order id — surfaced next to the key wherever a
partner can read it (`vpnhoodstore` client area and admin tab here, `vpnhoodpartner`'s admin
tab downstream), and named in the `404` when the other id arrives.

### Error statuses: never 5xx for a rejection the partner can act on

`LocalApi::call()` wraps every `localAPI` call and turns a non-`success`
result into an `ApiException` with **422**, message `Upstream WHMCS rejected <Action>: <its
message>`. It must not be a 5xx, and that is not a style preference:

> **A CDN or proxy in front of WHMCS may replace the body of a 5xx origin response with its
> own error page.** The connector then receives `Invalid response from Hub (HTTP 502)` with
> the proxy's text, and the real reason never crosses the wire. A 4xx body passes through
> untouched.

For example, an **Order Payment Gateway** set to a gateway's display name rather than its
system name (such as `banktransfer`) fails every partner order with *"Invalid Payment Method.
Valid options include banktransfer,…"* — `AddOrder` only accepts the system name. The Hub
reports it correctly; as a 5xx, the sentence would never reach the partner. Keep new failure
paths in the 4xx range whenever the caller could do something about them.

The misconfiguration itself is now unreachable: the setting is a dropdown built from
`tblpaymentgateways` (`vpnhoodpartnerhub_gatewayField()`), so only real system names can be
stored, and `vpnhoodpartnerhub_gatewayVerdict()` states the verdict on the current value in
the field's own description — the addon page's `vpnhoodpartnerhub_gatewayWarning()` banner
is not where an admin lands after **Save Changes**.

### The cart guard must not fire on a Hub order

`includes/hooks/vpnhoodstore-restrict-user-group-products.php` hooks `PreCalculateCartTotals`
and silently removes any cart item whose **product group name** appears in `vpnhoodconfig`'s
`RestrictedProductGroupNames`, unless the logged-in client is in `AllowedClientGroups`.

That check asks *who is browsing*. A Hub order has nobody browsing: `api.php` calls
`localAPI('AddOrder')` with no authenticated client, so `isResellerUser()` returned false,
every partner product was stripped, and WHMCS failed the order with **"No items remain in
the cart. Order cannot proceed."**

`isServerSidePurchase()` now exempts `OrderPurchaseSource::ADMIN` and `::LOCAL_API`. Every
other source — `CLIENT`, `CLIENT_API`, an admin masquerading as a client, and a missing or
unrecognised value — stays guarded, so the customer-facing restriction is unchanged.

> Reproducing this needs an **HTTP** request, not `php script.php`. The guard returns early
> when `$_SESSION['cart']['products']` is empty, and there is no session under the CLI, so a
> CLI test passes no matter how badly the hook is broken. Two rounds of CLI testing here
> "cleared" the hook before an HTTP test reproduced the failure on the first attempt.

> **WHMCS deletes an addon's `tbladdonmodules` rows on deactivate.** Every setting comes
> back blank on reactivation (the module's own tables survive). Verified on 9.0.3. This
> applies to the partner-side `vpnhoodpartnerconfig` too, where it wipes the Hub URL, API
> key and API secret — and the secret is stored only as a hash upstream, so it cannot be
> read back and must be regenerated. Record settings before deactivating anything.

## Renewals — recurring Hub products are MANUAL

Recurring products sold through the Hub do **not** auto-renew. WHMCS generates the renewal
invoice and its email exactly as standard; it simply stays **Unpaid** until the partner calls
`renew`. Nothing is suppressed, reversed, or re-dated — no hook is involved.

> **REQUIRED SETTING:** WHMCS *Automatic Credit Use* must be **OFF**
> (Configuration → System Settings → General Settings → Credit). This is the mechanism: with
> it off, no invoice is ever paid from credit on its own, so renewal invoices naturally stay
> Unpaid. The Hub instead applies credit **explicitly**, only where it means to
> (`PurchaseProcessor::payLocked` and `::settleInvoiceLocked`). If someone turns this setting
> back on, partner services silently revert to auto-renewing.

- **Order:** the payment step applies the order invoice's full balance from credit, or nothing,
  before provisioning — so ordering still fails closed on insufficient credit (`402` + rollback).
- **Renewal:** the cron-generated renewal invoice is left completely alone and stays Unpaid.
  `nextduedate` does not advance while it is unpaid, and the token expiry tracks `nextduedate`,
  so **access stops on the real term end** until the partner renews.
- **Renew:** `PartnerApiController::renew` pays the renewal invoice from native credit
  (`402` if short, `409 service_ended` for an ended service, `409` for a product with no
  cycle) under the same credit lock as orders, held from its status check to its expiry
  update, so a renewal and an order competing for the last credit cannot both spend it.
  Paying a Hosting renewal invoice drives WHMCS's normal renewal — `nextduedate` advances one
  cycle and `vpnhoodstore_Renew` re-syncs the token; the call then re-asserts the token expiry
  idempotently.
- **One cycle, whenever asked** (`RenewalPolicy`, unit-tested in `tests/unit`). A partner may
  renew while less than a full cycle is left. No invoice yet → `GenInvoices` for that one
  service, which bills its next term whatever the Invoice Generation window (seen on 9.1).
  With a full cycle or more ahead it pays nothing and answers `current`: a partner never holds
  two cycles. "A full cycle ahead" is measured back from the due date: months overflow, so
  measured forward from today a key renewed on 31 Jan from 1 Feb to 1 Mar would fall short of
  3 Mar, and a repeat would pay again. A lapsed term (its renewal paid after its due date) is
  moved to the day of payment + one cycle + one day, since WHMCS advanced it from the old due
  date (`finishRestart`). That is read from the newest paid renewal before every `renew` too, so
  a request that died between paying and moving the date is finished by the next one, free.
  Why: an app store bills a reseller's subscriber on its own clock, and the connector relays
  every store renewal (and IAP's term sync) as `renew` — early, late, or twice.
- **The first term's extra day** (`vpnhoodpartnerhub_start_term`, a `PreModuleCreate` hook in
  the addon's `hooks.php`). Paying the order's invoice moves a new recurring key's
  `nextduedate` to WHMCS's order date + cycle; just before the module creates the token, the
  hook moves it one day later, so the token is created with that expiry in one access-server
  call. `Helper::expirationTime` reads the date from `tblhosting`, as WHMCS built the module's
  params before the hook ran. A store renews on the cycle's last day at the hour of the
  purchase; with the token ending at the hour of the order (`vpnhoodstore`), the extra day
  keeps the key running until then. Renewals add cycles to that date, so the day never
  accumulates. Only a term WHMCS computed itself is moved (31 Aug + 1 month = 1 Oct: WHMCS
  overflows, and so does `RenewalPolicy`), so a second create (a person's, after a failed one)
  leaves it alone. If the date cannot be set, the hook aborts the create: the paid purchase
  waits for a person (`needs_reconciliation`), like any failed provisioning. The hook runs only
  while WHMCS loads the addon's `hooks.php` ("Versioning & releases").
- **Scope:** `isPartnerProductService` — the service's product is in
  `mod_vpnhood_partner_products`. Partner products are distinct from retail products, so retail
  is never affected and no per-service marker is needed. Non-Hub services (one-time products,
  anything created outside the Hub) fall back to a plain expiry re-sync (`resyncExpiry`).
- **Overdue automation:** the unpaid invoice goes overdue normally, so WHMCS's standard
  suspend/terminate automation applies. Suspension is harmless (the token is expiring anyway),
  but auto-**termination** would destroy the service before the partner can renew — control
  this in WHMCS *Automation Settings* (termination window), not in module code.

> Verified on WHMCS 9.0.7 (`renew.test.sh`, `purchase-recovery.test.sh`): `applyCredit()`
> consumes `tblclients.credit`, recorded as a credit note plus a `tblaccounts` payment, and
> paying the renewal invoice triggers the native renewal (`nextduedate` advance +
> `vpnhoodstore_Renew`). Cancelling an order returns credit applied to an **unpaid** invoice,
> but not to a **paid** one — which is why a paid order is never rolled back.

## Service actions and refunds

The rules a partner sees are in the addon `README.md` (*Refunds*); the reasons are here. The
business rule (partner-facing) is in the VpnHood repo, `docs/accounts/account-lifecycle.md` §8.

**One lock per account.** `suspend`, `unsuspend`, `terminate`, `renew` and `refund` run under
the partner client's credit lock (`PartnerApiController::withServiceLock`, 15 s, then `409
in_progress`) with their status check inside it. Without it an unsuspend that read "Suspended"
before a refund ended the key could finish after it and enable the key again. `renew` holds the
lock through settle and expiry update, so `settleInvoiceLocked` no longer takes its own.

**Termination is final through the API.** `suspend`, `unsuspend` and `renew` refuse an ended
service (Terminated, Cancelled, Fraud: `409 service_ended`); `terminate` still runs. Otherwise
refund → suspend → unsuspend → renew brought a refunded key back: suspend and unsuspend move
WHMCS's status back to Active, and a renewal sets the key's expiry from the old `nextduedate`,
so the partner got the refunded term back along with the one they paid for.

**Renew never pays for an ended key.** WHMCS bills a client's same-day renewals on one invoice,
and `renew` pays the invoice whole, so renewing one key paid for keys the partner had already
ended. `settleInvoiceLocked` first takes the `Hosting`/`PromoHosting` lines of Terminated,
Cancelled or Fraud services off the invoice (`UpdateInvoice` `deletelineids`, which
recalculates the total) and logs it. It checks at payment time, not on termination, because a
key can end in ways no hook sees (the status dropdown runs no module). `renew` is refused
instead (`409 renewal_blocked`), and the invoice fixed by hand, when taking the lines off is not
safe (`endedLinesBlocked`):

- a payment is already on the invoice: it could end up overpaid (with Automatic Credit Use off,
  only a payment made by hand gets there);
- a line on it is not tied to a key (a manual line, a discount): it names no service, so it may
  have been meant for the ended key and would otherwise stay on the others' renewal;
- nothing else is left to pay (a free key): WHMCS keeps a 0.00 invoice Unpaid, so it could
  never settle.

The lines come off before the credit check, so a `402` renewal leaves them off too; they belong
off either way.

**Refunds** (`PurchaseProcessor::refundLocked`, rules in `RefundPolicy`):

- **The refundable invoice is the Hub's own purchase record** (`mod_vpnhood_partner_purchases`,
  state `delivered`): the invoice the Hub paid from the partner's credit. A Paid invoice alone
  proves nothing: an admin can mark an invoice paid or write it off, create a service by hand,
  or move a service to another client (its invoices stay with the old one). Anything without
  that record is refused and refunded by hand.
- **Only the first purchase, and only while nothing else is invoiced for the service.** A
  renewal is never refunded through the API: ending the key would take the earlier, still-paid
  term. A later invoice, paid or not, also blocks refunding the purchase. A line `renew` took
  off an ended key no longer counts, so that key refunds inside its window: its renewal was
  never paid.
- **The key ends before the credit moves, every time** (`ModuleTerminate`, also on a
  Terminated service; verified to run the module again on WHMCS 9.0.7). A Terminated status
  does not prove the key is off (the status dropdown sets it without the module). A failure
  there returns nothing.
- **The credit row is the once-only guard, not the invoice status.** `AddCredit` writes
  `tblcredit` with the description `RefundPolicy::creditDescription()`; a repeat finds it and
  answers `refunded` with its amount. Marking the invoice Refunded was rejected: a crash
  between the status change and the credit would report a refund nobody received, and the
  status change fires the InvoiceRefunded hooks (the refund-terminate hook, and
  `vpnhood-refund-memory.php`, which would remember the partner's address as refunded). If `AddCredit` fails after
  the key ended: `409 refund_incomplete` and an activity-log line saying to add the credit by
  hand **with that description**, which is what marks it done.
- **No feature flag.** A Hub without `refund` answers `404 Unknown action` and changes nothing,
  so the connector needs no gate; it says "does not offer refunds yet" instead.
- **Not built, on purpose:** an automatic refund when a partner refunds their own customer (a
  hook on the partner's WHMCS; resellers press Refund), and management codes for partners
  (mcode.vpnhood.com can only disable a code that was never used or is within 3 days of first
  use; Suspend and Terminate cover every connector order). The window is one Hub-wide setting,
  not per partner.

Known limits, left as they are:

- **Status drift.** When we suspend or terminate a partner's service from our WHMCS, the
  partner's WHMCS still shows it Active; nothing pushes the change downstream.
- **Our admin and WHMCS's cron do not take the Hub's lock.** The lock serializes the API's own
  actions. A key they end while a renewal is between its line check and its payment is still
  paid for; a key ended before that check is not.
- **`AddCredit` is not atomic** with the balance update, the same as every order's
  `applyCredit`: the window is a crash between two SQL statements inside one WHMCS call.

## Extending

- **New API action:** add a `case` in `PartnerApiController::handle`, implement a private
  method, document it in the addon `README.md` table and in the connector's API contract doc.
- **New partner attribute:** add a column in `_activate` (an existing install gets it by hand —
  see below), surface it in `_output`, read it in `PartnerRepository`/`Auth`.
- **Schema changes:** `_activate` creates every table in its current shape, only when missing,
  and an installed Hub never re-runs it. There are no upgrade steps or migrations in the Hub: a
  change an existing install needs is made there by hand. Name indexes explicitly (MariaDB
  allows 64 characters). Keep `_deactivate` in sync.
- **New API behaviour a connector depends on:** advertise it in
  `PartnerApiController::FEATURES` (the `X-Vpnhood-Hub-Features` header), so a connector can
  tell a Hub that has it from one that does not.
- **Never trust client-supplied ids:** every action scopes to `partner.client_id`
  (`ownedServiceByOrder()` enforces ownership). Preserve this when adding actions.
- **Reuse provisioning:** call `ApiService`/`Helper`; never hand-roll access-server requests.

## Versioning & releases

Every module in this repo carries the **same** version number — they are built, deployed and
supported together, so "what version are you on?" has exactly one answer, and it matches the
git tag.

- **`VERSION` (repo root) is the single source of truth.** Never hand-edit a version inside a
  module; it will be overwritten.
- **`scripts/set-version.sh`** stamps `VERSION` into every module. `--check` verifies they all
  agree and exits non-zero if not (CI runs this after stamping). Run it locally any time to
  re-sync; it is idempotent.
- **`.github/workflows/release.yml`** is run by hand (Actions → Release → Run workflow) —
  nothing is released on push, a release is always a deliberate act. It bumps the version
  (patch by default), stamps it, commits `Release vX.Y.Z`, tags, builds `vpnhoodhub.zip`
  (bundling the `vpnhoodiap` release pinned in `IAP_VERSION`) and publishes a GitHub Release.

Where the number lands, and why the two mechanisms differ:

| Module kind | Stored in | Shown to an admin |
|---|---|---|
| Addon (`vpnhoodconfig`, `vpnhoodpartnerhub`) | `'version'` in `<module>_config()` | Natively, in System Settings → Addon Modules |
| Server (`vpnhoodstore`) | `"version"` in `whmcs.json` | **Not natively** — WHMCS has no version display for provisioning modules, so `vpnhoodconfig_output()` reads the manifest back and renders it |

> `MetaData()`'s `APIVersion` is the WHMCS *module API* contract, not the module's own
> version — leave it alone.

**An update takes effect without an admin.** WHMCS records an addon's new version, and runs its
`_upgrade()`, only when an admin opens System Settings → Addon Modules, so an update made by
extracting files sat unrecorded until someone did. Each addon's `hooks.php` catches up on the
cron instead (`AfterCronJob` → `<module>_runPendingUpgrade()`): within one cron run the files'
version is recorded, `_upgrade()` has run where the module has one (for a newer version only, as
WHMCS does), and the activity log says `<name> updated from X to Y.` The dashboard widget was
never affected: it reads the version on disk.

That needs WHMCS to load the addon's `hooks.php`, which it does only for an addon in
`tblconfiguration.AddonModulesHooks`. WHMCS writes that list when an admin activates an addon, and
rebuilds it for every active addon when an admin presses Save Changes on any addon's Configure
form in Addon Modules (that form saves every addon's settings at once). An addon activated before
it had a `hooks.php` is missing until then, and none of its hooks run: `vpnhoodpartnerhub` gained
one in 1.2.20 (the partner log's daily prune), so an install that activated it earlier presses
Save Changes once. `tests/integration/pending-upgrade.test.sh` checks the list for this repo's
addons.

The connector repo (**VpnHood.WHMCS.Partner**) has the same `VERSION` + script + workflow, but
versions **independently**: the two ship to different WHMCS installs on their own cadence. The
Hub API contract is what couples them, not the version number.

## Update notice & package contracts

WHMCS has no update channel for third-party modules (its own updater covers the core only),
so an install can sit years behind and nobody hears about it. Every VpnHood package therefore
ships the same self-contained check, `modules/widgets/vpnhoodupdates.php`, which renders a
**VpnHood! Modules** widget on the admin dashboard and the package table on our addon pages:
what is installed, whether GitHub has a newer release, and whether the packages fit each other.
It **only reports** — installing an update stays a deliberate human act.

- **Discovery is by `vhcontract.json`**, a static file next to every module: who it is, which
  package/repo it comes from, and the cross-module contract it `provides` or `requires`. A
  static file (not a function) is the point: any module can read any other's declaration
  without loading its code, which is what lets independently shipped packages cooperate.
- **The `store` contract** is the surface `vpnhoodiap` reuses from `vpnhoodstore` (its
  `ApiService` and the service properties provisioning writes). `vpnhoodstore` declares
  `provides.store`, `vpnhoodiap` declares `requires.store`; a provider that is installed but too
  old shows as a red mismatch, a provider that is absent is a supported shape (iap on a partner
  install degrades on purpose). Bump the level only when that surface changes in a way an
  older consumer would not survive. The connector does **not** provide `store` — iap never
  reaches into it.
- **Network only from the daily cron.** Each addon's `hooks.php` registers `DailyCronJob` →
  `VpnHoodUpdateCheck::refresh()`; the cache (24 h, failures retried hourly) lives in
  `tbladdonmodules` under `vpnhoodupdates`. Pages and the widget render the cache and never
  call GitHub; "Check now" on an addon page forces a refresh. Unauthenticated GitHub API on
  purpose — it runs on installs we do not own.
- **The widget file is byte-identical in all four repos** (hub, partner, iap, sign-in) at the
  same path — the filesystem de-duplicates, the last extract wins, every copy behaves the same.
  **If you change it, change all four**, and never replace `modules/widgets/` on a server: it is
  shared with WHMCS's own widgets (`deploy-dev.sh` overlays it).
- The table groups by **package**, since that is what an admin installs; modules inside one
  package that disagree on version mark it *half-deployed* and name the stale module, and such a
  package never reads as "up to date".

## Conventions

- PHP 7.4+; WHMCS `Capsule` ORM for DB; `logModuleCall()` for diagnostics.
- WHMCS module folder names: lowercase letters/numbers, no underscores/spaces.
- Secrets stored hashed; transport assumed HTTPS.
- No PHP toolchain is configured in this environment — there is no `composer`/lint step;
  verify changes on a real WHMCS instance (see each module README's verification notes).

## Testing / verification

The integration suites in `tests/integration/` run against the dev WHMCS (see its README):
`hub-api.test.sh` (the API over HTTP, keyed and keyless ordering, reconcile, `linkOrder`),
`purchase-recovery.test.sh` (every failure path of a purchase and its recovery),
`connector-idempotency.test.sh` (the connector's side, and both directions of compatibility
with the previous releases), `refund.test.sh` (refunds, the service-action lock and the ended
guards, the connector's Refund button), `refund-memory.test.sh` (the refund memory and its
warning), `low-credit-alert.test.sh` (the low-credit email), `payment-reminder.test.sh` (no
payment reminder for an unfinished purchase's invoice), `ticket-ip.test.sh` (Clear Ticket IP
Addresses), plus the buyer lifecycle scripts.
`tests/unit/run.sh` runs the unit tests (pure PHP, e.g. `RefundPolicy`) with the dev box's PHP,
since there is none locally. By hand, against a live WHMCS:

1. Activate `vpnhoodpartnerhub`; confirm the four tables exist.
2. Create a partner linked to a WHMCS client, add credit, map a product.
3. `curl` the API: `getBalance`, then `order` — confirm an order+invoice were created,
   invoice paid from credit, credit decreased, `vpnhoodstore` provisioned a token, and a
   valid access code returned. Insufficient credit must roll back and return `402`.
   Repeat the `order` with the same `idempotencyKey`: same `upstreamOrderId`,
   `replayed: true`, credit unchanged.
4. Exercise `renew`/`suspend`/`unsuspend`/`terminate` and confirm effects + module log.
5. `refund` a new order: the service Terminated, the key disabled, the price back on the credit
   with one `Partner Hub refund of order #N (invoice #M)` row; a repeat returns nothing more.
