<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class SqliteDatabase
{
    public static function path(mixed $configured): string
    {
        if (!is_string($configured) || $configured === '') {
            return database_path('database.sqlite');
        }
        if ($configured === ':memory:') {
            return $configured;
        }

        $projectPath = base_path($configured);
        // Older installs resolved even a leading slash inside the project. Never
        // switch an existing database to a different file during an upgrade.
        if (!preg_match('~^(?:[A-Za-z]:)?[/\\\\]~', $configured) || is_file($projectPath)) {
            return $projectPath;
        }

        return $configured;
    }

    public static function createIfMissing(string $file): bool
    {
        if (is_file($file)) {
            return false;
        }

        File::ensureDirectoryExists(dirname($file));
        $stream = fopen($file, 'xb');
        if ($stream === false) {
            throw new RuntimeException("无法创建 SQLite 文件 {$file}");
        }
        fclose($stream);
        return true;
    }
}
