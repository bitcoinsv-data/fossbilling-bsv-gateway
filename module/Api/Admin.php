<?php

declare(strict_types=1);

/**
 * Admin API of the Bitcoin SV (BSV) module: the setup check.
 *
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Bitcoinsv\Api;

if (!class_exists('FOSSBilling\\Api\\AbstractApi', false)) {
    require_once PATH_LIBRARY . '/FOSSBilling/Api/AbstractApi.php';
}

class Admin extends \FOSSBilling\Api\AbstractApi
{
    /**
     * Tests the saved settings of one gateway. Edits that are not saved are not tested.
     * POST {gateway_id, address?}.
     */
    public function test_setup($data)
    {
        $data = is_array($data) ? $data : [];
        $gatewayId = (int) ($data['gateway_id'] ?? 0);
        $sample = is_string($data['address'] ?? null) ? trim($data['address']) : '';
        if ($sample !== '' && preg_match('/^[A-Za-z0-9]{20,100}$/', $sample) !== 1) {
            return ['error' => ['The address is not valid. Paste one address from your wallet or leave the field empty.'], 'checks' => []];
        }
        if (!\Box\Mod\Bitcoinsv\Service::loadAdapter()) {
            return ['error' => ['The payment gateway files are not installed in library/Payment/Adapter/Bitcoinsv.'], 'checks' => []];
        }
        $gateway = $gatewayId > 0 ? $this->di['db']->findOne('PayGateway', 'id = ? AND gateway = ?', [$gatewayId, 'Bitcoinsv']) : null;
        if (!$gateway) {
            return ['error' => ['Click Update Gateway to save settings and then hit Test Setup'], 'checks' => []];
        }
        $config = json_decode((string) $gateway->config, true);
        $field = !empty($gateway->test_mode) ? 'tpub' : 'xpub';
        if (!is_array($config) || trim((string) ($config[$field] ?? '')) === '') {
            $label = $field === 'tpub' ? 'Test account extended public key (tpub)' : 'Account extended public key (xpub)';

            return ['error' => [$label . ' is not set. Please enter your ' . $label . ' and hit Update Gateway to save changes'], 'checks' => []];
        }

        try {
            $adapter = \Box\Mod\Bitcoinsv\Service::adapterFor($this->di, $gateway);
        } catch (\Throwable $e) {
            return ['error' => [$e->getMessage()], 'checks' => []];
        }

        return $this->normalize($adapter->testSetup($sample));
    }

    /**
     * @return array{error: list<string>, checks: list<array<string, mixed>>}
     */
    private function normalize(array $result): array
    {
        $checks = [];
        foreach ((array) ($result['checks'] ?? []) as $c) {
            if (is_array($c)) {
                $check = [
                    'name' => (string) ($c['name'] ?? ''),
                    'ok' => array_key_exists('ok', $c) && $c['ok'] !== null ? (bool) $c['ok'] : null,
                    'message' => (string) ($c['message'] ?? ''),
                ];
                if (!empty($c['warn'])) {
                    $check['warn'] = true;
                }
                if (is_array($c['marks'] ?? null)) {
                    $check['marks'] = array_values(array_map(
                        static fn ($m): array => ['label' => (string) ($m['label'] ?? ''), 'ok' => !empty($m['ok'])],
                        array_filter($c['marks'], 'is_array')
                    ));
                }
                if (is_array($c['details'] ?? null)) {
                    $check['details'] = array_values(array_map('strval', $c['details']));
                }
                $checks[] = $check;
            }
        }

        return ['error' => array_values(array_map('strval', (array) ($result['error'] ?? []))), 'checks' => $checks];
    }
}
