<?php

function vpnhoodconfig_config()
{
    return [
        'name'        => 'VpnHood! MANAGER Configuration',
        'description' => 'Global settings for VpnHood! MANAGER module',
        'version'     => '1.2.38',
        'author'      => 'VpnHood',

        'fields' => [

            'APIKey' => [
                'FriendlyName' => 'API Key',
                'Type'         => 'text',
                'Size'         => '50',
                'Description'  => 'Enter your VpnHood! MANAGER API Key',
                'Default'      => ''
            ],

            'ApiUrl' => [
                'FriendlyName' => 'API Address',
                'Type'         => 'text',
                'Size'         => '50',
                'Description'  => 'Leave empty for VpnHood! MANAGER (https://api.vpnhood.com/api). Set it only to test against another MANAGER.',
                'Default'      => ''
            ],

            'ProjectId' => [
                'FriendlyName' => 'Project ID',
                'Type'         => 'text',
                'Size'         => '50',
                'Description'  => 'Enter your VpnHood! MANAGER project id',
                'Default'      => ''
            ],

            'AllowedClientGroups' => [
                'FriendlyName' => 'Allowed Client Groups ّfor Restricted Products',
                'Type'         => 'text',
                'Size'         => '50',
                'Description'  => 'Enter client group IDs separated by commas. Example: 1,3,5',
                'Default'      => ''
            ],

            'RestrictedProductGroupNames' => [
                'FriendlyName' => 'Restricted Product Group Names',
                'Type'         => 'text',
                'Size'         => '50',
                'Description'  => 'Enter product group names separated by commas. Example: Product 1,Product 2',
                'Default'      => ''
            ],

            'RefundMemoryMonths' => [
                'FriendlyName' => 'Refund Memory (months)',
                'Type'         => 'text',
                'Size'         => '6',
                'Description'  => 'How long a full website refund is remembered, to warn on the next invoice of the same email address. Enter what your privacy policy promises.',
                'Default'      => '24'
            ],

            'ClearTicketIpAddresses' => [
                'FriendlyName' => 'Clear Ticket IP Addresses',
                'Type'         => 'yesno',
                'Description'  => 'Keep no IP address on tickets. WHMCS records the client\'s IP when they open a ticket and shows it under the first message, to the client and in the admin area: it is cleared as the ticket opens, and the daily cron clears those already stored and those on ticket ratings.',
            ],
        ]
    ];
}

function vpnhoodconfig_activate() {}
function vpnhoodconfig_deactivate() {}

/**
 * The upgrade WHMCS has not run yet. WHMCS records an addon's new version, and runs its _upgrade()
 * where it has one, only when an admin opens Addon Modules, so an update made by extracting files
 * went unrecorded until someone did; the cron hook (hooks.php) calls this, so an update is
 * recorded within one cron run. WHMCS's own contract: _upgrade() gets the version that was
 * installed, and runs only for a newer one. An inactive addon has no version row.
 */
function vpnhoodconfig_runPendingUpgrade(): void
{
    $installed = \WHMCS\Database\Capsule::table('tbladdonmodules')
        ->where('module', 'vpnhoodconfig')->where('setting', 'version')->value('value');
    $config = vpnhoodconfig_config();
    if ($installed === null || (string) $installed === $config['version']) {
        return;
    }

    $upgrade = 'vpnhoodconfig_upgrade';
    if (function_exists($upgrade) && version_compare($config['version'], (string) $installed, '>')) {
        $upgrade(['version' => (string) $installed]);
    }
    \WHMCS\Database\Capsule::table('tbladdonmodules')
        ->where('module', 'vpnhoodconfig')->where('setting', 'version')
        ->update(['value' => $config['version']]);
    logActivity("{$config['name']} updated from $installed to {$config['version']}.");
}

function vpnhoodconfig_output($vars)
{
    echo '<p>Configure this addon from the <strong>System Settings → Addon Modules → VpnHood! MANAGER Configuration</strong></p>';

    // The check ships with every VpnHood package, at the same path in each, so this
    // page works whether or not any other package is installed alongside.
    $check = ROOTDIR . '/modules/widgets/vpnhoodupdates.php';
    if (!is_readable($check)) {
        return;
    }
    require_once $check;

    // "Check now" is a plain link on purpose: it only refetches a public version
    // number and rewrites a cache row, so the worst a forged click can achieve is
    // an early refresh. Anything that WROTE to the install would need a token.
    if (isset($_GET['vhcheck'])) {
        VpnHoodUpdateCheck::refresh(true);
        echo '<div class="infobox">Checked just now.</div>';
    }

    $status = VpnHoodUpdateCheck::status();
    echo '<h3>Installed VpnHood packages</h3>'
       . VpnHoodUpdateCheck::renderTable($status)
       . '<p class="text-muted">' . VpnHoodUpdateCheck::lastCheckedText($status)
       . ' &nbsp; <a href="addonmodules.php?module=vpnhoodconfig&vhcheck=1" class="btn btn-default btn-xs">Check now</a></p>';
}
