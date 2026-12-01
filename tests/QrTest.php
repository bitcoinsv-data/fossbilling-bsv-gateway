<?php

declare(strict_types=1);

/**
 * QR encoder: modules compared with fixtures made by an independent encoder (same version, level M and mask).
 */

$Q = 'Payment_Adapter_Bitcoinsv_Qr';

foreach ([1, 2, 3, 4, 5] as $n) {
    $lines = file(__DIR__ . "/fixtures/qr-{$n}.txt", FILE_IGNORE_NEW_LINES);
    $mask = (int) substr($lines[0], 5);
    $data = (string) hex2bin(substr($lines[1], 4));
    $version = (int) substr($lines[2], 8);
    $rows = array_slice($lines, 3);
    $matrix = callPrivate($Q, 'matrix', $data, $mask);
    $same = count($matrix) === count($rows);
    foreach ($rows as $y => $row) {
        foreach (str_split($row) as $x => $c) {
            $same = $same && ((int) ($matrix[$y][$x] ?? 0)) === (int) $c;
        }
    }
    assertTrue($same, "Fixture qr-{$n} (version {$version}, mask {$mask}) matches module by module");
    assertEquals(17 + 4 * $version, count($matrix), "Fixture qr-{$n} size");
}

// Version choice at the capacity edges (level M, byte mode)
assertEquals(1, callPrivate($Q, 'version', 14), 'Version 1 holds 14 bytes');
assertEquals(2, callPrivate($Q, 'version', 15), '15 bytes need version 2');
assertEquals(9, callPrivate($Q, 'version', 180), 'Version 9 holds 180 bytes');
assertEquals(10, callPrivate($Q, 'version', 181), '181 bytes need version 10');
assertEquals(10, callPrivate($Q, 'version', 213), 'Version 10 holds 213 bytes');
assertThrows(fn () => $Q::bits(str_repeat('a', 214)), 'too long', '214 bytes are refused');

// Format information for level M, masks 0 to 7
$expected = ['101010000010010', '101000100100101', '101111001111100', '101101101001011', '100010111111001', '100000011001110', '100111110010111', '100101010100000'];
foreach ($expected as $mask => $bits) {
    assertEquals($bits, str_pad(decbin($Q::formatBits($mask)), 15, '0', STR_PAD_LEFT), "Format bits for mask {$mask}");
}

// The chosen mask is the one with the lowest penalty (lowest number on ties)
$data = 'bitcoin:1NuJN3KFU3L18DM4aH667FzYF81JzCAUYa?sv&amount=0.71428571';
$best = null;
$bestMask = -1;
for ($mask = 0; $mask < 8; $mask++) {
    $p = callPrivate($Q, 'penalty', callPrivate($Q, 'matrix', $data, $mask));
    if ($best === null || $p < $best) {
        $best = $p;
        $bestMask = $mask;
    }
}
assertTrue(callPrivate($Q, 'matrix', $data) === callPrivate($Q, 'matrix', $data, $bestMask), "Automatic mask equals the lowest penalty (mask {$bestMask})");

// bits() round trip
$bits = $Q::bits($data);
$matrix = callPrivate($Q, 'matrix', $data);
$bytes = array_values(unpack('C*', (string) base64_decode($bits['b'])));
$ok = $bits['n'] === count($matrix);
for ($y = 0; $y < $bits['n']; $y++) {
    for ($x = 0; $x < $bits['n']; $x++) {
        $i = $y * $bits['n'] + $x;
        $ok = $ok && ((($bytes[$i >> 3] >> (7 - ($i & 7))) & 1) === 1) === $matrix[$y][$x];
    }
}
assertTrue($ok, 'bits() holds the same modules as the matrix');

// svg()
$svg = $Q::svg($data);
$doc = new DOMDocument();
assertTrue($doc->loadXML($svg), 'svg() is well formed XML');
assertEquals('0 0 ' . ($bits['n'] + 8) . ' ' . ($bits['n'] + 8), $doc->documentElement->getAttribute('viewBox'), 'svg() viewBox is size + 8');
assertEquals(1, substr_count($svg, 'http'), 'svg() has no outside link (only the XML namespace)');
