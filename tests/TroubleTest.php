<?php

declare(strict_types=1);

/**
 * Failure cases: chain gaps, late money, deleted records, API key and budget rules. Each block names what must hold.
 * Runs after SettlementTest because it uses that file's helpers.
 */

class FakeDbal
{
    public array $calls = [];
    public int $getLock = 1;

    public function fetchOne(string $sql, array $params = []): mixed
    {
        $this->calls[] = $sql;

        return str_contains($sql, 'GET_LOCK') ? $this->getLock : 1;
    }
}

function confirmTx(Rig $rig, string $txid): void
{
    $rig->chain->tip++;
    $rig->chain->confirm($txid, $rig->chain->tip, $rig->now);
    $rig->cache->deleteItem('bsv_gateway.tip.main');
}

// ---- The deadline cannot be kept alive with tiny payments --------------------------------------------------
$outputs = [];
for ($i = 0; $i < 199; $i++) {
    $seen = 1000 + 840 * ($i + 1);
    $outputs[] = rout(1, $seen, $seen - 20, 100, $seen + 100);
}
$last = 1000 + 46 * 3600;
$outputs[] = rout(990_000, $last, $last - 20, 100, $last + 100);
$r = rev($outputs, ['rate' => 1000.0 * 12.0 / 14.0]);
assertTrue(!$r['paid'] && $r['state'] === 'partial', 'Tiny payments do not keep the old price alive: a payment 46 hours later is partial');
assertTrue($r['deadline'] <= 1000 + 1800, 'The deadline never passes 30 minutes after the amount was set');

$r = rev([rout(1_000_000, 2100, 2000, 100, 2200)], ['rate' => null]);
assertTrue(!$r['paid'] && $r['needs_rate'], 'No rate: a payment after the first 15 minutes needs a rate');
$r = rev([rout(500_000, 1500, 1400, 100, 1600), rout(500_000, 2300, 2200, 100, 2400)], ['rate' => null]);
assertTrue(!$r['paid'] && $r['needs_rate'], 'No rate: a second part after the first window needs a rate, even with a moved deadline');
$r = rev([rout(500_000, 1500, 1400, 100, 1600), rout(500_000, 1800, 1700, 100, 1900)], ['rate' => null]);
assertTrue($r['paid'], 'No rate: parts inside the first 15 minutes are accepted');

// ---- Long grace only when the server was looking before the deadline ------------------------------------------
$r = rev([rout(1_000_000, 5000, 1100, 100, 5000)]);
assertEquals(['late'], array_values($r['classes']), 'No check near the deadline: only 30 minutes of block grace');
$r = rev([rout(1_000_000, 5000, 1500, 100, 5000)]);
assertEquals(['on_time'], array_values($r['classes']), 'A check shortly before the deadline: block grace of 2 hours');

// ---- Payments in the last minutes of the window -----------------------------------------------------------------
$r = rev([rout(1_000_000, 2150, null, null, null)], ['minConf' => 1]);
assertEquals(['on_time'], array_values($r['classes']), 'First seen 250 seconds after the deadline still counts as on time');
$r = rev([rout(1_000_000, 4000, 1500, null, null)], ['rate' => 950.0]);
assertTrue($r['state'] === 'seen' && !$r['paid'], 'An undecided payment is shown as seen, not as a missing amount');

// ---- Adapter cases -------------------------------------------------------------------------------------------------
// A 404 from the history call is a gap, not an empty address
$rig = new Rig();
$a = openInvoice($rig, 201);
$rig->pay($a, Q_SATS, false);
$r = pollLater($rig, 201);
assertEquals('seen', $r['state'], 'Payment seen');
$okAt = $rig->row(201)['last_check_ok_at'];
$rig->chain->failNext('history', '404');
$r = pollLater($rig, 201);
assertTrue($r['state'] === 'seen' && $r['delayed'] === true, 'A 404 from the history call keeps the payment and marks the page delayed');
assertEquals(1, (int) array_values($rig->store->outputs)[0]['present'], 'The output stays present');
assertEquals($okAt, $rig->row(201)['last_check_ok_at'], 'A 404 is not a good check');

$rig = new Rig();
$a = openInvoice($rig, 202);
$rig->advance(880);
$rig->poll(202);
$rig->advance(10);
$tx = $rig->pay($a, Q_SATS, true);
$rig->setRate(13.7);
$rig->chain->failNext('history', '404', 3);
for ($i = 0; $i < 3; $i++) {
    pollLater($rig, 202, 130);
}
$r = pollLater($rig, 202, 130);
assertTrue($r['state'] === 'paid' && creditsOf($rig) === 1, 'A payment sent in time is accepted at the quote when the history call answered 404 for a while');

// A new price needs the old one to be settled first
$rig = new Rig();
$a = openInvoice($rig, 203);
$r = pollLater($rig, 203, 1000);
assertTrue($r['state'] === 'expired' && $r['can_requote'] === false, 'Just after the window: no new price yet');
$quote = (int) $rig->row(203)['quote_sats'];
$rig->setRate(15.0);
$rig->advance(6);
$r = $rig->poll(203, ['bsv_action' => 'requote']);
assertEquals($quote, (int) $rig->row(203)['quote_sats'], 'A new price is refused inside the 5 minute margin');
$r = pollLater($rig, 203, 250);
assertTrue($r['can_requote'] === true, 'After the margin and a good check: a new price is offered');

// Requote and tokenless calls make no chain calls when they cannot do anything
$rig = new Rig();
$a = openInvoice($rig, 204);
$rig->advance(100);
$rig->poll(204);
$calls = $rig->http->count('/addresses/history/all');
for ($i = 0; $i < 30; $i++) {
    $rig->poll(204, ['bsv_action' => 'requote']);
}
assertEquals($calls, $rig->http->count('/addresses/history/all'), 'Requote requests for an open price make no WhatsOnChain call');
for ($i = 0; $i < 30; $i++) {
    $rig->run(['gateway_id' => 3, 'invoice_id' => 204]);
}
assertEquals($calls, $rig->http->count('/addresses/history/all'), 'Calls without a page token make no WhatsOnChain call');
$rig->advance(1300);
$rig->poll(204);
$calls = $rig->http->count('/addresses/history/all');
for ($i = 0; $i < 30; $i++) {
    $rig->poll(204, ['bsv_action' => 'requote']);
}
assertTrue($rig->http->count('/addresses/history/all') - $calls <= 1, 'Many requote requests after the expiry make at most one more call');

// Money that arrives long after the price expired is not settled
$rig = new Rig();
$a = openInvoice($rig, 205);
$rig->advance(3 * 86400);
$rig->pay($a, Q_SATS, true);
$r = $rig->poll(205);
$row = $rig->row(205);
assertTrue($row['state'] === 'review' && creditsOf($rig) === 0, 'A transfer 3 days after the price expired goes to review and is not credited');
$rec = recordOf($rig, 205);
assertTrue($rec !== null && $rec->status === 'error' && str_contains((string) $rec->error, 'long after'), 'The record says to check it by hand');

// A warning when addresses are given out far past the last paid one
$rig = new Rig();
$a = openInvoice($rig, 300);
$rig->pay($a, Q_SATS, true);
pollLater($rig, 300);
for ($i = 1; $i <= 21; $i++) {
    $rig->invoice(300 + $i);
    $rig->html(300 + $i);
}
$warned = array_filter($rig->logger->lines, static fn (string $l): bool => str_contains($l, 'more than 20 past'));
assertEquals(1, count($warned), 'A warning when an address is more than 20 past the last paid one');

// Money after settlement or closing is recorded and flagged
$rig = new Rig();
$a = openInvoice($rig, 206);
$rig->pay($a, Q_SATS, true);
pollLater($rig, 206);
assertEquals('paid', $rig->row(206)['state'], 'Invoice settled');
$rig->pay($a, Q_SATS, true);
$rig->advance(1900);
$rig->recheck();
assertEquals(2, count($rig->store->outputs), 'A second payment after settlement is recorded');
$rec = recordOf($rig, 206);
assertTrue($rec->status === 'error' && str_contains((string) $rec->error, 'Extra'), 'The record row is flagged for the admin');
assertEquals(1, creditsOf($rig), 'No second credit');
assertEquals('paid', $rig->row(206)['state'], 'The row stays paid');
assertTrue(count(array_filter($rig->logger->lines, static fn (string $l): bool => str_contains($l, 'Extra Bitcoin SV'))) === 1, 'A warning is logged once');

$rig = new Rig();
$a = openInvoice($rig, 207);
$rig->db->models['Invoice'][207]->status = 'cancelled';
$r = pollLater($rig, 207);
assertEquals('closed', $rig->row(207)['state'], 'A canceled invoice closes the row');
$rig->pay($a, Q_SATS, true);
$rig->advance(1900);
$rig->recheck();
assertEquals('review', $rig->row(207)['state'], 'Money after the row was closed sends it to review');
assertEquals(1, count($rig->store->outputs), 'The payment is recorded');
assertTrue(recordOf($rig, 207)->status === 'error', 'The admin sees an error row');

$rig = new Rig();
$a = openInvoice($rig, 208);
$rig->db->models['Invoice'][208]->status = 'cancelled';
pollLater($rig, 208);
assertEquals('closed', $rig->row(208)['state'], 'Closed first');
$rig->db->models['Invoice'][208]->status = 'unpaid';
$rig->poll(208);
assertEquals('open', $rig->row(208)['state'], 'A closed row without payments opens again when the invoice is unpaid again');

// A payment dropped from one answer does not bring the prompt back
$rig = new Rig();
$a = openInvoice($rig, 209);
$tx = $rig->pay($a, Q_SATS, false);
pollLater($rig, 209);
$rig->chain->drop($tx);
$r = pollLater($rig, 209);
assertTrue($r['state'] === 'seen' && $r['address'] !== null, 'One answer without the payment: still seen');
$rig->chain->txs[$tx]['dropped'] = false;
$r = pollLater($rig, 209);
assertEquals(null, array_values($rig->store->outputs)[0]['missing_since'], 'The payment came back: the missing mark is cleared');

// Test Mode and live rows do not mix
$rig = new Rig();
$rig->invoice(210);
$rig->html(210);
$tpub = 'tpubD8eQVK4Kdxg3gHrF62jGP7dKVCoYiEB8dFSpuTawkL5YxTus5j5pf83vaKnii4bc6v2NVEy81P2gYrJczYne3QNNwMTS53p5uzDyHvnw2jm';
$testAdapter = new Payment_Adapter_Bitcoinsv(['xpub' => $tpub, 'test_mode' => 1, 'gateway_id' => 3, 'woc_api_key' => '', 'notify_url' => 'http://billing.test/ipn.php?gateway_id=3']);
$testAdapter->setDi($rig->di);
setPrivate($testAdapter, 'store', $rig->store);
setPrivate($testAdapter, 'clock', fn (): int => $rig->now);
setPrivate($testAdapter, 'sleeper', function () use ($rig): void {
    $rig->advance(1);
});
$testAdapter->getHtml(null, 210, false);
$rows = array_values(array_filter($rig->store->invoices, static fn (array $r): bool => (int) $r['invoice_id'] === 210));
assertEquals(['main', 'test'], array_column($rows, 'network'), 'One row for each network');
assertTrue($rows[0]['address'] !== $rows[1]['address'] && $rows[1]['address'][0] !== '1', 'The test row has a testnet address, the live row keeps its own');
$rig->advance(100);
$rig->http->log = [];
$testAdapter->recheckPending();
$urls = array_map(static fn (array $l): string => $l['url'], array_filter($rig->http->log, static fn (array $l): bool => str_contains($l['url'], 'history/all')));
assertTrue(count(array_filter($urls, static fn (string $u): bool => str_contains($u, '/bsv/main/'))) === 1
    && count(array_filter($urls, static fn (string $u): bool => str_contains($u, '/bsv/test/'))) === 1, 'The batch checks each row on its own network');

// An admin deletes the pending record row
$rig = new Rig();
$a = openInvoice($rig, 211);
$tx = $rig->pay($a, Q_SATS, false);
pollLater($rig, 211);
$old = (int) $rig->row(211)['fb_transaction_id'];
assertTrue($old > 0, 'Record row exists');
unset($rig->db->models['Transaction'][$old]);
confirmTx($rig, $tx);
$r = pollLater($rig, 211);
assertTrue($r['state'] === 'paid' && creditsOf($rig) === 1, 'Settles after the record row was deleted');
$new = (int) $rig->row(211)['fb_transaction_id'];
assertTrue($new !== $old && isset($rig->db->models['Transaction'][$new]) && $rig->db->models['Transaction'][$new]->status === 'processed', 'A new record row is made and processed');

// ---- API: shared budget lock ---------------------------------------------------------------------------------------
[$api, $http, $cache, $t] = apiRig();
$dbal = new FakeDbal();
$di = getPrivate($api, 'di');
$di['dbal'] = $dbal;
$http->route('POST', '/txs', fn () => [200, '[]']);
$api->txDetails([str_repeat('ab', 32)]);
assertTrue(count($dbal->calls) === 2 && str_contains($dbal->calls[0], 'GET_LOCK') && str_contains($dbal->calls[1], 'RELEASE_LOCK'), 'The call budget is counted under a database lock that is released');
$dbal->getLock = 0;
$calls = count($http->log);
$e = expectTemporary(fn () => $api->txDetails([str_repeat('ab', 32)]));
assertTrue($e !== null && $e->getRetryAfter() === 2 && count($http->log) === $calls, 'When the lock is not free the call is not made');
$dbal->getLock = 1;
$t->now += 2;
$http->route('POST', '/txs', function () {
    throw new RuntimeException('timeout');
});
expectTemporary(fn () => $api->txDetails([str_repeat('ab', 32)]));
assertTrue(str_contains($dbal->calls[count($dbal->calls) - 1], 'RELEASE_LOCK'), 'The lock is released after a failed call');

// ---- API: CoinGecko is left alone after 429 or 5xx ------------------------------------------------------------------
[$api, $http, $cache, $t] = apiRig();
$http->route('GET', 'coingecko.com', fn () => [429, '', ['Retry-After' => 60]]);
$http->route('GET', 'bananablocks.com', fn () => [500, '']);
$http->route('GET', 'api.whatsonchain.com/v1/bsv/main/exchangerate', fn () => [500, '']);
for ($i = 0; $i < 8; $i++) {
    $api->rate('USD');
    $t->now += 16;
}
assertEquals(1, $http->count('coingecko'), 'After a 429, CoinGecko is asked once in 2 minutes even when no source answers');
[$api, $http, $cache, $t] = apiRig();
$http->route('GET', 'coingecko.com', fn () => [429, '', ['Retry-After' => 300]]);
$http->route('GET', 'bananablocks.com', fn () => [500, '']);
$http->route('GET', 'api.whatsonchain.com/v1/bsv/main/exchangerate', fn () => [500, '']);
$api->rate('USD');
$t->now += 130;
$cache->deleteItem('bsv_gateway.rate.USD');
$api->rate('USD');
assertEquals(1, $http->count('coingecko'), 'A long Retry-After from CoinGecko is respected');

// ---- API: API key rules ------------------------------------------------------------------------------------------------
[$api, $http, $cache, $t] = apiRig('main_key');
$logger = new FakeLogger();
$di = getPrivate($api, 'di');
$di['logger'] = $logger;
$http->route('GET', '/chain/info', fn (string $u, array $o) => isset($o['headers']['Authorization']) ? [401, 'Invalid APIKey'] : [200, '{"blocks":77}']);
$http->route('POST', '/txs', fn () => [200, '[]']);
assertEquals(77, $api->tipHeight(), 'A refused key: the call is repeated without the key and works');
assertTrue(isset($http->log[0]['options']['headers']['Authorization']) && !isset($http->log[1]['options']['headers']['Authorization']), 'The repeat has no Authorization header');
$api->txDetails([str_repeat('ab', 32)]);
assertTrue(!isset($http->log[2]['options']['headers']['Authorization']), 'A refused key is not sent again');
assertEquals(1, count($logger->lines), 'The refusal is logged once');
$t->now += 3601;
$api->txDetails([str_repeat('ab', 32)]);
assertTrue(isset($http->log[3]['options']['headers']['Authorization']), 'The key is tried again after an hour');

foreach ([['main_key', 'test', false], ['testnet_key', 'test', true], ['testnet_key', 'main', false], ['main_key', 'main', true], ['none', 'main', false], ['NONE', 'test', false]] as [$key, $net, $sent]) {
    [$api, $http] = apiRig($key, '', $net);
    $http->route('POST', '/txs', fn () => [200, '[]']);
    $api->txDetails([str_repeat('ab', 32)]);
    assertEquals($sent, isset($http->log[0]['options']['headers']['Authorization']), "Key '{$key}' on {$net}net is " . ($sent ? 'sent' : 'not sent'));
}
