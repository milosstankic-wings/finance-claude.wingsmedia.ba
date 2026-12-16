<?php

namespace App\Domain\Ocr;

use App\Models\DocumentPage;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Daje sliku stranice za OCR: za slike original, za PDF render preko pdftoppm (poppler) ako postoji.
 * Izvedene slike su privremene i brišu se nakon obrade; original se ne mijenja.
 */
class PageRenderer
{
    public function available(): bool
    {
        return $this->pdftoppm() !== null;
    }

    /** @return array{path:string, temporary:bool} */
    public function render(DocumentPage $page): array
    {
        $document = $page->document;
        $file = $document->file;
        if ($file->isImage()) {
            return ['path' => $file->absolutePath(), 'temporary' => false];
        }
        $bin = $this->pdftoppm();
        if ($bin === null) {
            throw new RuntimeException('Render PDF stranice nije dostupan (pdftoppm nije instaliran); posao ostaje za radnika.');
        }
        $sourcePage = (int) ($page->source_page_no ?? $page->page_no);
        $prefix = sys_get_temp_dir().DIRECTORY_SEPARATOR.'wf-ocr-'.bin2hex(random_bytes(8));
        $p = new Process([$bin, '-f', (string) $sourcePage, '-l', (string) $sourcePage, '-r', (string) config('documents.ocr_dpi', 300), '-png', '-singlefile', $file->absolutePath(), $prefix]);
        $p->setTimeout(120);
        $p->run();
        $out = $prefix.'.png';
        if (! $p->isSuccessful() || ! is_file($out)) {
            throw new RuntimeException('Render PDF stranice nije uspio (izlazni kod '.$p->getExitCode().').');
        }

        return ['path' => $out, 'temporary' => true];
    }

    private function pdftoppm(): ?string
    {
        $configured = (string) config('documents.pdftoppm_path', 'pdftoppm');
        if (is_file($configured)) {
            return $configured;
        }

        return (new ExecutableFinder)->find($configured);
    }
}
