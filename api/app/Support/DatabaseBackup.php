<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whole-database backup as gzipped SQL, written and read by the app itself (no mysqldump in the
 * containers). One statement per line: CREATE TABLE has its newlines folded, and quoted values
 * have theirs escaped by PDO::quote, so a restore can read the file line by line. Only files
 * that start with HEADER are restored.
 */
final class DatabaseBackup
{
    public const HEADER = '-- Pharmacy database backup';

    private const CHUNK = 500;

    /** Folder for backups kept on the server (safety copies made before a restore). */
    public static function dir(): string
    {
        $dir = storage_path('app/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0750, true);
        }

        return $dir;
    }

    /** Writes the whole database to `$path` (.sql.gz). */
    public static function dump(string $path): void
    {
        @set_time_limit(0);
        $pdo = DB::connection()->getPdo();
        $gz = gzopen($path, 'wb6') ?: throw new \RuntimeException('Cannot write the backup file.');
        $w = fn (string $line) => gzwrite($gz, $line."\n");

        $w(self::HEADER.' · '.now()->format('Y-m-d H:i:s').' · '.config('database.connections.mysql.database'));
        $w('SET NAMES utf8mb4;');
        $w('SET FOREIGN_KEY_CHECKS=0;');
        $w("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';");
        foreach (self::tables() as $table) {
            $create = (array) DB::selectOne("SHOW CREATE TABLE `{$table}`");
            $w("DROP TABLE IF EXISTS `{$table}`;");
            $w(preg_replace('/\s*\R\s*/', ' ', $create['Create Table']).';');
            $columns = null;
            $rowsOf = Schema::hasColumn($table, 'id') ? DB::table($table)->lazyById(self::CHUNK) : DB::table($table)->orderByRaw('1')->lazy(self::CHUNK);
            foreach ($rowsOf->chunk(self::CHUNK) as $rows) {
                $values = [];
                foreach ($rows as $row) {
                    $row = (array) $row;
                    $columns ??= '(`'.implode('`, `', array_keys($row)).'`)';
                    $values[] = '('.implode(', ', array_map(fn ($v) => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : $pdo->quote((string) $v)), $row)).')';
                }
                $w("INSERT INTO `{$table}` {$columns} VALUES ".implode(', ', $values).';');
            }
        }
        $w('SET FOREIGN_KEY_CHECKS=1;');
        $w('-- end of backup');
        gzclose($gz);
    }

    /**
     * Replaces the whole database with the backup at `$path`. Checks the file first (header and
     * end mark), so a wrong or cut-off file is refused before anything is touched.
     */
    public static function restore(string $path): void
    {
        @set_time_limit(0);
        self::check($path);
        $gz = gzopen($path, 'rb');
        // Tables the backup doesn't have (newer than it) are dropped too; migrations re-create them.
        DB::unprepared('SET FOREIGN_KEY_CHECKS=0;');
        foreach (self::tables() as $table) {
            DB::unprepared("DROP TABLE IF EXISTS `{$table}`;");
        }
        while (($line = gzgets($gz)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '' || str_starts_with($line, '--')) {
                continue;
            }
            DB::unprepared($line);
        }
        gzclose($gz);
        DB::unprepared('SET FOREIGN_KEY_CHECKS=1;');
    }

    /** A backup made by this app, complete to the end. */
    public static function check(string $path): void
    {
        $gz = @gzopen($path, 'rb');
        $first = $gz ? gzgets($gz) : false;
        if ($first === false || ! str_starts_with($first, self::HEADER)) {
            $gz && gzclose($gz);
            throw new BusinessRuleException('This is not a backup made by this app (download one from Backup & restore).');
        }
        $last = '';
        while (($line = gzgets($gz)) !== false) {
            if (trim($line) !== '') {
                $last = trim($line);
            }
        }
        gzclose($gz);
        if ($last !== '-- end of backup') {
            throw new BusinessRuleException('The backup file is incomplete (cut off while downloading or copying).');
        }
    }

    /** @return string[] */
    private static function tables(): array
    {
        return array_map(fn ($t) => $t['name'], array_filter(Schema::getTables(), fn ($t) => ($t['schema'] ?? null) === null || $t['schema'] === DB::getDatabaseName()));
    }
}
