<?php

namespace WHMCS\Module\Addon\VpnHoodPartnerHub;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\VpnHoodStore\ApiService;

require_once __DIR__ . '/LowCreditAlert.php';
require_once __DIR__ . '/RefundPolicy.php';

/**
 * Data access for partners, product mappings, and native WHMCS credit balance.
 *
 * Secrets are stored hashed (password_hash); the plaintext secret is returned
 * only at creation/regeneration time and never persisted in clear.
 */
class PartnerRepository
{
    public const DEFAULT_LOG_RETENTION_DAYS = 90;

    /** The access server's brands each partner has been granted. */
    public const BRANDS_TABLE = 'mod_vpnhood_partner_brands';
    public const MAX_BRAND_ID_LENGTH = 40;

    private ?array $brandCatalog = null;
    private ?ApiService $apiService = null;

    /** Fetch addon settings (stored by WHMCS in tbladdonmodules). */
    public function settings(): array
    {
        $rows = Capsule::table('tbladdonmodules')
            ->where('module', 'vpnhoodpartnerhub')
            ->pluck('value', 'setting');

        return [
            'requireIpAllowlist' => (($rows['RequireIpAllowlist'] ?? 'no') === 'on'
                || ($rows['RequireIpAllowlist'] ?? 'no') === 'yes'),
            'currency'           => $rows['DefaultCurrency'] ?? 'USD',
            'orderGateway'       => trim($rows['OrderGateway'] ?? ''),
            'refundDays'         => RefundPolicy::days($rows['PartnerRefundDays'] ?? null),
            // blank or not a whole number keeps the default rather than emptying the log
            'logRetentionDays'   => ctype_digit(trim((string) ($rows['PartnerLogRetentionDays'] ?? '')))
                ? max(1, (int) $rows['PartnerLogRetentionDays']) : self::DEFAULT_LOG_RETENTION_DAYS,
            'lowCreditThreshold' => LowCreditAlert::threshold($rows['LowCreditThreshold'] ?? null),
            // Compatibility label for the provider's apps before the access manager exposes its default brand.
            'ownBrandName'       => trim((string) ($rows['OwnBrandName'] ?? '')) !== ''
                ? trim((string) $rows['OwnBrandName'])
                : (string) Capsule::table('tblconfiguration')->where('setting', 'CompanyName')->value('value'),
        ];
    }

    // -- Partners -----------------------------------------------------------

    public function getPartner(int $id): ?array
    {
        $row = Capsule::table('mod_vpnhood_partners')->where('id', $id)->first();
        return $row ? (array) $row : null;
    }

    /** Look up a partner by its public API key (for authentication). */
    public function getPartnerByApiKey(string $apiKey): ?array
    {
        $row = Capsule::table('mod_vpnhood_partners')->where('api_key', $apiKey)->first();
        return $row ? (array) $row : null;
    }

    public function allPartnersWithBalance(): array
    {
        $settings = $this->settings();
        $partners = Capsule::table('mod_vpnhood_partners')->orderBy('id')->get();
        $result = [];

        foreach ($partners as $row) {
            $row = (array) $row;
            $client = Capsule::table('tblclients')->where('id', $row['client_id'])->first();
            $row['client_name'] = $client ? trim($client->firstname . ' ' . $client->lastname) : '(missing)';
            $balance = $this->getClientCredit($row['client_id']);
            $row['balance_formatted'] = number_format($balance, 2) . ' ' . $settings['currency'];
            $row['product_count'] = Capsule::table('mod_vpnhood_partner_products')
                ->where('partner_id', $row['id'])->count();
            $result[] = $row;
        }

        return $result;
    }

    public function createPartner(array $data): array
    {
        $apiKey = $this->generateKey(40);
        $secret = $this->generateKey(48);

        $id = Capsule::table('mod_vpnhood_partners')->insertGetId([
            'client_id'       => $data['client_id'],
            'name'            => $data['name'],
            'api_key'         => $apiKey,
            'api_secret_hash' => password_hash($secret, PASSWORD_DEFAULT),
            'status'          => $data['status'],
            'ip_allowlist'    => $data['ip_allowlist'],
            'created_at'      => date('Y-m-d H:i:s'),
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);

        return ['id' => $id, 'api_key' => $apiKey, 'api_secret' => $secret];
    }

    public function updatePartner(int $id, array $data): void
    {
        Capsule::table('mod_vpnhood_partners')->where('id', $id)->update([
            'client_id'    => $data['client_id'],
            'name'         => $data['name'],
            'status'       => $data['status'],
            'ip_allowlist' => $data['ip_allowlist'],
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);
    }

    /** Delete a partner and all of its product mappings, brands, purchase records and logs. */
    public function deletePartner(int $id): void
    {
        Capsule::table('mod_vpnhood_partner_products')->where('partner_id', $id)->delete();
        if ($this->hasBrands()) {
            Capsule::table(self::BRANDS_TABLE)->where('partner_id', $id)->delete();
        }
        if (Capsule::schema()->hasTable(PurchaseRepository::TABLE)) {
            Capsule::table(PurchaseRepository::TABLE)->where('partner_id', $id)->delete();
        }
        Capsule::table('mod_vpnhood_partner_log')->where('partner_id', $id)->delete();
        Capsule::table('mod_vpnhood_partners')->where('id', $id)->delete();
    }

    public function regenerateSecret(int $id): string
    {
        $secret = $this->generateKey(48);
        Capsule::table('mod_vpnhood_partners')->where('id', $id)->update([
            'api_secret_hash' => password_hash($secret, PASSWORD_DEFAULT),
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);
        return $secret;
    }

    // -- Brands ---------------------------------------------------------------

    public function createBrandsTable(): void
    {
        if (Capsule::schema()->hasTable(self::BRANDS_TABLE)) {
            return;
        }
        Capsule::schema()->create(self::BRANDS_TABLE, function ($table) {
            $table->increments('id');
            $table->integer('partner_id')->unsigned();
            $table->string('brand_id', self::MAX_BRAND_ID_LENGTH);
            $table->timestamp('created_at')->nullable();
            // Named explicitly, as the purchases' indexes are.
            $table->unique(['partner_id', 'brand_id'], 'vhbrand_partner_brand');
        });
    }

    /**
     * An install activated before brands adds the table by hand (see the addon's README).
     */
    public function hasBrands(): bool
    {
        return Capsule::schema()->hasTable(self::BRANDS_TABLE);
    }

    public function supportsBrands(): bool
    {
        return $this->hasBrands() && Capsule::schema()->hasColumn(PurchaseRepository::TABLE, 'brand_id');
    }

    /** @return array{names: array, defaultBrandId: ?string} */
    public function brandCatalog(): array
    {
        if (!$this->supportsBrands()) {
            return ['names' => [], 'defaultBrandId' => null];
        }
        try {
            return $this->brandCatalog ??= $this->apiService()->getBrandCatalog();
        } catch (\Throwable $e) {
            throw $this->brandsUnavailable($e);
        }
    }

    /**
     * The catalog's id of a brand granted, bought or sent by the number the access manager gave it before its GUID;
     * any other id as it is. Partners' shops have those numbers saved, so both name the brand, always.
     */
    public function currentBrandId(string $brandId): string
    {
        if (!ctype_digit($brandId) || isset($this->brandCatalog()['names'][$brandId])) {
            return $brandId;
        }
        try {
            return $this->apiService()->currentBrandId($brandId);
        } catch (\Throwable $e) {
            throw $this->brandsUnavailable($e);
        }
    }

    private function apiService(): ApiService
    {
        return $this->apiService ??= new ApiService();
    }

    private function brandsUnavailable(\Throwable $e): ApiException
    {
        logModuleCall('vpnhoodpartnerhub', 'brands', '', $e->getMessage());
        return new ApiException('The access manager brands are temporarily unavailable.', 503, 'brands_unavailable');
    }

    /** @return string[] the brand ids this partner holds, as they were granted, oldest first */
    public function partnerBrandIds(int $partnerId): array
    {
        if (!$this->hasBrands()) {
            return [];
        }
        return Capsule::table(self::BRANDS_TABLE)->where('partner_id', $partnerId)->orderBy('id')
            ->pluck('brand_id')->map(fn ($id) => (string) $id)->all();
    }

    public function partnerHasBrand(int $partnerId, string $brandId): bool
    {
        $granted = $this->partnerBrandIds($partnerId);
        return in_array($brandId, $granted, true)
            || in_array($this->currentBrandId($brandId), array_map($this->currentBrandId(...), $granted), true);
    }

    /** Grant an existing brand. A duplicate grant has no effect even when two admins race. */
    public function assignBrand(int $partnerId, string $brandId): void
    {
        if ($this->partnerHasBrand($partnerId, $brandId)) {
            return; // under its older number, which the partner's shop has saved
        }
        Capsule::table(self::BRANDS_TABLE)->insertOrIgnore([
            'partner_id' => $partnerId,
            'brand_id'   => $brandId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** Its keys already sold keep the brand; the partner just can't order it any more. */
    public function unassignBrand(int $partnerId, string $brandId): void
    {
        Capsule::table(self::BRANDS_TABLE)->where('partner_id', $partnerId)->where('brand_id', $brandId)->delete();
    }

    // -- Product mappings ---------------------------------------------------

    public function getProductMappings(int $partnerId): array
    {
        $rows = Capsule::table('mod_vpnhood_partner_products as m')
            ->leftJoin('tblproducts as p', 'm.whmcs_product_id', '=', 'p.id')
            ->where('m.partner_id', $partnerId)
            ->select('m.*', 'p.name as product_name', 'p.paytype as payment_type', 'p.allowqty as allow_qty')
            ->orderBy('m.id')
            ->get();

        return array_map(fn($r) => (array) $r, $rows->all());
    }

    /** Resolve a partner's downstream product reference to a mapped, enabled product. */
    public function resolveProduct(int $partnerId, string $downstreamRef): ?array
    {
        $row = Capsule::table('mod_vpnhood_partner_products')
            ->where('partner_id', $partnerId)
            ->where('downstream_ref', $downstreamRef)
            ->where('enabled', 1)
            ->first();
        return $row ? (array) $row : null;
    }

    /** Whether this partner already has the given product mapped. */
    public function productMappingExists(int $partnerId, int $productId): bool
    {
        return Capsule::table('mod_vpnhood_partner_products')
            ->where('partner_id', $partnerId)
            ->where('whmcs_product_id', $productId)
            ->exists();
    }

    /**
     * Recurring billing cycles, in ascending length. Keyed by the tblpricing column;
     * a cycle is "enabled" for a product when that column is >= 0 (WHMCS stores -1
     * for a disabled cycle).
     */
    private function cycleDefinitions(): array
    {
        return [
            'monthly'      => ['months' => 1,  'label' => 'Monthly'],
            'quarterly'    => ['months' => 3,  'label' => 'Quarterly'],
            'semiannually' => ['months' => 6,  'label' => 'Semi-Annually'],
            'annually'     => ['months' => 12, 'label' => 'Annually'],
            'biennially'   => ['months' => 24, 'label' => 'Biennially'],
            'triennially'  => ['months' => 36, 'label' => 'Triennially'],
        ];
    }

    /** Default-currency pricing row for a product, or null. */
    private function productPricing(int $productId): ?object
    {
        return Capsule::table('tblpricing')
            ->where('type', 'product')
            ->where('relid', $productId)
            ->orderBy('currency')
            ->first();
    }

    /**
     * Derive a product's billing cycle (in months) from its WHMCS pricing.
     * Picks the shortest enabled recurring cycle, falling back to monthly.
     */
    public function productBillingCycleMonths(int $productId): int
    {
        $pricing = $this->productPricing($productId);
        if ($pricing) {
            foreach ($this->cycleDefinitions() as $column => $def) {
                if (isset($pricing->$column) && (float) $pricing->$column >= 0) {
                    return $def['months'];
                }
            }
        }

        return 1;
    }

    /**
     * Human-readable labels of every recurring cycle enabled on a product
     * (e.g. ['Monthly', 'Annually']).
     */
    public function productAvailableCycles(int $productId): array
    {
        $pricing = $this->productPricing($productId);
        $labels = [];
        if ($pricing) {
            foreach ($this->cycleDefinitions() as $column => $def) {
                if (isset($pricing->$column) && (float) $pricing->$column >= 0) {
                    $labels[] = $def['label'];
                }
            }
        }

        return $labels;
    }

    /**
     * Billing cycle lengths (in months) of every recurring cycle enabled on a
     * product (e.g. [1, 12]). Used by the partner API so the connector can validate
     * the customer's chosen cycle against what the upstream product actually offers.
     */
    public function productAvailableCycleMonths(int $productId): array
    {
        $pricing = $this->productPricing($productId);
        $months = [];
        if ($pricing) {
            foreach ($this->cycleDefinitions() as $column => $def) {
                if (isset($pricing->$column) && (float) $pricing->$column >= 0) {
                    $months[] = $def['months'];
                }
            }
        }

        return $months;
    }

    /**
     * WHMCS "Payment Type" (free|onetime|recurring) of a product. Billing cycles only
     * exist for recurring products; one-time/free products store their price in the
     * "monthly" pricing column, which must not be read as a real Monthly cycle.
     */
    public function productPaymentType(int $productId): string
    {
        $paytype = strtolower(trim((string) Capsule::table('tblproducts')->where('id', $productId)->value('paytype')));
        return in_array($paytype, ['free', 'onetime', 'recurring'], true) ? $paytype : 'recurring';
    }

    /** Whether the product has "Allow Multiple Quantities" enabled on its Pricing tab. */
    public function productAllowsMultipleQuantities(int $productId): bool
    {
        return (bool) Capsule::table('tblproducts')->where('id', $productId)->value('allowqty');
    }

    public function productUsesVpnHoodStore(int $productId): bool
    {
        return Capsule::table('tblproducts')->where('id', $productId)->value('servertype') === 'vpnhoodstore';
    }

    public function addProductMapping(int $partnerId, array $data): void
    {
        Capsule::table('mod_vpnhood_partner_products')->insert([
            'partner_id'           => $partnerId,
            'downstream_ref'       => $data['downstream_ref'],
            'whmcs_product_id'     => $data['whmcs_product_id'],
            'billing_cycle_months' => $data['billing_cycle_months'],
            'enabled'              => $data['enabled'],
        ]);
    }

    public function deleteProductMapping(int $mappingId): void
    {
        Capsule::table('mod_vpnhood_partner_products')->where('id', $mappingId)->delete();
    }

    public function whmcsProducts(): array
    {
        $rows = Capsule::table('tblproducts')->orderBy('name')->get(['id', 'name', 'paytype']);
        return array_map(fn($r) => (array) $r, $rows->all());
    }

    /** All WHMCS clients, with a display label for the partner picker. */
    public function whmcsClients(): array
    {
        $rows = Capsule::table('tblclients')
            ->orderBy('companyname')
            ->orderBy('firstname')
            ->get(['id', 'firstname', 'lastname', 'companyname', 'email']);

        return array_map(function ($r) {
            $r = (array) $r;
            $name = $this->composeClientName($r['companyname'], $r['firstname'], $r['lastname'], $r['email']);
            $r['label'] = '#' . $r['id'] . ' ' . $name . ' <' . $r['email'] . '>';
            $r['display_name'] = $name;
            return $r;
        }, $rows->all());
    }

    /** Human-readable name for a client, used as the partner's name. */
    public function clientDisplayName(int $clientId): string
    {
        $c = Capsule::table('tblclients')->where('id', $clientId)->first();
        if (!$c) {
            return 'Client #' . $clientId;
        }
        return $this->composeClientName($c->companyname, $c->firstname, $c->lastname, $c->email);
    }

    /** Prefer company name, then full name, then email, then a client-id fallback. */
    private function composeClientName(?string $company, ?string $first, ?string $last, ?string $email): string
    {
        $company = trim((string) $company);
        if ($company !== '') {
            return $company;
        }
        $full = trim(trim((string) $first) . ' ' . trim((string) $last));
        if ($full !== '') {
            return $full;
        }
        return trim((string) $email) !== '' ? trim((string) $email) : '(no name)';
    }

    // -- Native WHMCS credit ------------------------------------------------

    /** Read the native WHMCS credit balance for a client. */
    public function getClientCredit(int $clientId): float
    {
        $value = Capsule::table('tblclients')->where('id', $clientId)->value('credit');
        return (float) ($value ?? 0);
    }

    // -- Manual renewal (recurring Partner-Hub products) --------------------

    /**
     * Whether a service's product is a Partner-Hub-mapped product. Partner products
     * are distinct from retail products (hidden from the retail store), so membership
     * in mod_vpnhood_partner_products is a reliable "this is a partner order" signal
     * without any per-service tagging.
     */
    public function isPartnerProductService(int $serviceId): bool
    {
        $packageId = Capsule::table('tblhosting')->where('id', $serviceId)->value('packageid');
        if (!$packageId) {
            return false;
        }
        return Capsule::table('mod_vpnhood_partner_products')
            ->where('whmcs_product_id', $packageId)
            ->exists();
    }

    /** Most recent Unpaid invoice carrying a Hosting line for this service, or null. */
    public function outstandingRenewalInvoiceId(int $serviceId): ?int
    {
        $id = Capsule::table('tblinvoiceitems as i')
            ->join('tblinvoices as inv', 'i.invoiceid', '=', 'inv.id')
            ->where('i.type', 'Hosting')
            ->where('i.relid', $serviceId)
            ->where('inv.status', 'Unpaid')
            ->orderBy('inv.id', 'desc')
            ->value('inv.id');

        return $id ? (int) $id : null;
    }

    /**
     * The newest paid renewal of this service — not its order's invoice: the period its line
     * bills from (the line's due date) and the day it was paid. Null before any renewal.
     *
     * @return array{periodStart: string, paidOn: string}|null
     */
    public function lastPaidRenewal(int $serviceId): ?array
    {
        $orderInvoiceId = (int) Capsule::table('tblhosting as h')->join('tblorders as o', 'o.id', '=', 'h.orderid')
            ->where('h.id', $serviceId)->value('o.invoiceid');
        $row = Capsule::table('tblinvoiceitems as i')
            ->join('tblinvoices as inv', 'i.invoiceid', '=', 'inv.id')
            ->where('i.type', 'Hosting')
            ->where('i.relid', $serviceId)
            ->where('inv.status', 'Paid')
            ->where('inv.id', '!=', $orderInvoiceId)
            ->orderBy('inv.id', 'desc')
            ->first(['i.duedate', 'inv.datepaid']);

        return $row ? ['periodStart' => (string) $row->duedate, 'paidOn' => substr((string) $row->datepaid, 0, 10)] : null;
    }

    /** Outstanding balance (invoice total minus recorded payments). */
    public function invoiceBalance(int $invoiceId): float
    {
        $total = (float) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('total');
        $paid = (float) Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->sum('amountin');
        return round($total - $paid, 2);
    }

    public function serviceNextDueDate(int $serviceId): ?string
    {
        return Capsule::table('tblhosting')->where('id', $serviceId)->value('nextduedate');
    }

    // -- Logging ------------------------------------------------------------

    /** Delivered keys never reach the log: a partner reads them again with getAccessCode. */
    public function log(?int $partnerId, string $action, ?string $remoteIp, int $httpStatus, $request, $response): void
    {
        try {
            Capsule::table('mod_vpnhood_partner_log')->insert([
                'partner_id'  => $partnerId,
                'action'      => $action,
                'remote_ip'   => $remoteIp,
                'http_status' => $httpStatus,
                'request'     => self::withoutDeliveredKeys($request),
                'response'    => self::withoutDeliveredKeys($response),
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // Logging must never break the request.
        }
    }

    /**
     * A body as the log keeps it, as JSON: every accessCode and csv (a batch of codes), at any
     * depth, replaced by a marker. A string that is not a JSON object or array is kept as it is.
     */
    private static function withoutDeliveredKeys($body): string
    {
        $json = is_string($body) ? $body : (string) json_encode($body);
        $decoded = json_decode($json, true);
        return is_array($decoded) ? (string) json_encode(self::maskKeys($decoded)) : $json;
    }

    private static function maskKeys($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $name => $item) {
            if ($name === 'accessCode' && is_string($item) && $item !== '') {
                $value[$name] = '[masked]';
            } elseif ($name === 'csv' && is_string($item) && $item !== '') {
                $value[$name] = '[masked: ' . count(preg_split('/\R/', trim($item))) . ' lines]';
            } else {
                $value[$name] = self::maskKeys($item);
            }
        }
        return $value;
    }

    /** The daily cleanup: calls older than the PartnerLogRetentionDays setting go. */
    public function pruneLog(): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - $this->settings()['logRetentionDays'] * 86400);
        return Capsule::table('mod_vpnhood_partner_log')->where('created_at', '<', $cutoff)->delete();
    }

    private function generateKey(int $length): string
    {
        return substr(bin2hex(random_bytes($length)), 0, $length);
    }
}
