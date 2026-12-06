<?php
/**
 * Brand grants, default-brand compatibility, and replay after revocation.
 * Needs the default and two other Manager brands. All grants and product mappings belong to
 * two disposable Hub partners that use the fixture reseller's balance. Places two real orders.
 */

require __DIR__ . '/lib/common.php';
require_once WEBROOT . '/modules/servers/vpnhoodstore/lib/AsyncApiClientFactory.php';
require_once WEBROOT . '/modules/servers/vpnhoodstore/lib/ApiService.php';
require_once WEBROOT . '/modules/addons/vpnhoodpartnerhub/lib/ApiException.php';
require_once WEBROOT . '/modules/addons/vpnhoodpartnerhub/lib/PartnerRepository.php';
require_once WEBROOT . '/modules/addons/vpnhoodpartnerhub/lib/PartnerApiController.php';

use WHMCS\Database\Capsule;
use WHMCS\Module\Addon\VpnHoodPartnerHub\ApiException;
use WHMCS\Module\Addon\VpnHoodPartnerHub\PartnerApiController;
use WHMCS\Module\Addon\VpnHoodPartnerHub\PartnerRepository;
use WHMCS\Module\Addon\VpnHoodPartnerHub\PurchaseRepository;
use WHMCS\Module\Server\VpnHoodStore\ApiService;

const REF = 'reseller-one-month-premium-code';

$reseller = clientByEmail($db, RESELLER_EMAIL);
$fixture = $reseller ? Capsule::table('mod_vpnhood_partners')->where('client_id', $reseller['id'])
    ->orderBy('id')->first() : null;
$repo = new PartnerRepository();
$mapping = $fixture ? $repo->resolveProduct((int) $fixture->id, REF) : null;
if ($mapping === null) {
    bad('fixtures missing — run tests/bootstrap/init-skeleton.sh first');
    finish();
}

$api = new ApiService();
$catalog = $api->getBrandCatalog();
$default = $catalog['defaultBrandId'];
$otherBrands = $default !== null ? array_keys(array_diff_key($catalog['names'], [$default => true])) : [];
if (count($otherBrands) < 2 || !$repo->supportsBrands()) {
    bad('needs the Hub brands schema and the project default plus two other brands in the MANAGER');
    finish();
}
[$shared, $otherOnly] = array_map('strval', array_slice($otherBrands, 0, 2));

function expect(bool $condition, string $message, $detail = null): void
{
    $condition ? ok($message) : bad($message . ($detail !== null ? ' — ' . json_encode($detail) : ''));
}

function refused(callable $call): ?ApiException
{
    try {
        $call();
        return null;
    } catch (ApiException $e) {
        return $e;
    }
}

function keyBrand(ApiService $api, string $accessTokenId): ?string
{
    $data = json_decode($api->getAccessCode($accessTokenId));
    return isset($data->accessToken->brandId) ? (string) $data->accessToken->brandId : null;
}

$partnerIds = [];
$hub = null;
$runId = 'brands-' . bin2hex(random_bytes(8));
try {
    foreach (['buyer', 'other'] as $label) {
        $partnerIds[$label] = (int) $repo->createPartner([
            'client_id' => (int) $reseller['id'],
            'name' => "$runId-$label",
            'status' => 'suspended',
            'ip_allowlist' => '',
        ])['id'];
    }
    $buyer = $partnerIds['buyer'];
    $other = $partnerIds['other'];
    $repo->addProductMapping($buyer, $mapping);
    $hub = new PartnerApiController($repo, $repo->getPartner($buyer));

    $e = refused(fn () => $hub->handle('order', ['downstreamRef' => REF]));
    expect($e?->getErrorCode() === 'brand_rejected', 'new partner cannot buy the default before a grant');
    foreach (['orderForBrand', 'linkOrderForBrand'] as $action) {
        $e = refused(fn () => $hub->handle($action, ['downstreamRef' => REF]));
        expect($e?->getHttpStatus() === 422, "$action requires an explicit brand");
    }

    $repo->assignBrand($buyer, $default);
    $repo->assignBrand($buyer, $shared);
    $repo->assignBrand($other, $shared);
    $repo->assignBrand($other, $otherOnly);
    $listed = $hub->handle('getBrands', []);
    expect($listed['defaultBrandId'] === $default, 'getBrands includes the project default ID');
    expect(array_column($listed['brands'], 'brandId') === [$default, $shared], 'buyer sees only its own grants', $listed);
    $otherHub = new PartnerApiController($repo, $repo->getPartner($other));
    $listed = $otherHub->handle('getBrands', []);
    expect(array_column($listed['brands'], 'brandId') === [$shared, $otherOnly],
        'a shared brand is visible to both grantees and an ungranted default is absent from the list', $listed);

    $missing = 'missing-' . $runId;
    $repo->assignBrand($buyer, $missing); // A stale local grant for a brand Manager no longer has.
    foreach ([$otherOnly, $missing] as $unavailable) {
        $e = refused(fn () => $hub->handle('orderForBrand', ['downstreamRef' => REF, 'brandId' => $unavailable]));
        expect($e?->getHttpStatus() === 403 && $e?->getErrorCode() === 'brand_rejected',
            'a brand must exist and be granted before it can be ordered', $e?->getMessage());
    }

    $request = ['downstreamRef' => REF, 'brandId' => $shared, 'idempotencyKey' => $runId, 'customerReference' => $runId];
    $order = $hub->handle('orderForBrand', $request);
    expect(keyBrand($api, (string) $order['keys'][0]['accessTokenId']) === $shared, 'explicit brand reaches Manager');
    $repo->unassignBrand($buyer, $shared);
    $repeat = $hub->handle('orderForBrand', $request);
    expect($repeat['replayed'] && $repeat['keys'][0]['upstreamOrderId'] === $order['keys'][0]['upstreamOrderId'],
        'the paid order replays after revocation');
    $e = refused(fn () => $hub->handle('orderForBrand', array_replace($request, ['idempotencyKey' => $runId . '-new'])));
    expect($e?->getErrorCode() === 'brand_rejected', 'a new order for the revoked brand is refused');
    unset($request['brandId']);
    $e = refused(fn () => $hub->handle('order', $request));
    expect($e?->getErrorCode() === 'key_mismatch', 'omission cannot replay a purchase of a different brand');

    $legacyRequest = ['downstreamRef' => REF, 'customerReference' => $runId . '-legacy'];
    $legacy = $hub->handle('order', $legacyRequest)['keys'][0];
    expect(keyBrand($api, (string) $legacy['accessTokenId']) === $default, 'an omitted brand provisions the project default');
    Capsule::table(PurchaseRepository::TABLE)->where('partner_id', $buyer)->where('order_id', $legacy['upstreamOrderId'])
        ->update(['brand_id' => null]); // Simulate the spelling of a pre-upgrade order already paid and delivered.
    $legacyRequest['idempotencyKey'] = $runId . '-legacy';
    $link = $hub->handle('linkOrderForBrand', $legacyRequest + [
        'brandId' => $default, 'upstreamOrderId' => $legacy['upstreamOrderId'],
    ]);
    expect($link['linked'] && $link['keys'][0]['upstreamOrderId'] === $legacy['upstreamOrderId'],
        'an explicit default links the paid legacy order');
    $repo->unassignBrand($buyer, $default);
    $repeat = $hub->handle('order', $legacyRequest);
    expect($repeat['replayed'] && $repeat['keys'][0]['upstreamOrderId'] === $legacy['upstreamOrderId'],
        'the legacy order still replays with no default grant');
    $e = refused(fn () => $hub->handle('order', ['downstreamRef' => REF]));
    expect($e?->getErrorCode() === 'brand_rejected', 'omitting a brand cannot bypass default-grant revocation');
} catch (\Throwable $e) {
    bad('unexpected: ' . $e->getMessage());
} finally {
    foreach ($partnerIds as $partnerId) {
        $orders = Capsule::table(PurchaseRepository::TABLE)->where('partner_id', $partnerId)
            ->whereNotNull('order_id')->pluck('order_id');
        $cleaned = true;
        foreach ($orders as $orderId) {
            try {
                $hub->handle('terminate', ['upstreamOrderId' => (int) $orderId]);
            } catch (\Throwable $e) {
                $cleaned = false;
                bad("cleanup: order #$orderId not terminated: " . $e->getMessage());
            }
        }
        if ($cleaned) {
            $repo->deletePartner($partnerId);
        }
    }
}

finish();
