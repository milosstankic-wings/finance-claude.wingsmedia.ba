<?php

namespace App\Domain\Ocr;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Stvarni lokalni OCR: tesseract preko komandne linije, TSV izlaz za pozicije i pouzdanost po riječi.
 * Jezici: oni iz konfiguracije koji su stvarno instalirani (latinica, ćirilica, engleski, hrvatski).
 */
class TesseractCliAdapter implements OcrAdapter
{
    private ?string $binary = null;

    private ?bool $available = null;

    private ?string $version = null;

    /** @var list<string>|null */
    private ?array $installedLanguages = null;

    public function name(): string
    {
        return 'tesseract';
    }

    public function version(): ?string
    {
        if ($this->version === null && $this->available()) {
            $p = new Process([$this->binary, '--version']);
            $p->setTimeout(15);
            $p->run();
            $out = $p->getOutput().$p->getErrorOutput();
            if (preg_match('/tesseract\s+v?([\d.]+)/i', $out, $m)) {
                $this->version = $m[1];
            } else {
                $first = trim(strtok($out, "\n") ?: '');
                $this->version = $first === '' ? null : $first;
            }
        }

        return $this->version;
    }

    public function available(): bool
    {
        if ($this->available !== null) {
            return $this->available;
        }
        $configured = (string) config('documents.tesseract_path', 'tesseract');
        if (is_file($configured)) {
            $this->binary = $configured;
        } else {
            $this->binary = (new ExecutableFinder)->find($configured);
        }

        return $this->available = ($this->binary !== null);
    }

    /** @return list<string> */
    public function languages(): array
    {
        if ($this->installedLanguages !== null) {
            return $this->installedLanguages;
        }
        if (! $this->available()) {
            return $this->installedLanguages = [];
        }
        $p = new Process([$this->binary, '--list-langs']);
        $p->setTimeout(15);
        $p->run();
        $lines = preg_split('/\R/', $p->getOutput().$p->getErrorOutput()) ?: [];
        $installed = array_values(array_filter(array_map('trim', $lines), fn ($l) => $l !== '' && preg_match('/^[a-z_]+$/', $l)));
        $wanted = config('documents.tesseract_languages', ['eng']);
        $use = array_values(array_intersect($wanted, $installed));

        return $this->installedLanguages = ($use === [] ? (in_array('eng', $installed, true) ? ['eng'] : []) : $use);
    }

    public function recognize(string $imagePath, array $options = []): OcrResult
    {
        if (! $this->available()) {
            return OcrResult::empty(NullAdapter::MESSAGE);
        }
        $langs = $options['languages'] ?? $this->languages();
        $cmd = [$this->binary, $imagePath, 'stdout'];
        if ($langs !== []) {
            $cmd[] = '-l';
            $cmd[] = implode('+', $langs);
        }
        $cmd[] = '--psm';
        $cmd[] = '6';
        $cmd[] = 'tsv';
        $p = new Process($cmd);
        $p->setTimeout(180);
        $p->run();
        if (! $p->isSuccessful()) {
            // u poruku ne ide sadržaj dokumenta, samo kod greške alata
            return OcrResult::empty('Tesseract nije uspio (izlazni kod '.$p->getExitCode().').');
        }

        return $this->parseTsv($p->getOutput(), $langs === [] ? null : implode('+', $langs));
    }

    public function parseTsv(string $tsv, ?string $language = null): OcrResult
    {
        $lines = preg_split('/\R/', trim($tsv)) ?: [];
        array_shift($lines); // zaglavlje
        $words = [];
        $textLines = [];
        $current = null;
        $confSum = 0.0;
        $confN = 0;
        foreach ($lines as $line) {
            $cols = explode("\t", $line);
            if (count($cols) < 12) {
                continue;
            }
            [$level, , $block, $par, $lineNo, , $left, $top, $width, $height, $conf, $text] = $cols;
            if ((int) $level !== 5 || trim($text) === '') {
                continue;
            }
            $key = "$block-$par-$lineNo";
            if ($key !== $current) {
                $current = $key;
                $textLines[$key] = [];
            }
            $textLines[$key][] = $text;
            $c = (float) $conf;
            $words[] = new OcrWord($text, ['x' => (int) $left, 'y' => (int) $top, 'w' => (int) $width, 'h' => (int) $height], $c >= 0 ? $c / 100 : null);
            if ($c >= 0) {
                $confSum += $c;
                $confN++;
            }
        }
        $text = implode("\n", array_map(fn ($ws) => implode(' ', $ws), $textLines));

        return new OcrResult($text, $words, $confN ? $confSum / $confN / 100 : null, $language);
    }
}
