<?php

namespace Tests\Feature\Documents;

use App\Domain\Documents\FileIntake;
use App\Domain\Documents\IntakeException;
use App\Domain\Documents\Support\MinimalPdf;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\StoredFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FileIntakeTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private_documents');
        $this->org = Organization::create(['name' => 'Test org', 'tax_id' => '4600000000000']);
    }

    private function tmp(string $name, string $content): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'wf-test-'.bin2hex(random_bytes(4)).'-'.$name;
        file_put_contents($path, $content);

        return $path;
    }

    private function png(int $w = 60, int $h = 40): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefilledrectangle($img, 0, 0, $w, $h, imagecolorallocate($img, 240, 240, 240));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    public function test_pdf_se_prima_sa_stvarnim_tipom_hashom_i_brojem_stranica(): void
    {
        $path = $this->tmp('faktura.pdf', MinimalPdf::build(["FAKTURA br. 1\nUkupno 10,00 KM", 'Strana 2']));

        $file = app(FileIntake::class)->store($path, $this->org, null);

        $this->assertSame('application/pdf', $file->detected_mime);
        $this->assertSame(2, $file->pages);
        $this->assertSame(hash_file('sha256', $path), $file->sha256);
        $this->assertSame(StoredFile::QUARANTINE_CLEAN, $file->quarantine_status);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{2}\/[0-9a-f]{32}\.pdf$/', $file->storage_key);
        Storage::disk('private_documents')->assertExists($file->storage_key);
        $this->assertFalse($file->duplicateUpload);
        $this->assertDatabaseHas('audit_log', ['action' => 'file.stored', 'auditable_id' => $file->id]);
    }

    public function test_isti_hash_ne_pravi_novi_zapis(): void
    {
        $content = MinimalPdf::build(['Ista faktura']);
        $a = app(FileIntake::class)->store($this->tmp('a.pdf', $content), $this->org, null);
        $b = app(FileIntake::class)->store(UploadedFile::fake()->createWithContent('kopija.pdf', $content), $this->org, null);

        $this->assertSame($a->id, $b->id);
        $this->assertTrue($b->duplicateUpload);
        $this->assertSame(1, StoredFile::count());
        $this->assertSame(1, AuditLog::where('action', 'file.duplicate_upload')->count());
    }

    public function test_lazna_ekstenzija_ne_prolazi(): void
    {
        $this->expectException(IntakeException::class);
        app(FileIntake::class)->store($this->tmp('virus.pdf', "MZ\x90\x00 nije pdf"), $this->org, null);
    }

    public function test_prevelik_fajl_se_odbija(): void
    {
        config(['documents.max_size_mb' => 1]);
        $big = MinimalPdf::build([str_repeat('x', 100)]).str_repeat("\n%", 1100 * 1024);
        $this->expectException(IntakeException::class);
        app(FileIntake::class)->store($this->tmp('big.pdf', $big), $this->org, null);
    }

    public function test_heic_se_odbija_s_jasnom_porukom(): void
    {
        $heic = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\x00", 64);
        $file = app(FileIntake::class)->store($this->tmp('slika.heic', $heic), $this->org, null);

        $this->assertSame('image/heic', $file->detected_mime);
        $this->assertSame(StoredFile::QUARANTINE_REJECTED, $file->quarantine_status);
        $this->assertStringContainsString('HEIC', $file->quarantine_note);
        $this->assertStringContainsString('JPEG', $file->quarantine_note);
    }

    public function test_pdf_sa_javascriptom_se_odbija(): void
    {
        $file = app(FileIntake::class)->store($this->tmp('js.pdf', MinimalPdf::build(['x'], withJavaScript: true)), $this->org, null);

        $this->assertSame(StoredFile::QUARANTINE_REJECTED, $file->quarantine_status);
        $this->assertStringContainsString('aktivni sadržaj', $file->quarantine_note);
    }

    public function test_slika_dobija_dimenzije(): void
    {
        $file = app(FileIntake::class)->store($this->tmp('foto.png', $this->png(80, 50)), $this->org, null, FileIntake::SOURCE_MAIL, '<msg-1@test>');

        $this->assertSame('image/png', $file->detected_mime);
        $this->assertSame(80, $file->width);
        $this->assertSame(50, $file->height);
        $this->assertSame(1, $file->pages);
        $this->assertSame('mail', $file->source);
        $this->assertSame('<msg-1@test>', $file->source_ref);
    }

    public function test_ostecena_slika_ide_u_odbijene(): void
    {
        $file = app(FileIntake::class)->store($this->tmp('lose.png', "\x89PNG\r\n\x1A\n".str_repeat("\x00", 40)), $this->org, null);

        $this->assertSame(StoredFile::QUARANTINE_REJECTED, $file->quarantine_status);
    }
}
