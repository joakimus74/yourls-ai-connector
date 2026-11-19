<?php

declare(strict_types=1);

if (!defined('YOURLS_ABSPATH') && !defined('AIC_TESTING')) {
    http_response_code(403);
    exit;
}

/**
 * Extract a plugin archive into an empty directory.
 * Rejects path traversal, absolute paths, symlinks, and zip bombs.
 *
 * @return array{ok: bool, error: string}
 */
function aic_extract_zip_to(string $zipPath, string $dest): array
{
    if (!class_exists('ZipArchive')) {
        return ['ok' => false, 'error' => 'The PHP zip extension is not installed, so archives cannot be extracted.'];
    }
    $destReal = realpath($dest);
    if ($destReal === false || !is_dir($destReal) || !is_writable($destReal)) {
        return ['ok' => false, 'error' => 'The extraction directory is not writable.'];
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        return ['ok' => false, 'error' => 'The archive could not be opened.'];
    }

    $names = [];
    $total = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        $stat = $zip->statIndex($i);
        $opsys = 0;
        $attr = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attr)) {
            $type = ($attr >> 16) & 0xF000;
            if ($type === 0xA000) {
                $zip->close();

                return ['ok' => false, 'error' => 'The archive contains a symlink, which is not allowed.'];
            }
        }
        if (!str_ends_with($name, '/')) {
            $size = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
            if ($size < 0 || $size > AIC_MAX_DOWNLOAD_BYTES) {
                $zip->close();

                return ['ok' => false, 'error' => 'A file in the archive is too large.'];
            }
            $total += $size;
            if ($total > AIC_MAX_UNCOMPRESSED_BYTES) {
                $zip->close();

                return ['ok' => false, 'error' => 'The archive expands to more than 20 MB.'];
            }
        }
        $names[] = $name;
    }

    $plan = aic_zip_plan($names);
    if (!$plan['ok']) {
        $zip->close();

        return ['ok' => false, 'error' => $plan['error']];
    }

    $written = 0;
    foreach ($plan['files'] as $name) {
        $relative = $plan['prefix'] !== '' ? substr($name, strlen($plan['prefix'])) : $name;
        if ($relative === '' || !aic_zip_entry_safe($relative)) {
            $zip->close();
            aic_rrmdir($destReal, dirname($destReal));

            return ['ok' => false, 'error' => 'The archive contains an unsafe path.'];
        }
        $target = $destReal . '/' . $relative;
        $parent = dirname($target);
        if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
            $zip->close();

            return ['ok' => false, 'error' => 'Could not create a directory for the plugin.'];
        }
        $parentReal = realpath($parent);
        if ($parentReal === false || !aic_path_is_inside($destReal, $parentReal)) {
            $zip->close();
            aic_rrmdir($destReal, dirname($destReal));

            return ['ok' => false, 'error' => 'The archive tried to write outside the plugin directory.'];
        }
        $index = $zip->locateName($name);
        $contents = $index === false ? false : $zip->getFromIndex($index);
        if (!is_string($contents)) {
            $zip->close();

            return ['ok' => false, 'error' => 'A file in the archive could not be read.'];
        }
        $written += strlen($contents);
        if ($written > AIC_MAX_UNCOMPRESSED_BYTES) {
            $zip->close();
            aic_rrmdir($destReal, dirname($destReal));

            return ['ok' => false, 'error' => 'The archive expands to more than 20 MB.'];
        }
        if (file_put_contents($target, $contents) === false) {
            $zip->close();

            return ['ok' => false, 'error' => 'Could not write a plugin file.'];
        }
        @chmod($target, 0644);
    }
    $zip->close();

    if (!is_file($destReal . '/plugin.php') || !aic_looks_like_plugin($destReal . '/plugin.php')) {
        aic_rrmdir($destReal, dirname($destReal));

        return ['ok' => false, 'error' => 'plugin.php is missing a Plugin Name header.'];
    }

    return ['ok' => true, 'error' => ''];
}

function aic_looks_like_plugin(string $file): bool
{
    $data = @file_get_contents($file, false, null, 0, 8192);
    if (!is_string($data)) {
        return false;
    }

    return (bool) preg_match('/Plugin Name\s*:/i', $data);
}

function aic_rrmdir(string $dir, string $mustBeInside): bool
{
    if (!is_dir($dir)) {
        return false;
    }
    $real = realpath($dir);
    $root = realpath($mustBeInside);
    if ($real === false || $root === false || $real === $root || !aic_path_is_inside($root, $real)) {
        return false;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $path = $item->getPathname();
        if ($item->isLink() || !$item->isDir()) {
            @unlink($path);
        } else {
            @rmdir($path);
        }
    }
    @rmdir($real);

    return true;
}

function aic_move_dir(string $from, string $to): bool
{
    if (@rename($from, $to)) {
        return is_dir($to);
    }
    if (!aic_copy_dir($from, $to)) {
        return false;
    }
    aic_rrmdir($from, dirname($from));

    return is_dir($to);
}

function aic_copy_dir(string $from, string $to): bool
{
    if (!is_dir($to) && !mkdir($to, 0755, true) && !is_dir($to)) {
        return false;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $target = $to . '/' . $iterator->getSubPathname();
        if ($item->isDir()) {
            if (!is_dir($target) && !mkdir($target, 0755, true) && !is_dir($target)) {
                return false;
            }
            continue;
        }
        if (!copy($item->getPathname(), $target)) {
            return false;
        }
    }

    return true;
}

function aic_plugin_root(): string
{
    if (defined('YOURLS_PLUGINDIR')) {
        $root = realpath(YOURLS_PLUGINDIR);
        if (is_string($root)) {
            return $root;
        }
    }

    return '';
}

function aic_folder_path(string $folder): ?string
{
    $folder = aic_sanitize_folder($folder);
    $root = aic_plugin_root();
    if ($folder === null || $root === '') {
        return null;
    }
    $path = $root . '/' . $folder;
    $real = realpath($path);
    if ($real === false) {
        return $path;
    }
    if (!aic_path_is_inside($root, $real)) {
        return null;
    }

    return $real;
}
