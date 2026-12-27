<?php

declare(strict_types=1);

/**
 * What happens when something goes wrong around a payment: no cron or no data service for a day, an invoice closed
 * after a first payment, PHP stopped in the middle of a check, FOSSBilling failing while it records an invoice as
 * paid, payments that leave the chain and come back, two page loads at once.
 * The money that reached an address must be counted once, or be named in a transaction, an invoice note or the log.
 */

const RC_FULL = 71_428_572; // 10 USD at 14 USD per BSV

/** The store, with a hook after each write and the charges FOSSBilling makes to the client's balance. */
class RcStore extends FakeStore
{
    public ?Closure $after = null;
    /** @var list<array{invoice: int, amount: float, credits: int}> */
    public array $charges = [];

    public function fire(string $what, array $fields = []): void
    {
        if ($this->after !== null) {
            ($this->after)($what, $fields);
        }
    }


    public function updateInvoiceRow(int $id, array $fields): void
    {
        parent::updateInvoiceRow($id, $fields);
        $this->fire('row', $fields);
    }

    public function insertOutputs(array $outputs): array
    {
        $before = parent::insertOutputs($outputs);
        if ($outputs !== []) {
            $this->fire('output', $outputs[0]);
        }

        return $before;
    }

    public function updateOutput(int $id, array $fields): void
    {
        parent::updateOutput($id, $fields);
        $this->fire('output-update', $fields);
    }

    public function markNoted(array $ids): void
    {
        parent::markNoted($ids);
        $this->fire('output-update', ['noted' => 1]);
    }
}

class RcDb extends FakeDb
{
    public ?RcStore $hooks = null;
    /** The number of the read of an invoice that fails, counted down to 0. */
    public int $loadFails = 0;
    /** The next transaction with this error text cannot be stored. */
    public string $storeFails = '';

    public function load(string $type, mixed $id): ?object
    {
        if ($type === 'Invoice' && $this->loadFails > 0 && --$this->loadFails === 0) {
            throw new RuntimeException('Lock wait timeout exceeded');
        }

        return parent::load($type, $id);
    }

    public function store(object $model): int
    {
        if ($this->storeFails !== '' && str_contains((string) ($model->error ?? ''), $this->storeFails)) {
            $this->storeFails = '';
            throw new RuntimeException('Deadlock found when trying to get lock');
        }
        $id = parent::store($model);
        $this->hooks?->fire('model');

        return $id;
    }
}

/** FOSSBilling's invoice service: an invoice is paid only when the balance of the client covers it. */
class RcInvoiceService extends FakeInvoiceService
{
    /** Called after the invoice was stored as paid, where FOSSBilling sends the email and sets up the service. */
    public ?Closure $afterPaid = null;
    /** Notes with this text cannot be written the next time. */
    public string $noteFails = '';

    public function __construct(private FakeDb $models, private RcStore $rcStore)
    {
        parent::__construct($models);
    }

    public function balance(): float
    {
        return round(array_sum(array_map('floatval', array_column($this->rcStore->credits, 'amount'))) - array_sum(array_column($this->rcStore->charges, 'amount')), 2);
    }

    public function payInvoiceWithCredits(object $invoice): bool
    {
        $this->calls[] = 'pay';
        if ($this->payThrows) {
            $this->payThrows = false;
            throw new RuntimeException('Timed out waiting to process this credit payment.');
        }
        if ($this->payWorks && $invoice->status === 'unpaid' && $this->balance() >= round((float) $invoice->total, 2)) {
            $this->rcStore->charges[] = ['invoice' => (int) $invoice->id, 'amount' => (float) $invoice->total, 'credits' => count($this->rcStore->credits)];
            $this->rcStore->fire('charge');
            $invoice->status = 'paid';
            $this->models->store($invoice);
            if ($this->afterPaid !== null) {
                ($this->afterPaid)($invoice);
            }
        }

        return true;
    }

    public function addNote(object $invoice, string $note): bool
    {
        if ($this->noteFails !== '' && str_contains($note, $this->noteFails)) {
            $this->noteFails = '';
            throw new RuntimeException('Deadlock found when trying to get lock');
        }
        $this->notes[] = [(int) $invoice->id, $note];
        $invoice->notes = ($invoice->notes ?? '') . $note . "\n";
        $this->rcStore->fire('note');

        return true;
    }
}

class RcClientService extends FakeClientService
{
    public function __construct(private RcStore $rcStore)
    {
        parent::__construct($rcStore);
    }

    public function addFunds(object $client, mixed $amount, string $description, array $data = []): bool
    {
        parent::addFunds($client, $amount, $description, $data);
        $this->rcStore->fire('credit');

        return true;
    }
}

class RcRig extends Rig
{
    private ?string $saved = null;

    public function __construct(array $config = [])
    {
        parent::__construct($config);
        $models = $this->db->models;
        $this->db = new RcDb();
        $this->db->models = $models;
        $this->di['db'] = $this->db;
        $this->store = new RcStore();
        $this->db->hooks = $this->store;
        setPrivate($this->adapter, 'store', $this->store);
        $this->clientService = new RcClientService($this->store);
        $this->invoiceService = new RcInvoiceService($this->db, $this->store);
        $this->txService = new FakeTransactionService($this->db);
    }

    /** Remembers what the database holds at this moment. */
    public function stopHere(): void
    {
        $this->saved ??= serialize([$this->store->invoices, $this->store->outputs, $this->store->credits, $this->store->charges, $this->store->nextId,
            $this->store->nextOutputId, $this->db->models, $this->db->trashed, $this->invoiceService->notes, $this->txService->created, $this->logger->lines]);
    }

    /** PHP stopped at stopHere(): nothing it did after that moment happened. False when it never got there. */
    public function stopped(): bool
    {
        $this->store->after = null;
        $this->invoiceService->afterPaid = null;
        $this->store->held = [];
        if ($this->saved === null) {
            return false;
        }
        [$this->store->invoices, $this->store->outputs, $this->store->credits, $this->store->charges, $this->store->nextId,
            $this->store->nextOutputId, $this->db->models, $this->db->trashed, $this->invoiceService->notes, $this->txService->created, $this->logger->lines] = unserialize($this->saved);
        $this->saved = null;

        return true;
    }

    /** Opens the payment page of a new invoice and returns its address. */
    public function open(int $id, float $total = 10.0): string
    {
        $this->invoice($id, $total, ['approved' => 1]);
        $this->html($id);

        return $this->row($id)['address'];
    }

    /** Cron passes, one each $step seconds. FOSSBilling's own cron pays invoices from the client's balance first. */
    public function cron(int $passes = 1, int $step = 61): void
    {
        for ($i = 0; $i < $passes; $i++) {
            $this->advance($step);
            foreach ($this->db->models['Invoice'] ?? [] as $invoice) {
                if ($invoice->status === 'unpaid' && !empty($invoice->approved) && $this->invoiceService->payWorks) {
                    $this->invoiceService->payInvoiceWithCredits($invoice);
                }
            }
            $this->recheck();
        }
    }

    public function mine(string $txid): void
    {
        $this->chain->txs[$txid]['dropped'] = false;
        $this->chain->tip++;
        $this->chain->confirm($txid, $this->chain->tip, $this->now);
        $this->cache->deleteItem('bsv_gateway.tip.main');
    }

    /** Every place where FOSSBilling shows this transaction id to the merchant. */
    public function told(string $txid): string
    {
        $out = [];
        foreach ($this->db->models['Transaction'] ?? [] as $t) {
            if (str_contains((string) json_encode($t), $txid)) {
                $out[] = $t->status . ' ' . ($t->amount ?? '-') . ' ' . ($t->error ?? '') . ' ' . ($t->note ?? '');
            }
        }
        foreach ($this->invoiceService->notes as [, $note]) {
            if (str_contains($note, $txid)) {
                $out[] = $note;
            }
        }
        foreach ($this->logger->lines as $line) {
            if (str_contains($line, $txid)) {
                $out[] = $line;
            }
        }

        return implode("\n", $out);
    }

    /** How many notes of the invoices have this text. */
    public function noted(string $text): int
    {
        return count(array_filter($this->invoiceService->notes, static fn (array $n): bool => str_contains($n[1], $text)));
    }

    public function transaction(string $txid): ?object
    {
        foreach ($this->db->models['Transaction'] ?? [] as $t) {
            if ($t->txn_id === $txid . ':0') {
                return $t;
            }
        }

        return null;
    }

    public function status(int $id): string
    {
        return (string) $this->db->models['Invoice'][$id]->status;
    }

    public function credited(): float
    {
        return round(array_sum(array_map('floatval', array_column($this->store->credits, 'amount'))), 2);
    }

    /** @return list<string> */
    public function notes(int $id): array
    {
        return array_values(array_map(static fn (array $n): string => $n[1], array_filter($this->invoiceService->notes, static fn (array $n): bool => $n[0] === $id)));
    }
}

// ==== A day without cron or without data services ==================================================================

$rig = new RcRig();
$a = $rig->open(1);
$rig->cron(1, 300);
$rig->advance(300);
$tx = $rig->pay($a, RC_FULL, true);
$rig->advance(26 * 3600);
$rig->cron(3);
assertEquals('paid', $rig->status(1), 'No cron for 26 hours, payment made in time: the invoice is paid when cron runs again');

$rig = new RcRig();
$a = $rig->open(2);
$rig->cron(1, 300);
$rig->advance(300);
$tx = $rig->pay($a, RC_FULL, true);
$rig->chain->fail = ['history' => array_fill(0, 5000, ['mode' => '503'])];
$rig->http->route('GET', 'bitails', static fn (): array => [503, '']);
$rig->cron(26 * 12, 300);
$rig->chain->fail = [];
$rig->cron(5, 300);
assertEquals('paid', $rig->status(2), 'No data service for 26 hours, payment made in time: the invoice is paid when they answer again');

$rig = new RcRig();
$a = $rig->open(3);
$rig->cron(1, 1000);
$rig->advance(2 * 3600);
$tx = $rig->pay($a, RC_FULL, true);
$rig->advance(26 * 3600);
$rig->cron(3);
assertTrue($rig->told($tx) !== '' && $rig->status(3) === 'unpaid', 'No cron for 26 hours, payment made late: the merchant is told and the invoice stays unpaid');

$rig = new RcRig();
$a = $rig->open(4);
$rig->db->models['Invoice'][4]->status = 'canceled';
$rig->cron(1);
$rig->advance(2 * 3600);
$tx = $rig->pay($a, RC_FULL, true);
$rig->advance(26 * 3600);
$rig->cron(3);
assertTrue(str_contains($rig->told($tx), 'was paid while the invoice is "canceled"'), 'No cron for 26 hours, payment for a canceled invoice: the merchant is told');
$calls = $rig->http->count('/addresses/history/all');
$rig->cron(5, 86400);
$rig->cron(5, 1801);
assertEquals($calls, $rig->http->count('/addresses/history/all'), 'After a check later than the end of its watch, the address is left alone');

$rig = new RcRig();
$a = $rig->open(5);
$rig->advance(26 * 3600);
$rig->cron(1);
$calls = $rig->http->count('/addresses/history/all');
$rig->cron(5, 86400);
assertTrue($rig->row(5)['state'] === 'expired' && $rig->http->count('/addresses/history/all') === $calls, 'No cron for 26 hours and no payment: one last check, then the address is left alone');

foreach ([true, false] as $opened) {
    $rig = new RcRig();
    $a = $rig->open(6);
    $tx = $rig->pay($a, RC_FULL, false);
    $rig->cron(2);
    $rig->mine($tx);
    $rig->chain->fail = ['history' => array_fill(0, 5000, ['mode' => '503'])];
    $rig->http->route('GET', 'bitails', static fn (): array => [503, '']);
    $rig->cron(295, 300);
    if ($opened) {
        $rig->html(6);
    }
    $rig->chain->fail = [];
    $rig->cron(10, 1801);
    assertEquals('paid', $rig->status(6), 'Seen in time, mined while no data service answered for a day, ' . ($opened ? 'the payment page was opened meanwhile' : 'nobody opened the page') . ': the invoice is paid');
}

$rig = new RcRig();
$a = $rig->open(7);
unset($rig->db->models['Invoice'][7]);
$rig->cron(1);
$end = (int) $rig->row(7)['watch_until'];
$rig->advance($end - $rig->now - 1500);
$rig->recheck();
$rig->advance(1);
$tx = $rig->pay($a, RC_FULL, true);
$rig->store->invoices[(int) $rig->row(7)['id']]['next_check_at'] = $end - 1300;
$rig->advance($end - 1300 - $rig->now);
$rig->chain->failNext('txs_omit', 'x', 1);
$rig->recheck();
$rig->cron(10, 1801);
assertTrue(str_contains($rig->told($tx), 'while the invoice is "deleted"'), 'The last check of the watch gets an incomplete answer: the address is checked again and the payment is reported');

// ==== An invoice closed after a first payment =======================================================================

foreach (['canceled', 'paid', 'refunded', 'deleted'] as $n => $how) {
    $rig = new RcRig();
    $id = 10 + $n;
    $a = $rig->open($id);
    $first = $rig->pay($a, 20_000_000, true);
    $rig->cron(1);
    if ($how === 'deleted') {
        unset($rig->db->models['Invoice'][$id]);
    } else {
        $rig->db->models['Invoice'][$id]->status = $how;
    }
    $rig->cron(1);
    assertTrue($rig->told($first) !== '', "Part payment, then the invoice is {$how}: the payment is reported");
    $second = $rig->pay($a, RC_FULL - 20_000_000, true);
    $rig->cron(48, 1801);
    assertTrue($rig->told($second) !== '', "Part payment, invoice {$how}, then the rest: the merchant is told about the second payment");
    assertEquals(0.0, $rig->credited(), "Part payment, invoice {$how}: nothing is credited");
}

$rig = new RcRig();
$a = $rig->open(20);
$rig->db->models['Invoice'][20]->status = 'canceled';
$rig->cron(1);
$first = $rig->pay($a, 20_000_000, true);
$rig->cron(1, 1801);
$second = $rig->pay($a, 20_000_000, true);
$rig->cron(40, 1801);
assertTrue($rig->told($first) !== '' && $rig->told($second) !== '', 'Canceled, then two payments an hour apart: the merchant is told about both');

$rig = new RcRig();
$a = $rig->open(21);
$rig->invoiceService->payWorks = false;
$rig->pay($a, RC_FULL, true);
$rig->cron(1);
$second = $rig->pay($a, 20_000_000, true);
$rig->cron(40, 1801);
assertTrue($rig->told($second) !== '' && $rig->credited() === 10.0, 'Credited, but the balance does not cover the invoice, then a second payment: the merchant is told and the payment is credited once');

$rig = new RcRig();
$a = $rig->open(22);
$rig->pay($a, RC_FULL, true);
$rig->cron(1);
$second = $rig->pay($a, RC_FULL, false);
$rig->cron(1, 1801);
unset($rig->db->models['Invoice'][22]);
$rig->mine($second);
$rig->cron(20, 1801);
assertTrue($rig->transaction($second)->status === 'error' && str_contains((string) $rig->transaction($second)->error, 'while the invoice is "deleted"'), 'A second payment still unconfirmed when the invoice is deleted: its transaction does not stay Received');

// ==== A payment page that could not show an address =================================================================

$rig = new RcRig();
$rig->invoice(30);
$rig->chain->fail = ['history' => array_fill(0, 40, ['mode' => '503'])];
$bitails = static fn (): array => [503, ''];
$rig->http->route('GET', 'bitails', $bitails);
$page = $rig->pageData($rig->html(30));
assertTrue($page['state'] === 'not_ready' && $page['poll'] !== '' && $page['retry_in'] > 0, 'No data service when the page opens: the open page asks again by itself');
$token = (string) ($page['poll_body']['token'] ?? '-');
$r = $rig->adapter->pageStatus(30, $token, '');
assertTrue(($r['state'] ?? '') === 'not_ready' && ($r['retry_in'] ?? 0) > 0, 'Still no data service: the page goes on asking');
$rig->chain->fail = [];
$rig->advance(400);
$r = $rig->adapter->pageStatus(30, $token, '');
assertTrue(($r['state'] ?? '') === 'waiting' && ($r['address'] ?? null) !== null && ($r['due_bsv'] ?? null) !== null && ($r['qr'] ?? null) !== null, 'The data services answer again: the open page gets the address, the amount and the QR code');
$rig->advance(61);
$r = $rig->adapter->pageStatus(30, $token, '');
assertTrue(($r['state'] ?? '') === 'waiting' && $r['address'] === $rig->row(30)['address'], 'The same page keeps getting the status after that');
assertEquals(['stale' => true], $rig->adapter->pageStatus(31, $token, ''), 'The token of a page belongs to its invoice');
$rig->invoice(32);
assertEquals(['stale' => true], $rig->adapter->pageStatus(32, 'x', ''), 'An invoice without an address answers only with its own token');
assertTrue($rig->row(32) === null, 'A wrong token gives out no address');

$rig = new RcRig();
$rig->invoice(33);
$rig->store->busy['fb:bsv:alloc:' . callPrivate($rig->adapter, 'xpubFingerprint')] = true;
assertTrue($rig->pageData($rig->html(33))['poll'] !== '', 'The next address is being chosen for another invoice: the open page asks again by itself');

// ==== A dropped payment =============================================================================================

$dropped = static function (int $id): array {
    $rig = new RcRig();
    $a = $rig->open($id);
    $tx = $rig->pay($a, RC_FULL, false);
    $rig->cron(1);
    $rig->chain->drop($tx);
    $rig->cron(3);

    return [$rig, $a, $tx];
};

[$rig, $a, $tx] = $dropped(40);
$page = $rig->pageData($rig->html(40));
assertTrue($page['state'] === 'waiting' && $page['address'] === $a && $page['dropped'] === true, 'Dropped inside the 15 minutes: the customer can still pay to the same address');
$rig->advance(1000);
$page = $rig->pageData($rig->html(40));
assertTrue($page['state'] === 'waiting' && $page['address'] !== null && $page['address'] !== $a && $page['due_bsv'] !== null, 'Dropped and the price ran out: the payment page gives a new address and a new price');
$again = $rig->pageData($rig->html(40));
assertEquals($page['address'], $again['address'], 'The next page load shows the same new address');
$b = $page['address'] ?? $a;
$rig->pay($b, RC_FULL, true);
$rig->cron(1);
assertTrue($rig->status(40) === 'paid' && $rig->credited() === 10.0, 'A payment to the new address pays the invoice');
$rig->mine($tx);
$rig->cron(3, 1801);
assertTrue($rig->credited() === 20.0 && $rig->transaction($tx)->status === 'processed' && str_contains((string) $rig->transaction($tx)->note, 'kept as the client\'s credit'), 'The dropped payment comes back after that: it is the client\'s credit');
$rig->cron(5, 1801);
assertEquals(20.0, $rig->credited(), 'It is credited once');

[$rig, $a, $tx] = $dropped(41);
$rig->advance(1000);
$rig->html(41);
$rig->mine($tx);
$rig->cron(3);
assertTrue($rig->status(41) === 'paid' && $rig->credited() === 10.0 && $rig->transaction($tx)->status === 'processed', 'The dropped payment comes back before the new address is paid: it pays the invoice at its own price');
assertEquals('closed', $rig->row(41)['state'], 'The new address is then closed');
$tx2 = $rig->pay($rig->row(41)['address'], RC_FULL, true);
$rig->cron(3, 1801);
assertTrue($rig->credited() === 20.0 && str_contains((string) $rig->transaction($tx2)->note, 'kept as the client\'s credit'), 'A payment to the new address after that is the client\'s credit');

foreach (['paid', 'canceled'] as $n => $how) {
    [$rig, $a, $tx] = $dropped(43 + $n);
    $rig->db->models['Invoice'][43 + $n]->status = $how;
    $rig->cron(1);
    $rig->mine($tx);
    $rig->cron(40, 1801);
    $record = $rig->transaction($tx);
    assertTrue($record->txn_status !== 'dropped' && $record->amount === '10.00', "Dropped, invoice {$how}, then the payment comes back: its transaction says that the money is there");
}

$rig = new RcRig();
$a = $rig->open(46);
$rig->cron(1, 1000);
$tx = $rig->pay($a, RC_FULL, false);
$rig->cron(1);
$rig->chain->drop($tx);
$rig->cron(3, 1801);
assertTrue($rig->transaction($tx)->amount === '0.00' && $rig->transaction($tx)->txn_status === 'dropped', 'A late payment is dropped: its transaction says so');
$rig->mine($tx);
$rig->cron(20, 1801);
assertTrue($rig->transaction($tx)->txn_status !== 'dropped' && $rig->transaction($tx)->amount === '10.00' && str_contains((string) $rig->transaction($tx)->error, 'Paid late'), 'It comes back: its transaction says Paid late again, with the amount');

$rig = new RcRig();
$a = $rig->open(47);
$rig->cron(1, 1000);
$first = $rig->pay($a, RC_FULL, true);
$rig->cron(1);
$second = $rig->pay($a, 20_000_000, false);
$rig->cron(1, 1801);
$rig->chain->drop($second);
$rig->cron(4, 1801);
$record = $rig->transaction($first);
assertTrue($record->amount === '10.00' && str_contains((string) $record->error, 'Paid late') && str_contains((string) $record->note, $first), 'A second payment is dropped: the transaction of the first payment keeps its amount and its text');
assertTrue($rig->transaction($second)->txn_status === 'dropped' && $rig->transaction($second)->amount === '0.00', 'The transaction of the second payment says that it was dropped');

$rig = new RcRig();
$a = $rig->open(48);
$first = $rig->pay($a, 20_000_000, true);
$second = $rig->pay($a, 10_000_000, false);
$rig->cron(1);
$rig->cron(1, 1000);
assertEquals('short', $rig->row(48)['outcome'], 'Two payments that are short at the end of the price');
$rig->chain->drop($second);
$rig->cron(3, 1801);
$record = $rig->db->models['Transaction'][(int) $rig->row(48)['fb_transaction_id']];
assertTrue($record->amount === '2.80' && str_contains((string) $record->note, $first) && !str_contains((string) $record->note, $second), 'One of the two is dropped: the transaction keeps the other one, with its amount');
$rig->mine($second);
$rig->cron(3, 1801);
assertEquals(4.2, round(array_sum(array_map(static fn (object $t): float => (float) ($t->amount ?? 0), $rig->db->models['Transaction'])), 2), 'It comes back: the transactions add up to both payments again');

// ==== Two page loads of a new invoice at once =======================================================================

/** GET_LOCK with owners: each fiber is one PHP request. Waiting for a busy lock lets the other request go on. */
class RcTwoStore extends FakeStore
{
    /** @var array<string, array{0: string, 1: int}> */
    public array $owner = [];
    public ?Fiber $other = null;
    /** The first request stops once right after it read the payments of an address, and goes on when the second one stored a payment. */
    public bool $stopAfterRead = false;

    public function listOutputs(int $rowId): array
    {
        $list = parent::listOutputs($rowId);
        if ($this->stopAfterRead && Fiber::getCurrent() !== null) {
            $this->stopAfterRead = false;
            Fiber::suspend();
        }

        return $list;
    }

    public function insertOutputs(array $outputs): array
    {
        $before = parent::insertOutputs($outputs);
        if (Fiber::getCurrent() === null && $this->other !== null && $this->other->isSuspended()) {
            $this->other->resume();
        }

        return $before;
    }

    private function me(): string
    {
        return Fiber::getCurrent() === null ? 'second' : 'first';
    }

    public function lock(string $name, int $timeout): bool
    {
        if (isset($this->owner[$name]) && $this->owner[$name][0] !== $this->me()) {
            while ($timeout > 0 && $this->other !== null && !$this->other->isTerminated() && isset($this->owner[$name])) {
                $this->other->resume();
            }
            if (isset($this->owner[$name])) {
                return false;
            }
        }
        $this->owner[$name] = [$this->me(), ($this->owner[$name][1] ?? 0) + 1];

        return true;
    }

    public function unlock(string $name): void
    {
        if (isset($this->owner[$name]) && --$this->owner[$name][1] <= 0) {
            unset($this->owner[$name]);
        }
    }
}

foreach (['/addresses/history/all' => 'chooses the address', '/chain/info' => 'reads the chain height', 'coingecko.com' => 'reads the price'] as $at => $what) {
    $rig = new Rig();
    $store = new RcTwoStore();
    $rig->store = $store;
    setPrivate($rig->adapter, 'store', $store);
    $rig->invoice(50);
    $second = new Payment_Adapter_Bitcoinsv(['xpub' => Rig::XPUB, 'gateway_id' => 3, 'notify_url' => 'http://billing.test/ipn.php?gateway_id=3']);
    $second->setDi($rig->di);
    setPrivate($second, 'store', $store);
    setPrivate($second, 'clock', static fn (): int => $rig->now);
    setPrivate($second, 'sleeper', static function () use ($rig): void {
        $rig->advance(1);
    });
    foreach ($rig->http->routes as $i => [, $contains, $handler]) {
        if ($contains === $at) {
            $rig->http->routes[$i][2] = static function (string $url, array $o) use ($handler) {
                if (Fiber::getCurrent() !== null) {
                    Fiber::suspend();
                }

                return $handler($url, $o);
            };
        }
    }
    $one = '';
    $store->other = new Fiber(static function () use ($rig, &$one): void {
        $one = $rig->html(50);
    });
    $store->other->start();
    $two = $rig->pageData($second->getHtml(null, 50, false));
    while (!$store->other->isTerminated()) {
        $store->other->resume();
    }
    $one = $rig->pageData($one);
    assertTrue(count($store->invoices) === 1 && $one['address'] !== null && $two['address'] === $one['address'] && $two['state'] === 'waiting', "The page is opened a second time while the first load {$what}: both show the same address");
}

// A customer opens the payment page at the moment the cron ends the watch of the address, and the money is there.
$rig = new Rig();
$store = new RcTwoStore();
$rig->store = $store;
setPrivate($rig->adapter, 'store', $store);
$rig->invoice(51);
$rig->html(51);
$a = $rig->row(51)['address'];
$rig->advance(88000);
$rig->recheck();
$rig->advance(61);
$store->stopAfterRead = true;
$store->other = new Fiber(static fn () => $rig->recheck());
$store->other->start();
$tx = $rig->pay($a, RC_FULL, true);
$rig->advance(61);
$rig->html(51);
while (!$store->other->isTerminated()) {
    $store->other->resume();
}
$recorded = static fn (): bool => array_filter($rig->db->models['Transaction'] ?? [], static fn (object $t): bool => str_contains((string) $t->txn_id, $tx) && $t->status === 'error') !== [];
assertTrue($store->outputs === [] || $recorded(), 'The cron ends the watch of an address while the page finds a payment there: the payment does not stay without a record');
$rig->poll(51);
assertTrue($recorded() && $rig->row(51)['state'] === 'review', 'The open page asks again and the payment is recorded');

// ==== The time of a check ===========================================================================================

$rig = new RcRig();
$a1 = $rig->open(60);
$rig->advance(100);
$a2 = $rig->open(61);
$deadline = (int) $rig->row(61)['quote_at'] + 900;
$rig->advance(700);
$rig->pay($a1, RC_FULL, true);
$rig->advance(170);
$asked = 0;
$rig->invoiceService->afterPaid = static function () use ($rig, $a2, &$asked): void {
    if ($asked === 0) {
        $asked = $rig->now;
        $rig->advance(10);
        $rig->pay($a2, RC_FULL, true);
        $rig->advance(60);
    }
};
$rig->recheck();
assertTrue($rig->status(60) === 'paid' && $asked > 0 && $asked < $deadline && $rig->now > $deadline, 'FOSSBilling takes a minute to record the first invoice; the second one is paid in that minute, before its price ran out');
assertTrue((int) $rig->row(61)['last_check_ok_at'] <= $asked, 'The time of a check is the time the chain was asked');
$rig->cron(1);
assertEquals('paid', $rig->status(61), 'The second invoice is paid, not recorded as paid late');

// ==== PHP stops, or FOSSBilling fails, in the middle ================================================================

/** The invoice is settled as it should be, whatever happened before. */
$settled = static function (RcRig $rig, int $id, array $txids, float $credit, string $case): void {
    $row = $rig->row($id);
    $main = $rig->db->models['Transaction'][(int) $row['fb_transaction_id']] ?? null;
    $text = implode("\n", array_map(static fn (object $t): string => ($t->error ?? '') . "\n" . ($t->note ?? ''), $rig->db->models['Transaction'] ?? [])) . "\n" . implode("\n", $rig->notes($id));
    $problems = array_keys(array_filter([
        'invoice ' . $rig->status($id) => $rig->status($id) !== 'paid',
        'row ' . $row['state'] => $row['state'] !== 'paid',
        'credited ' . $rig->credited() . ' instead of ' . $credit => $rig->credited() !== $credit,
        'transaction ' . ($main->status ?? 'missing') . ' ' . ($main->amount ?? '-') => $main === null || $main->status !== 'processed' || $main->amount !== '10.00' || !empty($main->error),
        'marked paid by hand' => str_contains($text, 'by hand'),
        'a payment is not named' => array_filter($txids, static fn (string $t): bool => $rig->told($t) === '') !== [],
        'two overpayment notes' => count(array_filter($rig->notes($id), static fn (string $n): bool => str_contains($n, 'overpayment'))) > 1,
        'the paying money is called extra money' => $credit === 10.0 && str_contains($text, 'already paid'),
    ]));
    assertTrue($problems === [], $case . ($problems === [] ? '' : ' (' . implode(', ', $problems) . ')'));
};

$cases = [
    'one payment' => [[RC_FULL], 10.0],
    'two part payments' => [[40_000_000, RC_FULL - 40_000_000], 10.0],
    'two part payments and too much' => [[40_000_000, RC_FULL - 20_000_000], 10.0],
];
foreach ($cases as $name => [$parts, $credit]) {
    // PHP stops after each write in turn, from the first write of the check to the last one.
    $failed = [];
    for ($stop = 1; $stop < 80; $stop++) {
        $rig = new RcRig();
        $a = $rig->open(70);
        $txids = array_map(static fn (int $sats): string => $rig->pay($a, $sats, true), $parts);
        $writes = 0;
        $rig->store->after = static function () use ($rig, $stop, &$writes): void {
            if (++$writes === $stop) {
                $rig->stopHere();
            }
        };
        $rig->advance(61);
        $rig->recheck();
        if (!$rig->stopped()) {
            break;
        }
        $rig->cron(4);
        $rig->cron(4, 1801);
        ob_start();
        $before = $GLOBALS['bsv_test'];
        $settled($rig, 70, $txids, $credit, 'x');
        $bad = $GLOBALS['bsv_test']['failed'] > $before['failed'];
        $GLOBALS['bsv_test'] = $before;
        $line = trim((string) ob_get_clean());
        if ($bad) {
            $failed[] = 'write ' . $stop . $line;
        }
    }
    assertTrue($failed === [] && $stop > 8, "PHP stops after any one of the writes of a check that pays an invoice, {$name}: paid and credited once" . ($failed === [] ? '' : ' (' . count($failed) . ' of ' . ($stop - 1) . ' stops: ' . str_replace('[FAIL] x', ' ', implode('; ', array_slice($failed, 0, 3))) . ')'));

    $rig = new RcRig();
    $a = $rig->open(71);
    $txids = array_map(static fn (int $sats): string => $rig->pay($a, $sats, true), $parts);
    $rig->invoiceService->afterPaid = static function (): void {
        throw new TypeError('A service could not be set up');
    };
    $rig->advance(61);
    $rig->recheck();
    $rig->invoiceService->afterPaid = null;
    $rig->cron(3);
    $settled($rig, 71, $txids, $credit, "FOSSBilling fails right after it recorded the invoice as paid, {$name}: paid and credited once");

    $rig = new RcRig();
    $a = $rig->open(72);
    $txids = array_map(static fn (int $sats): string => $rig->pay($a, $sats, true), $parts);
    $rig->invoiceService->payThrows = true;
    $rig->advance(61);
    $rig->recheck();
    $rig->cron(4);
    $settled($rig, 72, $txids, $credit, "FOSSBilling cannot take the money from the balance once and its own cron does it later, {$name}: paid and credited once");
}

$rig = new RcRig();
$a = $rig->open(73);
$tx = $rig->pay($a, RC_FULL, true);
$rig->invoiceService->payThrows = true;
$rig->advance(61);
$rig->recheck();
assertTrue($rig->credited() === 10.0 && $rig->status(73) === 'unpaid', 'Credited, but FOSSBilling could not pay the invoice from the balance');
$rig->db->models['Invoice'][73]->status = 'canceled';
$rig->cron(3);
$record = $rig->transaction($tx);
assertTrue($rig->credited() === 10.0 && $record->status === 'processed' && $record->amount === '10.00' && str_contains((string) $record->note, 'in the client\'s balance') && str_contains((string) $record->note, 'canceled'), 'Then the invoice is canceled: the transaction says that the money is in the client\'s balance');

$rig = new RcRig();
$a = $rig->open(74);
$first = $rig->pay($a, 40_000_000, true);
$second = $rig->pay($a, RC_FULL - 40_000_000, true);
$rig->invoiceService->payThrows = true;
$rig->advance(61);
$rig->recheck();
$rig->db->models['Invoice'][74]->status = 'paid';
$rig->cron(3);
assertTrue($rig->credited() === 10.0 && $rig->transaction($first)->status === 'processed' && str_contains((string) $rig->transaction($first)->note, 'kept as the client\'s credit') && !str_contains($rig->told($first), 'not added to the client'), 'Credited, then the merchant marks the invoice paid by hand: the transaction says that the money is the client\'s credit, and nothing is credited twice');

foreach ([
    ['late', 1801, 'a late payment'], ['canceled', 1801, 'a payment for a canceled invoice'], ['after', 1801, 'a second payment of a paid invoice'], ['short', 1801, 'a payment after a short one'],
    ['late', 94000, 'a late payment after a day'], ['canceled', 94000, 'a payment for a canceled invoice after a day'], ['after', 94000, 'a second payment of a paid invoice after a day'], ['short', 94000, 'a payment after a short one after a day'],
] as [$kind, $gap, $what]) {
    $failed = [];
    for ($stop = 1; $stop < 80; $stop++) {
        $rig = new RcRig();
        $a = $rig->open(80);
        if ($kind === 'after') {
            $rig->pay($a, RC_FULL, true);
            $rig->cron(1);
        } elseif ($kind === 'short') {
            $rig->pay($a, 20_000_000, true);
            $rig->cron(1);
            $rig->cron(1, 1000);
        } elseif ($kind === 'late') {
            $rig->cron(1, 1000);
        } else {
            $rig->db->models['Invoice'][80]->status = 'canceled';
            $rig->cron(1);
        }
        $tx = $rig->pay($a, 30_000_000, true);
        $writes = 0;
        $rig->store->after = static function () use ($rig, $stop, &$writes): void {
            if (++$writes === $stop) {
                $rig->stopHere();
            }
        };
        $rig->advance($gap);
        $rig->recheck();
        if (!$rig->stopped()) {
            break;
        }
        $rig->cron(4, 1801);
        $record = $rig->transaction($tx);
        $notes = array_count_values($rig->notes(80));
        if ($record === null || $record->status !== ($kind === 'after' ? 'processed' : 'error') || $record->amount !== '4.20' || ($notes !== [] && max($notes) > 1)
            || $rig->credited() !== ($kind === 'after' ? 14.2 : 0.0)) {
            $failed[] = $stop . ($record === null ? ' nothing' : ' ' . $record->status . ' ' . ($record->amount ?? '-')) . ' credited ' . $rig->credited() . ($notes !== [] && max($notes) > 1 ? ' repeated note' : '');
        }
    }
    assertTrue($failed === [] && $stop > 4, "PHP stops after any one of the writes of a check that finds {$what}: recorded once, with its amount" . ($failed === [] ? '' : ' (' . count($failed) . ' of ' . ($stop - 1) . ': ' . implode('; ', array_slice($failed, 0, 4)) . ')'));
}

// PHP stops while it records that a payment left the chain, and the payment is on the chain again at the next check.
foreach (['open' => 'an open invoice', 'late' => 'an invoice that was paid late', 'canceled' => 'a canceled invoice', 'paid' => 'an invoice it paid'] as $kind => $what) {
    $failed = [];
    for ($stop = 1; $stop < 80; $stop++) {
        $rig = new RcRig();
        $a = $rig->open(86);
        if ($kind === 'late') {
            $rig->cron(1, 1000);
        } elseif ($kind === 'canceled') {
            $rig->db->models['Invoice'][86]->status = 'canceled';
            $rig->cron(1);
        }
        $tx = $rig->pay($a, $kind === 'open' ? 30_000_000 : RC_FULL, $kind === 'paid');
        $rig->cron(1, $kind === 'canceled' ? 1801 : 61);
        $rig->chain->drop($tx);
        $rig->cron(1, $kind === 'open' ? 61 : 1801);
        $writes = 0;
        $rig->store->after = static function () use ($rig, $stop, &$writes): void {
            if (++$writes === $stop) {
                $rig->stopHere();
            }
        };
        $rig->advance($kind === 'open' ? 130 : 1801);
        $rig->recheck();
        $dropped = str_contains(implode(' ', $rig->notes(86)), $kind === 'paid' ? 'no longer on the chain' : 'reverted or dropped');
        if (!$rig->stopped()) {
            break;
        }
        $rig->chain->txs[$tx]['dropped'] = false;
        $rig->cron(3, $kind === 'open' ? 61 : 1801);
        $record = $rig->transaction($tx);
        $said = implode("\n", $rig->notes(86));
        $bad = str_contains($said, 'no longer on the chain') || str_contains($said, 'dropped');
        $good = $kind === 'open' ? 'dropped' : 'Payment valid again'; // an open invoice is checked again, and its next note says how it ended
        if (!$dropped || $record === null || str_contains((string) $record->error, 'dropped') || $record->amount === '0.00' || str_contains((string) $record->note, 'Do not deliver')
            || $rig->db->findOne('Transaction', 'txn_id = :ref', [':ref' => $tx . ':invalid']) !== null || ($bad && !str_contains($said, $good))) {
            $failed[] = $stop . ' ' . ($record->status ?? 'nothing') . ' ' . ($record->amount ?? '-') . ' ' . substr((string) ($record->error ?? ''), -30);
        }
    }
    assertTrue($failed === [] && $stop > 3, "PHP stops after any one of the writes of a check that finds that the payment of {$what} is gone, then it is back: nothing says that it is still gone" . ($failed === [] ? '' : ' (' . count($failed) . ' of ' . ($stop - 1) . ': ' . implode('; ', array_slice($failed, 0, 4)) . ')'));
}

foreach (['late' => 'a late payment', 'after' => 'a second payment of a paid invoice'] as $kind => $what) {
    $rig = new RcRig();
    $a = $rig->open(81);
    if ($kind === 'after') {
        $rig->pay($a, RC_FULL, true);
        $rig->cron(1);
    } else {
        $rig->cron(1, 1000);
    }
    $tx = $rig->pay($a, RC_FULL, true);
    $good = $rig->txService;
    $rig->txService = new class($rig->db) extends FakeTransactionService {
        public function create(array $data): int
        {
            throw new RuntimeException('Lock wait timeout exceeded');
        }
    };
    $rig->cron(1, 1801);
    $rig->txService = $good;
    $rig->cron(5, 1801);
    assertTrue($rig->transaction($tx) !== null && $rig->transaction($tx)->amount === '10.00', "The transaction of {$what} cannot be written once: it is written by a later check");
}

$rig = new RcRig();
$a1 = $rig->open(82);
$a2 = $rig->open(83);
$rig->pay($a1, RC_FULL, true);
$rig->pay($a2, RC_FULL, true);
$rig->db->models['Invoice'][82]->currency = [];
set_error_handler(static function (int $no, string $text): never {
    throw new RuntimeException($text);
});
try {
    $rig->cron(1);
} catch (RuntimeException) {
}
restore_error_handler();
assertEquals('paid', $rig->status(83), 'A check that fails for one invoice does not stop the checks of the others');

// FOSSBilling's cron pays an invoice from the client's balance, and the client pays its address as well.
$rig = new RcRig();
$a = $rig->open(84);
$rig->db->models['Invoice'][84]->status = 'paid';
$rig->store->charges[] = ['invoice' => 84, 'amount' => 10.0, 'credits' => 0];
$tx = $rig->pay($a, RC_FULL, true);
$rig->cron(3, 1801);
$t = $rig->transaction($tx);
assertTrue($t !== null && $t->status === 'processed' && !str_contains((string) $t->note, 'by hand') && $rig->credited() === 10.0, 'Money for an invoice that was paid from the balance is added to the balance, and is not called paid by hand');

// Two payments found by one check: the one with the smaller id has no confirmation yet and did not pay the invoice.
$rig = new RcRig();
$a = $rig->open(85);
$first = $rig->pay($a, RC_FULL, true);
do {
    $second = $rig->pay($a, 10_000_000, false);
    if ($second > $first) {
        $rig->chain->drop($second);
    }
} while ($second > $first);
$rig->cron(1);
$main = $rig->transaction($first);
assertTrue($main !== null && $main->status === 'processed' && $main->amount === '10.00' && str_contains((string) $main->note, $first), 'A payment without confirmations, recorded in the same second, does not change the transaction that paid the invoice');
$own = $rig->transaction($second);
assertTrue($own !== null && $main !== null && (int) $own->id !== (int) $main->id && $own->status === 'received', 'That payment has a transaction of its own');
assertTrue(str_contains((string) ($rig->clientService->calls[0][1] ?? ''), $first), 'The balance entry names the payment that paid the invoice');
$rig->chain->confirm($second, ++$rig->chain->tip, $rig->now);
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->cron(3, 1801);
assertTrue($rig->transaction($second)?->status === 'processed' && $rig->transaction($second)->amount === '1.40' && $rig->credited() === 11.4, 'It is added to the balance once it is confirmed');

// ==== What a customer reads after a late or an unconfirmed payment ==================================================

$rig = new RcRig();
$a = $rig->open(90);
$rig->cron(1, 1000);
$tx = $rig->pay($a, RC_FULL, true);
$rig->advance(30);
$r = $rig->poll(90);
$page = $rig->pageData($rig->html(90));
$body = $page['labels'][$page['msg'] . '_detail'];
assertTrue($r['msg'] === 'closed_late' && $page['labels']['closed_late'] === 'Invoice Expired' && !str_contains($body, 'resubmit') && str_contains($body, 'fully paid after expiration. Please contact us'), 'Paid late: the page says that the payment arrived and to contact the store, not to pay again');

$rig = new RcRig();
$a = $rig->open(91);
$rig->pay($a, 20_000_000, true);
$rig->cron(1);
$rig->cron(1, 1300);
$rig->pay($a, RC_FULL - 20_000_000, true);
$rig->cron(1, 1801);
$page = $rig->pageData($rig->html(91));
assertTrue($page['msg'] === 'closed_late' && !str_contains($page['labels'][$page['msg'] . '_detail'], 'resubmit'), 'Short, then the rest after the price ran out: the page does not ask to pay again');

$rig = new RcRig();
$a = $rig->open(92);
$rig->pay($a, RC_FULL, false);
$rig->cron(1);
$rig->cron(2, 88000);
$page = $rig->pageData($rig->html(92));
$body = $page['labels'][$page['msg'] . '_detail'];
assertTrue($rig->row(92)['outcome'] === 'unconfirmed' && $page['labels'][$page['msg']] === 'Invoice Expired' && !str_contains($body, 'resubmit') && str_contains($body, 'Your payment did not confirm in time. Please contact us.'), 'Not confirmed in time: the page says so and to contact the store, not to pay again');

// ==== Several small payments =======================================================================================

$rig = new RcRig();
$a = $rig->open(93);
$one = $rig->pay($a, 20_000_000, true);
$rig->cron(1);
$two = $rig->pay($a, 30_000_000, true);
$rig->cron(1);
$rig->cron(1, 1200);
$rig->cron(3, 1801);
$notes = $rig->notes(93);
assertTrue(count($notes) === 1 && str_contains($notes[0], 'received 0.50000000 BSV of 0.71428572 BSV') && str_contains($notes[0], $one) && str_contains($notes[0], $two), 'Two partial payments that stay short: one invoice note with the total and both transactions');
assertTrue(count($rig->db->models['Transaction']) === 1 && str_contains((string) $rig->transaction($one)->note, $two . ':0 30000000 sats'), 'Two partial payments that stay short: one FOSSBilling transaction that names both');

foreach ([[94, 'late', 1000, 2_000_000], [95, 'short', 0, 1_000_000]] as [$id, $outcome, $wait, $sats]) {
    $rig = new RcRig();
    $a = $rig->open($id);
    if ($wait > 0) {
        $rig->cron(1, $wait);
    }
    $many = [];
    for ($i = 0; $i < 60; $i++) {
        $many[] = $rig->pay($a, $sats, true);
    }
    $rig->cron(3);
    $rig->cron(1, 1200);
    $rig->cron(4, 1801);
    $times = static fn (string $tx): int => count(array_filter($rig->db->models['Transaction'], static fn (object $t): bool => str_contains((string) $t->note, $tx)));
    assertTrue($rig->row($id)['outcome'] === $outcome && array_filter($many, static fn (string $tx): bool => $times($tx) < 1) === [], 'Sixty small payments (' . $outcome . '): a FOSSBilling transaction names each one');
    assertTrue(max(array_map('strlen', $rig->notes($id))) < 3000, 'Sixty small payments (' . $outcome . '): no invoice note grows without a limit');
}

assertTrue(str_ends_with(callPrivate($rig->adapter, 'txidList', array_map(static fn (string $tx): array => ['txid' => $tx], $many)), $many[39] . ' and 20 more'), 'Sixty transactions: the invoice note lists forty and says how many more there are');

$rig = new RcRig();
$a = $rig->open(96);
$one = $rig->pay($a, 40_000_000, true);
$rig->cron(1);
$two = $rig->pay($a, 60_000_000, true);
$rig->cron(3);
$notes = $rig->notes(96);
assertTrue($rig->status(96) === 'paid' && count($notes) === 1 && str_contains($notes[0], 'overpayment') && str_contains($notes[0], '(tx ' . $one . ', ' . $two . ')'), 'Two payments, more than the amount: the overpayment note names both');

// ==== What the merchant reads when FOSSBilling could not finish ====================================================

$rig = new RcRig();
$a = $rig->open(97);
$rig->invoiceService->payWorks = false;
$tx = $rig->pay($a, RC_FULL, true);
$rig->invoiceService->payThrows = true;
$rig->cron(1);
$rig->db->models['Invoice'][97]->status = 'canceled';
$rig->cron(2);
$record = $rig->transaction($tx);
assertTrue($rig->credited() === 10.0 && $record->status === 'processed' && str_ends_with((string) $record->note, 'This payment is in the client\'s balance. The invoice is "canceled". It was not marked paid; please review.'), 'Credited, then the invoice was canceled before it was paid: the transaction says so');

$rig = new RcRig();
$a = $rig->open(98);
$rig->pay($a, RC_FULL, true);
$rig->invoiceService->afterPaid = static function (): void {
    throw new RuntimeException('The server module did not answer.');
};
$rig->cron(2);
assertTrue($rig->status(98) === 'paid' && $rig->credited() === 10.0 && array_filter($rig->logger->lines, static fn (string $l): bool => str_contains($l, 'payment settled invoice #98, then an error occurred: The server module did not answer.')) !== [], 'The invoice is paid and the setup of the service fails: one credit, and the log says what failed');

// ==== More bad moments =============================================================================================

// The first check after 24 hours cannot read everything it needs
foreach (['SPEED_LOWMEDIUM' => 2, 'SPEED_LOW' => 6] as $speed => $needed) {
    $rig = new RcRig(['policy_speed' => $speed]);
    $a = $rig->open(100);
    $tx = $rig->pay($a, RC_FULL);
    $rig->cron(1);
    $rig->mine($tx);
    $rig->chain->tip += 150;
    $rig->cache->deleteItem('bsv_gateway.tip.main');
    $rig->chain->failNext('chain', '503', 9);
    $rig->http->route('GET', 'bitails', static fn (): array => [503, '']);
    $rig->cron(1, 86400 + 1000);
    assertEquals('open', $rig->row(100)['state'], $needed . ' confirmations, and the chain height cannot be read after 24 hours: nothing is decided');
    $rig->chain->fail = [];
    $rig->cron(2, 400);
    assertEquals('paid', $rig->status(100), $needed . ' confirmations: with the chain height the payment has them, and the invoice is paid');
}

$rig = new RcRig();
$a = $rig->open(101);
$tx = $rig->pay($a, RC_FULL);
$rig->cron(1);
$rig->mine($tx);
$rig->chain->failNext('txs_omit', 'x', 1);
$rig->cron(1, 86400 + 1000);
assertEquals('open', $rig->row(101)['state'], 'The history names a block, but the transaction cannot be read after 24 hours: nothing is decided');
$rig->cron(2, 400);
assertEquals('paid', $rig->status(101), 'The transaction can be read again: the invoice is paid');

$rig = new RcRig();
$txids = [];
for ($i = 110; $i < 130; $i++) {
    $a = $rig->open($i);
    foreach ($i === 115 ? [40_000_000, RC_FULL - 40_000_000] : [RC_FULL] as $sats) {
        $txids[] = $rig->pay($a, $sats);
    }
    $rig->advance(20);
    $rig->poll($i);
}
$rig->cron(3, 400);
assertEquals(21, count(array_filter($rig->store->outputs, static fn (array $o): bool => $o['height'] === null)), '20 invoices with 21 payments, all seen without a confirmation');
array_map([$rig, 'mine'], $txids);
$rig->cron(1, 86400 + 1000);
$rig->cron(3, 400);
assertEquals(20, count(array_filter(range(110, 129), static fn (int $id): bool => $rig->status($id) === 'paid')), 'No cron for a day, then more transactions to read than fit in one check: every invoice is paid');

// One transaction with two outputs to the address
$sql = new class {
    public array $statements = [];
    /** Statements with this value fail. */
    public string $fails = '';

    public function executeStatement(string $sql, array $params): int
    {
        $this->statements[] = [$sql, $params];
        if ($this->fails !== '' && in_array($this->fails, $params, true)) {
            throw new RuntimeException('Duplicate entry');
        }

        return 1;
    }

    public function fetchOne(string $sql, array $params): mixed
    {
        return 7;
    }
};
$di = new Pimple\Container();
$di['dbal'] = $sql;
$store = new Payment_Adapter_Bitcoinsv_Store($di);
$two = [['bsv_invoice_id' => 1, 'txid' => 'aa', 'vout' => 0, 'sats' => 5], ['bsv_invoice_id' => 1, 'txid' => 'aa', 'vout' => 3, 'sats' => 6]];
assertTrue($store->insertOutputs($two) === [] && count($sql->statements) === 1 && count($sql->statements[0][1]) === 8 && substr_count($sql->statements[0][0], '(:') === 2,
    'Two outputs of one transaction are stored with one statement: PHP cannot stop between them');
$sql->fails = 'aa';
assertEquals(['aa:0', 'aa:3'], $store->insertOutputs($two), 'Outputs that are recorded already are named, and not recorded again');
assertEquals([], $store->insertOutputs([]), 'A transaction without a new output needs no statement');

$rig = new RcRig();
$a = $rig->open(130);
$rig->chain->addTx([[$a, 35_714_286], [$a, 35_714_286]], ++$rig->chain->tip, $rig->now);
$rig->store->after = static function (string $what) use ($rig): void {
    if ($what === 'output') {
        $rig->stopHere();
    }
};
$rig->cron(1);
assertTrue($rig->stopped() && count($rig->store->outputs) === 2, 'PHP stops right after a payment with two outputs was stored');
$rig->cron(20, 400);
assertTrue($rig->status(130) === 'paid' && $rig->credited() === 10.0, 'The next check pays the invoice with both outputs');

// The cron retires an address while its payment page sets a new price
$rig = new RcRig();
$a = $rig->open(131);
$rig->cron(1, 86400 + 1200);
$rig->cron(1);
assertEquals('expired', $rig->row(131)['state'], 'An address whose 24 hours are over');
$rig->http->route('GET', 'coingecko.com', static function () use ($rig): array {
    $rig->store->invoices[(int) $rig->row(131)['id']]['state'] = 'expired';

    return [200, '{"bitcoin-cash-sv":{"usd":15.0}}'];
});
$rig->setRate(15.0);
$page = $rig->pageData($rig->html(131));
assertTrue($page['address'] === $a && $rig->row(131)['state'] === 'open', 'The cron retires an address while its page gets a new price: the address is watched');
$rig->pay($a, (int) $rig->row(131)['quote_sats'], true);
$rig->cron(2);
assertEquals('paid', $rig->status(131), 'Its payment is found with the page closed');

$rig = new RcRig();
$a = $rig->open(132);
$rig->advance(1000);
$rig->store->after = static function (string $what, array $fields) use ($rig): void {
    if (($fields['last_check_ok_at'] ?? 0) === $rig->now) {
        // Another request finds a payment right after the check of this one, before the page sets a new price.
        $rig->store->after = null;
        $rig->db->models['Invoice'][132]->status = 'canceled';
    }
};
$price = $rig->row(132)['quote_at'];
$rig->html(132);
assertEquals($price, $rig->row(132)['quote_at'], 'The invoice is canceled while its page is made: no new price is set');

// Two partial payments in time: one is dropped around the deadline and comes back
$rig = new RcRig();
$a = $rig->open(133);
$rig->pay($a, 40_000_000, true);
$tx = $rig->pay($a, RC_FULL - 40_000_000);
$rig->cron(1);
$rig->chain->drop($tx);
$rig->cron(1, 700);
$rig->cron(1, 150);
$rig->cron(1, 200);
assertEquals('short', $rig->row(133)['outcome'], 'One of two partial payments is gone when the price runs out: short');
$rig->mine($tx);
$rig->cron(4, 1801);
assertTrue($rig->status(133) === 'paid' && $rig->credited() === 10.0 && !str_contains($rig->told($tx), 'Paid late'), 'It is back, and both were made in time: the invoice is paid once and nothing says late');

// The merchant opens an invoice again that was canceled with two payments on it
$rig = new RcRig();
$a = $rig->open(134);
$rig->pay($a, RC_FULL, true);
$tx = $rig->pay($a, RC_FULL);
$rig->db->models['Invoice'][134]->status = 'canceled';
$rig->cron(1);
$rig->db->models['Invoice'][134]->status = 'unpaid';
$rig->adapter->processTransaction(null, (int) $rig->row(134)['fb_transaction_id'], [], 3);
$rig->mine($tx);
$rig->cron(4, 1801);
assertTrue($rig->status(134) === 'paid' && $rig->credited() === 20.0 && $rig->transaction($tx)->status === 'processed', 'Canceled and opened again: one payment pays the invoice, and the other one is added to the client\'s balance');

// An address that was never ready is closed and opened again
$rig = new RcRig();
$rig->invoice(135, 10.0, ['approved' => 1]);
$rig->chain->failNext('chain', '503', 9);
$rig->http->route('GET', 'bitails', static fn (): array => [503, '']);
$rig->html(135);
assertEquals('new', $rig->row(135)['state'], 'The chain height cannot be read: the address is not ready');
$rig->db->models['Invoice'][135]->status = 'canceled';
$rig->advance(400);
$rig->poll(135);
$rig->chain->fail = [];
$rig->db->models['Invoice'][135]->status = 'unpaid';
$rig->cgRate = $rig->bbRate = false;
$rig->cache->items = [];
$rig->advance(400);
$rig->poll(135);
assertTrue($rig->row(135)['issued_at'] !== null, 'An address that was never ready is read first when its invoice can be paid again');
$rig->cron(2, 86400);
$calls = $rig->http->count('/addresses/history/all');
$rig->cron(3, 86400);
assertEquals($calls, $rig->http->count('/addresses/history/all'), 'Without a payment it is not asked for without end');

// An invoice changes while a long cron run records its second payment
$rig = new RcRig();
$a = $rig->open(136);
$rig->pay($a, RC_FULL, true);
$rig->cron(1);
$tx = $rig->pay($a, 9_000_000, true);
$rig->store->after = static function (string $what) use ($rig): void {
    if ($what === 'output') {
        $rig->db->models['Invoice'][136] = clone $rig->db->models['Invoice'][136];
        $rig->db->models['Invoice'][136]->status = 'refunded';
    }
};
$rig->cron(1, 1900);
$rig->store->after = null;
assertTrue($rig->credited() === 10.0 && str_contains($rig->told($tx), 'was paid while the invoice is "refunded"'), 'Refunded while the cron runs: the second payment is reported and not added to the balance');

$rig = new RcRig();
$a = $rig->open(137);
$rig->pay($a, RC_FULL, true);
$rig->cron(1);
$tx = $rig->pay($a, 9_000_000, true);
$rig->store->after = static function (string $what) use ($rig): void {
    if ($what === 'credit') {
        $rig->stopHere();
    }
};
$rig->cron(1, 1900);
assertTrue($rig->stopped() && $rig->credited() === 11.26, 'PHP stops right after a second payment was added to the balance');
$rig->db->models['Invoice'][137]->status = 'refunded';
$rig->cron(3, 1801);
assertTrue($rig->credited() === 11.26 && $rig->transaction($tx)->status === 'processed' && (float) $rig->transaction($tx)->amount === 1.26, 'The invoice is refunded before the next check: the transaction says that the money is in the balance');

// One check fails, the others go on
$rig = new RcRig();
$a = $rig->open(138);
$b = $rig->open(139);
$tx = $rig->pay($a, RC_FULL, true);
$rig->pay($b, RC_FULL, true);
$failed = false;
$rig->store->after = static function (string $what) use (&$failed, $rig): void {
    if ($what === 'output' && !$failed) {
        $failed = true;
        throw new RuntimeException('Deadlock found when trying to get lock');
    }
};
$rig->cron(1);
assertTrue($failed && $rig->status(139) === 'paid', 'The check of one invoice fails: the other one is paid');
$rig->cron(3, 400);
assertEquals('paid', $rig->status(138), 'The next check pays the first one too');

$rig = new RcRig();
$a = $rig->open(140);
$b = $rig->open(141);
$tx = $rig->pay($a, 9_000_000);
$rig->cron(1);
$rig->pay($b, RC_FULL, true);
$failed = false;
$rig->store->after = static function (string $what) use (&$failed): void {
    if ($what === 'output-update' && !$failed) {
        $failed = true;
        throw new RuntimeException('Deadlock found when trying to get lock');
    }
};
try {
    $rig->cron(1);
} catch (RuntimeException) {
}
assertTrue($failed && $rig->status(141) === 'paid', 'The history of one invoice cannot be stored: the other one is paid');

// PHP stops right after a payment that was too much is in the client's balance, and the invoice changes
foreach (['canceled', 'paid'] as $to) {
    $rig = new RcRig();
    $a = $rig->open(150);
    $rig->pay($a, 2 * RC_FULL, true);
    $rig->store->after = static function (string $what) use ($rig): void {
        if ($what === 'credit') {
            $rig->stopHere();
        }
    };
    $rig->cron(1);
    $rig->invoiceService->payWorks = false;
    assertTrue($rig->stopped() && $rig->credited() === 10.0, 'PHP stops right after the credit of a payment that was too much');
    $rig->db->models['Invoice'][150]->status = $to;
    $rig->cron(2);
    assertTrue(str_contains(implode("\n", $rig->notes(150)), 'overpayment: received 1.42857144 BSV'), 'The invoice is then ' . $to . ': its note still says how much came in');
}

// A payment that is dropped after the price ran out
$rig = new RcRig();
$a = $rig->open(151);
$rig->cron(1, 1000);
$tx = $rig->pay($a, RC_FULL);
$rig->cron(1, 1801);
assertEquals('late', $rig->row(151)['outcome'], 'A full payment after the price ran out');
$rig->chain->drop($tx);
$rig->cron(2, 1801);
assertTrue($rig->poll(151)['msg'] !== 'closed_late', 'It is dropped: the open page no longer says that the invoice was fully paid');
$page = $rig->pageData($rig->html(151));
assertTrue($page['state'] === 'waiting' && $page['address'] !== $a && $page['dropped'] === true, 'The page gives a new address and a new price, and says that the payment was dropped');
$rig->pay($page['address'], (int) $rig->row(151)['quote_sats'], true);
$rig->cron(2);
assertTrue($rig->status(151) === 'paid' && $rig->credited() === 10.0, 'A payment to the new address pays the invoice');
$rig->mine($tx);
$rig->cron(2, 1801);
assertTrue($rig->credited() === 20.0 && $rig->transaction($tx)->status === 'processed', 'The first payment is back: it is added to the client\'s balance');

$rig = new RcRig();
$a = $rig->open(152);
$tx = $rig->pay($a, RC_FULL);
$rig->cron(1);
$rig->chain->drop($tx);
$rig->cron(3, 200);
$rig->advance(900);
$page = $rig->pageData($rig->html(152));
assertTrue($page['address'] !== $a && $page['dropped'] === true, 'A payment made in time is dropped and the price ran out: the page with the new address says so');
$rig->chain->txs[$tx]['dropped'] = false;
$rig->cron(1, 400);
$rig->store->invoices[(int) $rig->row(152)['id']]['quote_at'] = $rig->now;
assertEquals(false, $rig->pageData($rig->html(152))['dropped'], 'The payment is back: nothing says dropped any more');

$rig = new RcRig();
$a = $rig->open(153);
$rig->pay($a, 30_000_000, true);
$rig->cron(1);
$rig->cron(1, 1000);
$tx = $rig->pay($a, RC_FULL);
$rig->cron(2, 1801);
$rig->chain->drop($tx);
$rig->cron(2, 1801);
$main = $rig->db->models['Transaction'][(int) $rig->row(153)['fb_transaction_id']];
assertTrue($rig->row(153)['outcome'] === 'short' && !str_contains($main->error, 'Paid late') && (float) $main->amount === 4.2, 'The late part of a payment is dropped: the transaction no longer says that the full payment arrived');
$rig->mine($tx);
$rig->cron(2, 1801);
assertEquals('late', $rig->row(153)['outcome'], 'It is back: paid late');

// Money for an invoice that was marked paid by hand
$rig = new RcRig();
$a = $rig->open(154);
$rig->db->models['Invoice'][154]->status = 'paid';
$tx = $rig->pay($a, RC_FULL);
$rig->cron(2, 400);
assertEquals('received', $rig->transaction($tx)->status, 'A payment for an invoice marked paid by hand waits for its confirmation');
$rig->chain->drop($tx);
$rig->cron(2, 1801);
assertEquals('error', $rig->transaction($tx)->status, 'It is dropped: its transaction says so');
$rig->mine($tx);
$rig->cron(2, 1801);
assertTrue($rig->transaction($tx)->status === 'processed' && str_contains($rig->transaction($tx)->note, 'marked paid by hand') && $rig->credited() === 0.0, 'It is back and confirmed: recorded, and not added to the client\'s balance');

// A second payment is in the balance and leaves the chain
$rig = new RcRig();
$a = $rig->open(155);
$rig->pay($a, RC_FULL, true);
$rig->cron(1);
$tx = $rig->pay($a, 9_000_000, true);
$rig->cron(1, 1801);
$rig->chain->drop($tx);
$rig->http->route('GET', '/tx/', static fn (): array => [404, '']);
$rig->cron(3, 1801);
assertTrue($rig->transaction($tx)->status === 'processed' && str_contains(implode("\n", $rig->logger->lines), 'payment for invoice #155 is invalid: transaction ' . $tx . ' is no longer on the chain.'), 'A second payment in the balance leaves the chain: the log says so');

// A payment leaves the chain and PHP stops while its transaction is written
$rig = new RcRig();
$a = $rig->open(160);
$tx = $rig->pay($a, RC_FULL, true);
$rig->cron(1);
$rig->chain->drop($tx);
$rig->http->route('GET', '/tx/', static fn (): array => [404, '']);
$rig->cron(2, 1801);
$record = $rig->db->findOne('Transaction', 'txn_id = :ref', [':ref' => $tx . ':invalid']);
[$record->status, $record->txn_status, $record->error, $record->amount] = ['received', null, null, null];
$rig->store->updateInvoiceRow((int) array_key_first($rig->store->invoices), ['invalid_at' => null]);
$rig->store->updateOutput((int) array_key_first($rig->store->outputs), ['present' => 1]);
$rig->cron(1, 1801);
assertTrue($record->status === 'error' && $record->amount === '0.00' && str_contains((string) $record->error, 'left the chain'), 'A check that stopped while it recorded an invalid payment is finished by the next one');

// PHP goes on with the code of the earlier version for a while after the update
$rig = new RcRig();
$a = $rig->open(156);
$rig->pay($a, 35_714_286, true);
$rig->cron(1);
$rig->pay($a, 35_714_286, true);
$rig->cron(1);
foreach (array_keys($rig->store->outputs) as $id) {
    $rig->store->updateOutput($id, ['counted' => 0, 'noted' => 2]);
}
$rig->cron(3, 1801);
assertTrue($rig->status(156) === 'paid' && $rig->credited() === 10.0 && count($rig->db->models['Transaction']) === 1, 'Two payments that the earlier version recorded after the update are not credited again');

$rig = new RcRig();
$a = $rig->open(157);
$tx = $rig->pay($a, 30_000_000, true);
$rig->cron(1);
$rig->store->updateOutput((int) array_key_first($rig->store->outputs), ['noted' => 2]);
$rig->db->models['Invoice'][157]->status = 'canceled';
$rig->cron(2);
assertTrue(str_contains($rig->told($tx), 'was paid while the invoice is "canceled"'), 'A payment that the earlier version stored for an open invoice is judged by the next check');

// This version stored the payments of an open invoice, then the earlier version settled it: it doesn't write which payments it counted
foreach ([158 => 'paid', 159 => 'open'] as $id => $state) {
    $rig = new RcRig();
    $a = $rig->open($id);
    $rig->pay($a, 35_714_286, true);
    $rig->cron(1);
    $rig->pay($a, 35_714_286, true);
    $rig->cron(1);
    foreach (array_keys($rig->store->outputs) as $o) {
        $rig->store->updateOutput($o, ['counted' => 0, 'noted' => 0]);
    }
    if ($state === 'open') {
        $rig->store->updateInvoiceRow((int) array_key_first($rig->store->invoices), ['state' => 'open', 'watch_until' => null, 'next_check_at' => 0]);
    }
    $late = $rig->pay($a, 7_142_857, true);
    $rig->cron(3, 1801);
    assertTrue($rig->status($id) === 'paid' && $rig->credited() === 11.0 && count($rig->db->models['Transaction']) === 2 && str_contains((string) $rig->transaction($late)->note, "kept as the client's credit"), 'Payments that the earlier version counted are not credited again, and a later one is (' . $state . ')');
}

// The database cannot write one note
$rig = new RcRig(['policy_speed' => 'SPEED_LOW']);
$a = $rig->open(161);
$tx = $rig->pay($a, 30_000_000, true);
$rig->cron(1);
$rig->chain->drop($tx);
$rig->invoiceService->noteFails = 'reverted or dropped';
$rig->cron(3, 200);
assertTrue($rig->invoiceService->noteFails === '' && $rig->noted('reverted or dropped: 0.30000000 BSV') === 1, 'A payment in a block is dropped and its note cannot be written: the next check writes it');

$rig = new RcRig();
$a = $rig->open(162);
$rig->db->models['Invoice'][162]->status = 'canceled';
$rig->cron(1);
$tx = $rig->pay($a, RC_FULL, true);
$rig->cron(1, 1801);
$rig->chain->drop($tx);
$rig->invoiceService->noteFails = 'reverted or dropped';
$rig->cron(4, 1801);
assertTrue($rig->invoiceService->noteFails === '' && $rig->noted('reverted or dropped: 0.71428572 BSV') === 1, 'The same for a payment of a canceled invoice');

$rig = new RcRig(['policy_speed' => 'SPEED_LOW']);
$a = $rig->open(163);
$tx = $rig->pay($a, RC_FULL, true);
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->cron(1);
$tx = $rig->pay($a, 9_000_000, true);
$rig->cron(1, 1801);
$rig->chain->drop($tx);
$rig->http->route('GET', '/tx/', static fn (): array => [404, '']);
$rig->cron(1, 1801);
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->invoiceService->noteFails = 'reverted or dropped';
$rig->cron(1, 1801);
assertTrue($rig->status(163) === 'paid' && $rig->invoiceService->noteFails === '' && $rig->credited() === 10.0, 'A second payment is dropped and its note cannot be written: it is not added to the client\'s balance');
$rig->cron(2, 1801);
assertTrue($rig->noted('reverted or dropped: 0.09000000 BSV') === 1 && $rig->transaction($tx)->amount === '0.00' && $rig->credited() === 10.0, 'The next check writes it');

// The database cannot read the invoice once
for ($n = 1, $made = 0; $n <= 12; $n++) {
    foreach (['unpaid', 'canceled'] as $status) {
        $rig = new RcRig();
        $a = $rig->open(168);
        $tx = $rig->pay($a, RC_FULL, true);
        $rig->db->models['Invoice'][168]->status = $status;
        $rig->db->loadFails = $n;
        $rig->cron(1);
        $failed = $rig->db->loadFails === 0;
        $rig->db->loadFails = 0;
        $rig->cron(3, 1801);
        $made += $failed ? 1 : 0;
        $good = $status === 'unpaid'
            ? $rig->status(168) === 'paid' && $rig->credited() === 10.0 && $rig->invoiceService->notes === []
            : $rig->credited() === 0.0 && str_contains($rig->told($tx), 'was paid while the invoice is "canceled"');
        if ($failed && (!$good || count($rig->db->models['Transaction']) !== 1 || str_contains($rig->told($tx), 'deleted'))) {
            assertTrue(false, 'Read ' . $n . ' of the ' . $status . ' invoice fails: ' . $rig->told($tx));
        }
    }
}
assertTrue($made >= 6, 'An invoice that cannot be read once is not taken for a deleted one (' . $made . ' reads)');

// An invoice that closed short is now paid late, and its transaction cannot be written once
$rig = new RcRig();
$a = $rig->open(169);
$rig->pay($a, 30_000_000, true);
$rig->cron(1);
$rig->cron(1, 1000);
$tx = $rig->pay($a, RC_FULL, true);
$rig->db->storeFails = 'Paid late';
$rig->cron(1, 1801);
assertTrue($rig->db->storeFails === '' && $rig->row(169)['outcome'] === 'short' && $rig->transaction($tx) === null && $rig->noted($tx) === 0, 'A payment makes the full amount late, and that cannot be written: nothing else is recorded');
$rig->cron(1, 1801);
assertTrue($rig->row(169)['outcome'] === 'late' && $rig->noted('Paid late') === 1 && str_contains((string) $rig->transaction($tx)->error, 'Paid late'), 'The next check records it as paid late');

// The last check of an address, and the note cannot be written
$rig = new RcRig();
$a = $rig->open(164);
$tx = $rig->pay($a, RC_FULL, true);
$rig->cron(1);
$rig->cron(1, 80000);
$rig->chain->drop($tx);
$rig->http->route('GET', '/tx/', static fn (): array => [404, '']);
$rig->cron(1, 9000);
$rig->cron(1, 1801);
$rig->chain->txs[$tx]['dropped'] = false;
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->invoiceService->noteFails = 'Payment valid again';
$rig->cron(1, 1801);
assertTrue($rig->noted('Payment invalid') === 1 && $rig->invoiceService->noteFails === '' && $rig->noted('Payment valid again') === 0, 'A payment is back at the last check, and the note cannot be written');
$rig->cron(3, 1801);
assertTrue($rig->noted('Payment valid again') === 1 && $rig->row(164)['invalid_at'] === null && $rig->db->findOne('Transaction', 'txn_id = :ref', [':ref' => $tx . ':invalid']) === null, 'The check is made again and writes it');

// A payment leaves the chain more than once
$rig = new RcRig();
$a = $rig->open(165);
$tx = $rig->pay($a, RC_FULL, true);
$rig->cron(1);
foreach ([1, 2] as $time) {
    $rig->chain->drop($tx);
    $rig->http->route('GET', '/tx/', static fn (): array => [404, '']);
    $rig->cron(2, 1801);
    assertEquals($time, $rig->noted('Payment invalid: transaction ' . $tx), 'The payment of a paid invoice leaves the chain: a note each time (' . $time . ')');
    $rig->mine($tx);
    $rig->cron(2, 1801);
    assertEquals($time, $rig->noted('Payment valid again: transaction ' . $tx), 'It is back: a note each time (' . $time . ')');
}

$rig = new RcRig();
$a = $rig->open(166);
$rig->db->models['Invoice'][166]->status = 'canceled';
$rig->cron(1);
$tx = $rig->pay($a, RC_FULL, true);
$rig->cron(1, 1801);
foreach ([1, 2] as $time) {
    $rig->chain->drop($tx);
    $rig->cron(2, 1801);
    assertEquals($time, $rig->noted('reverted or dropped: 0.71428572 BSV'), 'The payment of a canceled invoice is dropped: a note each time (' . $time . ')');
    $rig->mine($tx);
    $rig->cron(2, 1801);
    assertEquals($time, $rig->noted('Payment valid again: transaction ' . $tx), 'It is back: a note each time (' . $time . ')');
}

// A payment that is no longer listed gets no more confirmations
$rig = new RcRig();
$a = $rig->open(167);
$tx = $rig->pay($a, RC_FULL, true);
$rig->cron(1);
$rig->chain->drop($tx);
$rig->http->route('GET', '/tx/', static fn (): array => [404, '']);
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->cron(3, 1801);
assertEquals(1, $rig->noted('Payment invalid: transaction ' . $tx), 'A payment leaves the chain while the chain grows by 6 blocks: the merchant is told');

$rig = new RcRig(['policy_speed' => 'SPEED_LOW']);
$a = $rig->open(170);
$tx = $rig->pay($a, RC_FULL, true);
$rig->cron(1);
$rig->chain->drop($tx);
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->cron(1);
assertTrue($rig->status(170) === 'unpaid' && $rig->credited() === 0.0, 'A payment with 1 of 6 confirmations leaves the chain while the chain grows by 6 blocks: it does not pay the invoice');
$rig->cron(2, 200);
assertTrue($rig->credited() === 0.0 && $rig->noted('reverted or dropped') === 1, 'It is recorded as dropped');

$rig = new RcRig();
$a = $rig->open(171);
$tx = $rig->pay($a, 30_000_000, true);
$rig->cron(1);
$rig->chain->drop($tx);
$rest = $rig->pay($a, RC_FULL - 30_000_000, true);
$rig->cron(1);
assertTrue($rig->status(171) === 'unpaid' && $rig->credited() === 0.0, 'The rest of a payment arrives after the first part left the chain: the invoice is not paid');
$rig->chain->txs[$tx]['dropped'] = false;
$rig->cron(1);
assertTrue($rig->status(171) === 'paid' && $rig->credited() === 10.0, 'The first part is listed again: the invoice is paid');

$rig = new RcRig(['policy_speed' => 'SPEED_LOW']);
$a = $rig->open(172);
$rig->pay($a, RC_FULL, true);
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->cron(1);
$tx = $rig->pay($a, 9_000_000, true);
$rig->cron(1, 1801);
$rig->chain->drop($tx);
$rig->http->route('GET', '/tx/', static fn (): array => [404, '']);
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->cron(3, 1801);
assertTrue($rig->status(172) === 'paid' && $rig->credited() === 10.0 && $rig->transaction($tx)->amount === '0.00', 'A second payment with 1 of 6 confirmations leaves the chain: it is not added to the client\'s balance');

// Only a check that finds the payment on the chain pays: not a page between two checks
$rig = new RcRig(['policy_speed' => 'SPEED_LOW']);
$a = $rig->open(173);
$tx = $rig->pay($a, RC_FULL, true);
$rig->cron(1);
$rig->chain->drop($tx);
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->advance(2);
$rig->html(173);
assertTrue($rig->status(173) === 'unpaid' && $rig->credited() === 0.0, 'The payment page is opened between two checks: a payment that left the chain does not pay the invoice');
$rig->chain->txs[$tx]['dropped'] = false;
$rig->cron(1);
assertTrue($rig->status(173) === 'paid' && $rig->credited() === 10.0, 'The next check finds the payment with 6 confirmations: the invoice is paid');

// The address history does not answer, the chain height does
$rig = new RcRig(['policy_speed' => 'SPEED_LOW']);
$a = $rig->open(178);
$tx = $rig->pay($a, RC_FULL, true);
$rig->cron(1);
$rig->chain->drop($tx);
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->chain->failNext('history', '503', 4);
$rig->advance(61);
$rig->html(178);
assertTrue($rig->status(178) === 'unpaid' && $rig->credited() === 0.0, 'The address history does not answer: the block of an earlier check does not pay the invoice');

// The payment moved to a later block, and the data service does not send its details
foreach ([true, false] as $again) {
    $rig = new RcRig(['policy_speed' => 'SPEED_LOW']);
    $a = $rig->open(174);
    $tx = $rig->pay($a, RC_FULL, true);
    $rig->cron(1);
    $rig->chain->tip += 6;
    if ($again) {
        $rig->chain->confirm($tx, $rig->chain->tip, $rig->now);
    } else {
        $rig->chain->txs[$tx]['height'] = null;
    }
    $rig->cache->deleteItem('bsv_gateway.tip.main');
    $rig->chain->failNext('txs_omit', 'x', 1);
    $rig->cron(1);
    assertTrue($rig->status(174) === 'unpaid' && $rig->credited() === 0.0, 'A payment ' . ($again ? 'moved to a later block' : 'is unconfirmed again') . ', and its details are missing: the old block does not count');
    $rig->mine($tx);
    $rig->chain->tip += 6;
    $rig->cache->deleteItem('bsv_gateway.tip.main');
    $rig->cron(2);
    assertTrue($rig->status(174) === 'paid' && $rig->credited() === 10.0, 'It is paid with 6 confirmations from its new block');
}

$rig = new RcRig(['policy_speed' => 'SPEED_LOW']);
$a = $rig->open(175);
$rig->pay($a, RC_FULL, true);
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->cron(1);
$tx = $rig->pay($a, 9_000_000, true);
$rig->cron(1, 1801);
$rig->chain->tip += 6;
$rig->chain->confirm($tx, $rig->chain->tip, $rig->now);
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->chain->failNext('txs_omit', 'x', 1);
$rig->cron(1, 1801);
assertTrue($rig->status(175) === 'paid' && $rig->credited() === 10.0, 'A second payment moved to a later block, and its details are missing: it is not added to the client\'s balance yet');
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->cron(2, 1801);
assertTrue($rig->credited() === 11.26, 'It is added with 6 confirmations from its new block');

// One data service no longer lists the payment of a paid invoice, and another one has it
$rig = new RcRig();
$a = $rig->open(176);
$tx = $rig->pay($a, RC_FULL, true);
$rig->cron(1);
$rig->chain->drop($tx);
$rig->http->route('POST', 'bananablocks.com/api/v1/bsv/main/txs', static fn (): array => [200, json_encode([['txid' => $tx, 'vout' => []]])]);
$rig->cron(1, 1801);
$rig->chain->tip += 6;
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->cron(1, 1801);
$out = $rig->store->listOutputs((int) $rig->row(176)['id'])[0];
assertTrue((int) $out['present'] === 1 && $out['conf6_at'] !== null && $rig->invoiceService->notes === [], 'It is not reported, and its watch ends after 6 confirmations');

// Both payments of a paid invoice leave the chain, and both come back
$rig = new RcRig();
$a = $rig->open(177);
$t1 = $rig->pay($a, intdiv(RC_FULL, 2), true);
$t2 = $rig->pay($a, RC_FULL - intdiv(RC_FULL, 2), true);
$rig->cron(1);
assertTrue($rig->status(177) === 'paid', 'Setup: the invoice is paid with two payments');
$rig->chain->drop($t1);
$rig->chain->drop($t2);
$rig->http->route('POST', 'bananablocks.com/api/v1/bsv/main/txs', static fn (): array => [200, '[]']);
$rig->http->route('GET', '/tx/', static fn (): array => [404, '']);
$rig->cron(3, 1801);
$invalid = static fn (): array => array_values(array_filter($rig->db->models['Transaction'], static fn (object $t): bool => str_ends_with((string) $t->txn_id, ':invalid')));
assertTrue(count($invalid()) === 2 && $rig->noted('Payment invalid: transaction ' . $t1) === 1 && $rig->noted('Payment invalid: transaction ' . $t2) === 1, 'Both are reported');
$rig->mine($t1);
$rig->mine($t2);
$rig->cron(2, 1801);
assertTrue($invalid() === [] && $rig->row(177)['invalid_txid'] === null, 'Both are back: neither is reported as gone any more');
assertTrue($rig->noted('Payment valid again: transaction ' . $t1) === 1 && $rig->noted('Payment valid again: transaction ' . $t2) === 1, 'The invoice names both as valid again, once');
assertTrue($rig->credited() === 10.0, 'The payment is credited once');

// The first payment of a partly paid invoice had dropped and is back, together with another one
$rig = new RcRig();
$a = $rig->open(179);
$t1 = $rig->pay($a, 20_000_000, true);
$rig->cron(2);
$rig->cron(1, 1000);
$rig->chain->drop($t1);
$rig->cron(3, 1801);
assertTrue($rig->row(179)['outcome'] === 'short' && $rig->noted('reverted or dropped') === 1, 'Setup: a partly paid invoice whose payment dropped');
$rig->mine($t1);
$t2 = $rig->pay($a, 10_000_000, true);
$rig->cron(3, 1801);
foreach ([$t1, $t2] as $i => $t) {
    $naming = array_filter($rig->db->models['Transaction'], static fn (object $x): bool => str_contains((string) $x->note, $t));
    assertTrue(count($naming) === 1, 'Payment ' . ($i + 1) . ' is named in one transaction, not in two');
}

// PHP stops while a canceled invoice is closed, and its first payment has just left the chain
$rig = new RcRig();
$a = $rig->open(180);
$t1 = $rig->pay($a, 20_000_000, true);
$rig->cron(1);
$rig->db->models['Invoice'][180]->status = 'canceled';
$rig->chain->drop($t1);
$t2 = $rig->pay($a, 10_000_000, true);
$rig->store->after = static function (string $what, array $fields) use ($rig): void {
    if ($what === 'row' && ($fields['state'] ?? '') === 'review') {
        $rig->stopHere();
    }
};
$rig->cron(1);
assertTrue($rig->stopped() && $rig->row(180)['state'] === 'review', 'Setup: PHP stops right after the invoice was closed');
$rig->cron(3, 1801);
$own = array_values(array_filter($rig->db->models['Transaction'], static fn (object $x): bool => str_starts_with((string) $x->txn_id, $t1)));
assertTrue(count($own) === 1 && $own[0]->status === 'error' && $own[0]->txn_status === 'dropped', 'The transaction of the first payment says that it dropped');
assertTrue(str_contains($rig->told($t2), 'was paid while the invoice is "canceled"'), 'The second payment is reported');

// Version 1.2.2 went on after the update and closed an invoice whose payments this version had stored
foreach (['short', 'late', 'unconfirmed'] as $kind) {
    $rig = new RcRig(['policy_speed' => $kind === 'unconfirmed' ? 'SPEED_LOW' : 'SPEED_MEDIUM']);
    $a = $rig->open(181);
    if ($kind === 'late') {
        $rig->cron(1, 1000);
    }
    $rig->pay($a, 20_000_000, true);
    $rig->pay($a, $kind === 'short' ? 10_000_000 : RC_FULL, true);
    $rig->cron(2);
    $rig->cron(2, $kind === 'unconfirmed' ? 86500 : 1000);
    assertTrue($rig->row(181)['outcome'] === $kind, "Setup: the invoice is closed ({$kind})");
    foreach ($rig->store->listOutputs((int) $rig->row(181)['id']) as $o) {
        $rig->store->updateOutput((int) $o['id'], ['noted' => 0]);
    }
    $before = json_encode([array_map(static fn (object $x): string => $x->txn_id . $x->status . $x->error, $rig->db->models['Transaction']), $rig->notes(181)]);
    $rig->cron(3, 1801);
    assertEquals($before, json_encode([array_map(static fn (object $x): string => $x->txn_id . $x->status . $x->error, $rig->db->models['Transaction']), $rig->notes(181)]), "Closed by version 1.2.2 ({$kind}): nothing is reported a second time");
}

// The same, and PHP stops as soon as a payment was marked as recorded
$rig = new RcRig();
$a = $rig->open(182);
$t1 = $rig->pay($a, 20_000_000, true);
$rig->cron(2);
$rig->cron(1, 1000);
$rig->chain->drop($t1);
$rig->cron(3, 1801);
$rig->mine($t1);
$t2 = $rig->pay($a, 10_000_000, true);
$rig->store->after = static function (string $what, array $fields) use ($rig): void {
    if ($what === 'output-update' && ($fields['noted'] ?? 0) === 1) {
        $rig->stopHere();
    }
};
$rig->cron(1, 1801);
assertTrue($rig->stopped(), 'Setup: PHP stops when the payments of one transaction are marked as recorded');
$rig->cron(3, 1801);
foreach ([$t1, $t2] as $i => $t) {
    $naming = array_filter($rig->db->models['Transaction'], static fn (object $x): bool => str_contains((string) $x->note, $t));
    assertTrue(count($naming) === 1, 'After the stop, payment ' . ($i + 1) . ' is named in one transaction');
}
assertTrue($rig->noted('valid again') === 1, 'One note says that the first payment is back');

// PHP stops while the second payment of a canceled invoice is recorded, and the invoice is then opened again
$rig = new RcRig();
$a = $rig->open(183);
$t1 = $rig->pay($a, 20_000_000, true);
$rig->cron(1);
$rig->db->models['Invoice'][183]->status = 'canceled';
$rig->chain->drop($t1);
$t2 = $rig->pay($a, 10_000_000, true);
$rig->cron(1);
$own = $rig->transaction($t2);
foreach (['status' => 'received', 'type' => null, 'error' => null, 'amount' => null, 'txn_status' => null] as $field => $value) {
    // As FOSSBilling made it, before anything was written into it.
    $own->$field = $value;
}
$rig->store->updateOutput((int) $rig->store->listOutputs((int) $rig->row(183)['id'])[1]['id'], ['noted' => 0]);
$rig->db->models['Invoice'][183]->status = 'unpaid';
$rig->advance(61);
$rig->adapter->processTransaction(null, (int) $rig->row(183)['fb_transaction_id'], [], 3);
$rig->cron(3, 1801);
$byId = [];
foreach ($rig->db->models['Transaction'] as $x) {
    $byId[substr((string) $x->txn_id, 0, 64)] = $x->status . ' ' . $x->txn_status . ' ' . $x->amount;
}
assertEquals([$t1 => 'error dropped 0.00', $t2 => 'error partial 1.40'], $byId, 'Opened again: the first payment is recorded as dropped, the second as a partial payment');

// A payment made in time drops, a late one closes the invoice and drops too, then both are back and the first one pays
foreach (['' => false, ', after PHP stopped while one of them was recorded' => true] as $name => $stopped) {
    $rig = new RcRig();
    $a = $rig->open(184);
    $t1 = $rig->pay($a, RC_FULL);
    $rig->cron(1);
    $rig->chain->drop($t1);
    $rig->cron(1);
    $rig->cron(1, 1000);
    $t2 = $rig->chain->addTx([[$a, 35_714_286], [$a, 35_714_286]], null, $rig->now);
    $rig->cron(2);
    assertEquals('late', $rig->row(184)['outcome'], 'Setup: the invoice is closed with the late payment' . $name);
    $rig->mine($t1);
    $rig->cron(1, 1801);
    $rig->chain->drop($t2);
    $rig->cron(2, 1801);
    if ($stopped) {
        $rig->transaction($t1)->txn_status = 'dropped';
        $rig->db->models['Transaction'][900] = (object) ['id' => 900, 'invoice_id' => 184, 'gateway_id' => 3, 'txn_id' => $t2 . ':0', 'status' => 'received', 'note' => '', 'error' => null, 'amount' => null, 'txn_status' => null];
    }
    $rig->mine($t2);
    $rig->cron(4, 1801);
    assertEquals('paid', $rig->status(184), 'The first payment is back and pays the invoice' . $name);
    assertEquals(20.0, $rig->credited(), "Both outputs of the late payment are the client's credit" . $name);
    assertEquals($t1 . ':0', $rig->db->models['Transaction'][(int) $rig->row(184)['fb_transaction_id']]->txn_id, 'The transaction of the invoice is the one of the payment that paid it' . $name);
    $open = array_filter($rig->db->models['Transaction'], static fn (object $x): bool => $x->status !== 'processed');
    assertEquals([], array_values(array_map(static fn (object $x): string => $x->txn_id . ' ' . $x->error, $open)), 'No transaction still says late or dropped' . $name);
}

// A payment made in time drops while a smaller late one arrives, and is back before it was recorded for itself
$rig = new RcRig();
$a = $rig->open(185);
$t1 = $rig->pay($a, RC_FULL);
$rig->cron(1);
$rig->cron(1, 1000);
$rig->chain->drop($t1);
$t2 = $rig->pay($a, 10_000_000, true);
$rig->cron(3);
assertTrue($rig->row(185)['outcome'] === 'short' && $rig->db->models['Transaction'][(int) $rig->row(185)['fb_transaction_id']]->txn_id === $t2 . ':0',
    'Setup: the invoice is closed with the smaller payment, and its transaction is the one of that payment');
$rig->mine($t1);
$rig->cron(4, 1801);
assertEquals('paid', $rig->status(185), 'The payment made in time is back and pays the invoice');
assertEquals(11.4, $rig->credited(), "The smaller payment is the client's credit");
assertEquals($t1 . ':0', $rig->db->models['Transaction'][(int) $rig->row(185)['fb_transaction_id']]->txn_id, 'The transaction of the invoice names the payment that paid it');

// Version 1.2.2 could show an address without its first reading: canceled and opened again, it is still watched
$rig = new RcRig();
$a = $rig->open(186);
$rig->store->updateInvoiceRow((int) $rig->row(186)['id'], ['issued_at' => null, 'issued_height' => null, 'baseline_txids' => null]);
$rig->db->models['Invoice'][186]->status = 'canceled';
$rig->cron(1);
assertEquals('closed', $rig->row(186)['state'], 'Setup: the invoice is canceled and nothing was paid');
$rig->pay($a, RC_FULL, true);
$rig->db->models['Invoice'][186]->status = 'unpaid';
$rig->cron(4, 1801);
assertTrue($rig->told($rig->store->listOutputs((int) $rig->row(186)['id'])[0]['txid']) !== '' && $rig->row(186)['state'] !== 'new', 'The merchant is told about a payment to that address');

$rig = new RcRig();
$rig->chain->failNext('chain', '503', 9);
$rig->http->route('GET', 'bitails', static fn (): array => [503, '']);
$rig->invoice(187, 10.0, ['approved' => 1]);
$rig->html(187);
$rig->db->models['Invoice'][187]->status = 'canceled';
$rig->cron(1);
$rig->db->models['Invoice'][187]->status = 'unpaid';
$rig->chain->fail = [];
$rig->cron(2);
$page = $rig->pageData($rig->html(187));
assertTrue($rig->row(187)['state'] === 'open' && $rig->row(187)['issued_at'] !== null && $page['address'] !== null, 'An address that was never shown is still read first when its invoice is opened again');

// The invoice of an unconfirmed payment is closed, one statement fails, and a block comes before the next check
$rig = new RcRig();
$a = $rig->open(188);
$t1 = $rig->pay($a, RC_FULL);
$rig->cron(1);
$rig->cron(1, 1000);
$t2 = $rig->pay($a, 10_000_000);
$rig->cron(1);
$rig->invoiceService->noteFails = 'monitoring period';
$rig->cron(1, 86400);
assertTrue($rig->invoiceService->noteFails === '' && $rig->row(188)['state'] === 'open', 'Setup: the note could not be written, and the invoice is not closed yet');
$rig->mine($t1);
$rig->mine($t2);
$rig->cron(4, 400);
assertTrue($rig->status(188) === 'paid' && $rig->transaction($t1)?->status === 'processed', 'The payment is confirmed and pays the invoice');
assertTrue($rig->credited() === 11.4 && $rig->transaction($t2)?->status === 'processed', "The later payment is the client's credit and has its own transaction");

// The payment of a paid invoice and a second one leave the chain, and only the first one is back
$rig = new RcRig();
$a = $rig->open(189);
$t1 = $rig->pay($a, RC_FULL, true);
$rig->cron(1);
$t2 = $rig->pay($a, 10_000_000);
$rig->cron(1, 1801);
$rig->chain->drop($t1);
$rig->chain->drop($t2);
$rig->cron(3, 1801);
$ref = $t1 . ':invalid';
$invalid = static fn (): int => count(array_filter($rig->db->models['Transaction'], static fn (object $x): bool => $x->txn_id === $ref));
assertTrue($invalid() === 1 && !empty($rig->row(189)['invalid_at']), 'Setup: the payment of the invoice left the chain');
$rig->mine($t1);
$rig->cron(3, 1801);
assertTrue($invalid() === 0 && empty($rig->row(189)['invalid_at']), 'The payment of the invoice is back on the chain: the Error transaction about it is gone, also when another payment stays away');

// The script of the page
assertTrue(preg_match("/function stop\(label\) \{[^}]*show\(\\\$\('bsv-pay-details'\), false\)/", callPrivate(Payment_Adapter_Bitcoinsv::class, 'script')) === 1, 'A page that no longer checks takes the address and the old price away');
