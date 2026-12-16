<?php

namespace Tests\Feature\Documents;

use App\Domain\Documents\DocumentService;
use App\Domain\Documents\FileIntake;
use App\Domain\Documents\IntakeException;
use App\Domain\Documents\Support\MinimalPdf;
use App\Models\Document;
use App\Models\Organization;
use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentServiceTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $ena;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private_documents');
        $this->org = Organization::create(['name' => 'Test org', 'tax_id' => '4600000000000']);
        $this->ena = User::create(['name' => 'Ena', 'email' => 'ena@test.local', 'password' => 'secret-pass-123', 'organization_id' => $this->org->id]);
    }

    private function storedPdf(array $pages): StoredFile
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'wf-'.bin2hex(random_bytes(4)).'.pdf';
        file_put_contents($path, MinimalPdf::build($pages));

        return app(FileIntake::class)->store($path, $this->org, $this->ena);
    }

    public function test_dokument_dobija_stranicu_po_stranici_pdfa(): void
    {
        $doc = app(DocumentService::class)->createFromFile($this->storedPdf(['A', 'B', 'C']), $this->ena);

        $this->assertSame(Document::STATUS_RECEIVED, $doc->status);
        $this->assertSame('unknown', $doc->type);
        $this->assertSame([1, 2, 3], $doc->pages()->pluck('source_page_no')->all());
        $this->assertSame($this->ena->id, $doc->created_by);
    }

    public function test_odbijen_fajl_ne_moze_postati_dokument(): void
    {
        $file = $this->storedPdf(['x']);
        $file->update(['quarantine_status' => StoredFile::QUARANTINE_REJECTED, 'quarantine_note' => 'test']);

        $this->expectException(IntakeException::class);
        app(DocumentService::class)->createFromFile($file, $this->ena);
    }

    public function test_okretanje_slaganje_i_razdvajanje_cuvaju_original(): void
    {
        $file = $this->storedPdf(['F1 strana 1', 'F1 strana 2', 'F2 strana 1']);
        $hashBefore = hash_file('sha256', Storage::disk('private_documents')->path($file->storage_key));
        $service = app(DocumentService::class);
        $doc = $service->createFromFile($file, $this->ena);
        $pages = $doc->pages()->get();

        $service->rotate($pages[2], 90, $this->ena);
        $this->assertSame(90, $pages[2]->refresh()->rotation);

        $service->reorder($doc, [$pages[2]->id, $pages[0]->id, $pages[1]->id], $this->ena);
        $this->assertSame([3, 1, 2], $doc->pages()->pluck('source_page_no')->all());

        $children = $service->split($doc, [[$pages[0]->id, $pages[1]->id], [$pages[2]->id]], $this->ena);
        $this->assertCount(2, $children);
        $this->assertSame(Document::STATUS_SPLIT, $doc->refresh()->status);
        $this->assertSame([1, 2], $children[0]->pages()->pluck('source_page_no')->all());
        $this->assertSame([3], $children[1]->pages()->pluck('source_page_no')->all());
        $this->assertSame(90, $children[1]->pages()->first()->rotation);
        $this->assertSame($doc->id, $children[1]->parent_document_id);
        $this->assertSame($file->id, $children[0]->file_id);

        // original nepromijenjen i stranice originala netaknute
        $this->assertSame($hashBefore, hash_file('sha256', Storage::disk('private_documents')->path($file->storage_key)));
        $this->assertSame(3, $doc->pages()->count());
        $this->assertDatabaseHas('audit_log', ['action' => 'document.split', 'auditable_id' => $doc->id]);
    }

    public function test_spajanje_dva_dokumenta_u_jedan(): void
    {
        $service = app(DocumentService::class);
        $a = $service->createFromFile($this->storedPdf(['Foto 1']), $this->ena);
        $b = $service->createFromFile($this->storedPdf(['Foto 2']), $this->ena);

        $merged = $service->merge([$a, $b], $this->ena);

        $this->assertSame(2, $merged->pages()->count());
        $this->assertSame(Document::STATUS_SPLIT, $a->refresh()->status);
        $this->assertSame(Document::STATUS_SPLIT, $b->refresh()->status);
        $this->assertSame(2, $merged->links()->where('relation', 'source')->count());
    }

    public function test_promjena_zaglavlja_pravi_novu_verziju_i_revizijski_zapis(): void
    {
        $service = app(DocumentService::class);
        $doc = $service->createFromFile($this->storedPdf(['x']), $this->ena);

        $service->updateHeader($doc, ['number' => 'F-1', 'total_amount' => '100.00'], $this->ena, 'Ručna ispravka');
        $service->updateHeader($doc, ['number' => 'F-1'], $this->ena); // bez promjene

        $this->assertSame(2, $doc->refresh()->version);
        $this->assertDatabaseHas('audit_log', ['action' => 'document.header_changed', 'auditable_id' => $doc->id, 'reason' => 'Ručna ispravka']);
    }
}
