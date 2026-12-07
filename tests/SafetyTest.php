<?php

declare(strict_types=1);

/**
 * The 1.0.4 safety release: the 0 confirmation warning and lock time guard, the watch to 6 confirmations and the
 * invalid alert, the primary and fallback rate source, and the "Paid over" flag.
 */

const SF_Q = 71_428_571;

function sfOpen(Rig $rig, int $id, float $total = 10.0): string
{
    $rig->invoice($id, $total);
    $rig->html($id);

    return $rig->row($id)['address'];
}

function sfPoll(Rig $rig, int $id, int $wait = 61): array
{
    $rig->advance($wait);

    return $rig->poll($id);
}

/** A cron pass after the watch interval. */
function sfWatch(Rig $rig, int $wait = 1801): void
{
    $rig->advance($wait);
    $rig->recheck();
}

function sfRecord(Rig $rig, int $invoice): object
{
    return $rig->db->models['Transaction'][(int) $rig->row($invoice)['fb_transaction_id']];
}

function sfApi(array $options = []): array
{
    $t = (object) ['now' => 1_800_000_000];
    $di = new Pimple\Container();
    $cache = new FakeCache();
    $cache->clock = fn (): int => $t->now;
    $http = new FakeHttp();
    $di['cache'] = $cache;
    $di['http_client'] = $http;
    $api = new Payment_Adapter_Bitcoinsv_Api($di, 'main', '', '', $options);
    $api->useClock(fn (): int => $t->now);
    $http->route('GET', 'coingecko.com', function (string $url) {
        $cur = strtolower(preg_match('/vs_currencies=([a-z]+)/', $url, $m) ? $m[1] : 'usd');

        return [200, json_encode(['bitcoin-cash-sv' => [$cur => 20.0]])];
    });
    $http->route('GET', 'bananablocks.com/api/v1/exchangerate', function (string $url) use ($t) {
        $cur = strtoupper(preg_match('/currency=([a-zA-Z]+)/', $url, $m) ? $m[1] : 'USD');

        return [200, json_encode(['currency' => $cur, 'rate' => 14.0, 'updated_at' => gmdate('Y-m-d\TH:i:s\Z', $t->now)])];
    });
    $http->route('GET', 'api.whatsonchain.com/v1/bsv/main/exchangerate', fn () => [200, '{"rate":12.0}']);

    return [$api, $http, $cache, $t];
}

// ---- F1: the warning --------------------------------------------------------------------------------------------------------
$form = Payment_Adapter_Bitcoinsv::getConfig()['form']['min_confirmations'][1];
assertEquals(['1', '0'], array_map('strval', array_keys($form['multiOptions'])), 'Confirmations: 1 first (the default), then 0');
assertEquals('0 confirmations (accepts unconfirmed payments)', $form['multiOptions']['0'], 'The 0 option says it accepts unconfirmed payments');
assertTrue(str_starts_with($form['multiOptions']['1'], '1 confirmation') && str_contains($form['multiOptions']['1'], 'recommended'), 'The 1 confirmation option is the recommended one');
assertTrue(str_contains($form['description'], 'Choosing to accept an unconfirmed invoice can lead to double-spending and is strongly discouraged.'), 'The setting carries the BTCPay warning word for word');

$rig = new Rig(['min_confirmations' => '0']);
$checks = $rig->adapter->testSetup()['checks'];
$warn = array_values(array_filter($checks, fn (array $c): bool => $c['name'] === 'Confirmations'));
assertTrue(count($warn) === 1 && $warn[0]['ok'] === true && str_ends_with($warn[0]['message'], 'Choosing to accept an unconfirmed invoice can lead to double-spending and is strongly discouraged.') && str_starts_with($warn[0]['message'], 'Warning: '), 'The setup check shows the warning sentence as a warning line when the saved value is 0 (the panel has no warning style)');
$rig = new Rig();
$checks = $rig->adapter->testSetup()['checks'];
assertEquals([], array_values(array_filter($checks, fn (array $c): bool => $c['name'] === 'Confirmations')), 'With 1 confirmation the setup check has no warning line');

// ---- F1: the lock time guard --------------------------------------------------------------------------------------------------
$guard = function (array $lock, ?int $chainVinCount = 1) {
    $rig = new Rig(['min_confirmations' => '0']);
    $addr = sfOpen($rig, 1);
    $txid = $rig->pay($addr, SF_Q, false);
    $rig->chain->txs[$txid]['vin'] = $chainVinCount === 0 ? [] : [[str_repeat('ab', 32), 0]];
    $rig->chain->lock[$txid] = $lock;

    return [$rig, $txid, sfPoll($rig, 1)];
};
[$rig, $txid, $r] = $guard(['locktime' => 0, 'sequence' => 0xFFFFFFFF]);
assertTrue($r['state'] === 'paid' && count($rig->store->credits) === 1, 'Lock time 0 with final inputs: counted without a confirmation');
[$rig, $txid, $r] = $guard(['locktime' => 0, 'sequence' => 0xFFFFFFFD]);
assertEquals('paid', $r['state'], 'Lock time 0 with a low sequence (plain RBF flag only): counted, the rule needs both');
[$rig, $txid, $r] = $guard(['locktime' => 800000, 'sequence' => 0xFFFFFFFF]);
assertEquals('paid', $r['state'], 'A lock time with every input final: counted');
[$rig, $txid, $r] = $guard(['locktime' => 800000, 'sequence' => 0xFFFFFFFE], 0);
assertEquals('seen', $r['state'], 'A lock time and no input listed is missing data: treated as signalling');
[$rig, $txid, $r] = $guard(['locktime' => 800000, 'sequence' => 0xFFFFFFFE]);
assertTrue($r['state'] === 'seen' && count($rig->store->credits) === 0, 'A lock time and a low input sequence: not counted without a confirmation');
assertEquals(1, (int) array_values($rig->store->outputs)[0]['lock_signal'], 'The output is recorded as signalling a lock time');
$rig->chain->confirm($txid, $rig->chain->tip + 1, $rig->now);
$rig->chain->tip++;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$r = sfPoll($rig, 1);
assertTrue($r['state'] === 'paid' && count($rig->store->credits) === 1, 'The same payment is counted at its first confirmation');
[$rig, $txid, $r] = $guard(['locktime' => null, 'sequence' => null]);
assertTrue($r['state'] === 'seen' && count($rig->store->credits) === 0, 'An answer without the lock time is treated as signalling one');
[$rig, $txid, $r] = $guard(['locktime' => 800000, 'sequence' => null]);
assertEquals('seen', $r['state'], 'A lock time without the input sequences is treated as signalling one');
[$rig, $txid, $r] = $guard(['locktime' => 0, 'sequence' => null]);
assertEquals('paid', $r['state'], 'Lock time 0 needs no sequences');
// The default of 1 confirmation is unchanged.
$rig = new Rig();
$addr = sfOpen($rig, 2);
$txid = $rig->pay($addr, SF_Q, false);
assertEquals('seen', sfPoll($rig, 2)['state'], 'With 1 confirmation an unconfirmed payment still waits');

$none = Payment_Adapter_Bitcoinsv_Provider_Bitails::class;
$bt = new $none('main');
$mapped = $bt->readTxs([['txid' => str_repeat('a1', 32), 'locktime' => 7, 'outputs' => [['index' => 0, 'satoshis' => 1, 'script' => '00']], 'inputs' => [['source' => ['txid' => str_repeat('b2', 32), 'index' => 0], 'sequence' => 4294967294]]]], [str_repeat('a1', 32)]);
assertTrue(($mapped[str_repeat('a1', 32)]['locktime'] ?? null) === 7 && ($mapped[str_repeat('a1', 32)]['vin'][0]['sequence'] ?? null) === 4294967294, 'Bitails: the lock time and the input sequence are passed on when the answer has them');
$mapped = $bt->readTxs([['txid' => str_repeat('a1', 32), 'outputs' => [['index' => 0, 'satoshis' => 1, 'script' => '00']], 'inputs' => []]], [str_repeat('a1', 32)]);
assertTrue(!array_key_exists('locktime', $mapped[str_repeat('a1', 32)]), 'Bitails: no lock time in the answer, none in the result (so the guard applies)');

// ---- F2: watch to 6 confirmations ---------------------------------------------------------------------------------------------
$rig = new Rig();
$addr = sfOpen($rig, 10);
$txid = $rig->pay($addr, SF_Q, true);
assertEquals('paid', sfPoll($rig, 10)['state'], 'Setup: the invoice is paid at 1 confirmation');
$out = array_values($rig->store->outputs)[0];
assertTrue($out['conf6_at'] === null, 'Nothing recorded at 1 confirmation');
$rig->chain->tip += 3;
$rig->cache->deleteItem('bsv_gateway.tip.main');
sfWatch($rig);
assertTrue(array_values($rig->store->outputs)[0]['conf6_at'] === null, 'At 4 confirmations the watch keeps reading');
$rig->chain->tip += 2;
$rig->cache->deleteItem('bsv_gateway.tip.main');
sfWatch($rig);
$at = $rig->now;
assertEquals($at, array_values($rig->store->outputs)[0]['conf6_at'], 'The time of the sixth confirmation is recorded');
$rig->chain->tip += 10;
$rig->cache->deleteItem('bsv_gateway.tip.main');
sfWatch($rig);
assertEquals($at, array_values($rig->store->outputs)[0]['conf6_at'], 'It is recorded once and not changed after that');
assertEquals(0, count($rig->email->sent), 'No alert for a payment that stays on the chain');
assertEquals('paid', $rig->row(10)['state'], 'The row stays paid');

// ---- F2: gone from one provider, still on another ----------------------------------------------------------------------------
$rig = new Rig();
$addr = sfOpen($rig, 11);
$txid = $rig->pay($addr, SF_Q, true);
sfPoll($rig, 11);
$rig->chain->drop($txid);
$rig->http->route('POST', 'bananablocks.com/api/v1/bsv/main/txs', fn () => [200, json_encode([['txid' => $txid, 'vout' => []]])]);
sfWatch($rig);
sfWatch($rig);
sfWatch($rig);
assertEquals(1, (int) array_values($rig->store->outputs)[0]['present'], 'Another provider still has the transaction: the payment is not gone');
assertTrue($rig->row(11)['invalid_at'] === null && count($rig->email->sent) === 0 && $rig->invoiceService->notes === [], 'No flag, no email and no note');
assertTrue($rig->http->count('bananablocks.com/api/v1/bsv/main/txs') >= 1, 'The transaction was looked up on another provider');

// ---- F2: gone everywhere, then found again -------------------------------------------------------------------------------------
$rig = new Rig();
$addr = sfOpen($rig, 12);
$txid = $rig->pay($addr, SF_Q, true);
sfPoll($rig, 12);
$rig->chain->drop($txid);
sfWatch($rig);
assertTrue($rig->row(12)['invalid_at'] === null, 'One answer without the transaction flags nothing');
sfWatch($rig);
$row = $rig->row(12);
$msg = 'Payment invalid: transaction ' . $txid . ' is no longer on the chain. Verify it before delivering, or ask the customer to pay again.';
assertTrue($row['invalid_at'] !== null && $row['invalid_txid'] === $txid, 'The row is flagged invalid');
assertEquals(0, (int) array_values($rig->store->outputs)[0]['present'], 'The output stops counting');
assertTrue(str_contains((string) sfRecord($rig, 12)->note, $msg), 'The note of the FOSSBilling transaction carries the message');
assertEquals([[12, $msg]], $rig->invoiceService->notes, 'The invoice gets the same note through FOSSBilling');
assertEquals(2, count($rig->email->sent), 'Every active staff member is emailed');
assertTrue($rig->email->sent[0]['code'] === 'mod_bitcoinsv_payment_alert' && $rig->email->sent[0]['alert_message'] === $msg && $rig->email->sent[0]['to_admin'] === 1, 'The email uses the module template and carries the message');
assertEquals(1, count($rig->notification->messages), 'The admin notification list gets one message');
assertEquals(1, count(array_filter($rig->logger->lines, fn (string $l): bool => str_starts_with($l, 'error: ') && str_contains($l, $txid))), 'An error line is logged');
assertTrue($row['state'] === 'paid' && (int) $row['credited'] === 1 && $rig->db->load('Invoice', 12)->status === 'paid' && count($rig->store->credits) === 1, 'The invoice is not un-paid and nothing is credited again');
sfWatch($rig);
assertEquals(2, count($rig->email->sent), 'The alert is sent once');
$rig->chain->txs[$txid]['dropped'] = false;
sfWatch($rig);
$row = $rig->row(12);
assertTrue($row['invalid_at'] === null && $row['invalid_txid'] === null, 'When the transaction is found again the flag is cleared');
assertEquals(1, (int) array_values($rig->store->outputs)[0]['present'], 'The output counts again');
assertTrue(!str_contains((string) sfRecord($rig, 12)->note, 'Payment invalid') && str_contains((string) sfRecord($rig, 12)->note, 'Payment valid again'), 'The note says the payment is valid again');
assertEquals(1, count(array_filter($rig->logger->lines, fn (string $l): bool => str_starts_with($l, 'info: ') && str_contains($l, 'on the chain again'))), 'The recovery is logged');
assertTrue($rig->db->load('Invoice', 12)->status === 'paid' && count($rig->store->credits) === 1, 'Recovery does not credit again');
assertEquals(2, count($rig->email->sent), 'Recovery sends no new alert');

// A staff alert that fails does not stop the flag.
$rig = new Rig();
$rig->email->throws = true;
$addr = sfOpen($rig, 13);
$txid = $rig->pay($addr, SF_Q, true);
sfPoll($rig, 13);
$rig->chain->drop($txid);
sfWatch($rig);
sfWatch($rig);
assertTrue($rig->row(13)['invalid_at'] !== null && count(array_filter($rig->logger->lines, fn (string $l): bool => str_contains($l, 'Could not email the staff'))) === 1, 'A failing email is logged and the flag stays set');

// An unpaid invoice whose payment vanishes is dropped without an alert, as before.
$rig = new Rig();
$addr = sfOpen($rig, 14);
$txid = $rig->pay($addr, SF_Q, false);
sfPoll($rig, 14);
$rig->chain->drop($txid);
sfPoll($rig, 14);
sfPoll($rig, 14, 130);
assertTrue((int) array_values($rig->store->outputs)[0]['present'] === 0 && $rig->row(14)['invalid_at'] === null && count($rig->email->sent) === 0, 'A payment that was never credited is dropped silently');

// The schema step is part of the migration, not of payment processing.
$source = (string) file_get_contents(__DIR__ . '/../Bitcoinsv.php');
foreach (['lock_signal', 'conf6_at', 'invalid_at', 'invalid_txid', 'paid_over', 'paid_over_fiat'] as $column) {
    assertTrue(str_contains($source, "!\$has('bsv_gateway_output', '{$column}')") || str_contains($source, "'{$column}' =>") && str_contains($source, "ADD COLUMN `' . \$column"), "Column {$column} is added by migrate()");
}

// ---- F3: rate sources --------------------------------------------------------------------------------------------------------
$cfg = Payment_Adapter_Bitcoinsv::getConfig()['form'];
assertEquals(['coingecko', 'bananablocks', 'whatsonchain'], array_keys($cfg['rate_source'][1]['multiOptions']), 'rate_source: CoinGecko first (the default)');
assertEquals('CoinGecko (any currency)', $cfg['rate_source'][1]['multiOptions']['coingecko'], 'rate_source: CoinGecko label');
assertEquals('BananaBlocks (USD, EUR, GBP, CAD, AUD, JPY, CNY)', $cfg['rate_source'][1]['multiOptions']['bananablocks'], 'rate_source: BananaBlocks label lists its currencies');
assertEquals('WhatsOnChain (USD only)', $cfg['rate_source'][1]['multiOptions']['whatsonchain'], 'rate_source: WhatsOnChain label');
assertEquals(['none', 'coingecko', 'bananablocks', 'whatsonchain'], array_keys($cfg['rate_fallback'][1]['multiOptions']), 'rate_fallback: none first (the default)');
assertEquals('Used only when the primary source gives no price.', $cfg['rate_fallback'][1]['description'], 'rate_fallback description');

[$api, $http] = sfApi();
assertEquals(['rate' => 20.0, 'source' => 'coingecko'], $api->rateQuote('USD'), 'Without settings the price comes from CoinGecko');
assertEquals(0, $http->count('bananablocks') + $http->count('whatsonchain'), 'Without settings no other source is asked');
[$api, $http] = sfApi(['rate_source' => 'nonsense', 'rate_fallback' => 'nonsense']);
assertEquals('coingecko', $api->rateQuote('USD')['source'] ?? null, 'Unknown settings fall back to the defaults');

[$api, $http] = sfApi(['rate_source' => 'bananablocks']);
assertEquals('bananablocks', $api->rateQuote('EUR')['source'] ?? null, 'Primary BananaBlocks answers for EUR');
assertEquals(0, $http->count('coingecko'), 'The fallback is not asked when the primary answers');
[$api, $http] = sfApi(['rate_source' => 'bananablocks']);
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => [503, '']);
assertEquals(null, $api->rateQuote('USD'), 'No fallback: a primary without a price means no price');
assertEquals(0, $http->count('coingecko') + $http->count('api.whatsonchain.com'), 'No fallback is asked when none is set');
[$api, $http] = sfApi(['rate_source' => 'bananablocks', 'rate_fallback' => 'coingecko']);
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => [503, '']);
assertEquals(['rate' => 20.0, 'source' => 'coingecko'], $api->rateQuote('USD'), 'The fallback answers when the primary gives no price');
[$api, $http] = sfApi(['rate_source' => 'whatsonchain', 'rate_fallback' => 'coingecko']);
assertEquals('coingecko', $api->rateQuote('EUR')['source'] ?? null, 'A primary that does not have the currency is skipped');
assertEquals(0, $http->count('api.whatsonchain.com'), 'WhatsOnChain is not asked for EUR');
[$api, $http] = sfApi(['rate_source' => 'whatsonchain', 'rate_fallback' => 'bananablocks']);
assertEquals('whatsonchain', $api->rateQuote('USD')['source'] ?? null, 'WhatsOnChain primary answers for USD');
assertEquals(0, $http->count('bananablocks'), 'The fallback is not asked');
[$api, $http] = sfApi(['rate_source' => 'whatsonchain', 'rate_fallback' => 'bananablocks']);
$http->route('GET', 'api.whatsonchain.com/v1/bsv/main/exchangerate', fn () => [503, '']);
assertEquals('bananablocks', $api->rateQuote('USD')['source'] ?? null, 'BananaBlocks fallback answers when WhatsOnChain has no price');
[$api, $http] = sfApi(['rate_source' => 'coingecko', 'rate_fallback' => 'coingecko']);
$http->route('GET', 'coingecko.com', fn () => [500, '']);
assertEquals(null, $api->rateQuote('USD'), 'A fallback equal to the primary is not asked a second time');
assertEquals(1, $http->count('coingecko'), 'CoinGecko was asked once');
[$api, $http] = sfApi(['rate_source' => 'bananablocks', 'rate_fallback' => 'whatsonchain']);
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => [503, '']);
assertEquals(null, $api->rateQuote('EUR'), 'A fallback that does not have the currency gives no price either');
assertEquals(0, $http->count('api.whatsonchain.com'), 'WhatsOnChain is not asked for EUR as fallback');

// The adapter hands its settings to the rate code, and a blank saved value is the default.
$rig = new Rig(['rate_source' => '', 'rate_fallback' => '']);
$addr = sfOpen($rig, 20);
assertEquals('coingecko', $rig->row(20)['quote_source'], 'An install without the new keys is priced by CoinGecko');
assertEquals('coingecko', $rig->pageData($rig->html(20))['powered_by'], 'The CoinGecko credit shows when CoinGecko set the price');
$rig = new Rig(['rate_source' => 'bananablocks', 'rate_fallback' => 'coingecko']);
$rig->bbRate = false;
$addr = sfOpen($rig, 21);
assertEquals('coingecko', $rig->row(21)['quote_source'], 'The fallback price is recorded as coming from CoinGecko');
assertEquals('coingecko', $rig->pageData($rig->html(21))['powered_by'], 'The CoinGecko credit shows when the fallback set the price');

// ---- F4: Paid over -----------------------------------------------------------------------------------------------------------
$rig = new Rig();
$addr = sfOpen($rig, 30);
$rig->pay($addr, SF_Q + 5_000_000, true);
$r = sfPoll($rig, 30);
$row = $rig->row(30);
$over = 'Paid over: 5000000 satoshis (0.70 USD) more than due. Refund the extra from your wallet if needed.';
assertTrue($r['state'] === 'paid' && count($rig->store->credits) === 1 && (float) $rig->store->credits[0]['amount'] === 10.0, 'An overpaid invoice is paid and credited its total');
assertTrue((int) $row['paid_over'] === 5_000_000 && (float) $row['paid_over_fiat'] === 0.70, 'The row records the extra satoshis and their value');
assertTrue(str_contains((string) sfRecord($rig, 30)->note, $over), 'The transaction note says Paid over');
assertTrue(count($rig->email->sent) === 2 && $rig->email->sent[0]['alert_message'] === $over && count($rig->notification->messages) === 1, 'The admin alert carries the same sentence');
assertEquals('paid', $row['state'], 'The row is paid');
sfWatch($rig);
assertTrue(str_contains((string) sfRecord($rig, 30)->note, $over) && count($rig->email->sent) === 2, 'The flag stays in the note and is alerted once');

$rig = new Rig();
$addr = sfOpen($rig, 31);
$rig->pay($addr, SF_Q, true);
sfPoll($rig, 31);
assertTrue((int) $rig->row(31)['paid_over'] === 0 && !str_contains((string) sfRecord($rig, 31)->note, 'Paid over') && count($rig->email->sent) === 0, 'An exact payment is not flagged');
$rig = new Rig();
$addr = sfOpen($rig, 32);
$rig->pay($addr, SF_Q - 500_000, true);
$r = sfPoll($rig, 32);
assertTrue($r['state'] === 'paid' && (int) $rig->row(32)['paid_over'] === 0 && count($rig->email->sent) === 0, 'A payment short within the tolerance is not flagged');

// ---- Review fixes ------------------------------------------------------------------------------------------------------------
// An unpaid invoice never keeps a vanished payment, even when no other provider can be asked.
$rig = new Rig(['min_confirmations' => '0']);
$addr = sfOpen($rig, 40);
$t1 = $rig->pay($addr, intdiv(SF_Q, 2), false);
assertEquals('partial', sfPoll($rig, 40)['state'], 'Setup: half paid');
$rig->chain->drop($t1);
$rig->http->route('POST', 'bananablocks.com/api/v1/bsv/main/txs', fn () => [503, '']);
$rig->http->route('POST', 'api.bitails.io/tx/multi', fn () => [503, '']);
for ($i = 0; $i < 5; $i++) {
    sfPoll($rig, 40, 130);
}
assertEquals(0, (int) array_values($rig->store->outputs)[0]['present'], 'Unpaid row: the vanished half stops counting as in 1.0.3');
$rig->pay($addr, SF_Q - intdiv(SF_Q, 2), false);
$r = sfPoll($rig, 40, 130);
assertTrue($r['state'] !== 'paid' && count($rig->store->credits) === 0 && $rig->db->load('Invoice', 40)->status === 'unpaid', 'The other half alone does not settle the invoice');
// A stale provider that still has the unpaid payment does not keep it either.
$rig = new Rig(['min_confirmations' => '0']);
$addr = sfOpen($rig, 41);
$t1 = $rig->pay($addr, intdiv(SF_Q, 2), false);
sfPoll($rig, 41);
$rig->chain->drop($t1);
$rig->http->route('POST', 'bananablocks.com/api/v1/bsv/main/txs', fn () => [200, json_encode([['txid' => $t1, 'vout' => []]])]);
for ($i = 0; $i < 4; $i++) {
    sfPoll($rig, 41, 130);
}
assertEquals(0, (int) array_values($rig->store->outputs)[0]['present'], 'Unpaid row: no by-id lookup decides for it');

// The payment is still on the provider that stopped listing it, the others cannot say.
$rig = new Rig();
$addr = sfOpen($rig, 42);
$txid = $rig->pay($addr, SF_Q, true);
sfPoll($rig, 42);
$rig->http->route('POST', 'api.whatsonchain.com/v1/bsv/main/addresses/history/all', function (string $url, array $o) {
    $reply = [];
    foreach ($o['json']['addresses'] as $a) {
        $reply[] = ['address' => $a, 'unconfirmed' => ['result' => [], 'error' => ''], 'confirmed' => ['result' => [], 'error' => '']];
    }

    return [200, json_encode($reply)];
});
$rig->http->route('POST', 'bananablocks.com/api/v1/bsv/main/txs', fn () => [404, '']);
$rig->http->route('POST', 'api.bitails.io/tx/multi', fn () => [503, '']);
sfWatch($rig);
sfWatch($rig);
assertTrue($rig->row(42)['invalid_at'] === null && count($rig->email->sent) === 0, 'The provider that stopped listing it still has it by id: no flag, no email');
assertTrue($rig->http->count('api.whatsonchain.com/v1/bsv/main/txs') >= 1, 'That provider was asked for the transaction by id');
// Nobody else can answer: unknown, nothing happens.
$rig = new Rig();
$addr = sfOpen($rig, 43);
$txid = $rig->pay($addr, SF_Q, true);
sfPoll($rig, 43);
$rig->chain->drop($txid);
$rig->http->route('POST', 'bananablocks.com/api/v1/bsv/main/txs', fn () => [503, '']);
$rig->http->route('POST', 'api.bitails.io/tx/multi', fn () => [503, '']);
sfWatch($rig);
sfWatch($rig);
sfWatch($rig);
assertTrue($rig->row(43)['invalid_at'] === null && count($rig->email->sent) === 0 && (int) array_values($rig->store->outputs)[0]['present'] === 1, 'No other provider answered: unknown, no alert, the payment stays');
// A cut answer that names the transaction counts as found.
$rig = new Rig();
$addr = sfOpen($rig, 44);
$txid = $rig->pay($addr, SF_Q, true);
sfPoll($rig, 44);
$rig->chain->drop($txid);
$rig->http->route('POST', 'api.bitails.io/tx/multi', fn () => [201, json_encode([['txid' => $txid, 'partialOutputs' => true, 'outputs' => [], 'inputs' => []]])]);
$rig->http->route('POST', 'bananablocks.com/api/v1/bsv/main/txs', fn () => [404, '']);
sfWatch($rig);
sfWatch($rig);
assertTrue($rig->row(44)['invalid_at'] === null && count($rig->email->sent) === 0, 'A cut Bitails answer that lists the transaction means it is on the chain');

// After 6 confirmations the watch of the payment is over.
$rig = new Rig();
$addr = sfOpen($rig, 45);
$txid = $rig->pay($addr, SF_Q, true);
sfPoll($rig, 45);
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
sfWatch($rig);
assertTrue(array_values($rig->store->outputs)[0]['conf6_at'] !== null, 'Setup: 6 confirmations recorded');
$rig->chain->drop($txid);
sfWatch($rig);
sfWatch($rig);
sfWatch($rig);
assertTrue($rig->row(45)['invalid_at'] === null && count($rig->email->sent) === 0 && (int) array_values($rig->store->outputs)[0]['present'] === 1, 'At 6 or more confirmations a vanished payment is not flagged');

// One transaction with two outputs to the address: one alert.
$rig = new Rig();
$addr = sfOpen($rig, 46);
$txid = $rig->chain->addTx([[$addr, 40_000_000], [$addr, SF_Q - 40_000_000]], $rig->chain->tip + 1, $rig->now);
$rig->chain->tip++;
$rig->cache->deleteItem('bsv_gateway.tip.main');
sfPoll($rig, 46);
assertEquals(2, count($rig->store->outputs), 'Setup: two outputs of one transaction');
$rig->chain->drop($txid);
sfWatch($rig);
sfWatch($rig);
sfWatch($rig);
assertTrue($rig->row(46)['invalid_at'] !== null && count($rig->email->sent) === 2 && count($rig->notification->messages) === 1 && count($rig->invoiceService->notes) === 1, 'Two outputs of one transaction: one alert');

// Email: the template link, the cron path and a refused send.
$twig = (string) file_get_contents(__DIR__ . '/../module/templates/email/mod_bitcoinsv_payment_alert.html.twig');
assertTrue(str_contains($twig, 'invoice/manage/#{invoice_id'), 'The email links to the admin invoice page invoice/manage/<id>');
$body = (string) file_get_contents(__DIR__ . '/../Bitcoinsv.php');
assertTrue(preg_match('/public function recheckPending\(\): void\s*\{[^}]*self::ensureModuleFiles\(\);/s', $body) === 1, 'The cron pass makes sure the module files, including the email template, are in place');
$rig = new Rig();
$rig->email->returns = false;
$addr = sfOpen($rig, 47);
$txid = $rig->pay($addr, SF_Q, true);
sfPoll($rig, 47);
$rig->chain->drop($txid);
sfWatch($rig);
sfWatch($rig);
assertTrue(count(array_filter($rig->logger->lines, fn (string $l): bool => str_starts_with($l, 'warning: ') && str_contains($l, 'was not sent'))) >= 1, 'A staff email that FOSSBilling does not send is logged');
