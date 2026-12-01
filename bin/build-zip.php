<?php

declare(strict_types=1);

/**
 * Builds the release ZIP for the FOSSBilling extension directory.
 *
 * Usage: php bin/build-zip.php [--out=<dir>]
 *
 * The ZIP root is the adapter folder: the gateway, its icons, the documents and the
 * companion module in module/. Run it from any folder.
 */

const FILES = [
    'manifest.json', 'Bitcoinsv.php', 'bitcoinsv.png', 'icon.png', 'LICENSE', 'README.md', 'CHANGELOG.md',
    'module/manifest.json', 'module/Service.php', 'module/Api/Guest.php', 'module/Api/Admin.php',
];

function fail(string $message): never
{
    fwrite(STDERR, 'Error: ' . $message . "\n");
    exit(1);
}

$root = dirname(__DIR__);
$out = $root . '/dist';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $out = rtrim(substr($arg, 6), '/\\');
    } else {
        fail('Unknown option ' . $arg);
    }
}

// File names are compared with scandir() so that the check is case-sensitive on every system.
foreach (FILES as $name) {
    $dir = dirname($name) === '.' ? '' : '/' . dirname($name);
    if (!in_array(basename($name), scandir($root . $dir) ?: [], true)) {
        fail('Missing file (names are case-sensitive): ' . $name);
    }
}

$manifest = json_decode((string) file_get_contents($root . '/manifest.json'), true);
if (!is_array($manifest)) {
    fail('manifest.json is not valid JSON.');
}
if (($manifest['type'] ?? null) !== 'payment-gateway' || ($manifest['id'] ?? null) !== 'bitcoinsv') {
    fail('manifest.json needs type payment-gateway and id bitcoinsv.');
}
if (preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(-[0-9A-Za-z.-]+)?(\+[0-9A-Za-z.-]+)?$/', (string) ($manifest['version'] ?? '')) !== 1) {
    fail('manifest.json version is not a semantic version.');
}
if (strlen((string) ($manifest['description'] ?? '')) < 1 || strlen((string) $manifest['description']) > 500) {
    fail('manifest.json description must be 1 to 500 characters.');
}
if (!isset($manifest['requires']['fossbilling']) || !is_string($manifest['requires']['fossbilling'])) {
    fail('manifest.json needs requires.fossbilling.');
}
if (!isset($manifest['requires']['php']) || !is_string($manifest['requires']['php'])) {
    fail('manifest.json needs requires.php.');
}
if (!isset($manifest['homepage_url']) || preg_match('#^https://#', (string) $manifest['homepage_url']) !== 1) {
    fail('manifest.json needs homepage_url.');
}
$moduleManifest = json_decode((string) file_get_contents($root . '/module/manifest.json'), true);
if (!is_array($moduleManifest) || ($moduleManifest['id'] ?? null) !== 'bitcoinsv' || ($moduleManifest['type'] ?? null) !== 'mod') {
    fail('module/manifest.json needs type mod and id bitcoinsv.');
}
if (($moduleManifest['version'] ?? null) !== $manifest['version']) {
    fail('module/manifest.json version must equal the version in manifest.json.');
}

foreach (FILES as $name) {
    if (!str_ends_with($name, '.png') && str_contains((string) file_get_contents($root . '/' . $name), "\r\n")) {
        fail($name . ' has Windows line endings. Check out the files with LF line endings.');
    }
}

$size = @getimagesize($root . '/icon.png');
if ($size === false || $size[2] !== IMAGETYPE_PNG || $size[0] !== 256 || $size[1] !== 256) {
    fail('icon.png must be a PNG of 256 x 256 pixels.');
}
$logoSize = @getimagesize($root . '/bitcoinsv.png');
if ($logoSize === false || $logoSize[2] !== IMAGETYPE_PNG || $logoSize[0] !== 96 || $logoSize[1] !== 96) {
    fail('bitcoinsv.png must be a PNG of 96 x 96 pixels.');
}
if (!str_contains((string) file_get_contents($root . '/Bitcoinsv.php'), 'class Payment_Adapter_Bitcoinsv')) {
    fail('Bitcoinsv.php must declare class Payment_Adapter_Bitcoinsv.');
}

if (!is_dir($out) && !mkdir($out, 0775, true) && !is_dir($out)) {
    fail('Cannot create ' . $out);
}
$zipPath = $out . '/bitcoinsv-' . $manifest['version'] . '.zip';
if (is_file($zipPath)) {
    unlink($zipPath);
}

$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
    fail('Cannot write ' . $zipPath);
}
foreach (FILES as $name) {
    $zip->addFile($root . '/' . $name, $name);
    $zip->setCompressionName($name, ZipArchive::CM_DEFLATE);
    $zip->setMtimeName($name, gmmktime(0, 0, 0, 1, 1, 2026));
    $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16);
}
if (!$zip->close()) {
    fail('Cannot finish ' . $zipPath);
}

echo $zipPath . "\n" . hash_file('sha256', $zipPath) . "\n";
