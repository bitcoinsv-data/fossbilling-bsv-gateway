<?php

declare(strict_types=1);

/**
 * Adapter entry points: config form, constructor checks, checkout page, status polls, cron callback.
 */

$A = 'Payment_Adapter_Bitcoinsv';

// getConfig
$cfg = $A::getConfig();
assertTrue($cfg['supports_one_time_payments'] && !$cfg['supports_subscriptions'] && $cfg['can_load_in_iframe'], 'Config flags');
assertEquals(['xpub', 'tpub', 'policy_speed', 'underpayment_tolerance_pct'], array_keys($cfg['form']), 'Config form fields: keys, speed, tolerance, nothing else');
assertEquals('Bitcoinsv/bitcoinsv.png', $cfg['logo']['logo'], 'Logo path matches the folder and file');
assertTrue($cfg['form']['xpub'][1]['secret'] === true && $cfg['form']['tpub'][1]['secret'] === true, 'xpub and tpub are secret fields');
assertTrue(!isset($cfg['form']['policy_speed'][1]['secret']) && !isset($cfg['form']['underpayment_tolerance_pct'][1]['secret']), 'Other fields are not secret');
assertEquals('password', $cfg['form']['xpub'][0], 'xpub field is a password field');
assertEquals('password', $cfg['form']['tpub'][0], 'tpub field is a password field');
assertEquals('Account extended public key (xpub)', $cfg['form']['xpub'][1]['label'], 'xpub label');
assertEquals('Test account extended public key (tpub)', $cfg['form']['tpub'][1]['label'], 'tpub label');
assertEquals(['enabled' => true, 'test_mode' => false], $cfg['form']['xpub'][1]['required_when'], 'xpub is required when enabled and Test Mode is off');
assertEquals(['enabled' => true, 'test_mode' => true], $cfg['form']['tpub'][1]['required_when'], 'tpub is required when enabled and Test Mode is on');
assertEquals('Note: Never enter a seed phrase or private key, the Bitcoin SV (BSV) gateway never asks you to.', $cfg['form']['xpub'][1]['description'], 'xpub help is one sentence');
assertTrue(!str_contains($cfg['form']['xpub'][1]['description'], 'store') && !str_contains($cfg['form']['xpub'][1]['description'], 'gap limit'), 'xpub help has no store-only or gap limit text');
assertEquals('Policy Speed', $cfg['form']['policy_speed'][1]['label'], 'Speed label');
assertEquals(['SPEED_MEDIUM' => 'Medium Speed', 'SPEED_HIGH' => 'High Speed', 'SPEED_LOW' => 'Low Speed', 'SPEED_LOWMEDIUM' => 'Low Medium Speed'], $cfg['form']['policy_speed'][1]['multiOptions'], 'Speed choices and values, the default first');
assertEquals('Underpayment Tolerance (%)', $cfg['form']['underpayment_tolerance_pct'][1]['label'], 'Tolerance label');
assertEquals('Percentage of invoice total by which an underpayment is still accepted (e.g. 2 = accept if paid ≥98%). Set to 0 to require exact amount.', $cfg['form']['underpayment_tolerance_pct'][1]['description'], 'Tolerance help');
assertTrue(!str_contains(json_encode($cfg['form']), 'rate_source') && !str_contains(json_encode($cfg['form']), 'api_key') && !str_contains(json_encode($cfg['form']), 'start_index') && !str_contains(json_encode($cfg['form']), 'chain_'), 'No rate source, key, start index or data service setting');

// Constructor checks
$ok = ['xpub' => Rig::XPUB];
$tpubKey = 'tpubD8eQVK4Kdxg3gHrF62jGP7dKVCoYiEB8dFSpuTawkL5YxTus5j5pf83vaKnii4bc6v2NVEy81P2gYrJczYne3QNNwMTS53p5uzDyHvnw2jm';
assertThrows(fn () => new $A([]), 'not fully configured', 'Missing xpub', 4001);
assertThrows(fn () => new $A(['xpub' => 'xprv9uHRZZhk6KAJC1avXpDAp4MDc3sQKNxDiPvvkX8Br5ngLNv1TxvUxt4cV1rGL5hj6KCesnDYUhd7oWgT11eZG7XnxHrnYeSvkzY7d2bhkJ7']), 'Never paste an extended private key', 'xprv refused');
assertThrows(fn () => new $A($ok + ['test_mode' => 1]), 'Test account extended public key (tpub)', 'Test Mode without a tpub refused, the xpub is not used', 4001);
assertThrows(fn () => new $A(['xpub' => $tpubKey]), 'Invalid extended public key version', 'tpub in the xpub field refused');
assertThrows(fn () => new $A(['tpub' => Rig::XPUB, 'test_mode' => 1]), 'Invalid extended public key version', 'xpub in the tpub field refused');
$testAdapter = new $A(['tpub' => $tpubKey, 'test_mode' => 1]);
assertTrue($testAdapter instanceof $A, 'tpub with Test Mode accepted');
assertEquals($tpubKey, callPrivate($testAdapter, 'xpub'), 'Test Mode uses the tpub field');
assertEquals(Rig::XPUB, callPrivate(new $A($ok + ['tpub' => $tpubKey]), 'xpub'), 'Live mode uses the xpub field');
$legacy = new $A($ok + ['start_index' => '999', 'chain_provider' => 'bananablocks', 'chain_fallback' => '0', 'woc_api_key' => 'k', 'bananablocks_api_key' => 'k', 'bitails_api_key' => 'k', 'rate_source' => 'whatsonchain', 'rate_fallback' => 'coingecko', 'min_confirmations' => '0']);
assertEquals(1, getPrivate($legacy, 'minConfirmations'), 'Settings saved by 1.0.4 and removed since are ignored');
foreach (['-1', '101', 'abc', '-0.5', '100.1'] as $bad) {
    assertThrows(fn () => new $A($ok + ['underpayment_tolerance_pct' => $bad]), 'The underpayment tolerance must be a number from 0 to 100.', "Tolerance {$bad} refused", 4003);
}
foreach (['0', '5', '100', '1.5', ''] as $good) {
    new $A($ok + ['underpayment_tolerance_pct' => $good]);
}
assertTrue(true, 'Tolerance 0, 5, 100, 1.5 and blank accepted');
assertEquals(0.0, getPrivate(new $A($ok), 'tolerancePct'), 'A blank tolerance means 0');
assertEquals(0.0, getPrivate(new $A($ok + ['underpayment_tolerance_pct' => '  ']), 'tolerancePct'), 'A tolerance of spaces means 0');
assertEquals(2.0, getPrivate(new $A($ok + ['underpayment_tolerance_pct' => '2']), 'tolerancePct'), 'A saved tolerance is kept');
assertThrows(fn () => new $A($ok + ['policy_speed' => 'SPEED_FAST']), 'Required confirmations must be 0, 1, 2 or 6.', 'Unknown speed refused', 4004);
assertThrows(fn () => new $A($ok + ['policy_speed' => '2']), 'Required confirmations must be 0, 1, 2 or 6.', 'A plain number is not a speed', 4004);
foreach (['' => 1, 'SPEED_MEDIUM' => 1, 'SPEED_HIGH' => 0, 'SPEED_LOWMEDIUM' => 2, 'SPEED_LOW' => 6] as $speed => $count) {
    assertEquals($count, getPrivate(new $A($ok + ['policy_speed' => $speed]), 'minConfirmations'), "Speed '{$speed}' needs {$count} confirmations");
}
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
$zero = $rig->html(3);
assertTrue(str_contains($zero, 'This invoice is not awaiting payment.') && $rig->http->log === [] && $rig->store->invoices === [], 'Zero total: a plain message, no API call, no address');
assertTrue(!str_contains($zero, 'bsv-pay-details" ') || str_contains($zero, 'id="bsv-pay-details" hidden'), 'Zero total: no payment details');
assertEquals(0, (int) $rig->pageData($zero)['retry_in'], 'Zero total: no retry');
assertEquals('unavailable', $rig->pageData($zero)['state'], 'Zero total: no address and no QR');

// getHtml: unpaid, first address
$rig = new Rig();
$rig->invoice(10);
$rig->invoice(11);
$html = $rig->html(10);
$row = $rig->row(10);
$expected0 = Payment_Adapter_Bitcoinsv::deriveAddressFromXpub(Rig::XPUB, 0, 0, false);
assertEquals(0, (int) $row['addr_index'], 'First invoice gets the first index');
assertEquals($expected0, $row['address'], 'First invoice address is m/0/0');
$view = $rig->pageData($html);
assertEquals('waiting', $view['state'], 'Page state is waiting');
assertEquals($expected0, $view['address'], 'Page shows the address');
assertEquals('0.71428572', $view['quote_bsv'], 'Quote is 10.00 USD at 14.00');
assertEquals('bitcoin:' . $expected0 . '?sv&amount=0.71428572', $view['uri'], 'Wallet link');
assertTrue(str_contains($html, '<svg') && str_contains($html, $expected0), 'Page has an inline QR image and the address');
assertTrue(!str_contains($html, 'api.qrserver') && !str_contains($html, 'chart.googleapis'), 'No outside QR service');
assertEquals('open', $row['state'], 'Row is open after the baseline');
assertEquals(977800, (int) $row['issued_height'], 'Baseline height stored');
assertEquals(1, $rig->http->count('/addresses/history/all'), 'The history read to choose the address also sets the baseline');
$html2 = $rig->html(10);
assertEquals(0, (int) $rig->row(10)['addr_index'], 'The same invoice keeps its address');
$rig->html(11);
assertEquals(1, (int) $rig->row(11)['addr_index'], 'Next invoice gets the next index');
assertEquals(1, $rig->http->count('coingecko.com'), 'One rate call serves both invoices (cache)');
assertEquals(0, $rig->http->count('bananablocks.com/api/v1/exchangerate'), 'BananaBlocks is asked for a price only when CoinGecko gives none');

// Addresses that already have history are skipped and never shown
$rig = new Rig();
$a1 = Payment_Adapter_Bitcoinsv::deriveAddressFromXpub(Rig::XPUB, 0, 1, false);
$a2 = Payment_Adapter_Bitcoinsv::deriveAddressFromXpub(Rig::XPUB, 0, 2, false);
$rig->chain->addTx([[Rig::ADDR0, 5000]], 977000);
$rig->chain->addTx([[$a1, 5000]], null);
$rig->invoice(13);
$rig->invoice(14);
$html = $rig->html(13);
assertEquals(2, (int) $rig->row(13)['addr_index'], 'A confirmed and an unconfirmed used address are skipped');
assertTrue(str_contains($html, $a2) && !str_contains($html, Rig::ADDR0) && !str_contains($html, $a1), 'Only the unused address is shown');
assertEquals(3, $rig->http->count('/addresses/history/all') + 2, 'One history call chooses the address');
$rig->html(14);
assertEquals(3, (int) $rig->row(14)['addr_index'], 'The next invoice continues after the issued index');
$rig->chain->addTx([[Payment_Adapter_Bitcoinsv::deriveAddressFromXpub(Rig::XPUB, 0, 4, false), 700]], 977100);
$rig->invoice(15);
$rig->html(15);
assertEquals(5, (int) $rig->row(15)['addr_index'], 'An address used by a payment outside the gateway is skipped');

// A wallet with many used addresses is passed over a few tries
$rig = new Rig();
for ($i = 0; $i < 35; $i++) {
    $rig->chain->addTx([[Payment_Adapter_Bitcoinsv::deriveAddressFromXpub(Rig::XPUB, 0, $i, false), 1000]], 977000);
}
$rig->invoice(16);
$view = $rig->pageData($rig->html(16));
assertTrue($view['state'] === 'not_ready' && $view['address'] === null && $rig->row(16) === null, 'More than 30 used addresses in a row: no address yet, no row');
$view = $rig->pageData($rig->html(16));
assertEquals(35, (int) $rig->row(16)['addr_index'], 'The next try goes on where the last one stopped');
assertEquals('waiting', $view['state'], 'The address after the used ones is shown');

// The history of the next address cannot be read: no address, no row, the page waits
$rig = new Rig();
$rig->invoice(17);
$rig->chain->failNext('history', '503');
$html = $rig->html(17);
$view = $rig->pageData($html);
assertTrue($view['state'] === 'not_ready' && $view['msg'] === 'not_ready_chain' && $view['address'] === null && !str_contains($html, Rig::ADDR0), 'History unreadable: not ready, no address in the page');
assertEquals(null, $rig->row(17), 'No row is written');
$html = $rig->html(17);
assertTrue(str_contains($html, Rig::ADDR0) && $rig->pageData($html)['state'] === 'waiting', 'When the history can be read the address is shown');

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
$rig->chain->failNext('chain', '503');
$html = $rig->html(21);
$view = $rig->pageData($html);
assertTrue($view['state'] === 'not_ready' && $view['msg'] === 'not_ready_chain' && !str_contains($html, Rig::ADDR0), 'No chain height at the baseline: not ready, no address in the page');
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
foreach (['id="bsv-pay"', 'id="bsv-pay-data"', 'credentials: \'omit\'', 'class="card"', 'role="status"'] as $needle) {
    assertTrue(str_contains($html, $needle), "Page contains: {$needle}");
}
assertTrue(!str_contains($html, 'api.whatsonchain.com') && !str_contains($html, 'api.coingecko.com'), 'The browser never calls a data API');
assertTrue(!str_contains($html, 'Do not send BTC or BCH') && !str_contains($html, 'bsv-pay-warning'), 'No wrong-coin warning on the card');
assertTrue(!str_contains($html, 'bsv-pay-check') && !str_contains($html, 'Check again') && !str_contains($html, "poll('check')"), 'No Check again button');
assertTrue(str_contains($html, 'Invoice #00030'), 'The card shows the invoice number');
assertTrue(!str_contains($html, 'taking longer than usual'), 'No delayed text on the card');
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
$rig->advance(20);
$rig->poll(50, ['bsv_action' => 'check']);
assertEquals($before + 2, $rig->http->count('/addresses/history/all'), 'The check action no longer exists: it is a plain poll');

$rig = new Rig();
$rig->invoice(51);
$rig->html(51);
$rig->invoice(52, 10.0, ['status' => 'paid']);
$txid = $rig->pay($rig->row(51)['address'], 71_428_572, true);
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
$calls = $rig->http->count('/addresses/history/all');
$rig->advance(100);
$e = $rig->run(['gateway_id' => 3, 'invoice_id' => 60], '{"action":"recheck"}');
assertTrue($e === null && $rig->http->count('/addresses/history/all') === $calls, 'A recheck POST to ipn.php no longer starts a pass');
assertEquals([], array_keys($rig->db->models['Transaction'] ?? []), 'The stray callback row is deleted');

// Status view after a payment is seen (cron noted)
$rig = new Rig();
$rig->invoice(70);
$rig->html(70);
$txid = $rig->pay($rig->row(70)['address'], 71_428_572, false);
$rig->advance(21);
$rig->recheck();
$rig->advance(21);
$r = $rig->poll(70);
assertEquals('seen', $r['state'], 'Unconfirmed payment: seen');
assertEquals('seen', $r['msg'], 'The page says it can be closed whatever the cron job did');
$rig->advance(1000);
$r = $rig->poll(70);
assertEquals('seen', $r['msg'], 'No recheck call for 15 minutes: same text');
assertEquals($txid, $r['txid'], 'The view carries the transaction id');
assertEquals('0.71428572', $r['received_bsv'], 'Received amount shown');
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
$rig->cgRate = false;
$rig->invoice(70);
$html = $rig->html(70);
assertEquals('bananablocks', $rig->row(70)['quote_source'], 'CoinGecko gives no price: a new quote stores BananaBlocks as its source');
$attr = $attrOf($html);
assertTrue($attr !== '' && str_contains($attr, ' hidden') && str_contains($attr, 'display:none'), 'BananaBlocks source: the attribution element is present but hidden');
assertEquals(1, substr_count($attr, 'style='), 'The hidden attribution element has one style attribute');
assertEquals(null, $rig->pageData($html)['powered_by'], 'BananaBlocks source: powered_by is null');
assertEquals(1, substr_count($html, 'id="bsv-pay-attr"'), 'One attribution element only');

$rig = new Rig();
$rig->invoice(71);
$html = $rig->html(71);
assertEquals('coingecko', $rig->row(71)['quote_source'], 'A new quote stores CoinGecko as its source, the first one asked');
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
assertTrue(str_contains((string) file_get_contents(__DIR__ . '/../Bitcoinsv.php'), 'bsv_gateway.schema.v5') && !str_contains((string) file_get_contents(__DIR__ . '/../Bitcoinsv.php'), 'bsv_gateway.schema.v3'), 'The schema cache key is v5');
assertTrue(str_contains((string) file_get_contents(__DIR__ . '/../Bitcoinsv.php'), 'ADD COLUMN `quote_source` VARCHAR(20) NULL AFTER `quote_rate`'), 'The migration adds quote_source');

// ---- The card: invoice number, page checking ----------------------------------------------------------------------------
$rig = new Rig();
$rig->invoice(31, 10.0, ['serie' => 'BSV-', 'nr' => 7]);
assertTrue(str_contains($rig->html(31), 'id="bsv-pay-invoice">Invoice #BSV-00007</div>'), 'The invoice number has the series and 5 digits, as FOSSBilling shows it');
$rig->invoice(32, 10.0, ['status' => 'paid', 'serie' => 'INV', 'nr' => 123]);
assertTrue(str_contains($rig->html(32), 'Invoice #INV00123'), 'The invoice number shows in every state');
$script = callPrivate(Payment_Adapter_Bitcoinsv::class, 'script');
assertTrue(str_contains($script, '86400000') && !str_contains($script, '3600000'), 'The page stops checking after 24 hours');
assertTrue(str_contains($script, 'if (failures >= 3) { setConn(L.offline); }') && str_contains($script, 'schedule(30);'), 'The connection line shows from the third failure and the retry is every 30 seconds with no limit');
assertTrue(!str_contains($script, '[30, 60, 120, 120, 120]') && !str_contains($script, 'failures >= 5'), 'No growing retry steps and no stop after failures');
assertTrue(str_contains($script, "setConn('');"), 'A good answer clears the connection line');
