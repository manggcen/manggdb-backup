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

    /** Kolom yang nilainya bisa puluhan MB atau lebih. */
    private const LONG_TYPES = ['blob', 'mediumblob', 'longblob', 'text', 'mediumtext', 'longtext'];

    /** Nilai BLOB/TEXT di atas ini dibaca per potongan sebesar ini. */
    private const LONG_VALUE_BYTES = 1 << 22;

    public function __construct(private readonly DumpOptions $options)
    {
    }

    public function description(): string
    {
        return 'PHP (PDO) dump';
    }

    /** @var list<string> */
    private array $notes = [];

    public function notes(): array
    {
        return $this->notes;
    }

    public function dump(DatabaseConfig $db, string $gzPath): void
    {
        $this->notes = [];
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

        // Sebelum tabel: kolom bisa memakai DEFAULT NEXTVAL(sequence).
        foreach ($objects['sequences'] as $sequence) {
            if (! isset($excluded[$sequence])) {
                $this->dumpSequence($pdo, $sequence, $writer);
            }
        }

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
        $this->dumpEvents($pdo, $writer);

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

    /** @return array{tables: list<string>, views: list<string>, sequences: list<string>} */
    private function listObjects(PDO $pdo, string $database): array
    {
        $result = ['tables' => [], 'views' => [], 'sequences' => []];

        foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$name, $type]) {
            if ($type === 'VIEW') {
                $result['views'][] = $name;
            } elseif ($type === 'BASE TABLE') {
                $result['tables'][] = $name;
            } elseif ($type === 'SEQUENCE') {
                $result['sequences'][] = $name;
            }
        }

        return $result;
    }

    /** SEQUENCE MariaDB beserta posisinya, sama seperti mariadb-dump. */
    private function dumpSequence(PDO $pdo, string $sequence, GzipWriter $writer): void
    {
        $name = $this->quoteName($sequence);
        $create = $this->fetchOne($pdo, "SHOW CREATE SEQUENCE {$name}", PDO::FETCH_NUM)[1];
        $next = $this->fetchOne($pdo, "SELECT next_not_cached_value FROM {$name}", PDO::FETCH_NUM)[0];

        $writer->write("DROP SEQUENCE IF EXISTS {$name};\n{$create};\nDO SETVAL({$name}, ".(int) $next.", 0);\n\n");
    }

    private function dumpEvents(PDO $pdo, GzipWriter $writer): void
    {
        try {
            $events = $pdo->query('SHOW EVENTS')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            $this->notes[] = 'EVENT tidak ikut dibackup karena user database tidak punya hak EVENT.';

            return;
        }

        foreach ($events as $event) {
            $row = $this->fetchOne($pdo, 'SHOW CREATE EVENT '.$this->quoteName((string) $event['Name']), PDO::FETCH_ASSOC);
            $create = $row['Create Event'] ?? null;
            if (! $create) {
                continue;
            }

            // Jadwal EVENT ditulis dalam zona waktu EVENT itu sendiri.
            $zone = $this->quoteValue($pdo, (string) ($row['time_zone'] ?? 'SYSTEM'));
            $writer->write("DROP EVENT IF EXISTS {$this->quoteName((string) $event['Name'])};\nSET @manggdb_tz = @@time_zone, time_zone = {$zone};\nDELIMITER ;;\n{$this->stripDefiner($create)};;\nDELIMITER ;\nSET time_zone = @manggdb_tz;\n\n");
        }
    }

    private function quoteValue(PDO $pdo, string $value): string
    {
        return (string) $pdo->quote($value);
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
        $long = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$name, $type, $extra]) {
            // Kolom generated dihitung ulang oleh MySQL, tidak boleh diisi saat INSERT.
            if (preg_match('/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', (string) $extra)) {
                continue;
            }
            $type = strtolower((string) $type);
            $binary[] = in_array($type, self::BINARY_TYPES, true);
            $bit[] = $type === 'bit';
            $long[] = in_array($type, self::LONG_TYPES, true);
            $columns[] = $name;
        }

        if ($columns === []) {
            return;
        }

        $columnList = implode(', ', array_map(fn ($c) => $this->quoteName($c), $columns));
        $prefix = "INSERT INTO {$this->quoteName($table)} ({$columnList}) VALUES\n";

        // Nilai BLOB/TEXT di atas LONG_VALUE_BYTES tidak dibaca utuh: barisnya dicatat lewat
        // primary key, lalu ditulis belakangan per potongan. Tanpa primary key, dibaca utuh.
        $key = in_array(true, $long, true) ? $this->primaryKeyPositions($pdo, $table, $columns) : [];
        $chunked = $key === [] ? [] : array_keys(array_filter($long));

        $rows = $pdo->query("SELECT {$this->selectList($columns, $bit, $chunked)} FROM {$this->quoteName($table)}");
        $buffer = [];
        $bytes = 0;
        $deferred = [];

        while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
            if ($chunked !== []) {
                $flags = array_splice($row, count($columns));
                if (in_array('1', array_map('strval', $flags), true)) {
                    $deferred[] = array_map(fn ($i) => $row[$i], $key);

                    continue;
                }
            }

            $rowBytes = 0;
            foreach ($row as $value) {
                $rowBytes += $value === null ? 4 : strlen((string) $value);
            }

            // Baris besar ditulis langsung per potongan. Kalau dirangkai dulu jadi satu
            // string, memori bisa 7x ukuran datanya dan melewati memory_limit.
            if ($rowBytes >= self::INSERT_BYTES) {
                if ($buffer !== []) {
                    $writer->write($prefix.implode(",\n", $buffer).";\n");
                    $buffer = [];
                    $bytes = 0;
                }
                $this->writeLargeRow($pdo, $prefix, $row, $binary, $bit, $writer);
                unset($row);
                $this->checkTimeout($startedAt);

                continue;
            }

            $values = [];
            foreach ($row as $i => $value) {
                $values[] = $this->formatValue($pdo, $value, $binary[$i], $bit[$i]);
            }

            $line = '('.implode(',', $values).')';
            $buffer[] = $line;
            $bytes += strlen($line);

            if ($bytes >= self::INSERT_BYTES || count($buffer) >= self::INSERT_ROWS) {
                $writer->write($prefix.implode(",\n", $buffer).";\n");
                $buffer = [];
                $bytes = 0;
                $this->checkTimeout($startedAt);
            }
        }
        $rows->closeCursor();

        if ($buffer !== []) {
            $writer->write($prefix.implode(",\n", $buffer).";\n");
        }

        foreach ($deferred as $keyValues) {
            $this->writeChunkedRow($pdo, $table, $prefix, $columns, $binary, $bit, $chunked, $key, $keyValues, $writer, $startedAt);
        }
        $writer->write("\n");
    }

    /**
     * @param  list<string>  $columns
     * @param  list<bool>  $bit
     * @param  list<int>  $chunked  posisi kolom BLOB/TEXT yang boleh dibaca per potongan
     */
    private function selectList(array $columns, array $bit, array $chunked): string
    {
        $select = [];
        foreach ($columns as $i => $column) {
            $name = $this->quoteName($column);
            $select[] = match (true) {
                // Bentuk nilai BIT berbeda antar driver/versi; sebagai angka selalu sama.
                $bit[$i] => "{$name} + 0",
                in_array($i, $chunked, true) => "IF(LENGTH({$name}) > ".self::LONG_VALUE_BYTES.", NULL, {$name})",
                default => $name,
            };
        }
        foreach ($chunked as $i) {
            $select[] = 'LENGTH('.$this->quoteName($columns[$i]).') > '.self::LONG_VALUE_BYTES;
        }

        return implode(', ', $select);
    }

    /**
     * Posisi kolom primary key di $columns, atau [] bila tabel tidak punya primary key yang
     * semua kolomnya ikut di-dump.
     *
     * @param  list<string>  $columns
     * @return list<int>
     */
    private function primaryKeyPositions(PDO $pdo, string $table, array $columns): array
    {
        $keys = $pdo->query('SHOW KEYS FROM '.$this->quoteName($table)." WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
        usort($keys, fn ($a, $b) => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);

        $positions = [];
        foreach ($keys as $key) {
            $position = array_search($key['Column_name'], $columns, true);
            if ($position === false) {
                return [];
            }
            $positions[] = $position;
        }

        return $positions;
    }

    /**
     * Tulis satu baris yang punya nilai BLOB/TEXT besar. Nilai besar dibaca dengan SUBSTRING per
     * LONG_VALUE_BYTES di transaksi yang sama, jadi memori tidak bergantung pada ukuran nilai.
     *
     * @param  list<string>  $columns
     * @param  list<bool>  $binary
     * @param  list<bool>  $bit
     * @param  list<int>  $chunked
     * @param  list<int>  $key
     * @param  list<mixed>  $keyValues
     */
    private function writeChunkedRow(PDO $pdo, string $table, string $prefix, array $columns, array $binary, array $bit, array $chunked, array $key, array $keyValues, GzipWriter $writer, int $startedAt): void
    {
        $quotedTable = $this->quoteName($table);
        $where = implode(' AND ', array_map(fn ($i) => $this->quoteName($columns[$i]).' <=> ?', $key));

        $statement = $pdo->prepare("SELECT {$this->selectList($columns, $bit, $chunked)} FROM {$quotedTable} WHERE {$where}");
        $statement->execute($keyValues);
        $row = $statement->fetch(PDO::FETCH_NUM);
        $statement->closeCursor();
        if ($row === false) {
            return;
        }
        $flags = array_combine($chunked, array_splice($row, count($columns)));

        $writer->write($prefix.'(');
        foreach ($row as $i => $value) {
            if ($i > 0) {
                $writer->write(',');
            }
            if ((string) ($flags[$i] ?? '0') !== '1') {
                $writer->write($this->formatValue($pdo, $value, $binary[$i], $bit[$i]));

                continue;
            }

            // SUBSTRING menghitung byte untuk BLOB dan karakter untuk TEXT; potongan TEXT
            // ditulis sebagai string berdampingan ('a' 'b'), yang oleh MySQL digabung jadi satu.
            $part = $pdo->prepare('SELECT SUBSTRING('.$this->quoteName($columns[$i]).', ?, '.self::LONG_VALUE_BYTES.") FROM {$quotedTable} WHERE {$where}");
            $writer->write($binary[$i] ? '0x' : '');
            for ($offset = 1, $first = true; ; $offset += self::LONG_VALUE_BYTES, $first = false) {
                $part->execute([$offset, ...$keyValues]);
                $chunk = $part->fetchColumn();
                $part->closeCursor();
                if (! is_string($chunk) || $chunk === '') {
                    break;
                }
                $writer->write($binary[$i] ? bin2hex($chunk) : ($first ? '' : ' ').$pdo->quote($chunk));
                unset($chunk);
                $this->checkTimeout($startedAt);
            }
        }
        $writer->write(");\n");
    }

    private function formatValue(PDO $pdo, mixed $value, bool $binary, bool $bit): string
    {
        return match (true) {
            $value === null => 'NULL',
            // BIT dibaca sebagai angka (kolom + 0) dan ditulis sebagai angka.
            $bit => preg_match('/^\d+$/', (string) $value) ? (string) $value : '0',
            $binary => $value === '' ? "''" : '0x'.bin2hex($value),
            default => $pdo->quote((string) $value),
        };
    }

    /**
     * @param  list<mixed>  $row
     * @param  list<bool>  $binary
     * @param  list<bool>  $bit
     */
    private function writeLargeRow(PDO $pdo, string $prefix, array $row, array $binary, array $bit, GzipWriter $writer): void
    {
        $writer->write($prefix.'(');
        foreach ($row as $i => $value) {
            if ($i > 0) {
                $writer->write(',');
            }
            if ($binary[$i] && is_string($value) && strlen($value) > self::INSERT_BYTES) {
                $writer->write('0x');
                for ($offset = 0, $length = strlen($value); $offset < $length; $offset += self::INSERT_BYTES) {
                    $writer->write(bin2hex(substr($value, $offset, self::INSERT_BYTES)));
                }
            } else {
                $writer->write($this->formatValue($pdo, $value, $binary[$i], $bit[$i]));
            }
            $row[$i] = null;
        }
        $writer->write(");\n");
    }

    private function checkTimeout(int $startedAt): void
    {
        if ($this->options->timeout > 0 && time() - $startedAt > $this->options->timeout) {
            throw new BackupException("Dump dihentikan karena melewati batas waktu {$this->options->timeout} detik.");
        }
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
