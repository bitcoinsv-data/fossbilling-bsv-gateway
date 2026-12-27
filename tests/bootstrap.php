<?php

declare(strict_types=1);

/**
 * Test helpers and stubs. Nothing here needs a network or a database.
 * Stubs are only defined when the real classes are not loaded.
 */

if (!class_exists('Pimple\Container')) {
    eval('namespace Pimple; class Container implements \ArrayAccess { private array $v = []; public function offsetExists($k): bool { return isset($this->v[$k]); } public function offsetGet($k): mixed { return $this->v[$k]; } public function offsetSet($k, $val): void { $this->v[$k] = $val; } public function offsetUnset($k): void { unset($this->v[$k]); } }');
}
if (!class_exists('Symfony\Component\Intl\Currencies')) {
    // The two calls of Symfony's currency list the gateway makes, for a few currencies.
    eval('namespace Symfony\Component\Intl; class Currencies { private const DIGITS = [\'USD\' => 2, \'EUR\' => 2, \'GBP\' => 2, \'CHF\' => 2, \'JPY\' => 0, \'KWD\' => 3]; public static function exists(string $c): bool { return isset(self::DIGITS[$c]); } public static function getFractionDigits(string $c): int { return self::DIGITS[$c] ?? 2; } }');
}
if (!class_exists('Payment_AdapterAbstract')) {
    abstract class Payment_AdapterAbstract
    {
        public const TYPE_HTML = 'html';
        public const TYPE_FORM = 'form';
        public const TYPE_API = 'api';
    }
}
if (!class_exists('Payment_Exception')) {
    class Payment_Exception extends Exception
    {
        public function __construct(string $message, ?array $variables = null, int $code = 0)
        {
            if ($variables) {
                $message = strtr($message, $variables);
            }
            parent::__construct($message, $code);
        }
    }
}
if (!class_exists('Payment_Transaction')) {
    class Payment_Transaction
    {
        public const TXTYPE_PAYMENT = 'payment';
    }
}
if (!class_exists('FOSSBilling\Config')) {
    eval('namespace FOSSBilling; class Config { public static array $values = []; public static function getProperty(string $key, mixed $default = null): mixed { return self::$values[$key] ?? $default; } }');
}
if (!function_exists('__trans')) {
    function __trans(string $msgid, ?array $values = null): string
    {
        return $values ? strtr($msgid, $values) : $msgid;
    }
}

require_once __DIR__ . '/../Bitcoinsv.php';

$GLOBALS['bsv_test'] = ['passed' => 0, 'failed' => 0, 'name' => ''];

function assertTrue(bool $condition, string $label): void
{
    if ($condition) {
        $GLOBALS['bsv_test']['passed']++;
        echo "[PASS] {$label}\n";
    } else {
        $GLOBALS['bsv_test']['failed']++;
        echo "[FAIL] {$label}\n";
    }
}

function assertEquals(mixed $expected, mixed $actual, string $label): void
{
    assertTrue($expected === $actual, sprintf('%s (expected: %s, got: %s)', $label, var_export($expected, true), var_export($actual, true)));
}

function assertThrows(callable $fn, string $expectedSubstring, string $label, ?int $code = null): void
{
    try {
        $fn();
        assertTrue(false, $label . ' (no exception thrown)');
    } catch (Throwable $e) {
        $ok = str_contains($e->getMessage(), $expectedSubstring) && ($code === null || $e->getCode() === $code);
        assertTrue($ok, sprintf('%s (got message: %s, code %d)', $label, $e->getMessage(), $e->getCode()));
    }
}

function callPrivate(object|string $target, string $method, mixed ...$args): mixed
{
    $ref = new ReflectionMethod($target, $method);

    return $ref->isStatic() ? $ref->invoke(null, ...$args) : $ref->invoke($target, ...$args);
}

function propertyOf(object $target, string $property): ReflectionProperty
{
    for ($class = new ReflectionClass($target); $class !== false; $class = $class->getParentClass()) {
        if ($class->hasProperty($property)) {
            return $class->getProperty($property);
        }
    }

    throw new ReflectionException('No property ' . $property);
}

function setPrivate(object $target, string $property, mixed $value): void
{
    propertyOf($target, $property)->setValue($target, $value);
}

/** Sets a private static property of a class. */
function setStatic(string $class, string $property, mixed $value): void
{
    (new ReflectionProperty($class, $property))->setValue(null, $value);
}

function getPrivate(object $target, string $property): mixed
{
    return propertyOf($target, $property)->getValue($target);
}

/** The API client, asking only the chain data services named in $only. For tests of one service. */
class RestrictedApi extends Payment_Adapter_Bitcoinsv_Api
{
    /** @var list<string> */
    public array $only = ['whatsonchain', 'bananablocks', 'bitails'];

    public function providers(): array
    {
        return array_values(array_filter(parent::providers(), fn ($p): bool => in_array($p->name(), $this->only, true)));
    }
}

// ----------------------------------------------------------------------
// Fakes
// ----------------------------------------------------------------------

class FakeCacheItem
{
    public function __construct(public string $key, public mixed $value = null, public bool $hit = false, public ?int $ttl = null)
    {
    }

    public function isHit(): bool
    {
        return $this->hit;
    }

    public function get(): mixed
    {
        return $this->value;
    }

    public function set(mixed $v): static
    {
        $this->value = $v;

        return $this;
    }

    public function expiresAfter(mixed $t): static
    {
        $this->ttl = (int) $t;

        return $this;
    }
}

class FakeCache
{
    /** @var array<string, array{value: mixed, expires: ?int}> */
    public array $items = [];
    public int $now = 0;
    public ?Closure $clock = null;
    public int $saves = 0;

    private function time(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : $this->now;
    }

    public function getItem(string $key): FakeCacheItem
    {
        if (isset($this->items[$key]) && ($this->items[$key]['expires'] === null || $this->items[$key]['expires'] > $this->time())) {
            return new FakeCacheItem($key, $this->items[$key]['value'], true);
        }

        return new FakeCacheItem($key);
    }

    public function save(FakeCacheItem $item): bool
    {
        $this->saves++;
        $this->items[$item->key] = ['value' => $item->value, 'expires' => $item->ttl === null ? null : $this->time() + $item->ttl];

        return true;
    }

    public function deleteItem(string $key): bool
    {
        unset($this->items[$key]);

        return true;
    }
}

class FakeResponse
{
    public function __construct(private int $status, private string $body, private array $headers = [])
    {
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    public function getHeaders(bool $throw = true): array
    {
        $out = [];
        foreach ($this->headers as $k => $v) {
            $out[strtolower($k)] = [(string) $v];
        }

        return $out;
    }

    public function getContent(bool $throw = true): string
    {
        return $this->body;
    }
}

/**
 * Routes: list of [method, urlSubstring, handler]. The handler gets ($url, $options)
 * and returns [status, body, headers] or throws.
 */
class FakeHttp
{
    /** @var list<array{0: string, 1: string, 2: callable}> */
    public array $routes = [];
    /** @var list<array{method: string, url: string, options: array}> */
    public array $log = [];

    public function route(string $method, string $contains, callable $handler): void
    {
        array_unshift($this->routes, [$method, $contains, $handler]);
    }

    public function request(string $method, string $url, array $options = []): FakeResponse
    {
        $this->log[] = ['method' => $method, 'url' => $url, 'options' => $options];
        foreach ($this->routes as [$m, $contains, $handler]) {
            if ($m === $method && str_contains($url, $contains)) {
                $r = $handler($url, $options);

                return new FakeResponse($r[0], $r[1], $r[2] ?? []);
            }
        }

        return new FakeResponse(404, '');
    }

    public function count(string $contains): int
    {
        $n = 0;
        foreach ($this->log as $l) {
            if (str_contains($l['url'], $contains)) {
                $n++;
            }
        }

        return $n;
    }
}

/**
 * A small WhatsOnChain: addresses, transactions, a chain tip, programmable failures.
 */
class FakeChain
{
    public int $tip = 977800;
    /** @var array<string, array{outs: list<array{0: string, 1: int}>, height: ?int, time: int, vin: list<array{0: string, 1: int}>, dropped: bool}> */
    public array $txs = [];
    /** @var array<string, list<array{mode: string, retry_after?: int}>> endpoint => queue */
    public array $fail = [];
    public int $seq = 0;
    public int $now = 0;
    /** Whether BananaBlocks answers its chain calls with the same data as WhatsOnChain. Off: it answers 503. */
    public bool $bbChain = false;
    /** @var array<string, array{locktime: ?int, sequence: ?int}> txid => lock time and input sequence the answer carries (null: not sent) */
    public array $lock = [];

    public function failNext(string $endpoint, string $mode, int $count = 1, int $retryAfter = 0): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->fail[$endpoint][] = ['mode' => $mode, 'retry_after' => $retryAfter];
        }
    }

    public function addTx(array $outs, ?int $height = null, ?int $time = null, array $vin = []): string
    {
        $this->seq++;
        $txid = hash('sha256', 'fake-tx-' . $this->seq);
        $this->txs[$txid] = ['outs' => $outs, 'height' => $height, 'time' => $time ?? $this->now, 'vin' => $vin, 'dropped' => false];

        return $txid;
    }

    public function confirm(string $txid, int $height, int $time): void
    {
        $this->txs[$txid]['height'] = $height;
        $this->txs[$txid]['time'] = $time;
    }

    public function drop(string $txid): void
    {
        $this->txs[$txid]['dropped'] = true;
    }

    private function failure(string $endpoint): ?array
    {
        if (!empty($this->fail[$endpoint])) {
            $f = array_shift($this->fail[$endpoint]);
            $retry = (int) ($f['retry_after'] ?? 0);

            return match ($f['mode']) {
                '429' => [429, '', $retry > 0 ? ['Retry-After' => $retry] : []],
                '500' => [500, 'boom'],
                '503' => [503, ''],
                '404' => [404, ''],
                'invalid' => [200, 'not json'],
                'timeout' => throw new RuntimeException('timeout'),
                default => null,
            };
        }

        return null;
    }

    public function install(FakeHttp $http): void
    {
        $http->route('POST', '/addresses/history/all', function (string $url, array $o) {
            if (!$this->bbChain && str_contains($url, 'bananablocks.com')) {
                return [503, ''];
            }
            if ($f = $this->failure('history')) {
                return $f;
            }
            $mode = !empty($this->fail['history_mode']) ? array_shift($this->fail['history_mode'])['mode'] : '';
            $reply = [];
            foreach ($o['json']['addresses'] as $a) {
                if ($mode === 'null_result') {
                    $reply[] = ['address' => $a, 'unconfirmed' => ['result' => null, 'error' => 'Failed to get History data'], 'confirmed' => ['result' => null, 'error' => '']];
                    continue;
                }
                $unc = [];
                $con = [];
                foreach ($this->txs as $txid => $tx) {
                    if ($tx['dropped']) {
                        continue;
                    }
                    foreach ($tx['outs'] as [$addr]) {
                        if ($addr === $a) {
                            if ($tx['height'] === null) {
                                $unc[] = ['tx_hash' => $txid, 'height' => 0];
                            } else {
                                $con[] = ['tx_hash' => $txid, 'height' => $tx['height']];
                            }
                            break;
                        }
                    }
                }
                $reply[] = ['address' => $a, 'unconfirmed' => ['result' => $unc, 'error' => ''], 'confirmed' => ['result' => $con, 'error' => '']];
            }

            return [200, json_encode($reply)];
        });
        $http->route('POST', '/txs', function (string $url, array $o) {
            if (!$this->bbChain && str_contains($url, 'bananablocks.com')) {
                return [503, ''];
            }
            if ($f = $this->failure('txs')) {
                return $f;
            }
            $omit = !empty($this->fail['txs_omit']) ? array_shift($this->fail['txs_omit']) : null;
            $reply = [];
            foreach ($o['json']['txids'] as $txid) {
                if ($omit !== null || !isset($this->txs[$txid]) || $this->txs[$txid]['dropped']) {
                    continue;
                }
                $tx = $this->txs[$txid];
                $vout = [];
                foreach ($tx['outs'] as $i => [$addr, $sats]) {
                    $vout[] = [
                        'value' => $sats / 1e8,
                        'n' => $i,
                        'scriptPubKey' => ['hex' => '76a914' . Payment_Adapter_Bitcoinsv::addressToPubKeyHashHex($addr) . '88ac'],
                    ];
                }
                // Like WhatsOnChain: the lock time and the input sequences are sent. Final by default.
                $lock = $this->lock[$txid] ?? ['locktime' => 0, 'sequence' => 0xFFFFFFFF];
                $item = [
                    'txid' => $txid,
                    'vin' => array_map(static function (array $v) use ($lock): array {
                        $in = ['txid' => $v[0], 'vout' => $v[1]];
                        if ($lock['sequence'] !== null) {
                            $in['sequence'] = $lock['sequence'];
                        }

                        return $in;
                    }, $tx['vin']),
                    'vout' => $vout,
                ];
                if ($lock['locktime'] !== null) {
                    $item['locktime'] = $lock['locktime'];
                }
                if ($tx['height'] !== null) {
                    $item += ['confirmations' => max(1, $this->tip - $tx['height'] + 1), 'blockheight' => $tx['height'], 'blocktime' => $tx['time'], 'time' => $tx['time']];
                }
                $reply[] = $item;
            }

            return [200, json_encode($reply)];
        });
        $http->route('GET', '/chain/info', function (string $url) {
            if (!$this->bbChain && str_contains($url, 'bananablocks.com')) {
                return [503, ''];
            }
            if ($f = $this->failure('chain')) {
                return $f;
            }

            return [200, json_encode(['chain' => 'main', 'blocks' => $this->tip])];
        });
    }
}

class FakeLogger
{
    public array $lines = [];

    public function __call(string $level, array $args): void
    {
        $this->lines[] = $level . ': ' . vsprintf((string) array_shift($args), array_map('strval', $args));
    }
}

/**
 * In-memory twin of Payment_Adapter_Bitcoinsv_Store with the same unique keys.
 */
class FakeStore extends Payment_Adapter_Bitcoinsv_Store
{
    public function __construct()
    {
    }

    public array $invoices = [];
    public array $outputs = [];
    public array $credits = [];
    public array $busy = [];
    public array $held = [];
    public int $nextId = 1;
    public int $nextOutputId = 1;
    public bool $schema = false;
    public int $schemaCalls = 0;

    /** When set, ensureSchema() fails with this message. */
    public ?string $failSchema = null;

    public function ensureSchema(): void
    {
        $this->schemaCalls++;
        if ($this->failSchema !== null) {
            throw new RuntimeException($this->failSchema);
        }
        $this->schema = true;
    }

    public function lock(string $name, int $timeout): bool
    {
        if (isset($this->busy[$name])) {
            return false;
        }
        $this->held[$name] = ($this->held[$name] ?? 0) + 1;

        return true;
    }

    public function unlock(string $name): void
    {
        if (!empty($this->held[$name])) {
            $this->held[$name]--;
        }
    }

    public function lockedNow(): array
    {
        return array_keys(array_filter($this->held));
    }

    public function findInvoiceRow(int $gw, int $inv, ?string $network = null): ?array
    {
        return $this->listInvoiceRows($gw, $inv, $network)[0] ?? null;
    }

    public function listInvoiceRows(int $gw, int $inv, ?string $network = null): array
    {
        $rows = array_filter($this->invoices, static fn (array $r): bool => (int) $r['gateway_id'] === $gw && (int) $r['invoice_id'] === $inv && ($network === null || ($r['network'] ?? 'main') === $network));
        usort($rows, static fn (array $a, array $b): int => $b['attempt'] <=> $a['attempt']);

        return $rows;
    }

    public function findInvoiceRowById(int $id): ?array
    {
        return $this->invoices[$id] ?? null;
    }

    public function findInvoiceRowByTransactionId(int $tx): ?array
    {
        foreach ($this->invoices as $r) {
            if ($r['fb_transaction_id'] !== null && (int) $r['fb_transaction_id'] === $tx) {
                return $r;
            }
        }

        return null;
    }

    public function maxIndex(string $fp): ?int
    {
        $max = null;
        foreach ($this->invoices as $r) {
            if ($r['xpub_fp'] === $fp) {
                $max = max($max ?? -1, (int) $r['addr_index']);
            }
        }

        return $max;
    }

    public function insertInvoiceRow(array $f): int
    {
        foreach ($this->invoices as $r) {
            if (($r['gateway_id'] === $f['gateway_id'] && $r['invoice_id'] === $f['invoice_id'] && $r['network'] === $f['network'] && $r['attempt'] === ($f['attempt'] ?? 1))
                || ($r['xpub_fp'] === $f['xpub_fp'] && $r['addr_index'] === $f['addr_index'])
                || $r['address'] === $f['address']) {
                throw new RuntimeException('Duplicate entry');
            }
        }
        $id = $this->nextId++;
        $defaults = [
            'issued_at' => null, 'issued_height' => null, 'baseline_txids' => null, 'nomatch_txids' => null, 'quote_sats' => null,
            'quote_fiat' => null, 'quote_currency' => null, 'quote_rate' => null, 'quote_at' => null, 'last_check_ok_at' => null,
            'next_check_at' => 0, 'check_errors' => 0, 'last_error' => null, 'received_sats' => 0, 'confirmed_sats' => 0,
            'fb_transaction_id' => null, 'credited' => 0, 'paid_at' => null, 'watch_until' => null,
            'invalid_at' => null, 'invalid_txid' => null, 'paid_over' => 0, 'paid_over_fiat' => null,
            'outcome' => null, 'dropped_at' => null, 'attempt' => 1,
        ];
        $this->invoices[$id] = ['id' => $id] + $f + $defaults;

        return $id;
    }

    public function updateInvoiceRow(int $id, array $fields): void
    {
        $this->invoices[$id] = array_merge($this->invoices[$id], $fields);
    }

    public function listOutputs(int $rowId): array
    {
        $list = array_values(array_filter($this->outputs, static fn (array $o): bool => (int) $o['bsv_invoice_id'] === $rowId));
        usort($list, static fn (array $a, array $b): int => [$a['first_seen_at'], $a['txid'], $a['vout']] <=> [$b['first_seen_at'], $b['txid'], $b['vout']]);

        return $list;
    }

    public function insertOutput(array $f): bool
    {
        foreach ($this->outputs as $o) {
            if ($o['txid'] === $f['txid'] && (int) $o['vout'] === (int) $f['vout']) {
                return false;
            }
        }
        $id = $this->nextOutputId++;
        $this->outputs[$id] = ['id' => $id] + $f + ['missing_since' => null, 'lock_signal' => 1, 'conf6_at' => null, 'counted' => 0, 'noted' => 0];

        return true;
    }

    /** All of them at once, as the one statement of the real store. */
    public function insertOutputs(array $outputs): array
    {
        return array_values(array_map(static fn (array $o): string => $o['txid'] . ':' . $o['vout'], array_filter($outputs, fn (array $o): bool => !self::insertOutput($o))));
    }

    public function markNoted(array $ids): void
    {
        foreach ($ids as $id) {
            $this->outputs[(int) $id]['noted'] = 1;
        }
    }

    public function updateOutput(int $id, array $fields): void
    {
        $this->outputs[$id] = array_merge($this->outputs[$id], $fields);
    }

    public function listDueRows(int $gw, int $now): array
    {
        $rows = array_filter($this->invoices, static fn (array $r): bool => (int) $r['gateway_id'] === $gw && $r['state'] === 'open' && (int) $r['next_check_at'] <= $now);
        usort($rows, static fn (array $a, array $b): int => [$a['next_check_at'], $a['id']] <=> [$b['next_check_at'], $b['id']]);

        return array_slice($rows, 0, 100);
    }

    public function listWatchRows(int $gw, int $now): array
    {
        $rows = array_filter($this->invoices, static fn (array $r): bool => (int) $r['gateway_id'] === $gw
            && in_array($r['state'], ['paid', 'closed', 'review'], true) && $r['watch_until'] !== null
            && ((int) $r['watch_until'] > $now || ($r['last_check_ok_at'] !== null && $r['last_check_ok_at'] < $r['watch_until'])) && (int) $r['next_check_at'] <= $now);
        usort($rows, static fn (array $a, array $b): int => [$a['next_check_at'], $a['id']] <=> [$b['next_check_at'], $b['id']]);

        return array_slice($rows, 0, 100);
    }

    public function listStaleOpenRows(int $gw, int $cutoff, int $monitored): array
    {
        return array_values(array_filter($this->invoices, static function (array $r) use ($gw, $cutoff, $monitored): bool {
            return (int) $r['gateway_id'] === $gw && $r['state'] === 'open' && (int) $r['credited'] === 0
                && (($r['quote_at'] !== null && $r['quote_at'] < $cutoff && $r['last_check_ok_at'] > $r['quote_at'] + $monitored) || ($r['quote_at'] === null && $r['issued_at'] !== null && $r['issued_at'] < $cutoff));
        }));
    }

    public function transactionCredit(int $txId): ?float
    {
        $found = array_filter($this->credits, static fn (array $c): bool => $c['type'] === 'transaction' && $c['rel_id'] === (string) $txId);

        return $found === [] ? null : (float) array_sum(array_column($found, 'amount'));
    }

    /** @var list<array{invoice: int, amount: float, credits?: int}> what FOSSBilling took from the balance for invoices, and how many credits there were */
    public array $charges = [];

    public function invoiceCharged(int $invoiceId, ?int $txId = null): bool
    {
        if ($txId === null) {
            return in_array($invoiceId, array_column($this->charges, 'invoice'), true);
        }
        foreach ($this->credits as $i => $c) {
            if ($c['type'] === 'transaction' && $c['rel_id'] === (string) $txId) {
                return array_filter($this->charges, static fn (array $charge): bool => $charge['invoice'] === $invoiceId && ($charge['credits'] ?? PHP_INT_MAX) > $i) !== [];
            }
        }

        return false;
    }

    public function countTransactionCredits(int $txId): int
    {
        return count(array_filter($this->credits, static fn (array $c): bool => $c['type'] === 'transaction' && $c['rel_id'] === (string) $txId));
    }
}

class FakeDb
{
    /** @var array<string, array<int, object>> */
    public array $models = [];
    public array $trashed = [];

    public function put(string $type, object $model): object
    {
        $this->models[$type][(int) $model->id] = $model;

        return $model;
    }

    public function load(string $type, mixed $id): ?object
    {
        return $this->models[$type][(int) $id] ?? null;
    }

    public function getExistingModelById(string $type, mixed $id, ?string $message = null): object
    {
        $m = $this->load($type, $id);
        if ($m === null) {
            throw new RuntimeException($type . ' not found');
        }

        return $m;
    }

    public function store(object $model): int
    {
        if (isset($model->__type) && (int) ($model->id ?? 0) === 0) {
            $model->id = count($this->models[$model->__type] ?? []) + 1;
        }
        $this->models[$this->typeOf($model)][(int) $model->id] = $model;

        return (int) $model->id;
    }

    /** The Extension lookup of the module activation (type and name) and the Transaction lookup by txn_id. */
    public function findOne(string $type, string $sql, array $params = []): ?object
    {
        if ($type === 'Transaction') {
            foreach ($this->models[$type] ?? [] as $m) {
                if (($m->txn_id ?? null) === ($params[':ref'] ?? null)) {
                    return $m;
                }
            }

            return null;
        }
        foreach ($this->models[$type] ?? [] as $m) {
            if ($type === 'Extension' && ($m->type ?? null) === ($params[0] ?? null) && ($m->name ?? null) === ($params[1] ?? null)) {
                return $m;
            }
        }

        return null;
    }

    public function dispense(string $type): object
    {
        return (object) ['__type' => $type, 'id' => 0];
    }

    public function trash(object $model): void
    {
        $type = $this->typeOf($model);
        unset($this->models[$type][(int) $model->id]);
        $this->trashed[] = $type . ':' . $model->id;
    }

    private function typeOf(object $model): string
    {
        foreach ($this->models as $type => $list) {
            foreach ($list as $m) {
                if ($m === $model) {
                    return $type;
                }
            }
        }

        return $model->__type ?? 'Transaction';
    }
}

/** FOSSBilling's system service: key and value settings. */
class FakeSystem
{
    public array $params = [];
    public bool $throws = false;
    public ?string $cron = null;
    /** The company settings: name, email and the others. */
    public array $company = [];

    public function getCompany(): array
    {
        if ($this->throws) {
            throw new RuntimeException('system service down');
        }

        return $this->company;
    }

    public function getParamValue(string $key, mixed $default = null): mixed
    {
        if ($this->throws) {
            throw new RuntimeException('system service down');
        }
        if ($key === 'last_cron_exec') {
            return $this->cron ?? $default;
        }

        return $this->params[$key] ?? $default;
    }

    public function setParamValue(string $key, mixed $value, bool $createIfNotExists = true): void
    {
        if ($this->throws) {
            throw new RuntimeException('system service down');
        }
        $this->params[$key] = (string) $value;
    }
}

/** FOSSBilling's hook service: counts the connections of module listeners. */
class FakeHook
{
    public int $connects = 0;

    public function batchConnect(string $mod): void
    {
        $this->connects++;
    }
}

class FakeInvoiceService
{
    public array $calls = [];
    public bool $payThrows = false;
    public bool $payWorks = true;
    public bool $depositThrows = false;
    public ?FakeStore $store = null;

    public function __construct(private FakeDb $db)
    {
    }

    public function getTotalWithTax(object $invoice): float
    {
        return (float) $invoice->total;
    }

    public function isInvoiceTypeDeposit(object $invoice): bool
    {
        return !empty($invoice->deposit);
    }

    public function approveInvoice(object $invoice, array $data): bool
    {
        $this->calls[] = 'approve';
        $invoice->approved = 1;

        return true;
    }

    public function payInvoiceWithCredits(object $invoice): bool
    {
        $this->calls[] = 'pay';
        if ($this->payThrows) {
            $this->payThrows = false;
            throw new RuntimeException('Could not lock the credit payment.');
        }
        if ($this->payWorks) {
            $invoice->status = 'paid';
            if ($this->store !== null) {
                $this->store->charges[] = ['invoice' => (int) $invoice->id, 'amount' => (float) $invoice->total, 'credits' => count($this->store->credits)];
            }
        }

        return true;
    }

    public function markAsPaid(object $invoice): bool
    {
        $this->calls[] = 'markAsPaid';
        $invoice->status = 'paid';

        return true;
    }

    /** @var list<array{0: int, 1: string}> */
    public array $notes = [];

    public function addNote(object $invoice, string $note): bool
    {
        $this->notes[] = [(int) $invoice->id, $note];
        $invoice->notes = ($invoice->notes ?? '') . $note . "\n";

        return true;
    }
}

/** FOSSBilling's Email service: records what would be sent. */
class FakeEmailService
{
    public array $sent = [];
    public bool $returns = true;
    public bool $throws = false;

    public function sendTemplate(array $data): bool
    {
        if ($this->throws) {
            throw new RuntimeException('mail down');
        }
        $this->sent[] = $data;

        return $this->returns;
    }
}

/** FOSSBilling's Notification service (the admin notification list). */
class FakeNotificationService
{
    public array $messages = [];

    public function create(string $message): int
    {
        $this->messages[] = $message;

        return count($this->messages);
    }
}

/** The part of the Doctrine connection the gateway uses outside its own store: the list of active staff. */
class FakeStaffDbal
{
    public array $adminIds = [1, 2];

    public function fetchAssociative(string $sql, array $p = []): array|false
    {
        return ['status' => 'installed', 'version' => '1.0.4'];
    }

    public function fetchOne(string $sql, array $p = []): mixed
    {
        return 1;
    }

    /** @var list<string> the currencies set up in FOSSBilling */
    public array $currencies = ['USD'];

    public function fetchFirstColumn(string $sql, array $params = []): array
    {
        if (str_contains($sql, 'currency')) {
            return $this->currencies;
        }

        return $this->adminIds;
    }
}

class FakeClientService
{
    public array $calls = [];

    public function __construct(private FakeStore $store)
    {
    }

    public function addFunds(object $client, mixed $amount, string $description, array $data = []): bool
    {
        $this->calls[] = [$amount, $description, $data];
        $this->store->credits[] = ['type' => $data['type'] ?? 'gift', 'rel_id' => (string) ($data['rel_id'] ?? ''), 'amount' => $amount];

        return true;
    }
}

class FakeTransactionService
{
    public array $created = [];

    public function __construct(private FakeDb $db)
    {
    }

    public function create(array $data): int
    {
        // Like FOSSBilling: the same data again gives back the transaction it made before.
        $hash = hash('sha256', json_encode([$data['source'] ?? null, $data['get'] ?? null]));
        foreach ($this->db->models['Transaction'] ?? [] as $known) {
            if (isset($data['get']) && ($known->ipn_hash ?? null) === $hash) {
                return (int) $known->id;
            }
        }
        $id = count($this->db->models['Transaction'] ?? []) + 100 + count($this->created);
        $tx = (object) [
            'id' => $id, 'invoice_id' => $data['invoice_id'], 'gateway_id' => $data['gateway_id'], 'txn_id' => $data['txn_id'] ?? null,
            'status' => 'received', 'note' => $data['note'] ?? null, 'ipn' => json_encode($data), 'ipn_hash' => $hash, 'type' => null, 'error' => null,
        ];
        $this->db->put('Transaction', $tx);
        $this->created[] = $data;

        return $id;
    }
}

/**
 * Everything one adapter test needs, wired together.
 */
class Rig
{
    public Pimple\Container $di;
    public FakeStore $store;
    public FakeDb $db;
    public FakeCache $cache;
    public FakeHttp $http;
    public FakeChain $chain;
    public FakeLogger $logger;
    public FakeInvoiceService $invoiceService;
    public FakeClientService $clientService;
    public FakeTransactionService $txService;
    public FakeSystem $system;
    public FakeHook $hook;
    public FakeEmailService $email;
    public FakeNotificationService $notification;
    public FakeStaffDbal $dbal;
    public Payment_Adapter_Bitcoinsv $adapter;
    public int $now = 1_800_000_000;
    public array $rates = ['USD' => 14.0];
    /** Whether the fake BananaBlocks rate route answers (it serves the same rates as $rates). */
    public bool $bbRate = true;
    /** Whether the fake WhatsOnChain rate route answers. */
    public bool $wocRate = false;
    /** Whether the fake CoinGecko route answers. */
    public bool $cgRate = true;

    public const XPUB = 'xpub6DSnuwAMMBJWm4XLXkTedi9j3yWFC7SNrD8AqNcgrCa79pZYYjGjSRJ1KTj9XqpCJt7JEfzaioWenqahJus47TCpxZvKtQK17GDMyFV44dM';
    public const ADDR0 = '1NuJN3KFU3L18DM4aH667FzYF81JzCAUYa';

    public function __construct(array $config = [], int $gatewayId = 3)
    {
        FOSSBilling\Config::$values = ['info.salt' => 'unit-test-salt-0123456789'];
        $this->di = new Pimple\Container();
        $this->store = new FakeStore();
        $this->db = new FakeDb();
        $this->cache = new FakeCache();
        $this->cache->clock = fn (): int => $this->now;
        $this->http = new FakeHttp();
        $this->chain = new FakeChain();
        $this->chain->now = $this->now;
        $this->chain->install($this->http);
        $this->logger = new FakeLogger();
        $this->invoiceService = new FakeInvoiceService($this->db);
        $this->invoiceService->store = $this->store;
        $this->clientService = new FakeClientService($this->store);
        $this->txService = new FakeTransactionService($this->db);
        $this->system = new FakeSystem();
        $this->hook = new FakeHook();
        $this->email = new FakeEmailService();
        $this->notification = new FakeNotificationService();
        $this->dbal = new FakeStaffDbal();
        $this->installRates();

        $this->di['db'] = $this->db;
        $this->di['dbal'] = $this->dbal;
        $this->di['cache'] = $this->cache;
        $this->di['http_client'] = $this->http;
        $this->di['logger'] = $this->logger;
        $this->di['mod_service'] = fn (string $mod, ?string $sub = null) => match (strtolower($mod . '/' . ($sub ?? ''))) {
            'invoice/' => $this->invoiceService,
            'invoice/transaction' => $this->txService,
            'client/' => $this->clientService,
            'system/' => $this->system,
            'hook/' => $this->hook,
            'email/' => $this->email,
            'notification/' => $this->notification,
            default => throw new RuntimeException('no service ' . $mod),
        };

        $this->db->put('Client', (object) ['id' => 1]);
        // Default: the companion module is installed at the bundled version and was seen active once.
        $bundled = json_decode((string) file_get_contents(__DIR__ . '/../module/manifest.json'), true);
        $this->db->put('Extension', (object) ['id' => 1, 'type' => 'mod', 'name' => 'bitcoinsv', 'status' => 'installed', 'version' => (string) $bundled['version']]);
        $config += [
            'xpub' => self::XPUB, 'gateway_id' => $gatewayId, 'notify_url' => 'http://billing.test/ipn.php?gateway_id=' . $gatewayId,
            'thankyou_url' => 'http://billing.test/thanks', 'return_url' => 'http://billing.test/return',
        ];
        $this->adapter = new Payment_Adapter_Bitcoinsv($config);
        $this->adapter->setDi($this->di);
        setPrivate($this->adapter, 'store', $this->store);
        setPrivate($this->adapter, 'clock', fn (): int => $this->now);
        setPrivate($this->adapter, 'sleeper', function (int $micro): void {
            $this->advance(1);
        });
        $this->apiObject = callPrivate($this->adapter, 'api');
    }

    public function installRates(): void
    {
        $this->http->route('GET', 'coingecko.com', function (string $url) {
            if (!$this->cgRate) {
                return [503, ''];
            }
            $list = preg_match('/vs_currencies=([a-z,]+)/', $url, $m) ? explode(',', $m[1]) : ['usd'];
            $prices = [];
            foreach ($list as $cur) {
                if (isset($this->rates[strtoupper($cur)])) {
                    $prices[$cur] = $this->rates[strtoupper($cur)];
                }
            }

            return [200, $prices === [] ? '{}' : json_encode(['bitcoin-cash-sv' => $prices])];
        });
        // BananaBlocks first for its seven currencies, with a fresh updated_at, 400 for the others.
        $this->http->route('GET', 'bananablocks.com/api/v1/exchangerate', function (string $url) {
            $cur = strtoupper(preg_match('/currency=([a-zA-Z]+)/', $url, $m) ? $m[1] : 'USD');
            if (!in_array($cur, ['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'JPY', 'CNY'], true)) {
                return [400, '{"error":"unsupported currency"}'];
            }
            if (!$this->bbRate || !isset($this->rates[$cur])) {
                return [503, ''];
            }

            return [200, json_encode(['currency' => $cur, 'rate' => $this->rates[$cur], 'updated_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now)])];
        });
        $this->http->route('GET', 'api.whatsonchain.com/v1/bsv/main/exchangerate', function () {
            return isset($this->rates['USD']) && $this->wocRate ? [200, json_encode(['rate' => $this->rates['USD'], 'time' => $this->now, 'currency' => 'USD'])] : [404, ''];
        });
    }

    public function setRate(float $rate, string $currency = 'USD'): void
    {
        $this->rates[$currency] = $rate;
        $this->cache->deleteItem('bsv_gateway.rate.' . $currency);
        $this->cache->deleteItem('bsv_gateway.rate.fail.' . $currency);
    }

    public function advance(int $seconds): void
    {
        $this->now += $seconds;
        $this->chain->now = $this->now;
    }

    public function invoice(int $id, float $total = 10.0, array $extra = []): object
    {
        return $this->db->put('Invoice', (object) ($extra + [
            'id' => $id, 'status' => 'unpaid', 'total' => $total, 'currency' => 'USD', 'client_id' => 1, 'approved' => 0, 'nr' => '00' . $id,
        ]));
    }

    public function html(int $invoiceId): string
    {
        return $this->adapter->getHtml(null, $invoiceId, false);
    }

    /** @return array the JSON of the page */
    public function pageData(string $html): array
    {
        preg_match('#<script type="application/json" id="bsv-pay-data">(.*?)</script>#s', $html, $m);

        return json_decode($m[1] ?? '{}', true) ?: [];
    }

    public function row(int $invoiceId): ?array
    {
        return $this->store->findInvoiceRow(3, $invoiceId);
    }

    /** A callback row as ipn.php would create it. */
    public function callback(array $get, string $raw = ''): int
    {
        $id = 500 + count($this->db->models['Transaction'] ?? []) + count($this->db->trashed);
        $this->db->put('Transaction', (object) ['id' => $id, 'invoice_id' => $get['invoice_id'] ?? null, 'gateway_id' => 3, 'status' => 'received']);
        $this->lastCallback = [$id, ['source' => 'ipn', 'get' => $get, 'http_raw_post_data' => $raw]];

        return $id;
    }

    public ?array $lastCallback = null;
    public object $apiObject;

    /** What the payment page asks the guest API: the view, or ['stale' => true]. */
    public function poll(int $invoiceId, array $extra = []): array
    {
        $row = $this->row($invoiceId);
        $token = callPrivate($this->adapter, 'statusToken', $invoiceId, $row['address']);

        return $this->adapter->pageStatus($invoiceId, $token, (string) ($extra['bsv_action'] ?? ''));
    }

    /** One pass of FOSSBilling's cron through the companion module. */
    public function recheck(): void
    {
        $this->adapter->recheckPending();
    }

    public function run(array $get, string $raw = ''): array|Throwable|null
    {
        $id = $this->callback($get, $raw);
        try {
            $this->adapter->processTransaction(null, $id, $this->lastCallback[1], 3);
        } catch (Payment_Exception $e) {
            if ($e->getCode() === 7301) {
                return json_decode($e->getMessage(), true);
            }

            return $e;
        }

        return null;
    }

    /** Pay an address and (optionally) confirm. Returns the txid. */
    public function pay(string $address, int $sats, bool $confirm = false): string
    {
        $txid = $this->chain->addTx([[$address, $sats]], $confirm ? $this->chain->tip + 1 : null, $this->now);
        if ($confirm) {
            $this->chain->tip++;
            $this->cache->deleteItem('bsv_gateway.tip.main');
        }

        return $txid;
    }
}
