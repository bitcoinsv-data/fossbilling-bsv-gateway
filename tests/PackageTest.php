<?php

declare(strict_types=1);

/**
 * Release ZIP: exact file list, manifest, the file name that FOSSBilling needs.
 */

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/bsv-pack-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);

$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/build-zip.php') . ' --out=' . escapeshellarg($tmp . '/out');
exec($cmd . ' 2>&1', $lines, $code);
assertEquals(0, $code, 'bin/build-zip.php succeeds');
$zipPath = $lines[0] ?? '';
$version = (string) (json_decode((string) file_get_contents($root . '/manifest.json'), true)['version'] ?? '');
assertTrue($version !== '' && is_file($zipPath) && str_ends_with($zipPath, 'bitcoinsv-' . $version . '.zip'), 'ZIP is written as bitcoinsv-<version>.zip');
assertEquals(hash_file('sha256', $zipPath), $lines[1] ?? '', 'The script prints the SHA-256');

$zip = new ZipArchive();
$zip->open($zipPath);
$names = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $names[] = $zip->getNameIndex($i);
}
assertEquals([
    'manifest.json', 'Bitcoinsv.php', 'bitcoinsv.png', 'icon.png', 'LICENSE', 'README.md', 'CHANGELOG.md',
    'module/manifest.json', 'module/Service.php', 'module/Api/Guest.php', 'module/Api/Admin.php',
], $names, 'ZIP has exactly the root files, the four module files, in order, exact case');

$manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
assertEquals('payment-gateway', $manifest['type'], 'Manifest type');
assertEquals('bitcoinsv', $manifest['id'], 'Manifest id');
assertTrue(preg_match('/^\d+\.\d+\.\d+$/', $manifest['version']) === 1, 'Manifest version is semver');
assertTrue(strlen($manifest['description']) > 0 && strlen($manifest['description']) <= 500, 'Manifest description length');
assertEquals('>=0.8.9 <0.9.0', $manifest['requires']['fossbilling'], 'Manifest requires FOSSBilling 0.8.9 to 0.8.x');
assertEquals('Apache-2.0', $manifest['license'], 'Manifest license');
assertEquals('>=8.3', $manifest['requires']['php'], 'Manifest requires PHP 8.3');
assertEquals('https://github.com/bitcoinsv-data/fossbilling-bsv-gateway', $manifest['homepage_url'], 'Manifest points homepage_url at the repository');
assertEquals('Accept Bitcoin SV (BSV) payments on FOSSBilling invoices, straight into your own wallet.', $manifest['description'], 'Directory description');
assertEquals('1.2.2', $manifest['version'], 'Version 1.2.2');
$composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);
assertEquals($manifest['description'], $composer['description'], 'composer.json carries the same description');
$moduleManifest = json_decode((string) $zip->getFromName('module/manifest.json'), true);
assertTrue($moduleManifest['id'] === 'bitcoinsv' && $moduleManifest['type'] === 'mod' && $moduleManifest['version'] === $manifest['version'], 'Module manifest: id, type mod, same version as the gateway');

// FOSSBilling takes the gateway code from the PHP file name and looks for Payment_Adapter_<code>
$php = array_values(array_filter($names, static fn (string $n): bool => str_ends_with($n, '.php') && !str_contains($n, '/')));
assertEquals(['Bitcoinsv.php'], $php, 'Exactly one PHP file at the root, named Bitcoinsv.php (the module files are in module/)');
$code = (string) $zip->getFromName('Bitcoinsv.php');
assertTrue(preg_match('/^class Payment_Adapter_Bitcoinsv\R/m', $code) === 1, 'The file declares class Payment_Adapter_Bitcoinsv');
$logo = Payment_Adapter_Bitcoinsv::getConfig()['logo']['logo'];
assertEquals('Bitcoinsv/bitcoinsv.png', $logo, 'Logo path is folder/file');
assertTrue(in_array(basename($logo), $names, true), 'The logo file is in the ZIP');

$icon = (string) $zip->getFromName('icon.png');
$size = getimagesizefromstring($icon);
assertTrue($size !== false && $size[2] === IMAGETYPE_PNG && $size[0] === 256 && $size[1] === 256, 'icon.png is a PNG of 256 x 256');
$tile = getimagesizefromstring((string) $zip->getFromName('bitcoinsv.png'));
assertTrue($tile !== false && $tile[2] === IMAGETYPE_PNG && $tile[0] === 96 && $tile[1] === 96, 'bitcoinsv.png is a PNG of 96 x 96');
assertEquals('48px', Payment_Adapter_Bitcoinsv::getConfig()['logo']['width'], 'The tile logo is shown at 48 px');

// The version of the first CHANGELOG heading is the manifest version
$changelog = (string) $zip->getFromName('CHANGELOG.md');
assertTrue(preg_match('/^## (\d+\.\d+\.\d+)( \(\d{4}-\d{2}-\d{2}\))?$/m', $changelog, $heading) === 1 && $heading[1] === $manifest['version'], 'The manifest version equals the version of the first CHANGELOG heading');

// The removed rate source appears in no shipped file
foreach ($names as $name) {
    if (!str_ends_with($name, '.png')) {
        assertTrue(stripos((string) $zip->getFromName($name), 'coinpaprika') === false, "No mention of the removed rate source in {$name}");
    }
}
$zip->close();

// A ZIP built from a folder with the old upper-case file name fails the same check
$copy = $tmp . '/old';
mkdir($copy . '/bin', 0775, true);
foreach (['manifest.json', 'bitcoinsv.png', 'icon.png', 'LICENSE', 'README.md', 'CHANGELOG.md'] as $f) {
    copy($root . '/' . $f, $copy . '/' . $f);
}
mkdir($copy . '/module/Api', 0775, true);
foreach (['manifest.json', 'Service.php', 'Api/Guest.php', 'Api/Admin.php'] as $f) {
    if (!is_dir(dirname($copy . '/module/' . $f))) {
        mkdir(dirname($copy . '/module/' . $f), 0775, true);
    }
    copy($root . '/module/' . $f, $copy . '/module/' . $f);
}
copy($root . '/bin/build-zip.php', $copy . '/bin/build-zip.php');
file_put_contents($copy . '/BitcoinSV.php', "<?php\nclass Payment_Adapter_BitcoinSV {}\n");
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($copy . '/bin/build-zip.php') . ' --out=' . escapeshellarg($copy . '/out') . ' 2>&1', $oldLines, $oldCode);
assertTrue($oldCode !== 0 && str_contains(implode("\n", $oldLines), 'Bitcoinsv.php'), 'The old upper-case file name is refused by the build script');

// A text file with Windows line endings is refused, so the ZIP always holds the tested bytes
$crlf = $tmp . '/crlf';
mkdir($crlf . '/bin', 0775, true);
foreach (['manifest.json', 'Bitcoinsv.php', 'bitcoinsv.png', 'icon.png', 'LICENSE', 'CHANGELOG.md'] as $f) {
    copy($root . '/' . $f, $crlf . '/' . $f);
}
mkdir($crlf . '/module/Api', 0775, true);
foreach (['manifest.json', 'Service.php', 'Api/Guest.php', 'Api/Admin.php'] as $f) {
    if (!is_dir(dirname($crlf . '/module/' . $f))) {
        mkdir(dirname($crlf . '/module/' . $f), 0775, true);
    }
    copy($root . '/module/' . $f, $crlf . '/module/' . $f);
}
copy($root . '/bin/build-zip.php', $crlf . '/bin/build-zip.php');
file_put_contents($crlf . '/README.md', str_replace("\n", "\r\n", (string) file_get_contents($root . '/README.md')));
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($crlf . '/bin/build-zip.php') . ' --out=' . escapeshellarg($crlf . '/out') . ' 2>&1', $crlfLines, $crlfCode);
assertTrue($crlfCode !== 0 && str_contains(implode("\n", $crlfLines), 'README.md has Windows line endings'), 'A README.md with Windows line endings is refused by the build script');

// Shipped text carries no local paths
$shipped = ['Bitcoinsv.php', 'README.md', 'CHANGELOG.md', 'manifest.json', 'composer.json', 'module/manifest.json', 'module/Service.php', 'module/Api/Guest.php', 'module/Api/Admin.php'];
foreach ($shipped as $f) {
    $text = (string) file_get_contents($root . '/' . $f);
    assertTrue(preg_match('#(?<![A-Za-z])[A-Za-z]:[\\\\/](?!/)|/Users/|AppData#', $text) !== 1, "No local path in {$f}");
}

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
}
rmdir($tmp);
