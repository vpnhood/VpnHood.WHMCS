<?php

namespace WHMCS\Module\Server\VpnHoodStore;

use Exception;
use JetBrains\PhpStorm\NoReturn;
use WHMCS\Database\Capsule;
use WHMCS\Module\Server\VpnHoodStore\AsyncApiClientFactory;

class ApiService
{
    private $client;
    private $projectId;
    private array $currentIds = [];
    private const DEFAULT_ENDPOINT = 'https://api.vpnhood.com/api';

    /** MANAGER's API address: the addon's API Address, or VpnHood! MANAGER's own when it is empty. */
    public static function endpoint(): string
    {
        $url = trim((string) Capsule::table('tbladdonmodules')
            ->where('module', 'vpnhoodconfig')->where('setting', 'ApiUrl')->value('value'));
        return rtrim($url !== '' ? $url : self::DEFAULT_ENDPOINT, '/');
    }

    /** fetch global settings from the VpnHood addon module using Capsule ORM **/
    private function get_vpnhoodstore_addon_params(): array {
        $settings = Capsule::table('tbladdonmodules')
            ->where('module', 'vpnhoodconfig')
            ->pluck('value', 'setting');

        return [
            'apikey'   => $settings['APIKey'] ?? '',
            'endpoint' => self::endpoint(),
            'projectId'    => $settings['ProjectId'] ?? '',
        ];
    }

    public function __construct()
    {
        $settings = $this->get_vpnhoodstore_addon_params();

        // Validate required keys
        if (empty($settings['apikey']) || empty($settings['projectId'])) {
            logModuleCall('vpnhoodstore','ApiService construct', $settings, 'Missing required addon settings: APIKey or ProjectId');
        }

        $this->projectId = $settings['projectId'];
        $factory = AsyncApiClientFactory::getInstance($settings['endpoint'], $settings['apikey']);
        $this->client = $factory->createAsyncClient();
    }

    public function createAccessToken(array $createParams): string{
        return ($this->client)("/projects/{$this->projectId}/access-keys", 'POST', $createParams);
    }

    public function updateAccessToken(string $accessTokenId, array $updateParams):void{
        ($this->client)("/projects/{$this->projectId}/access-keys/{$accessTokenId}", 'PATCH', $updateParams);
    }

    public function getAccessCode(string $accessTokenId): string{
        return ($this->client)("/projects/{$this->projectId}/access-keys/{$accessTokenId}", 'GET');
    }

    public function getAccessCodeCsvFile(string $customerId, string $orderId): string{
        return ($this->client)("/projects/{$this->projectId}/access-keys/export-csv?customerId={$customerId}&orderId={$orderId}&shopId=WHMCS", 'GET');
    }

    public function getServerFarms(): array{
        $serverFarms = ($this->client)("/projects/{$this->projectId}/server-farms", 'GET');
        return json_decode($serverFarms);
    }

    public function getAccessTokenProfiles(): array{
        $accessTokenProfiles = ($this->client)("/projects/{$this->projectId}/access-key-profiles", 'GET');
        return json_decode($accessTokenProfiles);
    }
    public function getAccessTokenGroups(): array{
        $accessTokenGroups = ($this->client)("/projects/{$this->projectId}/access-key-groups", 'GET');
        return json_decode($accessTokenGroups);
    }

    /**
     * The id the access manager's lists give now for one saved here. They gave numbers before they gave GUIDs, and the
     * access manager still answers to a number it gave; any other id, and a number it does not know, stay as they are.
     */
    public function currentAccessTokenProfileId(string $savedId): string
    {
        return $this->currentId('access-key-profiles', 'accessTokenProfileId', $savedId);
    }

    /** As currentAccessTokenProfileId, for a group. */
    public function currentAccessTokenGroupId(string $savedId): string
    {
        return $this->currentId('access-key-groups', 'accessTokenGroupId', $savedId);
    }

    /** As currentAccessTokenProfileId, for a brand. */
    public function currentBrandId(string $savedId): string
    {
        return $this->currentId('brands', 'brandId', $savedId);
    }

    private function currentId(string $path, string $property, string $savedId): string
    {
        if (!ctype_digit($savedId)) {
            return $savedId;
        }
        if (!isset($this->currentIds[$path][$savedId])) {
            try {
                $item = json_decode(($this->client)("/projects/{$this->projectId}/{$path}/{$savedId}", 'GET'),
                    false, 512, JSON_THROW_ON_ERROR);
            } catch (Exception $e) {
                if ($e->getCode() !== 404) {
                    throw $e;
                }
                $item = null;
            }
            $this->currentIds[$path][$savedId] = (string) ($item->$property ?? $savedId);
        }
        return $this->currentIds[$path][$savedId];
    }

    public function getBrands(): array{
        $brands = ($this->client)("/projects/{$this->projectId}/brands", 'GET');
        $decoded = json_decode($brands, false, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \UnexpectedValueException('The access manager returned an invalid brands list.');
        }
        return $decoded;
    }

    /** @return array{names: array, defaultBrandId: ?string} */
    public function getBrandCatalog(): array
    {
        $names = [];
        $defaultBrandId = null;
        foreach ($this->getBrands() as $brand) {
            $id = (string) ($brand->brandId ?? '');
            if ($id === '' || !isset($brand->brandName) || isset($names[$id])) {
                throw new \UnexpectedValueException('The access manager returned an invalid brand.');
            }
            $names[$id] = (string) $brand->brandName;
            if (($brand->isDefault ?? false) === true) {
                if ($defaultBrandId !== null) {
                    throw new \UnexpectedValueException('The access manager returned more than one default brand.');
                }
                $defaultBrandId = $id;
            }
        }
        return ['names' => $names, 'defaultBrandId' => $defaultBrandId];
    }
}
