<?php

declare(strict_types=1);

/**
 * Companion module of the Bitcoin SV (BSV) payment gateway.
 *
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Bitcoinsv;

use FOSSBilling\InjectionAwareInterface;

class Service implements InjectionAwareInterface
{
    /** System setting that records the first time the module was seen active. Same name as in the gateway. */
    public const MODULE_AUTO_PARAM = 'bsv_gateway_module_auto';

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    /**
     * Runs when the module is activated. It only records that the module has been active once,
     * so that the gateway does not switch it on again after an admin turns it off.
     */
    public function install(): bool
    {
        try {
            if ($this->di !== null) {
                self::recordFirstActivation($this->di);
            }
        } catch (\Throwable) {
            // Activation must not fail because of this record.
        }

        return true;
    }

    /**
     * The payment records stay when the module is removed. FOSSBilling's invoices refer to them.
     */
    public function uninstall(): bool
    {
        return true;
    }

    /**
     * Loads the gateway class from its own folder. Returns false when the gateway is not installed.
     */
    public static function loadAdapter(): bool
    {
        if (!class_exists('Payment_Adapter_Bitcoinsv', false)) {
            $file = PATH_LIBRARY . '/Payment/Adapter/Bitcoinsv/Bitcoinsv.php';
            if (is_file($file)) {
                include_once $file;
            }
        }

        return class_exists('Payment_Adapter_Bitcoinsv', false);
    }

    /**
     * The gateway object of one Bitcoin SV (BSV) payment gateway row.
     */
    public static function adapterFor(\Pimple\Container $di, object $gateway, ?object $invoice = null): object
    {
        return $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway, $invoice);
    }

    /**
     * Runs on every FOSSBilling cron run. Checks the pending payments of each Bitcoin SV (BSV)
     * gateway, also when nobody has the payment page open. It never throws into the cron job.
     */
    public static function onAfterAdminCronRun(\Box_Event $event): void
    {
        $di = $event->getDi();
        try {
            self::recordFirstActivation($di);
        } catch (\Throwable) {
            // The record is optional here.
        }
        try {
            if (!self::loadAdapter()) {
                self::logHourly($di, 'bsv_gateway.cron.noadapter', 'info', 'Bitcoin SV (BSV): the payment gateway is not installed. The cron check was skipped.');

                return;
            }
            $rows = $di['db']->find('PayGateway', 'gateway = ?', ['Bitcoinsv']);
            foreach ($rows as $row) {
                $config = json_decode((string) ($row->config ?? ''), true);
                if (!is_array($config) || trim((string) ($config['xpub'] ?? '')) === '') {
                    // A gateway without an xpub has nothing to check.
                    continue;
                }
                try {
                    self::adapterFor($di, $row)->recheckPending();
                } catch (\Throwable $e) {
                    self::logHourly($di, 'bsv_gateway.cron.fail.' . (int) $row->id, 'error', 'Bitcoin SV (BSV): the cron check failed: ' . $e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            self::logHourly($di, 'bsv_gateway.cron.fail', 'error', 'Bitcoin SV (BSV): the cron check failed: ' . $e->getMessage());
        }
    }

    /**
     * Sets the setting when it is empty. The cron hook runs only while the module is active, so a
     * shop that updates with the module already active gets the record too.
     */
    private static function recordFirstActivation(\Pimple\Container $di): void
    {
        $system = $di['mod_service']('system');
        $value = $system->getParamValue(self::MODULE_AUTO_PARAM, null);
        if ($value === null || trim((string) $value) === '') {
            $system->setParamValue(self::MODULE_AUTO_PARAM, date('Y-m-d H:i:s'), true);
        }
    }

    /**
     * Writes one line to FOSSBilling's log, at most once an hour for the same key.
     */
    private static function logHourly(\Pimple\Container $di, string $key, string $level, string $message): void
    {
        try {
            $cache = $di['cache'];
            $item = $cache->getItem($key);
            if ($item->isHit()) {
                return;
            }
            $item->set(1);
            $item->expiresAfter(3600);
            $cache->save($item);
        } catch (\Throwable) {
            // Without the cache every line is written.
        }
        try {
            $di['logger']->{$level}($message);
        } catch (\Throwable) {
            // Nothing more can be done here.
        }
    }
}
