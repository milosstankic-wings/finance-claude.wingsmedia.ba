<?php

namespace Tests\Feature\Documents;

use App\Domain\Documents\DocumentPipeline;
use App\Domain\Documents\DocumentService;
use App\Domain\Documents\DuplicateHint;
use App\Domain\Documents\FileIntake;
use App\Domain\Documents\Support\MinimalPdf;
use App\Domain\Ocr\NullAdapter;
use App\Domain\Ocr\OcrAdapter;
use App\Domain\Ocr\PageRenderer;
use App\Domain\Ocr\WorkerQueue;
use App\Jobs\Documents\ProcessOcrJob;
use App\Models\Document;
use App\Models\OcrJob;
use App\Models\Organization;
use App\Models\Partner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PipelineTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $ena;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private_documents');
        Queue::fake();
        $this->org = Organization::create(['name' => 'Wings test', 'tax_id' => '4600000000000', 'vat_id' => '460000000000']);
        $this->ena = User::create(['name' => 'Ena', 'email' => 'ena@test.local', 'password' => 'secret-pass-123', 'organization_id' => $this->org->id]);
    }

    private function document(array $pages, string $ext = 'pdf', ?string $content = null): Document
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'wf-'.bin2hex(random_bytes(4)).'.'.$ext;
        file_put_contents($path, $content ?? MinimalPdf::build($pages));
        $file = app(FileIntake::class)->store($path, $this->org, $this->ena);

        return app(DocumentService::class)->createFromFile($file, $this->ena);
    }

    public function test_tekstualni_sloj_pdfa_daje_polja_i_klasifikaciju(): void
    {
        $partner = Partner::create(['organization_id' => $this->org->id, 'name' => 'BTS Brcko', 'normalized_name' => 'bts brcko', 'tax_id' => '4600000000001', 'is_supplier' => true]);
        $doc = $this->document([
            "FAKTURA br. 26-3000-000125\nDatum fakture: 10.12.2026\nRok placanja: 09.01.2027\nIzdavalac: BTS Brcko JIB: 4600000000001\nKupac: Wings Media JIB: 4600000000000\n"
            ."IBAN: BA39 1610 0000 0000 0011\nOsnovica: 800,00 KM\nPDV 17%: 136,00 KM\nUkupno za placanje: 936,00 KM",
        ]);

        $done = app(DocumentPipeline::class)->run($doc, queueOcr: false);

        $this->assertTrue($done);
        $doc->refresh();
        $this->assertSame(Document::STATUS_RECOGNIZED, $doc->status);
        $this->assertSame('invoice', $doc->type);
        $this->assertSame('in', $doc->direction);
        $this->assertSame('26-3000-000125', $doc->number);
        $this->assertSame('2026-12-10', $doc->document_date->toDateString());
        $this->assertSame('2027-01-09', $doc->due_date->toDateString());
        $this->assertSame('BAM', $doc->currency);
        $this->assertSame('936.0000', $doc->total_amount);
        $this->assertSame($partner->id, $doc->partner_id);
        $this->assertSame('pdf_text', $doc->pages()->first()->text_source);
        $this->assertDatabaseHas('extracted_fields', ['document_id' => $doc->id, 'field' => 'tax_amount', 'value' => '136.0000', 'source' => 'rules']);
        $this->assertSame(0, OcrJob::count());
    }

    public function test_slika_bez_ocr_a_ostaje_zaprimljena_i_ceka(): void
    {
        $this->app->instance(OcrAdapter::class, new NullAdapter);
        $img = imagecreatetruecolor(100, 60);
        imagefilledrectangle($img, 0, 0, 100, 60, imagecolorallocate($img, 255, 255, 255));
        ob_start();
        imagepng($img);
        $doc = $this->document([], 'png', (string) ob_get_clean());

        $done = app(DocumentPipeline::class)->run($doc);

        $this->assertFalse($done);
        $this->assertSame(Document::STATUS_RECEIVED, $doc->refresh()->status);
        $this->assertTrue($doc->isAwaitingOcr());
        Queue::assertPushed(ProcessOcrJob::class, 1);
        $job = OcrJob::first();

        // lokalni adapter nije dostupan: posao ostaje u redu za radnika, nema polja
        (new ProcessOcrJob($job->id))->handle(app(OcrAdapter::class), app(WorkerQueue::class), app(PageRenderer::class), app(DocumentPipeline::class));
        $this->assertSame(OcrJob::STATUS_QUEUED, $job->refresh()->status);
        $this->assertSame('worker', $job->adapter);
        $this->assertSame(0, $doc->fields()->count());
    }

    public function test_prekinut_ocr_ne_proizvodi_polja_ni_zaglavlje(): void
    {
        $doc = $this->document(['']); // PDF bez teksta
        app(DocumentPipeline::class)->run($doc, queueOcr: false);
        $job = OcrJob::firstOrFail();
        $queue = app(WorkerQueue::class);
        config(['documents.ocr_max_attempts' => 1]);

        $leased = $queue->lease(1, 'worker');
        $this->assertCount(1, $leased);
        $queue->fail($leased[0], 'OCR prekinut', $leased[0]->lease_token);

        $this->assertSame(OcrJob::STATUS_PERMANENT_FAILURE, $job->refresh()->status);
        $done = app(DocumentPipeline::class)->continueAfterOcr($doc);
        $this->assertFalse($done);
        $this->assertSame(Document::STATUS_RECEIVED, $doc->refresh()->status);
        $this->assertNull($doc->total_amount);
        $this->assertSame(0, $doc->fields()->count());
        $this->assertSame(0, \App\Models\Invoice::count());
    }

    public function test_zakup_ocr_posla_sa_pogresnim_tokenom_ne_prolazi(): void
    {
        $doc = $this->document(['']);
        app(DocumentPipeline::class)->run($doc, queueOcr: false);
        $queue = app(WorkerQueue::class);
        $job = $queue->lease(1, 'worker')[0];

        $this->assertFalse($queue->complete($job, 'pogresan-token', \App\Domain\Ocr\OcrResult::empty('x')));
        $this->assertTrue($queue->complete($job, $job->lease_token, new \App\Domain\Ocr\OcrResult('UKUPNO 10,00 KM', [], 0.9, 'srp_latn'), '5.3'));
        $this->assertSame(OcrJob::STATUS_DONE, $job->refresh()->status);
        $this->assertSame('5.3', $job->tool_version);
    }

    public function test_isti_broj_i_partner_oznacava_moguci_duplikat_bez_spajanja(): void
    {
        Partner::create(['organization_id' => $this->org->id, 'name' => 'BTS', 'normalized_name' => 'bts', 'tax_id' => '4600000000001', 'is_supplier' => true]);
        $text = "FAKTURA br. 26-3000-000125\nDatum: 10.12.2026\nIzdavalac JIB 4600000000001\nKupac JIB 4600000000000\nUkupno za placanje: 936,00 KM";
        $a = $this->document([$text]);
        $b = $this->document([$text, 'Druga verzija istog dokumenta (foto + pdf)']);
        $pipeline = app(DocumentPipeline::class);
        $pipeline->run($a, queueOcr: false);
        $pipeline->run($b, queueOcr: false);

        $this->assertSame($a->id, $b->refresh()->possible_duplicate_of);
        $this->assertNotSame(Document::STATUS_DUPLICATE, $b->status); // samo prijedlog, odluka je ljudska
        $this->assertCount(1, app(DuplicateHint::class)->forDocument($b));
        $this->assertSame(2, Document::count());
    }
}
