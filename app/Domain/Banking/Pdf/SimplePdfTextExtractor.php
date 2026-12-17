<?php

namespace App\Domain\Banking\Pdf;

/**
 * Vlastiti minimalni ekstraktor teksta za jednostavne PDF-ove (npr. NLB izvodi koje generiše Oracle AS-PDF):
 * nekomprimovani, ASCII85 ili FlateDecode tokovi sadržaja, i RC4 zaštita bez lozinke za otvaranje (NLB KM izvod), tekst kroz Td/TD/Tm + Tj/TJ, fontovi sa WinAnsiEncoding.
 *
 * Potvrđeno na primjerima NLB izvoda (AS-PDF 0.3.0): svaki tekst je u svom BT…ET bloku sa apsolutnom
 * pozicijom „x y Td (tekst) Tj“. smalot/pdfparser te fajlove ne čita (prazan objekat „6 0 obj / endobj“),
 * a hosting ne mora imati poppler, zato postoji ovaj put. Nije opšti PDF parser: za nepoznate strukture vraća null.
 */
final class SimplePdfTextExtractor
{
    public const NAME = 'simple';

    /** Širina jednog znaka u tačkama pri pretvaranju pozicije u kolonu teksta. */
    private const CHAR_WIDTH_PT = 4.5;

    public function extract(string $path): ?PdfTextResult
    {
        $raw = @file_get_contents($path);
        if ($raw === false || ! str_starts_with($raw, '%PDF')) {
            return null;
        }

        $objects = $this->parseObjects($raw);
        if ($objects === []) {
            return null;
        }

        $key = $this->encryptionKey($raw, $objects);
        if ($key === false) {
            return null; // traži lozinku ili koristi nepodržanu zaštitu
        }
        foreach ($key === null ? [] : $objects as $id => $object) {
            if ($object['stream'] !== null) {
                $objectKey = substr(md5($key.substr(pack('V', $id), 0, 3)."\0\0", true), 0, min(strlen($key) + 5, 16));
                $objects[$id]['stream'] = self::rc4($objectKey, $object['stream']);
            }
        }

        $pageIds = $this->pageOrder($objects);
        if ($pageIds === []) {
            return null;
        }

        $tokens = [];
        $pageNo = 0;
        foreach ($pageIds as $pid) {
            $pageNo++;
            $dict = $objects[$pid]['dict'];
            $fonts = $this->fontMaps($dict, $objects);
            $contentIds = [];
            if (preg_match('/\/Contents\s*\[([^\]]*)\]/', $dict, $m)) {
                preg_match_all('/(\d+)\s+0\s+R/', $m[1], $refs);
                $contentIds = array_map('intval', $refs[1]);
            } elseif (preg_match('/\/Contents\s*(\d+)\s+0\s+R/', $dict, $m)) {
                $contentIds = [(int) $m[1]];
            }
            foreach ($contentIds as $cid) {
                if (! isset($objects[$cid])) {
                    continue;
                }
                $stream = $this->decodeStream($objects[$cid]);
                if ($stream === null) {
                    continue;
                }
                foreach ($this->textOperations($stream, $fonts) as [$x, $y, $text]) {
                    $tokens[] = ['page' => $pageNo, 'x' => $x, 'y' => $y, 'text' => $text];
                }
            }
        }

        if ($tokens === []) {
            return null;
        }

        return new PdfTextResult($this->render($tokens), $pageNo, self::NAME, $tokens);
    }

    /**
     * @return array<int, array{dict:string, stream:?string, offset:int}>
     */
    private function parseObjects(string $raw): array
    {
        $objects = [];
        $offset = 0;
        while (preg_match('/(?<![0-9])(\d+)\s+0\s+obj\b/', $raw, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $id = (int) $m[1][0];
            $start = $m[0][1] + strlen($m[0][0]);
            $dictEnd = strpos($raw, 'endobj', $start);
            if ($dictEnd === false) {
                break;
            }
            $streamPos = strpos($raw, 'stream', $start);
            $dict = '';
            $stream = null;
            if ($streamPos !== false && $streamPos < $dictEnd) {
                $dict = substr($raw, $start, $streamPos - $start);
                $dataStart = $streamPos + 6;
                if (substr($raw, $dataStart, 2) === "\r\n") {
                    $dataStart += 2;
                } elseif (substr($raw, $dataStart, 1) === "\n") {
                    $dataStart += 1;
                }
                $length = null;
                if (preg_match('/\/Length\s+(\d++)(?!\s+0\s+R)/', $dict, $lm)) {
                    $length = (int) $lm[1];
                }
                // upisana dužina ume biti pogrešna (NLB): tada važi oznaka kraja, inače se progutaju sljedeći objekti
                if ($length === null || ! str_contains(substr($raw, $dataStart + $length, 16), 'endstream')) {
                    $endStream = strpos($raw, 'endstream', $dataStart);
                    $length = $endStream === false ? 0 : $endStream - $dataStart;
                }
                $stream = substr($raw, $dataStart, $length);
                $dictEnd = strpos($raw, 'endobj', $dataStart + $length) ?: $dictEnd;
            } else {
                $dict = substr($raw, $start, $dictEnd - $start);
            }
            $objects[$id] = ['dict' => trim($dict), 'stream' => $stream, 'offset' => $m[0][1]];
            $offset = $dictEnd + 6;
        }

        return $objects;
    }

    /**
     * Ključ za PDF koji se otvara bez lozinke (standardna zaštita, RC4, prazna korisnička lozinka).
     * null = fajl nije zaštićen, false = ne može se otvoriti bez lozinke. Lozinka se nikad ne pogađa.
     *
     * @param array<int, array{dict:string, stream:?string, offset:int}> $objects
     */
    private function encryptionKey(string $raw, array $objects): string|false|null
    {
        if (! preg_match('/\/Encrypt\s+(\d+)\s+0\s+R/', $raw, $m)) {
            return null;
        }
        $dict = $objects[(int) $m[1]]['dict'] ?? '';
        if (! preg_match('/\/V\s+[12]\b/', $dict) || ! preg_match('/\/R\s+([23])\b/', $dict, $r) || ! preg_match('/\/P\s+(-?\d+)/', $dict, $p)
            || ! preg_match('/\/ID\s*\[\s*<([0-9a-fA-F]+)>/', $raw, $idMatch) || strlen($idMatch[1]) % 2 !== 0) {
            return false;
        }
        $strings = [];
        foreach (['O', 'U'] as $name) {
            if (! preg_match('/\/'.$name.'\s*\(/', $dict, $s, PREG_OFFSET_CAPTURE)) {
                return false;
            }
            [$strings[$name]] = $this->readString($dict, $s[0][1] + strlen($s[0][0]) - 1);
        }
        $id = hex2bin($idMatch[1]);
        $pad = hex2bin('28BF4E5E4E758A4164004E56FFFA01082E2E00B6D0683E802F0CA9FE6453697A');
        $length = preg_match('/\/Length\s+(\d+)/', $dict, $l) ? intdiv((int) $l[1], 8) : 5;
        if ($length < 5 || $length > 16) {
            return false;
        }
        $hash = md5($pad.$strings['O'].pack('V', (int) $p[1]).$id, true);
        if ($r[1] === '2') {
            $key = substr($hash, 0, $length);

            return self::rc4($key, $pad) === $strings['U'] ? $key : false;
        }
        for ($i = 0; $i < 50; $i++) {
            $hash = md5(substr($hash, 0, $length), true);
        }
        $key = substr($hash, 0, $length);
        $check = md5($pad.$id, true);
        for ($i = 0; $i < 20; $i++) {
            $check = self::rc4($key ^ str_repeat(chr($i), $length), $check);
        }

        return $check === substr($strings['U'], 0, 16) ? $key : false;
    }

    /** RC4 u čistom PHP-u: OpenSSL 3 ga više ne nudi, a fajlovi su mali. */
    private static function rc4(string $key, string $data): string
    {
        $s = range(0, 255);
        for ($i = $j = 0; $i < 256; $i++) {
            $j = ($j + $s[$i] + ord($key[$i % strlen($key)])) % 256;
            [$s[$i], $s[$j]] = [$s[$j], $s[$i]];
        }
        $i = $j = 0;
        for ($n = 0, $len = strlen($data); $n < $len; $n++) {
            $i = ($i + 1) % 256;
            $j = ($j + $s[$i]) % 256;
            [$s[$i], $s[$j]] = [$s[$j], $s[$i]];
            $data[$n] = $data[$n] ^ chr($s[($s[$i] + $s[$j]) % 256]);
        }

        return $data;
    }

    private static function ascii85(string $data): string
    {
        $data = preg_replace('/\s+/', '', strstr($data, '~>', true) ?: $data);
        $out = '';
        foreach (str_split(str_replace('z', '!!!!!', $data), 5) as $group) {
            $size = strlen($group);
            $value = 0;
            foreach (str_split(str_pad($group, 5, 'u')) as $char) {
                $value = $value * 85 + ord($char) - 33;
            }
            $out .= substr(pack('N', $value & 0xFFFFFFFF), 0, $size - 1);
        }

        return $out;
    }

    /** @param array<int, array{dict:string, stream:?string, offset:int}> $objects */
    private function pageOrder(array $objects): array
    {
        $kidsOf = function (int $id) use ($objects, &$kidsOf): array {
            $dict = $objects[$id]['dict'] ?? '';
            if (preg_match('/\/Type\s*\/Page\b(?!s)/', $dict)) {
                return [$id];
            }
            if (! preg_match('/\/Kids\s*\[([^\]]*)\]/', $dict, $m)) {
                return [];
            }
            preg_match_all('/(\d+)\s+0\s+R/', $m[1], $refs);
            $out = [];
            foreach ($refs[1] as $kid) {
                foreach ($kidsOf((int) $kid) as $p) {
                    $out[] = $p;
                }
            }

            return $out;
        };

        foreach ($objects as $id => $o) {
            if (preg_match('/\/Type\s*\/Catalog\b/', $o['dict']) && preg_match('/\/Pages\s+(\d+)\s+0\s+R/', $o['dict'], $m)) {
                return $kidsOf((int) $m[1]);
            }
        }
        // bez kataloga: sve stranice redom kako se pojavljuju
        $pages = [];
        foreach ($objects as $id => $o) {
            if (preg_match('/\/Type\s*\/Page\b(?!s)/', $o['dict'])) {
                $pages[] = $id;
            }
        }

        return $pages;
    }

    /** @param array{dict:string, stream:?string} $object */
    private function decodeStream(array $object): ?string
    {
        if ($object['stream'] === null) {
            return null;
        }
        if (preg_match('/\/Filter\s*\[\s*\/ASCII85Decode\s*\/FlateDecode\s*\]/', $object['dict'])) {
            $data = @gzuncompress(self::ascii85($object['stream']));

            return $data === false ? null : $data;
        }
        if (preg_match('/\/Filter\s*\/?\s*\[?\s*\/FlateDecode/', $object['dict'])) {
            $data = @gzuncompress($object['stream']);
            if ($data === false) {
                $data = @gzinflate(substr($object['stream'], 2));
            }

            return $data === false ? null : $data;
        }
        if (preg_match('/\/Filter/', $object['dict'])) {
            return null; // drugi filteri nisu podržani
        }

        return $object['stream'];
    }

    /**
     * Cijeli tok se čita redom, ne isijecanjem između BT i ET: „ET“ se pojavljuje i u tekstu (npr. „MARKET“).
     *
     * @param  array<string, array<int, string>|null>  $fonts
     * @return list<array{0:float,1:float,2:string}>
     */
    private function textOperations(string $stream, array $fonts = []): array
    {
        $out = [];
        $font = null;
        $x = $y = $lineX = $lineY = 0.0;
        $pos = 0;
        $len = strlen($stream);
        $operands = [];
        while ($pos < $len) {
            $c = $stream[$pos];
            if (ctype_space($c)) {
                $pos++;

                continue;
            }
            if ($c === '%') {
                $pos += strcspn($stream, "\r\n", $pos);

                continue;
            }
            if ($c === '<' && ($stream[$pos + 1] ?? '') !== '<') {
                $end = strpos($stream, '>', $pos) ?: $len;
                $operands[] = ['str', self::hexString(substr($stream, $pos + 1, $end - $pos - 1))];
                $pos = $end + 1;

                continue;
            }
            if ($c === '(') {
                [$str, $pos] = $this->readString($stream, $pos);
                $operands[] = ['str', $str];

                continue;
            }
            if ($c === '[') {
                [$arr, $pos] = $this->readArray($stream, $pos);
                $operands[] = ['arr', $arr];

                continue;
            }
            if ($c === '/') {
                preg_match('/\/[^\s\/\[\]()<>]*/', $stream, $m, 0, $pos);
                $pos += strlen($m[0]);
                $operands[] = ['name', $m[0]];

                continue;
            }
            if (preg_match('/[-+.0-9]+/A', $stream, $m, 0, $pos)) {
                $pos += strlen($m[0]);
                $operands[] = ['num', (float) $m[0]];

                continue;
            }
            if (preg_match('/[A-Za-z\'"*]+/A', $stream, $m, 0, $pos)) {
                $pos += strlen($m[0]);
                $op = $m[0];
                switch ($op) {
                    case 'BT':
                        $x = $y = $lineX = $lineY = 0.0;
                        break;
                    case 'Tf':
                        foreach ($operands as $operand) {
                            if ($operand[0] === 'name') {
                                $font = $fonts[substr($operand[1], 1)] ?? null;
                            }
                        }
                        break;
                    case 'Td':
                    case 'TD':
                        $nums = $this->numbers($operands, 2);
                        $lineX += $nums[0];
                        $lineY += $nums[1];
                        $x = $lineX;
                        $y = $lineY;
                        break;
                    case 'Tm':
                        $nums = $this->numbers($operands, 6);
                        $lineX = $x = $nums[4];
                        $lineY = $y = $nums[5];
                        break;
                    case 'T*':
                        $x = $lineX;
                        break;
                    case 'Tj':
                    case '\'':
                    case '"':
                        $last = end($operands);
                        if ($last && $last[0] === 'str') {
                            $text = $this->decodeText($last[1], $font);
                            if (trim($text) !== '') {
                                $out[] = [$x, $y, $text];
                            }
                        }
                        break;
                    case 'TJ':
                        $last = end($operands);
                        if ($last && $last[0] === 'arr') {
                            $text = '';
                            foreach ($last[1] as $part) {
                                if ($part[0] === 'str') {
                                    $text .= $this->decodeText($part[1], $font);
                                } elseif ($part[0] === 'num' && $part[1] < -200) {
                                    $text .= ' ';
                                }
                            }
                            if (trim($text) !== '') {
                                $out[] = [$x, $y, $text];
                            }
                        }
                        break;
                }
                $operands = [];

                continue;
            }
            $pos++;
        }

        return $out;
    }

    private static function hexString(string $hex): string
    {
        $hex = preg_replace('/[^0-9a-fA-F]/', '', $hex);

        return (string) hex2bin(strlen($hex) % 2 === 0 ? $hex : $hex.'0');
    }

    /**
     * Fontovi stranice s dvobajtnim znakovima (Identity-H): znak → slovo iz ToUnicode tabele.
     *
     * @param  array<int, array{dict:string, stream:?string, offset:int}>  $objects
     * @return array<string, array<int, string>|null> null = obični jednobajtni font
     */
    private function fontMaps(string $pageDict, array $objects): array
    {
        if (preg_match('/\/Resources\s+(\d+)\s+0\s+R/', $pageDict, $m)) {
            $pageDict = $objects[(int) $m[1]]['dict'] ?? '';
        }
        if (preg_match('/\/Font\s+(\d+)\s+0\s+R/', $pageDict, $m)) {
            $list = $objects[(int) $m[1]]['dict'] ?? '';
        } else {
            $list = preg_match('/\/Font\s*<<(.*?)>>/s', $pageDict, $m) ? $m[1] : '';
        }
        preg_match_all('/\/([^\s\/<>\[\]()]+)\s+(\d+)\s+0\s+R/', $list, $refs, PREG_SET_ORDER);
        $maps = [];
        foreach ($refs as [, $name, $id]) {
            $dict = $objects[(int) $id]['dict'] ?? '';
            if (! preg_match('/\/Encoding\s*\/Identity-H/', $dict)) {
                $maps[$name] = null;

                continue;
            }
            $map = [];
            if (preg_match('/\/ToUnicode\s+(\d+)\s+0\s+R/', $dict, $u) && isset($objects[(int) $u[1]])) {
                $cmap = (string) $this->decodeStream($objects[(int) $u[1]]);
                $char = fn (string $hex): string => (string) @iconv('UTF-16BE', 'UTF-8//IGNORE', self::hexString($hex));
                preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $blocks);
                preg_match_all('/<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>/', implode(' ', $blocks[1]), $pairs, PREG_SET_ORDER);
                foreach ($pairs as [, $code, $to]) {
                    $map[hexdec($code)] = $char($to);
                }
                preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $blocks);
                preg_match_all('/<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>\s*(?:<([0-9a-fA-F]+)>|\[([^\]]*)\])/', implode(' ', $blocks[1]), $ranges, PREG_SET_ORDER);
                foreach ($ranges as $r) {
                    $list = isset($r[4]) ? (preg_match_all('/<([0-9a-fA-F]+)>/', $r[4], $l) ? $l[1] : []) : null;
                    for ($code = hexdec($r[1]), $n = 0; $code <= hexdec($r[2]) && $n < 65536; $code++, $n++) {
                        $map[$code] = $list !== null ? $char($list[$n] ?? '') : $char(str_pad(dechex(hexdec($r[3]) + $n), 4, '0', STR_PAD_LEFT));
                    }
                }
            }
            $maps[$name] = $map;
        }

        return $maps;
    }

    private function numbers(array $operands, int $count): array
    {
        $nums = array_values(array_filter($operands, fn ($o) => $o[0] === 'num'));
        $nums = array_map(fn ($o) => $o[1], array_slice($nums, -$count));

        return array_pad($nums, $count, 0.0);
    }

    /** @return array{0:string,1:int} */
    private function readString(string $s, int $pos): array
    {
        $depth = 0;
        $out = '';
        $len = strlen($s);
        for ($i = $pos; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '\\') {
                $n = $s[$i + 1] ?? '';
                if ($n !== '' && ctype_digit($n)) {
                    preg_match('/[0-7]{1,3}/A', $s, $m, 0, $i + 1);
                    $out .= chr(octdec($m[0]));
                    $i += strlen($m[0]);
                } else {
                    $out .= match ($n) {
                        'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0c",
                        default => $n,
                    };
                    $i++;
                }

                continue;
            }
            if ($c === '(') {
                if ($depth > 0) {
                    $out .= $c;
                }
                $depth++;

                continue;
            }
            if ($c === ')') {
                $depth--;
                if ($depth === 0) {
                    return [$out, $i + 1];
                }
                $out .= $c;

                continue;
            }
            $out .= $c;
        }

        return [$out, $len];
    }

    /** @return array{0:list<array{0:string,1:mixed}>,1:int} */
    private function readArray(string $s, int $pos): array
    {
        $items = [];
        $pos++;
        $len = strlen($s);
        while ($pos < $len) {
            $c = $s[$pos];
            if ($c === ']') {
                return [$items, $pos + 1];
            }
            if ($c === '<') {
                $end = strpos($s, '>', $pos) ?: $len;
                $items[] = ['str', self::hexString(substr($s, $pos + 1, $end - $pos - 1))];
                $pos = $end + 1;

                continue;
            }
            if ($c === '(') {
                [$str, $pos] = $this->readString($s, $pos);
                $items[] = ['str', $str];

                continue;
            }
            if (preg_match('/[-+.0-9]+/A', $s, $m, 0, $pos)) {
                $items[] = ['num', (float) $m[0]];
                $pos += strlen($m[0]);

                continue;
            }
            $pos++;
        }

        return [$items, $pos];
    }

    /** @param array<int, string>|null $font */
    private function decodeText(string $bytes, ?array $font = null): string
    {
        if ($font !== null) {
            $text = '';
            foreach (str_split($bytes, 2) as $pair) {
                $text .= $font[strlen($pair) === 2 ? unpack('n', $pair)[1] : ord($pair)] ?? '';
            }

            return $text;
        }
        $utf8 = @iconv('CP1252', 'UTF-8//IGNORE', $bytes);

        return $utf8 === false ? $bytes : $utf8;
    }

    /**
     * Prevodi pozicionirane tokene u tekst sličan „pdftotext -layout“: redovi po y (od vrha), kolone po x.
     *
     * @param  list<array{page:int,x:float,y:float,text:string}>  $tokens
     */
    public function render(array $tokens): string
    {
        $pages = [];
        foreach ($tokens as $t) {
            $pages[$t['page']][] = $t;
        }
        ksort($pages);
        $out = [];
        foreach ($pages as $pageTokens) {
            $rows = [];
            // red čine tekstovi do 1,6 pt ispod najvišeg; zaokruživanje na mrežu je razdvajalo tekstove iz istog reda
            usort($pageTokens, fn ($a, $b) => $b['y'] <=> $a['y']);
            $top = null;
            foreach ($pageTokens as $t) {
                if ($top === null || $top - $t['y'] > 1.6) {
                    $top = $t['y'];
                    $rows[] = [];
                }
                $rows[array_key_last($rows)][] = $t;
            }
            $lines = [];
            foreach ($rows as $row) {
                usort($row, fn ($a, $b) => $a['x'] <=> $b['x']);
                $line = '';
                foreach ($row as $t) {
                    $col = (int) round($t['x'] / self::CHAR_WIDTH_PT);
                    if (mb_strlen($line) < $col) {
                        $line .= str_repeat(' ', $col - mb_strlen($line));
                    } elseif ($line !== '') {
                        $line .= ' ';
                    }
                    $line .= $t['text'];
                }
                $lines[] = rtrim($line);
            }
            $out[] = implode("\n", $lines);
        }

        return implode("\n\f\n", $out)."\n";
    }
}
