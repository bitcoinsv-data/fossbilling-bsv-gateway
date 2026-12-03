<?php

declare(strict_types=1);

/**
 * Chain data, quotes, settlement and the cases that need an admin.
 * The chain, the rate sources and FOSSBilling are fakes; the gateway code runs unchanged.
 */

const Q_SATS = 71_428_571;

function openInvoice(Rig $rig, int $id, float $total = 10.0, array $extra = []): string
{
    $rig->invoice($id, $total, $extra);
    $rig->html($id);

    return $rig->row($id)['address'];
}

function pollLater(Rig $rig, int $id, int $wait = 61, array $extra = []): array|Throwable|null
{
    $rig->advance($wait);

    return $rig->poll($id, $extra);
}

function recordOf(Rig $rig, int $invoice): ?object
{
    $row = $rig->row($invoice);

    return $row['fb_transaction_id'] === null ? null : ($rig->db->models['Transaction'][(int) $row['fb_transaction_id']] ?? null);
}

function creditsOf(Rig $rig): int
{
    return count($rig->store->credits);
}

// ---- Exact payment on time ------------------------------------------------
$rig = new Rig();
$addr = openInvoice($rig, 1);
assertEquals(Rig::ADDR0, $addr, 'First invoice uses m/0/0');
$txid = $rig->pay($addr, Q_SATS, false);
$r = pollLater($rig, 1);
assertEquals('seen', $r['state'], 'Unconfirmed payment: seen');
$rec = recordOf($rig, 1);
assertTrue($rec !== null && $rec->status === 'received' && $rec->txn_status === 'seen' && str_contains((string) $rec->note, $txid), 'Pending payment: one transaction row "received" with a note');
assertEquals(0, creditsOf($rig), 'Nothing credited while unconfirmed');
$rig->chain->confirm($txid, 977_801, $rig->now);
$rig->chain->tip = 977_801;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$r = pollLater($rig, 1);
assertEquals('paid', $r['state'], 'Confirmed on-time payment: paid');
assertEquals(1, creditsOf($rig), 'One credit');
assertEquals(['approve', 'pay'], $rig->invoiceService->calls, 'Invoice approved, then paid from the balance');
$rec = recordOf($rig, 1);
assertTrue($rec->status === 'processed' && $rec->type === 'payment' && $rec->amount === '10.00' && $rec->txn_id === $txid . ':0' && $rec->txn_status === 'confirmed', 'Record row: processed, type payment, amount 10.00, txn_id txid:vout');
$credit = $rig->store->credits[0];
assertTrue($credit['type'] === 'transaction' && $credit['rel_id'] === (string) $rec->id && (float) $credit['amount'] === 10.0, 'Credit is tied to the record row id and equals the invoice total');
assertEquals('paid', $rig->row(1)['state'], 'Row state paid');
assertEquals(1, (int) $rig->row(1)['credited'], 'Credited flag set');
assertEquals('paid', $rig->db->models['Invoice'][1]->status, 'Invoice is paid');
assertEquals([], array_filter(array_keys($rig->db->models['Transaction']), fn ($id) => $id >= 500), 'No callback rows are left');
$rig->advance(100);
$rig->poll(1);
$rig->recheck();
assertEquals(1, creditsOf($rig), 'More polls and batches do not credit again');
$view = $rig->pageData($rig->html(1));
assertEquals('closed', $view['state'], 'The page of a paid invoice is closed');
assertEquals('closed_paid', $view['msg'], 'The page says the invoice is paid');

// ---- Settling twice, a failure after the credit, a lost flag -------------------
$rig = new Rig();
$addr = openInvoice($rig, 2);
$rig->pay($addr, Q_SATS, true);
$rig->invoiceService->payThrows = true;
$r = pollLater($rig, 2);
assertTrue($r['state'] === 'seen' && $r['delayed'] === true, 'Pay step fails after the credit: shown as seen and delayed');
assertEquals(1, creditsOf($rig), 'Credit made once');
assertEquals(1, (int) $rig->row(2)['credited'], 'Credited flag is kept');
assertEquals('error', recordOf($rig, 2)->status, 'Record row shows the error');
$r = pollLater($rig, 2);
assertEquals('paid', $r['state'], 'Next check pays the invoice');
assertEquals(1, creditsOf($rig), 'Still one credit');
assertEquals('processed', recordOf($rig, 2)->status, 'Record row is processed after the retry');

$rig = new Rig();
$addr = openInvoice($rig, 3);
$rig->pay($addr, Q_SATS, true);
$rig->invoiceService->payThrows = true;
pollLater($rig, 3);
$rig->store->invoices[(int) $rig->row(3)['id']]['credited'] = 0;
$r = pollLater($rig, 3);
assertTrue($r['state'] === 'paid' && creditsOf($rig) === 1, 'A lost credited flag does not cause a second credit (balance lookup)');

// ---- Lock busy -------------------------------------------------------------------
$rig = new Rig();
$addr = openInvoice($rig, 4);
$rig->pay($addr, Q_SATS, true);
$rig->advance(21);
$rig->store->busy[callPrivate($rig->adapter, 'invoiceLockName', 4)] = true;
$calls = count($rig->http->log);
$r = $rig->poll(4);
assertTrue(count($rig->http->log) === $calls && creditsOf($rig) === 0 && (int) $rig->row(4)['received_sats'] === 0, 'Invoice lock busy: no API call, no write, no credit');
assertEquals(5, $r['retry_in'], 'Invoice lock busy: retry in 5 seconds');
unset($rig->store->busy[callPrivate($rig->adapter, 'invoiceLockName', 4)]);
$r = $rig->poll(4);
assertEquals('paid', $r['state'], 'Once the lock is free the payment settles');
assertEquals([], $rig->store->lockedNow(), 'All locks are released');

// ---- Deposit invoice -------------------------------------------------------------
$rig = new Rig();
$addr = openInvoice($rig, 5, 10.0, ['deposit' => 1]);
$rig->pay($addr, Q_SATS, true);
$r = pollLater($rig, 5);
assertTrue($r['state'] === 'paid' && $rig->invoiceService->calls === ['markAsPaid'] && creditsOf($rig) === 1, 'Deposit invoice: credit, markAsPaid, no approve');

// ---- Baseline: older payments never count -----------------------------------------
$rig = new Rig();
$old1 = $rig->pay(Rig::ADDR0, Q_SATS, false);
$rig->chain->tip = 977_790;
$old2 = $rig->chain->addTx([[Rig::ADDR0, Q_SATS]], 977_790, $rig->now - 5000);
$rig->chain->tip = 977_800;
$rig->invoice(6);
$rig->html(6);
$row = $rig->row(6);
$base = json_decode($row['baseline_txids'], true);
sort($base);
$want = [$old1, $old2];
sort($want);
assertEquals($want, $base, 'Both older transactions are in the baseline');
assertEquals(977_800, (int) $row['issued_height'], 'Issued height stored');
$rig->chain->confirm($old1, 977_805, $rig->now);
$rig->chain->tip = 977_805;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$r = pollLater($rig, 6);
assertTrue($r['state'] === 'waiting' && $r['received_bsv'] === '0.00000000', 'A baseline transaction that confirms later is still ignored');
$late = $rig->chain->addTx([[Rig::ADDR0, Q_SATS]], 977_790, $rig->now);
$r = pollLater($rig, 6);
assertEquals('waiting', $r['state'], 'A new transaction mined at or below the issued height is ignored');
$fresh = $rig->chain->addTx([[Rig::ADDR0, Q_SATS]], 977_806, $rig->now);
$rig->chain->tip = 977_806;
$r = pollLater($rig, 6);
assertEquals('paid', $r['state'], 'A new on-time payment settles');
assertEquals([$fresh . ':0'], array_map(fn ($o) => $o['txid'] . ':' . $o['vout'], array_values($rig->store->outputs)), 'Only the new payment is recorded');

// ---- Split payments and top-ups ---------------------------------------------------
$rig = new Rig();
$addr = openInvoice($rig, 7);
$a = $rig->pay($addr, 40_000_000, false);
$b = $rig->pay($addr, 31_428_571, false);
$r = pollLater($rig, 7);
assertTrue($r['state'] === 'seen' && $r['received_bsv'] === '0.71428571', 'Two unconfirmed parts: seen, received added up');
$rig->chain->tip++;
$rig->chain->confirm($a, $rig->chain->tip, $rig->now);
$rig->chain->confirm($b, $rig->chain->tip, $rig->now);
$rig->cache->deleteItem('bsv_gateway.tip.main');
$r = pollLater($rig, 7);
assertTrue($r['state'] === 'paid' && creditsOf($rig) === 1 && count($rig->store->outputs) === 2, 'Both parts confirmed: paid, two outputs, one credit');
assertTrue(str_contains((string) recordOf($rig, 7)->note, $a . ':0') && str_contains((string) recordOf($rig, 7)->note, $b . ':0'), 'Record note lists both outputs');

$rig = new Rig();
$addr = openInvoice($rig, 8);
$rig->pay($addr, 69_000_000, true);
$r = pollLater($rig, 8);
assertEquals('partial', $r['state'], 'Short payment: partial');
assertEquals('0.02428571', $r['due_bsv'], 'Shows the rest that is due');
assertEquals('0.69000000', $r['received_bsv'], 'Shows what was received');
assertEquals('bitcoin:' . $addr . '?sv&amount=0.02428571', $r['uri'], 'Wallet link asks for the rest only');
assertEquals(Payment_Adapter_Bitcoinsv_Qr::bits($r['uri']), $r['qr'], 'QR asks for the rest only');
assertEquals(0, creditsOf($rig), 'No credit for a part payment');
assertTrue($r['deadline'] > $rig->now, 'The rest has a new window');
$rig->pay($addr, 2_428_571, true);
$r = pollLater($rig, 8);
assertTrue($r['state'] === 'paid' && creditsOf($rig) === 1, 'Top-up completes the payment');

$rig = new Rig();
$addr = openInvoice($rig, 9);
$rig->pay($addr, 71_000_000, true);
assertEquals('paid', pollLater($rig, 9)['state'], '99.4 percent is inside the 1 percent tolerance');

// ---- Wallet spends from the invoice address are not payments ----------------------------
$rig = new Rig();
$addr = openInvoice($rig, 10);
$first = $rig->pay($addr, 69_000_000, true);
pollLater($rig, 10);
$change = $rig->chain->addTx([[$addr, 50_000_000]], 977_803, $rig->now, [[$first, 0]]);
$rig->chain->tip = 977_803;
$r = pollLater($rig, 10);
assertEquals('0.69000000', $r['received_bsv'], 'A spend by the wallet with change back to the address is not counted');
$nomatch = json_decode($rig->row(10)['nomatch_txids'], true);
assertEquals([$change], $nomatch, 'Such a transaction is remembered and not fetched again');

// ---- Dropped transaction ------------------------------------------------------------
$rig = new Rig();
$addr = openInvoice($rig, 11);
$tx = $rig->pay($addr, Q_SATS, false);
assertEquals('seen', pollLater($rig, 11)['state'], 'Mempool payment seen');
$rig->chain->drop($tx);
$r = pollLater($rig, 11);
assertEquals('seen', $r['state'], 'One answer without the transaction does not hide the payment');
assertEquals(1, (int) array_values($rig->store->outputs)[0]['present'], 'Output is still present after one missing answer');
$r = pollLater($rig, 11, 61);
assertEquals('seen', $r['state'], 'Missing for 61 seconds: still counted');
$r = pollLater($rig, 11, 61);
assertEquals(0, (int) array_values($rig->store->outputs)[0]['present'], 'A transaction that stays out of the history for 2 minutes is not counted');
assertTrue($r['state'] === 'seen' && $r['delayed'] === true && $r['uri'] === null && $r['address'] === null, 'Just after that the page does not ask for a second payment');
$r = pollLater($rig, 11, 901);
assertEquals('expired', $r['state'], 'Much later the page asks for a new price again');
assertEquals(0, creditsOf($rig), 'No credit');

// ---- One transaction paying two invoices -------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 12);
$b = openInvoice($rig, 13);
$rig->chain->tip++;
$tx = $rig->chain->addTx([[$a, Q_SATS], [$b, Q_SATS]], $rig->chain->tip, $rig->now);
$rig->cache->deleteItem('bsv_gateway.tip.main');
$ra = pollLater($rig, 12);
$rb = $rig->poll(13);
assertTrue($ra['state'] === 'paid' && $rb['state'] === 'paid' && creditsOf($rig) === 2, 'One transaction paying two invoices settles both, once each');
assertEquals($tx . ':0', recordOf($rig, 12)->txn_id, 'First invoice record uses txid:0');
assertEquals($tx . ':1', recordOf($rig, 13)->txn_id, 'Second invoice record uses txid:1');
assertTrue(recordOf($rig, 12)->id !== recordOf($rig, 13)->id, 'Each invoice has its own record row');
assertTrue(isset($rig->txService->created[0]['get']['bsv_output'], $rig->txService->created[1]['get']['bsv_output']) && $rig->txService->created[0]['get'] !== $rig->txService->created[1]['get'], 'Each record row is created with its own get data (no merge by core)');
assertTrue(!array_key_exists('server', $rig->txService->created[0]), 'No request data is stored in the record row');

// output uniqueness: the same output cannot be recorded for a second invoice row
$rig = new Rig();
$a = openInvoice($rig, 14);
$rig->pay($a, Q_SATS, false);
pollLater($rig, 14);
$o = array_values($rig->store->outputs)[0];
assertTrue($rig->store->insertOutput($o) === false, 'The same txid and output number cannot be stored twice');

// ---- Invoice paid by another method, canceled or deleted ---------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 15);
$rig->db->models['Invoice'][15]->status = 'paid';
$rig->pay($a, Q_SATS, true);
$r = pollLater($rig, 15);
assertTrue($r['state'] === 'closed' && $r['msg'] === 'closed_paid', 'Paid elsewhere: customer sees "already paid"');
assertEquals('review', $rig->row(15)['state'], 'Row moves to review');
$rec = recordOf($rig, 15);
assertTrue($rec->status === 'error' && str_contains((string) $rec->error, 'already paid by another method'), 'Record row shows the error for the admin');
assertEquals(0, creditsOf($rig), 'No automatic credit');
assertTrue(count(array_filter($rig->logger->lines, fn ($l) => str_starts_with($l, 'warning'))) === 1, 'One warning is logged');
$rig->poll(15);
assertEquals(1, count(array_filter($rig->logger->lines, fn ($l) => str_starts_with($l, 'warning'))), 'The warning is logged once');

$rig = new Rig();
$a = openInvoice($rig, 16);
$rig->pay($a, Q_SATS, true);
$rig->db->models['Invoice'][16]->status = 'canceled';
$r = pollLater($rig, 16);
assertEquals('review', $rig->row(16)['state'], 'Canceled invoice with a payment: review');
assertTrue($r['state'] === 'closed' && str_contains((string) recordOf($rig, 16)->error, 'is canceled'), 'Canceled: record row names the status');

$rig = new Rig();
$a = openInvoice($rig, 17);
$rig->pay($a, Q_SATS, true);
$rig->advance(61);
unset($rig->db->models['Invoice'][17]);
$rig->poll(17);
assertEquals('review', $rig->row(17)['state'], 'Deleted invoice with a payment: review');
assertTrue(str_contains((string) recordOf($rig, 17)->error, 'was deleted'), 'Deleted: record row says so');

$rig = new Rig();
$a = openInvoice($rig, 18);
$rig->db->models['Invoice'][18]->status = 'canceled';
$r = pollLater($rig, 18);
assertTrue($rig->row(18)['state'] === 'closed' && recordOf($rig, 18) === null && $r['state'] === 'closed', 'Canceled invoice without a payment: closed, no record row');

// Review row returns to open when the admin presses Process and the invoice is unpaid again
$rig = new Rig();
$a = openInvoice($rig, 19);
$rig->pay($a, Q_SATS, true);
$rig->db->models['Invoice'][19]->status = 'canceled';
pollLater($rig, 19);
$rig->db->models['Invoice'][19]->status = 'unpaid';
$rec = recordOf($rig, 19);
$rig->adapter->processTransaction(null, (int) $rec->id, ['source' => 'bsv-gateway'], 3);
assertEquals('paid', $rig->row(19)['state'], 'Admin Process on a review row with a payable invoice settles it');
assertEquals(1, creditsOf($rig), 'One credit');

// ---- Partial payment left for 7 days ------------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 20);
$rig->pay($a, 69_000_000, true);
pollLater($rig, 20);
$rig->advance(8 * 86400);
$rig->recheck();
assertEquals('expired', $rig->row(20)['state'], 'Partial payment after 7 days: expired');
$rec = recordOf($rig, 20);
assertTrue($rec->status === 'error' && str_contains((string) $rec->error, 'Partial Bitcoin SV (BSV) payment: received 0.69000000 BSV of 0.71428571 BSV'), 'Record row shows the partial payment');
$calls = $rig->http->count('/addresses/history/all');
$rig->advance(61);
$rig->recheck();
assertEquals($calls, $rig->http->count('/addresses/history/all'), 'Expired rows are not checked by cron');
$r = $rig->poll(20);
assertEquals('partial', $r['state'], 'A poll reopens an expired row');

// ---- Output cap ---------------------------------------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 21);
$rowId = (int) $rig->row(21)['id'];
for ($i = 0; $i < 200; $i++) {
    $rig->store->insertOutput(['bsv_invoice_id' => $rowId, 'txid' => hash('sha256', 'o' . $i), 'vout' => 0, 'sats' => 1, 'first_seen_at' => $rig->now, 'prev_check_at' => null,
        'last_seen_at' => $rig->now, 'present' => 0, 'height' => null, 'block_time' => null, 'created_at' => '', 'updated_at' => '']);
}
$rig->pay($a, Q_SATS, true);
pollLater($rig, 21);
assertEquals('review', $rig->row(21)['state'], 'More than 200 outputs: review');
assertEquals(0, creditsOf($rig), 'No credit when the cap is hit');

// ---- Slow block with the page closed (grace) ------------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 22);
$quoteAt = (int) $rig->row(22)['quote_at'];
$rig->advance(3000);
$tx = $rig->chain->addTx([[$a, Q_SATS]], null, $rig->now);
$rig->setRate(13.58);
$rig->chain->tip++;
$rig->chain->confirm($tx, $rig->chain->tip, $quoteAt + 2400);
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->recheck();
$out = array_values($rig->store->outputs)[0];
assertTrue(abs((int) $out['prev_check_at'] - $quoteAt) <= 2, 'Previous check is the baseline time, before the deadline');
assertEquals('paid', $rig->row(22)['state'], 'Cron settles a payment whose block came within the grace, at the stored quote');
assertEquals(1, creditsOf($rig), 'One credit');

// Same, through a page reload instead of cron
$rig = new Rig();
$a = openInvoice($rig, 23);
$quoteAt = (int) $rig->row(23)['quote_at'];
$rig->advance(3000);
$tx = $rig->pay($a, Q_SATS, true);
$rig->chain->confirm($tx, $rig->chain->tip, $quoteAt + 2400);
$view = $rig->pageData($rig->html(23));
assertTrue($view['state'] === 'paid' && creditsOf($rig) === 1, 'Opening the payment page again settles the invoice');

// ---- Late payment is valued at the live rate; price drop ------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 24);
pollLater($rig, 24, 1300);
$tx = $rig->pay($a, Q_SATS, true);
$r = pollLater($rig, 24);
assertEquals('paid', $r['state'], 'A late payment at an unchanged rate is paid');

$rig = new Rig();
$a = openInvoice($rig, 25);
pollLater($rig, 25, 1300);
$rig->setRate(13.0);
$rig->pay($a, Q_SATS, true);
$r = pollLater($rig, 25);
assertEquals('partial', $r['state'], 'A late payment after the price fell: partial');
$seff = (int) floor((Q_SATS / 1e8) * 13.0 * Q_SATS / 10 + 1e-6);
$due = (int) ceil(10 * (Q_SATS - $seff) / Q_SATS / 13.0 * 1e8 - 1e-6);
assertEquals(number_format($due / 1e8, 8, '.', ''), $r['due_bsv'], 'The rest is worked out at the live rate');
assertEquals(null, $r['powered_by'], 'The live rate came from BananaBlocks: no attribution');

// A late payment valued at a live CoinGecko rate while the quote came from BananaBlocks
$rig = new Rig();
$a = openInvoice($rig, 29);
assertEquals('bananablocks', $rig->row(29)['quote_source'], 'The quote came from BananaBlocks');
pollLater($rig, 29, 1300);
$rig->setRate(13.0);
$rig->bbRate = false;
$rig->pay($a, Q_SATS, true);
$r = pollLater($rig, 29);
assertTrue($r['state'] === 'partial' && $r['powered_by'] === 'coingecko', 'A live CoinGecko rate shows the attribution on the view');
assertEquals('bananablocks', $rig->row(29)['quote_source'], 'The stored quote source does not change');

$rig = new Rig();
$a = openInvoice($rig, 26);
$quoteAt = (int) $rig->row(26)['quote_at'];
$rig->advance(3000);
$tx = $rig->pay($a, Q_SATS, true);
$rig->chain->confirm($tx, $rig->chain->tip, $quoteAt + 2400);
$rig->setRate(11.0);
$r = $rig->poll(26);
assertTrue($r['state'] === 'partial' && creditsOf($rig) === 0, 'Price fell more than 15 percent: the old quote is not used, partial');

// ---- Rate sources down ------------------------------------------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 27);
$rig->rates = [];
$rig->cache->deleteItem('bsv_gateway.rate.USD');
$rig->pay($a, Q_SATS, true);
$r = pollLater($rig, 27);
assertTrue($r['state'] === 'paid', 'No rate needed for a strictly on-time payment');

$rig = new Rig();
$a = openInvoice($rig, 28);
$quoteAt = (int) $rig->row(28)['quote_at'];
$rig->advance(3000);
$tx = $rig->pay($a, Q_SATS, true);
$rig->chain->confirm($tx, $rig->chain->tip, $quoteAt + 2400);
$rig->rates = [];
$rig->cache->deleteItem('bsv_gateway.rate.USD');
$r = $rig->poll(28);
assertTrue($r['state'] === 'seen' && $r['delayed'] === true && $r['due_bsv'] !== null, 'Grace payment and no rate: seen and delayed');
assertEquals(0, creditsOf($rig), 'Not settled without a rate');
$rig->rates = ['USD' => 14.0];
$rig->cache->deleteItem('bsv_gateway.rate.fail.USD');
$r = pollLater($rig, 28);
assertEquals('paid', $r['state'], 'Settles once the rate is back');

// ---- Zero confirmations ----------------------------------------------------------------------------------------------------
$rig = new Rig(['min_confirmations' => '0']);
$a = openInvoice($rig, 29);
$rig->pay($a, Q_SATS, false);
$r = pollLater($rig, 29);
assertTrue($r['state'] === 'paid' && creditsOf($rig) === 1, 'With 0 confirmations an unconfirmed payment settles');

$rig = new Rig(['min_confirmations' => '0']);
$a = openInvoice($rig, 30);
$rig->pay($a, 50_000_000, false);
$rig->pay($a, 21_428_571, false);
$rig->setRate(14.0);
$r = pollLater($rig, 30);
assertEquals('paid', $r['state'], '0 confirmations: split payment settles');

// ---- Re-quote -----------------------------------------------------------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 31);
$r = pollLater($rig, 31, 21 * 60);
assertTrue($r['state'] === 'expired' && $r['can_requote'] === true && $r['address'] === null, 'After 15 minutes with nothing paid: expired, details hidden, requote offered');
$rig->setRate(15.0);
$r = $rig->poll(31, ['bsv_action' => 'requote']);
assertEquals('waiting', $r['state'], 'Requote gives a new waiting state');
assertEquals('0.66666667', $r['quote_bsv'], 'New quote at 15.00');
assertEquals(66_666_667, (int) $rig->row(31)['quote_sats'], 'New quote stored');
assertEquals($a, $r['address'], 'The address stays the same');
assertEquals(Payment_Adapter_Bitcoinsv_Qr::bits($r['uri']), $r['qr'], 'New QR');

$rig = new Rig();
$a = openInvoice($rig, 32);
$rig->advance(21 * 60);
$rig->poll(32);
$rig->setRate(15.0);
$view = $rig->pageData($rig->html(32));
assertEquals('0.66666667', $view['quote_bsv'], 'A full page load after the window also re-quotes');

$rig = new Rig();
$a = openInvoice($rig, 33);
$rig->pay($a, 10_000_000, true);
pollLater($rig, 33);
$rig->advance(2000);
$rig->setRate(15.0);
$rig->poll(33, ['bsv_action' => 'requote']);
$rig->html(33);
assertEquals(Q_SATS, (int) $rig->row(33)['quote_sats'], 'No re-quote once a payment is recorded');

// ---- Test mode, admin Process ------------------------------------------------------------------------------------------------------
$rig = new Rig(['xpub' => 'tpubD8eQVK4Kdxg3gHrF62jGP7dKVCoYiEB8dFSpuTawkL5YxTus5j5pf83vaKnii4bc6v2NVEy81P2gYrJczYne3QNNwMTS53p5uzDyHvnw2jm', 'test_mode' => 1]);
$rig->invoice(34);
$rig->html(34);
assertEquals('mrSeAixYDXL17YZm6VEcxn9REZ6jK8DDgL', $rig->row(34)['address'], 'Test mode uses the tpub address');
assertTrue(str_contains($rig->http->log[0]['url'], '/v1/bsv/test/'), 'Test mode calls the testnet endpoints');

$rig = new Rig();
$a = openInvoice($rig, 35);
$tx = $rig->pay($a, Q_SATS, false);
pollLater($rig, 35);
$rec = recordOf($rig, 35);
$calls = $rig->http->count('/addresses/history/all');
$rig->adapter->processTransaction(null, (int) $rec->id, ['source' => 'bsv-gateway', 'get' => []], 3);
assertEquals($calls + 1, $rig->http->count('/addresses/history/all'), 'Admin Process checks the invoice again');
assertTrue(isset($rig->db->models['Transaction'][(int) $rec->id]) && !in_array('Transaction:' . $rec->id, $rig->db->trashed, true), 'Admin Process never deletes the record row');
assertEquals('received', $rec->status, 'Still received while unconfirmed');
$rig->chain->tip++;
$rig->chain->confirm($tx, $rig->chain->tip, $rig->now);
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->advance(10);
$rig->adapter->processTransaction(null, (int) $rec->id, ['source' => 'bsv-gateway', 'get' => []], 3);
assertEquals('processed', $rec->status, 'Admin Process settles the confirmed payment');
assertEquals(1, creditsOf($rig), 'One credit');

// ---- Time of reading the xpub: an address never changes -------------------------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 36);
$other = new Payment_Adapter_Bitcoinsv(['xpub' => 'xpub68Gmy5EdvgibQVfPdqkBBCHxA5htiqg55crXYuXoQRKfDBFA1WEjWgP6LHhwBZeNK1VTsfTFUHCdrfp1bgwQ9xv5ski8PX9rL2dZXvgGDnw', 'gateway_id' => 3,
    'notify_url' => 'http://billing.test/ipn.php?gateway_id=3']);
$other->setDi($rig->di);
setPrivate($other, 'store', $rig->store);
setPrivate($other, 'clock', fn (): int => $rig->now);
$rig->invoice(37);
$other->getHtml(null, 37, false);
$rig->invoice(38);
$rig->html(38);
$other->getHtml(null, 36, false);
assertEquals($a, $rig->row(36)['address'], 'Changing the xpub does not change an issued address');
assertEquals(0, (int) $rig->row(37)['addr_index'], 'A new xpub starts at its own start index');
assertEquals(1, (int) $rig->row(38)['addr_index'], 'The old xpub continues its own counter');
