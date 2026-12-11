<?php

declare(strict_types=1);

/**
 * Key derivation and address tests with public vectors (BIP32 test vector 1, a BSV account key).
 */

$bip32Vector1M0H = 'xpub68Gmy5EdvgibQVfPdqkBBCHxA5htiqg55crXYuXoQRKfDBFA1WEjWgP6LHhwBZeNK1VTsfTFUHCdrfp1bgwQ9xv5ski8PX9rL2dZXvgGDnw';
$bsvAccountXpub = Rig::XPUB;
$A = 'Payment_Adapter_Bitcoinsv';

// Single-level public derivation M/0H -> M/0H/1 (official vector)
[$chain, $pub] = $A::validateExtendedPublicKey($bip32Vector1M0H);
[, $child] = callPrivate($A, 'ckdPub', $pub, $chain, 1);
assertEquals('03501e454bf00751f24b1b489aa925215d66af2234e3891c3b21a52bedb3cd711c', bin2hex($child), 'BIP32 vector 1 M/0H/1 public key');
assertEquals('1JQheacLPdM5ySCkrZkV66G2ApAXe1mqLj', $A::publicKeyToAddress($child, false), 'BIP32 vector 1 M/0H/1 address');

$bip32Vector1M0H1_2H = 'xpub6D4BDPcP2GT577Vvch3R8wDkScZWzQzMMUm3PWbmWvVJrZwQY4VUNgqFJPMM3No2dFDFGTsxxpG5uJh7n7epu4trkrX7x7DogT5Uv6fcLW5';
assertEquals('1LZiqrop2HGR4qrH1ULZPyBpU6AUP49Uam', $A::deriveAddressFromXpub($bip32Vector1M0H1_2H, 2, 1000000000, false), 'BIP32 vector 1 two-level derivation');
assertEquals('1BvgsfsZQVtkLS69NvGF8rw6NZW2ShJQHr', $A::deriveAddressFromXpub($bip32Vector1M0H, 0, 0, false), 'Vector 1 M/0H/0/0 address');
assertEquals('1B1TKfsCkW5LQ6R1kSXUx7hLt49m1kwz75', $A::deriveAddressFromXpub($bip32Vector1M0H, 0, 1, false), 'Vector 1 M/0H/0/1 address');

assertEquals('1NuJN3KFU3L18DM4aH667FzYF81JzCAUYa', $A::deriveAddressFromXpub($bsvAccountXpub, 0, 0, false), 'BSV account m/44h/236h/0h/0/0');
$bsvChain = [
    1 => '12moupdkDZHdeuA7Q5E5yE8wynqPmxSvk5', 2 => '1EFXqk6CQB5bgUQ4SRvZLW6RtngZ7hnk27', 3 => '1LN8Mh4Wbnr2HYDoBUn2A2dAcxfcuzj7Bn',
    4 => '13noixu54KturKBDSrrELUnEJxTVfuxTMd', 5 => '1Cceo6mn64mQ3aT37pN7qS7tRwzgj6mDEW', 6 => '1FBED5r8CchLaGZP3zTK57TjfTzSpWbQF9',
    7 => '1AswGF5GwxGDeMVNe3F14xeZawoivEvi35', 100 => '1DeJv18d3XZD2XpyyBd21z2rxBPXXRjEmt', 1000 => '1Dg8cgBNvifQvFAdpwt7MxpasvtkmGAHfN',
];
foreach ($bsvChain as $i => $addr) {
    assertEquals($addr, $A::deriveAddressFromXpub($bsvAccountXpub, 0, $i, false), "BSV account m/0/{$i}");
}

// Testnet key: BIP32 vector 1 M/0H with testnet version bytes
$tpub = 'tpubD8eQVK4Kdxg3gHrF62jGP7dKVCoYiEB8dFSpuTawkL5YxTus5j5pf83vaKnii4bc6v2NVEy81P2gYrJczYne3QNNwMTS53p5uzDyHvnw2jm';
foreach (['mrSeAixYDXL17YZm6VEcxn9REZ6jK8DDgL', 'mqXQcixBZXWbBCtdU1Vrn2ufk3kTwMd7Gp', 'msYJDb6RrztKjdARFKW4zWuLXb8jyj7cmr'] as $i => $addr) {
    assertEquals($addr, $A::deriveAddressFromXpub($tpub, 0, $i, true), "Testnet m/0/{$i}");
}
assertThrows(fn () => $A::deriveAddressFromXpub($tpub, 0, 0, false), 'Invalid extended public key version', 'tpub is rejected in mainnet mode');
assertThrows(fn () => $A::deriveAddressFromXpub($bsvAccountXpub, 0, 0, true), 'Invalid extended public key version', 'xpub is rejected in test mode');

// Private keys and invalid keys (BIP32 test vector 5)
assertThrows(
    fn () => $A::deriveAddressFromXpub('xprv9uHRZZhk6KAJC1avXpDAp4MDc3sQKNxDiPvvkX8Br5ngLNv1TxvUxt4cV1rGL5hj6KCesnDYUhd7oWgT11eZG7XnxHrnYeSvkzY7d2bhkJ7', 0, 0),
    'Never paste an extended private key',
    'xprv private key is rejected'
);
assertThrows(
    fn () => $A::validateExtendedPublicKey('xpub661MyMwAqRbcEYS8w7XLSVeEsBXy79zSzH1J8vCdxAZningWLdN3zgtU6LBpB85b3D2yc8sfvZU521AAwdZafEz7mnzBBsz4wKY5fTtTQBm'),
    'Invalid compressed public key prefix',
    'Vector 5: pubkey version / prvkey mismatch (key byte 00) is rejected'
);
assertThrows(
    fn () => $A::validateExtendedPublicKey('xpub661MyMwAqRbcEYS8w7XLSVeEsBXy79zSzH1J8vCdxAZningWLdN3zgtU6Txnt3siSujt9RCVYsx4qHZGc62TG4McvMGcAUjeuwZdduYEvFn'),
    'Invalid compressed public key prefix',
    'Vector 5: invalid pubkey prefix 04 is rejected'
);
assertThrows(
    fn () => $A::validateExtendedPublicKey('xpub661MyMwAqRbcEYS8w7XLSVeEsBXy79zSzH1J8vCdxAZningWLdN3zgtU6N8ZMMXctdiCjxTNq964yKkwrkBJJwpzZS4HS2fxvyYUA4q2Xe4'),
    'Invalid compressed public key prefix',
    'Vector 5: invalid pubkey prefix 01 is rejected'
);
assertThrows(
    fn () => $A::validateExtendedPublicKey('xpub661MyMwAqRbcEYS8w7XLSVeEsBXy79zSzH1J8vCdxAZningWLdN3zgtU6Q5JXayek4PRsn35jii4veMimro1xefsM58PgBMrvdYre8QyULY'),
    'not on the secp256k1 curve',
    'Vector 5: off-curve public key is rejected'
);
assertThrows(
    fn () => $A::base58CheckDecode('1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNb'),
    'checksum verification failed',
    'Base58 checksum failure is detected'
);
assertEquals('1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa', $A::base58CheckEncode($A::base58CheckDecode('1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa')), 'Base58Check round trip');
assertEquals('62e907b15cbf27d5425399ebf6f0fb50ebb88f18', $A::addressToPubKeyHashHex('1A1zP1eP5QGefi2DMPTfTL5SLmv7DivfNa'), 'Hash160 of the genesis address');
