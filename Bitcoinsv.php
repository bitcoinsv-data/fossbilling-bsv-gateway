<?php

declare(strict_types=1);
/**
 * FOSSBilling payment gateway for Bitcoin SV (BSV).
 *
 * Each invoice gets its own P2PKH address derived from the merchant's account
 * xpub. The server reads the chain through WhatsOnChain, BananaBlocks or
 * Bitails, adds up every output paid to the invoice address since the address
 * was issued, and settles the invoice once the amount, timing and confirmation
 * rules are met.
 *
 * All classes live in this one file: every .php file in the adapter folder is
 * listed by FOSSBilling as a payment gateway.
 *
 * @author    BSV Data
 * @link      https://github.com/bitcoinsv-data/fossbilling-bsv-gateway
 * @copyright 2026 BSV Data
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 */

/**
 * Temporary failure of a data source (rate limit, server error, timeout).
 */
class Payment_Adapter_Bitcoinsv_TemporaryError extends \RuntimeException
{
    public function __construct(string $message, private int $retryAfter = 0)
    {
        parent::__construct($message);
    }

    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }
}

class Payment_Adapter_Bitcoinsv
{
    protected ?Pimple\Container $di = null;

    private const BASE58_ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    private const SECP256K1_P = '0xFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEFFFFFC2F';
    private const SECP256K1_N = '0xFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEBAAEDCE6AF48A03BBFD25E8CD0364141';
    private const SECP256K1_GX = '0x79BE667EF9DCBBAC55A06295CE870B07029BFCDB2DCE28D959F2815B16F81798';
    private const SECP256K1_GY = '0x483ADA7726A3C4655DA4FBFC0E1108A8FD17B448A68554199C47D08FFB10D4B8';

    private const XPUB_VERSION_MAINNET = '0488b21e';
    private const TPUB_VERSION_TESTNET = '043587cf';
    private const XPRV_VERSIONS = ['0488ade4', '04358394', '049d7878', '04b2430c'];

    private const QUOTE_TTL = 900;
    private const SATOSHIS_PER_BSV = 100_000_000;
    private const DEFAULT_TOLERANCE_PCT = 0.0;
    private const MAX_TOLERANCE_PCT = 100.0;
    private const RECHECK_ACTIVE = 20;
    private const RECHECK_SEEN = 60;
    private const PAGE_RECHECK_MIN_AGE = 10;
    private const ACTION_RECHECK_MIN_AGE = 5;
    private const MAX_NEW_TXIDS_PER_CHECK = 20;
    private const BATCH_MAX_ROWS = 100;
    private const BATCH_CHUNK = 20;
    private const BATCH_MIN_INTERVAL = 60;
    private const MONITOR = 86400;
    private const WATCH_INTERVAL = 1800;
    private const MISSING_AFTER = 120;
    /** A payment is tracked until it has six confirmations, whatever the Policy Speed. */
    private const SETTLED_CONFIRMATIONS = 6;
    private const CODE_NO_SALT = 7306;
    private const CODE_CONFIG = 4001;
    private const CODE_TOLERANCE = 4003;
    private const MAX_INDEX = 2147483647;
    /** BTCPay Server's Paid late, Paid partial and Invalid statuses, for the merchant. */
    private const LATE_TEXT = 'Paid late: full payment arrived after the price expired. The invoice stays unpaid until you take action.';
    private const PARTIAL_TEXT = 'Paid partial: the detected payments total less than the requested amount.';
    private const INVALID_TEXT = 'Invalid: a fully paid invoice did not meet its settlement conditions within the configured monitoring period. Verify the payment independently before changing the status or refunding it.';
    /** Policy Speed choice => confirmations. */
    private const POLICY_SPEEDS = ['SPEED_MEDIUM' => 1, 'SPEED_LOWMEDIUM' => 2, 'SPEED_LOW' => 6];
    /** A saved High Speed of an earlier version is read as Medium Speed, as BTCPay Server does. */
    private const LEGACY_SPEEDS = ['SPEED_HIGH' => 'SPEED_MEDIUM'];

    private ?Payment_Adapter_Bitcoinsv_Store $store = null;
    /** @var array<string, Payment_Adapter_Bitcoinsv_Api> */
    private array $apis = [];
    private ?\Closure $clock = null;
    private ?\Closure $sleeper = null;
    /** @var array<string, array> history answers read while an address was chosen, by address */
    private array $scanned = [];

    private static bool $moduleChecked = false;
    private static ?string $moduleError = null;

    private int $minConfirmations = 1;
    private float $tolerancePct = self::DEFAULT_TOLERANCE_PCT;

    public function __construct(private array $config = [])
    {
        if (!extension_loaded('gmp')) {
            throw new Payment_Exception(
                'The PHP GMP extension is required for the ":pay_gateway" payment gateway.',
                [':pay_gateway' => 'Bitcoin SV (BSV)'],
                self::CODE_CONFIG
            );
        }

        $testMode = !empty($this->config['test_mode']);
        $key = trim((string) ($this->config[$testMode ? 'tpub' : 'xpub'] ?? ''));
        if ($key === '') {
            throw new Payment_Exception(
                'The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing',
                [':pay_gateway' => 'Bitcoin SV (BSV)', ':missing' => $testMode ? 'Test account extended public key (tpub)' : 'Account extended public key (xpub)'],
                self::CODE_CONFIG
            );
        }
        self::validateExtendedPublicKey($key, $testMode);

        $tol = trim((string) ($this->config['underpayment_tolerance_pct'] ?? ''));
        if ($tol === '') {
            $this->tolerancePct = self::DEFAULT_TOLERANCE_PCT;
        } elseif (is_numeric($tol) && (float) $tol >= 0.0 && (float) $tol <= self::MAX_TOLERANCE_PCT) {
            $this->tolerancePct = (float) $tol;
        } else {
            throw new Payment_Exception(
                'The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing',
                [':pay_gateway' => 'Bitcoin SV (BSV)', ':missing' => 'Underpayment Tolerance (%)'],
                self::CODE_TOLERANCE
            );
        }

        $speed = trim((string) ($this->config['policy_speed'] ?? ''));
        $speed = self::LEGACY_SPEEDS[$speed] ?? $speed;
        if ($speed === '') {
            $this->minConfirmations = self::POLICY_SPEEDS['SPEED_MEDIUM'];
        } elseif (isset(self::POLICY_SPEEDS[$speed])) {
            $this->minConfirmations = self::POLICY_SPEEDS[$speed];
        } else {
            throw new Payment_Exception(
                'The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing',
                [':pay_gateway' => 'Bitcoin SV (BSV)', ':missing' => 'Policy Speed'],
                self::CODE_CONFIG
            );
        }
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public function getType(): string
    {
        return Payment_AdapterAbstract::TYPE_HTML;
    }

    public static function getConfig(): array
    {
        self::ensureModuleFiles();

        return [
            'can_load_in_iframe' => true,
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => 'Accept Bitcoin SV (BSV) payments on FOSSBilling invoices, straight into your own wallet.'
                . self::gmpNotice() . self::moduleNotice() . self::setupPanel() . self::rateCredit(),
            'logo' => [
                'logo' => 'Bitcoinsv/bitcoinsv.png',
                'height' => '48px',
                'width' => '48px',
            ],
            'form' => [
                'xpub' => [
                    'password',
                    [
                        'label' => 'Account extended public key (xpub)',
                        'description' => 'Note: Never enter a seed phrase or private key, the Bitcoin SV (BSV) gateway never asks you to.',
                        'required_when' => ['enabled' => true, 'test_mode' => false],
                        'secret' => true,
                    ],
                ],
                'tpub' => [
                    'password',
                    [
                        'label' => 'Test account extended public key (tpub)',
                        'description' => 'Note: Never enter a seed phrase or private key, the Bitcoin SV (BSV) gateway never asks you to.',
                        'required_when' => ['enabled' => true, 'test_mode' => true],
                        'secret' => true,
                    ],
                ],
                'policy_speed' => [
                    'select',
                    [
                        'multiOptions' => [
                            'SPEED_MEDIUM' => 'Medium Speed',
                            'SPEED_LOW' => 'Low Speed',
                            'SPEED_LOWMEDIUM' => 'Low Medium Speed',
                        ],
                        'label' => 'Policy Speed',
                    ],
                ],
                'underpayment_tolerance_pct' => [
                    'text',
                    [
                        'label' => 'Underpayment Tolerance (%)',
                        'description' => 'Percentage of invoice total by which an underpayment is still accepted (e.g. 2 = accept if paid ≥98%). Set to 0 to require exact amount.',
                        'required' => false,
                    ],
                ],
            ],
        ];
    }

    /** Whether PHP's GMP extension is loaded. Null reads the extension; tests set it. */
    private static ?bool $gmpLoaded = null;

    /** A red notice on the gateway settings page when PHP's GMP extension is missing. */
    private static function gmpNotice(): string
    {
        if (self::$gmpLoaded ?? extension_loaded('gmp')) {
            return '';
        }

        return '<div class="alert alert-danger mt-2"><strong>'
            . self::t('Bitcoin SV (BSV) requires PHP\'s GMP extension. Learn more about it :link.', [':link' => '<a href="https://www.php.net/manual/en/book.gmp.php" target="_blank">here</a>'])
            . '</strong></div>';
    }

    /** The credit of the exchange rate source, as FOSSBilling's Currency module credits its source on its admin page. */
    private static function rateCredit(): string
    {
        return '<a href="https://www.coingecko.com" target="_blank" rel="noopener noreferrer"><p class="mt-1 mb-0">'
            . self::e(self::t('Powered by CoinGecko')) . '</p></a>';
    }

    // ------------------------------------------------------------------
    // Companion module: files, activation, setup check
    // ------------------------------------------------------------------

    private const MODULE_ID = 'bitcoinsv';

    /**
     * Copies the bundled module to modules/Bitcoinsv. Never throws, because getConfig() calls it
     * without a container. The manifest is written last, so a broken copy is tried again.
     * Returns false and keeps the reason when the copy failed or the folder is not ours.
     *
     * @param ?string $src  folder with the bundled module (tests only)
     * @param ?string $dest the modules folder entry to write (tests only)
     */
    public static function ensureModuleFiles(?string $src = null, ?string $dest = null): bool
    {
        $explicit = $src !== null || $dest !== null;
        if (!$explicit) {
            if (self::$moduleChecked) {
                return self::$moduleError === null;
            }
            self::$moduleChecked = true;
            self::$moduleError = null;
            if (!defined('PATH_MODS')) {
                return true;
            }
        }
        $src ??= __DIR__ . DIRECTORY_SEPARATOR . 'module';
        $dest ??= PATH_MODS . DIRECTORY_SEPARATOR . 'Bitcoinsv';
        if (!is_dir($src)) {
            return true;
        }

        try {
            $status = self::moduleStatus($src, $dest);
            if ($status === 'foreign') {
                throw new \RuntimeException('the folder ' . basename($dest) . ' exists and is not part of this gateway');
            }
            if ($status !== 'current') {
                self::copyModule($src, $dest);
            }
        } catch (\Throwable $e) {
            if (!$explicit) {
                self::$moduleError = $e->getMessage();
            }

            return false;
        }

        return true;
    }

    /** The reason the last copy of the module failed, or null. */
    public static function moduleError(): ?string
    {
        return self::$moduleError;
    }

    /** Test helper: forget the result of the last check. */
    public static function forgetModuleCheck(): void
    {
        self::$moduleChecked = false;
        self::$moduleError = null;
    }

    /**
     * @return list<string> relative paths of the bundled module files, the manifest last
     */
    private static function moduleFileList(string $src): array
    {
        $files = [];
        $walk = static function (string $dir, string $prefix) use (&$walk, &$files): void {
            foreach (scandir($dir) ?: [] as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir . DIRECTORY_SEPARATOR . $item;
                if (is_dir($path)) {
                    $walk($path, $prefix . $item . '/');
                } elseif ($prefix . $item !== 'manifest.json') {
                    $files[] = $prefix . $item;
                }
            }
        };
        $walk($src, '');
        sort($files);
        $files[] = 'manifest.json';

        return $files;
    }

    /**
     * missing, current, outdated, or foreign (a folder that is not this gateway's module).
     * Without Service.php the module is missing, so a copy that stopped early is written again.
     */
    private static function moduleStatus(string $src, string $dest): string
    {
        if (!is_dir($dest)) {
            return 'missing';
        }
        $manifest = json_decode((string) @file_get_contents($dest . DIRECTORY_SEPARATOR . 'manifest.json'), true);
        if (is_array($manifest) && ($manifest['id'] ?? null) !== self::MODULE_ID) {
            return 'foreign';
        }
        $service = $dest . DIRECTORY_SEPARATOR . 'Service.php';
        if (!is_file($service)) {
            return 'missing';
        }
        if (!str_contains((string) file_get_contents($service), 'namespace Box\\Mod\\Bitcoinsv;')) {
            return 'foreign';
        }
        foreach (self::moduleFileList($src) as $rel) {
            $to = $dest . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (!is_file($to) || hash_file('sha256', $to) !== hash_file('sha256', $src . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel))) {
                return 'outdated';
            }
        }

        return 'current';
    }

    private static function copyModule(string $src, string $dest): void
    {
        foreach (self::moduleFileList($src) as $rel) {
            $from = $src . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $to = $dest . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $dir = dirname($to);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException('could not create ' . basename($dir));
            }
            $tmp = $to . '.tmp' . getmypid();
            if (!@copy($from, $tmp) || !@rename($tmp, $to)) {
                @unlink($tmp);

                throw new \RuntimeException('could not write ' . $rel);
            }
        }
        // An email template of an earlier version is no longer bundled.
        @unlink($dest . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'email' . DIRECTORY_SEPARATOR . 'mod_bitcoinsv_payment_alert.html.twig');
    }

    private static function bundledModuleVersion(): string
    {
        $manifest = json_decode((string) @file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . 'module' . DIRECTORY_SEPARATOR . 'manifest.json'), true);

        return is_array($manifest) ? (string) ($manifest['version'] ?? '0') : '0';
    }

    /**
     * Copies the bundled module files inside FOSSBilling and switches the module on whenever it
     * is found off: the extension row is missing or its status is not installed.
     * Returns whether the module is active. Never throws.
     */
    private function ensureInstalled(): bool
    {
        try {
            if (defined('PATH_MODS')) {
                self::ensureModuleFiles();
            }
            $copyFailed = self::$moduleError !== null;
            $version = self::bundledModuleVersion();
            $db = $this->di['db'];
            $ext = $db->findOne('Extension', 'type = ? AND name = ?', ['mod', self::MODULE_ID]);

            if ($ext && (string) $ext->status === 'installed' && ($copyFailed || (string) $ext->version === $version)) {
                return true;
            }
            if ($copyFailed) {
                $this->logModuleOff();

                return false;
            }

            $locked = $this->store()->lock('fb:bsv:module', 0);
            if (!$locked) {
                $ext = $db->findOne('Extension', 'type = ? AND name = ?', ['mod', self::MODULE_ID]);

                return $ext && (string) $ext->status === 'installed';
            }
            try {
                $ext = $db->findOne('Extension', 'type = ? AND name = ?', ['mod', self::MODULE_ID]);
                if (!$ext) {
                    $ext = $db->dispense('Extension');
                    $ext->type = 'mod';
                    $ext->name = self::MODULE_ID;
                }
                if ((string) ($ext->status ?? '') !== 'installed' || (string) ($ext->version ?? '') !== $version) {
                    $ext->status = 'installed';
                    $ext->version = $version;
                    $db->store($ext);
                    $this->di['mod_service']('hook')->batchConnect(self::MODULE_ID);
                }
            } finally {
                $this->store()->unlock('fb:bsv:module');
            }

            return true;
        } catch (\Throwable $e) {
            self::$moduleError = 'the module could not be activated (' . $e->getMessage() . ')';
            // This runs for a customer, so the admin sees the reason in the log, on every request.
            $this->log('error', 'Bitcoin SV (BSV): the companion module could not be activated: %s', $e->getMessage());

            return false;
        }
    }

    /** The module files could not be copied: the log gives the reason and the manual step, on every request. */
    private function logModuleOff(): void
    {
        $this->log(
            'error',
            'Bitcoin SV (BSV): automatic companion-module install failed: %s. Copy the bundled module/ folder to modules/Bitcoinsv manually.',
            (string) self::$moduleError
        );
    }

    /**
     * The check behind the Test setup button. It moves no money. It switches the companion module
     * on again when it is off, and it creates the gateway's tables when they are missing. Never throws.
     *
     * @return array{error: list<string>, checks: list<array{name: string, ok: ?bool, message: string, warn?: bool, marks?: list<array{label: string, ok: bool}>, details?: list<string>}>}
     */
    public function testSetup(string $sampleAddress = ''): array
    {
        $checks = [];
        $add = static function (string $name, ?bool $ok, string $message, array $extra = []) use (&$checks): void {
            $checks[] = ['name' => $name, 'ok' => $ok, 'message' => $message] + $extra;
        };

        $active = $this->ensureInstalled();
        try {
            $row = $this->di['dbal']->fetchAssociative("SELECT status, version FROM extension WHERE type = 'mod' AND name = ?", [self::MODULE_ID]);
            if ($active && is_array($row) && ($row['status'] ?? '') === 'installed') {
                $add('Module', true, 'Active, version ' . (string) ($row['version'] ?? ''));
            } else {
                $add('Module', false, 'Not active. Activate Bitcoin SV (BSV) under Extensions in the admin area.');
            }
        } catch (\Throwable $e) {
            $add('Module', false, $e->getMessage());
        }

        try {
            $hooked = $this->di['dbal']->fetchOne("SELECT id FROM extension_meta WHERE extension = 'mod_hook' AND rel_type = 'mod' AND rel_id = ? AND meta_key = 'listener' AND meta_value = 'onAfterAdminCronRun'", [self::MODULE_ID]);
            $last = $this->di['mod_service']('system')->getParamValue('last_cron_exec');
            if (!$hooked) {
                $add('Cron', false, 'Not hooked into FOSSBilling\'s cron. Deactivate and activate the Bitcoin SV (BSV) module again.');
            } elseif (!$last) {
                $add('Cron', false, 'On every FOSSBilling cron run (its last run: never. Is FOSSBilling\'s cron job running?)');
            } else {
                $add('Cron', true, 'On every FOSSBilling cron run (its last run: ' . (string) $last . ')');
            }
        } catch (\Throwable $e) {
            $add('Cron', false, $e->getMessage());
        }

        $testnet = $this->network() === 'test';
        $add($testnet ? 'tpub' : 'xpub', true, 'Valid for ' . ($testnet ? 'the test network' : 'the live network') . '.');

        $sample = trim($sampleAddress);
        if ($sample !== '') {
            $matches = false;
            for ($i = 0; $i < 10 && !$matches; $i++) {
                $matches = $sample === self::deriveAddressFromXpub($this->xpub(), 0, $i, $testnet);
            }
            if ($matches) {
                $add('Your address', true, 'This address matches your xpub.');
            } else {
                $add('Your address', false, 'This address is not one of m/0/0 to m/0/9 of this xpub. Check that you pasted the account xpub of this wallet.');
            }
        }

        try {
            $this->store()->ensureSchema();
            $add('Tables', true, '');
        } catch (\Throwable $e) {
            // The data lines below still run.
            $add('Tables', false, $e->getMessage());
        }

        $api = $this->api();
        $answered = false;
        $details = [];
        foreach ($api->providers() as $p) {
            if (!$p->supportsNetwork()) {
                continue;
            }
            try {
                $api->probe($p->name());
                $answered = true;
            } catch (Payment_Adapter_Bitcoinsv_TemporaryError $e) {
                $text = $e->getMessage();
                $details[] = str_starts_with($text, $p->label()) ? $text : $p->label() . ': ' . $text;
            } catch (\Throwable) {
                $details[] = $p->label() . ': No answer.';
            }
        }
        $add('Blockchain data', $answered, '', ['details' => $details]);

        try {
            $codes = array_values(array_filter(
                array_map(static fn ($c): string => strtoupper(trim((string) $c)), $this->di['dbal']->fetchFirstColumn('SELECT code FROM currency ORDER BY code')),
                static fn (string $c): bool => $c !== ''
            ));
            $marks = [];
            $details = [];
            $errors = [];
            $quotes = $codes === [] ? [] : $api->freshQuotes($codes, $errors);
            foreach ($codes as $code) {
                $quote = $quotes[$code] ?? null;
                $marks[] = ['label' => $code, 'ok' => $quote !== null];
                if ($quote === null) {
                    $details[] = $code . ': ' . implode(' ', $errors[$code] ?? []);
                }
            }
            $add('Price feed', $details === [] && $marks !== [], '', ['marks' => $marks, 'details' => $details]);
        } catch (\Throwable $e) {
            $add('Price feed', false, $e->getMessage());
        }

        return ['error' => [], 'checks' => $checks];
    }

    private static function moduleNotice(): string
    {
        if (self::$moduleError === null) {
            return '';
        }

        return '<div class="alert alert-warning mt-2">Automatic companion-module install failed: '
            . htmlspecialchars(self::$moduleError, ENT_QUOTES, 'UTF-8')
            . '. Copy the bundled module/ folder to modules/Bitcoinsv manually, then reload this page.</div>';
    }

    /**
     * The Test setup panel under the settings. The script removes it on any page but the gateway page.
     */
    private static function setupPanel(): string
    {
        return <<<'HTML'
<div id="bsv-setup" style="margin-top:12px;padding:12px;border:1px solid #dadfe5;border-left:4px solid #b26205;border-radius:4px">
<div style="font-weight:600;margin-bottom:6px">Setup check</div>
<div style="margin-bottom:6px"><input id="bsv-setup-address" type="text" class="form-control" placeholder="Address from your wallet (optional)" autocomplete="off"></div>
<button id="bsv-setup-test" type="button" class="btn btn-primary btn-sm">Test Setup</button>
<div id="bsv-setup-result" style="margin-top:8px;display:none"></div>
<script>
(function () {
  var panel = document.getElementById('bsv-setup');
  if (!panel) { return; }
  var m = window.location.pathname.match(/\/invoice\/gateway\/(\d+)/);
  if (!m) { panel.remove(); return; }
  var id = parseInt(m[1], 10);
  var out = document.getElementById('bsv-setup-result');
  var btn = document.getElementById('bsv-setup-test');
  var edited = false, activated = false;
  var GREEN = '#2fb344', RED = '#d63939', ORANGE = '#b26205';
  document.addEventListener('input', function (e) {
    if (e.target && e.target.id !== 'bsv-setup-address' && e.target.closest && e.target.closest('form')) { edited = true; }
  });
  document.addEventListener('submit', function (e) {
    if (e.target && e.target.querySelector && e.target.querySelector('[name^="config["]')) { edited = false; }
  }, true);
  function line(text, color) { var d = document.createElement('div'); d.textContent = text; if (color) { d.style.color = color; } out.appendChild(d); return d; }
  function span(row, text, color) { var s = document.createElement('span'); s.textContent = text; if (color) { s.style.color = color; } s.style.marginRight = '10px'; row.appendChild(s); }
  function show(r) {
    out.style.display = 'block'; out.textContent = '';
    (r.error || []).forEach(function (e) { line(e, RED); });
    (r.checks || []).forEach(function (c) {
      var color = c.warn ? ORANGE : (c.ok === true ? GREEN : (c.ok === false ? RED : null));
      var row;
      if (c.marks && c.marks.length) {
        row = line(c.name + ': ');
        c.marks.forEach(function (k) { span(row, k.label + ' ' + (k.ok ? '\u2714' : '\u2716'), k.ok ? GREEN : RED); });
      } else if (c.message === '') {
        line(c.name + ' ' + (c.ok ? '\u2714' : '\u2716'), color);
      } else {
        line((c.ok === true ? '\u2714 ' : (c.ok === false ? '\u2716 ' : '')) + c.name + ': ' + c.message, color);
      }
      (c.details || []).forEach(function (d) { line(d, RED); });
    });
  }
  function post(path, data) {
    return new Promise(function (resolve, reject) {
      try { window.FOSSBilling.api.admin.post(path, data, resolve, reject); } catch (e) { reject(e); }
    });
  }
  function code(err) { return parseInt(err && err.code !== undefined ? err.code : (err && err.payload ? err.payload.code : 0), 10); }
  function test(data) {
    return post('bitcoinsv/test_setup', data).catch(function (err) {
      if (code(err) !== 715 || activated) { throw err; }
      activated = true;
      return post('extension/activate', { type: 'mod', id: 'bitcoinsv' }).then(function () { return post('bitcoinsv/test_setup', data); }, function (e) { activated = false; throw e; });
    });
  }
  btn.addEventListener('click', function () {
    if (edited) { out.style.display = 'block'; out.textContent = 'Click Update Gateway to save settings and then hit Test Setup'; return; }
    btn.disabled = true; out.style.display = 'block'; out.textContent = 'Testing Bitcoin SV (BSV) setup...';
    test({ gateway_id: id, address: document.getElementById('bsv-setup-address').value })
      .then(show)
      .catch(function () { out.textContent = 'Test Setup failed before it could complete. Check that the Bitcoin SV (BSV) module is active and your admin session is still valid.'; })
      .then(function () { btn.disabled = false; });
  });
})();
</script>
</div>
HTML;
    }

    // ------------------------------------------------------------------
    // Small helpers
    // ------------------------------------------------------------------

    private static function t(string $text, array $vars = []): string
    {
        return function_exists('__trans') ? __trans($text, $vars ?: null) : strtr($text, $vars);
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    private function gatewayId(): int
    {
        return (int) ($this->config['gateway_id'] ?? 0);
    }

    private function network(): string
    {
        return !empty($this->config['test_mode']) ? 'test' : 'main';
    }

    /** The account key of the current mode: the tpub in Test Mode, the xpub otherwise. */
    private function xpub(): string
    {
        return trim((string) ($this->config[!empty($this->config['test_mode']) ? 'tpub' : 'xpub'] ?? ''));
    }

    private function xpubFingerprint(): string
    {
        return substr(hash('sha256', $this->xpub()), 0, 16);
    }

    private function store(): Payment_Adapter_Bitcoinsv_Store
    {
        return $this->store ??= new Payment_Adapter_Bitcoinsv_Store($this->di);
    }

    private function api(): Payment_Adapter_Bitcoinsv_Api
    {
        return $this->apiFor($this->network());
    }

    /**
     * One API client for each network, so that every row is checked on its own chain.
     */
    private function apiFor(?string $network): Payment_Adapter_Bitcoinsv_Api
    {
        $network = $network === 'test' ? 'test' : 'main';
        if (!isset($this->apis[$network])) {
            $base = '';
            if (class_exists('FOSSBilling\Config')) {
                $value = \FOSSBilling\Config::getProperty('bsv_gateway.api_base_url', '');
                $base = is_string($value) ? $value : '';
            }
            $api = new Payment_Adapter_Bitcoinsv_Api($this->di, $network, $base);
            if ($this->clock !== null) {
                $api->useClock($this->clock);
            }
            if ($this->sleeper !== null) {
                $api->useSleeper($this->sleeper);
            }
            $this->apis[$network] = $api;
        }

        return $this->apis[$network];
    }

    private function log(string $level, string $message, string ...$args): void
    {
        try {
            if (isset($this->di['logger'])) {
                $this->di['logger']->{$level}($message, ...$args);
            }
        } catch (\Throwable) {
            // A failed log write is ignored.
        }
    }

    private static function encodeJson(array $data): string
    {
        foreach (array_keys($data) as $key) {
            if (is_string($key) && str_starts_with($key, '_')) {
                unset($data[$key]);
            }
        }

        return (string) json_encode(
            $data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
        );
    }

    private static function bsv(?int $sats): ?string
    {
        return $sats === null ? null : number_format($sats / self::SATOSHIS_PER_BSV, 8, '.', '');
    }

    /**
     * A fiat amount with the decimals of its currency, 2 for a currency that is not known.
     * Follows Payment_AdapterAbstract::moneyFormat() of FOSSBilling (Apache License 2.0).
     */
    private static function moneyFormat(float $amount, ?string $currency): string
    {
        $currencies = 'Symfony\Component\Intl\Currencies';
        $fractionDigits = $currency !== null && $currency !== '' && class_exists($currencies) && $currencies::exists($currency)
            ? $currencies::getFractionDigits($currency)
            : 2;

        return number_format($amount, $fractionDigits, '.', '');
    }

    private function statusToken(int $invoiceId, string $address): string
    {
        $salt = class_exists('FOSSBilling\Config') ? (string) \FOSSBilling\Config::getProperty('info.salt', '') : '';
        if ($salt === '') {
            throw new Payment_Exception('FOSSBilling installation salt is missing or invalid.', null, self::CODE_NO_SALT);
        }
        $key = hash_hmac('sha256', 'bsv-gateway-status|' . $this->gatewayId(), $salt, true);

        return substr(hash_hmac('sha256', $invoiceId . '|' . $address, $key), 0, 32);
    }

    private function invoiceLockName(int $invoiceId): string
    {
        return 'fb:bsv:inv:' . substr(hash('sha256', $this->gatewayId() . ':' . $invoiceId), 0, 48);
    }

    private function invoiceNumber(object $invoice): string
    {
        $nr = trim((string) ($invoice->nr ?? ''));
        if ($nr === '') {
            return (string) $invoice->id;
        }

        return (string) ($invoice->serie ?? '') . sprintf('%05s', $nr);
    }

    // ------------------------------------------------------------------
    // Checkout page
    // ------------------------------------------------------------------

    /**
     * The payment page. A subscription invoice gets the same one-time payment page.
     */
    public function getHtml($api_admin, int $invoice_id, bool $subscription): string
    {
        $active = $this->ensureInstalled();
        $this->store()->ensureSchema();
        $invoice = $this->di['db']->getExistingModelById('Invoice', $invoice_id);
        $number = $this->invoiceNumber($invoice);
        $status = (string) $invoice->status;
        if ($status === 'paid') {
            return $this->renderCard($this->plainView('closed', 'closed_paid'), null, $number);
        }
        if ($status !== 'unpaid') {
            return $this->renderCard($this->plainView('closed', 'closed_other'), null, $number);
        }

        $invoiceService = $this->di['mod_service']('Invoice');
        $total = (float) $invoiceService->getTotalWithTax($invoice);
        if ($total <= 0) {
            return $this->renderCard($this->plainView('unavailable', 'zero_total'), null, $number);
        }

        if (!$active) {
            // The companion module could not be switched on, so nothing would watch an address. Show none.
            return $this->renderCard($this->plainView('unavailable', 'unavailable'), null, $number);
        }

        $row = $this->issueAddress($invoice);
        if ($row === null) {
            return $this->renderCard($this->plainView('not_ready', 'not_ready_chain'), null, $number);
        }

        $view = $this->checkRow($row, 'page');
        $row = $this->store()->findInvoiceRowById((int) $row['id']) ?? $row;
        if ($row['state'] === 'open') {
            $locked = $this->store()->lock($this->invoiceLockName($invoice_id), 0);
            if ($locked) {
                try {
                    if (count($this->store()->listOutputs((int) $row['id'])) === 0) {
                        $before = $row['quote_at'] ?? null;
                        $row = $this->ensureQuote($row, $invoice, true);
                        if (($row['quote_at'] ?? null) !== $before) {
                            $view = $this->viewFromStored($row, $invoice, ['_history_ok' => true]);
                        }
                    }
                } finally {
                    $this->store()->unlock($this->invoiceLockName($invoice_id));
                }
            }
        }

        return $this->renderCard($view, $row, $number);
    }

    private function plainView(string $state, string $msg): array
    {
        return [
            'v' => 1, 'state' => $state, 'delayed' => false, 'now' => $this->now(), 'deadline' => null,
            'address' => null, 'currency' => null, 'fiat_total' => null, 'rate' => null, 'rate_currency' => null, 'quote_bsv' => null,
            'received_bsv' => '0.00000000', 'due_bsv' => null, 'uri' => null, 'qr' => null, 'qr_address' => null,
            'confirmations' => $this->minConfirmations, 'msg' => $msg,
            'retry_in' => $state === 'not_ready' ? 60 : 0, 'can_requote' => false, 'refreshes' => false,
            'dropped' => false, 'txid' => null, 'outcome' => null,
        ];
    }

    private function labels(): array
    {
        $t = [self::class, 't'];
        $vars = [':confirmations' => $this->minConfirmations === 1 ? '1 confirmation' : $this->minConfirmations . ' confirmations'];

        $minutes = (string) intdiv(self::QUOTE_TTL, 60);
        $store = $this->companyName();

        return [
            'copy' => $t('Copy'),
            'copied' => $t('Copied'),
            'continue' => $t('View invoice'),
            'stopped' => $t('Still pending. Please check your invoice later.'),
            'offline' => $t('Connection issue. Retrying.'),
            'stale' => $t('This payment changed while the page was open. Reload the page and try again.'),
            'time_left' => $t('This invoice will expire in :time'),
            'rate_line' => $t('1 BSV = :rate :currency'),
            'rate_line_refresh' => $t('1 BSV = :rate :currency, updates in :time'),
            'invoice_label' => $t('Invoice #'),
            'txn_label' => $t('Txn ID'),
            'dropped_banner' => $t('Your previous transaction was reverted or dropped and did not settle this invoice.'),
            'waiting' => $t('Awaiting payment'),
            'waiting_detail' => $t('Keep this page open while we confirm your payment.'),
            'expired' => $t('The price quote for your order has expired.'),
            'invoice_expired' => $t('Invoice Expired'),
            'invoice_expired_detail' => $t('An invoice is only valid for :minutes minutes. Return to :store if you would like to resubmit a payment.', [':minutes' => $minutes, ':store' => $store]),
            'seen' => $t('Payment detected, confirming'),
            'seen_detail' => $t('You can safely close this page. Your invoice will be marked paid after :confirmations.', $vars),
            'finalizing' => $t('Finalizing'),
            'finalizing_detail' => $t('You can safely close this page. Your invoice will be marked paid after :confirmations.', $vars),
            'finalizing_late' => $t('Finalizing'),
            'finalizing_late_detail' => $t('Your payment is confirmed on the network, but the invoice hasn\'t updated yet. It\'s safe to close this page. If it isn\'t marked paid within a few minutes, please contact support with Txn ID :txid.'),
            'partial' => $t('Amount was short'),
            'partial_detail' => $t('Please send :due BSV to the address above.'),
            'closed_short' => $t('Payment received, amount was short'),
            'closed_short_detail' => $t('Your previous crypto payment was below the required amount and did not settle this invoice. Contact the merchant regarding the earlier payment.'),
            'closed_late' => $t('Invoice Expired'),
            'closed_late_detail' => $t('An invoice is only valid for :minutes minutes. Return to :store if you would like to resubmit a payment.', [':minutes' => $minutes, ':store' => $store]),
            'paid' => $t('Payment confirmed'),
            'paid_detail' => $t('Your invoice has been paid. Taking you to your invoice.'),
            'closed_paid' => $t('Invoice Paid'),
            'closed_paid_detail' => $t('This invoice is paid.'),
            'closed_other' => $t('Invoice can no longer be paid'),
            'closed_other_detail' => $t('This invoice can no longer be paid.'),
            'not_ready_chain' => $t('Crypto payment is not available right now. Please try again in a minute or choose another payment method.'),
            'not_ready_rate' => $t('Crypto payment is not available right now. Please try again in a minute or choose another payment method.'),
            'zero_total' => $t('This invoice is not awaiting payment.'),
            'unavailable' => $t('Bitcoin SV (BSV) payments are not available right now. Please choose another payment method.'),
            'address_label' => $t('BSV address'),
            'note_confirm' => $t('The invoice is marked paid after :confirmations.', $vars),
        ];
    }

    /** The name of the shop, from FOSSBilling's company settings. */
    private function companyName(): string
    {
        try {
            $company = $this->di['mod_service']('System')->getCompany();
            $name = trim((string) ($company['name'] ?? ''));
        } catch (\Throwable $e) {
            $name = '';
        }

        return $name !== '' ? $name : 'the store';
    }

    /** The email address of the shop, from FOSSBilling's company settings, or an empty string. */
    private function companyEmail(): string
    {
        try {
            $company = $this->di['mod_service']('System')->getCompany();
            $email = trim((string) ($company['email'] ?? ''));
        } catch (\Throwable $e) {
            $email = '';
        }

        return $email;
    }

    /** The first 10 and the last 6 characters of a transaction id, with an ellipsis between. */
    private static function shortTxid(string $txid): string
    {
        return strlen($txid) > 20 ? substr($txid, 0, 10) . "…" . substr($txid, -6) : $txid;
    }

    /** Seconds as mm:ss. */
    private static function clock(int $seconds): string
    {
        return sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    private static function fillLabel(string $text, array $view): string
    {
        $received = (string) ($view['received_bsv'] ?? '0.00000000');
        $due = $view['due_bsv'] ?? null;
        $total = $due !== null
            ? number_format(((int) round((float) $received * 1e8) + (int) round((float) $due * 1e8)) / 1e8, 8, '.', '')
            : '';

        $txid = (string) ($view['txid'] ?? '');

        return strtr($text, [':received' => $received, ':total' => $total, ':due' => (string) $due, ':txid' => $txid === '' ? 'unavailable' : self::shortTxid($txid)]);
    }

    private static function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * The guest API address of the companion module, next to FOSSBilling's ipn.php.
     */
    private function pollPath(): string
    {
        $notify = (string) ($this->config['notify_url'] ?? '');
        $path = (string) (parse_url($notify, PHP_URL_PATH) ?: '/ipn.php');
        $dir = rtrim(str_replace('\\', '/', dirname($path)), '/');

        return $dir . '/api/guest/bitcoinsv/payment_status';
    }

    private function renderCard(array $view, ?array $row, string $invoiceNumber): string
    {
        $labels = $this->labels();
        $state = (string) $view['state'];
        $msg = (string) $view['msg'];
        $classMap = [
            'waiting' => 'alert-secondary', 'seen' => 'alert-secondary', 'not_ready' => 'alert-secondary', 'unavailable' => 'alert-secondary',
            'expired' => 'alert-warning', 'partial' => 'alert-warning', 'paid' => 'alert-success', 'closed' => 'alert-info',
        ];
        $statusClass = $classMap[$state] ?? 'alert-secondary';
        $next = (string) ($this->config['thankyou_url'] ?? '') ?: (string) ($this->config['return_url'] ?? '');
        $showDetails = $view['address'] !== null && in_array($state, ['waiting', 'partial'], true);
        $showAmount = $view['due_bsv'] !== null;

        $payload = $view;
        $payload['next'] = $next;
        $payload['labels'] = $labels;
        $payload['poll'] = '';
        if ($row !== null && !empty($row['address'])) {
            $payload['poll'] = $this->pollPath();
            $payload['poll_body'] = [
                'gateway_id' => $this->gatewayId(),
                'invoice_id' => (int) $row['invoice_id'],
                'token' => $this->statusToken((int) $row['invoice_id'], (string) $row['address']),
            ];
        }

        $h = '<div id="bsv-pay" class="card"><div class="card-body">';
        $h .= '<h3 class="h5">' . self::e(self::t('Pay with Bitcoin SV (BSV)')) . '</h3>';
        $h .= '<div class="small text-muted mb-2" id="bsv-pay-invoice">' . self::e($labels['invoice_label'] . $invoiceNumber) . '</div>';
        $h .= '<div id="bsv-pay-banner" class="alert alert-warning small"' . (empty($view['dropped']) ? ' hidden style="display:none"' : '') . '>'
            . self::e($labels['dropped_banner']) . '</div>';
        $h .= '<div id="bsv-pay-details"' . ($showDetails ? '' : ' hidden style="display:none"') . '>';
        $h .= '<div class="mb-2"><span class="text-muted">' . self::e(self::t('Amount')) . '</span> <span id="bsv-pay-fiat">'
            . self::e(trim((string) $view['fiat_total'] . ' ' . (string) $view['currency'])) . '</span></div>';
        $h .= '<div id="bsv-pay-amount-row" class="input-group mb-2"' . ($showAmount ? '' : ' hidden style="display:none"') . '>'
            . '<input id="bsv-pay-amount" class="form-control font-monospace" readonly value="' . self::e($view['due_bsv']) . '">'
            . '<span class="input-group-text">BSV</span>'
            . '<button class="btn btn-outline-secondary" type="button" data-bsv-copy="bsv-pay-amount">' . self::e($labels['copy']) . '</button></div>';
        $h .= '<div class="small text-muted">' . self::e($labels['address_label']) . '</div>';
        $h .= '<div class="input-group mb-2"><input id="bsv-pay-address" class="form-control font-monospace" readonly value="' . self::e($view['address']) . '">'
            . '<button class="btn btn-outline-secondary" type="button" data-bsv-copy="bsv-pay-address">' . self::e($labels['copy']) . '</button></div>';
        $counting = $view['deadline'] !== null && in_array($state, ['waiting', 'partial'], true);
        $clock = $counting ? self::clock(max(0, (int) $view['deadline'] - (int) $view['now'])) : '';
        // Without JavaScript nothing updates the price, so the page prints the plain rate line; the script adds the update time.
        $rateLine = $view['rate'] !== null
            ? strtr($labels['rate_line'], [':rate' => (string) $view['rate'], ':currency' => (string) ($view['rate_currency'] ?? $view['currency'])])
            : '';
        $h .= '<div class="text-muted small mb-2" id="bsv-pay-rate">' . self::e($rateLine) . '</div>';
        $qrSvg = '';
        if ($view['uri'] !== null) {
            $qrSvg = Payment_Adapter_Bitcoinsv_Qr::svg((string) $view['uri']);
        }
        $showSwitch = $view['uri'] !== null && $view['qr_address'] !== null;
        $h .= '<div id="bsv-pay-qr-switch" class="btn-group btn-group-sm mb-2" role="group"' . ($showSwitch ? '' : ' hidden style="display:none"') . '>'
            . '<button type="button" class="btn btn-outline-secondary" data-bsv-qr="address" aria-pressed="false" aria-label="' . self::e(self::t('Show QR Code without value')) . '">' . self::e(self::t('ADDRESS')) . '</button>'
            . '<button type="button" class="btn btn-outline-secondary active" data-bsv-qr="amount" aria-pressed="true" aria-label="' . self::e(self::t('Show QR Code with value')) . '">' . self::e(self::t('WITH AMOUNT')) . '</button>'
            . '</div>';
        $h .= '<div id="bsv-pay-qr" style="background:#fff;display:inline-block;padding:8px;line-height:0"'
            . ($qrSvg === '' ? ' hidden' : '') . '>' . $qrSvg . '</div>';
        $h .= '<a id="bsv-pay-wallet" class="btn btn-primary" href="' . self::e($view['uri'] ?? '') . '"'
            . ($view['uri'] === null ? ' hidden style="display:none"' : '') . '>' . self::e(self::t('Open in wallet')) . '</a>';
        $h .= '<div class="small text-muted mt-2" id="bsv-pay-note">' . self::e($labels['note_confirm']) . '</div>';
        $countdown = $counting && empty($view['refreshes']) ? strtr($labels['time_left'], [':time' => $clock]) : '';
        $h .= '<div id="bsv-pay-countdown" class="small text-muted mt-2">' . self::e($countdown) . '</div></div>';
        $h .= '<div id="bsv-pay-status" class="alert ' . $statusClass . ' mt-3 mb-2" role="status" aria-live="polite">'
            . self::e(self::fillLabel((string) ($labels[$msg] ?? ''), $view)) . '</div>';
        $detail = self::fillLabel((string) ($labels[$msg . '_detail'] ?? ''), $view);
        $h .= '<div id="bsv-pay-detail" class="small text-muted">' . self::e($detail) . '</div>';
        $txn = self::shortTxid((string) ($view['txid'] ?? ''));
        $h .= '<div id="bsv-pay-txn" class="small text-muted mt-1"' . ($txn === '' ? ' hidden style="display:none"' : ' style="overflow-wrap:anywhere"') . '>'
            . self::e($labels['txn_label']) . ': <span id="bsv-pay-txid" class="font-monospace">' . self::e($txn) . '</span></div>';
        $h .= '<div id="bsv-pay-conn" class="small text-muted mt-1" hidden style="display:none"></div>';
        $h .= '<div class="mt-2">';
        $h .= '<a id="bsv-pay-continue" class="btn btn-success btn-sm" href="' . self::e($next) . '"'
            . (in_array($state, ['paid', 'closed'], true) && $next !== '' ? '' : ' hidden style="display:none"') . '>' . self::e($labels['continue']) . '</a>';
        $h .= '</div>';
        $email = $this->companyEmail();
        if ($email !== '') {
            $h .= '<footer class="small mt-3"><a id="bsv-pay-contact" href="mailto:' . self::e($email) . '">' . self::e(self::t('Contact us')) . '</a></footer>';
        }
        $h .= '<noscript><p class="small">' . self::e(self::t('Javascript is currently disabled in your browser. Please enable Javascript and refresh this page for the best experience.')) . '</p></noscript>';
        $h .= '</div>';
        $h .= '<script type="application/json" id="bsv-pay-data">' . self::encodeJson($payload) . '</script>';
        $h .= '<script>' . self::script() . '</script></div>';

        return $h;
    }

    private static function script(): string
    {
        return <<<'JS'
(function () {
  var root = document.getElementById('bsv-pay');
  var dataEl = document.getElementById('bsv-pay-data');
  if (!root || !dataEl) { return; }
  var data = JSON.parse(dataEl.textContent);
  var L = data.labels || {};
  var view = data, replyAt = Date.now(), startedAt = Date.now();
  var failures = 0, timer = null, stopped = false, qrKey = data.qr ? data.qr.b : '', paidTimer = null, finalSince = 0;
  var qrMode = 'amount', zeroFor = null;
  function $(id) { return document.getElementById(id); }
  function show(el, on) { if (el) { el.hidden = !on; el.style.display = on ? '' : 'none'; } }
  function fill(text, v) {
    var rec = Math.round(parseFloat(v.received_bsv || '0') * 1e8);
    var due = v.due_bsv !== null && v.due_bsv !== undefined ? Math.round(parseFloat(v.due_bsv) * 1e8) : null;
    var total = due === null ? '' : ((rec + due) / 1e8).toFixed(8);
    var id = String(v.txid || '');
    var txid = id === '' ? 'unavailable' : (id.length > 20 ? id.slice(0, 10) + '\u2026' + id.slice(-6) : id);
    return String(text || '').split(':received').join(v.received_bsv || '').split(':total').join(total).split(':due').join(v.due_bsv || '').split(':txid').join(txid);
  }
  var classes = { waiting: 'alert-secondary', seen: 'alert-secondary', not_ready: 'alert-secondary', expired: 'alert-warning', partial: 'alert-warning', paid: 'alert-success', closed: 'alert-info' };
  function paint(qr) {
    var box = $('bsv-pay-qr');
    if (!box) { return; }
    if (!qr) { show(box, false); box.textContent = ''; qrKey = ''; return; }
    if (qr.b === qrKey) { show(box, true); return; }
    var bin = atob(qr.b), n = qr.n, d = '';
    for (var y = 0; y < n; y++) {
      for (var x = 0; x < n; x++) {
        var i = y * n + x;
        if ((bin.charCodeAt(i >> 3) >> (7 - (i & 7))) & 1) { d += 'M' + (x + 4) + ',' + (y + 4) + 'h1v1h-1z'; }
      }
    }
    var ns = 'http://www.w3.org/2000/svg', s = n + 8;
    var svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 ' + s + ' ' + s);
    svg.setAttribute('width', '220'); svg.setAttribute('height', '220');
    svg.setAttribute('shape-rendering', 'crispEdges');
    var bg = document.createElementNS(ns, 'rect');
    bg.setAttribute('width', '100%'); bg.setAttribute('height', '100%'); bg.setAttribute('fill', '#fff');
    var path = document.createElementNS(ns, 'path');
    path.setAttribute('fill', '#000'); path.setAttribute('d', d);
    svg.appendChild(bg); svg.appendChild(path);
    box.textContent = ''; box.appendChild(svg); qrKey = qr.b; show(box, true);
  }
  function showQr(v) {
    var sw = $('bsv-pay-qr-switch');
    show(sw, !!v.qr && !!v.qr_address);
    if (sw) {
      sw.querySelectorAll('[data-bsv-qr]').forEach(function (b) {
        var on = b.getAttribute('data-bsv-qr') === qrMode;
        b.classList.toggle('active', on); b.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
    }
    paint(qrMode === 'address' ? (v.qr_address || null) : (v.qr || null));
  }
  function setNote(text) { var el = $('bsv-pay-detail'); if (el) { el.textContent = text; } }
  function setConn(text) { var el = $('bsv-pay-conn'); if (el) { el.textContent = text; show(el, text !== ''); } }
  function render(v, action) {
    view = v; replyAt = Date.now();
    var st = $('bsv-pay-status');
    st.className = 'alert ' + (classes[v.state] || 'alert-secondary') + ' mt-3 mb-2';
    var msg = v.msg;
    if (/^finalizing/.test(msg)) {
      if (!finalSince) { finalSince = Date.now(); }
      if (Date.now() - finalSince >= 180000) { msg = 'finalizing_late'; }
    } else { finalSince = 0; }
    st.textContent = fill(L[msg], v);
    var detail = fill(L[msg + '_detail'], v);
    setNote(detail);
    setConn('');
    show($('bsv-pay-banner'), !!v.dropped);
    var txn = $('bsv-pay-txn');
    if (txn) {
      var id = String(v.txid || '');
      $('bsv-pay-txid').textContent = id.length > 20 ? id.slice(0, 10) + '\u2026' + id.slice(-6) : id;
      show(txn, id !== '');
    }
    var showDetails = !!v.address && (v.state === 'waiting' || v.state === 'partial');
    show($('bsv-pay-details'), showDetails);
    show($('bsv-pay-amount-row'), v.due_bsv !== null && v.due_bsv !== undefined);
    if (v.due_bsv) { $('bsv-pay-amount').value = v.due_bsv; }
    if (v.address) { $('bsv-pay-address').value = v.address; }
    $('bsv-pay-fiat').textContent = (v.fiat_total || '') + ' ' + (v.currency || '');
    var wl = $('bsv-pay-wallet');
    if (v.uri) { wl.setAttribute('href', v.uri); }
    show(wl, !!v.uri);
    showQr(v);
    var cont = $('bsv-pay-continue');
    show(cont, (v.state === 'paid' || v.state === 'closed') && !!data.next);
    if (v.state === 'paid' && data.next && !paidTimer) {
      paidTimer = setTimeout(function () { window.location.assign(data.next); }, 3000);
    }
    tick();
    if (v.can_requote && action !== 'requote') { poll('requote'); }
  }
  function tick() {
    var counting = !!view.deadline && (view.state === 'waiting' || view.state === 'partial');
    var left = counting ? Math.max(0, Math.round(view.deadline - (view.now + (Date.now() - replyAt) / 1000))) : 0;
    var m = Math.floor(left / 60), s = left % 60;
    var t = counting ? (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s : '';
    var rate = $('bsv-pay-rate');
    if (rate) {
      rate.textContent = view.rate ? String((view.refreshes && counting ? L.rate_line_refresh : L.rate_line) || '').split(':rate').join(view.rate).split(':currency').join(view.rate_currency || view.currency || '').split(':time').join(t) : '';
    }
    var el = $('bsv-pay-countdown');
    if (el) { el.textContent = counting && !view.refreshes ? String(L.time_left || '').split(':time').join(t) : ''; }
    if (counting && view.refreshes && left === 0 && zeroFor !== view.deadline) { zeroFor = view.deadline; poll(''); }
  }
  function stop(label) { stopped = true; clearTimeout(timer); setNote(label); }
  function schedule(sec) {
    clearTimeout(timer);
    if (!sec || sec <= 0) { return; }
    if (Date.now() - startedAt > 86400000) { stop(L.stopped); return; }
    timer = setTimeout(function () { poll(''); }, (sec + Math.random() * 2) * 1000);
  }
  function failure() {
    failures++;
    if (failures >= 3) { setConn(L.offline); }
    schedule(30);
  }
  var waitingForTab = false;
  function poll(action) {
    if (!data.poll) { return; }
    if (stopped && !action) { return; }
    clearTimeout(timer);
    if (document.hidden && !action) { waitingForTab = true; return; }
    waitingForTab = false;
    var body = { gateway_id: data.poll_body.gateway_id, invoice_id: data.poll_body.invoice_id, token: data.poll_body.token, action: action || '' };
    fetch(data.poll, { method: 'POST', credentials: 'omit', cache: 'no-store', headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { if (!r.ok) { throw new Error('http'); } return r.json(); })
      .then(function (j) {
        var res = j && j.result;
        if (res && res.stale) { stop(L.stale); setConn(''); }
        else if (res && res.v) { failures = 0; stopped = false; render(res, action || ''); schedule(res.retry_in); }
        else { throw new Error('reply'); }
      })
      .catch(function () { failure(); });
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden && waitingForTab) { poll(''); } });
  document.querySelectorAll('[data-bsv-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var input = $(btn.getAttribute('data-bsv-copy'));
      if (!input) { return; }
      var done = function () { var old = btn.textContent; btn.textContent = L.copied; setTimeout(function () { btn.textContent = old; }, 1500); };
      if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(input.value).then(done, function () {}); }
      else { input.select(); try { document.execCommand('copy'); done(); } catch (e) {} }
    });
  });
  document.querySelectorAll('[data-bsv-qr]').forEach(function (btn) {
    btn.addEventListener('click', function () { qrMode = btn.getAttribute('data-bsv-qr'); showQr(view); });
  });
  render(data, '');
  setInterval(tick, 1000);
  schedule(data.retry_in);
})();
JS;
    }

    // ------------------------------------------------------------------
    // Address issue, baseline, quote
    // ------------------------------------------------------------------

    private function issueAddress(object $invoice): ?array
    {
        $store = $this->store();
        $gateway = $this->gatewayId();
        $invoiceId = (int) $invoice->id;

        $network = $this->network();
        $row = $store->findInvoiceRow($gateway, $invoiceId, $network);
        if ($row !== null) {
            return $row;
        }

        $fp = $this->xpubFingerprint();
        $lockName = 'fb:bsv:alloc:' . $fp;
        if (!$store->lock($lockName, 10)) {
            return null;
        }

        try {
            $row = $store->findInvoiceRow($gateway, $invoiceId, $network);
            if ($row !== null) {
                return $row;
            }

            $max = $store->maxIndex($fp);
            try {
                $index = $this->firstUnusedIndex($fp, $max === null ? 0 : $max + 1);
            } catch (Payment_Adapter_Bitcoinsv_TemporaryError) {
                // The history of the next address cannot be read. No address is shown and the page waits.
                return null;
            }

            $address = self::deriveAddressFromXpub($this->xpub(), 0, $index, $this->network() === 'test');
            $stamp = date('Y-m-d H:i:s');
            try {
                $id = $store->insertInvoiceRow([
                    'gateway_id' => $gateway,
                    'invoice_id' => $invoiceId,
                    'network' => $this->network(),
                    'xpub_fp' => $fp,
                    'addr_index' => $index,
                    'address' => $address,
                    'state' => 'new',
                    'next_check_at' => 0,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ]);
            } catch (\Throwable $e) {
                $existing = $store->findInvoiceRow($gateway, $invoiceId, $network);
                if ($existing !== null) {
                    return $existing;
                }
                throw $e;
            }

            return $store->findInvoiceRowById($id);
        } finally {
            $store->unlock($lockName);
        }
    }

    /**
     * The first index from $start on whose address has no transaction at all. Used addresses are
     * skipped and never shown. At most 30 addresses are read in one call of this method, and the
     * place reached is kept, so a wallet with many used addresses is passed over a few calls.
     *
     * @throws Payment_Adapter_Bitcoinsv_TemporaryError when a history cannot be read in full
     */
    private function firstUnusedIndex(string $fp, int $start): int
    {
        $api = $this->api();
        $progressKey = 'bsv_gateway.next.' . $this->network() . '.' . $fp;
        $saved = $api->cacheGet($progressKey);
        if (is_numeric($saved) && (int) $saved > $start) {
            $start = (int) $saved;
        }
        $testnet = $this->network() === 'test';
        $index = $start;
        for ($chunk = 0; $chunk < 3; $chunk++) {
            $addresses = [];
            for ($i = 0; $i < 10 && $index + $i <= self::MAX_INDEX; $i++) {
                $addresses[$index + $i] = self::deriveAddressFromXpub($this->xpub(), 0, $index + $i, $testnet);
            }
            if ($addresses === []) {
                break;
            }
            $hist = $api->historyAll(array_values($addresses));
            foreach ($addresses as $at => $address) {
                $h = $hist[$address] ?? null;
                if ($h === null || empty($h['ok']) || !($h['complete'] ?? true)) {
                    throw new Payment_Adapter_Bitcoinsv_TemporaryError('The chain data provider returned no complete history for the address.');
                }
                if ($h['unconfirmed'] === [] && $h['confirmed'] === []) {
                    $this->scanned[$address] = $h;

                    return $at;
                }
                $index = $at + 1;
            }
            $api->cachePut($progressKey, $index, 30 * 86400);
        }
        if ($index > self::MAX_INDEX) {
            throw new Payment_Exception('The address range of this xpub is used up. Use a new xpub.', null, self::CODE_CONFIG);
        }

        throw new Payment_Adapter_Bitcoinsv_TemporaryError('Many addresses of this xpub are already used. The search goes on at the next try.');
    }

    /**
     * Records the chain height and the transactions already at the address.
     * The address is shown to nobody before this succeeds.
     *
     * @throws Payment_Adapter_Bitcoinsv_TemporaryError
     */
    private function ensureBaseline(array $row): array
    {
        $api = $this->apiFor((string) $row['network']);
        $address = (string) $row['address'];
        $hist = $this->scanned[$address] ?? null;
        unset($this->scanned[$address]);
        $hist ??= $api->historyAll([$address])[$address] ?? null;
        if ($hist === null || empty($hist['ok']) || !($hist['complete'] ?? true)) {
            // A provider that cannot see the mempool cannot set the baseline.
            throw new Payment_Adapter_Bitcoinsv_TemporaryError('The chain data provider returned no complete history for the address.');
        }
        $tip = $api->tipHeight();
        $txids = array_values(array_unique(array_merge($hist['unconfirmed'], array_map('strval', array_keys($hist['confirmed'])))));
        $now = $this->now();
        $this->store()->updateInvoiceRow((int) $row['id'], [
            'baseline_txids' => json_encode(array_slice($txids, 0, 1000)),
            'issued_height' => $tip,
            'issued_at' => $now,
            'last_check_ok_at' => $now,
            'next_check_at' => $now + self::RECHECK_ACTIVE,
            'check_errors' => 0,
            'last_error' => null,
            'state' => 'open',
        ]);

        return $this->store()->findInvoiceRowById((int) $row['id']);
    }

    private function ensureQuote(array $row, object $invoice, bool $allowRequote): array
    {
        $store = $this->store();
        $now = $this->now();
        $total = (float) $this->di['mod_service']('Invoice')->getTotalWithTax($invoice);
        $currency = strtoupper((string) $invoice->currency);

        $need = $row['quote_sats'] === null;
        if (!$need && $allowRequote && count($store->listOutputs((int) $row['id'])) === 0) {
            $settled = (int) $row['quote_at'] + self::QUOTE_TTL;
            $need = ($now > $settled && (int) ($row['last_check_ok_at'] ?? 0) > $settled)
                || $currency !== (string) $row['quote_currency']
                || abs((float) $row['quote_fiat'] - $total) >= 0.005;
        }
        if (!$need) {
            return $row;
        }

        $quoted = $this->api()->rateQuote($currency);
        if ($quoted === null) {
            return $row;
        }
        $rate = $quoted['rate'];

        $store->updateInvoiceRow((int) $row['id'], [
            'quote_sats' => max(1, (int) ceil($total / $rate * self::SATOSHIS_PER_BSV - 1e-6)),
            'quote_fiat' => number_format(round($total, 2), 2, '.', ''),
            'quote_currency' => $currency,
            'quote_rate' => rtrim(rtrim(number_format($rate, 10, '.', ''), '0'), '.'),
            'quote_source' => $quoted['source'],
            'quote_at' => $now,
            'dropped_at' => null,
        ]);

        return $store->findInvoiceRowById((int) $row['id']);
    }

    // ------------------------------------------------------------------
    // Checks
    // ------------------------------------------------------------------

    /**
     * Checks one invoice row under its lock. Returns the status view.
     * Modes: page, poll, action, requote, admin.
     */
    private function checkRow(array $row, string $mode): array
    {
        $store = $this->store();
        $lock = $this->invoiceLockName((int) $row['invoice_id']);
        if (!$store->lock($lock, 0)) {
            $fresh = $store->findInvoiceRowById((int) $row['id']) ?? $row;

            return $this->viewFromStored($fresh, null, ['retry_in' => 5]);
        }

        try {
            return $this->checkLocked($row, $mode);
        } finally {
            $store->unlock($lock);
        }
    }

    private function shouldCall(array $row, string $mode, int $now): bool
    {
        $last = (int) ($row['last_check_ok_at'] ?? 0);
        $errors = (int) $row['check_errors'];
        $due = $now >= (int) $row['next_check_at'];

        return match ($mode) {
            'page' => $errors === 0 ? $now - $last >= self::PAGE_RECHECK_MIN_AGE : $due,
            'poll' => $due,
            'requote' => $now - $last >= self::ACTION_RECHECK_MIN_AGE && ($errors === 0 || $due),
            default => true,
        };
    }

    private function checkLocked(array $row, string $mode): array
    {
        $store = $this->store();
        $now = $this->now();
        $row = $store->findInvoiceRowById((int) $row['id']) ?? $row;
        $invoice = $this->di['db']->load('Invoice', (int) $row['invoice_id']);
        $state = (string) $row['state'];

        $payable = $invoice && (string) $invoice->status === 'unpaid';
        if ($state === 'closed' && $payable && $this->presentOutputs((int) $row['id']) === []) {
            // The invoice can be paid again: open the row and start watching it.
            $store->updateInvoiceRow((int) $row['id'], ['state' => 'open', 'watch_until' => null, 'next_check_at' => 0]);
            $row = $store->findInvoiceRowById((int) $row['id']);
            $state = 'open';
        }
        if ($state === 'paid' || $state === 'closed') {
            return $this->viewFromStored($row, $invoice);
        }
        if ($state === 'review') {
            if ($mode === 'admin' && $payable && empty($row['outcome'])) {
                $store->updateInvoiceRow((int) $row['id'], ['state' => 'open']);
                $row = $store->findInvoiceRowById((int) $row['id']);
            } else {
                return $this->viewFromStored($row, $invoice);
            }
        }
        if (!$payable) {
            $row = $this->refreshThenClose($row, $invoice ?: null, $mode);

            return $this->viewFromStored($row, $invoice ?: null);
        }
        if ($state === 'expired') {
            $store->updateInvoiceRow((int) $row['id'], ['state' => 'open']);
            $row = $store->findInvoiceRowById((int) $row['id']);
        }

        $flags = ['mode' => $mode, 'checked' => false, 'resolved' => null, 'delayed' => false, 'history_ok' => false];

        if ($row['state'] === 'new') {
            if ((int) $row['check_errors'] > 0 && $now < (int) $row['next_check_at'] && $mode !== 'admin') {
                return $this->notReadyView($row, 'not_ready_chain');
            }
            try {
                $row = $this->ensureBaseline($row);
                $flags['history_ok'] = true;
                $flags['baseline'] = true;
            } catch (Payment_Adapter_Bitcoinsv_TemporaryError $e) {
                $row = $this->noteTemporary($row, $e);

                return $this->notReadyView($row, 'not_ready_chain');
            }
        } elseif ($this->shouldCall($row, $mode, $now)) {
            try {
                $address = (string) $row['address'];
                $hist = $this->apiFor((string) $row['network'])->historyAll([$address])[$address] ?? null;
                if ($hist === null || empty($hist['ok'])) {
                    throw new Payment_Adapter_Bitcoinsv_TemporaryError('The chain data provider returned no history for the address.');
                }
                [$row, $resolved] = $this->processHistory($row, $hist, null);
                $complete = (bool) ($hist['complete'] ?? true);
                if (!$complete) {
                    // Only a confirmed-only provider answered: show the delay and ask again later.
                    $row = $this->noteTemporary($row, new Payment_Adapter_Bitcoinsv_TemporaryError('Only a provider that sees confirmed payments answered.'));
                    $flags['delayed'] = true;
                }
                // An incomplete answer keeps the wait that noteTemporary() set.
                $flags['checked'] = $complete;
                $flags['resolved'] = $resolved;
                $flags['history_ok'] = $resolved;
            } catch (Payment_Adapter_Bitcoinsv_TemporaryError $e) {
                $row = $this->noteTemporary($row, $e);
                $flags['delayed'] = true;
            }
        } elseif ((int) $row['check_errors'] > 0) {
            $flags['delayed'] = true;
        }

        return $this->evaluateAndSettle($row, $invoice, $flags);
    }

    private function noteTemporary(array $row, Payment_Adapter_Bitcoinsv_TemporaryError $e): array
    {
        $errors = (int) $row['check_errors'] + 1;
        $backoff = min(300, 15 * (2 ** min($errors, 10)));
        $backoff = max($backoff, min(300, $e->getRetryAfter()));
        $this->store()->updateInvoiceRow((int) $row['id'], [
            'check_errors' => $errors,
            'next_check_at' => $this->now() + $backoff,
            'last_error' => substr($e->getMessage(), 0, 255),
        ]);

        return $this->store()->findInvoiceRowById((int) $row['id']);
    }

    /**
     * Applies one successful history reply. $txs is a shared transaction
     * lookup from the batch, or null to fetch what is needed.
     *
     * @return array{0: array, 1: bool} [row, resolved]
     *
     * @throws Payment_Adapter_Bitcoinsv_TemporaryError
     */
    private function processHistory(array $row, array $hist, ?array $txs): array
    {
        $fetch = $this->txidsToFetch($row, $hist);
        if ($fetch !== [] && $txs === null) {
            $txs = $this->apiFor((string) $row['network'])->txDetails($fetch);
        }
        $resolved = $this->applyChainData($row, $hist, $txs ?? []) && ($hist['complete'] ?? true);

        return [$this->store()->findInvoiceRowById((int) $row['id']), $resolved];
    }

    /**
     * @return array<string, ?int> txid => height (null when unconfirmed)
     */
    private function candidates(array $row, array $hist): array
    {
        $baseline = array_flip(self::decodeList($row['baseline_txids'] ?? null));
        $floor = $row['issued_height'] === null ? 0 : (int) $row['issued_height'];
        $out = [];
        foreach ($hist['unconfirmed'] as $txid) {
            if (!isset($baseline[$txid])) {
                $out[$txid] = null;
            }
        }
        foreach ($hist['confirmed'] as $txid => $height) {
            $txid = (string) $txid;
            if (!isset($baseline[$txid]) && (int) $height > $floor) {
                $out[$txid] = (int) $height;
            }
        }

        return $out;
    }

    /**
     * @return list<array>
     */
    private function presentOutputs(int $rowId): array
    {
        return array_values(array_filter(
            $this->store()->listOutputs($rowId),
            static fn (array $o): bool => (int) $o['present'] === 1
        ));
    }

    private static function decodeList(?string $json): array
    {
        $list = $json === null || $json === '' ? [] : json_decode($json, true);

        return is_array($list) ? array_values($list) : [];
    }

    /**
     * Writes presence flags and returns the txids that need a lookup.
     *
     * @return list<string>
     */
    private function txidsToFetch(array $row, array $hist): array
    {
        $store = $this->store();
        $now = $this->now();
        $cand = $this->candidates($row, $hist);
        $known = array_flip(self::decodeList($row['nomatch_txids'] ?? null));
        $changed = [];

        $complete = (bool) ($hist['complete'] ?? true);
        $returned = false;
        $anyGone = false;
        foreach ($store->listOutputs((int) $row['id']) as $o) {
            $txid = (string) $o['txid'];
            $known[$txid] = true;
            $present = array_key_exists($txid, $cand) ? 1 : 0;
            if ($present === 1) {
                $fields = ['present' => 1, 'last_seen_at' => $now, 'missing_since' => null];
                if ((int) $o['present'] === 0) {
                    // The payment is on the chain again: its confirmations are counted again too.
                    $fields['conf6_at'] = null;
                    $returned = true;
                    $this->strayReturned($row, $o);
                }
                $store->updateOutput((int) $o['id'], $fields);
            } elseif (!$complete) {
                // An answer that cannot see the mempool never marks a payment as gone.
                $anyGone = $anyGone || (int) $o['present'] === 0;
                continue;
            } elseif ($o['missing_since'] === null) {
                // One answer without the payment is not enough to drop it.
                $store->updateOutput((int) $o['id'], ['missing_since' => $now]);
            } elseif ((int) $o['present'] === 1 && !empty($o['conf6_at'])) {
                // 6 confirmations were reached: the watch of this payment is over.
                continue;
            } elseif ((int) $o['present'] === 1 && $now - (int) $o['missing_since'] >= self::MISSING_AFTER) {
                if ((string) $row['state'] !== 'paid' && (int) $row['credited'] !== 1) {
                    // A payment that did not settle an invoice stops counting.
                    $store->updateOutput((int) $o['id'], ['present' => 0]);
                    $anyGone = true;
                    $this->outputDropped($row, $o);
                    continue;
                }
                // The provider that answered no longer lists a payment that settled an invoice. The providers are
                // asked for the transaction itself before it counts as gone.
                $onChain = $this->transactionOnChain($row, $txid, isset($hist['source']) ? (string) $hist['source'] : null);
                if ($onChain === true) {
                    $store->updateOutput((int) $o['id'], ['missing_since' => $now]);
                } elseif ($onChain === false) {
                    $store->updateOutput((int) $o['id'], ['present' => 0]);
                    $anyGone = true;
                    $this->outputGone($row, $txid);
                }
            }
            if ($present === 0 && (int) $o['present'] === 0) {
                $anyGone = true;
            }
            if ($present === 1) {
                $stored = $o['height'] === null ? null : (int) $o['height'];
                if ($stored !== $cand[$txid]) {
                    $changed[$txid] = true;
                }
            }
        }

        if ($returned && !$anyGone && !empty($row['invalid_at'])) {
            $this->clearInvalid($row);
        }

        $confirmed = [];
        $unconfirmed = [];
        foreach ($cand as $txid => $height) {
            if (isset($known[$txid])) {
                continue;
            }
            if ($height === null) {
                $unconfirmed[] = $txid;
            } else {
                $confirmed[$txid] = $height;
            }
        }
        asort($confirmed);
        sort($unconfirmed);
        $list = array_merge(array_map('strval', array_keys($confirmed)), $unconfirmed, array_map('strval', array_keys($changed)));

        return array_slice(array_values(array_unique($list)), 0, self::MAX_NEW_TXIDS_PER_CHECK);
    }

    /**
     * Asks the other providers whether the transaction is still on the chain (mempool or block).
     * Null when no provider could be asked: the payment then stays as it is and is looked at again.
     */
    private function transactionOnChain(array $row, string $txid, ?string $except): ?bool
    {
        try {
            return $this->apiFor((string) $row['network'])->findTransaction($txid, $except);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A recorded output is no longer on the chain. A payment that was already credited is flagged invalid
     * for the merchant. Rows that are not paid yet only stop counting the output.
     */
    private function outputGone(array $row, string $txid): void
    {
        if ((string) $row['state'] !== 'paid' && (int) $row['credited'] !== 1) {
            return;
        }
        if ($this->strayWaitingDropped($row, $txid)) {
            return;
        }
        try {
            $store = $this->store();
            $current = $store->findInvoiceRowById((int) $row['id']) ?? $row;
            if (!empty($current['invalid_at']) && (string) $current['invalid_txid'] === $txid) {
                // Another output of the same transaction was already reported.
                return;
            }
            $store->updateInvoiceRow((int) $row['id'], ['invalid_at' => $this->now(), 'invalid_txid' => $txid]);
            $row = $store->findInvoiceRowById((int) $row['id']) ?? $row;
            $message = self::invalidMessage($txid);
            $this->log('error', 'Bitcoin SV (BSV) payment for invoice #%s is invalid: transaction %s is no longer on the chain.', (string) $row['invoice_id'], $txid);
            $this->addTransactionNote($row, $message);
            $this->addInvoiceNote($row, $message);
            $this->writeInvalidRow($row, $txid);
        } catch (\Throwable $e) {
            $this->log('warning', 'Could not record the invalid BSV payment: %s', $e->getMessage());
        }
    }

    /**
     * Money that came in after the invoice was paid and was not credited yet: its transaction becomes Error with the
     * amount 0 and the invoice gets a note. The invoice stays paid.
     */
    private function strayWaitingDropped(array $row, string $txid): bool
    {
        $found = false;
        foreach ($this->store()->listOutputs((int) $row['id']) as $o) {
            if ((string) $o['txid'] !== $txid) {
                continue;
            }
            $tx = $this->findTransaction($txid . ':' . $o['vout']);
            if ($tx === null || (string) $tx->status !== 'received' || (int) $tx->id === (int) ($row['fb_transaction_id'] ?? 0)) {
                return false;
            }
            $found = true;
        }
        if (!$found) {
            return false;
        }
        try {
            $sats = 0;
            foreach ($this->store()->listOutputs((int) $row['id']) as $o) {
                if ((string) $o['txid'] === $txid) {
                    $tx = $this->findTransaction($txid . ':' . $o['vout']);
                    $tx->status = 'error';
                    $tx->txn_status = 'dropped';
                    $tx->error = 'Bitcoin SV (BSV) transaction ' . $txid . ' was reverted or dropped.';
                    $tx->amount = '0.00';
                    $tx->updated_at = date('Y-m-d H:i:s');
                    $this->di['db']->store($tx);
                    $sats += (int) $o['sats'];
                }
            }
            $this->addInvoiceNote($row, sprintf(
                'Bitcoin SV (BSV) transaction reverted or dropped: %s BSV to %s (tx %s).',
                self::bsv($sats),
                (string) $row['address'],
                $txid
            ));
        } catch (\Throwable $e) {
            $this->log('warning', 'Could not record the dropped BSV payment: %s', $e->getMessage());
        }

        return true;
    }

    /**
     * Money after the invoice was paid that was dropped is on the chain again: its transaction goes back to Received,
     * and it is credited once it has its confirmations.
     */
    private function strayReturned(array $row, array $o): void
    {
        try {
            $tx = $this->findTransaction($o['txid'] . ':' . $o['vout']);
            if ($tx === null || (string) $tx->status !== 'error' || (string) ($tx->txn_status ?? '') !== 'dropped'
                || (int) $tx->id === (int) ($row['fb_transaction_id'] ?? 0)) {
                return;
            }
            $tx->status = 'received';
            $tx->txn_status = 'seen';
            $tx->error = null;
            $tx->updated_at = date('Y-m-d H:i:s');
            $this->di['db']->store($tx);
        } catch (\Throwable $e) {
            $this->log('warning', 'Could not update the BSV payment record: %s', $e->getMessage());
        }
    }

    /** The reference of the separate Error transaction that stands for an invalid payment. */
    private static function invalidRef(string $txid): string
    {
        return $txid . ':invalid';
    }

    private function findTransaction(string $ref): ?object
    {
        $found = $this->di['db']->findOne('Transaction', 'txn_id = :ref AND gateway_id = :gw', [':ref' => $ref, ':gw' => $this->gatewayId()]);

        return $found ?: null;
    }

    /** A new FOSSBilling transaction of this gateway for the invoice of the row. */
    private function newTransaction(array $row, string $ref, string $note): object
    {
        $gateway = $this->gatewayId();
        $invoiceId = (int) $row['invoice_id'];
        $id = (int) $this->di['mod_service']('Invoice', 'Transaction')->create([
            'invoice_id' => $invoiceId,
            'gateway_id' => $gateway,
            'txn_id' => $ref,
            'source' => 'bsv-gateway',
            'skip_validation' => true,
            'get' => ['gateway_id' => $gateway, 'invoice_id' => $invoiceId, 'bsv_output' => $ref],
            'note' => $note,
        ]);
        $tx = $this->di['db']->getExistingModelById('Transaction', $id);
        $tx->type = class_exists('Payment_Transaction') ? Payment_Transaction::TXTYPE_PAYMENT : 'payment';

        return $tx;
    }

    /** An Error transaction of its own, amount 0, for a payment that paid the invoice and left the chain. */
    private function writeInvalidRow(array $row, string $txid): void
    {
        $ref = self::invalidRef($txid);
        if ($this->findTransaction($ref) !== null) {
            return;
        }
        $invoice = $this->di['db']->load('Invoice', (int) $row['invoice_id']);
        $number = $invoice ? $this->invoiceNumber($invoice) : (string) $row['invoice_id'];
        $text = 'Money that paid invoice #' . $number . ' left the chain (Bitcoin SV (BSV) transaction ' . $txid . '). Do not deliver until it is back on the chain.';
        $tx = $this->newTransaction($row, $ref, $text);
        $tx->currency = (string) ($row['quote_currency'] ?? '');
        $tx->txn_status = 'invalid';
        $tx->status = 'error';
        $tx->error = $text;
        $tx->amount = '0.00';
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);
    }

    /**
     * The transaction is back after it was flagged. The flag goes away and the invoice stays as it is.
     */
    private function clearInvalid(array $row): void
    {
        try {
            $txid = (string) ($row['invalid_txid'] ?? '');
            $this->store()->updateInvoiceRow((int) $row['id'], ['invalid_at' => null, 'invalid_txid' => null]);
            $this->log('info', 'Bitcoin SV (BSV) payment for invoice #%s is on the chain again (transaction %s). The invalid flag is cleared.', (string) $row['invoice_id'], $txid);
            $this->addTransactionNote($row, 'Payment valid again: transaction ' . $txid . ' is back on the chain.', self::invalidMessage($txid));
            $this->addInvoiceNote($row, 'Payment valid again: transaction ' . $txid . ' is back on the chain.');
            $error = $this->findTransaction(self::invalidRef($txid));
            if ($error !== null) {
                $this->di['db']->trash($error);
            }
        } catch (\Throwable $e) {
            $this->log('warning', 'Could not clear the invalid BSV payment flag: %s', $e->getMessage());
        }
    }

    private static function invalidMessage(string $txid): string
    {
        return 'Payment invalid: transaction ' . $txid . ' is no longer on the chain. Do not deliver until it is back on the chain.';
    }

    private static function paidOverMessage(int $sats, float $fiat, string $currency): string
    {
        return 'Paid over: ' . $sats . ' satoshis (' . number_format($fiat, 2, '.', '') . ' ' . $currency . ') more than due.';
    }

    /**
     * A payment that was seen and then dropped out of the answers of the data services while the invoice is unpaid:
     * its transaction becomes Error, the invoice gets a note, and the payment page shows a line about it.
     */
    private function outputDropped(array $row, array $o): void
    {
        try {
            $store = $this->store();
            $store->updateInvoiceRow((int) $row['id'], ['dropped_at' => $this->now()]);
            $row = $store->findInvoiceRowById((int) $row['id']) ?? $row;
            $txid = (string) $o['txid'];
            $this->ensureRecordRow($row, $this->plainEv($row, [$o]), 'error', 'Bitcoin SV (BSV) transaction ' . $txid . ' was reverted or dropped.', 'dropped', null, 0.0);
            $this->addInvoiceNote($row, sprintf(
                'Bitcoin SV (BSV) transaction reverted or dropped: %s BSV to %s (tx %s). Invoice remains unpaid.',
                self::bsv((int) $o['sats']),
                (string) $row['address'],
                $txid
            ));
        } catch (\Throwable $e) {
            $this->log('warning', 'Could not record the dropped BSV payment: %s', $e->getMessage());
        }
    }

    /**
     * The shape the record writers take, built from stored outputs.
     *
     * @param list<array> $outputs
     */
    private function plainEv(array $row, array $outputs): array
    {
        return [
            'outputs' => $outputs,
            'eval' => ['state' => 'seen', 'received_sats' => array_sum(array_map(static fn (array $o): int => (int) $o['sats'], $outputs))],
            'quote' => $row['quote_sats'] === null ? null : ['sats' => (int) $row['quote_sats']],
            'currency' => (string) ($row['quote_currency'] ?? ''),
            'total' => (float) ($row['quote_fiat'] ?? 0),
        ];
    }

    /** What satoshis are worth in the invoice currency at the price of the row, 2 decimals. */
    private function fiatValue(array $row, int $sats): float
    {
        $quoted = (int) ($row['quote_sats'] ?? 0);
        if ($quoted <= 0 || $row['quote_fiat'] === null) {
            return 0.0;
        }

        return round($sats / $quoted * (float) $row['quote_fiat'], 2);
    }

    /** The lines of the flags that are set on a row, for the end of the transaction note. */
    private function flagNotes(array $row): string
    {
        $out = '';
        if (!empty($row['invalid_at']) && !empty($row['invalid_txid'])) {
            $out .= "\n" . self::invalidMessage((string) $row['invalid_txid']);
        }
        if ((int) ($row['paid_over'] ?? 0) > 0) {
            $out .= "\n" . self::paidOverMessage((int) $row['paid_over'], (float) ($row['paid_over_fiat'] ?? 0), (string) ($row['quote_currency'] ?? ''));
        }

        return $out;
    }

    /** Adds a line to the note of the FOSSBilling transaction of this row. $replace is a line to take out first. */
    private function addTransactionNote(array $row, string $text, ?string $replace = null): void
    {
        if ($row['fb_transaction_id'] === null) {
            return;
        }
        $db = $this->di['db'];
        $tx = $db->load('Transaction', (int) $row['fb_transaction_id']);
        if ($tx === null) {
            return;
        }
        $note = (string) ($tx->note ?? '');
        if ($replace !== null) {
            $note = str_replace("\n" . $replace, '', $note);
        }
        if (!str_contains($note, $text)) {
            $note .= "\n" . $text;
        }
        $tx->note = $note;
        $tx->updated_at = date('Y-m-d H:i:s');
        $db->store($tx);
    }

    /** FOSSBilling's own invoice note (Invoice service addNote), shown to staff on the invoice. */
    private function addInvoiceNote(array $row, string $text): void
    {
        $invoice = $this->di['db']->load('Invoice', (int) $row['invoice_id']);
        if ($invoice) {
            $this->di['mod_service']('Invoice')->addNote($invoice, $text);
        }
    }

    /**
     * Records new outputs. Returns true when every candidate txid is known.
     */
    private function applyChainData(array $row, array $hist, array $txs): bool
    {
        $store = $this->store();
        $now = $this->now();
        $cand = $this->candidates($row, $hist);
        $outputs = $store->listOutputs((int) $row['id']);
        $byKey = [];
        $knownTx = [];
        foreach ($outputs as $o) {
            $byKey[$o['txid'] . ':' . $o['vout']] = $o;
            $knownTx[(string) $o['txid']] = true;
        }
        $nomatch = self::decodeList($row['nomatch_txids'] ?? null);
        $nomatchSet = array_flip($nomatch);
        $nomatchChanged = false;
        $script = '76a914' . self::addressToPubKeyHashHex((string) $row['address']) . '88ac';

        foreach ($txs as $txid => $tx) {
            $txid = strtolower((string) ($tx['txid'] ?? $txid));
            if (!array_key_exists($txid, $cand) || !is_array($tx)) {
                continue;
            }

            $self = false;
            foreach ((array) ($tx['vin'] ?? []) as $in) {
                if (isset($in['txid'], $in['vout']) && isset($byKey[strtolower((string) $in['txid']) . ':' . (int) $in['vout']])) {
                    $self = true;
                    break;
                }
            }
            if ($self) {
                $nomatchSet[$txid] = true;
                $nomatchChanged = true;
                continue;
            }

            $confirmedTx = (int) ($tx['confirmations'] ?? 0) >= 1;
            $height = $confirmedTx ? (int) ($tx['blockheight'] ?? ($cand[$txid] ?? 0)) : null;
            if ($height === 0) {
                $height = $cand[$txid] ?? null;
            }
            $blockTime = $confirmedTx ? (int) ($tx['blocktime'] ?? $tx['time'] ?? 0) : null;
            if ($blockTime === 0) {
                $blockTime = null;
            }

            $matched = false;
            foreach ((array) ($tx['vout'] ?? []) as $idx => $out) {
                $hex = strtolower((string) ($out['scriptPubKey']['hex'] ?? ''));
                $value = $out['value'] ?? 0;
                if ($hex !== $script || !is_numeric($value) || (float) $value <= 0) {
                    continue;
                }
                $matched = true;
                $vout = (int) ($out['n'] ?? $idx);
                $sats = (int) round((float) $value * self::SATOSHIS_PER_BSV);
                $key = $txid . ':' . $vout;
                if (isset($byKey[$key])) {
                    $store->updateOutput((int) $byKey[$key]['id'], ['height' => $height, 'block_time' => $blockTime]);
                    continue;
                }
                $stamp = date('Y-m-d H:i:s');
                $inserted = $store->insertOutput([
                    'bsv_invoice_id' => (int) $row['id'],
                    'txid' => $txid,
                    'vout' => $vout,
                    'sats' => $sats,
                    'first_seen_at' => $now,
                    'prev_check_at' => $row['last_check_ok_at'] === null ? null : (int) $row['last_check_ok_at'],
                    'last_seen_at' => $now,
                    'present' => 1,
                    'height' => $height,
                    'block_time' => $blockTime,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ]);
                if ($inserted) {
                    $byKey[$key] = ['txid' => $txid, 'vout' => $vout];
                } else {
                    $this->log('warning', 'Bitcoin SV (BSV) output %s was already recorded for another invoice and is not counted again.', $key);
                }
            }
            $knownTx[$txid] = true;
            if (!$matched) {
                $nomatchSet[$txid] = true;
                $nomatchChanged = true;
            }
        }

        if ($nomatchChanged) {
            $list = array_slice(array_map('strval', array_keys($nomatchSet)), -200);
            $store->updateInvoiceRow((int) $row['id'], ['nomatch_txids' => json_encode($list)]);
        }
        if (!empty($hist['more']) && empty($row['last_error'])) {
            $this->log('warning', 'The chain data provider returned more history pages for address %s than were read.', (string) $row['address']);
        }
        foreach (array_keys($cand) as $txid) {
            if (!isset($knownTx[(string) $txid]) && !isset($nomatchSet[(string) $txid])) {
                return false;
            }
        }

        return true;
    }

    // ------------------------------------------------------------------
    // Evaluation, view, settlement
    // ------------------------------------------------------------------

    /**
     * $checkOkAt is the time of the check that just answered in full, or null when there was none.
     *
     * @return array{eval: array, outputs: list<array>, total: float, currency: string, quote: ?array, any_outputs: bool, tip: ?int}
     */
    private function evaluateRow(array $row, object $invoice, ?int $checkOkAt = null): array
    {
        $now = $this->now();
        $lastCheckOkAt = $row['last_check_ok_at'] === null ? null : (int) $row['last_check_ok_at'];
        if ($checkOkAt !== null) {
            $lastCheckOkAt = max($lastCheckOkAt ?? 0, $checkOkAt);
        }
        $total = (float) $this->di['mod_service']('Invoice')->getTotalWithTax($invoice);
        $currency = strtoupper((string) $invoice->currency);
        $allOutputs = $this->store()->listOutputs((int) $row['id']);
        $outputs = array_values(array_filter($allOutputs, static fn (array $o): bool => (int) $o['present'] === 1));
        $quote = $row['quote_sats'] === null ? null : [
            'sats' => (int) $row['quote_sats'],
            'fiat' => (float) $row['quote_fiat'],
            'currency' => (string) $row['quote_currency'],
            'at' => (int) $row['quote_at'],
        ];
        $tip = null;
        if ($this->minConfirmations >= 2 && $outputs !== []) {
            try {
                $tip = $this->apiFor((string) $row['network'])->tipHeight();
            } catch (Payment_Adapter_Bitcoinsv_TemporaryError) {
                // Without the chain height no payment has enough confirmations yet.
            }
        }
        $eval = Payment_Adapter_Bitcoinsv_Rules::evaluate(
            $quote,
            $total,
            $currency,
            array_map(static fn (array $o): array => [
                'txid' => (string) $o['txid'],
                'vout' => (int) $o['vout'],
                'sats' => (int) $o['sats'],
                'first_seen_at' => (int) $o['first_seen_at'],
                'prev_check_at' => $o['prev_check_at'] === null ? null : (int) $o['prev_check_at'],
                'height' => $o['height'] === null ? null : (int) $o['height'],
            ], $outputs),
            $this->minConfirmations,
            $this->tolerancePct,
            $now,
            $tip,
            $lastCheckOkAt
        );

        return [
            'eval' => $eval, 'outputs' => $outputs, 'total' => $total, 'currency' => $currency, 'quote' => $quote,
            'any_outputs' => $allOutputs !== [], 'tip' => $tip,
        ];
    }

    private function evaluateAndSettle(array $row, object $invoice, array $flags): array
    {
        $store = $this->store();
        $now = $this->now();
        $mode = (string) $flags['mode'];

        if ($row['quote_sats'] === null && $mode !== 'batch') {
            $row = $this->ensureQuote($row, $invoice, false);
        }
        $checkOkAt = !empty($flags['checked']) && $flags['resolved'] ? $now : null;
        $ev = $this->evaluateRow($row, $invoice, $checkOkAt);
        $eval = $ev['eval'];

        $fields = [
            'received_sats' => (int) $eval['received_sats'],
            'confirmed_sats' => (int) $eval['confirmed_sats'],
        ];
        if (!empty($flags['checked'])) {
            if ($flags['resolved']) {
                $fields['last_check_ok_at'] = $now;
                $fields['check_errors'] = 0;
                $fields['last_error'] = null;
                $fields['next_check_at'] = $now + ($eval['state'] === 'seen' ? self::RECHECK_SEEN : self::RECHECK_ACTIVE);
            } else {
                $fields['next_check_at'] = $now + 5;
            }
        }
        $store->updateInvoiceRow((int) $row['id'], $fields);
        $row = $store->findInvoiceRowById((int) $row['id']);

        if (in_array($eval['state'], ['short', 'late'], true) && $row['state'] === 'open') {
            $row = $this->finishUnsettled($row, $ev, $invoice, (string) $eval['state']);

            return $this->viewFromStored($row, $invoice, ['_history_ok' => false]);
        }
        if ($eval['state'] === 'seen' && $row['state'] === 'open' && $row['quote_at'] !== null
            && $now > (int) $row['quote_at'] + self::QUOTE_TTL + self::MONITOR) {
            // A full payment in time that did not get its confirmations within the monitoring period.
            $row = $this->finishUnsettled($row, $ev, $invoice, 'unconfirmed');

            return $this->viewFromStored($row, $invoice, ['_history_ok' => false]);
        }
        if (!empty($eval['paid']) && $row['state'] === 'open') {
            $row = $this->settle($row, $ev, $invoice);
            if (in_array($row['state'], ['paid', 'review', 'closed'], true)) {
                return $this->viewFromStored($row, $invoice, ['_history_ok' => !empty($flags['history_ok'])]);
            }
            $flags['delayed'] = true;
            $ev = $this->evaluateRow($row, $invoice, $checkOkAt);
        } elseif ($ev['outputs'] !== [] && $row['state'] === 'open') {
            try {
                $this->ensureRecordRow($row, $ev, 'received', null);
            } catch (\Throwable $e) {
                $this->log('warning', 'Could not update the BSV payment record: %s', $e->getMessage());
            }
        }

        $row = $store->findInvoiceRowById((int) $row['id']);

        return $this->buildView($row, $ev, [
            'delayed' => !empty($flags['delayed']),
            '_history_ok' => !empty($flags['history_ok']),
        ]);
    }

    private function viewFromStored(array $row, ?object $invoice = null, array $flags = []): array
    {
        if ($invoice === null) {
            $invoice = $this->di['db']->load('Invoice', (int) $row['invoice_id']) ?: null;
        }
        $state = (string) $row['state'];
        if (in_array($state, ['paid', 'closed', 'review'], true) || $invoice === null || (string) $invoice->status !== 'unpaid') {
            $paid = $state === 'paid' || ($invoice !== null && (string) $invoice->status === 'paid');
            $view = $this->plainView('closed', $paid ? 'closed_paid' : 'closed_other');
            if ($state === 'paid') {
                $view = $this->plainView('paid', 'paid');
                $view['received_bsv'] = self::bsv((int) $row['received_sats']);
            }
            // outcome: "short" (the price ran out with the amount only partly paid), "late" (the full amount
            // arrived, part of it after the price ran out) or "unconfirmed" (a full payment in time that did not get
            // its confirmations within the monitoring period). The invoice stays unpaid in all three.
            $view['outcome'] = $row['outcome'] ?? null;
            if (!$paid && in_array($view['outcome'], ['short', 'late'], true)) {
                $view['msg'] = 'closed_' . $view['outcome'];
            } elseif (!$paid && $view['outcome'] === 'unconfirmed') {
                $view['msg'] = 'invoice_expired';
            }
            $view['txid'] = $this->firstTxid($row);

            return $view + ['_history_ok' => false];
        }
        if ($state === 'new') {
            return $this->notReadyView($row, 'not_ready_chain');
        }

        return $this->buildView($row, $this->evaluateRow($row, $invoice), $flags + ['delayed' => (int) $row['check_errors'] > 0]);
    }

    /** The transaction id of the first payment recorded for the row, or null. */
    private function firstTxid(array $row): ?string
    {
        $present = $this->presentOutputs((int) $row['id']);

        return $present === [] ? null : (string) $present[0]['txid'];
    }

    private function notReadyView(array $row, string $msg): array
    {
        $view = $this->plainView('not_ready', $msg);
        $errors = (int) $row['check_errors'];
        if ($errors > 0) {
            $view['retry_in'] = max(20, (int) $row['next_check_at'] - $this->now());
        }

        return $view + ['_history_ok' => false];
    }

    /**
     * @param array{eval: array, outputs: list<array>, total: float, currency: string, quote: ?array} $ev
     */
    private function buildView(array $row, array $ev, array $flags): array
    {
        $eval = $ev['eval'];
        $now = $this->now();
        $state = (string) $eval['state'];
        $hasOutputs = $ev['outputs'] !== [];

        if ($ev['quote'] === null) {
            return $this->notReadyView($row, 'not_ready_rate');
        }
        if (in_array($state, ['short', 'late'], true)) {
            // The row is finished by evaluateAndSettle(). Until then the page shows no address.
            $view = $this->plainView('closed', 'closed_' . $state);
            $view['outcome'] = $state;
            $view['txid'] = $this->firstTxid($row);

            return $view + ['_history_ok' => false];
        }
        if ($state === 'waiting' && !$hasOutputs && empty($eval['quote_valid'])) {
            $state = 'expired';
        }
        $finalizing = false;
        if ($state === 'paid') {
            // The invoice is marked paid only by settle(); until then the customer sees "finalizing".
            $state = 'seen';
            $finalizing = true;
        }

        $showAddress = in_array($state, ['waiting', 'partial', 'seen'], true);
        $due = $eval['due_sats'];
        if ($state === 'seen' && ($due === null || $due <= 0)) {
            $due = $ev['quote']['sats'];
        }
        $uri = null;
        $qr = null;
        $qrAddress = null;
        if ($showAddress && $due !== null && $due > 0) {
            $uri = 'bitcoin:' . $row['address'] . '?sv&amount=' . number_format($due / self::SATOSHIS_PER_BSV, 8, '.', '');
            $qr = Payment_Adapter_Bitcoinsv_Qr::bits($uri);
            $qrAddress = Payment_Adapter_Bitcoinsv_Qr::bits((string) $row['address']);
        }

        // Same rule as requoteDue(): no new price while any output is recorded, present or not. A new price is
        // possible from the first successful check after the price ran out.
        $canRequote = $state === 'expired' && !$hasOutputs && empty($ev['any_outputs']) && $ev['quote'] !== null
            && $now > (int) $row['quote_at'] + self::QUOTE_TTL
            && (int) ($row['last_check_ok_at'] ?? 0) > (int) $row['quote_at'] + self::QUOTE_TTL;
        $msg = match ($state) {
            'seen' => $finalizing ? 'finalizing' : 'seen',
            // No new price is ever possible once an output was recorded: the invoice has expired.
            'expired' => empty($ev['any_outputs']) ? 'expired' : 'invoice_expired',
            default => $state,
        };

        $delayed = !empty($flags['delayed']);
        $retry = match ($state) {
            'waiting', 'partial', 'expired' => 20,
            'seen' => 60,
            'paid' => 0,
            default => 60,
        };
        if ($delayed && $state !== 'paid') {
            $retry = max(self::RECHECK_ACTIVE, (int) $row['next_check_at'] - $now);
        }
        if (isset($flags['retry_in'])) {
            $retry = (int) $flags['retry_in'];
        }

        return [
            'v' => 1,
            'state' => $state,
            'delayed' => $delayed,
            'now' => $now,
            'deadline' => in_array($state, ['waiting', 'partial'], true) ? $eval['deadline'] : null,
            'address' => $showAddress ? (string) $row['address'] : null,
            'currency' => $ev['currency'],
            'fiat_total' => self::moneyFormat($ev['total'], $ev['currency']),
            'rate' => $showAddress && $row['quote_rate'] !== null ? self::moneyFormat((float) $row['quote_rate'], (string) $row['quote_currency']) : null,
            'rate_currency' => (string) ($row['quote_currency'] ?? ''),
            'quote_bsv' => $showAddress ? self::bsv($ev['quote']['sats']) : null,
            'received_bsv' => self::bsv((int) $eval['received_sats']),
            'due_bsv' => $showAddress ? self::bsv($due) : null,
            'uri' => $uri,
            'qr' => $qr,
            'qr_address' => $qrAddress,
            'confirmations' => $this->minConfirmations,
            'msg' => $msg,
            'retry_in' => $retry,
            'can_requote' => $canRequote,
            // The price of a waiting row with no output ever recorded is set again when its countdown ends.
            'refreshes' => $state === 'waiting' && empty($ev['any_outputs']),
            'dropped' => !empty($row['dropped_at']) && !$hasOutputs,
            'txid' => $this->firstTxid($row),
            '_history_ok' => !empty($flags['_history_ok']),
        ];
    }

    private function recordNote(array $row, array $ev): string
    {
        $required = $this->minConfirmations;
        $tip = $ev['tip'] ?? null;
        $note = sprintf(
            'Bitcoin SV (BSV) payment to %s. Received %s BSV of %s BSV.',
            $row['address'],
            self::bsv((int) $ev['eval']['received_sats']),
            self::bsv($ev['quote'] === null ? 0 : $ev['quote']['sats'])
        );
        if ($row['quote_rate'] !== null) {
            $note .= sprintf(
                ' Rate: 1 BSV = %s %s (%s, %s).',
                self::moneyFormat((float) $row['quote_rate'], (string) $row['quote_currency']),
                (string) $row['quote_currency'],
                ($row['quote_source'] ?? null) === 'bananablocks' ? 'BananaBlocks' : 'CoinGecko',
                date('Y-m-d H:i:s', (int) $row['quote_at'])
            );
        }
        $note .= ' Outputs: ';
        $first = true;
        foreach ($ev['outputs'] as $o) {
            if ($o['height'] === null) {
                $state = 'unconfirmed, 0 / ' . $required . ' confirmations';
            } else {
                // The count stops at the confirmations required.
                $count = $tip === null ? 1 : max(1, (int) $tip - (int) $o['height'] + 1);
                $state = 'block ' . $o['height'] . ', ' . min($required, $count) . ' / ' . $required . ' confirmations';
            }
            $entry = ($first ? '' : '; ') . $o['txid'] . ':' . $o['vout'] . ' ' . $o['sats'] . ' sats (' . $state . ')';
            if (strlen($note) + strlen($entry) > 3000) {
                break;
            }
            $note .= $entry;
            $first = false;
        }

        return $note . $this->flagNotes($row);
    }

    /**
     * Creates or updates the single FOSSBilling transaction of this invoice row. A transaction that is
     * Processed is never changed again. Only a Processed one carries the invoice total as its amount, and an Error
     * one the value that came in ($amount).
     */
    private function ensureRecordRow(array $row, array $ev, string $status, ?string $error, ?string $txnStatus = null, ?string $note = null, ?float $amount = null): int
    {
        $store = $this->store();
        $db = $this->di['db'];
        $recordId = $row['fb_transaction_id'] === null ? 0 : (int) $row['fb_transaction_id'];
        $first = $ev['outputs'][0] ?? null;
        if ($recordId !== 0 && $db->load('Transaction', $recordId) === null) {
            // An admin deleted the record. A new one is made. The credited flag of the row stays as it is.
            $recordId = 0;
        }

        if ($recordId === 0) {
            if ($first === null) {
                throw new Payment_Exception('No payment output is recorded for this invoice.', null, self::CODE_CONFIG);
            }
            $ref = $first['txid'] . ':' . $first['vout'];
            $recordId = (int) $this->newTransaction($row, $ref, $this->recordNote($row, $ev))->id;
            $store->updateInvoiceRow((int) $row['id'], ['fb_transaction_id' => $recordId]);
        }

        $tx = $db->getExistingModelById('Transaction', $recordId);
        if ((string) $tx->status === 'processed') {
            return $recordId;
        }
        if ($txnStatus === null) {
            $txnStatus = match ($ev['eval']['state']) {
                'paid' => 'confirmed',
                'partial' => 'partial',
                default => 'seen',
            };
        }
        $tx->type = class_exists('Payment_Transaction') ? Payment_Transaction::TXTYPE_PAYMENT : 'payment';
        $tx->currency = $ev['currency'];
        $tx->txn_status = $txnStatus;
        $tx->note = $note ?? $this->recordNote($row, $ev);
        $tx->status = $status;
        $tx->error = $error;
        if ($status === 'processed') {
            $tx->amount = number_format($ev['total'], 2, '.', '');
        } elseif ($amount !== null) {
            $tx->amount = number_format($amount, 2, '.', '');
        }
        $tx->updated_at = date('Y-m-d H:i:s');
        $db->store($tx);

        return $recordId;
    }

    /**
     * The price ran out and the invoice is still unpaid: the payments are short ("short"), the full amount arrived
     * with part of it after the price ran out ("late"), or a full payment in time did not get its confirmations
     * within the monitoring period ("unconfirmed"). The transaction becomes Error, the invoice gets a note, and the
     * row stops asking the customer to pay.
     */
    private function finishUnsettled(array $row, array $ev, object $invoice, string $kind): array
    {
        $store = $this->store();
        $received = (int) $ev['eval']['received_sats'];
        $quoted = (int) $ev['quote']['sats'];
        $txid = (string) ($ev['outputs'][0]['txid'] ?? '');
        if ($kind === 'unconfirmed') {
            $text = self::INVALID_TEXT;
            $invoiceNote = $text;
            $this->log('warning', 'Bitcoin SV (BSV) invoice #%s has payments that failed to confirm on time.', (string) $row['invoice_id']);
        } elseif ($kind === 'late') {
            $text = self::LATE_TEXT;
            $invoiceNote = $text;
        } else {
            $text = sprintf(
                'The payment page closed partly paid (%s BSV of %s BSV arrived in your wallet). Settle it with the client.',
                self::bsv($received),
                self::bsv($quoted)
            );
            $invoiceNote = sprintf(
                'Bitcoin SV (BSV) underpayment: received %s BSV of %s BSV expected to %s (tx %s). Invoice remains unpaid; no client credit was added.',
                self::bsv($received),
                self::bsv($quoted),
                (string) $row['address'],
                $txid
            );
        }
        $store->updateInvoiceRow((int) $row['id'], [
            'state' => 'review',
            'outcome' => $kind,
            'watch_until' => $this->watchEnd($row),
            'next_check_at' => $this->now() + self::WATCH_INTERVAL,
        ]);
        $row = $store->findInvoiceRowById((int) $row['id']);
        try {
            $amount = min($this->fiatValue($row, $received), (float) $ev['total']);
            $this->ensureRecordRow($row, $ev, 'error', $text, ['late' => 'late', 'unconfirmed' => 'invalid'][$kind] ?? 'partial', null, $amount);
            $this->addInvoiceNote($row, $invoiceNote);
        } catch (\Throwable $e) {
            $this->log('warning', 'Could not write the BSV payment record: %s', $e->getMessage());
        }

        return $row;
    }

    /** The end of the watch of an address: 24 hours after the price ran out, and at least a few more passes. */
    private function watchEnd(array $row): int
    {
        $base = $row['quote_at'] === null ? $this->now() + self::MONITOR : (int) $row['quote_at'] + self::QUOTE_TTL + self::MONITOR;

        return max($base, $this->now() + 2 * self::WATCH_INTERVAL);
    }

    /**
     * Credits the client and pays the invoice. The invoice lock is held.
     */
    private function settle(array $row, array $ev, object $invoice): array
    {
        $store = $this->store();
        $db = $this->di['db'];
        $fresh = $db->load('Invoice', (int) $invoice->id);
        if (!$fresh || (string) $fresh->status !== 'unpaid') {
            return $this->closeOrReview($row, $fresh ?: null);
        }

        $recordId = 0;
        $oldRecordId = $row['fb_transaction_id'] === null ? 0 : (int) $row['fb_transaction_id'];
        try {
            $recordId = $this->ensureRecordRow($row, $ev, 'received', null);
            $row = $store->findInvoiceRowById((int) $row['id']);
            $invoiceService = $this->di['mod_service']('Invoice');
            $total = (float) $invoiceService->getTotalWithTax($fresh);

            if ((int) $row['credited'] === 0) {
                $earlier = $oldRecordId !== 0 && $oldRecordId !== $recordId ? $store->countTransactionCredits($oldRecordId) : 0;
                if ($store->countTransactionCredits($recordId) === 0 && $earlier === 0) {
                    $client = $db->getExistingModelById('Client', $fresh->client_id);
                    $description = sprintf('Bitcoin SV (BSV) payment to %s (tx %s)', (string) $row['address'], (string) ($ev['outputs'][0]['txid'] ?? ''));
                    $this->di['mod_service']('client')->addFunds($client, $total, $description, [
                        'amount' => $total,
                        'description' => $description,
                        'type' => 'transaction',
                        'rel_id' => (string) $recordId,
                    ]);
                }
                $store->updateInvoiceRow((int) $row['id'], ['credited' => 1]);
            }

            if ($invoiceService->isInvoiceTypeDeposit($fresh)) {
                $invoiceService->markAsPaid($fresh);
            } else {
                if (empty($fresh->approved)) {
                    $invoiceService->approveInvoice($fresh, ['use_credits' => false]);
                }
                $invoiceService->payInvoiceWithCredits($fresh);
            }

            $after = $db->load('Invoice', (int) $invoice->id);
            if ($after && (string) $after->status === 'paid') {
                // More satoshis than the quote asked for: the invoice is paid as usual and the surplus is noted.
                $over = (int) ($ev['eval']['over_sats'] ?? 0);
                $newOver = $over > 0 && (int) ($row['paid_over'] ?? 0) === 0;
                if ($newOver) {
                    $store->updateInvoiceRow((int) $row['id'], ['paid_over' => $over, 'paid_over_fiat' => number_format((float) $ev['eval']['over_fiat'], 2, '.', '')]);
                    $row = $store->findInvoiceRowById((int) $row['id']);
                }
                $this->ensureRecordRow($row, $ev, 'processed', null, 'confirmed');
                $store->updateInvoiceRow((int) $row['id'], [
                    'state' => 'paid',
                    'paid_at' => $this->now(),
                    'watch_until' => $this->watchEnd($row),
                    'next_check_at' => $this->now() + self::WATCH_INTERVAL,
                ]);
                $this->log('info', 'Bitcoin SV (BSV) payment settled invoice #%s', (string) $invoice->id);
                $counted = array_flip((array) ($ev['eval']['counted'] ?? []));
                if ($newOver) {
                    $receivedSats = 0;
                    foreach ($ev['outputs'] as $o) {
                        if (isset($counted[$o['txid'] . ':' . $o['vout']])) {
                            $receivedSats += (int) $o['sats'];
                        }
                    }
                    $this->addInvoiceNote($row, sprintf(
                        'Bitcoin SV (BSV) overpayment: received %s BSV; expected %s BSV to %s (tx %s). Invoice credited for the invoice total only.',
                        self::bsv($receivedSats),
                        self::bsv((int) $ev['quote']['sats']),
                        (string) $row['address'],
                        (string) ($ev['outputs'][0]['txid'] ?? '')
                    ));
                    $this->log('info', 'Bitcoin SV (BSV) payment for invoice #%s was over the amount due: %s', (string) $invoice->id, self::paidOverMessage($over, (float) $ev['eval']['over_fiat'], (string) $ev['currency']));
                }
                // Money that arrived but was not part of the payment (late, or not confirmed enough) is the client's credit.
                foreach ($ev['outputs'] as $o) {
                    if (!isset($counted[$o['txid'] . ':' . $o['vout']])) {
                        $this->recordStray($store->findInvoiceRowById((int) $row['id']) ?? $row, $o, $after);
                    }
                }
            } else {
                // The money was received and credited. The invoice cannot be paid from the balance now.
                $this->ensureRecordRow(
                    $row,
                    $ev,
                    'processed',
                    null,
                    'confirmed',
                    $this->recordNote($row, $ev) . "\n" . 'This payment is in the client\'s balance, which does not cover what the invoice asks for now.'
                );
                $store->updateInvoiceRow((int) $row['id'], ['state' => 'review']);
            }
        } catch (\Throwable $e) {
            $this->log('warning', 'Bitcoin SV (BSV) settlement of invoice #%s failed: %s', (string) $invoice->id, $e->getMessage());
            try {
                $this->ensureRecordRow($store->findInvoiceRowById((int) $row['id']) ?? $row, $ev, 'error', substr($e->getMessage(), 0, 500));
            } catch (\Throwable) {
                // The next check tries again.
            }
        }

        return $store->findInvoiceRowById((int) $row['id']);
    }

    /**
     * Money that came in after the invoice was paid or closed, as a transaction of its own (one per output).
     * When the invoice is already paid the money is added to the client's balance with a note. For any other
     * invoice state it is an Error transaction for the merchant to look at.
     */
    private function recordStray(array $row, array $o, ?object $invoice): void
    {
        $db = $this->di['db'];
        $store = $this->store();
        $ref = $o['txid'] . ':' . $o['vout'];
        $tx = $this->findTransaction($ref);
        if ($tx !== null && in_array((string) $tx->status, ['processed', 'error'], true)) {
            return;
        }
        $txid = (string) $o['txid'];
        $outputLine = $ref . ' ' . $o['sats'] . ' sats (' . ($o['height'] === null ? 'unconfirmed' : 'block ' . $o['height']) . ')';
        $note = sprintf('Bitcoin SV (BSV) payment to %s. Received %s BSV. Outputs: %s', (string) $row['address'], self::bsv((int) $o['sats']), $outputLine);
        if ($tx === null) {
            $tx = $this->newTransaction($row, $ref, $note);
            if ($row['fb_transaction_id'] === null) {
                $store->updateInvoiceRow((int) $row['id'], ['fb_transaction_id' => (int) $tx->id]);
            }
        }
        $status = $invoice === null ? 'deleted' : (string) $invoice->status;
        $value = $this->fiatValue($row, (int) $o['sats']);
        $tx->currency = (string) ($row['quote_currency'] ?? '');
        $tx->updated_at = date('Y-m-d H:i:s');
        $paidByGateway = (string) $row['state'] === 'paid' || (int) $row['credited'] === 1;
        $topUp = false;
        if ($status === 'paid' && $value > 0 && $invoice !== null && !$paidByGateway) {
            // The invoice was marked paid by hand: the money is recorded, not added to the client's balance.
            $tx->txn_status = 'confirmed';
            $tx->status = 'processed';
            $tx->error = null;
            $tx->amount = number_format($value, 2, '.', '');
            $tx->note = 'The invoice was marked paid by hand before this payment was recorded, so it was not added to the client\'s balance. Check whether the client also paid another way.' . "\n" . $note;
        } elseif ($status === 'paid' && $value > 0 && $invoice !== null && !$this->outputSettled($row, $o)) {
            // Not confirmed enough yet: it is looked at again on the next watch pass.
            $tx->txn_status = 'seen';
            $tx->status = 'received';
            $tx->error = null;
            $tx->note = $note;
        } elseif ($status === 'paid' && $value > 0 && $invoice !== null) {
            $description = sprintf('Bitcoin SV (BSV) payment to %s (tx %s)', (string) $row['address'], $txid);
            if ($store->countTransactionCredits((int) $tx->id) === 0) {
                $client = $db->getExistingModelById('Client', $invoice->client_id);
                $this->di['mod_service']('client')->addFunds($client, $value, $description, [
                    'amount' => $value,
                    'description' => $description,
                    'type' => 'transaction',
                    'rel_id' => (string) $tx->id,
                ]);
            }
            $tx->txn_status = 'confirmed';
            $tx->status = 'processed';
            $tx->error = null;
            $tx->amount = number_format($value, 2, '.', '');
            $tx->note = 'The invoice was already paid; this payment is kept as the client\'s credit. Send it back from your wallet if they ask.' . "\n" . $note;
            $this->log('warning', 'Bitcoin SV (BSV) transaction %s arrived after invoice #%s was paid; %s %s added to the client\'s credit.', $txid, (string) $row['invoice_id'], number_format($value, 2, '.', ''), (string) ($row['quote_currency'] ?? ''));
        } else {
            $tx->txn_status = 'seen';
            $tx->status = 'error';
            $outcome = $row['outcome'] ?? null;
            $topUp = $status === 'unpaid' && in_array($outcome, ['short', 'late'], true);
            if ($topUp) {
                // A payment after the price ran out on an invoice that closed short or late: the text says
                // whether all the payments now reach the amount.
                $tx->error = $outcome === 'late' ? self::LATE_TEXT : self::PARTIAL_TEXT;
            } else {
                $tx->error = $status === 'paid'
                    ? 'Bitcoin SV (BSV) transaction ' . $txid . ' was paid, but this invoice was already paid. Check for a double payment.'
                    : 'Bitcoin SV (BSV) transaction ' . $txid . ' was paid while the invoice is "' . $status . '". It was not marked paid; please review.';
            }
            $tx->amount = number_format(min($value, (float) ($row['quote_fiat'] ?? $value)), 2, '.', '');
            $tx->note = $note;
        }
        $db->store($tx);
        if ($topUp) {
            $this->addInvoiceNote($row, $tx->error . ' (tx ' . $txid . ')');
        }
    }

    /** An output has the confirmations the Policy Speed asks for, counted from the chain height. */
    private function outputSettled(array $row, array $o): bool
    {
        $min = $this->minConfirmations;
        if ($o['height'] === null) {
            return false;
        }
        if ($min <= 1) {
            return true;
        }
        try {
            $tip = $this->apiFor((string) $row['network'])->tipHeight();
        } catch (Payment_Adapter_Bitcoinsv_TemporaryError) {
            return false;
        }

        return $tip - (int) $o['height'] + 1 >= $min;
    }

    /**
     * Money that came in after an invoice was paid by this gateway is credited once it has enough confirmations.
     * Until then its transaction stays Received and is looked at again.
     *
     * @return bool true while such money still waits
     */
    private function settlePendingStrays(array $row, ?object $invoice): bool
    {
        if ((string) $row['state'] !== 'paid' || $invoice === null) {
            return false;
        }
        $waiting = false;
        foreach ($this->presentOutputs((int) $row['id']) as $o) {
            $tx = $this->findTransaction($o['txid'] . ':' . $o['vout']);
            if ($tx === null || (string) $tx->status !== 'received' || (int) $tx->id === (int) ($row['fb_transaction_id'] ?? 0)) {
                continue;
            }
            try {
                $this->recordStray($row, $o, $invoice);
            } catch (\Throwable $e) {
                $this->log('warning', 'Could not write the BSV payment record: %s', $e->getMessage());
            }
            $tx = $this->findTransaction($o['txid'] . ':' . $o['vout']);
            if ($tx !== null && (string) $tx->status === 'received') {
                $waiting = true;
            }
        }

        return $waiting;
    }

    /**
     * The invoice cannot be paid by this gateway any more. One last chain check
     * finds money that arrived before the invoice was closed, then the row is
     * closed (nothing received) or sent to review (money received).
     */
    private function refreshThenClose(array $row, ?object $invoice, string $mode): array
    {
        if ($row['state'] === 'open' && $this->shouldCall($row, $mode, $this->now())) {
            try {
                $address = (string) $row['address'];
                $hist = $this->apiFor((string) $row['network'])->historyAll([$address])[$address] ?? null;
                if ($hist === null || empty($hist['ok'])) {
                    throw new Payment_Adapter_Bitcoinsv_TemporaryError('The chain data provider returned no history for the address.');
                }
                [$row] = $this->processHistory($row, $hist, null);
                if (!($hist['complete'] ?? true)) {
                    // A confirmed-only answer can add a payment but cannot show there is none.
                    return $this->noteTemporary($row, new Payment_Adapter_Bitcoinsv_TemporaryError('Only a provider that sees confirmed payments answered.'));
                }
            } catch (Payment_Adapter_Bitcoinsv_TemporaryError $e) {
                return $this->noteTemporary($row, $e);
            }
        } elseif ($row['state'] === 'open') {
            return $row;
        }

        return $this->closeOrReview($row, $invoice);
    }

    /**
     * The invoice cannot be paid by this gateway any more.
     */
    private function closeOrReview(array $row, ?object $invoice): array
    {
        $store = $this->store();
        $present = $this->presentOutputs((int) $row['id']);
        if ($present === []) {
            if ($row['state'] !== 'closed') {
                $store->updateInvoiceRow((int) $row['id'], [
                    'state' => 'closed',
                    'watch_until' => $this->watchEnd($row),
                    'next_check_at' => $this->now() + self::WATCH_INTERVAL,
                ]);
            }

            return $store->findInvoiceRowById((int) $row['id']);
        }
        if ($row['state'] === 'paid') {
            return $row;
        }

        $store->updateInvoiceRow((int) $row['id'], ['state' => 'review']);
        $row = $store->findInvoiceRowById((int) $row['id']);
        foreach ($present as $o) {
            try {
                $this->recordStray($row, $o, $invoice);
            } catch (\Throwable $e) {
                $this->log('warning', 'Could not write the BSV payment record: %s', $e->getMessage());
            }
        }

        return $row;
    }

    private function requoteDue(array $row): bool
    {
        $row = $this->store()->findInvoiceRowById((int) $row['id']) ?? $row;

        return $row['state'] === 'open'
            && $row['quote_at'] !== null
            && $this->now() > (int) $row['quote_at'] + self::QUOTE_TTL
            && $this->store()->listOutputs((int) $row['id']) === [];
    }

    /**
     * A new price is set only when the check made for this request answered and found no payment.
     */
    private function requoteIfAllowed(array $row, array $view, int $startedAt): array
    {
        if (empty($view['can_requote'])) {
            return $view;
        }
        $store = $this->store();
        $lock = $this->invoiceLockName((int) $row['invoice_id']);
        if (!$store->lock($lock, 0)) {
            return $view;
        }
        try {
            $row = $store->findInvoiceRowById((int) $row['id']) ?? $row;
            $invoice = $this->di['db']->load('Invoice', (int) $row['invoice_id']);
            if ($invoice && (string) $invoice->status === 'unpaid' && $row['state'] === 'open'
                && (int) ($row['last_check_ok_at'] ?? 0) >= $startedAt - self::ACTION_RECHECK_MIN_AGE
                && $store->listOutputs((int) $row['id']) === []) {
                $row = $this->ensureQuote($row, $invoice, true);

                return $this->viewFromStored($row, $invoice, ['_history_ok' => true]);
            }
        } finally {
            $store->unlock($lock);
        }

        return $view;
    }

    // ------------------------------------------------------------------
    // FOSSBilling callback (ipn.php) and cron batch
    // ------------------------------------------------------------------

    public function processTransaction($api_admin, int $id, array $data, int $gateway_id): void
    {
        $this->store()->ensureSchema();
        $tx = $this->di['db']->getExistingModelById('Transaction', $id);
        $store = $this->store();
        $source = $data['source'] ?? null;
        $recordRow = $store->findInvoiceRowByTransactionId($id);
        if ($recordRow !== null || $source === 'bsv-gateway') {
            if ($recordRow !== null) {
                $this->checkRow($recordRow, 'admin');
            }

            return;
        }

        // A callback row that is not a record row has no work left. FOSSBilling's cron and the
        // payment page use the companion module, so the row is removed.
        $this->di['db']->trash($tx);
    }

    /**
     * The state of one invoice for the payment page. Called by the guest API of the companion
     * module. Reads and checks the chain within the usual limits and writes no transaction row.
     *
     * @return array the page view, or ['stale' => true] when the token or the invoice does not match
     */
    public function pageStatus(int $invoiceId, string $token, string $action): array
    {
        $this->store()->ensureSchema();
        $row = $invoiceId > 0 ? $this->store()->findInvoiceRow($this->gatewayId(), $invoiceId, $this->network()) : null;
        if ($row === null || !hash_equals($this->statusToken($invoiceId, (string) $row['address']), $token)) {
            return ['stale' => true];
        }
        $mode = $action === 'requote' ? 'requote' : 'poll';
        if ($action === 'requote' && !$this->requoteDue($row)) {
            // A new price is only possible for an open row without a payment, after the old one expired.
            return $this->viewForBrowser($this->viewFromStored($row));
        }
        $startedAt = $this->now();
        $view = $this->checkRow($row, $mode);
        if ($action === 'requote') {
            $view = $this->requoteIfAllowed($row, $view, $startedAt);
        }

        return $this->viewForBrowser($view);
    }

    /**
     * Runs one pass over the pending payments. FOSSBilling's cron calls it through the companion module.
     */
    public function recheckPending(): void
    {
        self::ensureModuleFiles();
        $this->store()->ensureSchema();
        $this->runBatch($this->gatewayId());
    }

    /** Internal keys (they start with an underscore) never leave the server. */
    private function viewForBrowser(array $view): array
    {
        foreach (array_keys($view) as $k) {
            if (is_string($k) && str_starts_with($k, '_')) {
                unset($view[$k]);
            }
        }

        return $view;
    }

    private function runBatch(int $gatewayId): void
    {
        $api = $this->api();
        $store = $this->store();
        $now = $this->now();
        if ($api->cacheGet('bsv_gateway.batch.' . $gatewayId) !== null) {
            return;
        }
        $api->cachePut('bsv_gateway.batch.' . $gatewayId, $now, self::BATCH_MIN_INTERVAL);

        $batchLock = 'fb:bsv:batch:' . $gatewayId;
        if (!$store->lock($batchLock, 0)) {
            return;
        }

        try {
            $this->expireDormant($gatewayId, $now);
            $this->runBatchRows($store->listDueRows($gatewayId, $now), false);
            $this->runBatchRows($store->listWatchRows($gatewayId, $now), true);
        } finally {
            $store->unlock($batchLock);
        }
    }

    /**
     * Checks rows in groups of 20 addresses, one group per network.
     * Watched rows are paid or closed rows that are still checked for money that arrives late.
     *
     * @param list<array> $rows
     */
    private function runBatchRows(array $rows, bool $watch): void
    {
        $store = $this->store();
        $byNetwork = [];
        foreach ($rows as $row) {
            $byNetwork[(string) $row['network']][] = $row;
        }

        foreach ($byNetwork as $network => $networkRows) {
            $api = $this->apiFor((string) $network);
            foreach (array_chunk($networkRows, self::BATCH_CHUNK) as $chunk) {
                $locked = [];
                $work = [];
                try {
                    foreach ($chunk as $row) {
                        $name = $this->invoiceLockName((int) $row['invoice_id']);
                        if (!$store->lock($name, 0)) {
                            continue;
                        }
                        $locked[] = $name;
                        $row = $store->findInvoiceRowById((int) $row['id']);
                        if ($row === null) {
                            continue;
                        }
                        $invoice = $this->di['db']->load('Invoice', (int) $row['invoice_id']);
                        if ($watch) {
                            if (in_array($row['state'], ['paid', 'closed'], true) || ($row['state'] === 'review' && !empty($row['outcome']))) {
                                $work[(string) $row['address']] = [$row, $invoice ?: null];
                            }
                            continue;
                        }
                        if ($row['state'] !== 'open') {
                            continue;
                        }
                        if (!$invoice || (string) $invoice->status !== 'unpaid') {
                            $this->refreshThenClose($row, $invoice ?: null, 'admin');
                            continue;
                        }
                        $work[(string) $row['address']] = [$row, $invoice];
                    }
                    if ($work === []) {
                        continue;
                    }

                    try {
                        $histories = $api->historyAll(array_keys($work));
                    } catch (Payment_Adapter_Bitcoinsv_TemporaryError $e) {
                        foreach ($work as [$row]) {
                            $this->noteTemporary($row, $e);
                        }
                        $this->logNoProvider($api);
                        break;
                    }

                    $ready = [];
                    $merged = [];
                    foreach ($work as $address => [$row, $invoice]) {
                        $h = $histories[$address] ?? null;
                        if ($h === null || empty($h['ok'])) {
                            $this->noteTemporary($row, new Payment_Adapter_Bitcoinsv_TemporaryError('The chain data provider returned no history for the address.'));
                            continue;
                        }
                        $fetch = $this->txidsToFetch($row, $h);
                        $ready[$address] = [$row, $invoice, $h];
                        foreach ($fetch as $txid) {
                            $merged[$txid] = true;
                        }
                    }

                    $txs = [];
                    if ($merged !== []) {
                        try {
                            $txs = $api->txDetails(array_slice(array_map('strval', array_keys($merged)), 0, self::MAX_NEW_TXIDS_PER_CHECK));
                        } catch (Payment_Adapter_Bitcoinsv_TemporaryError $e) {
                            foreach ($ready as [$row]) {
                                $this->noteTemporary($row, $e);
                            }
                            break;
                        }
                    }

                    foreach ($ready as [$row, $invoice, $h]) {
                        $before = count($store->listOutputs((int) $row['id']));
                        $resolved = $this->applyChainData($row, $h, $txs) && ($h['complete'] ?? true);
                        $row = $store->findInvoiceRowById((int) $row['id']);
                        if ($watch) {
                            $this->afterWatch($row, $invoice, $before);
                            continue;
                        }
                        $delayed = !($h['complete'] ?? true);
                        if ($delayed) {
                            $row = $this->noteTemporary($row, new Payment_Adapter_Bitcoinsv_TemporaryError('Only a provider that sees confirmed payments answered.'));
                        }
                        // An incomplete answer keeps the wait that noteTemporary() set.
                        $this->evaluateAndSettle($row, $invoice, [
                            'mode' => 'batch', 'checked' => !$delayed, 'resolved' => $resolved,
                            'delayed' => $delayed, 'history_ok' => $resolved,
                        ]);
                    }
                } finally {
                    foreach ($locked as $name) {
                        $store->unlock($name);
                    }
                }
            }
        }
    }

    /**
     * One error line an hour in FOSSBilling's log when no chain data provider answered a cron pass.
     */
    private function logNoProvider(Payment_Adapter_Bitcoinsv_Api $api): void
    {
        $key = 'bsv_gateway.noprovider.' . $this->gatewayId();
        if ($api->cacheGet($key) !== null) {
            return;
        }
        $api->cachePut($key, 1, 3600);
        $this->log('error', 'Bitcoin SV (BSV): no chain data provider answered. Pending payments are checked again on the next cron run.');
    }

    /**
     * A paid or closed row was checked again. New money is recorded as a transaction of its own.
     */
    private function afterWatch(array $row, ?object $invoice, int $outputsBefore): void
    {
        $store = $this->store();
        $now = $this->now();
        $store->updateInvoiceRow((int) $row['id'], [
            'next_check_at' => $now + self::WATCH_INTERVAL,
            'last_check_ok_at' => $now,
            'check_errors' => 0,
            'last_error' => null,
        ]);
        $waiting = $row['state'] === 'paid' && $this->trackConfirmations($row);
        $this->recordNewOutputs($row, $invoice, $outputsBefore);
        $fresh = $store->findInvoiceRowById((int) $row['id']) ?? $row;
        if ($this->settlePendingStrays($fresh, $invoice)) {
            $waiting = true;
        }
        if ($waiting) {
            // Payments of a paid invoice are read until each has 6 confirmations.
            $store->updateInvoiceRow((int) $row['id'], ['watch_until' => max((int) ($fresh['watch_until'] ?? 0), $now + 2 * self::WATCH_INTERVAL)]);
        }
    }

    private function recordNewOutputs(array $row, ?object $invoice, int $outputsBefore): void
    {
        $store = $this->store();
        $all = $store->listOutputs((int) $row['id']);
        if (count($all) <= $outputsBefore) {
            return;
        }

        $present = $this->presentOutputs((int) $row['id']);
        if ($row['state'] === 'closed' && $outputsBefore === 0 && $invoice !== null && (string) $invoice->status === 'unpaid') {
            // Money arrived and the invoice can be paid again: the normal checks take over.
            $store->updateInvoiceRow((int) $row['id'], ['state' => 'open', 'watch_until' => null, 'next_check_at' => 0]);

            return;
        }

        $received = array_sum(array_map(static fn (array $o): int => (int) $o['sats'], $present));
        $store->updateInvoiceRow((int) $row['id'], [
            'received_sats' => $received,
            'state' => $row['state'] === 'paid' ? 'paid' : 'review',
        ]);
        $row = $store->findInvoiceRowById((int) $row['id']);
        if (($row['outcome'] ?? null) === 'short' && $row['state'] === 'review' && $invoice !== null
            && (string) $invoice->status === 'unpaid' && $row['quote_sats'] !== null) {
            $row = $this->rejudgeShort($row, $invoice);
        }
        foreach (array_slice($all, $outputsBefore) as $o) {
            if ((int) $o['present'] !== 1) {
                continue;
            }
            try {
                $this->recordStray($row, $o, $invoice);
            } catch (\Throwable $e) {
                $this->log('warning', 'Could not write the BSV payment record: %s', $e->getMessage());
            }
        }
    }

    /**
     * New money reached a row that closed short: all its payments are judged again. When they now reach the amount,
     * the row is recorded as paid late. The invoice is never paid by this.
     */
    private function rejudgeShort(array $row, object $invoice): array
    {
        $ev = $this->evaluateRow($row, $invoice);
        $received = (int) $ev['eval']['received_sats'];
        $minAccept = $ev['eval']['min_accept'] ?? null;
        if ($minAccept === null || $received < (int) $minAccept) {
            return $row;
        }
        $store = $this->store();
        $store->updateInvoiceRow((int) $row['id'], ['outcome' => 'late']);
        $row = $store->findInvoiceRowById((int) $row['id']);
        try {
            $amount = min($this->fiatValue($row, $received), (float) $ev['total']);
            $this->ensureRecordRow($row, $ev, 'error', self::LATE_TEXT, 'late', null, $amount);
        } catch (\Throwable $e) {
            $this->log('warning', 'Could not write the BSV payment record: %s', $e->getMessage());
        }

        return $row;
    }

    /**
     * Every settling output of a paid invoice is read on each watch pass until it has 6 confirmations.
     * The time of the sixth confirmation is recorded, and the output is not counted again after that.
     *
     * @return bool true while an output still waits for its sixth confirmation
     */
    private function trackConfirmations(array $row): bool
    {
        $store = $this->store();
        $pending = array_values(array_filter(
            $this->presentOutputs((int) $row['id']),
            static fn (array $o): bool => empty($o['conf6_at'])
        ));
        if ($pending === []) {
            return false;
        }
        try {
            $tip = $this->apiFor((string) $row['network'])->tipHeight();
        } catch (Payment_Adapter_Bitcoinsv_TemporaryError) {
            return true;
        }
        $waiting = false;
        foreach ($pending as $o) {
            if ($o['height'] !== null && $tip - (int) $o['height'] + 1 >= self::SETTLED_CONFIRMATIONS) {
                $store->updateOutput((int) $o['id'], ['conf6_at' => $this->now()]);
            } else {
                $waiting = true;
            }
        }

        return $waiting;
    }

    /**
     * An address without any payment is watched until 24 hours after its price ran out. Then it is left alone.
     */
    private function expireDormant(int $gatewayId, int $now): void
    {
        $store = $this->store();
        $cutoff = $now - (self::QUOTE_TTL + self::MONITOR);
        foreach ($store->listStaleOpenRows($gatewayId, $cutoff) as $row) {
            if ($this->presentOutputs((int) $row['id']) !== []) {
                continue;
            }
            $store->updateInvoiceRow((int) $row['id'], ['state' => 'expired']);
        }
    }

    // ------------------------------------------------------------------
    // Keys and addresses (BIP32 public derivation)
    // ------------------------------------------------------------------

    /**
     * Validate an extended public key (xpub/tpub), rejecting private keys (xprv/tprv),
     * unknown versions, invalid public key prefixes, and off-curve secp256k1 points.
     *
     * @return array{0: string, 1: string} [chainCode, compressedPubKey]
     */
    public static function validateExtendedPublicKey(string $xpub, bool $testnet = false): array
    {
        $decoded = self::base58CheckDecode($xpub);
        if (strlen($decoded) !== 78) {
            throw new Payment_Exception('Invalid extended public key length.');
        }

        $versionHex = strtolower(bin2hex(substr($decoded, 0, 4)));
        if (in_array($versionHex, self::XPRV_VERSIONS, true)) {
            throw new Payment_Exception('Never paste an extended private key (xprv/tprv). Provide an extended public key (xpub/tpub).');
        }

        $expectedVersion = $testnet ? self::TPUB_VERSION_TESTNET : self::XPUB_VERSION_MAINNET;
        if ($versionHex !== $expectedVersion) {
            throw new Payment_Exception(sprintf(
                'Invalid extended public key version (%s). Expected %s for %s.',
                $versionHex,
                $expectedVersion,
                $testnet ? 'Testnet (tpub)' : 'Mainnet (xpub)'
            ));
        }

        $chainCode = substr($decoded, 13, 32);
        $pubKey = substr($decoded, 45, 33);
        $prefix = ord($pubKey[0]);
        if ($prefix !== 0x02 && $prefix !== 0x03) {
            throw new Payment_Exception('Invalid compressed public key prefix in extended key.');
        }

        // Verify the public key lies on the secp256k1 curve
        self::decompressPoint($pubKey);

        return [$chainCode, $pubKey];
    }

    /**
     * Derive a P2PKH BSV address from a BIP32/BIP44 account xpub/tpub along m/{change}/{index}.
     */
    public static function deriveAddressFromXpub(string $xpub, int $change, int $index, bool $testnet = false): string
    {
        [$chainCode, $pubKey] = self::validateExtendedPublicKey($xpub, $testnet);

        [$chainWallet, $pubWallet] = self::ckdPub($pubKey, $chainCode, $change);
        [, $pubChild] = self::ckdPub($pubWallet, $chainWallet, $index);

        return self::publicKeyToAddress($pubChild, $testnet);
    }

    /**
     * Convert a 33-byte compressed secp256k1 public key to a Base58Check P2PKH BSV address.
     */
    public static function publicKeyToAddress(string $compressedPubKey, bool $testnet = false): string
    {
        if (strlen($compressedPubKey) !== 33 || !in_array(ord($compressedPubKey[0]), [0x02, 0x03], true)) {
            throw new Payment_Exception('Invalid compressed secp256k1 public key.');
        }
        self::decompressPoint($compressedPubKey);

        $sha256 = hash('sha256', $compressedPubKey, true);
        $ripemd160 = hash('ripemd160', $sha256, true);
        $versionByte = $testnet ? "\x6f" : "\x00";

        return self::base58CheckEncode($versionByte . $ripemd160);
    }

    /**
     * Extract the 20-byte hex hash160 from a Base58Check P2PKH BSV address.
     */
    public static function addressToPubKeyHashHex(string $address): string
    {
        $decoded = self::base58CheckDecode($address);
        if (strlen($decoded) !== 21 || !in_array(ord($decoded[0]), [0x00, 0x6f], true)) {
            throw new Payment_Exception('Invalid BSV P2PKH address.');
        }

        return strtolower(bin2hex(substr($decoded, 1, 20)));
    }

    /**
     * BIP32 non-hardened child public key derivation: CKDpub((K_par, c_par), i).
     *
     * @return array{0: string, 1: string} [childChainCode, childCompressedPubKey]
     */
    private static function ckdPub(string $parentPubKey, string $parentChainCode, int $index): array
    {
        if ($index < 0 || $index >= 0x80000000) {
            throw new Payment_Exception('Child index is out of range for non-hardened BIP32 derivation.');
        }

        $data = $parentPubKey . pack('N', $index);
        $i = hash_hmac('sha512', $data, $parentChainCode, true);
        $iL = substr($i, 0, 32);
        $iR = substr($i, 32, 32);

        $n = gmp_init(self::SECP256K1_N, 16);
        $scalar = gmp_init(bin2hex($iL), 16);
        if (gmp_cmp($scalar, $n) >= 0 || gmp_cmp($scalar, 0) === 0) {
            throw new Payment_Exception('Derived BIP32 child key scalar is out of secp256k1 bounds.');
        }

        $gPoint = [gmp_init(self::SECP256K1_GX, 16), gmp_init(self::SECP256K1_GY, 16)];
        $ilPoint = self::pointMul($gPoint, $scalar);
        $parentPoint = self::decompressPoint($parentPubKey);
        $childPoint = self::pointAdd($ilPoint, $parentPoint);

        if ($childPoint === null) {
            throw new Payment_Exception('Derived BIP32 child key resulted in point at infinity.');
        }

        $childPubKey = self::compressPoint($childPoint);
        return [$iR, $childPubKey];
    }

    /**
     * Decompress a 33-byte secp256k1 public key and verify that the point lies on the curve.
     *
     * @return array{0: \GMP, 1: \GMP}
     */
    private static function decompressPoint(string $compressed): array
    {
        if (strlen($compressed) !== 33) {
            throw new Payment_Exception('Invalid compressed public key length.');
        }
        $prefix = ord($compressed[0]);
        if ($prefix !== 0x02 && $prefix !== 0x03) {
            throw new Payment_Exception('Invalid compressed public key prefix.');
        }

        $p = gmp_init(self::SECP256K1_P, 16);
        $x = gmp_init(bin2hex(substr($compressed, 1, 32)), 16);
        if (gmp_cmp($x, 0) <= 0 || gmp_cmp($x, $p) >= 0) {
            throw new Payment_Exception('Public key X coordinate is out of field bounds.');
        }

        $ySq = gmp_mod(gmp_add(gmp_powm($x, 3, $p), 7), $p);
        $exp = gmp_div_q(gmp_add($p, 1), 4);
        $y = gmp_powm($ySq, $exp, $p);

        // Verify y^2 mod p == x^3 + 7 mod p (rejects off-curve X coordinates)
        if (gmp_cmp(gmp_powm($y, 2, $p), $ySq) !== 0) {
            throw new Payment_Exception('Public key point is not on the secp256k1 curve.');
        }

        $isOdd = gmp_intval(gmp_mod($y, 2)) === 1;
        $expectOdd = ($prefix === 0x03);
        if ($isOdd !== $expectOdd) {
            $y = gmp_sub($p, $y);
        }

        return [$x, $y];
    }

    /**
     * @param array{0: \GMP, 1: \GMP} $point
     */
    private static function compressPoint(array $point): string
    {
        [$x, $y] = $point;
        $prefix = gmp_intval(gmp_mod($y, 2)) === 0 ? "\x02" : "\x03";
        $xHex = str_pad(gmp_strval($x, 16), 64, '0', STR_PAD_LEFT);

        return $prefix . hex2bin($xHex);
    }

    /**
     * @param array{0: \GMP, 1: \GMP}|null $p1
     * @param array{0: \GMP, 1: \GMP}|null $p2
     * @return array{0: \GMP, 1: \GMP}|null
     */
    private static function pointAdd(?array $p1, ?array $p2): ?array
    {
        if ($p1 === null) {
            return $p2;
        }
        if ($p2 === null) {
            return $p1;
        }

        $p = gmp_init(self::SECP256K1_P, 16);
        [$x1, $y1] = $p1;
        [$x2, $y2] = $p2;

        if (gmp_cmp($x1, $x2) === 0) {
            if (gmp_cmp($y1, $y2) !== 0 || gmp_cmp($y1, 0) === 0) {
                return null;
            }
            $num = gmp_mod(gmp_mul(3, gmp_mul($x1, $x1)), $p);
            $den = gmp_invert(gmp_mod(gmp_mul(2, $y1), $p), $p);
        } else {
            $num = gmp_mod(gmp_sub($y2, $y1), $p);
            $dx = gmp_mod(gmp_sub($x2, $x1), $p);
            $den = gmp_invert($dx, $p);
        }

        if ($den === false) {
            return null;
        }

        $lambda = gmp_mod(gmp_mul($num, $den), $p);
        $x3 = gmp_mod(gmp_sub(gmp_sub(gmp_mul($lambda, $lambda), $x1), $x2), $p);
        $y3 = gmp_mod(gmp_sub(gmp_mul($lambda, gmp_sub($x1, $x3)), $y1), $p);

        return [$x3, $y3];
    }

    /**
     * @param array{0: \GMP, 1: \GMP} $point
     * @return array{0: \GMP, 1: \GMP}|null
     */
    private static function pointMul(array $point, \GMP $scalar): ?array
    {
        $result = null;
        $addend = $point;
        $k = $scalar;

        while (gmp_cmp($k, 0) > 0) {
            if (gmp_intval(gmp_mod($k, 2)) === 1) {
                $result = self::pointAdd($result, $addend);
            }
            $addend = self::pointAdd($addend, $addend);
            $k = gmp_div_q($k, 2);
        }

        return $result;
    }

    public static function base58CheckEncode(string $payload): string
    {
        $checksum = substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);
        $bytes = $payload . $checksum;

        $leadingZeros = 0;
        $len = strlen($bytes);
        while ($leadingZeros < $len && $bytes[$leadingZeros] === "\x00") {
            $leadingZeros++;
        }

        $num = gmp_init(bin2hex($bytes), 16);
        $encoded = '';
        while (gmp_cmp($num, 0) > 0) {
            [$num, $rem] = gmp_div_qr($num, 58);
            $encoded = self::BASE58_ALPHABET[gmp_intval($rem)] . $encoded;
        }

        return str_repeat('1', $leadingZeros) . $encoded;
    }

    public static function base58CheckDecode(string $base58): string
    {
        $base58 = trim($base58);
        if ($base58 === '') {
            throw new Payment_Exception('Empty Base58 string.');
        }

        $leadingOnes = 0;
        $len = strlen($base58);
        while ($leadingOnes < $len && $base58[$leadingOnes] === '1') {
            $leadingOnes++;
        }

        $num = gmp_init(0);
        for ($i = 0; $i < $len; $i++) {
            $pos = strpos(self::BASE58_ALPHABET, $base58[$i]);
            if ($pos === false) {
                throw new Payment_Exception('Invalid Base58 character encountered.');
            }
            $num = gmp_add(gmp_mul($num, 58), $pos);
        }

        $hex = gmp_cmp($num, 0) === 0 ? '' : gmp_strval($num, 16);
        if (strlen($hex) % 2 !== 0) {
            $hex = '0' . $hex;
        }

        $raw = str_repeat("\x00", $leadingOnes) . ($hex !== '' ? hex2bin($hex) : '');
        if (strlen($raw) < 5) {
            throw new Payment_Exception('Base58Check string too short.');
        }

        $payload = substr($raw, 0, -4);
        $checksum = substr($raw, -4);
        $expectedChecksum = substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);

        if (!hash_equals($expectedChecksum, $checksum)) {
            throw new Payment_Exception('Base58Check checksum verification failed.');
        }

        return $payload;
    }
}

/**
 * All SQL of the gateway, through FOSSBilling's shared Doctrine connection.
 */
class Payment_Adapter_Bitcoinsv_Store
{
    private bool $schemaReady = false;

    private const INVOICE_INSERT = [
        'gateway_id', 'invoice_id', 'network', 'xpub_fp', 'addr_index', 'address', 'state',
        'next_check_at', 'created_at', 'updated_at',
    ];
    private const INVOICE_UPDATE = [
        'state', 'issued_at', 'issued_height', 'baseline_txids', 'nomatch_txids', 'quote_sats', 'quote_fiat',
        'quote_currency', 'quote_rate', 'quote_source', 'quote_at', 'last_check_ok_at', 'next_check_at', 'check_errors',
        'last_error', 'received_sats', 'confirmed_sats', 'fb_transaction_id', 'credited', 'paid_at', 'watch_until',
        'invalid_at', 'invalid_txid', 'paid_over', 'paid_over_fiat', 'outcome', 'dropped_at',
    ];
    private const OUTPUT_INSERT = [
        'bsv_invoice_id', 'txid', 'vout', 'sats', 'first_seen_at', 'prev_check_at', 'last_seen_at',
        'present', 'height', 'block_time', 'lock_signal', 'created_at', 'updated_at',
    ];
    private const OUTPUT_UPDATE = ['present', 'height', 'block_time', 'last_seen_at', 'missing_since', 'lock_signal', 'conf6_at'];

    public function __construct(private $di)
    {
    }

    private function db()
    {
        return $this->di['dbal'];
    }

    public function ensureSchema(): void
    {
        if ($this->schemaReady) {
            return;
        }
        $cache = $this->di['cache'];
        try {
            if ($cache->getItem('bsv_gateway.schema.v5')->isHit()) {
                $this->schemaReady = true;

                return;
            }
        } catch (\Throwable) {
            // A broken cache only means the statements run again.
        }

        $locked = $this->lock('fb:bsv:schema', 10);
        try {
            $this->db()->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `bsv_gateway_invoice` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `gateway_id` INT UNSIGNED NOT NULL,
  `invoice_id` BIGINT UNSIGNED NOT NULL,
  `network` VARCHAR(4) NOT NULL,
  `xpub_fp` CHAR(16) NOT NULL,
  `addr_index` INT UNSIGNED NOT NULL,
  `address` VARCHAR(40) NOT NULL,
  `state` VARCHAR(16) NOT NULL DEFAULT 'new',
  `issued_at` INT UNSIGNED NULL,
  `issued_height` INT UNSIGNED NULL,
  `baseline_txids` MEDIUMTEXT NULL,
  `nomatch_txids` MEDIUMTEXT NULL,
  `quote_sats` BIGINT UNSIGNED NULL,
  `quote_fiat` DECIMAL(18,2) NULL,
  `quote_currency` VARCHAR(10) NULL,
  `quote_rate` VARCHAR(40) NULL,
  `quote_source` VARCHAR(20) NULL,
  `quote_at` INT UNSIGNED NULL,
  `last_check_ok_at` INT UNSIGNED NULL,
  `next_check_at` INT UNSIGNED NOT NULL DEFAULT 0,
  `check_errors` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_error` VARCHAR(255) NULL,
  `received_sats` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `confirmed_sats` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `fb_transaction_id` BIGINT UNSIGNED NULL,
  `credited` TINYINT(1) NOT NULL DEFAULT 0,
  `paid_at` INT UNSIGNED NULL,
  `watch_until` INT UNSIGNED NULL,
  `invalid_at` INT UNSIGNED NULL,
  `invalid_txid` CHAR(64) NULL,
  `paid_over` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `paid_over_fiat` DECIMAL(18,2) NULL,
  `outcome` VARCHAR(12) NULL,
  `dropped_at` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bsv_inv_gateway_invoice` (`gateway_id`, `invoice_id`, `network`),
  UNIQUE KEY `bsv_inv_key_index` (`xpub_fp`, `addr_index`),
  UNIQUE KEY `bsv_inv_address` (`address`),
  KEY `bsv_inv_due` (`gateway_id`, `state`, `next_check_at`),
  KEY `bsv_inv_fb_tx` (`fb_transaction_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            $this->db()->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `bsv_gateway_output` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `bsv_invoice_id` BIGINT UNSIGNED NOT NULL,
  `txid` CHAR(64) NOT NULL,
  `vout` INT UNSIGNED NOT NULL,
  `sats` BIGINT UNSIGNED NOT NULL,
  `first_seen_at` INT UNSIGNED NOT NULL,
  `prev_check_at` INT UNSIGNED NULL,
  `last_seen_at` INT UNSIGNED NOT NULL,
  `present` TINYINT(1) NOT NULL DEFAULT 1,
  `missing_since` INT UNSIGNED NULL,
  `height` INT UNSIGNED NULL,
  `block_time` INT UNSIGNED NULL,
  `lock_signal` TINYINT(1) NOT NULL DEFAULT 1,
  `conf6_at` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bsv_out_txid_vout` (`txid`, `vout`),
  KEY `bsv_out_invoice` (`bsv_invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            $this->migrate();
            try {
                $item = $cache->getItem('bsv_gateway.schema.v5');
                $item->set(1)->expiresAfter(86400);
                $cache->save($item);
            } catch (\Throwable) {
                // Optional.
            }
            $this->schemaReady = true;
        } finally {
            if ($locked) {
                $this->unlock('fb:bsv:schema');
            }
        }
    }

    /**
     * Brings tables from an earlier version up to date. Each step runs only when it is needed.
     */
    private function migrate(): void
    {
        $db = $this->db();
        $has = static fn (string $table, string $column): bool => (int) $db->fetchOne(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            ['t' => $table, 'c' => $column]
        ) > 0;
        if (!$has('bsv_gateway_output', 'missing_since')) {
            $db->executeStatement('ALTER TABLE `bsv_gateway_output` ADD COLUMN `missing_since` INT UNSIGNED NULL AFTER `present`');
        }
        if (!$has('bsv_gateway_invoice', 'quote_source')) {
            $db->executeStatement('ALTER TABLE `bsv_gateway_invoice` ADD COLUMN `quote_source` VARCHAR(20) NULL AFTER `quote_rate`');
        }
        if (!$has('bsv_gateway_invoice', 'watch_until')) {
            $db->executeStatement('ALTER TABLE `bsv_gateway_invoice` ADD COLUMN `watch_until` INT UNSIGNED NULL AFTER `paid_at`');
        }
        // Added in 1.0.4. The column is kept so that the tables of every version stay the same; it is no longer written.
        if (!$has('bsv_gateway_output', 'lock_signal')) {
            $db->executeStatement('ALTER TABLE `bsv_gateway_output` ADD COLUMN `lock_signal` TINYINT(1) NOT NULL DEFAULT 1 AFTER `block_time`');
        }
        if (!$has('bsv_gateway_output', 'conf6_at')) {
            $db->executeStatement('ALTER TABLE `bsv_gateway_output` ADD COLUMN `conf6_at` INT UNSIGNED NULL AFTER `lock_signal`');
        }
        foreach ([
            'invalid_at' => 'INT UNSIGNED NULL',
            'invalid_txid' => 'CHAR(64) NULL',
            'paid_over' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'paid_over_fiat' => 'DECIMAL(18,2) NULL',
            'outcome' => 'VARCHAR(12) NULL',
            'dropped_at' => 'INT UNSIGNED NULL',
        ] as $column => $type) {
            if (!$has('bsv_gateway_invoice', $column)) {
                $db->executeStatement('ALTER TABLE `bsv_gateway_invoice` ADD COLUMN `' . $column . '` ' . $type . ' AFTER `watch_until`');
            }
        }
        $columns = $db->fetchFirstColumn(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i ORDER BY SEQ_IN_INDEX',
            ['t' => 'bsv_gateway_invoice', 'i' => 'bsv_inv_gateway_invoice']
        );
        if ($columns !== ['gateway_id', 'invoice_id', 'network']) {
            if ($columns !== []) {
                $db->executeStatement('ALTER TABLE `bsv_gateway_invoice` DROP INDEX `bsv_inv_gateway_invoice`');
            }
            $db->executeStatement('ALTER TABLE `bsv_gateway_invoice` ADD UNIQUE KEY `bsv_inv_gateway_invoice` (`gateway_id`, `invoice_id`, `network`)');
        }
    }

    public function lock(string $name, int $timeout): bool
    {
        $result = $this->db()->fetchOne('SELECT GET_LOCK(:name, :timeout)', ['name' => $name, 'timeout' => $timeout]);

        return is_numeric($result) && (int) $result === 1;
    }

    public function unlock(string $name): void
    {
        try {
            $this->db()->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => $name]);
        } catch (\Throwable) {
            // The lock ends with the connection.
        }
    }

    private function one(string $sql, array $params): ?array
    {
        $row = $this->db()->fetchAssociative($sql, $params);

        return is_array($row) ? $row : null;
    }

    public function findInvoiceRow(int $gateway, int $invoice, string $network): ?array
    {
        return $this->one(
            'SELECT * FROM `bsv_gateway_invoice` WHERE gateway_id = :gw AND invoice_id = :inv AND network = :net',
            ['gw' => $gateway, 'inv' => $invoice, 'net' => $network]
        );
    }

    public function findInvoiceRowById(int $id): ?array
    {
        return $this->one('SELECT * FROM `bsv_gateway_invoice` WHERE id = :id', ['id' => $id]);
    }

    public function findInvoiceRowByTransactionId(int $txId): ?array
    {
        return $this->one('SELECT * FROM `bsv_gateway_invoice` WHERE fb_transaction_id = :tx', ['tx' => $txId]);
    }

    public function maxIndex(string $fp): ?int
    {
        $max = $this->db()->fetchOne('SELECT MAX(addr_index) FROM `bsv_gateway_invoice` WHERE xpub_fp = :fp', ['fp' => $fp]);

        return $max === null || $max === false ? null : (int) $max;
    }

    public function insertInvoiceRow(array $fields): int
    {
        $cols = array_values(array_intersect(self::INVOICE_INSERT, array_keys($fields)));
        $sql = 'INSERT INTO `bsv_gateway_invoice` (`' . implode('`, `', $cols) . '`) VALUES (:' . implode(', :', $cols) . ')';
        $params = [];
        foreach ($cols as $c) {
            $params[$c] = $fields[$c];
        }
        $this->db()->executeStatement($sql, $params);

        return (int) $this->db()->lastInsertId();
    }

    public function updateInvoiceRow(int $id, array $fields): void
    {
        $this->update('bsv_gateway_invoice', self::INVOICE_UPDATE, $id, $fields, true);
    }

    private function update(string $table, array $allowed, int $id, array $fields, bool $touch): void
    {
        $cols = array_values(array_intersect($allowed, array_keys($fields)));
        if ($cols === [] && !$touch) {
            return;
        }
        $set = [];
        $params = ['id' => $id];
        foreach ($cols as $c) {
            $set[] = '`' . $c . '` = :' . $c;
            $params[$c] = $fields[$c];
        }
        if ($touch) {
            $set[] = '`updated_at` = :updated_at';
            $params['updated_at'] = date('Y-m-d H:i:s');
        }
        $this->db()->executeStatement('UPDATE `' . $table . '` SET ' . implode(', ', $set) . ' WHERE id = :id', $params);
    }

    public function listOutputs(int $rowId): array
    {
        return $this->db()->fetchAllAssociative(
            'SELECT * FROM `bsv_gateway_output` WHERE bsv_invoice_id = :id ORDER BY first_seen_at, txid, vout',
            ['id' => $rowId]
        );
    }

    /**
     * @return bool false when the output was already recorded
     */
    public function insertOutput(array $fields): bool
    {
        $cols = array_values(array_intersect(self::OUTPUT_INSERT, array_keys($fields)));
        $params = [];
        foreach ($cols as $c) {
            $params[$c] = $fields[$c];
        }
        try {
            $this->db()->executeStatement(
                'INSERT INTO `bsv_gateway_output` (`' . implode('`, `', $cols) . '`) VALUES (:' . implode(', :', $cols) . ')',
                $params
            );

            return true;
        } catch (\Throwable $e) {
            $existing = $this->db()->fetchOne(
                'SELECT bsv_invoice_id FROM `bsv_gateway_output` WHERE txid = :t AND vout = :v',
                ['t' => $fields['txid'], 'v' => $fields['vout']]
            );
            if ($existing === false || $existing === null) {
                throw $e;
            }

            return false;
        }
    }

    public function updateOutput(int $id, array $fields): void
    {
        $fields['updated_at'] = date('Y-m-d H:i:s');
        $this->update('bsv_gateway_output', array_merge(self::OUTPUT_UPDATE, ['updated_at']), $id, $fields, false);
    }

    public function listDueRows(int $gateway, int $now): array
    {
        return $this->db()->fetchAllAssociative(
            "SELECT * FROM `bsv_gateway_invoice` WHERE gateway_id = :gw AND state = 'open' AND next_check_at <= :now ORDER BY next_check_at, id LIMIT 100",
            ['gw' => $gateway, 'now' => $now]
        );
    }

    /**
     * Paid and closed rows that are still watched for money that arrives late.
     */
    public function listWatchRows(int $gateway, int $now): array
    {
        return $this->db()->fetchAllAssociative(
            "SELECT * FROM `bsv_gateway_invoice` WHERE gateway_id = :gw AND (state IN ('paid', 'closed') OR (state = 'review' AND outcome IS NOT NULL AND outcome <> '')) AND watch_until IS NOT NULL AND watch_until > :now AND next_check_at <= :now2 ORDER BY next_check_at, id LIMIT 100",
            ['gw' => $gateway, 'now' => $now, 'now2' => $now]
        );
    }

    public function listStaleOpenRows(int $gateway, int $cutoff): array
    {
        return $this->db()->fetchAllAssociative(
            "SELECT * FROM `bsv_gateway_invoice` WHERE gateway_id = :gw AND state = 'open' AND ((quote_at IS NOT NULL AND quote_at < :cutoff) OR (quote_at IS NULL AND issued_at < :cutoff2)) LIMIT 100",
            ['gw' => $gateway, 'cutoff' => $cutoff, 'cutoff2' => $cutoff]
        );
    }

    public function countTransactionCredits(int $txId): int
    {
        return (int) $this->db()->fetchOne(
            "SELECT COUNT(*) FROM `client_balance` WHERE type = 'transaction' AND rel_id = :rel",
            ['rel' => (string) $txId]
        );
    }
}

/**
 * One chain data provider: where it lives, how it is asked, how its answers are read.
 * The readers return the arrays the gateway already uses, so the payment rules
 * do not know which provider answered.
 */
abstract class Payment_Adapter_Bitcoinsv_Provider
{
    public function __construct(protected string $network)
    {
    }

    abstract public function name(): string;

    abstract public function label(): string;

    /** Base URL without a trailing slash. */
    abstract public function baseUrl(): string;

    /** Whether this provider can be asked on the network of this gateway. */
    public function supportsNetwork(): bool
    {
        return true;
    }

    abstract public function gap(): float;

    abstract public function perSecond(): int;

    public function perMinute(): int
    {
        return 50;
    }

    public function perDay(): int
    {
        return 0;
    }

    /** Seconds to leave this provider alone after a 429. */
    public function coolDown(int $retryAfter, string $body = ''): int
    {
        return max($retryAfter, 30);
    }

    public function isSuccess(int $status): bool
    {
        return $status === 200;
    }

    /** @return array{0: string, 1: string, 2: ?array} method, path, json body */
    abstract public function historyCall(array $addresses): array;

    abstract public function txsCall(array $txids): array;

    abstract public function tipCall(): array;

    /**
     * @param array<string, string> $headers lower case names
     * @return array<string, array{ok: bool, unconfirmed: list<string>, confirmed: array<string, int>, more: bool, complete: bool, source: string}>
     */
    abstract public function readHistory(mixed $data, array $headers, array $addresses): array;

    /** @return array<string, array> txid => transaction in the WhatsOnChain shape */
    abstract public function readTxs(mixed $data, array $txids): array;

    public function readTip(mixed $data): int
    {
        $blocks = is_array($data) ? ($data['blocks'] ?? null) : null;
        if (!is_int($blocks) || $blocks <= 0) {
            $this->fail('did not give the chain height.');
        }

        return $blocks;
    }

    protected function fail(string $what): never
    {
        throw new Payment_Adapter_Bitcoinsv_TemporaryError($this->label() . ' ' . $what);
    }
}

class Payment_Adapter_Bitcoinsv_Provider_WhatsOnChain extends Payment_Adapter_Bitcoinsv_Provider
{
    public function name(): string
    {
        return 'whatsonchain';
    }

    public function label(): string
    {
        return 'WhatsOnChain';
    }

    public function baseUrl(): string
    {
        return 'https://api.whatsonchain.com/v1/bsv/' . $this->network;
    }

    public function gap(): float
    {
        return 1.1;
    }

    public function perSecond(): int
    {
        return 1;
    }

    public function historyCall(array $addresses): array
    {
        return ['POST', '/addresses/history/all', ['addresses' => array_values($addresses)]];
    }

    public function txsCall(array $txids): array
    {
        return ['POST', '/txs', ['txids' => array_values($txids)]];
    }

    public function tipCall(): array
    {
        return ['GET', '/chain/info', null];
    }

    public function readHistory(mixed $data, array $headers, array $addresses): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            $this->fail('sent an unexpected history answer.');
        }
        $out = [];
        foreach ($data as $entry) {
            if (!is_array($entry) || !isset($entry['address']) || !is_string($entry['address']) || !in_array($entry['address'], $addresses, true)) {
                continue;
            }
            $unc = $entry['unconfirmed'] ?? null;
            $con = $entry['confirmed'] ?? null;
            $ok = is_array($unc) && is_array($con)
                && is_array($unc['result'] ?? null) && is_array($con['result'] ?? null)
                && ($unc['error'] ?? '') === '' && ($con['error'] ?? '') === '';
            $item = ['ok' => $ok, 'unconfirmed' => [], 'confirmed' => [], 'more' => false, 'complete' => $ok, 'source' => $this->name()];
            if ($ok) {
                foreach ($unc['result'] as $tx) {
                    $txid = is_array($tx) ? strtolower((string) ($tx['tx_hash'] ?? '')) : '';
                    if (preg_match('/^[0-9a-f]{64}$/', $txid) === 1) {
                        $item['unconfirmed'][] = $txid;
                    }
                }
                foreach ($con['result'] as $tx) {
                    $txid = is_array($tx) ? strtolower((string) ($tx['tx_hash'] ?? '')) : '';
                    $height = is_array($tx) ? ($tx['height'] ?? null) : null;
                    if (preg_match('/^[0-9a-f]{64}$/', $txid) === 1 && is_int($height) && $height > 0) {
                        $item['confirmed'][$txid] = $height;
                    }
                }
                $item['more'] = !empty($unc['nextPageToken']) || !empty($con['nextPageToken']);
            }
            $out[$entry['address']] = $item;
        }

        return $out;
    }

    public function readTxs(mixed $data, array $txids): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            $this->fail('sent an unexpected transaction answer.');
        }
        $out = [];
        foreach ($data as $tx) {
            $id = is_array($tx) && !isset($tx['error']) ? strtolower((string) ($tx['txid'] ?? '')) : '';
            if ($id !== '' && in_array($id, $txids, true)) {
                $out[$id] = $tx;
            }
        }

        return $out;
    }
}

/**
 * The GorillaPool mirror of the WhatsOnChain API: same paths, own host, own key header.
 */
class Payment_Adapter_Bitcoinsv_Provider_BananaBlocks extends Payment_Adapter_Bitcoinsv_Provider_WhatsOnChain
{
    public function name(): string
    {
        return 'bananablocks';
    }

    public function label(): string
    {
        return 'BananaBlocks';
    }

    public function baseUrl(): string
    {
        return 'https://bananablocks.com/api/v1/bsv/main';
    }

    public function supportsNetwork(): bool
    {
        return $this->network === 'main';
    }

    public function gap(): float
    {
        return 1.0;
    }

    public function perSecond(): int
    {
        return 1;
    }

    public function coolDown(int $retryAfter, string $body = ''): int
    {
        // "server busy, retry shortly" asks for the Retry-After wait only. Any other 429 waits at least a minute.
        $data = json_decode($body, true);
        $error = is_array($data) && is_string($data['error'] ?? null) ? strtolower($data['error']) : '';
        if (str_contains($error, 'server busy')) {
            return $retryAfter > 0 ? $retryAfter : 5;
        }

        return max($retryAfter, 60);
    }

    public function readHistory(mixed $data, array $headers, array $addresses): array
    {
        if (strtolower(trim($headers['x-bb-unconfirmed-reliable'] ?? '')) === 'false') {
            $this->fail('says its unconfirmed list is not reliable right now.');
        }

        return parent::readHistory($data, $headers, $addresses);
    }
}

/**
 * Bitails. It does not tell confirmed from unconfirmed, so it is used only to read
 * confirmed payments. Its history answers are marked incomplete.
 */
class Payment_Adapter_Bitcoinsv_Provider_Bitails extends Payment_Adapter_Bitcoinsv_Provider
{
    public function name(): string
    {
        return 'bitails';
    }

    public function label(): string
    {
        return 'Bitails';
    }

    public function baseUrl(): string
    {
        return 'https://api.bitails.io';
    }

    public function supportsNetwork(): bool
    {
        return $this->network === 'main';
    }

    public function gap(): float
    {
        return 0.2;
    }

    public function perSecond(): int
    {
        return 5;
    }

    public function perDay(): int
    {
        return 833;
    }

    public function isSuccess(int $status): bool
    {
        return $status === 200 || $status === 201;
    }

    public function historyCall(array $addresses): array
    {
        return ['POST', '/address/history/multi', ['addresses' => array_values($addresses)]];
    }

    public function txsCall(array $txids): array
    {
        return ['POST', '/tx/multi', ['txsIds' => array_values($txids)]];
    }

    public function tipCall(): array
    {
        return ['GET', '/network/info', null];
    }

    public function readHistory(mixed $data, array $headers, array $addresses): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            $this->fail('sent an unexpected history answer.');
        }
        $out = [];
        foreach ($addresses as $address) {
            $out[$address] = ['ok' => true, 'unconfirmed' => [], 'confirmed' => [], 'more' => false, 'complete' => false, 'source' => $this->name()];
        }
        foreach ($data as $row) {
            $address = is_array($row) ? ($row['address'] ?? null) : null;
            $txid = is_array($row) ? strtolower((string) ($row['txid'] ?? '')) : '';
            $height = is_array($row) ? ($row['blockheight'] ?? null) : null;
            if (!is_string($address) || !isset($out[$address]) || preg_match('/^[0-9a-f]{64}$/', $txid) !== 1) {
                continue;
            }
            if (is_int($height) && $height > 0) {
                $out[$address]['confirmed'][$txid] = $height;
            }
        }

        return $out;
    }

    public function readTxs(mixed $data, array $txids): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            $this->fail('sent an unexpected transaction answer.');
        }
        $out = [];
        foreach ($data as $tx) {
            if (!is_array($tx)) {
                continue;
            }
            $id = strtolower((string) ($tx['txid'] ?? ''));
            if ($id === '' || !in_array($id, $txids, true)) {
                continue;
            }
            $mapped = self::mapTx($id, $tx);
            if ($mapped !== null) {
                $out[$id] = $mapped;
            }
        }

        return $out;
    }

    /**
     * One transaction in the WhatsOnChain shape, or null when the answer is cut or not readable.
     * A transaction that is left out stays unknown, so it is asked again on the next check.
     */
    private static function mapTx(string $id, array $tx): ?array
    {
        $outputs = $tx['outputs'] ?? null;
        $inputs = $tx['inputs'] ?? null;
        if (($tx['partialOutputs'] ?? false) === true || ($tx['partialInputs'] ?? false) === true
            || !is_array($outputs) || !array_is_list($outputs) || !is_array($inputs) || !array_is_list($inputs)
            || (is_int($tx['outputsCount'] ?? null) && $tx['outputsCount'] !== count($outputs))
            || (is_int($tx['inputsCount'] ?? null) && $tx['inputsCount'] !== count($inputs))) {
            return null;
        }
        $vout = [];
        foreach ($outputs as $o) {
            if (!is_array($o) || !is_int($o['index'] ?? null) || !is_int($o['satoshis'] ?? null) || $o['satoshis'] < 0
                || !is_string($o['script'] ?? null) || ($o['partialScript'] ?? false) === true) {
                return null;
            }
            $vout[] = [
                'n' => $o['index'],
                'value' => self::satoshisToBsvText($o['satoshis']),
                'scriptPubKey' => ['hex' => $o['script']],
            ];
        }
        $vin = [];
        foreach ($inputs as $i) {
            $src = is_array($i) ? ($i['source'] ?? null) : null;
            if (is_array($src) && isset($src['txid'], $src['index'])) {
                $entry = ['txid' => (string) $src['txid'], 'vout' => $src['index']];
                if (is_int($i['sequence'] ?? null)) {
                    $entry['sequence'] = $i['sequence'];
                }
                $vin[] = $entry;
            }
        }
        // The lock time and the input sequences are passed on only when the answer carries them as numbers.
        $locktime = $tx['locktime'] ?? $tx['lockTime'] ?? null;

        $mapped = [
            'txid' => $id,
            'vout' => $vout,
            'vin' => $vin,
            'confirmations' => $tx['confirmations'] ?? 0,
            'blockheight' => $tx['blockheight'] ?? 0,
            'blocktime' => $tx['blocktime'] ?? 0,
        ];
        if (is_int($locktime)) {
            $mapped['locktime'] = $locktime;
        }

        return $mapped;
    }

    /**
     * Whole satoshis as the 8 decimal text WhatsOnChain sends. Integer maths only.
     */
    public static function satoshisToBsvText(int $sats): string
    {
        return intdiv($sats, 100_000_000) . '.' . str_pad((string) ($sats % 100_000_000), 8, '0', STR_PAD_LEFT);
    }
}

/**
 * HTTP access to the chain data providers and the exchange rate sources.
 */
class Payment_Adapter_Bitcoinsv_Api
{
    public const PROVIDERS = ['whatsonchain', 'bananablocks', 'bitails'];

    /** Currencies BananaBlocks documents for its exchange rate. */
    public const BANANABLOCKS_CURRENCIES = ['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'JPY', 'CNY'];
    private const RATE_SOURCES = ['coingecko', 'bananablocks'];
    /** A BananaBlocks rate older than this many seconds is not used. */
    private const RATE_MAX_AGE = 600;
    private const RATE_MAX_AHEAD = 300;

    private const TIMEOUT = 4;
    private const MAX_DURATION = 6;

    private ?\Closure $clock = null;
    private ?\Closure $sleeper = null;
    private string $baseUrl = '';
    /** @var array<string, Payment_Adapter_Bitcoinsv_Provider> */
    private array $providerObjects = [];

    public function __construct(private $di, private string $network, string $baseUrl = '')
    {
        $baseUrl = trim($baseUrl);
        if ($baseUrl !== '' && preg_match('#^https?://\S+$#', $baseUrl) === 1) {
            $this->baseUrl = rtrim($baseUrl, '/');
        }
        $this->network = $network === 'test' ? 'test' : 'main';
        $this->providerObjects = [
            'whatsonchain' => new Payment_Adapter_Bitcoinsv_Provider_WhatsOnChain($this->network),
            'bananablocks' => new Payment_Adapter_Bitcoinsv_Provider_BananaBlocks($this->network),
            'bitails' => new Payment_Adapter_Bitcoinsv_Provider_Bitails($this->network),
        ];
    }

    public function useClock(\Closure $clock): void
    {
        $this->clock = $clock;
    }

    public function useSleeper(\Closure $sleeper): void
    {
        $this->sleeper = $sleeper;
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    /**
     * The providers that are asked, in the fixed order: WhatsOnChain, BananaBlocks, Bitails.
     * Test Mode asks WhatsOnChain only.
     *
     * @return list<Payment_Adapter_Bitcoinsv_Provider>
     */
    public function providers(): array
    {
        if ($this->network === 'test') {
            return [$this->providerObjects['whatsonchain']];
        }

        return array_values($this->providerObjects);
    }

    /**
     * All three providers in the fixed order, for the setup check.
     *
     * @return list<Payment_Adapter_Bitcoinsv_Provider>
     */
    public function allProviders(): array
    {
        return array_values($this->providerObjects);
    }

    // ------------------------------------------------------------------
    // Cache (PSR-6)
    // ------------------------------------------------------------------

    public function cacheGet(string $key): mixed
    {
        try {
            $item = $this->di['cache']->getItem($key);

            return $item->isHit() ? $item->get() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function cachePut(string $key, mixed $value, int $ttl): void
    {
        try {
            $cache = $this->di['cache'];
            $item = $cache->getItem($key);
            $item->set($value);
            $item->expiresAfter($ttl);
            $cache->save($item);
        } catch (\Throwable) {
            // The cache is optional.
        }
    }

    // ------------------------------------------------------------------
    // HTTP
    // ------------------------------------------------------------------

    private function mapUrl(string $url): string
    {
        if ($this->baseUrl === '' || preg_match('#^https://([^/]+)(/.*)?$#', $url, $m) !== 1) {
            return $url;
        }

        return $this->baseUrl . '/' . $m[1] . ($m[2] ?? '');
    }

    /**
     * @return array{status: int, body: string, retry_after: int, headers: array<string, string>}
     */
    private function request(string $method, string $url, ?array $json): array
    {
        $headers = ['Accept' => 'application/json'];
        $options = ['timeout' => self::TIMEOUT, 'max_duration' => self::MAX_DURATION, 'headers' => $headers];
        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            $response = $this->di['http_client']->request($method, $this->mapUrl($url), $options);
            $status = (int) $response->getStatusCode();
            $responseHeaders = $response->getHeaders(false);
            $body = (string) $response->getContent(false);
        } catch (\Throwable) {
            return ['status' => 0, 'body' => '', 'retry_after' => 0, 'headers' => []];
        }

        $retry = 0;
        $raw = $responseHeaders['retry-after'][0] ?? null;
        if (is_string($raw) && ctype_digit(trim($raw))) {
            $retry = (int) trim($raw);
        }
        $flat = [];
        foreach ($responseHeaders as $name => $values) {
            $flat[strtolower((string) $name)] = is_array($values) ? (string) ($values[0] ?? '') : (string) $values;
        }

        return ['status' => $status, 'body' => $body, 'retry_after' => $retry, 'headers' => $flat];
    }

    // ------------------------------------------------------------------
    // Call budget, one for each provider
    // ------------------------------------------------------------------

    private function counter(string $key): int
    {
        $v = $this->cacheGet($key);

        return is_numeric($v) ? (int) $v : 0;
    }

    private function logError(string $message, string ...$args): void
    {
        try {
            if (isset($this->di['logger'])) {
                $this->di['logger']->error($message, ...$args);
            }
        } catch (\Throwable) {
            // A failed log write is ignored.
        }
    }

    /**
     * @return ?bool true when the shared budget lock is held, false when it could not be taken,
     *               null when there is no database connection to lock with
     */
    private function budgetLock(string $provider): ?bool
    {
        try {
            if (!isset($this->di['dbal'])) {
                return null;
            }
            $result = $this->di['dbal']->fetchOne('SELECT GET_LOCK(:name, :timeout)', ['name' => 'fb:bsv:budget:' . $provider, 'timeout' => 3]);

            return is_numeric($result) && (int) $result === 1;
        } catch (\Throwable) {
            return null;
        }
    }

    private function budgetUnlock(string $provider): void
    {
        try {
            $this->di['dbal']->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => 'fb:bsv:budget:' . $provider]);
        } catch (\Throwable) {
            // The lock ends with the connection.
        }
    }

    /**
     * Counts one call to one provider. A database lock makes the check, the wait and
     * the count one step for all PHP workers, and calls start at least one gap apart.
     */
    private function spend(string $provider): void
    {
        $locked = $this->budgetLock($provider);
        if ($locked === false) {
            throw new Payment_Adapter_Bitcoinsv_TemporaryError($this->providerObjects[$provider]->label() . ' is busy.', 2);
        }

        try {
            $this->spendLocked($provider);
        } finally {
            if ($locked === true) {
                $this->budgetUnlock($provider);
            }
        }
    }

    /** Seconds left of a pause after a 429, or null. Spends nothing. */
    private function cooling(string $provider): ?int
    {
        $now = $this->now();
        $cool = $this->cacheGet('bsv_gateway.' . $provider . '.cool');
        if (is_numeric($cool) && (int) $cool > $now) {
            return (int) $cool - $now;
        }

        return null;
    }

    private function spendLocked(string $provider): void
    {
        $p = $this->providerObjects[$provider];
        $label = $p->label();
        $now = $this->now();
        $left = $this->cooling($provider);
        if ($left !== null) {
            throw new Payment_Adapter_Bitcoinsv_TemporaryError($label . ' asked for a pause.', $left);
        }

        $perSecond = $p->perSecond();
        $perMinute = $p->perMinute();
        $prefix = 'bsv_gateway.budget.' . $provider . '.';

        if ($p->perDay() > 0 && $this->counter($prefix . 'd.' . gmdate('Ymd', $now)) >= $p->perDay()) {
            throw new Payment_Adapter_Bitcoinsv_TemporaryError('The ' . $label . ' call budget for today is used up.', 86400 - $now % 86400);
        }
        if ($this->counter($prefix . 'm.' . intdiv($now, 60)) >= $perMinute) {
            throw new Payment_Adapter_Bitcoinsv_TemporaryError('The ' . $label . ' call budget for this minute is used up.', 60 - $now % 60);
        }
        if ($this->clock === null) {
            $last = $this->cacheGet('bsv_gateway.' . $provider . '.last');
            if (is_numeric($last)) {
                $wait = (float) $last + $p->gap() - microtime(true);
                if ($wait > 0) {
                    usleep((int) (min($wait, 1.2) * 1000000));
                }
            }
            $now = $this->now();
        }
        if ($this->counter($prefix . 's.' . $now) >= $perSecond) {
            $micro = $this->clock !== null ? 1000000 : 1000000 - (int) ((microtime(true) - floor(microtime(true))) * 1000000) + 20000;
            if ($this->sleeper !== null) {
                ($this->sleeper)($micro);
            } else {
                usleep(min($micro, 1100000));
            }
            $now = $this->now();
            if ($this->counter($prefix . 's.' . $now) >= $perSecond) {
                throw new Payment_Adapter_Bitcoinsv_TemporaryError($label . ' is busy.', 5);
            }
        }

        $this->cachePut($prefix . 's.' . $now, $this->counter($prefix . 's.' . $now) + 1, 2);
        $minuteKey = $prefix . 'm.' . intdiv($now, 60);
        $this->cachePut($minuteKey, $this->counter($minuteKey) + 1, 120);
        if ($p->perDay() > 0) {
            $dayKey = $prefix . 'd.' . gmdate('Ymd', $now);
            $this->cachePut($dayKey, $this->counter($dayKey) + 1, 90000);
        }
        if ($this->clock === null) {
            $this->cachePut('bsv_gateway.' . $provider . '.last', microtime(true), 10);
        }
    }

    /**
     * One call to one provider. Returns status 200 with data, or status 404.
     * Everything else is a temporary error. A key that the provider refuses is
     * logged once an hour, and the call is repeated once without the key.
     *
     * @return array{status: int, data: mixed, headers: array<string, string>}
     */
    private function callProvider(Payment_Adapter_Bitcoinsv_Provider $p, array $call): array
    {
        [$method, $path, $json] = $call;

        return $this->callProviderUrl($p, $method, $p->baseUrl() . $path, $json);
    }

    /**
     * Same as callProvider() for a full URL on the provider's own host. It shares the call
     * budget and the pause after a 429.
     *
     * @return array{status: int, data: mixed, headers: array<string, string>}
     */
    private function callProviderUrl(Payment_Adapter_Bitcoinsv_Provider $p, string $method, string $url, ?array $json): array
    {
        $name = $p->name();
        $label = $p->label();
        $this->spend($name);
        $r = $this->request($method, $url, $json);
        $status = $r['status'];

        if ($status === 429) {
            $wait = $p->coolDown($r['retry_after'], $r['body']);
            $this->cachePut('bsv_gateway.' . $name . '.cool', $this->now() + $wait, $wait);
            throw new Payment_Adapter_Bitcoinsv_TemporaryError($label . ' is limiting requests.', $wait);
        }
        if (in_array($status, [400, 401, 403], true)) {
            throw new Payment_Adapter_Bitcoinsv_TemporaryError($label . ' refused the request (HTTP ' . $status . ').');
        }
        if ($status === 404) {
            return ['status' => 404, 'data' => null, 'headers' => $r['headers']];
        }
        if (!$p->isSuccess($status)) {
            throw new Payment_Adapter_Bitcoinsv_TemporaryError($label . ' is not available (HTTP ' . $status . ').', $r['retry_after']);
        }
        $data = json_decode($r['body'], true);
        if (!is_array($data)) {
            throw new Payment_Adapter_Bitcoinsv_TemporaryError($label . ' sent an answer that could not be read.');
        }

        return ['status' => 200, 'data' => $data, 'headers' => $r['headers']];
    }

    /**
     * Asks the providers in order until one gives a good answer. A whole call is
     * answered by one provider, answers are never mixed. When none answers, the
     * error says so and carries the shortest wait.
     *
     * @param callable(Payment_Adapter_Bitcoinsv_Provider): mixed $one
     * @throws Payment_Adapter_Bitcoinsv_TemporaryError
     */
    private function ask(callable $one): mixed
    {
        $errors = [];
        foreach ($this->providers() as $p) {
            if (!$p->supportsNetwork()) {
                continue;
            }
            if (($left = $this->cooling($p->name())) !== null) {
                $errors[] = new Payment_Adapter_Bitcoinsv_TemporaryError($p->label() . ' asked for a pause.', $left);
                continue;
            }
            try {
                return $one($p);
            } catch (Payment_Adapter_Bitcoinsv_TemporaryError $e) {
                $errors[] = $e;
            }
        }
        $retry = 0;
        foreach ($errors as $e) {
            if ($e->getRetryAfter() > 0 && ($retry === 0 || $e->getRetryAfter() < $retry)) {
                $retry = $e->getRetryAfter();
            }
        }
        if (count($errors) === 1) {
            throw new Payment_Adapter_Bitcoinsv_TemporaryError($errors[0]->getMessage(), $retry);
        }
        if ($errors === []) {
            throw new Payment_Adapter_Bitcoinsv_TemporaryError('No chain data provider could be asked.');
        }

        throw new Payment_Adapter_Bitcoinsv_TemporaryError(
            'No chain data provider answered. ' . implode(' ', array_map(fn ($e) => $e->getMessage(), $errors)),
            $retry
        );
    }

    /**
     * One tip call to one provider, for the setup check. Returns the block height.
     *
     * @throws Payment_Adapter_Bitcoinsv_TemporaryError
     */
    public function probe(string $provider): int
    {
        $p = $this->providerObjects[$provider] ?? null;
        if ($p === null || !$p->supportsNetwork()) {
            throw new Payment_Adapter_Bitcoinsv_TemporaryError('Not available on this network.');
        }
        $reply = $this->callProvider($p, $p->tipCall());
        if ($reply['status'] !== 200) {
            throw new Payment_Adapter_Bitcoinsv_TemporaryError($p->label() . ' did not give the chain height.');
        }

        return $p->readTip($reply['data']);
    }

    /**
     * @param list<string> $addresses 1 to 20 addresses
     * @return array<string, array{ok: bool, unconfirmed: list<string>, confirmed: array<string, int>, more: bool, complete: bool, source: string}>
     *
     * @throws Payment_Adapter_Bitcoinsv_TemporaryError
     */
    public function historyAll(array $addresses): array
    {
        $addresses = array_values($addresses);
        if ($addresses === [] || count($addresses) > 20) {
            throw new \InvalidArgumentException('History lookups take 1 to 20 addresses.');
        }

        return $this->ask(function (Payment_Adapter_Bitcoinsv_Provider $p) use ($addresses): array {
            $reply = $this->callProvider($p, $p->historyCall($addresses));
            if ($reply['status'] === 404) {
                // An address with no history gets a normal answer, so a 404 is a gap in the service.
                throw new Payment_Adapter_Bitcoinsv_TemporaryError($p->label() . ' answered 404 for the history lookup.');
            }

            return $p->readHistory($reply['data'], $reply['headers'], $addresses);
        });
    }

    /**
     * @param list<string> $txids 1 to 20 transaction ids
     * @return array<string, array> txid => transaction; unknown ids are absent
     *
     * @throws Payment_Adapter_Bitcoinsv_TemporaryError
     */
    public function txDetails(array $txids): array
    {
        $txids = array_values(array_map('strtolower', $txids));
        if ($txids === [] || count($txids) > 20) {
            throw new \InvalidArgumentException('Transaction lookups take 1 to 20 ids.');
        }

        return $this->ask(function (Payment_Adapter_Bitcoinsv_Provider $p) use ($txids): array {
            $reply = $this->callProvider($p, $p->txsCall($txids));
            if ($reply['status'] === 404) {
                return [];
            }

            return $p->readTxs($reply['data'], $txids);
        });
    }

    /**
     * Looks one transaction up by its id (mempool or block) on every provider, the one that stopped
     * listing it included. True: any provider returns it, even in an answer that is too cut to read in full.
     * False: at least one provider other than $exceptProvider answered that it does not have it, and none
     * returned it. Null: anything else (for example the others could not be asked), so the caller keeps
     * the payment as it is and asks again later.
     */
    public function findTransaction(string $txid, ?string $exceptProvider): ?bool
    {
        $txid = strtolower($txid);
        $candidates = [];
        foreach ($this->providerObjects as $p) {
            if ($p->supportsNetwork() && $p->name() !== $exceptProvider) {
                $candidates[] = $p;
            }
        }
        if ($exceptProvider !== null && isset($this->providerObjects[$exceptProvider]) && $this->providerObjects[$exceptProvider]->supportsNetwork()) {
            $candidates[] = $this->providerObjects[$exceptProvider];
        }

        $deniedByOther = false;
        foreach ($candidates as $p) {
            if ($this->cooling($p->name()) !== null) {
                continue;
            }
            try {
                $reply = $this->callProvider($p, $p->txsCall([$txid]));
                $found = $reply['status'] === 404 ? [] : $p->readTxs($reply['data'], [$txid]);
            } catch (Payment_Adapter_Bitcoinsv_TemporaryError) {
                continue;
            }
            if (isset($found[$txid]) || self::answerMentions($reply['data'], $txid)) {
                return true;
            }
            if ($p->name() !== $exceptProvider) {
                $deniedByOther = true;
            }
        }

        return $deniedByOther ? false : null;
    }

    /** True when a list answer holds an entry for the id, whether or not the entry can be read in full. */
    private static function answerMentions(mixed $data, string $txid): bool
    {
        if (!is_array($data) || !array_is_list($data)) {
            return false;
        }
        foreach ($data as $tx) {
            if (is_array($tx) && !isset($tx['error']) && strtolower((string) ($tx['txid'] ?? '')) === $txid) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws Payment_Adapter_Bitcoinsv_TemporaryError
     */
    public function tipHeight(): int
    {
        $key = 'bsv_gateway.tip.' . $this->network;
        $cached = $this->cacheGet($key);
        if (is_numeric($cached) && (int) $cached > 0) {
            return (int) $cached;
        }
        $blocks = $this->ask(function (Payment_Adapter_Bitcoinsv_Provider $p): int {
            $reply = $this->callProvider($p, $p->tipCall());
            if ($reply['status'] !== 200) {
                throw new Payment_Adapter_Bitcoinsv_TemporaryError($p->label() . ' did not give the chain height.');
            }

            return $p->readTip($reply['data']);
        });
        $this->cachePut($key, $blocks, 60);

        return $blocks;
    }


    // ------------------------------------------------------------------
    // Exchange rates
    // ------------------------------------------------------------------

    private static function validRate(mixed $value): ?float
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        $value = (float) $value;

        return is_finite($value) && $value > 0 && $value < 1e9 ? $value : null;
    }

    /**
     * @return array{status: int, data: ?array, retry_after: int}
     */
    private function jsonFull(string $url): array
    {
        $r = $this->request('GET', $url, null);
        $data = null;
        if ($r['status'] === 200) {
            $decoded = json_decode($r['body'], true);
            $data = is_array($decoded) ? $decoded : null;
        }

        return ['status' => $r['status'], 'data' => $data, 'retry_after' => $r['retry_after']];
    }

    /**
     * The prices of several currencies in one CoinGecko request, as Bitcart asks for all its currencies at once.
     * Each price found is saved under its own currency for 2 minutes. CoinGecko is skipped for at least 2 minutes
     * after it answered 429, 5xx or nothing.
     *
     * @param list<string> $codes upper case currency codes
     * @return array<string, float> the currencies CoinGecko priced
     */
    private function coingeckoRates(array $codes): array
    {
        if ($codes === [] || $this->cacheGet('bsv_gateway.rate.cg.cool') !== null) {
            return [];
        }
        $r = $this->jsonFull('https://api.coingecko.com/api/v3/simple/price?ids=bitcoin-cash-sv&vs_currencies='
            . implode(',', array_map('strtolower', $codes)) . '&precision=full');
        if ($r['status'] === 429 || $r['status'] === 0 || $r['status'] >= 500) {
            $this->cachePut('bsv_gateway.rate.cg.cool', 1, max(120, $r['retry_after']));
        }
        $rates = [];
        foreach ($codes as $code) {
            $rate = self::validRate($r['data']['bitcoin-cash-sv'][strtolower($code)] ?? null);
            if ($rate !== null) {
                $rates[$code] = $rate;
                $this->cachePut('bsv_gateway.rate.' . $code, ['rate' => $rate, 'source' => 'coingecko'], 120);
            }
        }

        return $rates;
    }

    /**
     * The currencies of FOSSBilling, in the order of its currency table, with $cur added when it is missing.
     *
     * @return list<string>
     */
    private function currencyCodes(string $cur): array
    {
        $codes = [];
        try {
            $rows = isset($this->di['dbal']) ? $this->di['dbal']->fetchFirstColumn('SELECT code FROM currency ORDER BY code') : [];
            foreach ((array) $rows as $code) {
                $code = strtoupper(trim((string) $code));
                if (preg_match('/^[A-Z]{3,10}$/', $code) === 1 && !in_array($code, $codes, true)) {
                    $codes[] = $code;
                }
            }
        } catch (\Throwable) {
            $codes = [];
        }
        if (!in_array($cur, $codes, true)) {
            $codes[] = $cur;
        }

        return $codes;
    }

    /**
     * BananaBlocks rate for the seven currencies it documents. The answer is used only when it
     * names the currency asked for and is at most 10 minutes old, because the service keeps
     * serving its last good rate when its own price feed is down.
     */
    private function bananablocksRate(string $cur): ?float
    {
        $r = $this->callProviderUrl(
            $this->providerObjects['bananablocks'],
            'GET',
            'https://bananablocks.com/api/v1/exchangerate?currency=' . strtolower($cur),
            null
        );
        $data = $r['data'];
        if ($r['status'] !== 200 || !is_array($data) || ($data['currency'] ?? null) !== $cur) {
            return null;
        }
        $at = $data['updated_at'] ?? null;
        if (!is_string($at)) {
            return null;
        }
        try {
            $when = (new \DateTimeImmutable($at))->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $at) !== 1) {
            return null;
        }
        $now = $this->now();
        if ($when < $now - self::RATE_MAX_AGE || $when > $now + self::RATE_MAX_AHEAD) {
            return null;
        }

        return self::validRate($data['rate'] ?? null);
    }

    /**
     * Fiat per 1 BSV, or null when no source answers. Never throws.
     */
    public function rate(string $currency): ?float
    {
        return $this->rateQuote($currency)['rate'] ?? null;
    }

    /**
     * Fiat per 1 BSV and the service that set it, or null when no source has a price.
     * CoinGecko is asked first. BananaBlocks is asked only when CoinGecko gives no price and
     * BananaBlocks has the currency. Never throws.
     *
     * With $fresh the saved answers are skipped, and $errors gets one line for each source that
     * gave no price.
     *
     * @param list<string> $errors
     * @return ?array{rate: float, source: string}
     */
    public function rateQuote(string $currency, bool $fresh = false, array &$errors = []): ?array
    {
        $cur = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3,10}$/', $cur) !== 1) {
            return null;
        }
        $key = 'bsv_gateway.rate.' . $cur;
        $cached = $fresh ? null : $this->cacheGet($key);
        if (is_array($cached) && in_array($cached['source'] ?? null, self::RATE_SOURCES, true)
            && self::validRate($cached['rate'] ?? null) !== null) {
            return ['rate' => (float) $cached['rate'], 'source' => (string) $cached['source']];
        }
        if (!$fresh && $this->cacheGet('bsv_gateway.rate.fail.' . $cur) !== null) {
            return null;
        }

        try {
            $rates = $this->coingeckoRates($fresh ? [$cur] : $this->currencyCodes($cur));
        } catch (\Throwable) {
            $rates = [];
        }

        return $this->finishQuote($cur, $rates[$cur] ?? null, $errors);
    }

    /**
     * Fresh prices for Test setup: one CoinGecko request for all the currencies, then BananaBlocks for each
     * currency CoinGecko did not price. Saved answers are not read; every price found is saved.
     *
     * @param list<string> $codes
     * @param array<string, list<string>> $errors one list of lines for each currency with no price
     * @return array<string, array{rate: float, source: string}>
     */
    public function freshQuotes(array $codes, array &$errors = []): array
    {
        $list = [];
        foreach ($codes as $code) {
            $code = strtoupper(trim((string) $code));
            if (preg_match('/^[A-Z]{3,10}$/', $code) === 1 && !in_array($code, $list, true)) {
                $list[] = $code;
            }
        }
        try {
            $rates = $this->coingeckoRates($list);
        } catch (\Throwable) {
            $rates = [];
        }
        $quotes = [];
        foreach ($list as $code) {
            $lines = [];
            $quote = $this->finishQuote($code, $rates[$code] ?? null, $lines);
            if ($quote !== null) {
                $quotes[$code] = $quote;
            } else {
                $errors[$code] = $lines;
            }
        }

        return $quotes;
    }

    /**
     * The quote of one currency from the CoinGecko price, or from BananaBlocks when CoinGecko gave none.
     *
     * @param list<string> $errors
     * @return ?array{rate: float, source: string}
     */
    private function finishQuote(string $cur, ?float $coingecko, array &$errors): ?array
    {
        $found = $coingecko === null ? null : ['rate' => $coingecko, 'source' => 'coingecko'];
        if ($found === null) {
            $errors[] = 'CoinGecko gave no price.';
            if (!in_array($cur, self::BANANABLOCKS_CURRENCIES, true)) {
                $errors[] = 'BananaBlocks does not have ' . $cur . '.';
            } else {
                try {
                    $rate = $this->bananablocksRate($cur);
                } catch (\Throwable) {
                    $rate = null;
                }
                if ($rate !== null) {
                    $found = ['rate' => $rate, 'source' => 'bananablocks'];
                } else {
                    $errors[] = 'BananaBlocks gave no price.';
                }
            }
        }

        if ($found === null) {
            $this->cachePut('bsv_gateway.rate.fail.' . $cur, 1, 15);
            if ($this->cacheGet('bsv_gateway.rate.nolog.' . $cur) === null) {
                $this->cachePut('bsv_gateway.rate.nolog.' . $cur, 1, 3600);
                $this->logError('Bitcoin SV (BSV): no exchange rate source has a BSV price in %s right now. Payment pages in this currency wait until one answers.', $cur);
            }

            return null;
        }
        $errors = [];
        $this->cachePut('bsv_gateway.rate.' . $cur, $found, 120);

        return $found;
    }
}

/**
 * Payment rules. Pure functions, no I/O.
 */
class Payment_Adapter_Bitcoinsv_Rules
{
    private const WINDOW = 900;

    /**
     * The price window is fixed: 15 minutes from the moment the price was set. A payment is late only when the
     * successful check made before the one that first saw it was already after the deadline
     * (prev_check_at > deadline). A payment found by the first successful check after a gap counts as on time,
     * and so does one with no earlier check. A late payment never pays the invoice. The price is locked once set:
     * the live rate is not used.
     *
     * The payments are judged against the quoted satoshis. When the invoice total changed in the same currency,
     * the amount is scaled at the locked rate.
     *
     * @param ?array{sats: int, fiat: float, currency: string, at: int} $quote
     * @param list<array{txid: string, vout: int, sats: int, first_seen_at: int, prev_check_at: ?int, height: ?int}> $outputs
     * @param ?int $lastCheckOkAt the time of the last successful check of the address
     *
     * over_sats is what a paid invoice received above the amount it asked for ("Paid over").
     * After a successful check past the deadline, state "late" means the payments made in time plus the payments
     * made after it reach the amount, and state "short" means they do not. Until that check the state is "partial".
     *
     * @return array{state: string, paid: bool, received_sats: int, confirmed_sats: int, on_time_sats: int, due_sats: ?int, deadline: ?int, quote_honored: bool, quote_valid: bool, classes: array<string, string>, counted: list<string>, over_sats: int, over_fiat: float, min_accept: ?int}
     */
    public static function evaluate(
        ?array $quote,
        float $total,
        string $currency,
        array $outputs,
        int $minConf,
        float $tolPct,
        int $now,
        ?int $tip = null,
        ?int $lastCheckOkAt = null
    ): array {
        $received = 0;
        $confirmed = 0;
        foreach ($outputs as $o) {
            $received += $o['sats'];
            if ($o['height'] !== null) {
                $confirmed += $o['sats'];
            }
        }
        $result = [
            'state' => 'not_ready', 'paid' => false, 'received_sats' => $received, 'confirmed_sats' => $confirmed,
            'on_time_sats' => 0, 'due_sats' => null, 'deadline' => null, 'quote_honored' => false, 'quote_valid' => false,
            'classes' => [], 'counted' => [], 'over_sats' => 0, 'over_fiat' => 0.0, 'min_accept' => null,
        ];
        if ($quote === null) {
            return $result;
        }

        $q = $quote['sats'];
        $deadline = $quote['at'] + self::WINDOW;
        $quoteValid = $quote['currency'] === $currency && abs($quote['fiat'] - $total) < 0.005;
        // The payment is judged against the amount it was sent for, also when the invoice currency changed. The price
        // stays what it was when the amount was set, so a changed total in the same currency scales the amount by it.
        $target = $q;
        if (!$quoteValid && $quote['currency'] === $currency && $quote['fiat'] > 0) {
            $target = (int) ceil($total * $q / $quote['fiat'] - 1e-6);
        }

        usort($outputs, static fn (array $a, array $b): int => [$a['first_seen_at'], $a['txid'], $a['vout']] <=> [$b['first_seen_at'], $b['txid'], $b['vout']]);

        $classes = [];
        $onTime = 0;
        $late = 0;
        $counted = [];
        $eligible = 0;
        foreach ($outputs as $o) {
            $key = $o['txid'] . ':' . $o['vout'];
            $prevCheckAt = $o['prev_check_at'] ?? null;
            if ($prevCheckAt !== null && $prevCheckAt > $deadline) {
                $classes[$key] = 'late';
                $late += $o['sats'];
                continue;
            }
            $classes[$key] = 'on_time';
            $onTime += $o['sats'];
            // With 2 or 6 confirmations they are counted from the chain height.
            $ok = $o['height'] !== null && ($minConf <= 1 || ($tip !== null && $tip - $o['height'] + 1 >= $minConf));
            if ($ok) {
                $eligible += $o['sats'];
                $counted[] = $key;
            }
        }

        $minAccept = (int) floor($target * (1 - $tolPct / 100));
        $paid = $eligible >= $minAccept && $eligible > 0;
        if ($paid) {
            $state = 'paid';
        } elseif ($received === 0) {
            $state = $now <= $deadline ? 'waiting' : 'expired';
        } elseif ($onTime >= $minAccept && $onTime > 0) {
            $state = 'seen';
        } elseif ($lastCheckOkAt === null || $lastCheckOkAt <= $deadline) {
            // No successful check after the deadline yet: a payment made in time can still be found.
            $state = 'partial';
        } elseif ($onTime + $late >= $minAccept) {
            $state = 'late';
        } else {
            $state = 'short';
        }

        $over = $paid ? max(0, $eligible - (int) $target) : 0;

        return [
            'state' => $state,
            'paid' => $paid,
            'received_sats' => $received,
            'confirmed_sats' => $confirmed,
            'on_time_sats' => $onTime,
            'due_sats' => $paid ? 0 : max(0, $target - $onTime),
            'deadline' => $deadline,
            'quote_honored' => $quoteValid,
            'quote_valid' => $quoteValid,
            'classes' => $classes,
            'counted' => $counted,
            'over_sats' => $over,
            'over_fiat' => $over > 0 && $target > 0 ? round($total * $over / $target, 2) : 0.0,
            'min_accept' => $minAccept,
        ];
    }
}

/**
 * QR code encoder (ISO/IEC 18004): byte mode, error correction level M, versions 1 to 10.
 *
 * The function patterns, the format and version bits, the data placement and the
 * mask patterns follow the QR Code generator library by Project Nayuki
 * (https://www.nayuki.io/page/qr-code-generator-library), under this notice:
 *
 * Copyright (c) Project Nayuki. (MIT License)
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy of
 * this software and associated documentation files (the "Software"), to deal in
 * the Software without restriction, including without limitation the rights to
 * use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of
 * the Software, and to permit persons to whom the Software is furnished to do so,
 * subject to the following conditions:
 * - The above copyright notice and this permission notice shall be included in
 *   all copies or substantial portions of the Software.
 * - The Software is provided "as is", without warranty of any kind, express or
 *   implied, including but not limited to the warranties of merchantability,
 *   fitness for a particular purpose and noninfringement. In no event shall the
 *   authors or copyright holders be liable for any claim, damages or other
 *   liability, whether in an action of contract, tort or otherwise, arising from,
 *   out of or in connection with the Software or the use or other dealings in the
 *   Software.
 */
class Payment_Adapter_Bitcoinsv_Qr
{
    /** Data codewords per version (level M). */
    private const DATA_CODEWORDS = [1 => 16, 28, 44, 64, 86, 108, 124, 154, 182, 216];
    /** Blocks per version: [[count, data codewords per block], ...] and EC codewords per block. */
    private const BLOCKS = [
        1 => [[[1, 16]], 10],
        2 => [[[1, 28]], 16],
        3 => [[[1, 44]], 26],
        4 => [[[2, 32]], 18],
        5 => [[[2, 43]], 24],
        6 => [[[4, 27]], 16],
        7 => [[[4, 31]], 18],
        8 => [[[2, 38], [2, 39]], 22],
        9 => [[[3, 36], [2, 37]], 22],
        10 => [[[4, 43], [1, 44]], 26],
    ];
    private const ALIGN = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34],
        7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    /** @var array{0: list<int>, 1: list<int>}|null */
    private static ?array $gf = null;

    public static function svg(string $data, int $px = 220): string
    {
        $m = self::matrix($data);
        $n = count($m);
        $d = '';
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($m[$y][$x]) {
                    $d .= 'M' . ($x + 4) . ',' . ($y + 4) . 'h1v1h-1z';
                }
            }
        }
        $s = $n + 8;

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $s . ' ' . $s . '" width="' . $px . '" height="' . $px
            . '" shape-rendering="crispEdges" role="img"><rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $d . '"/></svg>';
    }

    /**
     * @return array{n: int, b: string} size and base64 of the module bits (row by row, most significant bit first)
     */
    public static function bits(string $data): array
    {
        $m = self::matrix($data);
        $n = count($m);
        $bytes = array_fill(0, intdiv($n * $n + 7, 8), 0);
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($m[$y][$x]) {
                    $i = $y * $n + $x;
                    $bytes[$i >> 3] |= 0x80 >> ($i & 7);
                }
            }
        }

        return ['n' => $n, 'b' => base64_encode(pack('C*', ...$bytes))];
    }

    /**
     * @return list<list<bool>> rows of modules, no quiet zone
     */
    private static function matrix(string $data, ?int $forceMask = null): array
    {
        $version = self::version(strlen($data));
        $codewords = self::codewords($data, $version);
        $size = 17 + 4 * $version;

        // Function patterns first, so that data and masks skip them.
        $mod = array_fill(0, $size, array_fill(0, $size, false));
        $fn = array_fill(0, $size, array_fill(0, $size, false));
        $set = static function (int $x, int $y, bool $dark) use (&$mod, &$fn, $size): void {
            if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) {
                $mod[$y][$x] = $dark;
                $fn[$y][$x] = true;
            }
        };
        for ($i = 0; $i < $size; $i++) {
            $set(6, $i, $i % 2 === 0);
            $set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $dist = max(abs($dx), abs($dy));
                    $set($cx + $dx, $cy + $dy, $dist !== 2 && $dist !== 4);
                }
            }
        }
        $pos = self::ALIGN[$version];
        $last = count($pos) - 1;
        foreach ($pos as $i => $px) {
            foreach ($pos as $j => $py) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $set($px + $dx, $py + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        // Reserve the format areas, then the version areas.
        self::drawFormat($set, $size, 0);
        if ($version >= 7) {
            $rem = $version;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $bits = ($version << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $dark = (($bits >> $i) & 1) === 1;
                $a = $size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $set($a, $b, $dark);
                $set($b, $a, $dark);
            }
        }

        // Place the data bits in the zigzag order.
        $total = count($codewords) * 8;
        $i = 0;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $size - 1 - $vert : $vert;
                    if (!$fn[$y][$x] && $i < $total) {
                        $mod[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }

        $best = null;
        $bestPenalty = PHP_INT_MAX;
        $masks = $forceMask === null ? range(0, 7) : [$forceMask];
        foreach ($masks as $mask) {
            $candidate = $mod;
            for ($y = 0; $y < $size; $y++) {
                for ($x = 0; $x < $size; $x++) {
                    if (!$fn[$y][$x] && self::maskBit($mask, $x, $y)) {
                        $candidate[$y][$x] = !$candidate[$y][$x];
                    }
                }
            }
            $setCandidate = static function (int $x, int $y, bool $dark) use (&$candidate, $size): void {
                if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) {
                    $candidate[$y][$x] = $dark;
                }
            };
            self::drawFormat($setCandidate, $size, $mask);
            $penalty = self::penalty($candidate);
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $best = $candidate;
            }
        }

        return $best;
    }

    private static function maskBit(int $mask, int $x, int $y): bool
    {
        return match ($mask) {
            0 => ($x + $y) % 2 === 0,
            1 => $y % 2 === 0,
            2 => $x % 3 === 0,
            3 => ($x + $y) % 3 === 0,
            4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
            5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
            6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
            7 => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
        };
    }

    /** The 15 format bits for level M and the mask (BCH code, then XOR 0x5412). */
    public static function formatBits(int $mask): int
    {
        $data = $mask; // level M is 00 in the two top bits
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }

        return (($data << 10) | $rem) ^ 0x5412;
    }

    private static function drawFormat(callable $set, int $size, int $mask): void
    {
        $bits = self::formatBits($mask);
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) {
            $set(8, $i, $bit($i));
        }
        $set(8, 7, $bit(6));
        $set(8, 8, $bit(7));
        $set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $set($size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $set(8, $size - 15 + $i, $bit($i));
        }
        $set(8, $size - 8, true);
    }

    /** @param list<list<bool>> $m */
    private static function penalty(array $m): int
    {
        $n = count($m);
        $score = 0;
        $dark = 0;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($m[$y][$x]) {
                    $dark++;
                }
            }
        }
        // N1: runs of 5 or more, rows then columns.
        for ($pass = 0; $pass < 2; $pass++) {
            for ($a = 0; $a < $n; $a++) {
                $run = 1;
                for ($b = 1; $b < $n; $b++) {
                    $cur = $pass === 0 ? $m[$a][$b] : $m[$b][$a];
                    $prev = $pass === 0 ? $m[$a][$b - 1] : $m[$b - 1][$a];
                    if ($cur === $prev) {
                        $run++;
                        if ($run === 5) {
                            $score += 3;
                        } elseif ($run > 5) {
                            $score++;
                        }
                    } else {
                        $run = 1;
                    }
                }
            }
        }
        // N2: 2 by 2 blocks of one colour.
        for ($y = 0; $y < $n - 1; $y++) {
            for ($x = 0; $x < $n - 1; $x++) {
                $c = $m[$y][$x];
                if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }
        // N3: finder-like patterns (1:1:3:1:1 with 4 light modules on a side).
        $p1 = [true, false, true, true, true, false, true, false, false, false, false];
        $p2 = [false, false, false, false, true, false, true, true, true, false, true];
        for ($pass = 0; $pass < 2; $pass++) {
            for ($a = 0; $a < $n; $a++) {
                for ($b = 0; $b <= $n - 11; $b++) {
                    $m1 = true;
                    $m2 = true;
                    for ($k = 0; $k < 11; $k++) {
                        $v = $pass === 0 ? $m[$a][$b + $k] : $m[$b + $k][$a];
                        $m1 = $m1 && $v === $p1[$k];
                        $m2 = $m2 && $v === $p2[$k];
                    }
                    $score += ($m1 ? 40 : 0) + ($m2 ? 40 : 0);
                }
            }
        }
        // N4: balance of dark modules, 10 points per 5 percent step from 50.
        $pct = $dark * 100 / ($n * $n);
        $score += 10 * (int) floor(abs($pct - 50) / 5);

        return $score;
    }

    private static function version(int $bytes): int
    {
        for ($v = 1; $v <= 10; $v++) {
            if (self::DATA_CODEWORDS[$v] * 8 >= 4 + ($v <= 9 ? 8 : 16) + 8 * $bytes) {
                return $v;
            }
        }
        throw new \InvalidArgumentException('The data is too long for the QR encoder.');
    }

    /** @return list<int> final codewords (data and error correction, interleaved) */
    private static function codewords(string $data, int $version): array
    {
        $bits = '0100' . str_pad(decbin(strlen($data)), $version <= 9 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach (str_split($data) as $ch) {
            $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT);
        }
        $capacity = self::DATA_CODEWORDS[$version] * 8;
        $bits .= str_repeat('0', min(4, $capacity - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $words = [];
        foreach (str_split($bits, 8) as $byte) {
            $words[] = bindec($byte);
        }
        for ($pad = 0; count($words) < self::DATA_CODEWORDS[$version]; $pad++) {
            $words[] = $pad % 2 === 0 ? 0xEC : 0x11;
        }

        [$groups, $ecLen] = self::BLOCKS[$version];
        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;
        foreach ($groups as [$count, $len]) {
            for ($i = 0; $i < $count; $i++) {
                $block = array_slice($words, $offset, $len);
                $offset += $len;
                $dataBlocks[] = $block;
                $ecBlocks[] = self::reedSolomon($block, $ecLen);
            }
        }
        $out = [];
        $maxLen = max(array_map('count', $dataBlocks));
        for ($i = 0; $i < $maxLen; $i++) {
            foreach ($dataBlocks as $block) {
                if (isset($block[$i])) {
                    $out[] = $block[$i];
                }
            }
        }
        for ($i = 0; $i < $ecLen; $i++) {
            foreach ($ecBlocks as $block) {
                $out[] = $block[$i];
            }
        }

        return $out;
    }

    private static function gf(): array
    {
        if (self::$gf === null) {
            $exp = array_fill(0, 512, 0);
            $log = array_fill(0, 256, 0);
            $x = 1;
            for ($i = 0; $i < 255; $i++) {
                $exp[$i] = $x;
                $log[$x] = $i;
                $x <<= 1;
                if ($x & 0x100) {
                    $x ^= 0x11D;
                }
            }
            for ($i = 255; $i < 512; $i++) {
                $exp[$i] = $exp[$i - 255];
            }
            self::$gf = [$exp, $log];
        }

        return self::$gf;
    }

    /**
     * @param list<int> $data
     * @return list<int>
     */
    private static function reedSolomon(array $data, int $ecLen): array
    {
        [$exp, $log] = self::gf();
        // Generator polynomial: product of (x - 2^i) for i < ecLen.
        $gen = [1];
        for ($i = 0; $i < $ecLen; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            foreach ($gen as $j => $coef) {
                $next[$j] ^= $coef;
                if ($coef !== 0) {
                    $next[$j + 1] ^= $exp[$log[$coef] + $i];
                }
            }
            $gen = $next;
        }
        // $gen is highest degree first.
        $rem = array_fill(0, $ecLen, 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($rem);
            $rem[] = 0;
            if ($factor !== 0) {
                for ($i = 0; $i < $ecLen; $i++) {
                    $g = $gen[$i + 1];
                    if ($g !== 0) {
                        $rem[$i] ^= $exp[$log[$g] + $log[$factor]];
                    }
                }
            }
        }

        return $rem;
    }
}
