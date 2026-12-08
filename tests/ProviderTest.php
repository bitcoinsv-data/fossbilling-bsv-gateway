<?php

declare(strict_types=1);

/**
 * Chain data providers: normalisation, fallback, pacing and no keys.
 * Fixtures use made-up transaction ids and well known test addresses.
 */

/** @param ?list<string> $only the chain data services that may be asked, or null for the real order */
function provRig(?array $only = null, string $network = 'main'): array
{
    $t = new stdClass();
    $t->now = 1_800_000_000;
    $di = new Pimple\Container();
    $cache = new FakeCache();
    $cache->clock = fn (): int => $t->now;
    $http = new FakeHttp();
    $logger = new FakeLogger();
    $di['cache'] = $cache;
    $di['http_client'] = $http;
    $di['logger'] = $logger;
    $api = new RestrictedApi($di, $network, '');
    if ($only !== null) {
        $api->only = $only;
    }
    $api->useClock(fn (): int => $t->now);
    setPrivate($api, 'sleeper', function () use ($t): void {
        $t->now++;
    });

    return [$api, $http, $cache, $t, $logger];
}

function provTemporary(callable $fn): ?Payment_Adapter_Bitcoinsv_TemporaryError
{
    try {
        $fn();
    } catch (Payment_Adapter_Bitcoinsv_TemporaryError $e) {
        return $e;
    }

    return null;
}

$PA = '1NuJN3KFU3L18DM4aH667FzYF81JzCAUYa';
$PB = '1NkcHLNnfK97mxzvzBTsNyEtBsTm2euwC4';
$T1 = str_repeat('ab', 32);
$T2 = str_repeat('cd', 32);
$T3 = str_repeat('ef', 32);
$WOC = 'api.whatsonchain.com';
$BB = 'bananablocks.com';
$BT = 'api.bitails.io';

$wocHistory = fn (string $addr, array $unc, array $con) => ['address' => $addr, 'unconfirmed' => ['result' => $unc, 'error' => ''], 'confirmed' => ['result' => $con, 'error' => '']];

// ---- Provider list and order ----
[$api] = provRig();
assertEquals(['whatsonchain', 'bananablocks', 'bitails'], array_map(fn ($p) => $p->name(), $api->providers()), 'Fixed order: WhatsOnChain, BananaBlocks, Bitails last');
[$api] = provRig(null, 'test');
assertEquals(['whatsonchain'], array_map(fn ($p) => $p->name(), $api->providers()), 'Test Mode asks WhatsOnChain only');

// ---- WhatsOnChain and BananaBlocks normalisation ----
[$api, $http] = provRig(['bananablocks']);
$http->route('POST', '/addresses/history/all', fn () => [200, json_encode([
    $wocHistory($PA, [['tx_hash' => $T3]], [['tx_hash' => $T2, 'height' => 900], ['tx_hash' => $T1, 'height' => 800]]),
]), ['X-BB-Unconfirmed-Reliable' => 'true']]);
$h = $api->historyAll([$PA]);
assertTrue($h[$PA]['ok'] && $h[$PA]['complete'] && $h[$PA]['source'] === 'bananablocks', 'BananaBlocks history is read like WhatsOnChain and marked complete');
assertEquals([$T2 => 900, $T1 => 800], $h[$PA]['confirmed'], 'Rows are keyed by txid, so the list order does not matter');
assertEquals([$T3], $h[$PA]['unconfirmed'], 'Unconfirmed txids kept');
assertEquals('https://bananablocks.com/api/v1/bsv/main/addresses/history/all', $http->log[0]['url'], 'BananaBlocks URL');

[$api, $http] = provRig(['bananablocks']);
$http->route('POST', '/addresses/history/all', fn () => [200, '[]', ['X-BB-Unconfirmed-Reliable' => 'false']]);
$e = provTemporary(fn () => $api->historyAll([$PA]));
assertTrue($e !== null && str_contains($e->getMessage(), 'not reliable'), 'BananaBlocks with an unreliable mempool list is a failure, not an empty history');

[$api, $http] = provRig(['bananablocks']);
$http->route('POST', '/addresses/history/all', fn () => [200, json_encode([
    ['address' => $PA, 'unconfirmed' => ['result' => [], 'error' => ''], 'confirmed' => ['result' => null, 'error' => 'truncated']],
])]);
assertTrue($api->historyAll([$PA])[$PA]['ok'] === false, 'BananaBlocks truncated entry is not ok');

[$api, $http] = provRig(['bananablocks']);
$http->route('POST', '/txs', fn () => [200, json_encode([['txid' => $T1, 'vout' => []], ['error' => 'not found', 'txid' => $T2]])]);
assertEquals([$T1], array_keys($api->txDetails([$T1, $T2])), 'BananaBlocks error entries in /txs are skipped');

[$api, $http] = provRig(['bananablocks']);
$http->route('GET', '/chain/info', fn () => [200, '{"blocks":4242}']);
assertEquals(4242, $api->tipHeight(), 'BananaBlocks tip from chain/info');

// ---- Bitails normalisation ----
$bitailsOnly = function (): array {
    [$api, $http, $cache, $t, $logger] = provRig();
    // WhatsOnChain and BananaBlocks are down.
    $http->route('POST', 'whatsonchain.com', fn () => [503, '']);
    $http->route('GET', 'whatsonchain.com', fn () => [503, '']);
    $http->route('POST', 'bananablocks.com', fn () => [503, '']);
    $http->route('GET', 'bananablocks.com', fn () => [503, '']);

    return [$api, $http, $cache, $t, $logger];
};
[$api, $http] = $bitailsOnly();
$http->route('POST', '/address/history/multi', fn () => [201, json_encode([
    ['address' => $PA, 'txid' => strtoupper($T1), 'blockheight' => 800, 'time' => 1],
    ['address' => $PA, 'txid' => $T2, 'blockheight' => 0, 'time' => 2],
    ['address' => $PB, 'txid' => 'zz', 'blockheight' => 5],
])]);
$h = $api->historyAll([$PA, $PB]);
assertTrue($h[$PA]['ok'] && !$h[$PA]['complete'] && $h[$PA]['source'] === 'bitails', 'Bitails history is marked incomplete');
assertEquals([$T1 => 800], $h[$PA]['confirmed'], 'Bitails: only rows with a block height count, txid lowercased');
assertEquals([], $h[$PA]['unconfirmed'], 'Bitails never lists unconfirmed transactions');
assertTrue($h[$PB]['ok'] && $h[$PB]['confirmed'] === [], 'Bitails: an address with no rows has no confirmed data, and is not complete');
assertEquals('https://api.bitails.io/address/history/multi', $http->log[count($http->log) - 1]['url'], 'Bitails history URL');
assertEquals(['addresses' => [$PA, $PB]], $http->log[count($http->log) - 1]['options']['json'], 'Bitails history body');

[$api, $http] = $bitailsOnly();
$http->route('POST', '/tx/multi', fn () => [201, json_encode([
    ['txid' => $T1, 'blockheight' => 800, 'blocktime' => 1700000000, 'confirmations' => 3,
        'outputs' => [['index' => 0, 'satoshis' => 64279, 'script' => '76a914aa88ac'], ['index' => 1, 'satoshis' => 5, 'script' => '00']],
        'inputs' => [['source' => ['txid' => $T3, 'index' => 2]]]],
    null,
])]);
$txs = $api->txDetails([$T1, $T2]);
assertEquals([$T1], array_keys($txs), 'Bitails: a null entry (unknown txid) is skipped');
assertEquals('0.00064279', $txs[$T1]['vout'][0]['value'], 'Bitails satoshis become the 8 decimal text of WhatsOnChain');
assertEquals('76a914aa88ac', $txs[$T1]['vout'][0]['scriptPubKey']['hex'], 'Bitails script mapped');
assertEquals($T3, $txs[$T1]['vin'][0]['txid'], 'Bitails input source mapped');
assertEquals(2, $txs[$T1]['vin'][0]['vout'], 'Bitails input index mapped');
assertEquals(['txsIds' => [$T1, $T2]], $http->log[count($http->log) - 1]['options']['json'], 'Bitails tx body uses txsIds');

// A cut or unreadable Bitails transaction is left out whole, so it stays unknown and is asked again.
$fullTx = ['txid' => $T1, 'blockheight' => 800, 'blocktime' => 1700000000, 'confirmations' => 3,
    'inputsCount' => 1, 'partialInputs' => false, 'inputs' => [['source' => ['txid' => $T3, 'index' => 2]]],
    'outputsCount' => 2, 'partialOutputs' => false,
    'outputs' => [['index' => 0, 'satoshis' => 64279, 'script' => '76a914aa88ac', 'partialScript' => false], ['index' => 1, 'satoshis' => 5, 'script' => '00', 'partialScript' => false]]];
$bitailsTx = function (array $tx) use ($bitailsOnly, $T1): array {
    [$api, $http] = $bitailsOnly();
    $http->route('POST', '/tx/multi', fn () => [201, json_encode([$tx])]);

    return $api->txDetails([$T1]);
};
assertEquals([$T1], array_keys($bitailsTx($fullTx)), 'Bitails: a complete transaction with all its outputs is read');
$cut = [
    'partialOutputs is true' => ['partialOutputs' => true],
    'partialInputs is true' => ['partialInputs' => true],
    'outputsCount differs from the outputs listed' => ['outputsCount' => 151],
    'inputsCount differs from the inputs listed' => ['inputsCount' => 3],
    'an output has a cut script' => ['outputs' => [$fullTx['outputs'][0], ['index' => 1, 'satoshis' => 5, 'script' => '6a', 'partialScript' => true]]],
    'an output has no integer satoshis' => ['outputs' => [$fullTx['outputs'][0], ['index' => 1, 'satoshis' => '5', 'script' => '00']]],
    'an output has no script' => ['outputs' => [$fullTx['outputs'][0], ['index' => 1, 'satoshis' => 5]]],
    'the outputs are missing' => ['outputs' => null],
    'the inputs are missing' => ['inputs' => null],
];
foreach ($cut as $label => $change) {
    assertEquals([], $bitailsTx(array_merge($fullTx, $change)), "Bitails: the whole transaction is left out when {$label}");
}

foreach ([1, 546, 64279, 99999999, 100000001, 999999999999999] as $sats) {
    $text = Payment_Adapter_Bitcoinsv_Provider_Bitails::satoshisToBsvText($sats);
    assertEquals($sats, (int) round(((float) $text) * 1e8), "Satoshi text round trip for {$sats}");
}
assertEquals('1.00000001', Payment_Adapter_Bitcoinsv_Provider_Bitails::satoshisToBsvText(100000001), 'Satoshi text shape');

[$api, $http] = $bitailsOnly();
$http->route('GET', '/network/info', fn () => [200, '{"blocks":777}']);
assertEquals(777, $api->tipHeight(), 'Bitails tip from network/info');

// ---- Fallback ----
foreach ([['timeout', null], ['500', 500], ['429', 429], ['bad json', 200], ['404 on history', 404]] as [$label, $status]) {
    [$api, $http] = provRig();
    $http->route('POST', $WOC, function () use ($status, $label) {
        if ($status === null) {
            throw new RuntimeException('timeout');
        }

        return [$status, $label === 'bad json' ? 'oops' : ''];
    });
    $http->route('POST', $BB, fn () => [200, json_encode([['address' => $PA, 'unconfirmed' => ['result' => [], 'error' => ''], 'confirmed' => ['result' => [], 'error' => '']]])]);
    $h = $api->historyAll([$PA]);
    assertTrue($h[$PA]['source'] === 'bananablocks' && $h[$PA]['complete'], "WhatsOnChain {$label}: BananaBlocks answers the whole call");
}

[$api, $http] = provRig();
$http->route('POST', $WOC, fn () => [401, '']);
$http->route('POST', $BB, fn () => [200, json_encode([$wocHistory($PA, [], [])])]);
$h = $api->historyAll([$PA]);
assertTrue($h[$PA]['source'] === 'bananablocks', 'A refused request to WhatsOnChain falls back to BananaBlocks');

[$api, $http] = provRig();
$http->route('POST', 'whatsonchain.com', fn () => [503, '']);
$http->route('POST', 'bananablocks.com', fn () => [503, '']);
$http->route('POST', 'bitails.io', fn () => [503, '']);
$e = provTemporary(fn () => $api->historyAll([$PA]));
assertTrue($e !== null && str_contains($e->getMessage(), 'No chain data provider answered'), 'All providers failed: a temporary error, never an empty history');

[$api, $http] = provRig();
$http->route('POST', 'whatsonchain.com', fn () => [503, '', ['Retry-After' => 40]]);
$http->route('POST', 'bananablocks.com', fn () => [503, '', ['Retry-After' => 12]]);
$http->route('POST', 'bitails.io', fn () => [503, '', ['Retry-After' => 90]]);
$e = provTemporary(fn () => $api->historyAll([$PA]));
assertEquals(12, $e?->getRetryAfter(), 'All failed: the shortest retry time is reported');

[$api, $http] = provRig();
$http->route('POST', 'whatsonchain.com', fn () => [200, json_encode([$wocHistory($PA, [], [['tx_hash' => $T1, 'height' => 5]]), ['address' => $PB, 'unconfirmed' => ['result' => null, 'error' => 'x'], 'confirmed' => ['result' => null, 'error' => '']]])]);
$h = $api->historyAll([$PA, $PB]);
assertTrue($h[$PB]['ok'] === false && $http->count('bananablocks') === 0, 'A failed address in a good answer is not asked again from another provider');

[$api, $http, $cache, $t] = provRig();
$http->route('POST', 'whatsonchain.com', fn () => [429, '']);
$http->route('POST', 'bananablocks.com', fn () => [200, json_encode([$wocHistory($PA, [], [])])]);
$api->historyAll([$PA]);
$t->now += 5;
$before = $http->count('whatsonchain.com');
$api->historyAll([$PA]);
assertEquals($before, $http->count('whatsonchain.com'), 'A provider in its cool-down is skipped without a request');
assertEquals(2, $http->count('bananablocks.com'), 'The next provider answered both calls');

// ---- No keys ----
[$api, $http] = provRig();
$http->route('POST', 'whatsonchain.com', fn () => [503, '']);
$http->route('POST', 'bananablocks.com', fn () => [503, '']);
$http->route('POST', 'bitails.io', fn () => [201, '[]']);
$api->historyAll([$PA]);
assertEquals(3, count($http->log), 'The three services were asked in order');
foreach ($http->log as $l) {
    assertEquals(['Accept' => 'application/json'], $l['options']['headers'], 'No call carries a key: ' . $l['url']);
}
assertTrue(str_contains($http->log[0]['url'], 'whatsonchain') && str_contains($http->log[1]['url'], 'bananablocks') && str_contains($http->log[2]['url'], 'bitails'), 'The order of the calls is WhatsOnChain, BananaBlocks, Bitails');

[$api, $http, $cache, $t, $logger] = provRig();
$http->route('POST', 'whatsonchain.com', fn () => [401, '']);
$http->route('POST', 'bananablocks.com', fn () => [403, '']);
$http->route('POST', 'bitails.io', fn () => [201, '[]']);
$api->historyAll([$PA]);
assertEquals(0, count($logger->lines), 'A refusal writes no line about a key');
assertEquals(3, count($http->log), 'A refusal is not repeated without a key');

// ---- Pacing ----
[$api, $http, $cache, $t] = provRig();
$http->route('POST', 'whatsonchain.com', fn () => [200, '[]']);
$http->route('POST', 'bananablocks.com', fn () => [200, '[]']);
$t->now = 1_800_000_000 - (1_800_000_000 % 60);
$start = $t->now;
for ($i = 0; $i < 50; $i++) {
    $t->now = $start + $i;
    $api->txDetails([$T1]);
}
$t->now = $start + 55;
$api->txDetails([$T1]);
assertEquals(50, $http->count('whatsonchain.com'), 'WhatsOnChain: 50 calls a minute, then the next provider is used');
assertEquals(1, $http->count('bananablocks.com'), 'The 51st call went to BananaBlocks, which has its own budget');

$busy = '{"error": "server busy, retry shortly"}';
$limited = '{"error": "rate limit exceeded"}';
foreach ([
    ['"server busy" with Retry-After 5 cools down 5 seconds', $busy, ['Retry-After' => 5], 5],
    ['"server busy" without Retry-After cools down 5 seconds', $busy, [], 5],
    ['"rate limit exceeded" with a short Retry-After still cools down 60 seconds', $limited, ['Retry-After' => 5], 60],
    ['429 with another body and Retry-After 1 cools down 60 seconds', 'error', ['Retry-After' => 1], 60],
    ['429 without a body or Retry-After cools down 60 seconds', '', [], 60],
] as [$label, $body, $headers, $seconds]) {
    [$api, $http, $cache, $t] = provRig(['bananablocks']);
    $http->route('POST', 'bananablocks.com', fn () => [429, $body, $headers]);
    provTemporary(fn () => $api->txDetails([$T1]));
    $cool = $cache->getItem('bsv_gateway.bananablocks.cool');
    assertTrue($cool->isHit() && $cool->get() === $t->now + $seconds, 'BananaBlocks ' . $label);
}
[$api, $http, $cache, $t] = provRig(['whatsonchain', 'bananablocks']);
$http->route('POST', 'bananablocks.com', fn () => [429, $busy, ['Retry-After' => 5]]);
$http->route('POST', 'whatsonchain.com', fn () => [503, '']);
provTemporary(fn () => $api->txDetails([$T1]));
$t->now += 6;
$before = $http->count('bananablocks.com');
provTemporary(fn () => $api->txDetails([$T1]));
assertEquals($before + 1, $http->count('bananablocks.com'), 'BananaBlocks is asked again once the "server busy" wait is over');
[$api, $http, $cache, $t] = provRig(['whatsonchain']);
$http->route('POST', 'whatsonchain.com', fn () => [429, '']);
provTemporary(fn () => $api->txDetails([$T1]));
assertEquals($t->now + 30, $cache->getItem('bsv_gateway.whatsonchain.cool')->get(), 'WhatsOnChain 429 cools down at least 30 seconds');

[$api, $http, $cache, $t] = $bitailsOnly();
$http->route('POST', 'bitails.io', fn () => [201, '[]']);
for ($i = 0; $i < 833; $i++) {
    $t->now = 1_800_000_000 - (1_800_000_000 % 86400) + 100 + $i * 3;
    $api->txDetails([$T1]);
    if ($i % 20 === 19) {
        $http->log = [];
    }
}
$bitailsCalls = 0;
$t->now = 1_800_000_000 - (1_800_000_000 % 86400) + 80000;
$http->log = [];
$e = provTemporary(fn () => $api->txDetails([$T1]));
assertTrue($e !== null && $http->count('bitails.io') === 0, 'Bitails: no call after 833 in a UTC day');
$t->now = 1_800_000_000 - (1_800_000_000 % 86400) + 86400 + 5;
$http->log = [];
provTemporary(fn () => $api->txDetails([$T1]));
assertEquals(1, $http->count('bitails.io'), 'Bitails: the day counter starts again at midnight UTC');

// ---- Probe for the setup check ----
[$api, $http] = provRig(['whatsonchain']);
$http->route('GET', 'bananablocks.com', fn () => [200, '{"blocks":12}']);
assertEquals(12, $api->probe('bananablocks'), 'probe asks one named provider even when it is not in the list');
$http->route('GET', 'bitails.io', fn () => [200, '{"blocks":13}']);
assertEquals(13, $api->probe('bitails'), 'probe reads Bitails network/info');
[$api] = provRig(null, 'test');
assertTrue(provTemporary(fn () => $api->probe('bitails')) !== null, 'probe: Bitails is not available in Test Mode');
