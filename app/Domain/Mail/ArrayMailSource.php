<?php

namespace App\Domain\Mail;

use Illuminate\Support\Carbon;

/** Izvor iz niza: za testove i demo bez stvarnog sandučeta. */
class ArrayMailSource implements MailSource
{
    /**
     * @param  array<string, list<array{envelope: MailEnvelope, attachments: list<array{info: MailAttachmentInfo, bytes: string}>}>>  $mailboxes
     */
    public function __construct(private array $mailboxes = []) {}

    public function add(string $mailbox, MailEnvelope $envelope, array $attachments = []): self
    {
        $this->mailboxes[$mailbox][] = ['envelope' => $envelope, 'attachments' => $attachments];

        return $this;
    }

    public function name(): string
    {
        return 'array';
    }

    public function messages(string $mailbox, Carbon $since): iterable
    {
        foreach ($this->mailboxes[$mailbox] ?? [] as $m) {
            if ($m['envelope']->receivedAt->gte($since)) {
                yield $m['envelope'];
            }
        }
    }

    public function attachments(string $mailbox, string $providerId): array
    {
        return array_map(fn ($a) => $a['info'], $this->find($mailbox, $providerId)['attachments'] ?? []);
    }

    public function download(string $mailbox, string $providerId, string $attachmentId): string
    {
        foreach ($this->find($mailbox, $providerId)['attachments'] ?? [] as $a) {
            if ($a['info']->id === $attachmentId) {
                return $a['bytes'];
            }
        }
        throw new \RuntimeException('Nema priloga '.$attachmentId);
    }

    private function find(string $mailbox, string $providerId): ?array
    {
        foreach ($this->mailboxes[$mailbox] ?? [] as $m) {
            if ($m['envelope']->providerId === $providerId) {
                return $m;
            }
        }

        return null;
    }
}
