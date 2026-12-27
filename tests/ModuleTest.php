<?php

declare(strict_types=1);

/**
 * Companion module: cron hook, guest status API, admin setup check, file copy.
 * Page texts and the Bitails-only guard are here too, because they depend on the module.
 */

if (!class_exists('FOSSBilling\InjectionAwareInterface')) {
    eval('namespace FOSSBilling; interface InjectionAwareInterface {}');
}
if (!class_exists('Box_Event')) {
    eval('class Box_Event { public function __construct(private $di) {} public function getDi() { return $this->di; } }');
}
if (!class_exists('FOSSBilling\Api\AbstractApi')) {
    eval('namespace FOSSBilling\Api; abstract class AbstractApi { protected $di; public function setDi($di): void { $this->di = $di; } }');
}
require_once __DIR__ . '/../module/Service.php';
require_once __DIR__ . '/../module/Api/Guest.php';
require_once __DIR__ . '/../module/Api/Admin.php';

/** A gateway row and a service that hands out adapters. */
class ModuleRig
{
    public Rig $rig;
    public Pimple\Container $di;
    public array $rows = [];
    public array $adapters = [];
    public array $logged = [];
    public array $dbal = ['ext' => ['status' => 'installed', 'version' => '1.0.1'], 'hook' => 1];
    public ?string $lastCron = '2026-11-30 10:00:00';

    public function __construct(array $config = [])
    {
        $this->rig = new Rig($config);
        $self = $this;
        $this->di = new Pimple\Container();
        $logger = new class($this) {
            public function __construct(private ModuleRig $m)
            {
            }

            public function __call(string $level, array $args): void
            {
                $this->m->logged[] = $level . ': ' . (string) ($args[0] ?? '');
            }
        };
        $this->di['logger'] = $logger;
        $this->di['cache'] = $this->rig->cache;
        $this->di['db'] = new class($this) {
            public function __construct(private ModuleRig $m)
            {
            }

            public function find(string $type, string $sql, array $params): array
            {
                return $this->m->rows;
            }

            public function findOne(string $type, string $sql, array $params): ?object
            {
                foreach ($this->m->rows as $r) {
                    if ($type === 'PayGateway' && (int) $r->id === (int) $params[0]) {
                        return $r;
                    }
                }

                return null;
            }
        };
        $this->di['dbal'] = new class($this) {
            public function __construct(private ModuleRig $m)
            {
            }

            public function fetchAssociative(string $sql, array $p = []): array|false
            {
                return $this->m->dbal['ext'] ?? false;
            }

            public function fetchOne(string $sql, array $p = []): mixed
            {
                return str_contains($sql, 'extension_meta') ? ($this->m->dbal['hook'] ?? false) : 1;
            }

            public function fetchFirstColumn(string $sql, array $params = []): array
            {
                return $this->m->rig->dbal->currencies;
            }
        };
        $this->rig->di['dbal'] = $this->di['dbal'];
        $original = $this->rig->di['mod_service'];
        $this->rig->di['mod_service'] = function (string $mod, ?string $sub = null) use ($self, $original) {
            if (strtolower($mod . '/' . ($sub ?? '')) === 'system/') {
                $self->rig->system->cron = $self->lastCron;

                return $self->rig->system;
            }

            return $original($mod, $sub);
        };
        $this->di['mod_service'] = function (string $mod, ?string $sub = null) use ($self) {
            if (strtolower($mod . '/' . ($sub ?? '')) === 'system/') {
                $self->rig->system->cron = $self->lastCron;

                return $self->rig->system;
            }

            return new class($self) {
                public function __construct(private ModuleRig $m)
                {
                }

                public function getPaymentAdapter(object $row, ?object $invoice = null): object
                {
                    $a = $this->m->adapters[(int) $row->id] ?? null;
                    if ($a instanceof Throwable) {
                        throw $a;
                    }

                    return $a;
                }
            };
        };
    }

    public function addGateway(int $id, object $adapter, array $config = ['xpub' => Rig::XPUB]): object
    {
        $row = (object) ['id' => $id, 'gateway' => 'Bitcoinsv', 'config' => json_encode($config)];
        $this->rows[] = $row;
        $this->adapters[$id] = $adapter;

        return $row;
    }

    public function api(string $class): object
    {
        $api = new $class();
        $api->setDi($this->di);

        return $api;
    }
}

// ---- Cron hook ----
$m = new ModuleRig();
$m->rig->invoice(100);
$m->rig->html(100);
$m->addGateway(3, $m->rig->adapter);
$m->addGateway(4, new RuntimeException('a gateway without an xpub is not built'), ['xpub' => '']);
$m->addGateway(5, new RuntimeException('boom'));
$m->addGateway(6, new Payment_Exception('The underpayment tolerance must be a number from 0 to 100.', null, 4003));
$m->rig->advance(30);
$calls = $m->rig->http->count('/addresses/history/all');
Box\Mod\Bitcoinsv\Service::onAfterAdminCronRun(new Box_Event($m->di));
assertEquals($calls + 1, $m->rig->http->count('/addresses/history/all'), 'The cron hook checks the pending payment of each gateway');
assertEquals(2, count($m->logged), 'A gateway without an xpub is skipped, the other failures are logged, the hook never throws');
assertTrue(str_starts_with($m->logged[0], 'error: Bitcoin SV (BSV): the cron check failed: boom'), 'The error line names the gateway family and the reason');
assertTrue(str_starts_with($m->logged[1] ?? '', 'error: Bitcoin SV (BSV): the cron check failed: The underpayment tolerance'), 'Saved settings that fail are logged, not skipped');
assertEquals([], array_keys($m->rig->db->models['Transaction'] ?? []), 'The cron hook writes no callback row');
$m->rig->advance(600);
Box\Mod\Bitcoinsv\Service::onAfterAdminCronRun(new Box_Event($m->di));
assertEquals(4, count($m->logged), 'A second failing cron run 10 minutes later logs its two lines again');
assertTrue(str_starts_with($m->logged[2], 'error: Bitcoin SV (BSV): the cron check failed: boom') && str_starts_with($m->logged[3], 'error: Bitcoin SV (BSV): the cron check failed: The underpayment tolerance'), 'Each run writes the same lines, at the same level');

// The gateway class is loaded in this process, so the case where it is missing runs in a separate PHP process
// with an empty library folder, a logger and a cache with its own clock.
$noAdapterDir = sys_get_temp_dir() . '/bsv-noadapter-' . getmypid();
@mkdir($noAdapterDir . '/library', 0777, true);
file_put_contents($noAdapterDir . '/run.php', <<<'PHP'
<?php
declare(strict_types=1);
define('PATH_LIBRARY', $argv[2] . '/library');
eval('namespace Pimple; class Container implements \ArrayAccess { private array $v = []; public function offsetExists($k): bool { return isset($this->v[$k]); } public function offsetGet($k): mixed { return $this->v[$k]; } public function offsetSet($k, $val): void { $this->v[$k] = $val; } public function offsetUnset($k): void { unset($this->v[$k]); } }');
eval('namespace FOSSBilling; interface InjectionAwareInterface {}');
eval('class Box_Event { public function __construct(private $di) {} public function getDi() { return $this->di; } }');
require $argv[1];
$GLOBALS['clock'] = 1_000_000;
$GLOBALS['lines'] = [];
$GLOBALS['saved'] = [];
$di = new Pimple\Container();
$di['logger'] = new class {
    public function __call(string $level, array $args): void
    {
        $GLOBALS['lines'][] = $level . ': ' . (string) ($args[0] ?? '');
    }
};
$di['cache'] = new class {
    public function getItem(string $key): object
    {
        return new class($key) {
            public int $until = 0;
            public function __construct(public string $key) {}
            public function isHit(): bool { return ($GLOBALS['saved'][$this->key] ?? 0) > $GLOBALS['clock']; }
            public function set(mixed $v): void {}
            public function expiresAfter(int $s): void { $this->until = $GLOBALS['clock'] + $s; }
        };
    }
    public function save(object $item): bool { $GLOBALS['saved'][$item->key] = $item->until; return true; }
    public function deleteItem(string $key): bool { unset($GLOBALS['saved'][$key]); return true; }
};
Box\Mod\Bitcoinsv\Service::onAfterAdminCronRun(new Box_Event($di));
$GLOBALS['clock'] += 600;
Box\Mod\Bitcoinsv\Service::onAfterAdminCronRun(new Box_Event($di));
echo json_encode(['loaded' => class_exists('Payment_Adapter_Bitcoinsv', false), 'lines' => $GLOBALS['lines']]);
PHP);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($noAdapterDir . '/run.php') . ' ' . escapeshellarg(realpath(__DIR__ . '/../module/Service.php')) . ' ' . escapeshellarg($noAdapterDir) . ' 2>&1', $noAdapterOut, $noAdapterCode);
$noAdapter = json_decode(implode("\n", $noAdapterOut), true);
@unlink($noAdapterDir . '/run.php');
@rmdir($noAdapterDir . '/library');
@rmdir($noAdapterDir);
assertTrue($noAdapterCode === 0 && is_array($noAdapter) && $noAdapter['loaded'] === false, 'Module without the gateway: the hook runs and finds no gateway class');
$skipped = 'info: Bitcoin SV (BSV): the payment gateway is not installed. The cron check was skipped.';
assertTrue(is_array($noAdapter) && $noAdapter['lines'] === [$skipped, $skipped], 'Module without the gateway: two cron runs 10 minutes apart write the info line twice');

$m = new ModuleRig();
$m->di['db'] = new class {
    public function find(): array
    {
        throw new RuntimeException('database gone');
    }
};
Box\Mod\Bitcoinsv\Service::onAfterAdminCronRun(new Box_Event($m->di));
assertTrue(count($m->logged) === 1 && str_contains($m->logged[0], 'database gone'), 'A failure in the hook itself is logged and not thrown');

$m = new ModuleRig();
$m->addGateway(3, $m->rig->adapter);
$m->rig->advance(1);
$called = 0;
$m->rig->http->route('POST', '/addresses/history/all', function () use (&$called) {
    $called++;

    return [200, '[]'];
});
Box\Mod\Bitcoinsv\Service::onAfterAdminCronRun(new Box_Event($m->di));
assertEquals(0, $called, 'No pending payment: no chain call');
assertTrue(Box\Mod\Bitcoinsv\Service::loadAdapter(), 'The module finds the gateway class');
assertTrue((new Box\Mod\Bitcoinsv\Service())->uninstall(), 'Uninstall succeeds and keeps the tables');

// ---- Guest status API ----
$m = new ModuleRig();
$m->rig->invoice(110);
$m->rig->html(110);
$m->addGateway(3, $m->rig->adapter);
$guest = $m->api(Box\Mod\Bitcoinsv\Api\Guest::class);
$token = callPrivate($m->rig->adapter, 'statusToken', 110, $m->rig->row(110)['address']);
$m->rig->advance(30);
$r = $guest->payment_status(['gateway_id' => 3, 'invoice_id' => 110, 'token' => $token, 'action' => '']);
assertTrue(($r['v'] ?? 0) === 1 && $r['state'] === 'waiting', 'A valid status request returns the view');
assertTrue(!isset($r['_history_ok']), 'Internal keys do not reach the browser');
assertEquals([], array_keys($m->rig->db->models['Transaction'] ?? []), 'A status request creates no transaction row');
foreach ([
    'wrong token' => ['gateway_id' => 3, 'invoice_id' => 110, 'token' => str_repeat('0', 32), 'action' => ''],
    'wrong gateway' => ['gateway_id' => 9, 'invoice_id' => 110, 'token' => $token, 'action' => ''],
    'unknown action' => ['gateway_id' => 3, 'invoice_id' => 110, 'token' => $token, 'action' => 'delete'],
    'no token' => ['gateway_id' => 3, 'invoice_id' => 110],
    'not an array' => 'x',
] as $label => $body) {
    $calls = count($m->rig->http->log);
    assertEquals(['stale' => true], $guest->payment_status($body), "Status request with {$label}: stale");
    assertEquals($calls, count($m->rig->http->log), "Status request with {$label}: no chain call");
}
assertEquals(['stale' => true], $guest->payment_status(['gateway_id' => 3, 'invoice_id' => 110, 'token' => $token, 'action' => 'check']), 'The check action no longer exists: stale');
$m->adapters[3] = new RuntimeException('adapter failed');
$r = $guest->payment_status(['gateway_id' => 3, 'invoice_id' => 110, 'token' => $token, 'action' => '']);
assertEquals(['error' => true], $r, 'A failure inside the gateway is not shown as an out-of-date page');

// ---- Admin setup check ----
$m = new ModuleRig();
$admin = $m->api(Box\Mod\Bitcoinsv\Api\Admin::class);
$r = $admin->test_setup(['gateway_id' => 7]);
assertTrue($r['checks'] === [] && $r['error'][0] === 'Click Update Gateway to save settings and then hit Test Setup', 'Unknown gateway: save the settings first');
$m->addGateway(8, $m->rig->adapter, ['xpub' => '']);
$r = $admin->test_setup(['gateway_id' => 8]);
assertTrue($r['error'][0] === 'Account extended public key (xpub) is not set. Please enter your Account extended public key (xpub) and hit Update Gateway to save changes' && $r['checks'] === [], 'Empty xpub: enter it and save');
$testRow = $m->addGateway(9, $m->rig->adapter, ['xpub' => Rig::XPUB, 'tpub' => '']);
$testRow->test_mode = 1;
$r = $admin->test_setup(['gateway_id' => 9]);
assertTrue(str_contains($r['error'][0], 'Test account extended public key (tpub) is not set') && $r['checks'] === [], 'Test Mode with an empty tpub: the tpub is asked for, the xpub is not used');
$m->addGateway(3, $m->rig->adapter);
$r = $admin->test_setup(['gateway_id' => 3, 'address' => '<script>']);
assertTrue(str_contains($r['error'][0], 'not valid'), 'A sample address with odd characters is refused');
$m->rig->http->route('GET', '/chain/info', fn () => [200, '{"blocks":977800}']);
$r = $admin->test_setup(['gateway_id' => 3, 'address' => Rig::ADDR0]);
assertEquals([], $r['error'], 'No error when the setup is complete');
$names = array_column($r['checks'], 'name');
assertEquals(['Module', 'Cron', 'xpub', 'Your address', 'Tables', 'Blockchain data', 'Price feed'], $names, 'One line each: module, cron, key, sample address, tables, chain data, price feed');
$byName = array_column($r['checks'], null, 'name');
assertTrue($byName['Tables']['ok'] === true && $byName['Tables']['message'] === '', 'Tables line: a tick when the tables are ready');
assertTrue($byName['Module']['ok'] === true && str_contains($byName['Module']['message'], 'version 1.0.1'), 'Module line: active and version');
assertTrue($byName['Cron']['ok'] === true && str_contains($byName['Cron']['message'], '2026-11-30 10:00:00'), 'Cron line: hooked and last run');
assertTrue($byName['xpub']['ok'] === true && $byName['xpub']['message'] === 'Valid for the live network.', 'xpub line: valid for the live network');
assertTrue($byName['Your address']['ok'] === true && $byName['Your address']['message'] === 'This address matches your xpub.', 'A sample address of the wallet is accepted');
assertTrue($byName['Blockchain data']['ok'] === true && $byName['Blockchain data']['message'] === '', 'Blockchain data: one mark, no text');
assertTrue(count($byName['Blockchain data']['details']) === 1 && str_starts_with($byName['Blockchain data']['details'][0], 'Bitails'), 'Blockchain data: the service that failed gets its own line, the others none');
assertTrue(!isset($byName['Addresses']) && !isset($byName['WhatsOnChain']) && !isset($byName['BananaBlocks']) && !isset($byName['Bitails']), 'No address list and no line for each service');
assertTrue($byName['Price feed']['ok'] === true && $byName['Price feed']['marks'] === [['label' => 'USD', 'ok' => true]] && $byName['Price feed']['details'] === [], 'Price feed: one mark for the one currency');
$r = $admin->test_setup(['gateway_id' => 3, 'address' => '1BoatSLRHtKNngkdXEeobR76b53LETtpyT']);
$byName = array_column($r['checks'], null, 'name');
assertTrue($byName['Your address']['ok'] === false && str_contains($byName['Your address']['message'], 'not one of m/0/0 to m/0/9') && str_contains($byName['Your address']['message'], 'account xpub'), 'A sample address of another wallet is refused with a hint');
foreach ([0, 5, 9] as $i) {
    $r = $admin->test_setup(['gateway_id' => 3, 'address' => Payment_Adapter_Bitcoinsv::deriveAddressFromXpub(Rig::XPUB, 0, $i)]);
    assertTrue(array_column($r['checks'], null, 'name')['Your address']['ok'] === true, "The sample address m/0/{$i} is accepted");
}
$r = $admin->test_setup(['gateway_id' => 3, 'address' => Payment_Adapter_Bitcoinsv::deriveAddressFromXpub(Rig::XPUB, 0, 10)]);
assertTrue(array_column($r['checks'], null, 'name')['Your address']['ok'] === false, 'The sample address m/0/10 is not accepted');
$r = $admin->test_setup(['gateway_id' => 3]);
assertTrue(!isset(array_column($r['checks'], null, 'name')['Your address']), 'No sample address: no address line');

// Exchange rate: one mark for each currency of FOSSBilling, the reason under it when there is no price
$m = new ModuleRig();
$m->addGateway(3, $m->rig->adapter);
$m->rig->dbal->currencies = ['USD', 'EUR', 'CHF'];
$m->rig->rates = ['USD' => 14.0, 'EUR' => 12.0];
$m->rig->http->route('GET', '/chain/info', fn () => [200, '{"blocks":977800}']);
$r = $m->api(Box\Mod\Bitcoinsv\Api\Admin::class)->test_setup(['gateway_id' => 3]);
$rates = array_column($r['checks'], null, 'name')['Price feed'];
assertEquals([['label' => 'USD', 'ok' => true], ['label' => 'EUR', 'ok' => true], ['label' => 'CHF', 'ok' => false]], $rates['marks'], 'Price feed: a mark for each currency, CHF without a price');
assertTrue($rates['ok'] === false && $rates['details'] === ['CHF: CoinGecko gave no price. BananaBlocks does not have CHF.'], 'Price feed: a cross and the reason for the currency without a price');
$m->rig->rates['CHF'] = 11.0;
$m->rig->cache->deleteItem('bsv_gateway.rate.fail.CHF');
$rates = array_column($m->api(Box\Mod\Bitcoinsv\Api\Admin::class)->test_setup(['gateway_id' => 3])['checks'], null, 'name')['Price feed'];
assertTrue($rates['ok'] === true && $rates['details'] === [], 'Price feed: all currencies priced');
$m->rig->rates['EUR'] = 99.0;
$callsBefore = $m->rig->http->count('coingecko.com');
$m->api(Box\Mod\Bitcoinsv\Api\Admin::class)->test_setup(['gateway_id' => 3]);
assertEquals($callsBefore + 1, $m->rig->http->count('coingecko.com'), 'Test setup asks CoinGecko once for all three currencies, also with saved prices');
assertEquals(['rate' => 99.0, 'source' => 'coingecko'], $m->rig->cache->getItem('bsv_gateway.rate.EUR')->get(), 'The new EUR price from that request is saved and used');
assertEquals(99.0, $m->rig->apiObject->rateQuote('EUR')['rate'], 'A payment page in EUR uses the new price');

// Tables: a schema error is shown with its message
$m = new ModuleRig();
$m->addGateway(3, $m->rig->adapter);
$m->rig->http->route('GET', '/chain/info', fn () => [200, '{"blocks":977800}']);
$m->rig->store->failSchema = 'Table bsv_gateway_invoice could not be created';
$tables = array_column($m->api(Box\Mod\Bitcoinsv\Api\Admin::class)->test_setup(['gateway_id' => 3])['checks'], null, 'name')['Tables'];
assertTrue($tables['ok'] === false && $tables['message'] === 'Table bsv_gateway_invoice could not be created', 'Tables line: a cross and the error message when the tables cannot be made');

// Blockchain data: a cross and one line for each service that failed
$m = new ModuleRig();
$m->addGateway(3, $m->rig->adapter);
$m->rig->http->route('GET', 'whatsonchain.com', fn () => [503, '']);
$m->rig->http->route('GET', 'bananablocks.com/api/v1/bsv', fn () => [200, '{"blocks":42}']);
$m->rig->http->route('GET', 'bitails.io', fn () => [429, '']);
$byName = array_column($m->api(Box\Mod\Bitcoinsv\Api\Admin::class)->test_setup(['gateway_id' => 3])['checks'], null, 'name');
assertTrue($byName['Blockchain data']['ok'] === true && count($byName['Blockchain data']['details']) === 2, 'One service answers: a mark, and a line for each of the two that failed');
assertTrue(str_starts_with($byName['Blockchain data']['details'][0], 'WhatsOnChain') && str_contains($byName['Blockchain data']['details'][1], 'Bitails is limiting requests'), 'The lines name the service and its error, in the fixed order');
$m->rig->http->route('GET', 'bananablocks.com/api/v1/bsv', fn () => [503, '']);
$byName = array_column($m->api(Box\Mod\Bitcoinsv\Api\Admin::class)->test_setup(['gateway_id' => 3])['checks'], null, 'name');
assertTrue($byName['Blockchain data']['ok'] === false && count($byName['Blockchain data']['details']) === 3, 'No service answers: a cross and three lines');

// No Confirmations line for any speed, also for a saved High Speed
foreach (['SPEED_HIGH', 'SPEED_MEDIUM', 'SPEED_LOWMEDIUM', 'SPEED_LOW'] as $speed) {
    $m = new ModuleRig(['policy_speed' => $speed]);
    $m->addGateway(3, $m->rig->adapter);
    $m->rig->http->route('GET', '/chain/info', fn () => [200, '{"blocks":977800}']);
    $byName = array_column($m->api(Box\Mod\Bitcoinsv\Api\Admin::class)->test_setup(['gateway_id' => 3])['checks'], null, 'name');
    assertTrue(!isset($byName['Confirmations']), "{$speed}: no Confirmations line");
}

// Test Mode: the tpub is checked
$tpubKey = 'tpubD8eQVK4Kdxg3gHrF62jGP7dKVCoYiEB8dFSpuTawkL5YxTus5j5pf83vaKnii4bc6v2NVEy81P2gYrJczYne3QNNwMTS53p5uzDyHvnw2jm';
$m = new ModuleRig(['xpub' => 'x', 'tpub' => $tpubKey, 'test_mode' => 1]);
$row = $m->addGateway(3, $m->rig->adapter, ['xpub' => Rig::XPUB, 'tpub' => $tpubKey]);
$row->test_mode = 1;
$m->rig->http->route('GET', '/chain/info', fn () => [200, '{"blocks":977800}']);
$byName = array_column($m->api(Box\Mod\Bitcoinsv\Api\Admin::class)->test_setup(['gateway_id' => 3])['checks'], null, 'name');
assertTrue($byName['tpub']['ok'] === true && $byName['tpub']['message'] === 'Valid for the test network.' && !isset($byName['xpub']), 'Test Mode: the tpub line says the test network');

// The module is off in the database and the hook is missing: crosses with a hint
$m = new ModuleRig();
$m->addGateway(3, $m->rig->adapter);
$m->dbal = ['ext' => false, 'hook' => false];
$m->lastCron = null;
$m->rig->http->route('GET', '/chain/info', fn () => [200, '{"blocks":977800}']);
$byName = array_column($m->api(Box\Mod\Bitcoinsv\Api\Admin::class)->test_setup(['gateway_id' => 3])['checks'], null, 'name');
assertTrue($byName['Module']['ok'] === false && $byName['Cron']['ok'] === false, 'Module not active and hook missing: crosses with a hint');
assertTrue($byName['Module']['message'] === 'Not active. Activate Bitcoin SV (BSV) under Extensions in the admin area.', 'Module line: the hint names the Extensions page');
assertEquals("Not hooked into FOSSBilling's cron. Deactivate and activate the Bitcoin SV (BSV) module again.", $byName['Cron']['message'], 'Cron line: not hooked');
$panel = callPrivate(Payment_Adapter_Bitcoinsv::class, 'setupPanel');
assertTrue(str_contains($panel, "document.addEventListener('submit'") && str_contains($panel, '{ edited = false; }'), 'Saving the gateway form counts as saved, because FOSSBilling saves it without a reload');
assertTrue(str_contains($panel, 'code(err) !== 715') && str_contains($panel, "post('extension/activate', { type: 'mod', id: 'bitcoinsv' })"), 'When the module is not active, Test setup activates it once and tests again');
assertTrue(str_contains($panel, "'#b26205'") && str_contains($panel, 'c.warn'), 'The panel paints a warning orange');
assertTrue(str_contains($panel, '>Test Setup</button>') && str_contains($panel, "'Click Update Gateway to save settings and then hit Test Setup'") && str_contains($panel, "'Testing Bitcoin SV (BSV) setup...'") && str_contains($panel, "'Test Setup failed before it could complete. Check that the Bitcoin SV (BSV) module is active and your admin session is still valid.'"), 'The panel has the Test Setup button, the save hint, the progress text and the failure text');
assertTrue(!str_contains($panel, 'Next invoice address') && !str_contains($panel, 'Please check that your wallet'), 'The panel has no address list');

// Test setup switches the module on again when it is off
$m = new ModuleRig();
$m->addGateway(3, $m->rig->adapter);
$m->rig->db->models['Extension'] = [];
$m->rig->http->route('GET', '/chain/info', fn () => [200, '{"blocks":977800}']);
$m->api(Box\Mod\Bitcoinsv\Api\Admin::class)->test_setup(['gateway_id' => 3]);
$ext = $m->rig->db->findOne('Extension', '', ['mod', 'bitcoinsv']);
assertTrue($ext !== null && $ext->status === 'installed' && $m->rig->hook->connects === 1, 'Test setup writes the module row again and connects its listeners');

// ---- Module files ----
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bsv-mod-' . bin2hex(random_bytes(4));
$src = __DIR__ . '/../module';
$dest = $tmp . '/modules/Bitcoinsv';
assertTrue(Payment_Adapter_Bitcoinsv::ensureModuleFiles($src, $dest), 'A missing module folder is written');
foreach (['manifest.json', 'Service.php', 'Api/Guest.php', 'Api/Admin.php'] as $f) {
    assertTrue(is_file($dest . '/' . $f) && hash_file('sha256', $dest . '/' . $f) === hash_file('sha256', $src . '/' . $f), "Copied: {$f}");
}
touch($dest . '/Service.php', 1_000_000);
assertTrue(Payment_Adapter_Bitcoinsv::ensureModuleFiles($src, $dest) && filemtime($dest . '/Service.php') === 1_000_000, 'A current module is left alone');
file_put_contents($dest . '/Api/Guest.php', '<?php // old');
assertTrue(Payment_Adapter_Bitcoinsv::ensureModuleFiles($src, $dest) && hash_file('sha256', $dest . '/Api/Guest.php') === hash_file('sha256', $src . '/Api/Guest.php'), 'An outdated module is replaced');
$foreign = $tmp . '/modules/Other';
mkdir($foreign, 0775, true);
file_put_contents($foreign . '/Service.php', '<?php namespace Box\Mod\Other; class Service {}');
assertTrue(!Payment_Adapter_Bitcoinsv::ensureModuleFiles($src, $foreign) && !is_file($foreign . '/manifest.json') && !is_file($foreign . '/Api/Guest.php'), 'A folder that is not ours is refused and nothing is written');
$broken = $tmp . '/modules/Broken';
mkdir($broken, 0775, true);
file_put_contents($broken . '/Api', 'a file where a folder must go');
file_put_contents($broken . '/Service.php', '<?php namespace Box\Mod\Bitcoinsv; class Service {}');
assertTrue(!Payment_Adapter_Bitcoinsv::ensureModuleFiles($src, $broken) && !is_file($broken . '/manifest.json'), 'A failed copy writes no manifest, so the next page view tries again');
$half = $tmp . '/modules/Half';
mkdir($half . '/Api', 0775, true);
copy($src . '/Api/Admin.php', $half . '/Api/Admin.php');
assertTrue(Payment_Adapter_Bitcoinsv::ensureModuleFiles($src, $half) && is_file($half . '/Service.php') && is_file($half . '/manifest.json'), 'A copy that stopped before Service.php is written again');
$named = $tmp . '/modules/Named';
mkdir($named, 0775, true);
file_put_contents($named . '/manifest.json', '{"id":"another"}');
assertTrue(!Payment_Adapter_Bitcoinsv::ensureModuleFiles($src, $named) && !is_file($named . '/Service.php'), 'A folder whose manifest names another module is refused');
$bundled = json_decode((string) file_get_contents($src . '/manifest.json'), true);
$root = json_decode((string) file_get_contents(__DIR__ . '/../manifest.json'), true);
assertEquals($root['version'], $bundled['version'], 'The module version equals the gateway version');
assertTrue($bundled['id'] === 'bitcoinsv' && $bundled['type'] === 'mod' && $bundled['minimum_fossbilling_version'] === '0.8.9', 'Module manifest: id, type, minimum FOSSBilling');
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir($tmp);

// ---- Page texts ----
$rig = new Rig();
$labels = callPrivate($rig->adapter, 'labels');
$messages = [];
foreach (array_keys($labels) as $k) {
    if (str_ends_with($k, '_detail')) {
        $messages[] = substr($k, 0, -7);
    }
}
foreach (['waiting', 'seen', 'finalizing', 'finalizing_late', 'partial', 'closed_short', 'closed_late', 'closed_unconfirmed', 'invoice_expired', 'paid', 'closed_paid', 'closed_other'] as $msg) {
    assertTrue(in_array($msg, $messages, true) && $labels[$msg] !== '' && $labels[$msg . '_detail'] !== '', "Status line and sentence exist for {$msg}");
}
foreach (['expired'] as $msg) {
    assertTrue($labels[$msg] !== '' && !isset($labels[$msg . '_detail']), "A heading and no sentence for {$msg}");
}
assertTrue(array_filter(array_keys($labels), static fn (string $k): bool => str_contains($k, '_zero') || str_contains($k, 'partial_unknown')) === [] && !isset($labels['new_price']) && !isset($labels['expired_detail']), 'No 0-confirmation texts, no partial_unknown, no Get a new price');
foreach (['not_ready_chain', 'not_ready_rate', 'zero_total', 'unavailable'] as $msg) {
    assertTrue($labels[$msg] !== '' && !isset($labels[$msg . '_detail']), "One sentence and no heading for {$msg}");
}
assertEquals('Crypto payment is not available right now. Please try again in a minute or choose another payment method.', $labels['not_ready_chain'], 'Data services down: one plain sentence');
assertEquals($labels['not_ready_chain'], $labels['not_ready_rate'], 'No exchange rate: the same sentence');
assertEquals('This invoice is not awaiting payment.', $labels['zero_total'], 'Zero total sentence');
assertEquals('Keep this page open while we confirm your payment.', $labels['waiting_detail'], 'Waiting sentence');
assertEquals('Your previous crypto payment was below the required amount and did not settle this invoice. Contact the merchant regarding the earlier payment.', $labels['closed_short_detail'], 'Short at the deadline: the customer text');
assertEquals('Your previous transaction was reverted or dropped and did not settle this invoice.', $labels['dropped_banner'], 'Dropped banner');
assertEquals('Connection issue. Retrying.', $labels['offline'], 'Connection text');
assertEquals('Still pending. Please check your invoice later.', $labels['stopped'], 'Stopped text');
assertEquals('This payment changed while the page was open. Reload the page and try again.', $labels['stale'], 'Changed-page text');
assertTrue(!isset($labels['check_again']) && !isset($labels['delayed']) && !isset($labels['help']), 'No Check again, delayed or help text');
assertEquals('Awaiting payment', $labels['waiting'], 'Waiting status line');
assertEquals('Payment detected, confirming', $labels['seen'], 'Seen status line');
assertEquals('You can safely close this page. Your invoice will be marked paid after 1 confirmation.', $labels['seen_detail'], 'Seen sentence always says the page can be closed');
assertEquals($labels['seen_detail'], $labels['finalizing_detail'], 'Finalizing says the same');
assertEquals('Amount was short', $labels['partial'], 'Partial status line');
assertEquals('Payment confirmed', $labels['paid'], 'Paid status line');
assertEquals('The price quote for your order has expired.', $labels['expired'], 'Expired status line');
assertEquals('Invoice Expired', $labels['invoice_expired'], 'Invoice Expired heading');
assertEquals('An invoice is only valid for 15 minutes. Return to the store if you would like to resubmit a payment.', $labels['invoice_expired_detail'], 'Invoice Expired body, the minutes and the shop filled in');
assertEquals('This invoice will expire in :time', $labels['time_left'], 'Countdown line');
assertEquals('1 BSV = :rate :currency, updates in :time', $labels['rate_line_refresh'], 'Rate line of a price that is set again');
assertEquals('View invoice', $labels['continue'], 'The button after payment says View invoice');
assertEquals('Payment received, amount was short', $labels['closed_short'], 'Short at the deadline: heading');
assertEquals('Invoice Expired', $labels['closed_late'], 'Paid late: heading');
assertEquals('Invoice Expired', $labels['closed_unconfirmed'], 'Not confirmed in time: heading');
assertEquals('Invoice Paid', $labels['closed_paid'], 'Paid invoice heading');
assertEquals('This invoice is paid.', $labels['closed_paid_detail'], 'Paid invoice sentence');
assertEquals('Please send :due BSV to the address above.', $labels['partial_detail'], 'Partial: the amount still due');
assertEquals("Your payment is confirmed on the network, but the invoice hasn't updated yet. It's safe to close this page. If it isn't marked paid within a few minutes, please contact support with Txn ID :txid.", $labels['finalizing_late_detail'], 'Finalizing for long: the Txn ID is named');
$txid = str_repeat('ab', 32);
assertEquals('... Txn ID ' . substr($txid, 0, 10) . "\u{2026}" . substr($txid, -6) . '.', callPrivate(Payment_Adapter_Bitcoinsv::class, 'fillLabel', '... Txn ID :txid.', ['txid' => $txid]), 'The Txn ID is filled in short');
assertEquals('Txn ID unavailable.', callPrivate(Payment_Adapter_Bitcoinsv::class, 'fillLabel', 'Txn ID :txid.', ['txid' => null]), 'No transaction: unavailable');
$script = callPrivate(Payment_Adapter_Bitcoinsv::class, 'script');
assertTrue(str_contains($script, 'if (!finalSince) { finalSince = Date.now(); }') && str_contains($script, "if (Date.now() - finalSince >= 180000) { msg = 'finalizing_late'; }"), 'The page shows the late text after it has shown a finalizing message for 3 minutes');
assertTrue(str_contains($script, '} else { finalSince = 0; }'), 'The 3 minutes start again after any other message');
$rig->invoice(120);
$html = $rig->html(120);
assertTrue(str_contains($html, 'BSV address') && str_contains($html, 'The invoice is marked paid after 1 confirmation.') && str_contains($html, 'Awaiting payment'), 'The page shows the address label, the confirmation note and the status line');
$rig0 = new Rig(['policy_speed' => 'SPEED_HIGH']);
$rig0->invoice(121);
$html0 = $rig0->html(121);
assertTrue(str_contains($html0, 'The invoice is marked paid after 1 confirmation.') && !str_contains($html0, 'as soon as it is seen on the network'), 'A saved High Speed: the note says after 1 confirmation');
assertTrue(str_contains(callPrivate($rig0->adapter, 'labels')['seen_detail'], 'after 1 confirmation.'), 'A saved High Speed: the seen text says after 1 confirmation');

// ---- A confirmed-only provider ----
$bitailsRig = function (): Rig {
    $rig = new Rig();
    $rig->invoice(130);
    $rig->html(130);

    return $rig;
};
$takeDown = function (Rig $rig): void {
    $rig->http->route('POST', 'whatsonchain.com', fn () => [503, '']);
    $rig->http->route('GET', 'whatsonchain.com', fn () => [503, '']);
    $rig->http->route('POST', 'bananablocks.com', fn () => [503, '']);
    $rig->http->route('GET', 'bananablocks.com', fn () => [503, '']);
    $rig->http->route('POST', '/address/history/multi', function (string $url, array $o) use ($rig) {
        $rows = [];
        foreach ($o['json']['addresses'] as $a) {
            foreach ($rig->chain->txs as $txid => $tx) {
                foreach ($tx['outs'] as [$addr]) {
                    if ($addr === $a) {
                        $rows[] = ['address' => $a, 'txid' => $txid, 'blockheight' => $tx['height'] ?? 0, 'time' => $tx['time']];
                    }
                }
            }
        }

        return [201, json_encode($rows)];
    });
    $rig->http->route('POST', '/tx/multi', function (string $url, array $o) use ($rig) {
        $out = [];
        foreach ($o['json']['txsIds'] as $txid) {
            $tx = $rig->chain->txs[$txid] ?? null;
            if ($tx === null) {
                $out[] = null;
                continue;
            }
            $outputs = [];
            foreach ($tx['outs'] as $i => [$addr, $sats]) {
                $outputs[] = ['index' => $i, 'satoshis' => $sats, 'script' => '76a914' . Payment_Adapter_Bitcoinsv::addressToPubKeyHashHex($addr) . '88ac'];
            }
            $out[] = ['txid' => $txid, 'blockheight' => $tx['height'], 'blocktime' => $tx['time'], 'confirmations' => $tx['height'] === null ? 0 : max(1, $rig->chain->tip - $tx['height'] + 1), 'outputs' => $outputs, 'inputs' => []];
        }

        return [201, json_encode($out)];
    });
    $rig->http->route('GET', '/network/info', fn () => [200, json_encode(['blocks' => $rig->chain->tip])]);
};

$rig = $bitailsRig();
$addr = $rig->row(130)['address'];
$txid = $rig->pay($addr, 71_428_572, true);
$takeDown($rig);
$rig->advance(61);
$rig->cache->deleteItem('bsv_gateway.tip.main');
$rig->recheck();
$rig->advance(61);
$r = $rig->poll(130);
assertTrue(count($rig->store->listOutputs((int) $rig->row(130)['id'])) === 1, 'A confirmed payment is read from Bitails while the other providers are down');
assertEquals('paid', $r['state'], 'The confirmed payment settles through Bitails');
assertEquals(1, count($rig->store->credits), 'One credit');

$rig = $bitailsRig();
$addr = $rig->row(130)['address'];
$txid = $rig->pay($addr, 71_428_572, false);
$rig->advance(61);
$rig->poll(130);
assertEquals(1, count($rig->store->listOutputs((int) $rig->row(130)['id'])), 'The unconfirmed payment was seen by WhatsOnChain');
$stamp = (int) $rig->row(130)['last_check_ok_at'];
$takeDown($rig);
$rig->chain->drop($txid);
$rig->advance(300);
$rig->recheck();
$out = $rig->store->listOutputs((int) $rig->row(130)['id']);
assertTrue((int) $out[0]['present'] === 1 && $out[0]['missing_since'] === null, 'A Bitails answer does not mark an unconfirmed payment as gone');
assertEquals($stamp, (int) $rig->row(130)['last_check_ok_at'], 'A Bitails-only answer does not stamp a good check');
$rig->advance(61);
$r = $rig->poll(130);
assertTrue($r['delayed'] === true && $r['state'] === 'seen', 'The page shows the delay and keeps the payment');

$rig = $bitailsRig();
$rig->invoice(131);
$takeDown($rig);
$view = $rig->pageData($rig->html(131));
assertTrue($rig->row(131) === null && $view['address'] === null && $view['msg'] === 'not_ready_chain', 'A Bitails-only answer cannot read the history of an address: no row, the page is not ready and shows no address');

// A Bitails transaction answer that lists only part of the outputs never hides a payment.
// The invoice is paid by output 150 of a 151-output transaction, as in a batch withdrawal.
$cutRun = function (bool $cut): array {
    $rig = new Rig();
    $rig->invoice(132);
    $rig->html(132);
    $addr = $rig->row(132)['address'];
    $other = Payment_Adapter_Bitcoinsv::deriveAddressFromXpub(Rig::XPUB, 1, 0);
    $outs = array_fill(0, 150, [$other, 1000]);
    $outs[] = [$addr, 71_428_572];
    $rig->chain->tip++;
    $txid = $rig->chain->addTx($outs, $rig->chain->tip, $rig->now);
    $rig->cache->deleteItem('bsv_gateway.tip.main');
    $rig->chain->failNext('txs', '503', 1);
    $rig->http->route('POST', 'bananablocks.com', fn () => [503, '']);
    $rig->http->route('POST', '/tx/multi', function (string $url, array $o) use ($rig, $cut) {
        $out = [];
        foreach ($o['json']['txsIds'] as $id) {
            $tx = $rig->chain->txs[$id];
            $outputs = [];
            foreach ($tx['outs'] as $i => [$a, $sats]) {
                if ($cut && $i >= 100) {
                    break;
                }
                $outputs[] = ['index' => $i, 'satoshis' => $sats, 'script' => '76a914' . Payment_Adapter_Bitcoinsv::addressToPubKeyHashHex($a) . '88ac', 'partialScript' => false];
            }
            $out[] = ['txid' => $id, 'blockheight' => $tx['height'], 'blocktime' => $tx['time'], 'confirmations' => 1,
                'outputsCount' => count($tx['outs']), 'partialOutputs' => $cut, 'outputs' => $outputs,
                'inputsCount' => 0, 'partialInputs' => false, 'inputs' => []];
        }

        return [201, json_encode($out)];
    });
    $rig->advance(61);
    $rig->recheck();
    $first = ['outputs' => count($rig->store->listOutputs((int) $rig->row(132)['id'])), 'nomatch' => in_array($txid, json_decode((string) $rig->row(132)['nomatch_txids'], true) ?: [], true)];
    $rig->advance(300);
    $rig->recheck();

    return [$rig, $first];
};
[$rig, $first] = $cutRun(true);
assertTrue($first['outputs'] === 0 && $first['nomatch'] === false, 'A Bitails answer with partialOutputs is not read: the transaction is not marked as paying nothing');
assertEquals('paid', $rig->db->load('Invoice', 132)->status, 'On the next check WhatsOnChain gives the whole transaction and the invoice is paid');
assertEquals(1, count($rig->store->credits), 'One credit');
[$rig, $first] = $cutRun(false);
assertTrue($first['outputs'] === 1, 'A complete Bitails transaction answer records the payment at once');
assertEquals('paid', $rig->db->load('Invoice', 132)->status, 'and the invoice is paid');

// When only Bitails answers, the wait between checks grows as for any other failure.
$rig = new Rig();
$rig->invoice(133);
$rig->html(133);
$rig->pay($rig->row(133)['address'], 71_428_572, false);
$rig->advance(21);
$rig->poll(133);
$takeDown($rig);
$bitailsHistory = function () use ($rig): int {
    return $rig->http->count('/address/history/multi');
};
$rig->advance(61);
$v = $rig->poll(133);
$row = $rig->row(133);
assertTrue((int) $row['check_errors'] === 1 && (int) $row['next_check_at'] - $rig->now >= 30, 'A Bitails-only answer keeps the wait of a failed check');
assertTrue($v['delayed'] === true && $v['retry_in'] >= 30, 'The page shows the delay and polls later');
$start = $rig->now;
$before = $bitailsHistory();
$nextCron = $rig->now + 300;
while ($rig->now - $start < 3600) {
    $rig->advance(max(1, (int) $v['retry_in']));
    if ($rig->now >= $nextCron) {
        $rig->recheck();
        $nextCron += 300;
    }
    $v = $rig->poll(133);
}
$calls = $bitailsHistory() - $before;
assertTrue($calls <= 24, "One open page and a cron run every 5 minutes ask Bitails at most 24 times an hour (asked {$calls} times)");
$out = $rig->store->listOutputs((int) $rig->row(133)['id']);
assertTrue(count($out) === 1 && (int) $out[0]['present'] === 1, 'The unconfirmed payment stays recorded');

$rig = new Rig();
$rig->invoice(134);
$rig->html(134);
$rig->db->load('Invoice', 134)->status = 'cancelled';
$takeDown($rig);
$rig->advance(30);
$rig->poll(134);
$row = $rig->row(134);
assertTrue($row['state'] === 'open' && (int) $row['check_errors'] === 1 && (int) $row['next_check_at'] > $rig->now, 'A closed invoice is not closed on a Bitails-only answer, and the next check waits');
$calls = $rig->http->count('/address/history/multi');
$rig->advance(5);
$rig->poll(134);
assertEquals($calls, $rig->http->count('/address/history/multi'), 'No Bitails call before the wait is over');

// A payment that dropped out of the answers blocks a new price, and the page offers none.
$rig = new Rig();
$rig->invoice(135);
$rig->html(135);
$addr = $rig->row(135)['address'];
$txid = $rig->pay($addr, 71_428_572, false);
$rig->advance(21);
$rig->poll(135);
$rig->chain->drop($txid);
$t0 = $rig->now;
$v = null;
while ($rig->now - $t0 < 1500) {
    $rig->advance(20);
    $v = $rig->poll(135);
}
$out = $rig->store->listOutputs((int) $rig->row(135)['id']);
assertTrue((int) $out[0]['present'] === 0 && $v['state'] === 'expired', 'After 25 minutes without the payment in the answers the price is shown as expired');
assertEquals(false, $v['can_requote'], 'No new price while a payment is recorded for the address');
$quote = $rig->row(135)['quote_at'];
$rig->adapter->pageStatus(135, callPrivate($rig->adapter, 'statusToken', 135, $addr), 'requote');
assertEquals($quote, $rig->row(135)['quote_at'], 'A requote request changes nothing while a payment is recorded');
assertEquals('invoice_expired', $v['msg'], 'A recorded payment that dropped: no new price is possible, the page shows Invoice Expired');
$rig->system->company = ['name' => 'Example Shop', 'email' => 'billing@example.test'];
$html = $rig->html(135);
assertTrue(str_contains($html, 'Invoice Expired') && str_contains($html, 'An invoice is only valid for 15 minutes. Return to Example Shop if you would like to resubmit a payment.'), 'The card has the Invoice Expired heading and body');
assertTrue(str_contains($html, '<a id="bsv-pay-contact" href="mailto:billing@example.test">Contact us</a>'), 'The card has the contact link');

// ---- The rate line and the countdown --------------------------------------------------------------------------------------
$rig = new Rig();
$rig->invoice(136);
$html = $rig->html(136);
$view = $rig->pageData($html);
assertTrue($view['refreshes'] === true && str_contains($html, 'id="bsv-pay-rate">1 BSV = 14.00 USD</div>') && !str_contains($html, 'updates in 15:00'), 'A waiting price that is set again: without JavaScript the page prints the plain rate line, no update time');
assertTrue($view['labels']['rate_line_refresh'] === '1 BSV = :rate :currency, updates in :time' && $view['deadline'] - $view['now'] === 900, 'The script gets the rate line with the update time and the 15:00 countdown');
$script = callPrivate(Payment_Adapter_Bitcoinsv::class, 'script');
assertTrue(str_contains($script, "rate.textContent = view.rate ? String((view.refreshes && counting ? L.rate_line_refresh : L.rate_line) || '')") && str_contains($script, "render(data, '');\n  setInterval(tick, 1000);"), 'The script switches to the rate line with the update time as soon as the page loads');
assertTrue(str_contains($html, '<div id="bsv-pay-countdown" class="small text-muted mt-2"></div>'), 'No separate countdown line on such a row');
$rig->pay($rig->row(136)['address'], 30_000_000, false);
$rig->advance(61);
$html = $rig->html(136);
$view = $rig->pageData($html);
assertTrue($view['state'] === 'partial' && $view['refreshes'] === false && str_contains($html, 'id="bsv-pay-rate">1 BSV = 14.00 USD</div>') && str_contains($html, 'This invoice will expire in ' . sprintf('%02d:%02d', intdiv($view['deadline'] - $view['now'], 60), ($view['deadline'] - $view['now']) % 60)), 'A partial row: the plain rate line and the expiry countdown');
$rig = new Rig();
$rig->invoice(137);
$rig->html(137);
$rig->store->insertOutput(['bsv_invoice_id' => (int) $rig->row(137)['id'], 'txid' => hash('sha256', 'gone'), 'vout' => 0, 'sats' => 5, 'first_seen_at' => $rig->now, 'prev_check_at' => null,
    'last_seen_at' => $rig->now, 'present' => 0, 'height' => null, 'block_time' => null, 'created_at' => '', 'updated_at' => '']);
$rig->advance(30);
$html = $rig->html(137);
$view = $rig->pageData($html);
assertTrue($view['state'] === 'waiting' && $view['refreshes'] === false && str_contains($html, 'id="bsv-pay-rate">1 BSV = 14.00 USD</div>') && str_contains($html, 'This invoice will expire in 14:30'), 'A waiting row with a dropped payment: the plain rate line and the expiry countdown');
$script = callPrivate(Payment_Adapter_Bitcoinsv::class, 'script');
assertTrue(str_contains($script, 'if (counting && view.refreshes && left === 0 && zeroFor !== view.deadline) { zeroFor = view.deadline; poll(\'\'); }'), 'The page checks at once when the countdown of a price that is set again ends');

// ---- The address-only QR code -----------------------------------------------------------------------------------------------
$rig = new Rig();
$rig->invoice(138);
$html = $rig->html(138);
$view = $rig->pageData($html);
assertEquals(Payment_Adapter_Bitcoinsv_Qr::bits($view['address']), $view['qr_address'], 'qr_address is the QR code of the bare address');
assertEquals(Payment_Adapter_Bitcoinsv_Qr::bits($view['uri']), $view['qr'], 'qr stays the QR code of the payment link');
assertTrue(str_contains($html, 'data-bsv-qr="address" aria-pressed="false" aria-label="Show QR Code without value">ADDRESS</button>'), 'An ADDRESS button');
assertTrue(str_contains($html, 'class="btn btn-outline-secondary active" data-bsv-qr="amount" aria-pressed="true" aria-label="Show QR Code with value">WITH AMOUNT</button>'), 'A WITH AMOUNT button, active first');
$poll = $rig->poll(138);
assertTrue($poll['qr'] !== null && $poll['qr_address'] !== null, 'The status answer carries both QR codes');
$rig->advance(1000);
$poll = $rig->poll(138);
assertTrue($poll['state'] === 'expired' && $poll['qr'] === null && $poll['qr_address'] === null, 'No address shown: no QR code of either kind');
$card = callPrivate($rig->adapter, 'renderCard', $poll, $rig->row(138), '0138');
assertTrue(str_contains($card, 'id="bsv-pay-qr-switch" class="btn-group btn-group-sm mb-2" role="group" hidden'), 'No address shown: the switch is hidden');

// ---- The contact link on every state ----------------------------------------------------------------------------------------
$pages = [['waiting', 'waiting'], ['expired', 'expired'], ['partial', 'partial'], ['seen', 'seen'], ['seen', 'finalizing'], ['paid', 'paid'],
    ['closed', 'closed_paid'], ['closed', 'closed_other'], ['closed', 'closed_short'], ['closed', 'closed_late'], ['closed', 'closed_unconfirmed'], ['expired', 'invoice_expired'],
    ['not_ready', 'not_ready_rate'], ['unavailable', 'unavailable']];
foreach ([['name' => 'Example Shop', 'email' => 'billing@example.test'], ['name' => 'Example Shop', 'email' => '']] as $company) {
    $rig = new Rig();
    $rig->system->company = $company;
    foreach ($pages as [$state, $msg]) {
        $card = callPrivate($rig->adapter, 'renderCard', callPrivate($rig->adapter, 'plainView', $state, $msg), null, '0042');
        $has = str_contains($card, '<a id="bsv-pay-contact" href="mailto:billing@example.test">Contact us</a>');
        assertTrue($company['email'] !== '' ? $has && substr_count($card, 'bsv-pay-contact') === 1 : !str_contains($card, 'bsv-pay-contact'), ($company['email'] !== '' ? 'With' : 'Without') . " a company email, {$msg}: " . ($company['email'] !== '' ? 'one Contact us link' : 'no link'));
    }
}

// ---- Amounts with the decimals of the currency ----------------------------------------------------------------------------
foreach ([['JPY', 1500.0, 2000.4, '1500', '2000'], ['KWD', 3.5, 4.25, '3.500', '4.250'], ['USD', 10.0, 14.0, '10.00', '14.00']] as [$cur, $total, $rate, $fiat, $shown]) {
    $rig = new Rig();
    $rig->setRate($rate, $cur);
    $rig->invoice(139, $total, ['currency' => $cur]);
    $html = $rig->html(139);
    $view = $rig->pageData($html);
    assertTrue($view['fiat_total'] === $fiat && $view['rate'] === $shown, "{$cur}: the total {$fiat} and the rate {$shown}");
    assertTrue(str_contains($html, '>' . $fiat . ' ' . $cur . '<') && str_contains($html, 'id="bsv-pay-rate">1 BSV = ' . $shown . ' ' . $cur . '</div>'), "{$cur}: the card shows {$fiat} {$cur} and the rate line with the same decimals");
}

// ---- No cap on the number of payments to one address --------------------------------------------------------------------------
$rig = new Rig();
$rig->invoice(150);
$rig->html(150);
$addr = $rig->row(150)['address'];
for ($i = 0; $i < 250; $i++) {
    $rig->chain->addTx([[$addr, 285_715]], $rig->chain->tip + 1, $rig->now);
}
$rig->chain->tip++;
$rig->cache->deleteItem('bsv_gateway.tip.main');
for ($i = 0; $i < 15 && $rig->row(150)['state'] === 'open'; $i++) {
    $rig->advance(25);
    $rig->poll(150);
}
assertEquals(250, count($rig->store->listOutputs((int) $rig->row(150)['id'])), '250 payments to one address: all are recorded, over several checks');
assertTrue($rig->row(150)['state'] === 'paid' && $rig->db->models['Invoice'][150]->status === 'paid', 'The invoice settles');
assertTrue(array_filter($rig->logger->lines, static fn (string $l): bool => str_contains($l, 'outputs. Check it by hand')) === [], 'No review and no log line about the number of outputs');

// ---- Log line when no provider answers a cron pass ----
$rig = new Rig();
$rig->invoice(140);
$rig->html(140);
$rig->http->route('POST', 'whatsonchain.com', fn () => [503, '']);
$rig->http->route('POST', 'bananablocks.com', fn () => [503, '']);
$rig->http->route('POST', 'bitails.io', fn () => [503, '']);
$rig->advance(300);
$rig->recheck();
$lines = array_values(array_filter($rig->logger->lines, fn (string $l) => str_contains($l, 'no chain data provider answered')));
assertEquals(1, count($lines), 'All providers down in a cron pass: one error line');
assertTrue(str_starts_with($lines[0], 'error: Bitcoin SV (BSV): no chain data provider answered. Pending payments are checked again on the next cron run.'), 'The line says what happens next');
$rig->advance(400);
$rig->recheck();
$lines = array_values(array_filter($rig->logger->lines, fn (string $l) => str_contains($l, 'no chain data provider answered')));
assertEquals(1, count($lines), 'The line is written once an hour');
$rig->advance(3700);
$rig->recheck();
$lines = array_values(array_filter($rig->logger->lines, fn (string $l) => str_contains($l, 'no chain data provider answered')));
assertEquals(2, count($lines), 'After an hour it is written again');

// ---- Module activation: every time the module is found off ----------------------------------------------------------
$bundledVersion = (string) $bundled['version'];
$setCopyError = static function (?string $message): void {
    (new ReflectionProperty(Payment_Adapter_Bitcoinsv::class, 'moduleError'))->setValue(null, $message);
};
$fresh = static function (): Rig {
    $rig = new Rig();
    $rig->db->models['Extension'] = [];

    return $rig;
};
$offLines = static fn (Rig $rig): int => count(array_filter($rig->logger->lines, static fn (string $l): bool => str_contains($l, 'automatic companion-module install failed')));
$extOf = static fn (Rig $rig): ?object => $rig->db->findOne('Extension', '', ['mod', 'bitcoinsv']);

// (1) no row: the module is switched on
$rig = $fresh();
assertTrue(callPrivate($rig->adapter, 'ensureInstalled') === true, 'No row: the module counts as active');
$ext = $extOf($rig);
assertTrue($ext !== null && $ext->status === 'installed' && $ext->version === $bundledVersion, 'No row: the row is created installed at the bundled version');
assertEquals(1, $rig->hook->connects, 'No row: the cron listener is connected once');
assertTrue(!array_key_exists('bsv_gateway_module_auto', $rig->system->params), 'No setting is written to remember a first activation');

// (2) the module was switched off again and again: it is switched on every time
$rig = $fresh();
callPrivate($rig->adapter, 'ensureInstalled');
$rig->db->models['Extension'] = [];
assertTrue(callPrivate($rig->adapter, 'ensureInstalled') === true && $extOf($rig) !== null, 'Deactivated later: the next page switches it on again');
assertEquals(2, $rig->hook->connects, 'Deactivated later: the listener is connected again');
assertEquals(0, $offLines($rig), 'Switched on again: no log line');

// (3) row installed at an older version
$rig = $fresh();
$rig->db->put('Extension', (object) ['id' => 1, 'type' => 'mod', 'name' => 'bitcoinsv', 'status' => 'installed', 'version' => '1.0.0']);
assertTrue(callPrivate($rig->adapter, 'ensureInstalled') === true, 'Older version: active');
assertEquals($bundledVersion, $extOf($rig)->version, 'Older version: the new version is written');
assertEquals(1, $rig->hook->connects, 'Older version: listeners connected once');

// (4) row installed at the same version
$rig = $fresh();
$rig->db->put('Extension', (object) ['id' => 1, 'type' => 'mod', 'name' => 'bitcoinsv', 'status' => 'installed', 'version' => $bundledVersion]);
assertTrue(callPrivate($rig->adapter, 'ensureInstalled') === true, 'Same version: active');
assertEquals(0, $rig->hook->connects, 'Same version: nothing is written, no connect');

// (5) row with another status: switched back on
$rig = $fresh();
$rig->db->put('Extension', (object) ['id' => 1, 'type' => 'mod', 'name' => 'bitcoinsv', 'status' => 'disabled', 'version' => '1.0.0']);
assertTrue(callPrivate($rig->adapter, 'ensureInstalled') === true, 'Another status: active again');
$ext = $extOf($rig);
assertTrue($ext->status === 'installed' && $ext->version === $bundledVersion && $rig->hook->connects === 1, 'Another status: the row is written installed and the listeners are connected');

// (6) the file copy failed and there is no row
$rig = $fresh();
$setCopyError('could not write Service.php');
assertTrue(callPrivate($rig->adapter, 'ensureInstalled') === false, 'Copy failed, no row: not active');
assertEquals(null, $extOf($rig), 'Copy failed, no row: no row is written');
assertEquals(1, $offLines($rig), 'Copy failed, no row: one log line');
assertTrue(in_array('error: Bitcoin SV (BSV): automatic companion-module install failed: could not write Service.php. Copy the bundled module/ folder to modules/Bitcoinsv manually.', $rig->logger->lines, true), 'The log line gives the reason and the manual copy step');
$rig->advance(600);
callPrivate($rig->adapter, 'ensureInstalled');
assertEquals(2, $offLines($rig), 'A second request 10 minutes later logs the line again');
$setCopyError(null);

// (6b) the file copy failed but the module is installed
$rig = $fresh();
$rig->db->put('Extension', (object) ['id' => 1, 'type' => 'mod', 'name' => 'bitcoinsv', 'status' => 'installed', 'version' => '1.0.0']);
$setCopyError('could not write Service.php');
assertTrue(callPrivate($rig->adapter, 'ensureInstalled') === true && $extOf($rig)->version === '1.0.0', 'Copy failed, module installed: active, the row is left alone');
$setCopyError(null);

// A failing database: logged, not thrown
$rig = $fresh();
$rig->di['db'] = new class {
    public function findOne(): never
    {
        throw new RuntimeException('database gone');
    }
};
assertTrue(callPrivate($rig->adapter, 'ensureInstalled') === false, 'An exception: not active');
assertTrue(count(array_filter($rig->logger->lines, static fn (string $l): bool => str_contains($l, 'could not be activated: database gone'))) === 1, 'An exception is logged');
$setCopyError(null);

// Row busy with another request
$rig = $fresh();
$rig->store->busy['fb:bsv:module'] = true;
assertTrue(callPrivate($rig->adapter, 'ensureInstalled') === false && $extOf($rig) === null, 'Lock held by another request, no row: not active, nothing written');
$rig = $fresh();
$rig->db->put('Extension', (object) ['id' => 1, 'type' => 'mod', 'name' => 'bitcoinsv', 'status' => 'installed', 'version' => '1.0.0']);
$rig->store->busy['fb:bsv:module'] = true;
assertTrue(callPrivate($rig->adapter, 'ensureInstalled') === true, 'Lock held by another request, module installed: active');

// Pages: the module is switched on by the page itself
$rig = $fresh();
$rig->invoice(300);
$view = $rig->pageData($rig->html(300));
assertTrue($view['state'] === 'waiting' && $view['address'] !== null && $extOf($rig) !== null, 'No module row: the page switches the module on and shows the address');

// Pages: the module cannot be switched on
$rig = $fresh();
$setCopyError('could not write Service.php');
$rig->invoice(301);
$html = $rig->html(301);
$view = $rig->pageData($html);
assertTrue($view['state'] === 'unavailable' && $view['msg'] === 'unavailable' && $view['retry_in'] === 0, 'Module cannot be switched on: its own state, no retry');
assertTrue($view['address'] === null && $view['qr'] === null && !str_contains($html, Rig::ADDR0) && ($view['poll'] ?? '') === '' && !isset($view['poll_body']), 'Module cannot be switched on: no address, no QR, no poll data');
assertEquals([], $rig->store->invoices, 'Module cannot be switched on: no invoice row is created');
assertEquals('Bitcoin SV (BSV) payments are not available right now. Please choose another payment method.', $view['labels']['unavailable'], 'The card says that payments are not available');
assertTrue(!isset($view['labels']['unavailable_detail']) && str_contains($html, 'Bitcoin SV (BSV) payments are not available right now. Please choose another payment method.'), 'The card is one plain message');
assertTrue(!str_contains($html, 'id="bsv-pay-check"') || str_contains($html, 'id="bsv-pay-check" type="button" class="btn btn-outline-secondary btn-sm" hidden'), 'No button asks to check again');
$rig->invoice(302, 10.0, ['status' => 'paid']);
$paid = $rig->pageData($rig->html(302));
assertEquals('closed', $paid['state'], 'Module cannot be switched on: a paid invoice still shows the paid view');
assertEquals('closed_paid', $paid['msg'], 'Module cannot be switched on: the paid message is Invoice paid');
$setCopyError(null);
$notice = callPrivate(Payment_Adapter_Bitcoinsv::class, 'moduleNotice');
assertEquals('', $notice, 'No copy error: no notice above the form');
$setCopyError('could not write Service.php');
$notice = callPrivate(Payment_Adapter_Bitcoinsv::class, 'moduleNotice');
assertTrue(str_contains($notice, 'Automatic companion-module install failed: could not write Service.php. Copy the bundled module/ folder to modules/Bitcoinsv manually, then reload this page.'), 'The notice above the form says why the copy failed and what to do');
$setCopyError(null);

// Module service: install() and the cron hook keep no setting
$sys = new FakeSystem();
$di = new Pimple\Container();
$di['mod_service'] = fn (string $mod, ?string $sub = null) => $sys;
$di['logger'] = new FakeLogger();
$di['cache'] = (new Rig())->cache;
$service = new Box\Mod\Bitcoinsv\Service();
$service->setDi($di);
assertTrue($service->install() === true && $sys->params === [], 'install() returns true and writes no setting');
assertTrue((new Box\Mod\Bitcoinsv\Service())->install() === true, 'install() returns true without a container');
assertTrue(!defined('Box\Mod\Bitcoinsv\Service::MODULE_AUTO_PARAM') && !defined('Payment_Adapter_Bitcoinsv::MODULE_AUTO_PARAM'), 'The first-activation setting is gone from the gateway and from the module');
$m = new ModuleRig();
$m->rig->system->params = [];
Box\Mod\Bitcoinsv\Service::onAfterAdminCronRun(new Box_Event($m->di));
assertEquals([], $m->rig->system->params, 'The cron hook writes no setting');
assertTrue((new Box\Mod\Bitcoinsv\Service())->uninstall(), 'uninstall() succeeds');

// ---- Policy Speed in the page texts ----
foreach (['SPEED_MEDIUM' => '1 confirmation', 'SPEED_LOWMEDIUM' => '2 confirmations', 'SPEED_LOW' => '6 confirmations'] as $speed => $text) {
    $rig = new Rig(['policy_speed' => $speed]);
    $labels = callPrivate($rig->adapter, 'labels');
    foreach (['seen_detail', 'finalizing_detail'] as $key) {
        assertTrue(str_contains($labels[$key], 'marked paid after ' . $text . '.'), "{$speed}: {$key} names {$text}");
    }
    assertEquals('The invoice is marked paid after ' . $text . '.', $labels['note_confirm'], "{$speed}: the note names {$text}");
    $rig->invoice(310);
    assertTrue(str_contains($rig->html(310), 'The invoice is marked paid after ' . $text . '.'), "{$speed}: the page shows the note");
    assertEquals((int) $text, $rig->pageData($rig->html(310))['confirmations'], "{$speed}: the page data carries the number");
}
