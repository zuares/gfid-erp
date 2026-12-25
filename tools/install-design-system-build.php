<?php

// Run from the Laravel project root with a privately staged Vite build directory.
if (PHP_SAPI !== 'cli' || !isset($argv[1])) {
    fwrite(STDERR, "Usage: php tools/install-design-system-build.php /path/to/staged-build\n");
    exit(1);
}

$source = rtrim($argv[1], '/');
$destination = 'public/build';
$entry = 'resources/js/design-system.jsx';

try {
    $incoming = json_decode(file_get_contents("$source/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
    $original = file_get_contents("$destination/manifest.json");
    $manifest = json_decode($original, true, 512, JSON_THROW_ON_ERROR);
    if (!isset($incoming[$entry]['file'], $manifest['resources/js/app.js'])) {
        throw new RuntimeException('Required manifest entries are missing.');
    }

    $pending = [$entry];
    $chunks = [];
    $files = [];
    while ($pending) {
        $key = array_pop($pending);
        if (isset($chunks[$key])) {
            continue;
        }
        $chunk = $incoming[$key] ?? throw new RuntimeException("Missing dependency: $key");
        if ($key !== $entry && isset($manifest[$key]) && $manifest[$key] !== $chunk) {
            throw new RuntimeException("Shared manifest entry differs: $key. Deploy the full build instead.");
        }
        $chunks[$key] = $chunk;
        foreach (array_merge([$chunk['file']], $chunk['css'] ?? [], $chunk['assets'] ?? []) as $file) {
            if (!preg_match('~^assets/[a-zA-Z0-9_.-]+$~D', $file) || !is_file("$source/$file")) {
                throw new RuntimeException("Invalid or missing asset: $file");
            }
            if (is_file("$destination/$file") && hash_file('sha256', "$source/$file") !== hash_file('sha256', "$destination/$file")) {
                throw new RuntimeException("Asset collision: $file");
            }
            $files[$file] = true;
        }
        array_push($pending, ...($chunk['imports'] ?? []), ...($chunk['dynamicImports'] ?? []));
    }

    $backupDir = 'storage/app/design-system-deploy-backups';
    if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true)) {
        throw new RuntimeException('Cannot create backup directory.');
    }
    $backup = $backupDir.'/manifest-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4)).'.json';
    if (file_put_contents($backup, $original, LOCK_EX) === false) {
        throw new RuntimeException('Cannot back up manifest.');
    }

    foreach (array_keys($files) as $file) {
        if (is_file("$destination/$file")) {
            continue;
        }
        $temp = tempnam(dirname("$destination/$file"), '.ds-');
        if (!$temp || !copy("$source/$file", $temp) || !chmod($temp, 0644) || !rename($temp, "$destination/$file")) {
            throw new RuntimeException("Cannot install asset: $file");
        }
    }

    $updated = json_encode(array_replace($manifest, $chunks), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    $temp = tempnam($destination, '.manifest-');
    if (!$temp || file_put_contents($temp, $updated, LOCK_EX) === false || !chmod($temp, fileperms("$destination/manifest.json") & 0777)) {
        throw new RuntimeException('Cannot prepare manifest.');
    }
    if (file_get_contents("$destination/manifest.json") !== $original) {
        unlink($temp);
        throw new RuntimeException('Manifest changed concurrently; retry after deployment completes.');
    }
    if (!rename($temp, "$destination/manifest.json")) {
        throw new RuntimeException('Cannot replace manifest.');
    }
    echo "Design system installed. Manifest backup: $backup\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
