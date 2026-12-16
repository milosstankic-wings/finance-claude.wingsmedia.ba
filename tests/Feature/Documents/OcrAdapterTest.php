<?php

namespace Tests\Feature\Documents;

use App\Domain\Ocr\NullAdapter;
use App\Domain\Ocr\TesseractCliAdapter;
use Tests\TestCase;

class OcrAdapterTest extends TestCase
{
    public function test_null_adapter_vraca_jasnu_poruku(): void
    {
        $r = (new NullAdapter)->recognize('/nema/fajla.png');

        $this->assertTrue($r->isEmpty());
        $this->assertSame(NullAdapter::MESSAGE, $r->message);
    }

    public function test_tsv_izlaz_daje_tekst_pozicije_i_pouzdanost(): void
    {
        $tsv = "level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n"
            ."1\t1\t0\t0\t0\t0\t0\t0\t100\t50\t-1\t\n"
            ."5\t1\t1\t1\t1\t1\t10\t10\t60\t12\t96.5\tUKUPNO\n"
            ."5\t1\t1\t1\t1\t2\t75\t10\t50\t12\t91.0\t1.234,56\n"
            ."5\t1\t1\t1\t2\t1\t10\t30\t20\t12\t88.0\tKM\n";
        $r = (new TesseractCliAdapter)->parseTsv($tsv, 'srp_latn+eng');

        $this->assertSame("UKUPNO 1.234,56\nKM", $r->text);
        $this->assertCount(3, $r->words);
        $this->assertSame(['x' => 75, 'y' => 10, 'w' => 50, 'h' => 12], $r->words[1]->bbox);
        $this->assertEqualsWithDelta(0.91, $r->words[1]->confidence, 0.001);
        $this->assertEqualsWithDelta(0.9183, $r->confidence, 0.001);
        $this->assertSame('srp_latn+eng', $r->language);
    }

    /** Stvarni OCR: radi samo gdje je tesseract instaliran; nikad simulacija. */
    public function test_tesseract_prepoznaje_iznos_sa_slike(): void
    {
        $adapter = new TesseractCliAdapter;
        if (! $adapter->available()) {
            $this->markTestSkipped('tesseract nije instaliran na ovom računaru; test se izvršava na radniku ili CI-ju sa tesseract-om.');
        }
        $sample = base_path('tests/Fixtures/Documents/ocr_sample.png');
        $this->assertFileExists($sample);

        $r = $adapter->recognize($sample, ['languages' => array_intersect(['eng', 'srp_latn'], $adapter->languages()) ?: []]);

        $this->assertNotNull($adapter->version());
        $this->assertStringContainsString('1.234,56', str_replace(' ', '', $r->text));
        $this->assertNotEmpty($r->words);
    }
}
