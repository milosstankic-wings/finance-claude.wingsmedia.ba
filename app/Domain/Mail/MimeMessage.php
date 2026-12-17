<?php

namespace App\Domain\Mail;

/** Čitanje jedne sirove poruke (RFC 822/MIME) bez dodatnih biblioteka: zaglavlja i prilozi. */
final class MimeMessage
{
    private const MAX_DEPTH = 8;

    /** @param array<string, string> $headers @param list<array{name:string, type:string, bytes:string}> $attachments */
    private function __construct(public readonly array $headers, public readonly array $attachments) {}

    public static function parse(string $raw): self
    {
        $raw = str_replace("\r\n", "\n", $raw);
        [$headers, $body] = self::split($raw);
        $attachments = [];
        self::walk($headers, $body, $attachments, 0);

        return new self($headers, $attachments);
    }

    public function header(string $name): string
    {
        return self::decode($this->headers[strtolower($name)] ?? '');
    }

    /** Adresa pošiljaoca bez imena, mala slova. */
    public function from(): string
    {
        $from = $this->headers['from'] ?? '';
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>\s*$/', $from, $m) || preg_match('/([^\s<>"(),;:]+@[^\s<>"(),;:]+)/', $from, $m)) {
            return strtolower($m[1]);
        }

        return '';
    }

    /** @return array{0: array<string, string>, 1: string} */
    private static function split(string $raw): array
    {
        $parts = explode("\n\n", ltrim($raw, "\n"), 2);
        $headers = [];
        foreach (explode("\n", preg_replace('/\n[ \t]+/', ' ', $parts[0])) as $line) {
            if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', $line, $m)) {
                $headers[strtolower($m[1])] ??= trim($m[2]);
            }
        }

        return [$headers, $parts[1] ?? ''];
    }

    private static function walk(array $headers, string $body, array &$attachments, int $depth): void
    {
        $contentType = $headers['content-type'] ?? 'text/plain';
        $type = strtolower(trim(explode(';', $contentType)[0]));
        if (str_starts_with($type, 'multipart/') && $depth < self::MAX_DEPTH) {
            $boundary = self::param($contentType, 'boundary');
            if ($boundary === null) {
                return;
            }
            $chunks = preg_split('/^--'.preg_quote($boundary, '/').'(--)?[ \t]*$/m', $body);
            foreach (array_slice($chunks, 1) as $chunk) {
                if (trim($chunk) !== '') {
                    [$h, $b] = self::split(preg_replace('/^\n/', '', $chunk, 1));
                    self::walk($h, preg_replace('/\n$/', '', $b, 1), $attachments, $depth + 1);
                }
            }

            return;
        }
        $disposition = $headers['content-disposition'] ?? '';
        $name = self::param($disposition, 'filename') ?? self::param($contentType, 'name');
        $embedded = isset($headers['content-id']) && str_starts_with($type, 'image/'); // logo u potpisu nije prilog
        if ($name === null || $embedded) {
            return;
        }
        $bytes = match (strtolower(trim($headers['content-transfer-encoding'] ?? ''))) {
            'base64' => (string) base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $body)),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
        $attachments[] = ['name' => basename(str_replace('\\', '/', $name)), 'type' => $type, 'bytes' => $bytes];
    }

    private static function param(string $header, string $name): ?string
    {
        // RFC 2231: filename*=UTF-8''izvod%20br.pdf ili u nastavcima filename*0=, filename*1=
        if (preg_match_all('/;\s*'.$name.'\*(\d*)(\*?)=("([^"]*)"|[^;\s]+)/i', $header, $all, PREG_SET_ORDER)) {
            usort($all, fn ($a, $b) => (int) $a[1] <=> (int) $b[1]);
            $value = implode('', array_map(fn ($m) => ($m[4] ?? '') !== '' ? $m[4] : trim($m[3], '"'), $all));
            $charset = 'UTF-8';
            if (preg_match("/^([A-Za-z0-9_-]*)'[^']*'(.*)$/s", $value, $m)) {
                [$charset, $value] = [$m[1] ?: 'UTF-8', $m[2]];
            }

            return (string) @iconv($charset, 'UTF-8//IGNORE', rawurldecode($value));
        }
        if (preg_match('/;\s*'.$name.'=("([^"]*)"|[^;\s]+)/i', $header, $m)) {
            return self::decode(isset($m[2]) && $m[2] !== '' ? $m[2] : trim($m[1], '"')) ?: null;
        }

        return null;
    }

    private static function decode(string $value): string
    {
        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return $decoded === false ? $value : $decoded;
    }
}
