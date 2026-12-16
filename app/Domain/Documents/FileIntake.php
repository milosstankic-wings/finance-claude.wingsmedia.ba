<?php

namespace App\Domain\Documents;

use App\Domain\Audit\Audit;
use App\Models\Organization;
use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Prijem fajla (codex 4.1.1): stvarni tip, veličina, stranice, dimenzije, karantin, SHA-256,
 * original pod nasumičnim ključem. Isti hash u istoj organizaciji ne pravi novi zapis.
 */
class FileIntake
{
    public const SOURCE_UPLOAD = 'upload';

    public const SOURCE_MAIL = 'mail';

    public const SOURCE_ERP = 'erp';

    public const SOURCE_WORKER = 'worker';

    private const MAGIC = [
        'application/pdf' => ['%PDF-'],
        'image/jpeg' => ["\xFF\xD8\xFF"],
        'image/png' => ["\x89PNG\r\n\x1A\n"],
    ];

    public function __construct(
        private readonly PdfInspector $pdf,
        private readonly Audit $audit,
    ) {}

    public function store(UploadedFile|string $input, Organization $organization, ?User $user, string $source = self::SOURCE_UPLOAD, ?string $sourceRef = null): StoredFile
    {
        $path = $input instanceof UploadedFile ? $input->getRealPath() : $input;
        $originalName = $input instanceof UploadedFile ? $input->getClientOriginalName() : basename($input);
        $claimedMime = $input instanceof UploadedFile ? (string) $input->getClientMimeType() : (mime_content_type($path) ?: 'application/octet-stream');

        if (! is_file($path) || ! is_readable($path)) {
            throw new IntakeException('Fajl nije dostupan za čitanje.');
        }

        $size = filesize($path);
        $maxBytes = (int) config('documents.max_size_mb', 25) * 1024 * 1024;
        if ($size === 0) {
            throw new IntakeException('Fajl je prazan.');
        }
        if ($size > $maxBytes) {
            throw new IntakeException(sprintf('Fajl je veći od dozvoljenih %d MB.', config('documents.max_size_mb', 25)));
        }

        $detected = $this->detectMime($path);
        if ($detected === null || ! in_array($detected, config('documents.allowed_mimes', []), true)) {
            throw new IntakeException('Dozvoljeni su PDF, JPEG, PNG i HEIC. Stvarni tip fajla nije prepoznat kao jedan od njih.');
        }

        $sha256 = hash_file('sha256', $path);

        $existing = StoredFile::query()->where('organization_id', $organization->id)->where('sha256', $sha256)->first();
        if ($existing) {
            $existing->duplicateUpload = true;
            $this->audit->record('file.duplicate_upload', $existing, null, ['original_name' => $originalName, 'source' => $source], 'Isti SHA-256 već postoji', $user?->id);

            return $existing;
        }

        [$quarantineStatus, $note, $pages, $width, $height] = $this->inspect($path, $detected);

        $ext = match ($detected) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => 'heic',
        };
        $key = Str::lower(Str::random(2)).'/'.bin2hex(random_bytes(16)).'.'.$ext;
        $disk = Storage::disk(config('documents.disk'));
        $stream = fopen($path, 'rb');
        try {
            $disk->writeStream($key, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return DB::transaction(function () use ($organization, $user, $key, $originalName, $claimedMime, $detected, $size, $sha256, $pages, $width, $height, $source, $sourceRef, $quarantineStatus, $note) {
            $file = StoredFile::create([
                'organization_id' => $organization->id,
                'storage_key' => $key,
                'original_name' => Str::limit($originalName, 250, ''),
                'mime' => $claimedMime,
                'detected_mime' => $detected,
                'size' => $size,
                'sha256' => $sha256,
                'pages' => $pages,
                'width' => $width,
                'height' => $height,
                'source' => $source,
                'source_ref' => $sourceRef,
                'quarantine_status' => $quarantineStatus,
                'quarantine_note' => $note,
                'uploaded_by' => $user?->id,
            ]);
            $this->audit->record('file.stored', $file, null, ['original_name' => $originalName, 'size' => $size, 'detected_mime' => $detected, 'quarantine_status' => $quarantineStatus], null, $user?->id);

            return $file;
        });
    }

    /** Stvarni tip po magic bytes; finfo kao potvrda. Null ako nije podržan. */
    public function detectMime(string $path): ?string
    {
        $fh = fopen($path, 'rb');
        $head = $fh ? (fread($fh, 16) ?: '') : '';
        if ($fh) {
            fclose($fh);
        }
        foreach (self::MAGIC as $mime => $signatures) {
            foreach ($signatures as $sig) {
                if (str_starts_with($head, $sig)) {
                    return $mime;
                }
            }
        }
        // HEIC/HEIF: ISO BMFF, "ftyp" na poziciji 4, brend heic/heix/mif1/heif
        if (strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), ['heic', 'heix', 'hevc', 'mif1', 'heif', 'msf1'], true)) {
            return 'image/heic';
        }

        return null;
    }

    /**
     * @return array{0:string,1:?string,2:?int,3:?int,4:?int} [status karantina, napomena, stranice, širina, visina]
     */
    private function inspect(string $path, string $mime): array
    {
        if ($mime === 'image/heic' || $mime === 'image/heif') {
            return [StoredFile::QUARANTINE_REJECTED, 'HEIC: konverzija nije dostupna, pošalji JPEG ili PNG.', null, null, null];
        }

        if ($mime === 'application/pdf') {
            if ($reason = $this->pdf->activeContentReason($path)) {
                return [StoredFile::QUARANTINE_REJECTED, $reason, null, null, null];
            }
            $pages = $this->pdf->pageCount($path);
            if ($pages === null || $pages < 1) {
                return [StoredFile::QUARANTINE_REJECTED, 'PDF je oštećen ili nečitljiv.', null, null, null];
            }

            return [StoredFile::QUARANTINE_CLEAN, null, $pages, null, null];
        }

        $info = @getimagesize($path);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return [StoredFile::QUARANTINE_REJECTED, 'Slika je oštećena ili nečitljiva.', null, null, null];
        }
        $img = @imagecreatefromstring((string) file_get_contents($path));
        if ($img === false) {
            return [StoredFile::QUARANTINE_REJECTED, 'Slika se ne može dekodirati.', null, $info[0], $info[1]];
        }
        imagedestroy($img);

        return [StoredFile::QUARANTINE_CLEAN, null, 1, $info[0], $info[1]];
    }
}
