<?php

declare(strict_types=1);

/**
 * API client: URL mapping, headers, error classes, budget, rates.
 */

function apiRig(string $key = '', string $base = '', string $network = 'main'): array
{
    $t = new stdClass();
    $t->now = 1_800_000_000;
    $di = new Pimple\Container();
    $cache = new FakeCache();
    $cache->clock = fn (): int => $t->now;
    $http = new FakeHttp();
    $di['cache'] = $cache;
    $di['http_client'] = $http;
    $api = new Payment_Adapter_Bitcoinsv_Api($di, $network, $key, $base);
    $api->useClock(fn (): int => $t->now);
    setPrivate($api, 'sleeper', function () use ($t): void {
        $t->now++;
    });

    return [$api, $http, $cache, $t];
}

function expectTemporary(callable $fn): ?Payment_Adapter_Bitcoinsv_TemporaryError
{
    try {
        $fn();
    } catch (Payment_Adapter_Bitcoinsv_TemporaryError $e) {
        return $e;
    }

    return null;
}

// URL mapping
[$api, $http] = apiRig();
$http->route('GET', '/chain/info', fn () => [200, '{"blocks":977800}']);
assertEquals(977800, $api->tipHeight(), 'tipHeight reads blocks');
assertEquals('https://api.whatsonchain.com/v1/bsv/main/chain/info', $http->log[0]['url'], 'Real WhatsOnChain URL without a base URL');

[$api, $http] = apiRig('', 'http://127.0.0.1:18081/');
$http->route('GET', '/chain/info', fn () => [200, '{"blocks":5}']);
$api->tipHeight();
assertEquals('http://127.0.0.1:18081/api.whatsonchain.com/v1/bsv/main/chain/info', $http->log[0]['url'], 'Base URL turns the host into the first path part');

[$api, $http] = apiRig('', 'ftp://nope');
$http->route('GET', '/chain/info', fn () => [200, '{"blocks":5}']);
$api->tipHeight();
assertEquals('https://api.whatsonchain.com/v1/bsv/main/chain/info', $http->log[0]['url'], 'A base URL that is not http or https is ignored');

[$api, $http] = apiRig('', '', 'test');
$http->route('GET', '/chain/info', fn () => [200, '{"blocks":5}']);
$api->tipHeight();
assertEquals('https://api.whatsonchain.com/v1/bsv/test/chain/info', $http->log[0]['url'], 'Testnet uses the test path');

// Authorization header only on WhatsOnChain
[$api, $http] = apiRig('secret-key');
$http->route('GET', '/chain/info', fn () => [200, '{"blocks":5}']);
$http->route('GET', 'coingecko.com', fn () => [200, '{"bitcoin-cash-sv":{"usd":14.5}}']);
$api->tipHeight();
$api->rate('USD');
assertEquals('secret-key', $http->log[0]['options']['headers']['Authorization'] ?? null, 'WhatsOnChain gets the API key');
assertTrue(!isset($http->log[1]['options']['headers']['Authorization']) && str_contains($http->log[1]['url'], 'coingecko'), 'CoinGecko does not get the key');
assertEquals(4, $http->log[0]["options"]["timeout"], 'Idle timeout is 4 seconds');
assertEquals(6, $http->log[0]['options']['max_duration'], 'Total time limit is 6 seconds');

// History: shapes and errors
$A1 = '1NuJN3KFU3L18DM4aH667FzYF81JzCAUYa';
$A2 = '1NkcHLNnfK97mxzvzBTsNyEtBsTm2euwC4';
$tx1 = str_repeat('ab', 32);
[$api, $http] = apiRig();
$http->route('POST', '/addresses/history/all', fn () => [200, json_encode([
    ['address' => $A1, 'unconfirmed' => ['result' => [], 'error' => ''], 'confirmed' => ['result' => [['tx_hash' => strtoupper($tx1), 'height' => 12], ['tx_hash' => 'zz', 'height' => 3]], 'error' => '']],
    ['address' => $A2, 'unconfirmed' => ['result' => null, 'error' => 'Failed to get History data'], 'confirmed' => ['result' => null, 'error' => '']],
])]);
$h = $api->historyAll([$A1, $A2]);
assertTrue($h[$A1]['ok'] && $h[$A1]['confirmed'] === [$tx1 => 12] && $h[$A1]['unconfirmed'] === [], 'History: txids lowercased, bad ids skipped');
assertTrue(!$h[$A2]['ok'], 'History: result null for one address is not treated as empty');
assertThrows(fn () => $api->historyAll([]), '1 to 20', 'History: no addresses refused');
assertThrows(fn () => $api->historyAll(array_fill(0, 21, $A1)), '1 to 20', 'History: 21 addresses refused');

[$api, $http] = apiRig();
$http->route('POST', '/addresses/history/all', fn () => [404, '']);
$e = expectTemporary(fn () => $api->historyAll([$A1]));
assertTrue($e !== null && str_contains($e->getMessage(), '404'), 'History: 404 on the bulk endpoint is a temporary error, never "no payments"');

foreach ([['500', 500], ['503', 503], ['invalid json', 200], ['not a list', 200]] as [$label, $status]) {
    [$api, $http] = apiRig();
    $body = $label === 'not a list' ? '{"a":1}' : ($label === 'invalid json' ? 'oops' : '');
    $http->route('POST', '/addresses/history/all', fn () => [$status, $body]);
    assertTrue(expectTemporary(fn () => $api->historyAll([$A1])) !== null, "History: {$label} is a temporary error");
}
[$api, $http] = apiRig();
$http->route('POST', '/addresses/history/all', function () {
    throw new RuntimeException('timeout');
});
assertTrue(expectTemporary(fn () => $api->historyAll([$A1])) !== null, 'History: timeout is a temporary error');

foreach ([400, 401, 403] as $code) {
    [$api, $http] = apiRig();
    $http->route('POST', '/addresses/history/all', fn () => [$code, '']);
    $e = expectTemporary(fn () => $api->historyAll([$A1]));
    assertTrue($e !== null && str_contains($e->getMessage(), 'Check the API key'), "History: HTTP {$code} says to check the API key");
}

// 429 and Retry-After
[$api, $http, $cache, $t] = apiRig();
$http->route('POST', '/addresses/history/all', fn () => [429, '', ['Retry-After' => 45]]);
$e = expectTemporary(fn () => $api->historyAll([$A1]));
assertTrue($e !== null && $e->getRetryAfter() === 45, '429 keeps the Retry-After value');
$calls = count($http->log);
$t->now += 1;
$e = expectTemporary(fn () => $api->historyAll([$A1]));
assertTrue($e !== null && count($http->log) === $calls, 'No call is made during the cool-down');
$t->now += 60;
$http->route('POST', '/addresses/history/all', fn () => [200, '[]']);
assertTrue(expectTemporary(fn () => $api->historyAll([$A1])) === null && count($http->log) === $calls + 1, 'Calls resume after the cool-down');

[$api, $http, $cache, $t] = apiRig();
$http->route('POST', '/addresses/history/all', fn () => [429, '']);
$e = expectTemporary(fn () => $api->historyAll([$A1]));
assertTrue($e !== null && $e->getRetryAfter() === 30, '429 without Retry-After waits 30 seconds');

// Transactions: unknown ids are missing, not errors
[$api, $http] = apiRig();
$http->route('POST', '/txs', fn () => [200, json_encode([['txid' => $tx1, 'vout' => []]])]);
$txs = $api->txDetails([strtoupper($tx1), str_repeat('cd', 32)]);
assertTrue(array_keys($txs) === [$tx1], 'txDetails: a missing id is absent from the result');
$http->route('POST', '/txs', fn () => [404, '']);
assertEquals([], $api->txDetails([$tx1]), 'txDetails: 404 means none found');
$http->route('POST', '/txs', fn () => [500, '']);
assertTrue(expectTemporary(fn () => $api->txDetails([$tx1])) !== null, 'txDetails: 500 is temporary');

// Chain tip is cached for 60 seconds
[$api, $http, $cache, $t] = apiRig();
$http->route('GET', '/chain/info', fn () => [200, '{"blocks":900}']);
$api->tipHeight();
$api->tipHeight();
assertEquals(1, $http->count('/chain/info'), 'Chain tip is cached');
$t->now += 61;
$api->tipHeight();
assertEquals(2, $http->count('/chain/info'), 'Chain tip is read again after 60 seconds');
$http->route('GET', '/chain/info', fn () => [404, '']);
$t->now += 61;
assertTrue(expectTemporary(fn () => $api->tipHeight()) !== null, '404 on chain info is temporary');

// Budget: one call per second without a key
[$api, $http, $cache, $t] = apiRig();
$http->route('GET', '/chain/info', fn () => [200, '{"blocks":900}']);
$http->route('POST', '/txs', fn () => [200, '[]']);
$api->tipHeight();
$before = $t->now;
$api->txDetails([$tx1]);
assertEquals($before + 1, $t->now, 'A full second waits once for the next second');
assertEquals(2, count($http->log), 'The call went ahead in the next second');

[$api, $http, $cache, $t] = apiRig();
setPrivate($api, 'sleeper', function (): void {
});
$http->route('POST', '/txs', fn () => [200, '[]']);
$api->txDetails([$tx1]);
$e = expectTemporary(fn () => $api->txDetails([$tx1]));
assertTrue($e !== null && $e->getRetryAfter() === 5 && count($http->log) === 1, 'Second still full after the wait: temporary error, retry in 5');

// Budget: 50 per minute without a key, 240 with a key
[$api, $http, $cache, $t] = apiRig();
$t->now = 1_800_000_000 - (1_800_000_000 % 60);
$http->route('POST', '/txs', fn () => [200, '[]']);
for ($i = 0; $i < 50; $i++) {
    $t->now = 1_800_000_000 - (1_800_000_000 % 60) + $i;
    $api->txDetails([$tx1]);
}
$e = expectTemporary(fn () => $api->txDetails([$tx1]));
assertTrue($e !== null && count($http->log) === 50, 'The 51st call in a minute is refused without a key');
$t->now = 1_800_000_000 - (1_800_000_000 % 60) + 61;
assertTrue(expectTemporary(fn () => $api->txDetails([$tx1])) === null, 'Calls resume in the next minute');

[$api, $http, $cache, $t] = apiRig('key');
$http->route('POST', '/txs', fn () => [200, '[]']);
$start = 1_800_000_000 - (1_800_000_000 % 60);
for ($i = 0; $i < 240; $i++) {
    $t->now = $start + intdiv($i, 4);
    $api->txDetails([$tx1]);
}
$e = expectTemporary(fn () => $api->txDetails([$tx1]));
assertTrue($e !== null && count($http->log) === 240, 'The 241st call in a minute is refused with a key');

// Rates
[$api, $http, $cache, $t] = apiRig();
$http->route('GET', 'coingecko.com', fn () => [200, '{"bitcoin-cash-sv":{"usd":14.25}}']);
assertEquals(14.25, $api->rate('usd'), 'Rate from CoinGecko');
assertEquals(14.25, $api->rate('USD'), 'Rate again');
assertEquals(1, $http->count('coingecko'), 'Rate is cached (one HTTP call)');
$t->now += 121;
$api->rate('USD');
assertEquals(2, $http->count('coingecko'), 'Rate is read again after 120 seconds');
assertTrue(str_contains($http->log[0]['url'], 'precision=full'), 'CoinGecko is asked for full precision');

[$api, $http] = apiRig();
$http->route('GET', 'coingecko.com', fn () => [429, '']);
$http->route('GET', 'coinpaprika.com', fn () => [200, '{"quotes":{"USD":{"price":13.5}}}']);
assertEquals(13.5, $api->rate('USD'), 'Rate falls back to CoinPaprika');

[$api, $http] = apiRig();
$http->route('GET', 'coingecko.com', fn () => [500, '']);
$http->route('GET', 'coinpaprika.com', fn () => [500, '']);
$http->route('GET', '/exchangerate', fn () => [200, '{"rate":12.75,"currency":"USD"}']);
assertEquals(12.75, $api->rate('USD'), 'Rate falls back to WhatsOnChain for USD');

[$api, $http] = apiRig();
$http->route('GET', 'coingecko.com', fn () => [500, '']);
$http->route('GET', 'coinpaprika.com', fn () => [500, '']);
$http->route('GET', '/exchangerate', fn () => [200, '{"rate":12.75}']);
assertEquals(null, $api->rate('EUR'), 'EUR does not use the USD rate of WhatsOnChain');
assertEquals(0, $http->count('/exchangerate'), 'EUR makes no WhatsOnChain rate call');
$calls = count($http->log);
$api->rate('EUR');
assertEquals($calls, count($http->log), 'A failed rate is not asked again for 15 seconds');

foreach ([0, -1, 'abc', '14', 1e12, NAN, null, [1]] as $bad) {
    [$api, $http] = apiRig();
    $http->route('GET', 'coingecko.com', fn () => [200, json_encode(['bitcoin-cash-sv' => ['usd' => is_float($bad) && is_nan($bad) ? 'NaN' : $bad]])]);
    $http->route('GET', 'coinpaprika.com', fn () => [404, '']);
    assertEquals(null, $api->rate('USD'), 'Bad rate value is rejected: ' . json_encode(is_float($bad) && is_nan($bad) ? 'NaN' : $bad));
}
assertEquals(null, apiRig()[0]->rate('US$'), 'A currency code with odd characters is refused');
