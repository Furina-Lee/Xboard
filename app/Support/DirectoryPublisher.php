<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

final class DirectoryPublisher
{
    public static function remove(string $path, string $message): void
    {
        // The filesystem driver may return true even if some files could not be removed.
        $removed = File::deleteDirectory($path);
        clearstatcache(true, $path);
        if (!$removed || File::exists($path)) {
            throw new \RuntimeException($message);
        }
    }

    /** Stage next to the destination so a failed copy never replaces the working directory. */
    public static function replace(string $source, string $target, string $entry, string $kind, ?callable $finish = null): void
    {
        $prefix = dirname($target) . '/.xb-' . bin2hex(random_bytes(12));
        $stage = $prefix . '-stage';
        $backup = $prefix . '-previous';
        $moved = $installed = false;
        try {
            if (!File::copyDirectory($source, $stage) || !File::isFile($stage . '/' . $entry)) {
                throw new \RuntimeException("Failed to copy {$kind} files");
            }
            if (File::isDirectory($target)) {
                if (!File::moveDirectory($target, $backup)) {
                    throw new \RuntimeException("Failed to back up the current {$kind}");
                }
                $moved = true;
            }
            if (!File::moveDirectory($stage, $target)) {
                throw new \RuntimeException("Failed to publish {$kind} files");
            }
            $installed = true;
            if ($finish) {
                $finish();
            }
        } catch (\Throwable $e) {
            if (($installed && !File::moveDirectory($target, $stage))
                || ($moved && !File::moveDirectory($backup, $target))) {
                Log::error(ucfirst($kind) . ' rollback requires manual recovery', ['target' => $target, 'backup' => $backup]);
            }
            throw $e;
        } finally {
            if (File::isDirectory($stage)) {
                File::deleteDirectory($stage);
            }
        }
        if ($moved) {
            File::deleteDirectory($backup);
        }
    }
}
