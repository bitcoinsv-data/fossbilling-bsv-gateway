<?php

declare(strict_types=1);

/**
 * Payment rules. Q = 1,000,000 sats for 10.00 USD, price set at 1000, deadline 1900, last on-time second 2200.
 */

function rout(int $sats, int $seen, ?int $height, bool $lock = false): array
{
    static $seq = 0;
    $seq++;

    return ['txid' => str_pad((string) $seq, 64, '0', STR_PAD_LEFT), 'vout' => 0, 'sats' => $sats, 'first_seen_at' => $seen,
        'height' => $height, 'lock' => $lock];
}

function rev(array $outputs, array $o = []): array
{
    $quote = ['sats' => 1_000_000, 'fiat' => 10.0, 'currency' => 'USD', 'at' => 1000];

    return Payment_Adapter_Bitcoinsv_Rules::evaluate(
        $quote,
        $o['total'] ?? 10.0,
        $o['currency'] ?? 'USD',
        $outputs,
        $o['minConf'] ?? 1,
        $o['tol'] ?? 0.0,
        $o['now'] ?? 20000,
        $o['tip'] ?? null
    );
}

$r = rev([rout(1_000_000, 1200, 100)]);
assertTrue($r['paid'] && $r['quote_honored'] && $r['state'] === 'paid', 'R1 on time, confirmed: paid');

$r = rev([rout(1_000_000, 1900, 100)]);
assertTrue($r['paid'] && array_values($r['classes']) === ['on_time'], 'R2 first seen at the deadline counts');

$r = rev([rout(1_000_000, 2200, 100)]);
assertTrue($r['paid'] && array_values($r['classes']) === ['on_time'], 'R3 first seen one cron interval (300 seconds) after the deadline counts');

$r = rev([rout(1_000_000, 2201, 100)]);
assertTrue(!$r['paid'] && $r['state'] === 'late' && array_values($r['classes']) === ['late'], 'R4 first seen one second later: paid late, never pays the invoice');

$r = rev([rout(1_000_000, 3000, 100)], ['now' => 3000]);
assertTrue(!$r['paid'] && $r['state'] === 'late', 'R5 a late full payment is not paid however much time passes, and no rate is involved');

$r = rev([rout(1_000_000, 1200, null)]);
assertTrue(!$r['paid'] && $r['state'] === 'seen', 'R6 unconfirmed: seen, not paid');

$r = rev([rout(1_000_000, 1200, null)], ['minConf' => 0]);
assertTrue($r['paid'], 'R7 unconfirmed with 0 confirmations: paid');

$r = rev([rout(985_000, 1200, 100)], ['now' => 1300]);
assertTrue($r['state'] === 'partial' && $r['due_sats'] === 15_000 && $r['deadline'] === 1900, 'R8 short payment: partial, due 15,000, the deadline stays');

$r = rev([rout(985_000, 1200, 100), rout(15_000, 1500, 100)]);
assertTrue($r['paid'], 'R9 short payment plus top-up in time: paid');

$r = rev([rout(600_000, 1200, 100), rout(400_000, 1850, 100)], ['now' => 1900]);
assertTrue($r['paid'] && $r['deadline'] === 1900, 'R10 two payments in time: paid, the deadline never moves');

$r = rev([rout(985_000, 1900, 100)], ['now' => 2300]);
assertTrue(!$r['paid'] && $r['state'] === 'short', 'R11 a part payment does not move the deadline: short once the price and the slack have run out');

$r = rev([rout(985_000, 1900, 100)], ['now' => 2200]);
assertEquals('partial', $r['state'], 'R12 short, still inside the slack: partial');

$r = rev([rout(600_000, 1200, 100), rout(400_000, 5000, 100)]);
assertTrue(!$r['paid'] && $r['state'] === 'short' && $r['on_time_sats'] === 600_000 && array_values($r['classes']) === ['on_time', 'late'], 'R13 the late part is never added: short');

$r = rev([rout(1_000_000, 1200, 100)], ['now' => 99999]);
assertTrue($r['paid'], 'R14 paid stays paid whatever the time');

$r = rev([rout(1_000_000, 1200, 100)], ['total' => 12.0]);
assertTrue(!$r['paid'] && !$r['quote_honored'] && $r['due_sats'] === 200_000, 'R15 invoice total changed: the price stays and the amount follows the total');

$r = rev([rout(1_000_000, 1200, 100)], ['currency' => 'EUR', 'now' => 1300]);
assertTrue(!$r['quote_honored'] && !$r['paid'] && $r['due_sats'] === null, 'R16 other currency: nothing can be judged');

$r = rev([], ['now' => 1500]);
assertTrue($r['state'] === 'waiting' && $r['due_sats'] === 1_000_000 && $r['deadline'] === 1900, 'R17 nothing received before the deadline: waiting, due 1,000,000');

$r = rev([], ['now' => 2000]);
assertEquals('expired', $r['state'], 'R18 nothing received after the deadline: expired');

$r = rev([rout(1_500_000, 1200, 100)]);
assertTrue($r['paid'] && $r['over_sats'] === 500_000 && $r['over_fiat'] === 5.0, 'R19 overpayment: paid, over 500,000 sats worth 5.00');

$r = rev([rout(999_999, 1200, 100)]);
assertTrue(!$r['paid'] && $r['state'] === 'short' && $r['due_sats'] === 1, 'R20 tolerance 0 and one satoshi short: not paid, due 1');

$r = rev([rout(992_000, 1200, 100)], ['tol' => 1.0]);
assertTrue($r['paid'], 'R21 inside a 1 percent tolerance: paid');

$r = rev([rout(989_999, 1200, 100)], ['tol' => 1.0, 'now' => 1300]);
assertTrue(!$r['paid'], 'R22 outside a 1 percent tolerance: not paid');

$r = rev([rout(800_000, 3000, 100)], ['now' => 3000]);
assertTrue(!$r['paid'] && $r['state'] === 'short', 'R23 a part payment that is also late: short');

$r = rev([rout(1_000_000, 1200, 100), rout(300_000, 5000, 100)]);
$late = array_values(array_filter($r['classes'], static fn (string $c): bool => $c === 'late'));
assertTrue($r['paid'] && count($late) === 1 && count($r['counted']) === 1, 'R24 an on-time payment pays, the late output is not counted');

$r = rev([rout(1_000_000, 1200, null), rout(1_000_000, 1300, 100)]);
assertTrue($r['paid'] && $r['over_sats'] === 0 && count($r['counted']) === 1, 'R25 only the confirmed output is counted while waiting for confirmations');

$r = Payment_Adapter_Bitcoinsv_Rules::evaluate(null, 10.0, 'USD', [], 1, 1.0, 5);
assertEquals('not_ready', $r['state'], 'No quote: not ready');

$r = rev([rout(900_000, 1200, 100), rout(100_000, 1250, null)]);
assertEquals([1_000_000, 900_000], [$r['received_sats'], $r['confirmed_sats']], 'Received and confirmed totals');

// Confirmations counted from the chain height
$r = rev([rout(1_000_000, 1200, 100)], ['minConf' => 2, 'tip' => 100]);
assertTrue(!$r['paid'], '2 confirmations: 1 is not enough');
$r = rev([rout(1_000_000, 1200, 100)], ['minConf' => 2, 'tip' => 101]);
assertTrue($r['paid'], '2 confirmations: paid at the second');
$r = rev([rout(1_000_000, 1200, 100)], ['minConf' => 6, 'tip' => 104]);
assertTrue(!$r['paid'], '6 confirmations: 5 is not enough');
$r = rev([rout(1_000_000, 1200, 100)], ['minConf' => 6, 'tip' => 105]);
assertTrue($r['paid'], '6 confirmations: paid at the sixth');
$r = rev([rout(1_000_000, 1200, 100)], ['minConf' => 6]);
assertTrue(!$r['paid'], '6 confirmations: no chain height, not paid');

// A payment that waits for confirmations at the deadline is not short
$r = rev([rout(1_000_000, 1200, null)], ['now' => 5000]);
assertEquals('seen', $r['state'], 'On time and still unconfirmed long after the deadline: seen');

// 0 confirmations and a lock time
$r = rev([rout(1_000_000, 1200, null, true)], ['minConf' => 0]);
assertTrue(!$r['paid'], '0 confirmations with a lock time signal: waits for 1 confirmation');
$r = rev([rout(1_000_000, 1200, 100, true)], ['minConf' => 0]);
assertTrue($r['paid'], '0 confirmations with a lock time signal: paid at 1 confirmation');
