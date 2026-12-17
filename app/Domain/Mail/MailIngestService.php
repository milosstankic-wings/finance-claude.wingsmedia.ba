<?php

namespace App\Domain\Mail;

use App\Domain\Banking\ImportException;
use App\Domain\Banking\Parsers\ParseException;
use App\Domain\Banking\StatementImportService;
use App\Domain\Documents\DocumentPipeline;
use App\Domain\Documents\DocumentService;
use App\Domain\Documents\FileIntake;
use App\Domain\Documents\IntakeException;
use App\Models\IntegrationHealth;
use App\Models\MailAttachment;
use App\Models\MailMessage;
use App\Models\Organization;
use App\Models\StoredFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Prijem iz mejla: svaka poruka jednom (mailbox + Message-ID), prilozi u karantin, izvodi u uvoz s kontrolama,
 * fakture u Enin inbox, ostalo samo evidentirano. Poruke se ne brišu ni ne mijenjaju.
 */
class MailIngestService
{
    public const CLASS_STATEMENT = 'statement';

    public const CLASS_INVOICE = 'invoice';

    public const CLASS_OTHER = 'other';

    public function __construct(
        private readonly MailSource $source,
        private readonly FileIntake $intake,
        private readonly DocumentService $documents,
        private readonly DocumentPipeline $pipeline,
    ) {}

    /**
     * @return array{messages: int, statements: int, invoices: int, other: int, failed: int}
     */
    public function run(Organization $organization, ?array $mailboxes = null): array
    {
        $mailboxes ??= config('mail_ingest.mailboxes', []);
        $result = ['messages' => 0, 'statements' => 0, 'invoices' => 0, 'other' => 0, 'failed' => 0];
        $error = null;

        foreach ($mailboxes as $mailbox) {
            try {
                $since = $this->since($organization, $mailbox);
                foreach ($this->source->messages($mailbox, $since) as $envelope) {
                    if (MailMessage::where('mailbox', $mailbox)->where('message_id', $envelope->messageId)->exists()) {
                        continue;
                    }
                    $result['messages']++;
                    $outcome = $this->process($organization, $mailbox, $envelope);
                    $result[$outcome]++;
                }
            } catch (Throwable $e) {
                $error = sprintf('%s: %s', $mailbox, $e->getMessage());
                Log::warning('mail_ingest: '.$error);
                $result['failed']++;
            }
        }

        IntegrationHealth::updateOrCreate(['integration' => 'mail_ingest'], [
            'status' => $error ? 'error' : ($result['failed'] ? 'warning' : 'ok'),
            'last_attempt_at' => now(),
            'last_success_at' => $error ? IntegrationHealth::where('integration', 'mail_ingest')->value('last_success_at') : now(),
            'message' => $error ?? sprintf('%d novih poruka: %d izvoda, %d faktura, %d ostalo, %d neuspjelih', $result['messages'], $result['statements'], $result['invoices'], $result['other'], $result['failed']),
        ]);

        return $result;
    }

    /** Od posljednje primljene poruke u tom sandučetu (s preklapanjem od jednog dana), inače lookback. */
    private function since(Organization $organization, string $mailbox): Carbon
    {
        $last = MailMessage::where('organization_id', $organization->id)->where('mailbox', $mailbox)->max('received_at');

        return $last ? Carbon::parse($last)->subDay() : now()->subDays((int) config('mail_ingest.lookback_days', 14));
    }

    /** @return 'statements'|'invoices'|'other'|'failed' */
    private function process(Organization $organization, string $mailbox, MailEnvelope $envelope): string
    {
        $classification = $this->classify($mailbox, $envelope, []);
        $message = MailMessage::create([
            'organization_id' => $organization->id, 'mailbox' => $mailbox, 'message_id' => $envelope->messageId, 'provider_id' => $envelope->providerId,
            'from_address' => $envelope->fromAddress, 'subject' => Str::limit($envelope->subject, 490), 'received_at' => $envelope->receivedAt,
            'classification' => $classification, 'status' => 'new',
        ]);
        if (! $envelope->hasAttachments || Str::contains(mb_strtolower($envelope->subject), config('mail_ingest.ignored_subjects', []))) {
            $message->update(['status' => 'ignored', 'classification' => self::CLASS_OTHER]);

            return 'other';
        }

        $failed = 0;
        $processed = 0;
        try {
            $attachments = $this->source->attachments($mailbox, $envelope->providerId);
        } catch (Throwable $e) {
            $message->update(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 490)]);

            return 'failed';
        }
        foreach ($attachments as $info) {
            $ext = strtolower(pathinfo($info->name, PATHINFO_EXTENSION));
            if (! in_array($ext, config('mail_ingest.attachment_extensions', []), true)) {
                MailAttachment::create(['mail_message_id' => $message->id, 'name' => Str::limit($info->name, 250), 'mime' => $info->contentType, 'status' => 'skipped']);

                continue;
            }
            if ($info->size > (int) config('mail_ingest.max_attachment_mb', 20) * 1024 * 1024) {
                MailAttachment::create(['mail_message_id' => $message->id, 'name' => Str::limit($info->name, 250), 'mime' => $info->contentType, 'status' => 'skipped']);
                $failed++;

                continue;
            }
            $attachment = MailAttachment::create(['mail_message_id' => $message->id, 'name' => Str::limit($info->name, 250), 'mime' => $info->contentType, 'status' => 'new']);
            $attachmentClass = $classification === self::CLASS_OTHER ? $this->classify($mailbox, $envelope, [$info->name]) : $classification;
            $tmpDir = storage_path('app/tmp/mail/'.$message->id);
            if (! is_dir($tmpDir)) {
                mkdir($tmpDir, 0770, true);
            }
            $tmp = $tmpDir.'/'.preg_replace('/[^A-Za-z0-9._-]+/', '_', $info->name);
            try {
                file_put_contents($tmp, $this->source->download($mailbox, $envelope->providerId, $info->id));
                $this->handle($organization, $message, $attachment, $attachmentClass, $tmp);
                $processed++;
            } catch (IntakeException|ImportException|ParseException $e) {
                $attachment->update(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 490)]);
                $failed++;
            } catch (Throwable $e) {
                $attachment->update(['status' => 'failed', 'error' => Str::limit('Greška: '.$e->getMessage(), 490)]);
                Log::warning('mail_ingest: prilog nije obrađen', ['message' => $message->id, 'error' => $e->getMessage()]);
                $failed++;
            } finally {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
                @rmdir($tmpDir);
            }
            if ($attachmentClass !== self::CLASS_OTHER && $classification === self::CLASS_OTHER) {
                $message->classification = $attachmentClass;
            }
        }
        $message->status = $failed > 0 ? 'failed' : ($processed > 0 ? 'processed' : 'ignored');
        $message->error = $failed > 0 ? $message->attachments()->where('status', 'failed')->pluck('error')->filter()->join(' ') ?: null : null;
        $message->save();

        return $failed > 0 ? 'failed' : match ($message->classification) {
            self::CLASS_STATEMENT => 'statements',
            self::CLASS_INVOICE => 'invoices',
            default => 'other',
        };
    }

    /** Izvod → uvoz s kontrolama (idempotentan po hashu); faktura → dokument + cjevovod; ostalo → samo fajl u karantinu. */
    private function handle(Organization $organization, MailMessage $message, MailAttachment $attachment, string $classification, string $path): void
    {
        $ref = 'mail:'.$message->mailbox.':'.$message->id;
        if ($classification === self::CLASS_STATEMENT) {
            $statement = StatementImportService::make()->import($path, null, null, FileIntake::SOURCE_MAIL);
            $attachment->update(['file_id' => $statement->file_id, 'status' => $statement->import_outcome === 'needs_review' ? 'quarantined' : 'processed']);

            return;
        }
        $stored = $this->intake->store($path, $organization, null, FileIntake::SOURCE_MAIL, $ref);
        if ($stored->quarantine_status === StoredFile::QUARANTINE_REJECTED) {
            $attachment->update(['file_id' => $stored->id, 'status' => 'failed', 'error' => $stored->quarantine_note]);
            throw new IntakeException($stored->quarantine_note ?? 'Fajl odbijen u karantinu.');
        }
        if ($classification === self::CLASS_INVOICE) {
            if ($stored->duplicateUpload && $stored->documents()->exists()) {
                $attachment->update(['file_id' => $stored->id, 'status' => 'processed']);

                return; // isti fajl je već dokument: ne pravi novu obavezu
            }
            $document = $this->documents->createFromFile($stored, null, ['source' => 'mail', 'source_ref' => $ref]);
            $this->pipeline->run($document);
            $attachment->update(['file_id' => $stored->id, 'status' => 'processed']);

            return;
        }
        $attachment->update(['file_id' => $stored->id, 'status' => 'quarantined']);
    }

    /** Sanduče → vrsta; zatim pošiljalac banke; zatim ključne riječi u predmetu ili imenu priloga. */
    public function classify(string $mailbox, MailEnvelope $envelope, array $attachmentNames): string
    {
        $local = strtolower(Str::before($mailbox, '@'));
        $byMailbox = config('mail_ingest.mailbox_classification', [])[$local] ?? null;
        if ($byMailbox) {
            return $byMailbox;
        }
        $from = strtolower($envelope->fromAddress);
        foreach (config('mail_ingest.bank_senders', []) as $sender) {
            $sender = strtolower($sender);
            if ($sender !== '' && ($from === $sender || str_ends_with($from, '@'.$sender) || str_ends_with($from, '.'.$sender))) {
                return self::CLASS_STATEMENT;
            }
        }
        $haystack = mb_strtolower($envelope->subject.' '.implode(' ', $attachmentNames));
        foreach (config('mail_ingest.statement_keywords', []) as $kw) {
            if (str_contains($haystack, mb_strtolower($kw))) {
                return self::CLASS_STATEMENT;
            }
        }
        foreach (config('mail_ingest.invoice_keywords', []) as $kw) {
            if (str_contains($haystack, mb_strtolower($kw))) {
                return self::CLASS_INVOICE;
            }
        }

        return self::CLASS_OTHER;
    }
}
