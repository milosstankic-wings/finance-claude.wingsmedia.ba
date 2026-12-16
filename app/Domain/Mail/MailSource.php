<?php

namespace App\Domain\Mail;

use Illuminate\Support\Carbon;

/**
 * Izvor poruka (Graph, kasnije Gmail ili IMAP). Samo čitanje: ne briše, ne premješta, ne označava poruke.
 */
interface MailSource
{
    public function name(): string;

    /**
     * Poruke s prilozima od zadatog trenutka, najstarije prve.
     *
     * @return iterable<int, MailEnvelope>
     */
    public function messages(string $mailbox, Carbon $since): iterable;

    /**
     * @return list<MailAttachmentInfo>
     */
    public function attachments(string $mailbox, string $providerId): array;

    /** Sadržaj priloga kao bajtovi. */
    public function download(string $mailbox, string $providerId, string $attachmentId): string;
}
