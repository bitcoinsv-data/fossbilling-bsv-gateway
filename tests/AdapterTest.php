<?php

declare(strict_types=1);

/**
 * Adapter entry points: config form, constructor checks, checkout page, status polls, cron callback.
 */

$A = 'Payment_Adapter_Bitcoinsv';

// getConfig
$cfg = $A::getConfig();
assertTrue($cfg['supports_one_time_payments'] && !$cfg['supports_subscriptions'] && $cfg['can_load_in_iframe'], 'Config flags');
assertEquals(['xpub', 'start_index', 'min_confirmations', 'underpayment_tolerance_pct', 'chain_provider', 'chain_fallback', 'rate_source', 'rate_fallback', 'woc_api_key', 'bananablocks_api_key', 'bitails_api_key'], array_keys($cfg['form']), 'Config form fields (no quote secret)');
assertEquals('Bitcoinsv/bitcoinsv.png', $cfg['logo']['logo'], 'Logo path matches the folder and file');
assertTrue($cfg['form']['xpub'][1]['secret'] === true && $cfg['form']['woc_api_key'][1]['secret'] === true && $cfg['form']['bananablocks_api_key'][1]['secret'] === true && $cfg['form']['bitails_api_key'][1]['secret'] === true, 'xpub and API keys are secret fields');
assertTrue(!isset($cfg['form']['start_index'][1]['secret']) && !isset($cfg['form']['underpayment_tolerance_pct'][1]['secret']), 'Other fields are not secret');
assertTrue(str_contains($cfg['form']['xpub'][1]['description'], '**Use an xpub from a wallet used only for this store.**'), 'xpub field tells to use a store-only wallet');
assertEquals('password', $cfg['form']['xpub'][0], 'xpub field is a password field');

// Constructor checks
$ok = ['xpub' => Rig::XPUB];
assertThrows(fn () => new $A([]), 'not fully configured', 'Missing xpub', 4001);
assertThrows(fn () => new $A(['xpub' => 'xprv9uHRZZhk6KAJC1avXpDAp4MDc3sQKNxDiPvvkX8Br5ngLNv1TxvUxt4cV1rGL5hj6KCesnDYUhd7oWgT11eZG7XnxHrnYeSvkzY7d2bhkJ7']), 'Never paste an extended private key', 'xprv refused');
assertThrows(fn () => new $A($ok + ['test_mode' => 1]), 'Invalid extended public key version', 'xpub with Test Mode refused');
assertThrows(fn () => new $A(['xpub' => 'tpubD8eQVK4Kdxg3gHrF62jGP7dKVCoYiEB8dFSpuTawkL5YxTus5j5pf83vaKnii4bc6v2NVEy81P2gYrJczYne3QNNwMTS53p5uzDyHvnw2jm']), 'Invalid extended public key version', 'tpub without Test Mode refused');
new $A(['xpub' => 'tpubD8eQVK4Kdxg3gHrF62jGP7dKVCoYiEB8dFSpuTawkL5YxTus5j5pf83vaKnii4bc6v2NVEy81P2gYrJczYne3QNNwMTS53p5uzDyHvnw2jm', 'test_mode' => 1]);
assertTrue(true, 'tpub with Test Mode accepted');
foreach (['-1', '2147483648', 'abc', '1.5', '12345678901'] as $bad) {
    assertThrows(fn () => new $A($ok + ['start_index' => $bad]), 'start index must be a whole number', "Start index {$bad} refused", 4002);
}
new $A($ok + ['start_index' => '2147483647']);
new $A($ok + ['start_index' => '']);
assertTrue(true, 'Start index limits and blank accepted');
foreach (['6', 'abc', '-0.5', '5.1'] as $bad) {
    assertThrows(fn () => new $A($ok + ['underpayment_tolerance_pct' => $bad]), 'payment tolerance must be a number from 0 to 5', "Tolerance {$bad} refused", 4003);
}
foreach (['0', '5', '1.5', ''] as $good) {
    new $A($ok + ['underpayment_tolerance_pct' => $good]);
}
assertTrue(true, 'Tolerance 0, 5, 1.5 and blank accepted');
assertThrows(fn () => new $A($ok + ['min_confirmations' => '2']), 'Required confirmations must be 0 or 1', 'Confirmations 2 refused', 4004);
new $A($ok + ['min_confirmations' => 0]);
new $A($ok + ['min_confirmations' => '1']);
assertTrue(true, 'Confirmations 0 and 1 accepted');
$legacy = new $A($ok + ['quote_secret' => 'old-value']);
assertTrue($legacy instanceof $A, 'An old quote_secret setting is ignored');

// getHtml: paid, canceled, subscription, zero total
$rig = new Rig();
$rig->invoice(1, 10.0, ['status' => 'paid']);
$rig->invoice(2, 10.0, ['status' => 'canceled']);
$rig->invoice(3, 0.0);
$html = $rig->html(1);
assertTrue(str_contains($html, 'This invoice is already paid.') && $rig->http->log === [], 'Paid invoice: message, no API call');
assertTrue(str_contains($rig->html(2), 'This invoice can no longer be paid.') && $rig->http->log === [] && $rig->store->invoices === [], 'Canceled invoice: message, no API call, no address');
assertThrows(fn () => $rig->adapter->getHtml(null, 1, true), 'do not support subscriptions', 'Subscriptions refused', 7304);
assertThrows(fn () => $rig->html(3), 'greater than zero', 'Zero total refused', 7305);

// getHtml: unpaid, first address
$rig = new Rig(['start_index' => '5']);
$rig->invoice(10);
$rig->invoice(11);
$html = $rig->html(10);
$row = $rig->row(10);
$expected5 = Payment_Adapter_Bitcoinsv::deriveAddressFromXpub(Rig::XPUB, 0, 5, false);
assertEquals(5, (int) $row['addr_index'], 'First invoice gets the start index');
assertEquals($expected5, $row['address'], 'First invoice address is m/0/5');
$view = $rig->pageData($html);
assertEquals('waiting', $view['state'], 'Page state is waiting');
assertEquals($expected5, $view['address'], 'Page shows the address');
assertEquals('0.71428571', $view['quote_bsv'], 'Quote is 10.00 USD at 14.00');
assertEquals('bitcoin:' . $expected5 . '?sv&amount=0.71428571', $view['uri'], 'Wallet link');
assertTrue(str_contains($html, '<svg') && str_contains($html, $expected5), 'Page has an inline QR image and the address');
assertTrue(!str_contains($html, 'api.qrserver') && !str_contains($html, 'chart.googleapis'), 'No outside QR service');
assertEquals('open', $row['state'], 'Row is open after the baseline');
assertEquals(977800, (int) $row['issued_height'], 'Baseline height stored');
$html2 = $rig->html(10);
assertEquals(5, (int) $rig->row(10)['addr_index'], 'The same invoice keeps its address');
$rig->html(11);
assertEquals(6, (int) $rig->row(11)['addr_index'], 'Next invoice gets the next index');
assertEquals(1, $rig->http->count('bananablocks.com/api/v1/exchangerate'), 'One rate call serves both invoices (cache)');

// A lower start index later is ignored; a new xpub starts again at its own offset
$rig2 = new Rig(['start_index' => '3']);
$rig2->store = $rig->store;
setPrivate($rig2->adapter, 'store', $rig->store);
$rig2->db = $rig->db;
$rig2->di['db'] = $rig->db;
$rig->invoice(12);
$rig2->invoice(12);
$rig2->adapter->setDi($rig2->di);
$rig2->html(12);
assertEquals(7, (int) $rig->store->findInvoiceRow(3, 12)['addr_index'], 'Lowering the start index does not reuse an index');

// Page: allocation lock busy, baseline failure
$rig = new Rig();
$rig->invoice(20);
$rig->store->busy['fb:bsv:alloc:' . substr(hash('sha256', Rig::XPUB), 0, 16)] = true;
$html = $rig->html(20);
$view = $rig->pageData($html);
assertTrue($view['state'] === 'not_ready' && $view['address'] === null && $rig->store->invoices === [], 'Allocation lock busy: not ready, nothing inserted');
assertTrue(!str_contains($html, Rig::ADDR0), 'No address in the page when the lock is busy');

$rig = new Rig();
$rig->invoice(21);
$rig->chain->failNext('history', '503');
$html = $rig->html(21);
$view = $rig->pageData($html);
assertTrue($view['state'] === 'not_ready' && $view['msg'] === 'not_ready_chain' && !str_contains($html, Rig::ADDR0), 'WhatsOnChain down at the baseline: not ready, no address in the page');
assertEquals('new', $rig->row(21)['state'], 'Row waits in state new');
assertEquals(1, (int) $rig->row(21)['check_errors'], 'Error counted');
$rig->advance(31);
$html = $rig->html(21);
assertTrue(str_contains($html, Rig::ADDR0) && $rig->pageData($html)['state'] === 'waiting', 'After the backoff the address is shown');
assertTrue(!str_contains(json_encode($rig->pageData($html)), 'not found'), 'No not-found text');

$rig = new Rig();
$rig->invoice(22);
$rig->setRate(14.0);
$rig->rates = [];
$html = $rig->html(22);
$view = $rig->pageData($html);
assertTrue($view['state'] === 'not_ready' && $view['msg'] === 'not_ready_rate' && $view['address'] === null && !str_contains($html, Rig::ADDR0), 'No exchange rate: not ready, no address shown');
assertEquals(null, $rig->row(22)['quote_sats'], 'No quote without a rate');

// Page markup
$rig = new Rig();
$rig->invoice(30);
$html = $rig->html(30);
foreach (['id="bsv-pay"', 'id="bsv-pay-data"', 'credentials: \'omit\'', 'class="card"', 'alert alert-warning', 'Send only Bitcoin SV (BSV) to this address. Do not send BTC or BCH.', 'role="status"'] as $needle) {
    assertTrue(str_contains($html, $needle), "Page contains: {$needle}");
}
assertTrue(!str_contains($html, 'api.whatsonchain.com') && !str_contains($html, 'api.coingecko.com'), 'The browser never calls a data API');
$data = $rig->pageData($html);
assertEquals('/api/guest/bitcoinsv/payment_status', $data['poll'], 'The page polls the guest API of the companion module');
assertTrue($data['poll_body']['gateway_id'] === 3 && $data['poll_body']['invoice_id'] === 30 && strlen($data['poll_body']['token']) === 32, 'The poll body carries gateway, invoice and token');
assertTrue(!str_contains($data['poll'], 'ipn.php') && str_contains($html, "method: 'POST'") && str_contains($html, 'visibilitychange'), 'No poll to ipn.php, POST body, no poll in a hidden tab');
assertEquals('http://billing.test/thanks', $data['next'], 'Next page is the thank-you URL');
assertTrue(!isset($data['labels']['rate']) && isset($data['labels']['waiting'], $data['labels']['partial']), 'Labels are sent for the script');

// Status polls
$rig = new Rig();
$rig->invoice(40);
$rig->html(40);
$r = $rig->poll(40);
assertTrue(is_array($r) && $r['state'] === 'waiting' && $r['v'] === 1, 'A valid poll answers with the 7301 state');
assertTrue(!array_key_exists('_history_ok', $r), 'Internal keys are not sent to the browser');
assertEquals([], array_keys($rig->db->models['Transaction'] ?? []), 'The callback row is deleted after a poll');

foreach ([
    'bad token' => fn () => $rig->adapter->pageStatus(40, str_repeat('0', 32), ''),
    'no row' => fn () => $rig->adapter->pageStatus(999, str_repeat('0', 32), ''),
] as $label => $fn) {
    $calls = count($rig->http->log);
    $r = $fn();
    assertTrue($r === ['stale' => true] && count($rig->http->log) === $calls, "Poll with {$label}: stale, no API call");
}
$rig->invoice(41);
$rig->html(41);
$tokenOf41 = callPrivate($rig->adapter, 'statusToken', 41, $rig->row(41)['address']);
assertEquals(['stale' => true], $rig->adapter->pageStatus(40, $tokenOf41, ''), 'The token of another invoice is refused');
assertEquals([], array_keys($rig->db->models['Transaction'] ?? []), 'Polls create no transaction row, also after errors');

// Poll is throttled; check action is throttled; txid, sats and status parameters are ignored
$rig = new Rig();
$rig->invoice(50);
$rig->html(50);
$rig->advance(21);
$before = $rig->http->count('/addresses/history/all');
$rig->poll(50);
$rig->poll(50);
$rig->poll(50);
assertEquals($before + 1, $rig->http->count('/addresses/history/all'), 'Repeated polls make one history call per 20 seconds');
$rig->advance(1);
$rig->poll(50, ['bsv_action' => 'check']);
assertEquals($before + 1, $rig->http->count('/addresses/history/all'), 'Check again within 5 seconds of a check is ignored');
$rig->advance(6);
$rig->poll(50, ['bsv_action' => 'check']);
assertEquals($before + 2, $rig->http->count('/addresses/history/all'), 'Check again after 5 seconds makes a call');

$rig = new Rig();
$rig->invoice(51);
$rig->html(51);
$rig->invoice(52, 10.0, ['status' => 'paid']);
$txid = $rig->pay($rig->row(51)['address'], 71_428_571, true);
$r = $rig->poll(51, ['txid' => $txid, 'txn_id' => $txid, 'sats' => 1, 'ts' => 1, 'sig' => 'x', 'status' => 'paid']);
assertEquals('waiting', $r['state'], 'Browser txid, sats and status parameters change nothing');
assertEquals(0, $rig->store->countTransactionCredits(1), 'No credit from browser parameters');
$e = $rig->run(['gateway_id' => 3, 'invoice_id' => 52, 'txn_id' => $txid]);
assertTrue($e === null, 'A plain callback for a paid invoice does nothing');
assertEquals([], array_keys($rig->db->models['Transaction'] ?? []), 'No row is left after a plain callback');
assertEquals([], $rig->store->credits, 'No credit from plain callbacks');

// Cron callback: JSON {"action":"recheck"} runs one batch per 60 seconds
$rig = new Rig();
$rig->invoice(60);
$rig->html(60);
$rig->advance(30);
$calls = $rig->http->count('/addresses/history/all');
$rig->recheck();
assertEquals($calls + 1, $rig->http->count('/addresses/history/all'), 'The batch checks the open invoice');
for ($i = 0; $i < 30; $i++) {
    $rig->recheck();
}
assertEquals($calls + 1, $rig->http->count('/addresses/history/all'), '30 more recheck calls in the same minute make no WhatsOnChain call');
$rig->advance(61);
$rig->recheck();
assertEquals($calls + 2, $rig->http->count('/addresses/history/all'), 'After 60 seconds the next batch runs');
assertEquals([], array_keys($rig->db->models['Transaction'] ?? []), 'The cron pass creates no transaction row');
assertTrue($rig->cache->getItem('bsv_gateway.cron.3')->isHit(), 'The batch notes that a cron job is running');
$calls = $rig->http->count('/addresses/history/all');
$rig->advance(100);
$e = $rig->run(['gateway_id' => 3, 'invoice_id' => 60], '{"action":"recheck"}');
assertTrue($e === null && $rig->http->count('/addresses/history/all') === $calls, 'A recheck POST to ipn.php no longer starts a pass');
assertEquals([], array_keys($rig->db->models['Transaction'] ?? []), 'The stray callback row is deleted');

// Status view after a payment is seen (cron noted)
$rig = new Rig();
$rig->invoice(70);
$rig->html(70);
$txid = $rig->pay($rig->row(70)['address'], 71_428_571, false);
$rig->advance(21);
$rig->recheck();
$rig->advance(21);
$r = $rig->poll(70);
assertEquals('seen', $r['state'], 'Unconfirmed payment: seen');
assertEquals('seen_open', $r['msg'], 'One recheck call is not enough to say that a cron job runs');
$rig->advance(300);
$rig->recheck();
$rig->advance(21);
$r = $rig->poll(70);
assertEquals('seen_cron', $r['msg'], 'Two recheck calls 5 minutes apart: the page says it can be closed');
$rig->advance(1000);
$r = $rig->poll(70);
assertEquals('seen_open', $r['msg'], 'No recheck call for 15 minutes: the page asks to keep it open');
assertEquals('0.71428571', $r['received_bsv'], 'Received amount shown');
assertTrue($r['address'] !== null && $r['qr'] !== null, 'Seen view still carries address and QR data');

// Poll answers carry the QR bits, matching the server QR
$rig = new Rig();
$rig->invoice(71);
$html = $rig->html(71);
$page = $rig->pageData($html);
$rig->advance(21);
$r = $rig->poll(71);
assertEquals($page['qr'], $r['qr'], 'Page and poll carry the same QR data');
assertEquals(Payment_Adapter_Bitcoinsv_Qr::bits($r['uri']), $r['qr'], 'QR data encodes the wallet link');

// ensureSchema is called on page load and callback
assertTrue($rig->store->schemaCalls >= 2, 'The schema check runs on use');

// Temporary errors are retried and never shown as not found
$rig = new Rig();
$rig->invoice(80);
$rig->html(80);
$rig->advance(21);
$rig->chain->failNext('history', '429', 1, 40);
$r = $rig->poll(80);
assertTrue($r['delayed'] === true && $r['retry_in'] >= 40, '429: delayed, retry after the Retry-After time');
$n = $rig->http->count('/addresses/history/all');
$rig->advance(25);
$rig->poll(80);
assertEquals($n, $rig->http->count('/addresses/history/all'), 'No call during the cool-down');
assertTrue((int) $rig->row(80)['check_errors'] === 1, 'One error counted');
$rig->advance(40);
$r = $rig->poll(80);
assertTrue($r['delayed'] === false && (int) $rig->row(80)['check_errors'] === 0, 'After recovery the state is normal and errors reset');
$rig->chain->failNext('history', '503', 2);
$rig->advance(21);
$rig->poll(80);
assertEquals(30, (int) $rig->row(80)['next_check_at'] - $rig->now, 'First 5xx: backoff 30 seconds');
$rig->advance(31);
$rig->poll(80);
assertEquals(60, (int) $rig->row(80)['next_check_at'] - $rig->now, 'Second 5xx: backoff 60 seconds');
$rig->chain->failNext('history', 'timeout');
$rig->advance(61);
$r = $rig->poll(80);
assertTrue($r['delayed'] === true, 'Timeout: delayed');
$rig->chain->failNext('history_mode', 'null_result');
$rig->advance(121);
$r = $rig->poll(80);
assertTrue($r['delayed'] === true && $r['state'] === 'waiting', 'result null for the address: delayed, not treated as empty');
assertEquals(4, (int) $rig->row(80)['check_errors'], 'Four errors in a row counted');
$rig->advance(241);
$rig->poll(80);
assertEquals(0, (int) $rig->row(80)['check_errors'], 'Recovery resets the error count');

// ---- Exchange rate source: quote_source and the CoinGecko attribution -------------------------------------------------
$attrOf = static function (string $html): string {
    return preg_match('#<div id="bsv-pay-attr"[^>]*>.*?</div>#s', $html, $m) === 1 ? $m[0] : '';
};

$rig = new Rig();
$rig->invoice(70);
$html = $rig->html(70);
assertEquals('bananablocks', $rig->row(70)['quote_source'], 'A new quote stores BananaBlocks as its source');
$attr = $attrOf($html);
assertTrue($attr !== '' && str_contains($attr, ' hidden') && str_contains($attr, 'display:none'), 'BananaBlocks source: the attribution element is present but hidden');
assertEquals(1, substr_count($attr, 'style='), 'The hidden attribution element has one style attribute');
assertEquals(null, $rig->pageData($html)['powered_by'], 'BananaBlocks source: powered_by is null');
assertEquals(1, substr_count($html, 'id="bsv-pay-attr"'), 'One attribution element only');

$rig = new Rig();
$rig->bbRate = false;
$rig->invoice(71);
$html = $rig->html(71);
assertEquals('coingecko', $rig->row(71)['quote_source'], 'A new quote from CoinGecko stores coingecko as its source');
$attr = $attrOf($html);
assertTrue($attr !== '' && !str_contains($attr, 'hidden') && !str_contains($attr, 'display:none'), 'CoinGecko source: the attribution is visible');
assertTrue(str_contains($attr, 'Powered by <a href="https://www.coingecko.com"') && str_contains($attr, '>CoinGecko</a>'), 'The attribution reads Powered by CoinGecko and links to coingecko.com');
assertTrue(str_contains($attr, 'rel="noopener noreferrer"') && str_contains($attr, 'target="_blank"'), 'The attribution link opens safely in a new tab');
assertTrue(str_contains($attr, 'font-size:14px') && !str_contains($attr, 'small') && !str_contains($attr, 'text-muted'), 'The attribution is 14 px and not muted or small');
assertEquals(1, substr_count($html, 'id="bsv-pay-attr"'), 'One attribution element only, also with CoinGecko');
assertEquals('coingecko', $rig->pageData($html)['powered_by'], 'CoinGecko source: powered_by is coingecko');
assertTrue(str_contains($html, "show(\$('bsv-pay-attr'), v.powered_by === 'coingecko');"), 'The page script shows or hides the attribution on every update');
assertEquals('coingecko', $rig->poll(71)['powered_by'], 'The status answer carries powered_by');
assertTrue(!str_contains($html, 'api.coingecko.com'), 'The page never calls the CoinGecko API');
// The attribution sits directly after the rate line, inside the payment details
assertTrue(preg_match('#id="bsv-pay-rate">[^<]*</div><div id="bsv-pay-attr"#', $html) === 1, 'The attribution follows the rate line');

// No price source: the page waits, also for a currency only CoinGecko could serve
$rig = new Rig();
$rig->invoice(72, 10.0, ['currency' => 'CHF']);
$rig->rates = [];
$html = $rig->html(72);
$view = $rig->pageData($html);
assertTrue($view['state'] === 'not_ready' && $view['msg'] === 'not_ready_rate' && $view['address'] === null && !str_contains($html, Rig::ADDR0), 'CHF without a price: preparing, no address');
assertEquals(null, $view['powered_by'], 'No price: no attribution');
assertEquals(0, $rig->http->count('bananablocks.com/api/v1/exchangerate'), 'CHF never asks BananaBlocks');
assertTrue(count(array_filter($rig->logger->lines, static fn (string $l): bool => str_contains($l, 'no exchange rate source has a BSV price in CHF'))) === 1, 'The missing price is logged once');
$rig->rates = ['CHF' => 12.0];
$rig->setRate(12.0, 'CHF');
$rig->advance(61);
$html = $rig->html(72);
assertEquals('coingecko', $rig->row(72)['quote_source'], 'A currency BananaBlocks does not list is priced by CoinGecko');
assertTrue(str_contains($html, Rig::ADDR0) && !str_contains($attrOf($html), 'hidden'), 'CHF with a CoinGecko price: address and attribution shown');

// The schema key moved to v3 so that a shop that updates adds quote_source
assertTrue(str_contains((string) file_get_contents(__DIR__ . '/../Bitcoinsv.php'), 'bsv_gateway.schema.v4') && !str_contains((string) file_get_contents(__DIR__ . '/../Bitcoinsv.php'), 'bsv_gateway.schema.v3'), 'The schema cache key is v4');
assertTrue(str_contains((string) file_get_contents(__DIR__ . '/../Bitcoinsv.php'), 'ADD COLUMN `quote_source` VARCHAR(20) NULL AFTER `quote_rate`'), 'The migration adds quote_source');
