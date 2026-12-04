<?php

namespace Manggcen\ManggdbBackup\Dumpers;

use Manggcen\ManggdbBackup\Exceptions\BackupException;
use Manggcen\ManggdbBackup\Support\DatabaseConfig;
use Manggcen\ManggdbBackup\Support\GzipWriter;
use PDO;
use Throwable;

/**
 * Dump MySQL/MariaDB dengan PHP murni (PDO), untuk server tanpa mysqldump atau dengan
 * proc_open dimatikan. Hasilnya SQL biasa yang bisa di-restore dengan `mysql` atau phpMyAdmin.
 *
 * Isi: tabel (struktur + data), view, trigger, procedure, function. Data dibaca dalam satu
 * transaksi snapshot supaya konsisten (InnoDB), tanpa mengunci tabel.
 */
class PhpMysqlDumper implements Dumper
{
    private const BINARY_TYPES = [
        'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob',
        'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring',
        'multipolygon', 'geometrycollection', 'geomcollection',
    ];

    /** Batas ukuran satu perintah INSERT, jauh di bawah max_allowed_packet bawaan (64 MB). */
    private const INSERT_BYTES = 1 << 20;

    private const INSERT_ROWS = 1000;

    public function __construct(private readonly DumpOptions $options)
    {
    }

    public function description(): string
    {
        return 'PHP (PDO) dump';
    }

    public function dump(DatabaseConfig $db, string $gzPath): void
    {
        $pdo = $this->connect($db);
        $writer = new GzipWriter($gzPath, $this->options->compressionLevel);
        $startedAt = time();

        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        $writer->write(implode("\n", [
            '-- manggdb-backup PHP dump',
            '-- Database: '.$db->database,
            '-- Server: '.$pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
            '-- Dibuat: '.gmdate('Y-m-d H:i:s').' UTC',
            '',
            'SET NAMES utf8mb4;',
            'SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0;',
            'SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0;',
            "SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO';",
            "SET @OLD_TIME_ZONE=@@TIME_ZONE, TIME_ZONE='+00:00';",
            '',
            '',
        ]));

        $objects = $this->listObjects($pdo, $db->database);
        $excluded = array_flip($this->options->excludeTables);
        $schemaOnly = array_flip($this->options->schemaOnlyTables);

        foreach ($objects['tables'] as $table) {
            if (isset($excluded[$table])) {
                continue;
            }

            $this->dumpTableStructure($pdo, $table, $writer);
            if (! isset($schemaOnly[$table])) {
                $this->dumpTableData($pdo, $db->database, $table, $writer, $startedAt);
            }
        }

        foreach ($this->sortViews($pdo, $objects['views']) as $view => $create) {
            if (isset($excluded[$view])) {
                continue;
            }
            $writer->write("DROP VIEW IF EXISTS {$this->quoteName($view)};\n{$create};\n\n");
        }

        $this->dumpTriggers($pdo, $objects['tables'], $excluded, $writer);
        $this->dumpRoutines($pdo, $db->database, $writer);

        $pdo->exec('COMMIT');

        $writer->write(implode("\n", [
            'SET TIME_ZONE=@OLD_TIME_ZONE;',
            'SET SQL_MODE=@OLD_SQL_MODE;',
            'SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS;',
            'SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS;',
            '',
            '-- Dump selesai',
            '',
        ]));
        $writer->close();
    }

    private function connect(DatabaseConfig $db): PDO
    {
        $dsn = $db->socket
            ? "mysql:unix_socket={$db->socket};dbname={$db->database};charset=utf8mb4"
            : "mysql:host={$db->host};port=".($db->port ?? 3306).";dbname={$db->database};charset=utf8mb4";

        $bufferedAttribute = class_exists(\Pdo\Mysql::class)
            ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY
            : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;

        try {
            $pdo = new PDO($dsn, $db->username, $db->password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                // Tabel besar dibaca baris per baris, tidak ditampung di memori.
                $bufferedAttribute => false,
            ]);
        } catch (Throwable $e) {
            throw new BackupException('Gagal terhubung ke database: '.$e->getMessage());
        }

        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = ''");

        return $pdo;
    }

    /** @return array{tables: list<string>, views: list<string>} */
    private function listObjects(PDO $pdo, string $database): array
    {
        $result = ['tables' => [], 'views' => []];

        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$name, $type]) {
            if ($type === 'VIEW') {
                $result['views'][] = $name;
            } elseif ($type === 'BASE TABLE') {
                $result['tables'][] = $name;
            }
        }

        return $result;
    }

    private function dumpTableStructure(PDO $pdo, string $table, GzipWriter $writer): void
    {
        $row = $this->fetchOne($pdo, 'SHOW CREATE TABLE '.$this->quoteName($table), PDO::FETCH_NUM);

        $writer->write("--\n-- Tabel {$table}\n--\n\n");
        $writer->write("DROP TABLE IF EXISTS {$this->quoteName($table)};\n{$row[1]};\n\n");
    }

    private function dumpTableData(PDO $pdo, string $database, string $table, GzipWriter $writer, int $startedAt): void
    {
        $statement = $pdo->prepare(
            'SELECT column_name, data_type, extra FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position',
        );
        $statement->execute([$database, $table]);

        $columns = [];
        $binary = [];
        $bit = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$name, $type, $extra]) {
            // Kolom generated dihitung ulang oleh MySQL, tidak boleh diisi saat INSERT.
            if (preg_match('/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', (string) $extra)) {
                continue;
            }
            $binary[] = in_array(strtolower((string) $type), self::BINARY_TYPES, true);
            $bit[] = strtolower((string) $type) === 'bit';
            $columns[] = $name;
        }

        if ($columns === []) {
            return;
        }

        $columnList = implode(', ', array_map(fn ($c) => $this->quoteName($c), $columns));
        $prefix = "INSERT INTO {$this->quoteName($table)} ({$columnList}) VALUES\n";

        // Bentuk nilai BIT berbeda antar driver/versi; sebagai angka selalu sama.
        $selectList = implode(', ', array_map(
            fn ($column, $isBit) => $isBit ? "{$this->quoteName($column)} + 0" : $this->quoteName($column),
            $columns,
            $bit,
        ));
        $rows = $pdo->query("SELECT {$selectList} FROM {$this->quoteName($table)}");
        $buffer = [];
        $bytes = 0;

        while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
            $values = [];
            foreach ($row as $i => $value) {
                $values[] = match (true) {
                    $value === null => 'NULL',
                    // BIT dibaca sebagai angka (kolom + 0) dan ditulis sebagai angka.
                    $bit[$i] => preg_match('/^\d+$/', (string) $value) ? (string) $value : '0',
                    $binary[$i] => $value === '' ? "''" : '0x'.bin2hex($value),
                    default => $pdo->quote((string) $value),
                };
            }

            $line = '('.implode(',', $values).')';
            $buffer[] = $line;
            $bytes += strlen($line);

            if ($bytes >= self::INSERT_BYTES || count($buffer) >= self::INSERT_ROWS) {
                $writer->write($prefix.implode(",\n", $buffer).";\n");
                $buffer = [];
                $bytes = 0;

                if ($this->options->timeout > 0 && time() - $startedAt > $this->options->timeout) {
                    throw new BackupException("Dump dihentikan karena melewati batas waktu {$this->options->timeout} detik.");
                }
            }
        }
        $rows->closeCursor();

        if ($buffer !== []) {
            $writer->write($prefix.implode(",\n", $buffer).";\n");
        }
        $writer->write("\n");
    }

    /**
     * View yang memakai view lain harus dibuat belakangan.
     *
     * @param  list<string>  $views
     * @return array<string, string> nama => CREATE VIEW
     */
    private function sortViews(PDO $pdo, array $views): array
    {
        $definitions = [];
        foreach ($views as $view) {
            $create = $this->fetchOne($pdo, 'SHOW CREATE VIEW '.$this->quoteName($view), PDO::FETCH_NUM)[1];
            $definitions[$view] = $this->stripDefiner($create);
        }

        $sorted = [];
        $visiting = [];
        $visit = function (string $view) use (&$visit, &$sorted, &$visiting, $definitions) {
            if (isset($sorted[$view]) || isset($visiting[$view])) {
                return;
            }
            $visiting[$view] = true;
            foreach (array_keys($definitions) as $other) {
                if ($other !== $view && str_contains($definitions[$view], $this->quoteName($other))) {
                    $visit($other);
                }
            }
            $sorted[$view] = $definitions[$view];
        };

        foreach (array_keys($definitions) as $view) {
            $visit($view);
        }

        return $sorted;
    }

    /**
     * @param  list<string>  $tables
     * @param  array<string, int>  $excluded
     */
    private function dumpTriggers(PDO $pdo, array $tables, array $excluded, GzipWriter $writer): void
    {
        $triggers = $pdo->query('SHOW TRIGGERS')->fetchAll(PDO::FETCH_ASSOC);

        foreach ($triggers as $trigger) {
            if (isset($excluded[$trigger['Table']]) || ! in_array($trigger['Table'], $tables, true)) {
                continue;
            }

            $create = $this->fetchOne($pdo, 'SHOW CREATE TRIGGER '.$this->quoteName($trigger['Trigger']), PDO::FETCH_ASSOC);
            $sql = $this->stripDefiner($create['SQL Original Statement']);

            $writer->write("DROP TRIGGER IF EXISTS {$this->quoteName($trigger['Trigger'])};\nDELIMITER ;;\n{$sql};;\nDELIMITER ;\n\n");
        }
    }

    private function dumpRoutines(PDO $pdo, string $database, GzipWriter $writer): void
    {
        foreach (['PROCEDURE', 'FUNCTION'] as $type) {
            $statement = $pdo->prepare('SELECT routine_name FROM information_schema.routines WHERE routine_schema = ? AND routine_type = ?');
            $statement->execute([$database, $type]);

            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $name) {
                try {
                    $row = $this->fetchOne($pdo, "SHOW CREATE {$type} ".$this->quoteName($name), PDO::FETCH_ASSOC);
                } catch (Throwable) {
                    // Hak akses kurang untuk membaca isi routine: lewati, tabel tetap ter-backup.
                    continue;
                }

                $create = $row['Create Procedure'] ?? $row['Create Function'] ?? null;
                if (! $create) {
                    continue;
                }

                $writer->write("DROP {$type} IF EXISTS {$this->quoteName($name)};\nDELIMITER ;;\n{$this->stripDefiner($create)};;\nDELIMITER ;\n\n");
            }
        }
    }

    /**
     * Koneksi tanpa buffer: hasil query harus ditutup sebelum query berikutnya.
     *
     * @return array<int|string, mixed>
     */
    private function fetchOne(PDO $pdo, string $sql, int $mode): array
    {
        $statement = $pdo->query($sql);
        $row = $statement->fetch($mode);
        $statement->closeCursor();

        if (! is_array($row)) {
            throw new BackupException("Query tidak menghasilkan data: {$sql}");
        }

        return $row;
    }

    /** DEFINER dibuang supaya restore tidak butuh user yang sama / hak SUPER. */
    private function stripDefiner(string $sql): string
    {
        return (string) preg_replace('/\sDEFINER\s*=\s*(`[^`]*`|\S+)@(`[^`]*`|\S+)/i', '', $sql);
    }

    private function quoteName(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
