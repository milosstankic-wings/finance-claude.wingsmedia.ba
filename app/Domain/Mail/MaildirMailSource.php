<?php

namespace App\Domain\Mail;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sanduče na istom hostingu, čitano s diska (Maildir): bez lozinke i bez mreže. Samo čitanje.
 * Adresa je javna, pa se prilozi uzimaju samo od poznatih pošiljalaca; ostale poruke se samo evidentiraju.
 */
class MaildirMailSource implements MailSource
{
    /** @var array{0:string, 1:MimeMessage}|null posljednja pročitana poruka */
    private ?array $last = null;

    /** @param list<string> $trustedSenders adrese ili domeni */
    public function __construct(private readonly string $root, private readonly array $trustedSenders) {}

    public function name(): string
    {
        return 'maildir';
    }

    public function messages(string $mailbox, Carbon $since): iterable
    {
        $files = [];
        foreach (['new', 'cur'] as $folder) {
            $dir = $this->directory($mailbox).'/'.$folder;
            foreach (is_dir($dir) ? scandir($dir) : [] as $file) {
                if ($file[0] !== '.' && is_file("$dir/$file") && filemtime("$dir/$file") >= $since->getTimestamp()) {
                    $files["$folder/$file"] = filemtime("$dir/$file");
                }
            }
        }
        asort($files);
        foreach ($files as $id => $time) {
            $message = $this->read($mailbox, $id);
            $from = $message->from();
            yield new MailEnvelope(
                providerId: $id,
                messageId: Str::limit($message->header('Message-ID') ?: 'maildir:'.self::uniqueName($id), 250, ''),
                fromAddress: Str::limit($from, 250, ''),
                subject: $message->header('Subject'),
                receivedAt: Carbon::createFromTimestamp($time),
                hasAttachments: $message->attachments !== [] && $this->trusted($from),
            );
        }
    }

    public function attachments(string $mailbox, string $providerId): array
    {
        return array_map(
            fn (array $a, int $i) => new MailAttachmentInfo((string) $i, $a['name'], $a['type'], strlen($a['bytes'])),
            $this->read($mailbox, $providerId)->attachments,
            array_keys($this->read($mailbox, $providerId)->attachments),
        );
    }

    public function download(string $mailbox, string $providerId, string $attachmentId): string
    {
        return $this->read($mailbox, $providerId)->attachments[(int) $attachmentId]['bytes'] ?? throw new RuntimeException('Prilog ne postoji.');
    }

    public function trusted(string $from): bool
    {
        foreach ($this->trustedSenders as $sender) {
            $sender = strtolower($sender);
            if ($sender !== '' && ($from === $sender || str_ends_with($from, '@'.$sender) || str_ends_with($from, '.'.$sender))) {
                return true;
            }
        }

        return false;
    }

    private function read(string $mailbox, string $id): MimeMessage
    {
        $key = $mailbox.'|'.$id;
        if (($this->last[0] ?? null) !== $key) {
            $raw = @file_get_contents($this->directory($mailbox).'/'.$id);
            if ($raw === false) {
                throw new RuntimeException('Poruka se ne može pročitati.');
            }
            $this->last = [$key, MimeMessage::parse($raw)];
        }

        return $this->last[1];
    }

    private function directory(string $mailbox): string
    {
        if (! preg_match('/^[a-z0-9._-]+@[a-z0-9.-]+$/i', $mailbox) || str_contains($mailbox, '..')) {
            throw new RuntimeException('Neispravna adresa sandučeta.');
        }
        [$local, $domain] = explode('@', $mailbox);
        $dir = rtrim($this->root, '/')."/$domain/$local";
        if (! is_dir($dir)) {
            throw new RuntimeException("Sanduče $mailbox ne postoji na ovom serveru.");
        }

        return $dir;
    }

    /** Ime fajla bez zastavica: mijenja se kad poruka pređe iz „new“ u „cur“. */
    private static function uniqueName(string $id): string
    {
        return explode(':', basename($id))[0];
    }
}
