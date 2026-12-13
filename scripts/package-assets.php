<?php

declare(strict_types=1);

// Run from a clean checkout after the Vite build: php scripts/package-assets.php 1.5.3
if (PHP_SAPI !== 'cli' || ! preg_match('/^\d+\.\d+\.\d+$/D', $argv[1] ?? '')) {
    exit(1);
}

chdir(dirname(__DIR__));
$manifest = 'public/build/manifest.json';
$chunks = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
if (! isset($chunks['resources/js/management.ts'], $chunks['resources/js/app.js'])) {
    throw new RuntimeException('Missing Vite entry point.');
}

$files = array_merge(glob('public/js/*.js'), glob('public/css/*.css'));
foreach ($chunks as $chunk) {
    foreach (array_merge($chunk['imports'] ?? [], $chunk['dynamicImports'] ?? []) as $dependency) {
        if (! isset($chunks[$dependency])) {
            throw new RuntimeException("Unresolved Vite import: $dependency");
        }
    }
    foreach (array_merge([$chunk['file']], $chunk['css'] ?? [], $chunk['assets'] ?? []) as $asset) {
        if (! preg_match('~^assets/[\w.-]+\.(js|css|png|svg|woff2?)$~D', $asset)) {
            throw new RuntimeException("Unexpected Vite asset: $asset");
        }
        $files[] = 'public/build/'.$asset;
    }
}

$files = array_unique([...$files, $manifest]);
foreach ($files as $file) {
    if (realpath($file) !== getcwd().'/'.$file || ! is_file($file) || ! is_readable($file) || ! filesize($file)) {
        throw new RuntimeException("Missing or invalid asset: $file");
    }
}

$output = "buildino-v{$argv[1]}.zip";
$zip = new ZipArchive;
if ($zip->open($output, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    throw new RuntimeException("Cannot create $output without overwriting an existing file.");
}
foreach ($files as $file) {
    // Explicit Unix regular-file mode survives extraction by cPanel under a different web user.
    if (! $zip->addFile($file, $file) || ! $zip->setExternalAttributesName($file, ZipArchive::OPSYS_UNIX, 0100644 << 16)) {
        $zip->unchangeAll();
        throw new RuntimeException("Failed to package $file");
    }
}
if (! $zip->close()) {
    throw new RuntimeException("Failed to save $output");
}
echo $output.' ('.count($files)." files)\n";
