<?php

declare(strict_types=1);

/**
 * The 1.0.4 safety release: the 0 confirmation warning and lock time guard, the watch to 6 confirmations and the
 * invalid alert, the primary and fallback rate source, and the "Paid over" flag.
 */

const SF_Q = 71_428_572;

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

function sfApi(): array
{
    $t = (object) ['now' => 1_800_000_000];
    $di = new Pimple\Container();
    $cache = new FakeCache();
    $cache->clock = fn (): int => $t->now;
    $http = new FakeHttp();
    $di['cache'] = $cache;
    $di['http_client'] = $http;
    $api = new Payment_Adapter_Bitcoinsv_Api($di, 'main', '');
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
$form = Payment_Adapter_Bitcoinsv::getConfig()['form']['policy_speed'][1];
assertEquals(['SPEED_MEDIUM', 'SPEED_HIGH', 'SPEED_LOW', 'SPEED_LOWMEDIUM'], array_keys($form['multiOptions']), 'Policy Speed: Medium first (the default)');

$rig = new Rig(['policy_speed' => 'SPEED_HIGH']);
$checks = $rig->adapter->testSetup()['checks'];
$warn = array_values(array_filter($checks, fn (array $c): bool => $c['name'] === 'Confirmations'));
assertTrue(count($warn) === 1 && $warn[0]['ok'] === null && ($warn[0]['warn'] ?? false) === true && str_contains($warn[0]['message'], 'Choosing to accept an unconfirmed invoice can lead to double-spending and is strongly discouraged.'), 'The setup check shows the warning sentence as a warning when High Speed is saved');
$rig = new Rig();
$checks = $rig->adapter->testSetup()['checks'];
assertEquals([], array_values(array_filter($checks, fn (array $c): bool => $c['name'] === 'Confirmations')), 'With 1 confirmation the setup check has no warning line');

// ---- F1: the lock time guard --------------------------------------------------------------------------------------------------
$guard = function (array $lock, ?int $chainVinCount = 1) {
    $rig = new Rig(['policy_speed' => 'SPEED_HIGH']);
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
$msg = 'Payment invalid: transaction ' . $txid . ' is no longer on the chain. Do not deliver until it is back on the chain.';
assertTrue($row['invalid_at'] !== null && $row['invalid_txid'] === $txid, 'The row is flagged invalid');
assertEquals(0, (int) array_values($rig->store->outputs)[0]['present'], 'The output stops counting');
assertTrue(str_contains((string) sfRecord($rig, 12)->note, $msg), 'The note of the FOSSBilling transaction carries the message');
assertEquals([[12, $msg]], $rig->invoiceService->notes, 'The invoice gets the same note through FOSSBilling');
assertTrue($rig->email->sent === [] && $rig->notification->messages === [], 'No staff email and no notification entry');
$number = callPrivate($rig->adapter, 'invoiceNumber', $rig->db->load('Invoice', 12));
$errorRow = $rig->db->findOne('Transaction', 'txn_id = :ref', [':ref' => $txid . ':invalid']);
assertTrue($errorRow !== null && $errorRow->status === 'error' && $errorRow->amount === '0.00'
    && $errorRow->error === 'Money that paid invoice #' . $number . ' left the chain (Bitcoin SV (BSV) transaction ' . $txid . '). Do not deliver until it is back on the chain.', 'A separate Error transaction with amount 0 says the money left the chain');
assertEquals('processed', sfRecord($rig, 12)->status, 'The paying transaction stays Processed');
assertEquals(1, count(array_filter($rig->logger->lines, fn (string $l): bool => str_starts_with($l, 'error: ') && str_contains($l, $txid))), 'An error line is logged');
assertTrue($row['state'] === 'paid' && (int) $row['credited'] === 1 && $rig->db->load('Invoice', 12)->status === 'paid' && count($rig->store->credits) === 1, 'The invoice is not un-paid and nothing is credited again');
sfWatch($rig);
assertEquals(1, count($rig->invoiceService->notes), 'The note is written once');
assertEquals(1, count(array_filter($rig->db->models['Transaction'], static fn (object $t): bool => str_ends_with((string) ($t->txn_id ?? ''), ':invalid'))), 'One Error transaction');
$rig->chain->txs[$txid]['dropped'] = false;
sfWatch($rig);
$row = $rig->row(12);
assertTrue($row['invalid_at'] === null && $row['invalid_txid'] === null, 'When the transaction is found again the flag is cleared');
assertEquals(1, (int) array_values($rig->store->outputs)[0]['present'], 'The output counts again');
assertTrue(!str_contains((string) sfRecord($rig, 12)->note, 'Payment invalid') && str_contains((string) sfRecord($rig, 12)->note, 'Payment valid again'), 'The note says the payment is valid again');
assertEquals(1, count(array_filter($rig->logger->lines, fn (string $l): bool => str_starts_with($l, 'info: ') && str_contains($l, 'on the chain again'))), 'The recovery is logged');
assertEquals([[12, $msg], [12, 'Payment valid again: transaction ' . $txid . ' is back on the chain.']], $rig->invoiceService->notes, 'The invoice gets the valid again note, so it no longer ends on Do not deliver');
assertTrue($rig->db->load('Invoice', 12)->status === 'paid' && count($rig->store->credits) === 1, 'Recovery does not credit again');
assertTrue($rig->db->findOne('Transaction', 'txn_id = :ref', [':ref' => $txid . ':invalid']) === null && in_array('Transaction:' . $errorRow->id, $rig->db->trashed, true), 'When the payment is back the Error transaction is removed');
assertTrue($rig->email->sent === [] && $rig->notification->messages === [], 'Recovery sends nothing');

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
assertTrue(!isset($cfg['rate_source']) && !isset($cfg['rate_fallback']), 'The form has no rate source settings');
[$api, $http] = sfApi();
assertEquals(['rate' => 20.0, 'source' => 'coingecko'], $api->rateQuote('USD'), 'The price comes from CoinGecko first');
assertEquals(0, $http->count('bananablocks') + $http->count('whatsonchain'), 'No other source is asked when CoinGecko answers');
[$api, $http] = sfApi();
$http->route('GET', 'coingecko.com', fn () => [503, '']);
assertEquals('bananablocks', $api->rateQuote('EUR')['source'] ?? null, 'BananaBlocks answers when CoinGecko has no price');
[$api, $http] = sfApi();
$http->route('GET', 'coingecko.com', fn () => [503, '']);
$http->route('GET', 'bananablocks.com/api/v1/exchangerate', fn () => [503, '']);
assertEquals(null, $api->rateQuote('USD'), 'No price when both sources fail');
assertEquals(0, $http->count('api.whatsonchain.com'), 'WhatsOnChain is never asked for a price');

$rig = new Rig();
$addr = sfOpen($rig, 20);
assertEquals('coingecko', $rig->row(20)['quote_source'], 'An invoice is priced by CoinGecko');
assertEquals('coingecko', $rig->pageData($rig->html(20))['powered_by'], 'The CoinGecko credit shows when CoinGecko set the price');
$rig = new Rig();
$rig->cgRate = false;
$addr = sfOpen($rig, 21);
assertEquals('bananablocks', $rig->row(21)['quote_source'], 'The BananaBlocks price is recorded as coming from BananaBlocks');

// ---- F4: Paid over -----------------------------------------------------------------------------------------------------------
$rig = new Rig();
$addr = sfOpen($rig, 30);
$rig->pay($addr, SF_Q + 5_000_000, true);
$r = sfPoll($rig, 30);
$row = $rig->row(30);
$over = 'Paid over: 5000000 satoshis (0.70 USD) more than due.';
assertTrue($r['state'] === 'paid' && count($rig->store->credits) === 1 && (float) $rig->store->credits[0]['amount'] === 10.0, 'An overpaid invoice is paid and credited its total');
assertTrue((int) $row['paid_over'] === 5_000_000 && (float) $row['paid_over_fiat'] === 0.70, 'The row records the extra satoshis and their value');
assertTrue(str_contains((string) sfRecord($rig, 30)->note, $over), 'The transaction note says Paid over');
assertTrue($rig->email->sent === [] && $rig->notification->messages === [], 'No staff email and no notification entry');
$overTx = array_values($rig->store->outputs)[0]['txid'];
assertEquals([[30, 'Bitcoin SV (BSV) overpayment: received 0.76428572 BSV; expected 0.71428572 BSV to ' . $addr . ' (tx ' . $overTx . '). Invoice credited for the invoice total only.']], $rig->invoiceService->notes, 'The invoice gets the overpayment note');
assertEquals('paid', $row['state'], 'The row is paid');
sfWatch($rig);
assertTrue(str_contains((string) sfRecord($rig, 30)->note, $over) && count($rig->invoiceService->notes) === 1, 'The flag stays in the note and the invoice note is written once');

$rig = new Rig();
$addr = sfOpen($rig, 31);
$rig->pay($addr, SF_Q, true);
sfPoll($rig, 31);
assertTrue((int) $rig->row(31)['paid_over'] === 0 && !str_contains((string) sfRecord($rig, 31)->note, 'Paid over') && count($rig->email->sent) === 0, 'An exact payment is not flagged');
$rig = new Rig(['underpayment_tolerance_pct' => '5']);
$addr = sfOpen($rig, 32);
$rig->pay($addr, SF_Q - 500_000, true);
$r = sfPoll($rig, 32);
assertTrue($r['state'] === 'paid' && (int) $rig->row(32)['paid_over'] === 0 && count($rig->email->sent) === 0, 'A payment short within the tolerance is not flagged');

// ---- Review fixes ------------------------------------------------------------------------------------------------------------
// An unpaid invoice never keeps a vanished payment, even when no other provider can be asked.
$rig = new Rig(['policy_speed' => 'SPEED_HIGH']);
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
$rig = new Rig(['policy_speed' => 'SPEED_HIGH']);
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
assertTrue($rig->row(46)['invalid_at'] !== null && $rig->email->sent === [] && count($rig->invoiceService->notes) === 1 && count(array_filter($rig->db->models['Transaction'], static fn (object $t): bool => str_ends_with((string) ($t->txn_id ?? ''), ':invalid'))) === 1, 'Two outputs of one transaction: one note and one Error transaction');

// The cron pass makes sure the module files are in place.
$body = (string) file_get_contents(__DIR__ . '/../Bitcoinsv.php');
assertTrue(preg_match('/public function recheckPending\(\): void\s*\{[^}]*self::ensureModuleFiles\(\);/s', $body) === 1, 'The cron pass makes sure the module files are in place');
