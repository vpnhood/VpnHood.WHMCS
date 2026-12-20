<?php

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

/** * Even on latest WHMCS, manual require is the safest "fallback"
 * to ensure functions are available during Cron and API calls.
 */
require_once __DIR__ . '/lib/Helper.php';
require_once __DIR__ . '/lib/ApiService.php';

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\VpnHoodStore\ApiService;
use WHMCS\Module\Server\VpnHoodStore\Helper;

function vpnhoodstore_MetaData(): array {
    return array(
        'DisplayName' => 'VpnHood Store Integration',
        'APIVersion' => '1.0.0', // Use API Version 1.1
        'RequiresServer' => false, // Set true if the module requires a server to work
    );
}

/*** Fetch the access code options from the API for product settings in the admin area. ***/
function vpnhoodstore_ConfigOptions(array $params = []): array {
    try {
        $apiService = new ApiService();
        $serverFarms = $apiService->getServerFarms();
        $accessTokenProfiles = $apiService->getAccessTokenProfiles();
        $accessTokenGroups = $apiService->getAccessTokenGroups();

        // Build options array from server farms.
        $serverFarmOptions = [];
        foreach ($serverFarms as $item) {
            $serverFarmOptions[$item->serverFarm->serverFarmId] = $item->serverFarm->serverFarmName;
        }

        // Build options array from access token profiles.
        $accessTokenProfileOptions = [];
        foreach ($accessTokenProfiles as $item) {
            $accessTokenProfileOptions[$item->accessTokenProfileId] = $item->accessTokenProfileName;
        }
        $accessTokenProfileOptions = vpnhoodstore_keepSavedOption($accessTokenProfileOptions,
            vpnhoodstore_savedOption($params, 'configoption3'), $apiService->currentAccessTokenProfileId(...),
            'Configured profile (unavailable)');

        // Build options array from access token groups.
        $accessTokenGroupOptions = [];
        $accessTokenGroupOptions[0] = 'None'; // Add a default option for "None"
        foreach ($accessTokenGroups as $item) {
            $accessTokenGroupOptions[$item->accessTokenGroupId] = $item->accessTokenGroupName;
        }
        $accessTokenGroupOptions = vpnhoodstore_keepSavedOption($accessTokenGroupOptions,
            vpnhoodstore_savedOption($params, 'configoption5'), $apiService->currentAccessTokenGroupId(...),
            'Configured group (unavailable)');

        // Build options array for token delivery methods. Keys are explicit because WHMCS
        // stores the *key* in configoptionN, and Helper::isCsvTokenDelivery() compares on it.
        $tokenDeliveryMethods = [0 => "Normal", 1 => "CSV"];

        // Reseller (Scaling Service) heads-up, folded into a real field's description so it
        // renders reliably (a separate 'none' field is not always shown by WHMCS).
        $scalingNotice = vpnhoodstore_scalingServiceNotice($params);

        return [
            "serverFarmId" => [
                "FriendlyName" => "Server Farm",
                "Type" => "dropdown",
                "Options" => $serverFarmOptions,
                "Default" => "",
            ],
            "accessTokenName" => [
                "FriendlyName" => "Access Token Name",
                "Type" => "text",
                "Size" => "30",
                "Description" => "The name you want to use to create tokens.",
                "Default" => "VpnHood Official",
            ],
            "accessTokenProfilesId" => [
                "FriendlyName" => "Access Token Profile",
                "Type" => "dropdown",
                "Options" => $accessTokenProfileOptions,
                "Default" => "",
            ],
            "tokenDelivery" => [
                "FriendlyName" => "Token Delivery Method",
                "Type" => "dropdown",
                "Options" => $tokenDeliveryMethods,
                "Description" => "The CSV is for the resellers and returns a download link in the client area.",
                "Default" => 0,
            ],
            "accessTokenGroupsId" => [
                "FriendlyName" => "Access Token Groups",
                "Type" => "dropdown",
                "Options" => $accessTokenGroupOptions,
                "Description" => "Optional (If this product is for resellers only, it is better to select the Reseller option so that it can be separated in the Manager panel.)" . $scalingNotice,
                "Default" => "",
            ],
            "brandId" => vpnhoodstore_brandOption($apiService, $params), // configoption6
        ];
    }
    catch (Exception $e) {
        logModuleCall('vpnhoodstore', __FUNCTION__, $e->getMessage(), $e->getTraceAsString());
        return [
            "error" => [
                "FriendlyName" => "VpnHoodStore ConfigOption Error",
                "Type" => "none",
                "Description" => "<div class='alert alert-danger' style='margin-bottom: 0;'>No Config found in the <b>System Settings > Addon Modules > VpnHood! MANAGER Configuration</b></div>",
            ],
        ];
    }
}

/** A product's saved setting; WHMCS does not always hand it over while it renders the Module Settings. */
function vpnhoodstore_savedOption(array $params, string $name): string {
    $productId = (int) ($params['pid'] ?? ($_REQUEST['id'] ?? 0));
    return trim((string) ($productId > 0
        ? Capsule::table('tblproducts')->where('id', $productId)->value($name)
        : ($params[$name] ?? '')));
}

/**
 * The saved choice stays the selected one. WHMCS selects by the option's key, shows the first option where no key
 * matches, and then saves that one with the product. So an id saved as a number, before the Manager gave GUIDs, takes
 * the place of its GUID in the list, and one the Manager no longer has is listed as unavailable.
 */
function vpnhoodstore_keepSavedOption(array $options, string $saved, callable $currentId, string $unavailable): array {
    if ($saved === '' || isset($options[$saved])) {
        return $options;
    }
    try {
        $current = $currentId($saved);
    } catch (Exception $e) {
        logModuleCall('vpnhoodstore', __FUNCTION__, $saved, $e->getMessage());
        $current = $saved;
    }
    if (!isset($options[$current])) {
        return $options + [$saved => $unavailable];
    }
    $kept = [];
    foreach ($options as $id => $name) {
        $kept[(string) $id === $current ? $saved : $id] = $name;
    }
    return $kept;
}

/** Keep the other settings editable, including any saved brand, while the Manager catalog is unavailable. */
function vpnhoodstore_brandOption(ApiService $apiService, array $params): array {
    $description = 'Choose the brand of the keys this product sells. Leave blank to use the project default.';
    $options = ['' => 'Project default'];
    try {
        $catalog = $apiService->getBrandCatalog();
        $options += $catalog['names'];
    } catch (Exception $e) {
        logModuleCall('vpnhoodstore', 'brands', '', $e->getMessage());
        $description .= ' The brand list is temporarily unavailable.';
    }

    $options = vpnhoodstore_keepSavedOption($options, vpnhoodstore_savedOption($params, 'configoption6'),
        $apiService->currentBrandId(...), 'Configured brand (unavailable)');

    return [
        'FriendlyName' => 'Brand',
        'Type' => 'dropdown',
        'Options' => $options,
        'Description' => $description,
        'Default' => '',
    ];
}

/** Render a Bootstrap alert box for a product-config notice. */
function vpnhoodstore_configAlert(string $level, string $html): string {
    return "<div class='alert alert-{$level}' style='margin-top:8px;margin-bottom:0;'>" . $html . '</div>';
}

/**
 * Config-time notice shown on the product edit page when "Allow Multiple Quantities" is set to
 * Scaling Service (allowqty = 2) — the reseller / CSV bulk-delivery mode.
 *
 * WHMCS does not reliably pass 'pid' into _ConfigOptions on the product edit page; the product
 * id is in the request there (configproducts.php?action=edit&id=X).
 */
function vpnhoodstore_scalingServiceNotice(array $params): string {
    $pid = (int) ($params['pid'] ?? ($_REQUEST['id'] ?? 0));
    if ($pid <= 0) {
        return '';
    }

    $allowQty = (int) Capsule::table('tblproducts')->where('id', $pid)->value('allowqty');
    if ($allowQty !== 2) { // 2 = Scaling Service
        return '';
    }

    return vpnhoodstore_configAlert(
        'danger',
        'Note: You have selected "Allow Multiple Quantities" as "Scaling Service" in the Pricing tab; this option is for resellers.'
    );
}

function vpnhoodstore_CreateAccount(array $params): string {
    try {
        $accessTokenGroupId = trim((string) $params['configoption5']);
        if ($accessTokenGroupId === '' || $accessTokenGroupId === '0') { // "None" is key 0
            $accessTokenGroupId = null;
        }
        $count = (int)($params['qty']);

        $isOneTimeProduct = $params['model']->product->paytype === "onetime"; //Check if the product is one time payment
        // recurring: the paid period; one-time: none - the access manager starts its lifetime on first use
        $expirationTime = $isOneTimeProduct ? null : Helper::expirationTime($params['model']);

        // Access Token create params
        $createParams = [
            'accessTokenProfileId' => $params['configoption3'],
            'serverFarmId'         => $params['configoption1'],
            'accessTokenGroupId'   => $accessTokenGroupId,
            'accessTokenName'      => $params['configoption2'],
            'count'                => $count,
            'customerId'           => (string)$params['userid'],
            'expirationTime'       => $expirationTime,
            'orderId'              => (string)$params['model']['orderid'],
            'shopId'               => 'WHMCS',
        ];
        $brandId = vpnhoodstore_orderBrandId((int) $params['model']['orderid'], (string) ($params['configoption6'] ?? ''));
        if ($brandId !== null) {
            $createParams['brandId'] = $brandId;
        }

        if (Helper::isCsvTokenDelivery((int)$params['configoption4'], $count, (int)$params['model']->product->allowqty)) {
            Helper::createAccessTokenList($createParams);
            // bulk = stock: no single token exists behind this service, and every
            // lifecycle action must learn that from an explicit mark rather than
            // from a missing id (a half-failed single sale also has no id).
            $params['model']->serviceProperties->save(['bulkDelivery' => 'yes']);
        }
        else
            Helper::createAccessToken($params, $createParams);

        return 'success';
    }
    catch (Exception $e) {
        // Record the error in WHMCS's module log.
        logModuleCall('vpnhoodstore', __FUNCTION__, $e->getMessage(), $e->getTraceAsString());
        return "VpnHoodStore Provisioning Failed: " . $e->getMessage();
    }
}


function vpnhoodstore_Renew(array $params): string {
    return Helper::renew($params);
}

function vpnhoodstore_SuspendAccount(array $params): string{
    return Helper::suspend($params);
}
function vpnhoodstore_UnsuspendAccount(array $params): string{
    return Helper::unsuspend($params);
}

function vpnhoodstore_TerminateAccount(array $params): string{
    return Helper::termination($params);
}

function vpnhoodstore_ClientArea(array $params): array {
    $isCsvTokenDelivery = Helper::isCsvTokenDelivery((int)$params['configoption4'], (int)($params['qty']), (int)$params['model']->product->allowqty);

    // Fetch the access code from the API through the AJAX request.
    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
        try {

            // Returns a download link as CSV Token Delivery for resellers in the client area.
            if ($isCsvTokenDelivery) {
                $customerId = (string)$params['userid'];
                $orderId = (string)$params['model']['orderid'];
                Helper::getAccessCodeCsvFile($customerId, $orderId);
            }

            // Returns Access Code as Normal Token Delivery in the client area.
            else{
                $accessTokenId = $params['model']->serviceProperties->get('accessTokenId');
                Helper::getAccessCode($accessTokenId);
            }

            exit;
        }
        catch (Exception $e) {

            // Create module log entry for the error.
            logModuleCall(
                'VpnHoodStore',
                'ClientArea',
                sprintf('Is CSV Token Delivery: %s', $isCsvTokenDelivery ? 'yes' : 'no'),
                sprintf('Error: %s', $e->getMessage())
            );

            // In an error condition, display an error page.
            return array(
                'tabOverviewReplacementTemplate' => 'error.tpl',
                'templateVariables' => array(
                    'usefulErrorHelper' => 'Error fetching access code or download link: ' . $e->getMessage(),
                ),
            );
        }
    }

    $partnerOrderId = vpnhoodstore_partnerOrderId($params);
    return array(
        'templatefile' => $isCsvTokenDelivery ? 'clientarea-reseller.tpl' : 'clientarea.tpl',
        'templateVariables' => vpnhoodstore_storeBadgeVars($params)
            + array(
                'partnerOrderId'   => $partnerOrderId,
                'partnerReference' => (string) (vpnhoodstore_partnerPurchase($partnerOrderId)['customer_reference'] ?? ''),
            ),
    );
}

/**
 * Store-purchase badge for the client area.
 *
 * A service sold through an app store carries a 'purchasedVia' service property,
 * written by the vpnhoodiap addon at provisioning time (the property NAME is the
 * whole contract between the two — this module never calls into that addon, and
 * works unchanged on installs where it is not present). Everything else on the
 * install has no such property, gets an empty label, and renders no badge.
 *
 * It matters because the money never moved here: the customer paid Google/Apple/
 * Microsoft, renewals are charged there, and cancellation or refund can only be
 * done there. Saying so on the page is what prevents a ticket asking us to refund
 * a charge we never took.
 */
function vpnhoodstore_storeBadgeVars(array $params): array {
    try {
        $store = (string) $params['model']->serviceProperties->get('purchasedVia');
    } catch (Throwable $e) {
        $store = '';
    }

    return array(
        'purchasedVia'      => $store,
        'purchasedViaLabel' => vpnhoodstore_storeLabel($store),
    );
}

/** Store id → the name a customer knows it by. '' when this was not a store purchase. */
function vpnhoodstore_storeLabel(string $store): string {
    return match ($store) {
        'googleplay' => 'Google Play',
        'appstore'   => 'the Apple App Store',
        'microsoft'  => 'the Microsoft Store',
        default      => '',
    };
}

/**
 * The WHMCS ORDER id behind this service — but only for a partner-hub client.
 *
 * A partner drives these keys through the Hub API, where the handle is the order id,
 * while every client-area link addresses the SERVICE id. Both are dense sequences over
 * different tables, so the same number is live in both for different customers: a service
 * id read off this page and sent as `upstreamOrderId` can name another customer's order.
 * Naming the order id next to the key is what stops that.
 *
 * Empty for everyone else — retail buyers never call the API — and empty on installs
 * without the Hub addon, which is why the partner table is probed before it is read: this
 * module ships standalone and must not assume the addon is present.
 */
function vpnhoodstore_partnerOrderId(array $params): string {
    try {
        if (!Capsule::schema()->hasTable('mod_vpnhood_partners'))
            return '';

        $isPartner = Capsule::table('mod_vpnhood_partners')
            ->where('client_id', (int)$params['userid'])
            ->exists();

        return $isPartner ? (string)($params['model']['orderid'] ?? '') : '';
    }
    catch (Throwable $e) {
        return '';
    }
}

/**
 * Hub orders follow the brand on the purchase; old Hub purchases with no brand keep the project default.
 * Direct orders use the product's setting. Omitting brandId lets the access manager apply the project default.
 */
function vpnhoodstore_orderBrandId(int $orderId, string $productBrandId): ?string {
    $schema = Capsule::schema();
    $brandId = $productBrandId;
    if ($schema->hasTable('mod_vpnhood_partner_purchases')) {
        $columns = $schema->hasColumn('mod_vpnhood_partner_purchases', 'brand_id') ? ['brand_id'] : ['id'];
        $purchase = Capsule::table('mod_vpnhood_partner_purchases')->where('order_id', $orderId)->first($columns);
        if ($purchase !== null) {
            $brandId = (string) ($purchase->brand_id ?? '');
        }
    }
    return $brandId !== '' ? $brandId : null;
}

/**
 * The Partner Hub's purchase record behind a partner order: the partner's own reference
 * for it (their service id, when their connector placed it), its idempotency key and how
 * far it got. Null for everyone else, and on installs without the Hub addon or before its
 * purchase records exist — this module ships standalone.
 */
function vpnhoodstore_partnerPurchase(string $orderId): ?array {
    if ($orderId === '')
        return null;
    try {
        if (!Capsule::schema()->hasTable('mod_vpnhood_partner_purchases'))
            return null;
        $row = Capsule::table('mod_vpnhood_partner_purchases')->where('order_id', (int)$orderId)->first();
        return $row ? (array)$row : null;
    }
    catch (Throwable $e) {
        return null;
    }
}

/**
 * Admin service page: show which store sold this service, so an admin reading the
 * order sees what the customer sees without opening the IAP addon, plus — for partner
 * clients — the order id their API calls must carry, so support can answer "which id?"
 * from the page it is being asked about, and the Hub's purchase record behind it.
 * Read-only — the purchase and order records own these values, neither is editable here.
 */
function vpnhoodstore_AdminServicesTabFields(array $params): array {
    $fields = array();

    $label = vpnhoodstore_storeBadgeVars($params)['purchasedViaLabel'];
    if ($label !== '') {
        $fields['Purchased via'] = htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
            . ' <em>(billed by the store — cancellations and refunds happen there)</em>';
    }

    $partnerOrderId = vpnhoodstore_partnerOrderId($params);
    if ($partnerOrderId !== '') {
        $fields['Partner API order id'] = '#' . htmlspecialchars($partnerOrderId, ENT_QUOTES, 'UTF-8')
            . ' <em>(the <code>upstreamOrderId</code> this partner must send — not the service id in the page address)</em>';
    }

    $purchase = vpnhoodstore_partnerPurchase($partnerOrderId);
    if ($purchase !== null) {
        $esc = fn ($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $fields['Partner reference'] = $purchase['customer_reference'] !== null && $purchase['customer_reference'] !== ''
            ? $esc($purchase['customer_reference']) . ' <em>(the partner\'s own id for this key — their service id when their connector ordered it)</em>'
            : '<em>none sent</em>';
        $fields['Partner purchase'] = '#' . (int)$purchase['id'] . ' — ' . $esc(str_replace('_', ' ', $purchase['state']))
            . ($purchase['idempotency_key'] !== null
                ? ', key <code>' . $esc($purchase['idempotency_key']) . '</code>'
                : ', no key (a repeat of its order buys again)')
            . ($purchase['last_error'] ? '<br><em>' . $esc($purchase['last_error']) . '</em>' : '');
    }

    return $fields;
}
