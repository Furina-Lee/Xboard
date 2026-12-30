<?php

namespace Tests\Unit\Console;

use App\Support\SqliteDatabase;
use Tests\TestCase;

final class SqliteConfigTest extends TestCase
{
    private function databasePath(string $input): string
    {
        $server = $_SERVER;
        $env = $_ENV;
        try {
            $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $input;
            return (require config_path('database.php'))['connections']['sqlite']['database'];
        } finally {
            $_SERVER = $server;
            $_ENV = $env;
        }
    }

    public function test_absolute_sqlite_paths_are_not_prefixed_with_the_project_directory(): void
    {
        $this->assertSame('/data/xboard.sqlite', $this->databasePath('/data/xboard.sqlite'));
        $this->assertSame('D:\data\xboard.sqlite', $this->databasePath('D:\data\xboard.sqlite'));
        $this->assertSame('D:/data/xboard.sqlite', $this->databasePath('D:/data/xboard.sqlite'));
        $this->assertSame(':memory:', $this->databasePath(':memory:'));
    }

    public function test_sqlite_initialization_creates_the_data_directory_and_never_truncates_a_database(): void
    {
        $dir = storage_path('framework/sqlite-qa-' . bin2hex(random_bytes(8)));
        $file = $dir . '/database.sqlite';
        try {
            $this->assertTrue(SqliteDatabase::createIfMissing($file));
            $db = new \PDO('sqlite:' . $file);
            $db->exec('CREATE TABLE notes (id INTEGER)');
            $db->exec('INSERT INTO notes VALUES (42)');
            $this->assertFalse(SqliteDatabase::createIfMissing($file));
            $this->assertSame(42, (int) $db->query('SELECT id FROM notes')->fetchColumn());
        } finally {
            unset($db);
            if (is_file($file)) {
                unlink($file);
            }
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    public function test_relative_sqlite_paths_stay_relative_to_the_project_and_existing_files_take_precedence(): void
    {
        $relative = '.docker/.data/database.sqlite';
        $this->assertSame(base_path($relative), $this->databasePath($relative));
        $this->assertSame(database_path('database.sqlite'), $this->databasePath(''));

        // Legacy installations may have configured a project-relative path with a leading slash.
        $file = tempnam(storage_path('framework'), 'xboard-legacy-');
        $this->assertNotFalse($file);
        try {
            $this->assertSame(realpath($file), realpath($this->databasePath('/storage/framework/' . basename($file))));
        } finally {
            unlink($file);
        }
    }
}
