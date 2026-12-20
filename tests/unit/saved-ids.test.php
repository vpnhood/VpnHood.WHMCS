<?php
/**
 * saved-ids.test.php — unit tests of the ids a product, a grant or a purchase saved while the access manager gave
 * numbers, against an access manager that gives GUIDs and still answers to those numbers, and against one that gives
 * numbers. Pure PHP, no WHMCS, no database and no network: the two are stood in for below.
 *
 * Usage: php saved-ids.test.php <path of the modules folder>
 */

namespace WHMCS\Database {
    /** Answers each table's rows: a where() on a column the rows have filters them, the last value() or pluck() reads. */
    class Capsule
    {
        public static array $tables = [];
        private array $rows;

        public static function schema(): self { return new self(); }
        public function hasTable(string $table): bool { return isset(self::$tables[$table]); }
        public function hasColumn(string $table, string $column): bool { return isset(self::$tables[$table]); }

        public static function table(string $table): self
        {
            $query = new self();
            $query->rows = self::$tables[$table] ?? [];
            $query->table = $table;
            return $query;
        }

        private string $table;

        public function where(string $column, $value): self
        {
            $this->rows = array_filter($this->rows, fn ($row) => (string) ($row[$column] ?? '') === (string) $value);
            return $this;
        }

        public function orderBy(string $column): self { return $this; }
        public function value(string $column) { return array_values($this->rows)[0][$column] ?? null; }
        public function insertOrIgnore(array $row): void { self::$tables[$this->table][] = $row; }

        public function pluck(string $column, ?string $key = null): object
        {
            return new Rows(array_column($this->rows, $column, $key));
        }
    }

    class Rows extends \ArrayObject
    {
        public function map(callable $map): self { return new self(array_map($map, $this->getArrayCopy())); }
        public function all(): array { return $this->getArrayCopy(); }
    }
}

namespace WHMCS\Module\Server\VpnHoodStore {
    /** The access manager: its rows, each with its old number and its GUID. */
    class AsyncApiClientFactory
    {
        public static bool $givesGuids = true;
        public static bool $isDown = false;
        public static array $requests = [];
        public static array $rows = [
            'access-key-profiles' => ['accessTokenProfileId', 'accessTokenProfileName', [
                [101, 'guid-p101', 'Public'], [102, 'guid-p102', 'Premium'], [null, 'guid-new', 'New']]],
            'access-key-groups' => ['accessTokenGroupId', 'accessTokenGroupName', [
                [981, 'guid-g981', 'Resellers']]],
            'brands' => ['brandId', 'brandName', [
                [1, 'guid-b1', 'Default'], [2, 'guid-b2', 'Partner brand'], [3, 'guid-b3', 'Other brand']]],
        ];

        public static function getInstance($baseUrl, $apiKey): self { return new self(); }

        public function createAsyncClient(): \Closure
        {
            return function (string $endpoint, string $method = 'GET'): string {
                self::$requests[] = $endpoint;
                if (self::$isDown) {
                    throw new \Exception('HTTP Error: 502', 502);
                }
                [, , , $path, $id] = explode('/', $endpoint) + [4 => null];
                if ($path === 'server-farms') {
                    return '[]';
                }
                [$idName, $textName, $rows] = self::$rows[$path];
                $items = [];
                foreach ($rows as [$number, $guid, $name]) {
                    $item = [$idName => self::$givesGuids ? $guid : (string) $number, $textName => $name,
                        'isDefault' => $name === 'Default'];
                    if ($id !== null && in_array($id, self::$givesGuids ? [(string) $number, $guid] : [(string) $number], true)) {
                        return json_encode($item);
                    }
                    if (self::$givesGuids || $number !== null) {
                        $items[] = $item;
                    }
                }
                return $id === null ? json_encode($items) : throw new \Exception('HTTP Error: 404', 404);
            };
        }
    }
}

namespace {
    use WHMCS\Database\Capsule;
    use WHMCS\Module\Addon\VpnHoodPartnerHub\ApiException;
    use WHMCS\Module\Addon\VpnHoodPartnerHub\PartnerApiController;
    use WHMCS\Module\Addon\VpnHoodPartnerHub\PartnerRepository;
    use WHMCS\Module\Addon\VpnHoodPartnerHub\PurchaseProcessor;
    use WHMCS\Module\Addon\VpnHoodPartnerHub\PurchaseRepository;
    use WHMCS\Module\Server\VpnHoodStore\AsyncApiClientFactory as Manager;

    error_reporting(E_ALL);
    define('WHMCS', true);
    $modules = $argv[1] ?? __DIR__ . '/../../modules';
    require $modules . '/servers/vpnhoodstore/vpnhoodstore.php';
    require $modules . '/addons/vpnhoodpartnerhub/lib/ApiException.php';
    require $modules . '/addons/vpnhoodpartnerhub/lib/PartnerRepository.php';
    require $modules . '/addons/vpnhoodpartnerhub/lib/PartnerApiController.php';

    $pass = 0;
    $fail = 0;

    function logModuleCall(...$args): void {}

    function check(bool $condition, string $message, $detail = null): void
    {
        global $pass, $fail;
        $condition ? $pass++ : $fail++;
        echo ($condition ? 'PASS ' : 'FAIL ') . $message . ($condition || $detail === null ? '' : ' — ' . json_encode($detail)) . "\n";
    }

    /** The choices of one setting of a product saved with these, and which one WHMCS shows: it selects by the key. */
    function choice(string $field, string $option, string $saved): array
    {
        Capsule::$tables['tblproducts'] = [['id' => 7, 'allowqty' => 0, $option => $saved]];
        $options = vpnhoodstore_ConfigOptions(['pid' => 7])[$field]['Options'];
        return [isset($options[$saved]) ? $options[$saved] : reset($options) . ' (the first)', $options];
    }

    function hub(int $partnerId = 5): PartnerApiController
    {
        return new PartnerApiController(new PartnerRepository(), ['id' => $partnerId, 'client_id' => 9]);
    }

    function call(object $object, string $method, ...$args)
    {
        return (new ReflectionMethod($object, $method))->invoke($object, ...$args);
    }

    function processor(int $partnerId = 5): PurchaseProcessor
    {
        return new PurchaseProcessor(new PartnerRepository(), new PurchaseRepository(), ['id' => $partnerId, 'client_id' => 9]);
    }

    function grant(string ...$brandIds): void
    {
        Capsule::$tables[PartnerRepository::BRANDS_TABLE] =
            array_map(fn ($id) => ['partner_id' => 5, 'brand_id' => $id], $brandIds);
    }

    Capsule::$tables[PurchaseRepository::TABLE] = [];

    // -- vpnhoodstore's product settings ---------------------------------------

    foreach ([true, false] as $givesGuids) {
        Manager::$givesGuids = $givesGuids;
        $of = $givesGuids ? 'an access manager of GUIDs' : 'an access manager of numbers';
        [$shown, $options] = choice('accessTokenProfilesId', 'configoption3', '102');
        check($shown === 'Premium', "$of: a profile saved by its number is still the one shown", $options);
        check(count(array_keys($options, 'Premium')) === 1, "$of: and is listed once", $options);
        [$shown, $options] = choice('accessTokenGroupsId', 'configoption5', '981');
        check($shown === 'Resellers' && reset($options) === 'None', "$of: a group too, after None", $options);
        [$shown, $options] = choice('brandId', 'configoption6', '2');
        check($shown === 'Partner brand' && reset($options) === 'Project default', "$of: a brand too", $options);
        check(choice('accessTokenGroupsId', 'configoption5', '0')[0] === 'None', "$of: no group is None");
        check(choice('accessTokenProfilesId', 'configoption3', '999')[0] === 'Configured profile (unavailable)',
            "$of: a profile that is gone is not the first one");
        check(choice('accessTokenGroupsId', 'configoption5', '999')[0] === 'Configured group (unavailable)',
            "$of: a group that is gone is not None");
    }
    Manager::$givesGuids = true;
    check(choice('accessTokenProfilesId', 'configoption3', 'guid-p102')[0] === 'Premium', 'a profile saved by its GUID is shown');
    Manager::$isDown = true;
    $brand = vpnhoodstore_keepSavedOption(['' => 'Project default'], '2', fn () => throw new Exception('down'), 'kept');
    check(isset($brand['2']), 'a saved brand stays while the access manager does not answer');
    Manager::$isDown = false;

    // -- the Partner Hub -------------------------------------------------------

    Capsule::$tables['tblproducts'] = [['id' => 17, 'servertype' => 'vpnhoodstore']];
    foreach ([true, false] as $givesGuids) {
        Manager::$givesGuids = $givesGuids;
        $of = $givesGuids ? 'an access manager of GUIDs' : 'an access manager of numbers';
        [$default, $partner, $other] = $givesGuids ? ['guid-b1', 'guid-b2', 'guid-b3'] : ['1', '2', '3'];

        grant('1', '2');
        $listed = hub()->handle('getBrands', []);
        check($listed['brands'] === [['brandId' => '1', 'name' => 'Default'], ['brandId' => '2', 'name' => 'Partner brand']],
            "$of: the partner's brands keep the ids its shop has saved", $listed);
        check($listed['defaultBrandId'] === '1' && $listed['ownBrandName'] === 'Default', "$of: the default too", $listed);

        $processor = processor();
        check(call($processor, 'authorizedBrand', '2', 17) === $partner, "$of: an order by the old number is allowed");
        check(call($processor, 'authorizedBrand', null, 17) === $default, "$of: so is one of the default, unnamed");
        check(call($processor, 'authorizedBrand', $partner, 17) === $partner, "$of: and one by the id of today");
        foreach (['3', $other, '999', 'no-such'] as $refused) {
            try {
                call($processor, 'authorizedBrand', $refused, 17);
                check(false, "$of: a brand not granted ($refused) is refused");
            } catch (ApiException $e) {
                check($e->getErrorCode() === 'brand_rejected', "$of: a brand not granted ($refused) is refused", $e->getMessage());
            }
        }

        foreach ([['2', $partner], [$partner, '2'], [null, '1'], ['1', null], [null, $default], ['2', '2'], [null, null]] as [$a, $b]) {
            check(call($processor, 'sameBrand', $a, $b), "$of: " . json_encode([$a, $b]) . ' is one brand');
        }
        foreach ([['1', $partner], [null, '2'], [$default, $partner]] as [$a, $b]) {
            check(!call($processor, 'sameBrand', $a, $b), "$of: " . json_encode([$a, $b]) . ' are two');
        }
    }

    Manager::$givesGuids = true;
    (new PartnerRepository())->assignBrand(5, 'guid-b2');
    check(count(Capsule::$tables[PartnerRepository::BRANDS_TABLE]) === 2, 'a brand granted by its number is not granted again by its GUID');
    (new PartnerRepository())->assignBrand(5, 'guid-b3');
    $listed = hub()->handle('getBrands', []);
    check(array_column($listed['brands'], 'brandId') === ['1', '2', 'guid-b3'], 'a new grant is the GUID', $listed);

    grant('guid-b2');
    $listed = hub()->handle('getBrands', []);
    check($listed['defaultBrandId'] === 'guid-b1', 'the default that is not granted is named by its GUID', $listed);
    Manager::$requests = [];
    check(call(processor(), 'sameBrand', 'guid-b2', 'guid-b3') === false && Manager::$requests === [],
        'two GUIDs are compared without asking the access manager');
    Manager::$isDown = true;
    try {
        grant('2');
        call(processor(), 'authorizedBrand', '2', 17);
        check(false, 'an order waits while the access manager does not answer');
    } catch (ApiException $e) {
        check($e->getErrorCode() === 'brands_unavailable', 'an order waits while the access manager does not answer');
    }

    echo "$pass passed, $fail failed\n";
    exit($fail === 0 ? 0 : 1);
}
