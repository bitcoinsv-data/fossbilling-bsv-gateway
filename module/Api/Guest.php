<?php

declare(strict_types=1);

/**
 * Public API of the Bitcoin SV (BSV) module: the status of one payment page.
 *
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Bitcoinsv\Api;

if (!class_exists('FOSSBilling\Api\AbstractApi', false)) {
    require_once PATH_LIBRARY . '/FOSSBilling/Api/AbstractApi.php';
}

class Guest extends \FOSSBilling\Api\AbstractApi
{
    /**
     * Read only state for the waiting page. POST {gateway_id, invoice_id, token, action}.
     * Anything that does not match gives {"stale": true}.
     */
    public function payment_status($data)
    {
        $data = is_array($data) ? $data : [];
        $gatewayId = (int) ($data['gateway_id'] ?? 0);
        $invoiceId = (int) ($data['invoice_id'] ?? 0);
        $token = is_string($data['token'] ?? null) ? $data['token'] : '';
        $action = is_string($data['action'] ?? null) ? $data['action'] : '';
        if ($gatewayId <= 0 || $invoiceId <= 0 || $token === '' || !in_array($action, ['', 'check', 'requote'], true)) {
            return ['stale' => true];
        }
        if (!\Box\Mod\Bitcoinsv\Service::loadAdapter()) {
            return ['stale' => true];
        }
        $gateway = $this->di['db']->findOne('PayGateway', 'id = ? AND gateway = ?', [$gatewayId, 'Bitcoinsv']);
        if (!$gateway) {
            return ['stale' => true];
        }

        try {
            return \Box\Mod\Bitcoinsv\Service::adapterFor($this->di, $gateway)->pageStatus($invoiceId, $token, $action);
        } catch (\Throwable $e) {
            $this->di['logger']->error('Bitcoin SV (BSV): the status request failed: ' . $e->getMessage());

            // Not stale: the page tries again later.
            return ['error' => true];
        }
    }
}
