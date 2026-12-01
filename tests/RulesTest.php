<?php

declare(strict_types=1);

/**
 * Payment rules, table R1 to R25. Q = 1,000,000 sats for 10.00 USD, quote at 1000, first deadline 1900.
 */

function rout(int $sats, int $seen, ?int $prev, ?int $height, ?int $blockTime): array
{
    static $seq = 0;
    $seq++;

    return ['txid' => str_pad((string) $seq, 64, '0', STR_PAD_LEFT), 'vout' => 0, 'sats' => $sats, 'first_seen_at' => $seen,
        'prev_check_at' => $prev, 'height' => $height, 'block_time' => $blockTime];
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
        $o['tol'] ?? 1.0,
        array_key_exists('rate', $o) ? $o['rate'] : 1000.0,
        $o['now'] ?? 20000
    );
}

$r = rev([rout(1_000_000, 1200, 1180, 100, 1500)]);
assertTrue($r['paid'] && $r['quote_honored'] && $r['state'] === 'paid', 'R1 on time, confirmed: paid, quote honored');

$r = rev([rout(1_000_000, 3000, 1300, 100, 2500)]);
assertTrue($r['paid'], 'R2 slow block inside the grace: paid');

$r = rev([rout(1_000_000, 3000, 2950, 100, 2990)]);
assertTrue($r['paid'], 'R3 late payment at an unchanged rate: paid');
assertEquals(['late'], array_values($r['classes']), 'R3 output is classed late');

$r = rev([rout(1_000_000, 3000, 2950, 100, 2990)], ['rate' => 950.0]);
assertTrue(!$r['paid'] && $r['state'] === 'partial' && $r['due_sats'] === 52_632, 'R4 late payment at a lower rate: partial, due 52,632');

$r = rev([rout(1_000_000, 1200, 1180, null, null)]);
assertTrue(!$r['paid'] && $r['state'] === 'seen', 'R5 unconfirmed: seen, not paid');

$r = rev([rout(1_000_000, 1200, 1180, null, null)], ['minConf' => 0]);
assertTrue($r['paid'], 'R6 unconfirmed with 0 confirmations: paid');

$r = rev([rout(985_000, 1200, 1180, 100, 1500)], ['now' => 1300]);
assertTrue($r['state'] === 'partial' && $r['due_sats'] === 15_000 && $r['deadline'] === 2100, 'R7 short payment: partial, due 15,000, deadline moved to 2100');

$r = rev([rout(985_000, 1200, 1180, 100, 1500), rout(15_000, 1500, 1400, 100, 1600)]);
assertTrue($r['paid'], 'R8 short payment plus top-up: paid');

$r = rev([rout(992_000, 1200, 1180, 100, 1500)]);
assertTrue($r['paid'], 'R9 inside the tolerance: paid');

$r = rev([rout(600_000, 1200, 1180, 100, 1500), rout(400_000, 2000, 1900, 100, 2100)]);
assertTrue($r['paid'], 'R10 rolling deadline: paid');

$r = rev([rout(600_000, 1200, 1180, 100, 1500), rout(400_000, 5000, 4000, 100, 5100)]);
assertTrue($r['paid'] && array_values($r['classes']) === ['on_time', 'late'], 'R11 late part valued at the live rate: paid');

$r = rev([rout(1_000_000, 1200, 1180, 100, 1500)], ['rate' => 800.0]);
assertTrue(!$r['paid'] && $r['state'] === 'partial' && !$r['quote_honored'] && $r['due_sats'] === 250_000, 'R12 price fell more than 15 percent: partial, due 250,000');

$r = rev([rout(1_000_000, 1200, 1180, 100, 1500)], ['rate' => null]);
assertTrue($r['paid'] && $r['quote_honored'], 'R13 strict on time with no rate: paid');

$r = rev([rout(1_000_000, 3000, 1300, 100, 2500)], ['rate' => null]);
assertTrue(!$r['paid'] && $r['needs_rate'] && $r['state'] === 'seen' && $r['due_sats'] === null, 'R14 grace only and no rate: needs rate, seen, due null');

$r = rev([rout(1_000_000, 1200, 1180, 100, 1500)], ['total' => 12.0]);
assertTrue(!$r['paid'] && !$r['quote_honored'] && $r['state'] === 'partial' && $r['due_sats'] === 200_000, 'R15 invoice total changed: quote not honored, partial');

$r = rev([rout(1_000_000, 1200, 1180, 100, 1500)], ['currency' => 'EUR']);
assertTrue(!$r['quote_honored'], 'R16 other currency: quote not honored');

$r = rev([], ['now' => 1500]);
assertTrue($r['state'] === 'waiting' && $r['due_sats'] === 1_000_000 && $r['deadline'] === 1900, 'R17 nothing received before the deadline: waiting, due 1,000,000');

$r = rev([], ['now' => 2000]);
assertEquals('expired', $r['state'], 'R18 nothing received after the deadline: expired');

$r = rev([rout(1_500_000, 1200, 1180, 100, 1500)]);
assertTrue($r['paid'], 'R19 overpayment: paid');

$r = rev([rout(1_000_000, 1900, 1800, 100, 1950)]);
assertTrue($r['paid'] && array_values($r['classes']) === ['on_time'], 'R20 first seen at the deadline counts');

$r = rev([rout(1_000_000, 3000, 2200, 100, 9100)]);
assertTrue($r['paid'] && array_values($r['classes']) === ['on_time'], 'R21 previous check at deadline + 300 is not late; block time at the limit counts');

$r = rev([rout(1_000_000, 3000, 2201, 100, 1500)]);
assertTrue($r['paid'] && array_values($r['classes']) === ['late'], 'R22 previous check one second later: late, paid at the live rate');

$r = rev([rout(1_000_000, 3000, null, null, null)], ['minConf' => 0]);
assertTrue($r['paid'] && array_values($r['classes']) === ['undecided'], 'R23 undecided output valued at the live rate: paid');

$r = rev([rout(500_000, 3000, 1300, 100, 2500), rout(500_000, 3100, 3000, 101, 3050)], ['rate' => 950.0]);
assertTrue(!$r['paid'] && $r['state'] === 'partial' && array_values($r['classes']) === ['on_time', 'late'] && $r['due_sats'] === 26_316, 'R24 block grace does not extend the deadline: 500,000 + 475,000, partial');

$r = rev([rout(999_999, 1200, 1180, 100, 1500)], ['tol' => 0.0]);
assertTrue(!$r['paid'] && $r['state'] === 'partial' && $r['due_sats'] === 1, 'R25 tolerance 0 and one satoshi short: partial, due 1');

$r = Payment_Adapter_Bitcoinsv_Rules::evaluate(null, 10.0, 'USD', [], 1, 1.0, 14.0, 5);
assertEquals('not_ready', $r['state'], 'No quote: not ready');

$r = rev([rout(900_000, 1200, 1180, 100, 1500), rout(100_000, 1250, 1180, null, null)]);
assertEquals([1_000_000, 900_000], [$r['received_sats'], $r['confirmed_sats']], 'Received and confirmed totals');
