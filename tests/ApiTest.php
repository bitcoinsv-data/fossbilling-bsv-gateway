<?php

declare(strict_types=1);

/**
 * API client: URL mapping, headers, error classes, budget, rates.
 */

function apiRig(string $key = '', string $base = '', string $network = 'main', string $rateFallback = 'coingecko'): array
{
    $t = new stdClass();
    $t->now = 1_800_000_000;
    $di = new Pimple\Container();
    $cache = new FakeCache();
    $cache->clock = fn (): int => $t->now;
    $http = new FakeHttp();
    $di['cache'] = $cache;
    $di['http_client'] = $http;
    // The rate tests below were written for BananaBlocks first and CoinGecko behind it.
    $api = new Payment_Adapter_Bitcoinsv_Api($di, $network, $key, $base, ['rate_source' => 'bananablocks', 'rate_fallback' => $rateFallback]);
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
$cgCall = array_values(array_filter($http->log, static fn (array $l): bool => str_contains($l['url'], 'coingecko')))[0];
assertTrue(!isset($cgCall['options']['headers']['Authorization']), 'CoinGecko does not get the key');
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
/** A BananaBlocks rate answer, updated $age seconds before the rig's clock. */
function bbAnswer(object $t, float|string|null $rate, string $cur = 'USD', int $age = 0): array
{
    return [200, json_encode(['currency' => $cur, 'rate' => $rate, 'updated_at' => gmdate('Y-m-d\TH:i:s\Z', $t->now - $age)])];
}

// USD: BananaBlocks first, no other call
[$api, $http, $cache, $t] = apiRig();
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => bbAnswer($t, 14.25));
$http->route('GET', 'coingecko.com', fn () => [200, '{"bitcoin-cash-sv":{"usd":99}}']);
$http->route('GET', 'api.whatsonchain.com/v1/bsv/main/exchangerate', fn () => [200, '{"rate":98}']);
assertEquals(['rate' => 14.25, 'source' => 'bananablocks'], $api->rateQuote('usd'), 'USD rate from BananaBlocks');
assertEquals('https://bananablocks.com/api/v1/exchangerate?currency=usd', $http->log[0]['url'], 'BananaBlocks URL with the lower case code');
assertEquals(1, count($http->log), 'USD from BananaBlocks makes no WhatsOnChain or CoinGecko call');
assertEquals(14.25, $api->rate('USD'), 'rate() returns the number');
assertEquals(1, count($http->log), 'A second call within 120 seconds makes no HTTP call');
assertEquals('bananablocks', $api->rateQuote('USD')['source'], 'The cached rate keeps its source');
$t->now += 121;
$api->rate('USD');
assertEquals(2, count($http->log), 'The rate is read again after 120 seconds');

// EUR from BananaBlocks
[$api, $http, $cache, $t] = apiRig();
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => bbAnswer($t, 12.5, 'EUR'));
assertEquals(['rate' => 12.5, 'source' => 'bananablocks'], $api->rateQuote('EUR'), 'EUR rate from BananaBlocks');
assertEquals('https://bananablocks.com/api/v1/exchangerate?currency=eur', $http->log[0]['url'], 'BananaBlocks URL for EUR');
foreach (['GBP', 'CAD', 'AUD', 'JPY', 'CNY'] as $cur) {
    [$api, $http, , $t] = apiRig();
    $http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => bbAnswer($t, 3.0, $cur));
    assertEquals('bananablocks', $api->rateQuote($cur)['source'] ?? null, "{$cur} is asked from BananaBlocks");
}

// Keys: BananaBlocks key as Bearer only when set, WhatsOnChain key never to BananaBlocks, CoinGecko no key
[$api, $http, , $t] = apiRig();
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => bbAnswer($t, 14.25));
$api->rate('USD');
assertTrue(!isset($http->log[0]['options']['headers']['Authorization']), 'No BananaBlocks key: no Authorization header on the rate call');
$di = new Pimple\Container();
$cache = new FakeCache();
$http = new FakeHttp();
$t = (object) ['now' => 1_800_000_000];
$cache->clock = fn (): int => $t->now;
$di['cache'] = $cache;
$di['http_client'] = $http;
$api = new Payment_Adapter_Bitcoinsv_Api($di, 'main', 'woc-secret', '', ['keys' => ['bananablocks' => 'bb-secret'], 'rate_source' => 'bananablocks', 'rate_fallback' => 'whatsonchain']);
$api->useClock(fn (): int => $t->now);
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => [503, '']);
$http->route('GET', 'api.whatsonchain.com/v1/bsv/main/exchangerate', fn () => [503, '']);
$http->route('GET', 'coingecko.com', fn () => [200, '{"bitcoin-cash-sv":{"usd":14.5}}']);
$api->rate('USD');
assertEquals('Bearer bb-secret', $http->log[0]['options']['headers']['Authorization'] ?? null, 'The BananaBlocks key goes to BananaBlocks as Bearer');
assertTrue(!str_contains(json_encode($http->log[0]['options']['headers']), 'woc-secret'), 'The WhatsOnChain key never goes to BananaBlocks');
assertEquals('woc-secret', $http->log[1]['options']['headers']['Authorization'] ?? null, 'WhatsOnChain gets its own key for the rate');
[$api, $http] = apiRig('woc-secret');
setPrivate($api, 'rateSource', 'coingecko');
setPrivate($api, 'keys', ['whatsonchain' => 'woc-secret', 'bananablocks' => 'bb-secret']);
$http->route('GET', 'coingecko.com', fn () => [200, '{"bitcoin-cash-sv":{"usd":14.5}}']);
$api->rate('USD');
assertTrue(!isset($http->log[0]['options']['headers']['Authorization']) && str_contains($http->log[0]['url'], 'coingecko'), 'CoinGecko gets no key');

// BananaBlocks answers that are rejected
$badAnswers = [
    '601 seconds old' => fn ($t) => bbAnswer($t, 14.0, 'USD', 601),
    '10 minutes old is accepted' => null,
    'more than 5 minutes ahead' => fn ($t) => bbAnswer($t, 14.0, 'USD', -301),
    'updated_at missing' => fn ($t) => [200, '{"currency":"USD","rate":14.0}'],
    'updated_at not a date' => fn ($t) => [200, '{"currency":"USD","rate":14.0,"updated_at":"yesterday"}'],
    'updated_at a number' => fn ($t) => [200, json_encode(['currency' => 'USD', 'rate' => 14.0, 'updated_at' => $t->now])],
    'another currency' => fn ($t) => bbAnswer($t, 14.0, 'EUR'),
    'currency missing' => fn ($t) => [200, json_encode(['rate' => 14.0, 'updated_at' => gmdate('Y-m-d\TH:i:s\Z', $t->now)])],
    'not an object' => fn ($t) => [200, '14.0'],
];
foreach ($badAnswers as $label => $answer) {
    if ($answer === null) {
        [$api, $http, , $t] = apiRig();
        $http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => bbAnswer($t, 14.0, 'USD', 600));
        assertEquals('bananablocks', $api->rateQuote('USD')['source'] ?? null, 'A BananaBlocks rate exactly 600 seconds old is accepted');
        continue;
    }
    [$api, $http, , $t] = apiRig('', '', 'main', 'whatsonchain');
    $http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => $answer($t));
    $http->route('GET', 'api.whatsonchain.com/v1/bsv/main/exchangerate', fn () => [200, '{"rate":12.75}']);
    assertEquals(['rate' => 12.75, 'source' => 'whatsonchain'], $api->rateQuote('USD'), "BananaBlocks answer rejected ({$label}): next source");
}
foreach ([0, -1, 'abc', '14', 1e12, null, [1]] as $bad) {
    [$api, $http, , $t] = apiRig();
    $http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => [200, json_encode(['currency' => 'USD', 'rate' => $bad, 'updated_at' => gmdate('Y-m-d\TH:i:s\Z', $t->now)])]);
    assertEquals(null, $api->rateQuote('USD'), 'Bad BananaBlocks rate value is rejected: ' . json_encode($bad));
}

// BananaBlocks 503: the fallback answers. USD can use WhatsOnChain, EUR cannot.
[$api, $http] = apiRig('', '', 'main', 'whatsonchain');
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => [503, '']);
$http->route('GET', 'api.whatsonchain.com/v1/bsv/main/exchangerate', fn () => [200, '{"rate":12.75,"currency":"USD"}']);
$http->route('GET', 'coingecko.com', fn () => [200, '{"bitcoin-cash-sv":{"usd":99}}']);
assertEquals(['rate' => 12.75, 'source' => 'whatsonchain'], $api->rateQuote('USD'), 'BananaBlocks 503: USD from WhatsOnChain');
assertEquals(0, $http->count('coingecko'), 'WhatsOnChain answered: CoinGecko is not asked');
[$api, $http] = apiRig();
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => [503, '']);
$http->route('GET', 'api.whatsonchain.com/v1/bsv/main/exchangerate', fn () => [200, '{"rate":12.75}']);
$http->route('GET', 'coingecko.com', fn () => [200, '{"bitcoin-cash-sv":{"eur":11.5}}']);
assertEquals(['rate' => 11.5, 'source' => 'coingecko'], $api->rateQuote('EUR'), 'BananaBlocks 503: EUR from CoinGecko');
assertEquals(0, $http->count('api.whatsonchain.com'), 'EUR makes no WhatsOnChain rate call');
assertTrue(str_contains(end($http->log)['url'], 'precision=full'), 'CoinGecko is asked for full precision');

// BananaBlocks fails: USD from the CoinGecko fallback
[$api, $http] = apiRig();
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => [500, '']);
$http->route('GET', 'api.whatsonchain.com/v1/bsv/main/exchangerate', fn () => [500, '']);
$http->route('GET', 'coingecko.com', fn () => [200, '{"bitcoin-cash-sv":{"usd":13.5}}']);
assertEquals(['rate' => 13.5, 'source' => 'coingecko'], $api->rateQuote('USD'), 'BananaBlocks fails: USD from CoinGecko');
assertEquals(0, $http->count('api.whatsonchain.com'), 'A WhatsOnChain that is not chosen is not asked');

// CHF: CoinGecko only
[$api, $http, $cache, $t] = apiRig();
$logger = new FakeLogger();
$di = getPrivate($api, 'di');
$di['logger'] = $logger;
$http->route('GET', 'coingecko.com', fn () => [200, '{"bitcoin-cash-sv":{"chf":12.1}}']);
assertEquals(['rate' => 12.1, 'source' => 'coingecko'], $api->rateQuote('CHF'), 'CHF from CoinGecko');
assertEquals(0, $http->count('bananablocks') + $http->count('whatsonchain'), 'CHF makes no BananaBlocks and no WhatsOnChain call');
[$api, $http, $cache, $t] = apiRig();
$logger = new FakeLogger();
$di = getPrivate($api, 'di');
$di['logger'] = $logger;
$http->route('GET', 'coingecko.com', fn () => [200, '{}']);
assertEquals(null, $api->rateQuote('CHF'), 'CoinGecko without a CHF price: no rate');
assertEquals(0, $http->count('bananablocks') + $http->count('whatsonchain'), 'A failing CHF still makes no BananaBlocks or WhatsOnChain call');
$calls = count($http->log);
$api->rateQuote('CHF');
assertEquals($calls, count($http->log), 'A failed rate is not asked again for 15 seconds');
assertEquals(1, count($logger->lines), 'No rate: one log line');
assertTrue(str_contains($logger->lines[0], 'no exchange rate source has a BSV price in CHF right now'), 'The log line names the currency');
$t->now += 16;
$cache->deleteItem('bsv_gateway.rate.cg.cool');
$api->rateQuote('CHF');
assertEquals(1, count($logger->lines), 'The log line is written once an hour');
$t->now += 3600;
$api->rateQuote('CHF');
assertEquals(2, count($logger->lines), 'The log line comes again after an hour');

// BananaBlocks 429: pause set, next source answers, the call counts in the budget
[$api, $http, $cache, $t] = apiRig('', '', 'main', 'whatsonchain');
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => [429, '', ['Retry-After' => 90]]);
$http->route('GET', 'api.whatsonchain.com/v1/bsv/main/exchangerate', fn () => [200, '{"rate":12.75}']);
assertEquals('whatsonchain', $api->rateQuote('USD')['source'] ?? null, 'BananaBlocks 429: the next source answers');
assertTrue($cache->getItem('bsv_gateway.bananablocks.cool')->isHit(), 'BananaBlocks 429 sets the pause');
$t->now += 20;
$cache->deleteItem('bsv_gateway.rate.USD');
$api->rateQuote('USD');
assertEquals(1, $http->count('bananablocks'), 'During the pause BananaBlocks is not asked again');
[$api, $http, $cache, $t] = apiRig();
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => bbAnswer($t, 14.0));
$api->rate('USD');
$minute = (int) $cache->getItem('bsv_gateway.budget.bananablocks.m.' . intdiv($t->now, 60))->get();
assertEquals(1, $minute, 'The rate call counts in the BananaBlocks minute budget');

// Test network: the rate still goes to the mainnet host
[$api, $http, , $t] = apiRig('', '', 'test');
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => bbAnswer($t, 14.0));
assertEquals('bananablocks', $api->rateQuote('USD')['source'] ?? null, 'Test network: rate from BananaBlocks');
assertEquals('https://bananablocks.com/api/v1/exchangerate?currency=usd', $http->log[0]['url'], 'Test network: the rate comes from the mainnet host');

// Cache shape
[$api, $http, $cache, $t] = apiRig();
$item = $cache->getItem('bsv_gateway.rate.USD');
$item->set(14.0)->expiresAfter(120);
$cache->save($item);
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => bbAnswer($t, 15.0));
assertEquals(['rate' => 15.0, 'source' => 'bananablocks'], $api->rateQuote('USD'), 'A cached plain number from the old version counts as a miss');

// CoinGecko pause
[$api, $http, $cache, $t] = apiRig();
$http->route('GET', 'coingecko.com', fn () => [429, '', ['Retry-After' => 60]]);
$api->rate('CHF');
$t->now += 16;
$api->rate('CHF');
assertEquals(1, $http->count('coingecko'), 'After a 429, CoinGecko is asked once in 2 minutes');

foreach ([0, -1, 'abc', '14', 1e12, NAN, null, [1]] as $bad) {
    [$api, $http] = apiRig();
    $http->route('GET', 'coingecko.com', fn () => [200, json_encode(['bitcoin-cash-sv' => ['chf' => is_float($bad) && is_nan($bad) ? 'NaN' : $bad]])]);
    assertEquals(null, $api->rate('CHF'), 'Bad CoinGecko rate value is rejected: ' . json_encode(is_float($bad) && is_nan($bad) ? 'NaN' : $bad));
}
assertEquals(null, apiRig()[0]->rate('US$'), 'A currency code with odd characters is refused');
