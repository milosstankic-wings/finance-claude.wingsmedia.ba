<?php

namespace App\Domain\Export;

use App\Models\ExportLog;
use App\Models\User;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Options as CsvOptions;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Izvoz tabela u CSV ili XLSX. Ista prava kao na ekranu: pozivalac šalje već filtrirane i ograničene redove.
 * Svaki izvoz se bilježi u exports_log (ko, šta, filteri, broj redova, osjetljivo).
 * Iznosi se šalju kao decimalni stringovi; u XLSX postaju numeričke ćelije samo za prikaz i zbir u Excelu.
 */
class Exporter
{
    public const FORMATS = ['csv', 'xlsx'];

    /**
     * @param  array<int, array{key: string, label: string, type?: 'text'|'money'|'date'|'int'}>  $columns
     * @param  iterable<int, array<string, mixed>>  $rows
     */
    public function stream(string $subject, array $columns, iterable $rows, string $format, User $user, array $filters = [], bool $sensitive = false): StreamedResponse
    {
        $format = in_array($format, self::FORMATS, true) ? $format : 'csv';
        $filename = Str::slug($subject).'-'.now()->format('Ymd-Hi').'.'.$format;
        $rows = is_array($rows) ? $rows : iterator_to_array($rows, false);

        ExportLog::create([
            'user_id' => $user->id, 'subject' => $subject,
            'filters' => $filters, 'row_count' => count($rows), 'sensitive' => $sensitive, 'created_at' => now(),
        ]);

        $mime = $format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=UTF-8';

        return new StreamedResponse(function () use ($columns, $rows, $format) {
            if ($format === 'xlsx') {
                $writer = new XlsxWriter;
            } else {
                $writer = new CsvWriter(new CsvOptions(FIELD_DELIMITER: ';', SHOULD_ADD_BOM: true));
            }
            $writer->openToFile('php://output');
            $writer->addRow(Row::fromValues(array_map(fn ($c) => $c['label'], $columns)));
            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues(array_map(fn ($c) => $this->cell($row[$c['key']] ?? null, $c['type'] ?? 'text', $format), $columns)));
            }
            $writer->close();
        }, 200, ['Content-Type' => $mime, 'Content-Disposition' => 'attachment; filename="'.$filename.'"', 'X-Robots-Tag' => 'noindex']);
    }

    private function cell(mixed $value, string $type, string $format): mixed
    {
        if ($value === null || $value === '') {
            return '';
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format($type === 'datetime' ? 'd.m.Y H:i' : 'd.m.Y');
        }

        return match ($type) {
            'money' => $format === 'xlsx' ? round((float) $value, 2) : number_format((float) $value, 2, ',', ''),
            'int' => (int) $value,
            default => (string) $value,
        };
    }
}
