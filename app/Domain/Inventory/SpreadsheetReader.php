<?php

namespace App\Domain\Inventory;

use Illuminate\Support\Str;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;

/** Čita CSV ili XLSX u redove s ključevima iz zaglavlja (normalizovanim: mala slova, bez dijakritike). */
class SpreadsheetReader
{
    /** @return array{headers: list<string>, rows: list<array<string, string>>} */
    public function read(string $path): array
    {
        // Fajl poslat kroz pregledač nema ekstenziju (php....tmp), pa XLSX prepoznajemo po sadržaju (zip potpis).
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $reader = match (true) {
            file_get_contents($path, false, null, 0, 4) === "PK\x03\x04" => new XlsxReader,
            in_array($ext, ['csv', 'txt', 'tmp', ''], true) => new CsvReader(new CsvOptions(FIELD_DELIMITER: $this->delimiter($path))),
            default => throw new RuntimeException('Podržani su CSV i XLSX fajlovi.'),
        };
        $reader->open($path);
        $headers = [];
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $cells = array_map(fn ($c) => is_object($c) && method_exists($c, 'format') ? $c->format('Y-m-d') : trim((string) $c), $row->toArray());
                if ($headers === []) {
                    if (implode('', $cells) === '') {
                        continue;
                    }
                    $headers = array_map([self::class, 'normalize'], $cells);

                    continue;
                }
                if (implode('', $cells) === '') {
                    continue;
                }
                $assoc = [];
                foreach ($headers as $i => $h) {
                    if ($h !== '') {
                        $assoc[$h] = $cells[$i] ?? '';
                    }
                }
                $rows[] = $assoc;
            }
            break; // samo prvi list
        }
        $reader->close();

        return ['headers' => $headers, 'rows' => $rows];
    }

    public static function normalize(string $header): string
    {
        return (string) Str::of($header)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->squish();
    }

    private function delimiter(string $path): string
    {
        $first = (string) (fgets(fopen($path, 'r')) ?: '');
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);

        return substr_count($first, ';') >= substr_count($first, ',') && substr_count($first, ';') >= substr_count($first, "\t") ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
    }
}
