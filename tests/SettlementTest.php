<?php

declare(strict_types=1);

/**
 * Chain data, quotes, settlement and the cases that need an admin.
 * The chain, the rate sources and FOSSBilling are fakes; the gateway code runs unchanged.
 */

const Q_SATS = 71_428_572;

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

// ---- Older payments never count -----------------------------------------
$rig = new Rig();
$old1 = $rig->pay(Rig::ADDR0, Q_SATS, false);
$rig->chain->tip = 977_790;
$old2 = $rig->chain->addTx([[Rig::ADDR0, Q_SATS]], 977_790, $rig->now - 5000);
$rig->chain->tip = 977_800;
$rig->invoice(6);
$rig->html(6);
$row = $rig->row(6);
$addr6 = $row['address'];
assertTrue($addr6 !== Rig::ADDR0, 'An address with older payments is not given out');
assertEquals(977_800, (int) $row['issued_height'], 'Issued height stored');
$rig->chain->confirm($old1, 977_805, $rig->now);
$rig->chain->tip = 977_805;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$r = pollLater($rig, 6);
assertTrue($r['state'] === 'waiting' && $r['received_bsv'] === '0.00000000', 'Payments to the skipped address do not count');
$late = $rig->chain->addTx([[$addr6, Q_SATS]], 977_790, $rig->now);
$r = pollLater($rig, 6);
assertEquals('waiting', $r['state'], 'A new transaction mined at or below the issued height is ignored');
$fresh = $rig->chain->addTx([[$addr6, Q_SATS]], 977_806, $rig->now);
$rig->chain->tip = 977_806;
$r = pollLater($rig, 6);
assertEquals('paid', $r['state'], 'A new on-time payment settles');
assertEquals([$fresh . ':0'], array_map(fn ($o) => $o['txid'] . ':' . $o['vout'], array_values($rig->store->outputs)), 'Only the new payment is recorded');

// ---- Split payments and top-ups ---------------------------------------------------
$rig = new Rig();
$addr = openInvoice($rig, 7);
$a = $rig->pay($addr, 40_000_000, false);
$b = $rig->pay($addr, 31_428_572, false);
$r = pollLater($rig, 7);
assertTrue($r['state'] === 'seen' && $r['received_bsv'] === '0.71428572', 'Two unconfirmed parts: seen, received added up');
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
assertEquals('0.02428572', $r['due_bsv'], 'Shows the rest that is due');
assertEquals('0.69000000', $r['received_bsv'], 'Shows what was received');
assertEquals('bitcoin:' . $addr . '?sv&amount=0.02428572', $r['uri'], 'Wallet link asks for the rest only');
assertEquals(Payment_Adapter_Bitcoinsv_Qr::bits($r['uri']), $r['qr'], 'QR asks for the rest only');
assertEquals(0, creditsOf($rig), 'No credit for a part payment');
assertEquals((int) $rig->row(8)['quote_at'] + 900, $r['deadline'], 'The deadline stays where it was');
$rig->pay($addr, 2_428_572, true);
$r = pollLater($rig, 8);
assertTrue($r['state'] === 'paid' && creditsOf($rig) === 1, 'Top-up completes the payment');

$rig = new Rig(['underpayment_tolerance_pct' => '1']);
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
assertEquals([], $rig->invoiceService->notes, 'No note yet');
$r = pollLater($rig, 11, 61);
assertEquals(0, (int) array_values($rig->store->outputs)[0]['present'], 'A transaction that stays out of the history for 2 minutes is not counted');
assertTrue($r['state'] === 'waiting' && $r['dropped'] === true && $r['address'] !== null && $r['uri'] !== null, 'The payment details stay and the page carries the dropped flag');
$html = $rig->html(11);
assertTrue(str_contains($html, 'Your previous transaction was reverted or dropped and did not settle this invoice.') && !str_contains($html, 'id="bsv-pay-banner" class="alert alert-warning small" hidden'), 'The card shows the dropped banner above the details');
$rec = recordOf($rig, 11);
assertTrue($rec->status === 'error' && $rec->error === 'Bitcoin SV (BSV) transaction ' . $tx . ' was reverted or dropped.' && $rec->amount === '0.00', 'The transaction becomes Error with the dropped text and amount 0');
assertEquals([[11, 'Bitcoin SV (BSV) transaction reverted or dropped: 0.71428572 BSV to ' . $addr . ' (tx ' . $tx . '). Invoice remains unpaid.']], $rig->invoiceService->notes, 'The invoice gets the dropped note');
$r = pollLater($rig, 11, 901);
assertEquals('expired', $r['state'], 'Much later the page asks for a new price again');
assertEquals(0, creditsOf($rig), 'No credit');
assertEquals(1, count($rig->invoiceService->notes), 'The note is written once');
assertTrue($rig->email->sent === [] && $rig->notification->messages === [], 'No staff email and no notification');

// A dropped payment that comes back is counted again and the record goes back to received
$rig = new Rig();
$addr = openInvoice($rig, 111);
$tx = $rig->pay($addr, Q_SATS, false);
pollLater($rig, 111);
$rig->chain->drop($tx);
pollLater($rig, 111);
pollLater($rig, 111, 61);
pollLater($rig, 111, 61);
assertEquals('error', recordOf($rig, 111)->status, 'Setup: dropped');
$rig->chain->txs[$tx]['dropped'] = false;
$r = pollLater($rig, 111);
assertTrue($r['state'] === 'seen' && $r['dropped'] === false && recordOf($rig, 111)->status === 'received', 'It comes back: seen again, the record is received');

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
$tx15 = $rig->pay($a, Q_SATS, true);
$r = pollLater($rig, 15);
assertTrue($r['state'] === 'closed' && $r['msg'] === 'closed_paid', 'Paid elsewhere: customer sees "already paid"');
assertEquals('review', $rig->row(15)['state'], 'Row moves to review');
$rec = recordOf($rig, 15);
assertTrue($rec->status === 'processed' && $rec->amount === '10.00' && str_starts_with((string) $rec->note, 'The invoice was marked paid by hand before this payment was recorded, so it was not added to the client\'s balance. Check whether the client also paid another way.'), 'Invoice paid by hand: the money has its own transaction, Processed, with the by-hand note');
assertEquals(0, creditsOf($rig), 'Nothing is added to the client balance when the invoice was paid by hand');
$rig->poll(15);
$rig->advance(100);
$rig->poll(15);
assertEquals(0, creditsOf($rig), 'Still not credited');

$rig = new Rig();
$a = openInvoice($rig, 16);
$rig->pay($a, Q_SATS, true);
$rig->db->models['Invoice'][16]->status = 'canceled';
$r = pollLater($rig, 16);
assertEquals('review', $rig->row(16)['state'], 'Canceled invoice with a payment: review');
$tx16 = array_values($rig->store->outputs)[0]['txid'];
assertTrue($r['state'] === 'closed' && recordOf($rig, 16)->status === 'error' && recordOf($rig, 16)->error === 'Bitcoin SV (BSV) transaction ' . $tx16 . ' was paid while the invoice is "canceled". It was not marked paid; please review.', 'Canceled: Error transaction names the status');
assertEquals(0, creditsOf($rig), 'Canceled: nothing credited');
assertEquals('10.00', recordOf($rig, 16)->amount, 'The Error transaction carries the value that came in');

$rig = new Rig();
$a = openInvoice($rig, 17);
$rig->pay($a, Q_SATS, true);
$rig->advance(61);
unset($rig->db->models['Invoice'][17]);
$rig->poll(17);
assertEquals('review', $rig->row(17)['state'], 'Deleted invoice with a payment: review');
assertTrue(str_contains((string) recordOf($rig, 17)->error, 'while the invoice is "deleted"'), 'Deleted: record row says so');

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

// ---- Part payment at the deadline ------------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 20);
$rig->pay($a, 69_000_000, true);
$r = pollLater($rig, 20);
assertEquals('partial', $r['state'], 'Part payment inside the window: partial');
$r = pollLater($rig, 20, 1200);
assertTrue($r['state'] === 'closed' && $r['outcome'] === 'short' && $r['address'] === null && $r['uri'] === null, 'Short at the deadline: the page shows no address and carries the short outcome');
assertEquals('closed_short', $r['msg'], 'Short at the deadline: the closed text for a short payment');
$html = $rig->html(20);
assertTrue(str_contains($html, 'Price expired') && str_contains($html, 'Your previous crypto payment was below the required amount and did not settle this invoice. Contact the merchant regarding the earlier payment.') && str_contains($html, 'Txn ID: '), 'Short at the deadline: the card shows the banner text and the Txn ID line');
assertTrue($r['can_requote'] === false && $r['deadline'] === null && $r['qr'] === null, 'Short at the deadline: no new price button, no countdown, no QR');
assertEquals('review', $rig->row(20)['state'], 'The row goes to review');
assertEquals('short', $rig->row(20)['outcome'], 'The outcome is stored');
$rec = recordOf($rig, 20);
assertTrue($rec->status === 'error' && $rec->error === 'The payment page closed partly paid (0.69000000 BSV of 0.71428572 BSV arrived in your wallet). Settle it with the client.', 'The transaction becomes Error with the partly paid text');
assertEquals('9.66', $rec->amount, 'The Error transaction carries the value that came in');
assertEquals(0, creditsOf($rig), 'Nothing credited');
assertEquals('unpaid', $rig->db->models['Invoice'][20]->status, 'The invoice stays unpaid');
$out = array_values($rig->store->outputs)[0];
assertEquals([[20, 'Bitcoin SV (BSV) underpayment: received 0.69000000 BSV of 0.71428572 BSV expected to ' . $a . ' (tx ' . $out['txid'] . '). Invoice remains unpaid; no client credit was added.']], $rig->invoiceService->notes, 'The invoice gets the underpayment note');
$rig->advance(61);
$rig->recheck();
$rig->poll(20);
assertEquals(1, count($rig->invoiceService->notes), 'The note is written once');
assertTrue($rig->email->sent === [] && $rig->notification->messages === [], 'No staff email and no notification');
$rig->db->models['Invoice'][20]->status = 'unpaid';
$rig->adapter->processTransaction(null, (int) $rec->id, ['source' => 'bsv-gateway'], 3);
assertEquals('review', $rig->row(20)['state'], 'Admin Process does not reopen a short row');

// ---- An address with no payment is watched for 24 hours after the price ran out ---------------------------
$rig = new Rig();
$a = openInvoice($rig, 120);
$rig->advance(2 * 3600);
$rig->recheck();
$calls = $rig->http->count('/addresses/history/all');
assertTrue($calls > 0 && $rig->row(120)['state'] === 'open', 'Two hours after the price ran out the address is still watched');
$rig->advance(23 * 3600);
$rig->recheck();
assertEquals('expired', $rig->row(120)['state'], '24 hours after the price ran out the row expires');
$calls = $rig->http->count('/addresses/history/all');
$rig->advance(61);
$rig->recheck();
assertEquals($calls, $rig->http->count('/addresses/history/all'), 'Expired rows are not checked by cron');
$r = $rig->poll(120);
assertEquals('expired', $r['state'], 'A poll reopens an expired row');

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

// ---- A payment first seen after the price ran out is Paid late ------------------------------------------------
$late = 'Paid late: full payment arrived after the price expired. The invoice stays unpaid until you take action.';
$rig = new Rig();
$a = openInvoice($rig, 22);
$quoteAt = (int) $rig->row(22)['quote_at'];
$rig->advance(3000);
$tx = $rig->chain->addTx([[$a, Q_SATS]], null, $rig->now);
$rig->chain->tip++;
$rig->chain->confirm($tx, $rig->chain->tip, $quoteAt + 2400);
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->recheck();
$out = array_values($rig->store->outputs)[0];
assertTrue(abs((int) $out['prev_check_at'] - $quoteAt) <= 2, 'Previous check is the baseline time, before the deadline');
assertEquals('review', $rig->row(22)['state'], 'Cron: a late full payment never settles the invoice, the row goes to review');
assertEquals('late', $rig->row(22)['outcome'], 'The outcome is late');
assertEquals(0, creditsOf($rig), 'No credit');
$rec = recordOf($rig, 22);
assertTrue($rec->status === 'error' && $rec->error === $late && $rec->amount === '10.00', 'The transaction becomes Error with the Paid late text and the value that came in');
assertEquals([[22, $late]], $rig->invoiceService->notes, 'The invoice gets the same sentence as a note');
assertEquals('unpaid', $rig->db->models['Invoice'][22]->status, 'The invoice stays unpaid');
$r = $rig->poll(22);
assertTrue($r['state'] === 'closed' && $r['outcome'] === 'late' && $r['address'] === null && $r['txid'] === $tx, 'The page shows no address, carries the late outcome and the transaction id');
assertEquals('closed_late', $r['msg'], 'Paid late: the closed text for a late payment');
$html = $rig->html(22);
assertTrue(str_contains($html, 'An invoice is only valid for 15 minutes. Return to the store if you would like to resubmit a payment.') && str_contains($html, 'Txn ID: <span id="bsv-pay-txid" class="font-monospace">' . callPrivate(Payment_Adapter_Bitcoinsv::class, 'shortTxid', $tx) . '</span>'), 'Paid late: the card shows the expired text and the short Txn ID');
assertEquals("abcdefghij…uvwxyz", callPrivate(Payment_Adapter_Bitcoinsv::class, 'shortTxid', 'abcdefghijklmnopqrstuvwxyz'), 'A long transaction id shows its first 10 and last 6 characters');
assertEquals('abcdefghijklmnopqrst', callPrivate(Payment_Adapter_Bitcoinsv::class, 'shortTxid', 'abcdefghijklmnopqrst'), 'A short one shows in full');

// Same, through a page reload instead of cron
$rig = new Rig();
$a = openInvoice($rig, 23);
$rig->advance(3000);
$rig->pay($a, Q_SATS, true);
$view = $rig->pageData($rig->html(23));
assertTrue($view['state'] === 'closed' && $view['outcome'] === 'late' && creditsOf($rig) === 0, 'Opening the payment page again does not settle a late payment');

// The rate does not matter: a late payment is never valued again, however the price moved
$rig = new Rig(['underpayment_tolerance_pct' => '1']);
$a = openInvoice($rig, 24);
pollLater($rig, 24, 1300);
$rig->setRate(20.0);
$rig->pay($a, Q_SATS, true);
$r = pollLater($rig, 24);
assertTrue($r['outcome'] === 'late' && creditsOf($rig) === 0, 'A late payment is Paid late whatever the rate did');
$rig->advance(2 * 86400);
$rig->recheck();
assertEquals('review', $rig->row(24)['state'], 'No separate rule after 24 hours');

// A payment first seen within the slack after the deadline is on time
$rig = new Rig();
$a = openInvoice($rig, 25);
pollLater($rig, 25, 1150);
$rig->pay($a, Q_SATS, true);
$r = pollLater($rig, 25, 20);
assertTrue($r['state'] === 'paid' || $rig->row(25)['state'] === 'paid', 'First seen inside the 300 second slack: paid');
assertEquals(1, creditsOf($rig), 'One credit');

// A part payment in time and the rest late: short, and the late part is not added
$rig = new Rig();
$a = openInvoice($rig, 26);
$rig->pay($a, 40_000_000, true);
pollLater($rig, 26);
pollLater($rig, 26, 1300);
$rig->pay($a, 31_428_572, true);
$r = pollLater($rig, 26, 30);
assertTrue($r['outcome'] === 'short' && creditsOf($rig) === 0 && $rig->row(26)['state'] === 'review', 'The late rest does not make the payment whole');

// ---- The price is locked once a payment is seen ----------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 27);
$rig->pay($a, Q_SATS, true);
$rig->setRate(5.0);
$rig->rates = [];
$rig->cache->deleteItem('bsv_gateway.rate.USD');
$r = pollLater($rig, 27);
assertTrue($r['state'] === 'paid' && creditsOf($rig) === 1, 'The live rate is not used and not needed for a payment in time');

// ---- Rounding and minimum ------------------------------------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 28);
assertEquals(71_428_572, (int) $rig->row(28)['quote_sats'], 'The amount asked is rounded up to the next whole satoshi');
$rig = new Rig();
$a = openInvoice($rig, 128, 0.00000001);
assertEquals(1, (int) $rig->row(128)['quote_sats'], 'A tiny invoice asks for at least 1 satoshi, never a 546 satoshi minimum');
$rig = new Rig();
$a = openInvoice($rig, 129, 0.01);
assertEquals(71_429, (int) $rig->row(129)['quote_sats'], '0.01 USD asks for its own value rounded up');

// ---- Money after the invoice was paid is the client's credit ---------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 130);
$first = $rig->pay($a, Q_SATS, true);
pollLater($rig, 130);
assertEquals('paid', $rig->row(130)['state'], 'Setup: paid');
$paying = recordOf($rig, 130);
$snapshot = [$paying->status, $paying->amount, $paying->note, $paying->txn_status];
$second = $rig->pay($a, 35_714_286, true);
$rig->advance(1900);
$rig->recheck();
assertEquals([$paying->status, $paying->amount, $paying->note, $paying->txn_status], $snapshot, 'The paying transaction is never changed again');
assertEquals(2, creditsOf($rig), 'The new money is credited to the client');
assertEquals('5.00', (string) number_format((float) $rig->store->credits[1]['amount'], 2, '.', ''), 'It is credited at the value that came in');
assertEquals('Bitcoin SV (BSV) transaction ' . $second, $rig->clientService->calls[1][1], 'The balance line names the transaction');
$extra = $rig->db->models['Transaction'][(int) $rig->store->credits[1]['rel_id']];
assertTrue($extra->txn_id === $second . ':0' && $extra->status === 'processed' && $extra->amount === '5.00' && str_contains((string) $extra->note, 'kept as the client\'s credit'), 'The new money has a transaction of its own with the note');
assertEquals('paid', $rig->row(130)['state'], 'The row stays paid');
$rig->advance(1900);
$rig->recheck();
assertEquals(2, creditsOf($rig), 'Not credited twice');

// ---- The balance does not cover the invoice -------------------------------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 132);
$rig->invoiceService->payWorks = false;
$rig->pay($a, Q_SATS, true);
$r = pollLater($rig, 132);
$rec = recordOf($rig, 132);
assertTrue($rec->status === 'processed' && $rec->amount === '10.00' && str_contains((string) $rec->note, "This payment is in the client's balance, which does not cover what the invoice asks for now."), 'The transaction stays Processed with the balance note');
assertEquals(1, creditsOf($rig), 'The credit stays');
assertEquals('review', $rig->row(132)['state'], 'The row stops asking the customer to pay');

// ---- Overpayment -------------------------------------------------------------------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 133);
$tx = $rig->pay($a, 80_000_000, true);
$r = pollLater($rig, 133);
assertEquals('paid', $r['state'], 'Overpaid invoice is paid');
assertEquals([[133, 'Bitcoin SV (BSV) overpayment: received 0.80000000 BSV; expected 0.71428572 BSV to ' . $a . ' (tx ' . $tx . '). Invoice credited for the invoice total only.']], $rig->invoiceService->notes, 'The invoice gets the overpayment note');
assertEquals(1, creditsOf($rig), 'The client is credited the invoice total only');
assertTrue((float) $rig->store->credits[0]['amount'] === 10.0, 'Credit is the invoice total');
assertTrue($rig->email->sent === [] && $rig->notification->messages === [], 'No staff email and no notification');
assertTrue(count(array_filter($rig->logger->lines, fn ($l) => str_starts_with($l, 'info') && str_contains($l, 'over the amount due'))) === 1, 'An info line is logged');
assertTrue(!str_contains((string) recordOf($rig, 133)->note, 'Refund'), 'The transaction note carries no advice');

// ---- Zero confirmations ----------------------------------------------------------------------------------------------------
$rig = new Rig(['policy_speed' => 'SPEED_HIGH']);
$a = openInvoice($rig, 29);
$rig->pay($a, Q_SATS, false);
$r = pollLater($rig, 29);
assertTrue($r['state'] === 'paid' && creditsOf($rig) === 1, 'With 0 confirmations an unconfirmed payment settles');

$rig = new Rig(['policy_speed' => 'SPEED_HIGH']);
$a = openInvoice($rig, 30);
$rig->pay($a, 50_000_000, false);
$rig->pay($a, 21_428_572, false);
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
$rig = new Rig(['tpub' => 'tpubD8eQVK4Kdxg3gHrF62jGP7dKVCoYiEB8dFSpuTawkL5YxTus5j5pf83vaKnii4bc6v2NVEy81P2gYrJczYne3QNNwMTS53p5uzDyHvnw2jm', 'test_mode' => 1]);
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

// ---- Money after the invoice was paid waits for its confirmations ---------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 140);
$rig->pay($a, Q_SATS, true);
pollLater($rig, 140);
assertEquals('paid', $rig->row(140)['state'], 'Setup: paid');
$second = $rig->pay($a, 35_714_286, false);
$rig->advance(1900);
$rig->recheck();
assertEquals(1, creditsOf($rig), 'An unconfirmed second payment is not credited');
$extra = $rig->db->models['Transaction'][array_key_last($rig->db->models['Transaction'])];
assertTrue($extra->txn_id === $second . ':0' && $extra->status === 'received', 'It waits as a Received transaction');
$rig->chain->confirm($second, $rig->chain->tip + 1, $rig->now);
$rig->chain->tip++;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->advance(1900);
$rig->recheck();
assertEquals(2, creditsOf($rig), 'It is credited once it is confirmed');
assertEquals('processed', $rig->db->models['Transaction'][(int) $extra->id]->status, 'Its transaction is Processed');
assertTrue(empty($rig->row(140)['invalid_at']), 'The paid invoice is not flagged');

$rig = new Rig();
$a = openInvoice($rig, 141);
$rig->pay($a, Q_SATS, true);
pollLater($rig, 141);
$second = $rig->pay($a, 35_714_286, false);
$rig->advance(1900);
$rig->recheck();
$rig->chain->drop($second);
for ($i = 0; $i < 4; $i++) {
    $rig->advance(1900);
    $rig->recheck();
}
assertEquals(1, creditsOf($rig), 'A second payment that drops before it confirms is never credited');
assertTrue(empty($rig->row(141)['invalid_at']), 'The paid invoice is not flagged invalid by it');
assertEquals('error', $rig->db->models['Transaction'][array_key_last($rig->db->models['Transaction'])]->status, 'Its transaction is marked Error');

// ---- Low Speed counts confirmations from the chain height of the row --------------------------------------------------------
$rig = new Rig(['policy_speed' => 'SPEED_LOW']);
$a = openInvoice($rig, 142);
$rig->pay($a, Q_SATS, true);
$r = pollLater($rig, 142);
assertEquals('seen', $r['state'], 'Low Speed: one confirmation is not enough');
$rig->chain->tip += 5;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$r = pollLater($rig, 142);
assertEquals('paid', $r['state'], 'Low Speed: six confirmations settle it');

// ---- After the price ran out ---------------------------------------------------------------------------------------------------
$rig = new Rig();
$a = openInvoice($rig, 143);
$rig->pay($a, 69_000_000, true);
$r = pollLater($rig, 143);
assertEquals('partial', $r['state'], 'Part payment: partial');
$r = pollLater($rig, 143, 850);
assertTrue($r['msg'] === 'closed_short' && $r['address'] === null && $r['uri'] === null && $r['qr'] === null, 'Part payment after the deadline: no address, amount or QR');

$rig = new Rig();
$a = openInvoice($rig, 144);
$rig->pay($a, 69_000_000, true);
pollLater($rig, 144);
pollLater($rig, 144, 1200);
assertEquals('short', $rig->row(144)['outcome'], 'Setup: short');
$rest = $rig->pay($a, 2_428_572, true);
$rig->advance(1900);
$rig->recheck();
$extra = $rig->db->models['Transaction'][array_key_last($rig->db->models['Transaction'])];
assertTrue($extra->txn_id === $rest . ':0' && $extra->status === 'error', 'The rest sent after the short notice is recorded as an Error transaction');
assertEquals(0, creditsOf($rig), 'Nothing credited');
assertEquals('unpaid', $rig->db->models['Invoice'][144]->status, 'The invoice stays unpaid');

$rig = new Rig();
$a = openInvoice($rig, 145);
$rig->pay($a, Q_SATS, false);
$rig->db->models['Invoice'][145]->currency = 'EUR';
pollLater($rig, 145, 1300);
assertEquals('open', $rig->row(145)['state'], 'A changed invoice currency does not close the row as short');
