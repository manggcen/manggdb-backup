<?php

namespace Manggcen\ManggdbBackup\Support;

/**
 * Buang `DEFINER=user@host` dari aliran SQL MySQL/MariaDB, per baris. Tanpa ini restore view,
 * trigger, procedure, dan event butuh user yang sama atau hak SUPER (error 1227 di hosting).
 *
 * Hanya baris DDL yang disaring: diawali `CREATE` atau komentar versi `/*!` (bentuk tulisan
 * mysqldump, mariadb-dump, dan dump PHP). Baris data (`INSERT INTO ...` dari mysqldump, `(...)`
 * dari dump PHP) tidak pernah diubah, dan diteruskan tanpa ditampung karena satu baris bisa
 * berisi BLOB ratusan MB.
 */
final class DefinerFilter
{
    private const PATTERN = '/\sDEFINER\s*=\s*(`[^`]*`|\'[^\']*\'|[^\s@]+)@(`[^`]*`|\'[^\']*\'|[^\s*]+)/i';


    /** Baris bukan data yang lebih panjang dari ini diteruskan tanpa disaring. */
    private const MAX_LINE = 1048576;

    private string $buffer = '';

    /** Sedang meneruskan sisa baris data sampai ketemu akhir baris. */
    private bool $passThrough = false;

    public static function line(string $line): string
    {
        $ddl = str_starts_with($line, '/*!') || strncasecmp($line, 'CREATE ', 7) === 0;
        if (! $ddl || stripos($line, 'DEFINER') === false) {
            return $line;
        }

        return (string) preg_replace(self::PATTERN, '', $line);
    }

    public function push(string $chunk): string
    {
        $out = '';

        while ($chunk !== '') {
            if ($this->passThrough) {
                $end = strpos($chunk, "\n");
                if ($end === false) {
                    return $out.$chunk;
                }
                $out .= substr($chunk, 0, $end + 1);
                $chunk = substr($chunk, $end + 1);
                $this->passThrough = false;

                continue;
            }

            $end = strpos($chunk, "\n");
            if ($end === false) {
                $this->buffer .= $chunk;
                $chunk = '';
            } else {
                $out .= self::line($this->buffer.substr($chunk, 0, $end))."\n";
                $this->buffer = '';
                $chunk = substr($chunk, $end + 1);

                continue;
            }

            // Baris belum selesai: baris data atau baris yang sangat panjang langsung diteruskan.
            if ($this->isData($this->buffer) || strlen($this->buffer) > self::MAX_LINE) {
                $out .= self::line($this->buffer);
                $this->buffer = '';
                $this->passThrough = true;
            }
        }

        return $out;
    }

    public function finish(): string
    {
        $rest = $this->passThrough ? $this->buffer : self::line($this->buffer);
        $this->buffer = '';
        $this->passThrough = false;

        return $rest;
    }

    /** Awal baris yang sudah pasti bukan DDL: diteruskan tanpa menunggu akhir baris. */
    private function isData(string $partial): bool
    {
        return str_starts_with($partial, '(')
            || (strlen($partial) >= 12 && str_starts_with($partial, 'INSERT INTO '));
    }

    /**
     * @param  iterable<string>  $chunks
     * @return \Generator<int, string>
     */
    public static function stream(iterable $chunks): \Generator
    {
        $filter = new self();
        foreach ($chunks as $chunk) {
            $out = $filter->push($chunk);
            if ($out !== '') {
                yield $out;
            }
        }

        $rest = $filter->finish();
        if ($rest !== '') {
            yield $rest;
        }
    }
}
