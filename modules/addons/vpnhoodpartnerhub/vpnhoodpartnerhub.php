<?php

/**
 * VpnHood! Partner Hub
 *
 * Upstream (wholesale) addon installed on OUR WHMCS. It lets external partners
 * (who run their OWN WHMCS with the "VpnHood Partner" connector module) place
 * orders against our WHMCS on behalf of their own customers, paying from the
 * partner's native WHMCS credit balance. Provisioning is delegated to the
 * existing "vpnhoodstore" server module, which talks to the VpnHood access server.
 *
 * This addon only adds: partner management (auth + allowed products) and a
 * partner-scoped REST API. It does NOT reimplement credit (native WHMCS credit
 * is the spend limit) or provisioning (vpnhoodstore/Helper do that).
 *
 * @see modules/servers/vpnhoodstore/  provisioning path that is reused
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/lib/ApiException.php';
require_once __DIR__ . '/lib/PartnerRepository.php';
require_once __DIR__ . '/lib/PartnerApiController.php';

use WHMCS\Module\Addon\VpnHoodPartnerHub\LowCreditAlert;
use WHMCS\Module\Addon\VpnHoodPartnerHub\PartnerRepository;
use WHMCS\Module\Addon\VpnHoodPartnerHub\PurchaseProcessor;
use WHMCS\Module\Addon\VpnHoodPartnerHub\PurchaseRepository;

/**
 * Addon configuration / metadata.
 */
function vpnhoodpartnerhub_config(): array
{
    return [
        'name'        => 'VpnHood! Partner Hub',
        'description' => 'Wholesale partner gateway: lets external partner WHMCS installs order and provision VpnHood keys against this WHMCS using the partner\'s native credit balance.',
        'version'     => '1.2.47',
        'author'      => 'VpnHood',
        'fields'      => [
            'RequireIpAllowlist' => [
                'FriendlyName' => 'Require IP Allowlist',
                'Type'         => 'yesno',
                'Description'  => 'When enabled, a partner can only call the API from an IP listed on their record. Partners with an empty allowlist are rejected.',
                'Default'      => 'no',
            ],
            'DefaultCurrency' => [
                'FriendlyName' => 'Reference Currency Code',
                'Type'         => 'text',
                'Size'         => '6',
                'Description'  => 'ISO currency code shown in the admin balance view (informational only). Example: USD',
                'Default'      => 'USD',
            ],
            'OrderGateway' => [
                'FriendlyName' => 'Order Payment Gateway',
                'Type'         => 'text',
                'Size'         => '25',
                'Description'  => 'System name of an active payment gateway to tag partner order invoices with (e.g. banktransfer). Invoices are still settled from the partner\'s credit balance; this only labels them. Leave blank to use the WHMCS default.',
                'Default'      => '',
            ],
            'PartnerRefundDays' => [
                'FriendlyName' => 'Partner Refund Window (days)',
                'Type'         => 'text',
                'Size'         => '4',
                'Description'  => 'Days after payment in which a partner can refund a newly bought key through the API: the key ends and its price returns to the partner\'s credit. Renewals are never refundable this way. 0 turns partner refunds off.',
                'Default'      => '7',
            ],
            'PartnerLogRetentionDays' => [
                'FriendlyName' => 'API Log Retention (days)',
                'Type'         => 'text',
                'Size'         => '4',
                'Description'  => 'Days the partner API log keeps each call: the partner\'s address, the request and the answer, delivered keys included. The daily cleanup deletes older calls.',
                'Default'      => '90',
            ],
            'OwnBrandName' => [
                'FriendlyName' => 'Own Brand Name',
                'Type'         => 'text',
                'Size'         => '30',
                'Description'  => 'Compatibility label for your apps before the Manager default brand is available. Leave blank for your company name.',
                'Default'      => '',
            ],
            'LowCreditThreshold' => [
                'FriendlyName' => 'Low Credit Alert Threshold',
                'Type'         => 'text',
                'Size'         => '8',
                'Description'  => 'When a Hub order or renewal takes a partner\'s credit below this amount (in the partner\'s currency), the partner gets the "' . LowCreditAlert::TEMPLATE . '" email, once: the next one only after their credit has been back at or above it. 0 turns the alert off.',
                'Default'      => '100',
            ],
        ],
    ];
}

/**
 * Create the database tables and the low-credit email template on activation, each in its
 * current shape. The Hub has no upgrade step: a change an existing install needs is made there
 * by hand.
 */
function vpnhoodpartnerhub_activate(): array
{
    try {
        $schema = Capsule::schema();

        if (!$schema->hasTable('mod_vpnhood_partners')) {
            $schema->create('mod_vpnhood_partners', function ($table) {
                $table->increments('id');
                $table->integer('client_id')->unsigned()->index();
                $table->string('name');
                $table->string('api_key', 64)->unique();
                $table->string('api_secret_hash');
                $table->enum('status', ['active', 'suspended'])->default('active');
                $table->text('ip_allowlist')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }

        if (!$schema->hasTable('mod_vpnhood_partner_products')) {
            $schema->create('mod_vpnhood_partner_products', function ($table) {
                $table->increments('id');
                $table->integer('partner_id')->unsigned()->index();
                $table->string('downstream_ref')->index(); // partner-facing product identifier
                $table->integer('whmcs_product_id')->unsigned(); // our product (tblproducts.id)
                $table->integer('billing_cycle_months')->unsigned()->default(1);
                $table->boolean('enabled')->default(true);
                $table->unique(['partner_id', 'downstream_ref']);
            });
        }

        if (!$schema->hasTable('mod_vpnhood_partner_log')) {
            $schema->create('mod_vpnhood_partner_log', function ($table) {
                $table->increments('id');
                $table->integer('partner_id')->unsigned()->nullable()->index();
                $table->string('action', 64)->nullable();
                $table->string('remote_ip', 64)->nullable();
                $table->integer('http_status')->unsigned()->nullable();
                $table->text('request')->nullable();
                $table->text('response')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        (new PurchaseRepository())->createTable();
        (new PartnerRepository())->createBrandsTable();
        LowCreditAlert::createTemplate();

        return [
            'status'      => 'success',
            'description' => 'VpnHood Partner Hub tables and email template created successfully.',
        ];
    } catch (\Throwable $e) {
        return [
            'status'      => 'error',
            'description' => 'Unable to create tables: ' . $e->getMessage(),
        ];
    }
}

/**
 * Deactivation preserves all data. Partners' API keys/secrets, product mappings and the
 * audit log live only in these tables — dropping them here once silently destroyed every
 * partner credential during a routine deactivate/reactivate, breaking all connectors
 * (their stored API keys no longer matched anything). Reactivation is harmless: activate()
 * only creates tables that do not exist. To remove the module's data permanently, drop the
 * mod_vpnhood_partner_log / mod_vpnhood_partner_purchases / mod_vpnhood_partner_brands /
 * mod_vpnhood_partner_products / mod_vpnhood_partners tables manually after uninstalling.
 */
function vpnhoodpartnerhub_deactivate(): array
{
    return [
        'status'      => 'success',
        'description' => 'VpnHood Partner Hub deactivated. Partner data and tables were preserved;'
            . ' reactivating restores full operation with the same API credentials.',
    ];
}

/**
 * The upgrade WHMCS has not run yet. WHMCS records an addon's new version, and runs its _upgrade()
 * where it has one, only when an admin opens Addon Modules, so an update made by extracting files
 * went unrecorded until someone did; the cron hook (hooks.php) calls this, so an update is
 * recorded within one cron run. WHMCS's own contract: _upgrade() gets the version that was
 * installed, and runs only for a newer one. An inactive addon has no version row.
 */
function vpnhoodpartnerhub_runPendingUpgrade(): void
{
    $installed = Capsule::table('tbladdonmodules')
        ->where('module', 'vpnhoodpartnerhub')->where('setting', 'version')->value('value');
    $config = vpnhoodpartnerhub_config();
    if ($installed === null || (string) $installed === $config['version']) {
        return;
    }

    $upgrade = 'vpnhoodpartnerhub_upgrade';
    if (function_exists($upgrade) && version_compare($config['version'], (string) $installed, '>')) {
        $upgrade(['version' => (string) $installed]);
    }
    Capsule::table('tbladdonmodules')
        ->where('module', 'vpnhoodpartnerhub')->where('setting', 'version')
        ->update(['value' => $config['version']]);
    logActivity("{$config['name']} updated from $installed to {$config['version']}.");
}

/**
 * Per-admin-session CSRF token for this addon's state-changing POST forms.
 * Stored in the WHMCS admin session; compared in constant time on POST.
 */
function vpnhoodpartnerhub_csrfToken(): string
{
    if (empty($_SESSION['vpnhoodpartnerhub_csrf'])) {
        $_SESSION['vpnhoodpartnerhub_csrf'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['vpnhoodpartnerhub_csrf'];
}

/** Hidden token field to embed in every POST form. */
function vpnhoodpartnerhub_csrfField(): string
{
    return '<input type="hidden" name="token" value="' . htmlspecialchars(vpnhoodpartnerhub_csrfToken()) . '">';
}

/**
 * Reject a POST whose CSRF token is missing or does not match the session token.
 *
 * @throws \RuntimeException
 */
function vpnhoodpartnerhub_assertCsrf(): void
{
    $token = $_POST['token'] ?? '';
    if (!is_string($token) || $token === '' || empty($_SESSION['vpnhoodpartnerhub_csrf'])
        || !hash_equals((string) $_SESSION['vpnhoodpartnerhub_csrf'], $token)) {
        throw new \RuntimeException('Invalid or expired security token. Please reload the page and try again.');
    }
}

/**
 * Admin area output: partner management UI.
 */
function vpnhoodpartnerhub_output(array $vars): void
{
    $repo = new PartnerRepository();
    $modulelink = $vars['modulelink'];
    $action = $_REQUEST['action'] ?? 'list';
    $notice = '';
    $noticeType = 'info';

    // -- Handle POST actions ------------------------------------------------
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            vpnhoodpartnerhub_assertCsrf();
            $sub = $_POST['do'] ?? '';
            if ($sub === 'save') {
                $partnerId = (int) ($_POST['id'] ?? 0);
                $clientId = (int) ($_POST['client_id'] ?? 0);
                if ($clientId <= 0) {
                    throw new \RuntimeException('Please select a WHMCS client for this partner.');
                }
                $data = [
                    'client_id'    => $clientId,
                    'name'         => $repo->clientDisplayName($clientId),
                    'status'       => ($_POST['status'] ?? 'active') === 'suspended' ? 'suspended' : 'active',
                    'ip_allowlist' => trim($_POST['ip_allowlist'] ?? ''),
                ];

                if ($partnerId > 0) {
                    $repo->updatePartner($partnerId, $data);
                    $notice = 'Partner updated.';
                } else {
                    $created = $repo->createPartner($data);
                    $partnerId = $created['id'];
                    $notice = 'Partner created. API Key: <code>' . htmlspecialchars($created['api_key'])
                        . '</code> &nbsp; API Secret (shown once): <code>' . htmlspecialchars($created['api_secret'])
                        . '</code>';
                }
                $noticeType = 'success';
                $action = 'edit';
                $_REQUEST['id'] = $partnerId;
            } elseif ($sub === 'regen') {
                $partnerId = (int) $_POST['id'];
                $secret = $repo->regenerateSecret($partnerId);
                $notice = 'New API Secret (shown once): <code>' . htmlspecialchars($secret) . '</code>';
                $noticeType = 'success';
                $action = 'edit';
                $_REQUEST['id'] = $partnerId;
            } elseif ($sub === 'product_add') {
                $partnerId = (int) $_POST['partner_id'];
                $productId = (int) ($_POST['whmcs_product_id'] ?? 0);
                if ($productId <= 0) {
                    throw new \RuntimeException('Please select a product.');
                }
                if ($repo->productMappingExists($partnerId, $productId)) {
                    throw new \RuntimeException('That product is already mapped to this partner.');
                }
                $repo->addProductMapping($partnerId, [
                    'downstream_ref'       => (string) $productId,
                    'whmcs_product_id'     => $productId,
                    'billing_cycle_months' => $repo->productBillingCycleMonths($productId),
                    'enabled'              => 1,
                ]);
                $notice = 'Product added.';
                $noticeType = 'success';
                $action = 'edit';
                $_REQUEST['id'] = $partnerId;
            } elseif ($sub === 'product_delete') {
                $repo->deleteProductMapping((int) $_POST['mapping_id']);
                $notice = 'Product mapping removed.';
                $noticeType = 'success';
                $action = 'edit';
                $_REQUEST['id'] = (int) $_POST['partner_id'];
            } elseif ($sub === 'brand_add') {
                $partnerId = (int) $_POST['partner_id'];
                $brandId = trim((string) ($_POST['brand_id'] ?? ''));
                $catalog = $repo->brandCatalog();
                if ($repo->getPartner($partnerId) === null || $catalog['defaultBrandId'] === null
                    || !isset($catalog['names'][$brandId])) {
                    throw new \RuntimeException('Please select an existing partner and brand.');
                }
                $repo->assignBrand($partnerId, $brandId);
                $notice = 'Brand added.';
                $noticeType = 'success';
                $action = 'edit';
                $_REQUEST['id'] = $partnerId;
            } elseif ($sub === 'brand_delete') {
                $partnerId = (int) $_POST['partner_id'];
                $repo->unassignBrand($partnerId, (string) ($_POST['brand_id'] ?? ''));
                $notice = 'Brand removed.';
                $noticeType = 'success';
                $action = 'edit';
                $_REQUEST['id'] = $partnerId;
            } elseif ($sub === 'partner_delete') {
                $repo->deletePartner((int) $_POST['id']);
                $notice = 'Partner removed.';
                $noticeType = 'success';
                $action = 'list';
            } elseif ($sub === 'purchase_retry' || $sub === 'purchase_release') {
                $partnerId = (int) ($_POST['partner_id'] ?? 0);
                $partner = $repo->getPartner($partnerId);
                if ($partner === null) {
                    throw new \RuntimeException('Partner not found.');
                }
                $processor = new PurchaseProcessor($repo, new PurchaseRepository(), $partner);
                $purchaseId = (int) ($_POST['purchase_id'] ?? 0);
                $notice = htmlspecialchars($sub === 'purchase_retry'
                    ? $processor->retry($purchaseId)
                    : $processor->release($purchaseId, !empty($_POST['refund_done'])));
                $action = 'edit';
                $_REQUEST['id'] = $partnerId;
            }
        } catch (\Throwable $e) {
            $notice = 'Error: ' . htmlspecialchars($e->getMessage());
            $noticeType = 'danger';
        }
    }

    if ($notice !== '') {
        echo '<div class="alert alert-' . $noticeType . '">' . $notice . '</div>';
    }

    if ($action === 'edit' || $action === 'new') {
        vpnhoodpartnerhub_renderEditForm($repo, $modulelink, (int) ($_REQUEST['id'] ?? 0), $vars);
    } else {
        vpnhoodpartnerhub_renderList($repo, $modulelink);
    }
}

/**
 * Render the partner list view.
 */
function vpnhoodpartnerhub_renderList(PartnerRepository $repo, string $modulelink): void
{
    $partners = $repo->allPartnersWithBalance();

    $attention = [];
    foreach ((new PurchaseRepository())->needingAttention(null) as $purchase) {
        $attention[(int) $purchase['partner_id']] = ($attention[(int) $purchase['partner_id']] ?? 0) + 1;
    }
    foreach ($attention as $partnerId => $count) {
        echo '<div class="alert alert-warning">Partner #' . $partnerId . ' has <b>' . $count
            . '</b> purchase(s) needing attention. <a href="' . $modulelink . '&action=edit&id=' . $partnerId
            . '#vh-attention">Review them</a>.</div>';
    }

    echo '<p><a href="' . $modulelink . '&action=new" class="btn btn-primary">+ Add Partner</a></p>';
    echo '<table class="table table-striped"><thead><tr>'
        . '<th>ID</th><th>Client</th><th>API Key</th>'
        . '<th>Status</th><th>Credit Balance</th><th>Products</th><th></th></tr></thead><tbody>';

    if (empty($partners)) {
        echo '<tr><td colspan="7" class="text-center text-muted">No partners yet.</td></tr>';
    }

    foreach ($partners as $p) {
        $badge = $p['status'] === 'active' ? 'success' : 'default';
        $clientUrl = 'clientssummary.php?userid=' . (int) $p['client_id'];
        echo '<tr>'
            . '<td>' . (int) $p['id'] . '</td>'
            . '<td><a href="' . $clientUrl . '">#' . (int) $p['client_id'] . ' '
            . htmlspecialchars($p['client_name']) . '</a></td>'
            . '<td><code>' . htmlspecialchars($p['api_key']) . '</code></td>'
            . '<td><span class="label label-' . $badge . '">' . htmlspecialchars($p['status']) . '</span></td>'
            . '<td>' . htmlspecialchars($p['balance_formatted']) . '</td>'
            . '<td>' . (int) $p['product_count'] . '</td>'
            . '<td><a class="btn btn-sm btn-default" href="' . $modulelink . '&action=edit&id=' . (int) $p['id'] . '">Manage</a> '
            . '<form method="post" action="' . $modulelink . '" style="display:inline"'
            . ' onsubmit="return confirm(\'Delete this partner? Its product mappings, purchase records and logs are removed. This cannot be undone.\');">'
            . vpnhoodpartnerhub_csrfField()
            . '<input type="hidden" name="do" value="partner_delete">'
            . '<input type="hidden" name="id" value="' . (int) $p['id'] . '">'
            . '<button type="submit" class="btn btn-sm btn-danger">Delete</button></form></td>'
            . '</tr>';
    }

    echo '</tbody></table>';
}

/**
 * Render the create/edit partner form (and product mappings when editing).
 */
function vpnhoodpartnerhub_renderEditForm(PartnerRepository $repo, string $modulelink, int $partnerId, array $vars): void
{
    $partner = $partnerId > 0 ? $repo->getPartner($partnerId) : null;
    $isEdit = $partner !== null;

    echo '<p><a href="' . $modulelink . '" class="btn btn-default btn-sm">&laquo; Back to list</a></p>';
    echo '<h3>' . ($isEdit ? 'Edit Partner' : 'New Partner') . '</h3>';

    echo '<form method="post" action="' . $modulelink . '">';
    echo vpnhoodpartnerhub_csrfField();
    echo '<input type="hidden" name="do" value="save">';
    echo '<input type="hidden" name="id" value="' . ($isEdit ? (int) $partner['id'] : 0) . '">';

    $clients = $repo->whmcsClients();
    $currentClientId = $isEdit ? (int) $partner['client_id'] : 0;
    echo '<div class="form-group"><label>WHMCS Client (holds the credit balance)</label>'
        . '<select id="vh-client-select" name="client_id" class="form-control" required>';
    echo '<option value="">— Select a client —</option>';
    foreach ($clients as $c) {
        $selected = ((int) $c['id'] === $currentClientId) ? ' selected' : '';
        echo '<option value="' . (int) $c['id'] . '"' . $selected . '>' . htmlspecialchars($c['label']) . '</option>';
    }
    echo '</select>'
        . '<p class="help-block">The client account in THIS WHMCS whose credit balance is charged for the'
        . ' partner\'s orders. The partner name is taken from this client.</p></div>';
    // Upgrade to a searchable dropdown when the WHMCS admin select2 is available; a plain select otherwise.
    echo '<script>if (window.jQuery && jQuery.fn.select2) {'
        . ' jQuery(function(){ jQuery("#vh-client-select").select2({width:"100%"}); }); }</script>';
    echo '<div class="form-group"><label>Status</label><select name="status" class="form-control">'
        . '<option value="active"' . ($isEdit && $partner['status'] === 'active' ? ' selected' : '') . '>Active</option>'
        . '<option value="suspended"' . ($isEdit && $partner['status'] === 'suspended' ? ' selected' : '') . '>Suspended</option>'
        . '</select></div>';
    echo '<div class="form-group"><label>IP Allowlist (comma separated, optional)</label>'
        . '<input type="text" name="ip_allowlist" class="form-control" value="'
        . ($isEdit ? htmlspecialchars($partner['ip_allowlist']) : '') . '"></div>';
    echo '<button type="submit" class="btn btn-primary">Save</button>';
    echo '</form>';

    if (!$isEdit) {
        return;
    }

    // -- Credentials --------------------------------------------------------
    echo '<hr><h4>API Credentials</h4>';
    echo '<p>API Key: <code>' . htmlspecialchars($partner['api_key']) . '</code></p>';
    echo '<form method="post" action="' . $modulelink . '" onsubmit="return confirm(\'Regenerate the API secret? The current secret stops working immediately.\');">';
    echo vpnhoodpartnerhub_csrfField();
    echo '<input type="hidden" name="do" value="regen"><input type="hidden" name="id" value="' . (int) $partner['id'] . '">';
    echo '<button type="submit" class="btn btn-warning btn-sm">Regenerate Secret</button>';
    echo '</form>';

    // -- Product mappings ---------------------------------------------------
    echo '<hr><h4>Allowed Products</h4>';
    $mappings = $repo->getProductMappings($partnerId);
    echo '<table class="table table-condensed"><thead><tr>'
        . '<th>Product</th><th>Payment Type</th><th>Available Cycles</th><th>Multi Qty</th><th></th></tr></thead><tbody>';
    if (empty($mappings)) {
        echo '<tr><td colspan="5" class="text-muted">No products mapped. Partner cannot order until at least one is added.</td></tr>';
    }
    foreach ($mappings as $m) {
        $payType = $repo->productPaymentType((int) $m['whmcs_product_id']);
        // Cycles only exist for recurring products; a one-time price lives in the
        // "monthly" pricing column and must not render as a phantom Monthly cycle.
        $cyclesText = '—';
        if ($payType === 'recurring') {
            $cycles = $repo->productAvailableCycles((int) $m['whmcs_product_id']);
            $cyclesText = $cycles ? implode(', ', $cycles) : '—';
        }
        echo '<tr>'
            . '<td>#' . (int) $m['whmcs_product_id'] . ' ' . htmlspecialchars($m['product_name']) . '</td>'
            . '<td>' . htmlspecialchars(vpnhoodpartnerhub_payTypeLabel($payType)) . '</td>'
            . '<td>' . htmlspecialchars($cyclesText) . '</td>'
            . '<td>' . ($repo->productAllowsMultipleQuantities((int) $m['whmcs_product_id']) ? 'Yes' : '—') . '</td>'
            . '<td><form method="post" action="' . $modulelink . '" style="margin:0">'
            . vpnhoodpartnerhub_csrfField()
            . '<input type="hidden" name="do" value="product_delete">'
            . '<input type="hidden" name="partner_id" value="' . (int) $partner['id'] . '">'
            . '<input type="hidden" name="mapping_id" value="' . (int) $m['id'] . '">'
            . '<button class="btn btn-xs btn-danger">Delete</button></form></td>'
            . '</tr>';
    }
    echo '</tbody></table>';

    // Add mapping form: pick a product; its billing cycle is derived automatically.
    $products = $repo->whmcsProducts();
    echo '<form method="post" action="' . $modulelink . '" class="form-inline">';
    echo vpnhoodpartnerhub_csrfField();
    echo '<input type="hidden" name="do" value="product_add"><input type="hidden" name="partner_id" value="' . (int) $partner['id'] . '">';
    echo '<select name="whmcs_product_id" class="form-control" required>';
    echo '<option value="">— Select a product —</option>';
    foreach ($products as $prod) {
        echo '<option value="' . (int) $prod['id'] . '">#' . (int) $prod['id'] . ' ' . htmlspecialchars($prod['name'])
            . ' — ' . htmlspecialchars(vpnhoodpartnerhub_payTypeLabel((string) ($prod['paytype'] ?? ''))) . '</option>';
    }
    echo '</select> ';
    echo '<button class="btn btn-success">Add Product</button>';
    echo '</form>';

    vpnhoodpartnerhub_renderBrands($repo, $modulelink, $partner);
    vpnhoodpartnerhub_renderAttention($modulelink, $partner);
}

/**
 * Every grant belongs to this partner. The same brand may also be granted to other partners.
 */
function vpnhoodpartnerhub_renderBrands(PartnerRepository $repo, string $modulelink, array $partner): void
{
    echo '<hr><h4>Brands</h4>';
    if (!$repo->supportsBrands()) {
        echo '<div class="alert alert-warning">This install has no brands yet: add them once with the command in'
            . ' the addon README\'s <b>Brands</b> section.</div>';
        return;
    }
    $defaultBrandId = null;
    $names = [];
    $held = $repo->partnerBrandIds((int) $partner['id']);
    $heldIds = $held; // as the access manager gives them now
    try {
        $catalog = $repo->brandCatalog();
        $heldIds = array_map($repo->currentBrandId(...), $held);
        $defaultBrandId = $catalog['defaultBrandId'];
        $names = $catalog['names'];
    } catch (\Throwable $e) {
        echo '<div class="alert alert-danger">Could not load the brands: ' . htmlspecialchars($e->getMessage()) . '</div>';
    }

    echo '<p class="help-block">The partner can order only the brands you grant here. Multiple partners may share a brand.</p>';
    echo '<table class="table table-condensed"><thead><tr><th>Brand</th><th>Id</th><th></th></tr></thead><tbody>';
    if ($held === []) {
        echo '<tr><td colspan="3" class="text-muted">No brands granted.</td></tr>';
    }
    foreach ($held as $i => $brandId) {
        echo '<tr>'
            . '<td>' . htmlspecialchars($names[$heldIds[$i]] ?? '(unavailable)')
            . ($heldIds[$i] === $defaultBrandId ? ' (project default)' : '') . '</td>'
            . '<td><code>' . htmlspecialchars($brandId) . '</code></td>'
            . '<td><form method="post" action="' . $modulelink . '" style="margin:0" onsubmit="return confirm('
            . '\'Remove this brand? The keys sold with it keep it; the partner can no longer order it.\');">'
            . vpnhoodpartnerhub_csrfField()
            . '<input type="hidden" name="do" value="brand_delete">'
            . '<input type="hidden" name="partner_id" value="' . (int) $partner['id'] . '">'
            . '<input type="hidden" name="brand_id" value="' . htmlspecialchars($brandId) . '">'
            . '<button class="btn btn-xs btn-danger">Remove</button></form></td>'
            . '</tr>';
    }
    echo '</tbody></table>';

    if ($defaultBrandId === null) {
        return;
    }
    $available = array_diff_key($names, array_flip($heldIds));
    if ($available === []) {
        echo '<p class="text-muted">This partner already has every brand in the project.</p>';
        return;
    }
    echo '<form method="post" action="' . $modulelink . '" class="form-inline">';
    echo vpnhoodpartnerhub_csrfField();
    echo '<input type="hidden" name="do" value="brand_add"><input type="hidden" name="partner_id" value="' . (int) $partner['id'] . '">';
    echo '<select name="brand_id" class="form-control" required>';
    echo '<option value="">— Select a brand —</option>';
    foreach ($available as $brandId => $name) {
        echo '<option value="' . htmlspecialchars((string) $brandId) . '">' . htmlspecialchars($name)
            . ((string) $brandId === $defaultBrandId ? ' (project default)' : '') . '</option>';
    }
    echo '</select> ';
    echo '<button class="btn btn-success">Add Brand</button>';
    echo '</form>';
}

/**
 * Purchases a person must finish or close: needs_reconciliation, and requests that died
 * midway. Retry only re-checks and reads the key; Release frees a key once nothing it bought
 * remains. Neither orders, pays or provisions — that stays with the person, on the service.
 */
function vpnhoodpartnerhub_renderAttention(string $modulelink, array $partner): void
{
    $purchases = (new PurchaseRepository())->needingAttention((int) $partner['id']);
    echo '<hr><h4 id="vh-attention">Purchases needing attention</h4>';
    if ($purchases === []) {
        echo '<p class="text-muted">None. Every purchase of this partner finished or was rolled back.</p>';
        return;
    }

    $clientId = (int) $partner['client_id'];
    echo '<table class="table table-condensed"><thead><tr><th>Purchase</th><th>Reference / key</th>'
        . '<th>Order / invoice / service</th><th>State</th><th>Problem</th><th></th></tr></thead><tbody>';
    foreach ($purchases as $p) {
        $links = [];
        if ((int) $p['order_id'] > 0) {
            $links[] = '<a href="orders.php?action=view&id=' . (int) $p['order_id'] . '">order #' . (int) $p['order_id'] . '</a>';
        }
        if ((int) $p['invoice_id'] > 0) {
            $links[] = '<a href="invoices.php?action=edit&id=' . (int) $p['invoice_id'] . '">invoice #' . (int) $p['invoice_id'] . '</a>';
        }
        if ((int) $p['service_id'] > 0) {
            $links[] = '<a href="clientsservices.php?userid=' . $clientId . '&id=' . (int) $p['service_id'] . '">service #'
                . (int) $p['service_id'] . '</a>';
        }
        $hidden = vpnhoodpartnerhub_csrfField()
            . '<input type="hidden" name="partner_id" value="' . (int) $partner['id'] . '">'
            . '<input type="hidden" name="purchase_id" value="' . (int) $p['id'] . '">';
        echo '<tr>'
            . '<td>#' . (int) $p['id'] . '<br><small class="text-muted">' . htmlspecialchars((string) $p['updated_at']) . '</small></td>'
            . '<td>' . htmlspecialchars((string) $p['customer_reference']) . '<br><small class="text-muted">'
            . htmlspecialchars((string) ($p['idempotency_key'] ?? '(no key)')) . '</small></td>'
            . '<td>' . ($links ? implode('<br>', $links) : '—') . '</td>'
            . '<td>' . htmlspecialchars(str_replace('_', ' ', (string) $p['state'])) . '</td>'
            . '<td style="max-width:28em">' . htmlspecialchars((string) ($p['last_error'] ?: 'the request stopped midway')) . '</td>'
            . '<td style="white-space:nowrap">'
            . '<form method="post" action="' . $modulelink . '" style="margin-bottom:4px">' . $hidden
            . '<input type="hidden" name="do" value="purchase_retry"><button class="btn btn-xs btn-primary">Retry</button></form>'
            . '<form method="post" action="' . $modulelink . '" onsubmit="return confirm(\'Release this purchase? Its key will buy a NEW order on the next request.\');">'
            . $hidden . '<input type="hidden" name="do" value="purchase_release">'
            . '<label style="font-weight:normal"><input type="checkbox" name="refund_done" value="1"> Refund done</label> '
            . '<button class="btn btn-xs btn-default">Release</button></form>'
            . '</td></tr>';
    }
    echo '</tbody></table>';

    echo '<details><summary><b>Paid but not provisioned: what to check before pressing Create on the service</b></summary>'
        . '<p>A token request can outlive the request that sent it, and the Hub never repeats provisioning, so a'
        . ' second Create could mint a second key. An error message alone proves nothing either: the module can'
        . ' create the token and then fail reading its code or saving its id. Establish what the original token'
        . ' creation did first, for this customer id and order id:</p><ol>'
        . '<li><b>The tokens of this customer and order</b> on the access server (VpnHood! MANAGER, or'
        . ' <code>GET /api/projects/{projectId}/access-keys?customerId=…&amp;orderId=…&amp;shopId=WHMCS</code>).'
        . ' A token there is the outcome.</li>'
        . '<li><b>Nothing listed?</b> Then only a finished request makes that final: the access server\'s request log'
        . ' must show every <code>POST …/projects/{projectId}/access-keys</code>, or <code>…/access-tokens</code>'
        . ' as older modules call it, since the order was'
        . ' placed with its "Request finished" line (or the service restarted since).</li>'
        . '<li><b>Why it failed</b>: WHMCS\'s Activity Log ("Module Create Failed - Service ID: …") and Utilities →'
        . ' Module Queue name the error; the Module Log has the details when module debug logging is on. The'
        . ' purchase\'s problem text above repeats it. Do not use the Module Queue\'s Retry — it is a Create.</li></ol>'
        . '<p>A token exists → store its id on the service (<code>accessTokenId</code>; <code>bulkDelivery</code> = yes for'
        . ' a batch) and set the service Active — <b>never press Create then</b>. Confirmed no token, and every request'
        . ' finished → press Create on the service. Then <b>Retry</b> here. Anything unresolved stays here.</p></details>';
}

/** Human label for a WHMCS "Payment Type" (free|onetime|recurring). */
function vpnhoodpartnerhub_payTypeLabel(string $paytype): string
{
    $labels = ['free' => 'Free', 'onetime' => 'One Time', 'recurring' => 'Recurring'];
    return $labels[strtolower(trim($paytype))] ?? 'Recurring';
}
