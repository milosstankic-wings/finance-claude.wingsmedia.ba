<?php

namespace App\Domain\Erp;

/**
 * Format inkrementalnog paketa koji šalje PANTHEON konektor (ili uvoz iz fajla) na POST /api/v1/erp/packages.
 * Isti format za API, lokalni konektor i uvoz iz fajla (ARHITEKTURA.md, odjeljak 5).
 *
 * {
 *   "source": "pantheon",
 *   "package_id": "2026-12-16T10:15:00Z-000123",   // jedinstveno po izvoru; ponovljeno slanje ne pravi duplikate
 *   "sequence": 123,                               // rastući redni broj po izvoru
 *   "generated_at": "2026-12-16T10:15:00+01:00",
 *   "records": [
 *     {
 *       "entity": "partner",                       // vidi ENTITIES
 *       "source_id": "12345",                      // stabilni ID u ERP-u
 *       "source_version": "0x00000000000F4240",    // rowversion ili verzija zapisa, ako postoji
 *       "modified_at": "2026-12-15T14:03:00+01:00",
 *       "payload": { ... }                         // polja prema mapi u docs/PANTHEON.md, nepoznato se izostavlja (ne šalje se nula)
 *     }
 *   ],
 *   "full_list": { "entity": "invoice_out", "ids": ["1", "2"] },   // opciono: svi ID-evi koje pogled trenutno vraća, za otkrivanje obrisanih
 *   "checksums": { "partner": "sha256 nad sortiranim source_id+checksum" }   // opciono, za periodično poređenje
 * }
 *
 * Potpis: zaglavlje X-Wings-Signature = hex(HMAC-SHA256(tajna, tijelo zahtjeva)), X-Wings-Nonce (jednokratan), X-Wings-Timestamp (ISO, ±10 min).
 */
final class PackageFormat
{
    public const ENTITIES = [
        'partner', 'account', 'invoice_in', 'invoice_out', 'invoice_line', 'open_item', 'advance',
        'purchase_order', 'goods_receipt', 'fx_rate', 'period_lock', 'gl_summary',
    ];

    public const SIGNATURE_HEADER = 'X-Wings-Signature';

    public const NONCE_HEADER = 'X-Wings-Nonce';

    public const TIMESTAMP_HEADER = 'X-Wings-Timestamp';

    public const MAX_SKEW_SECONDS = 600;

    public static function recordChecksum(array $record): string
    {
        $payload = $record['payload'] ?? [];
        ksort($payload);

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function packageChecksum(array $package): string
    {
        $parts = [];
        foreach ($package['records'] ?? [] as $r) {
            $parts[] = ($r['entity'] ?? '').'|'.($r['source_id'] ?? '').'|'.self::recordChecksum($r);
        }
        if (isset($package['full_list'])) {
            $parts[] = 'full_list|'.json_encode($package['full_list']);
        }
        sort($parts);

        return hash('sha256', implode("\n", $parts));
    }

    /** @return list<string> poruke o greškama; prazno = validno */
    public static function validate(array $package): array
    {
        $errors = [];
        foreach (['source', 'package_id', 'sequence', 'records'] as $key) {
            if (! array_key_exists($key, $package)) {
                $errors[] = "Nedostaje polje '$key'.";
            }
        }
        if (isset($package['sequence']) && (! is_int($package['sequence']) || $package['sequence'] < 1)) {
            $errors[] = "'sequence' mora biti pozitivan cijeli broj.";
        }
        if (isset($package['records'])) {
            if (! is_array($package['records'])) {
                $errors[] = "'records' mora biti lista.";
            } else {
                foreach ($package['records'] as $i => $r) {
                    if (! isset($r['entity']) || ! in_array($r['entity'], self::ENTITIES, true)) {
                        $errors[] = "Zapis $i: nepoznat entitet '".($r['entity'] ?? '')."'.";
                    }
                    if (! isset($r['source_id']) || $r['source_id'] === '') {
                        $errors[] = "Zapis $i: nedostaje source_id.";
                    }
                    if (! isset($r['payload']) || ! is_array($r['payload'])) {
                        $errors[] = "Zapis $i: payload mora biti objekat.";
                    }
                }
            }
        }

        if (isset($package['full_list'])) {
            $list = $package['full_list'];
            if (! is_array($list) || ! isset(MissingInErp::DIRECTIONS[$list['entity'] ?? '']) || ! is_array($list['ids'] ?? null) || ! array_is_list($list['ids'])
                || array_filter($list['ids'], fn ($id) => ! is_scalar($id) || (string) $id === '') !== []) {
                $errors[] = "'full_list' mora imati entitet faktura i listu ID-eva.";
            }
        }

        return $errors;
    }
}
