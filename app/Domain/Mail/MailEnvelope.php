<?php

namespace App\Domain\Mail;

use Illuminate\Support\Carbon;

final class MailEnvelope
{
    public function __construct(
        public readonly string $providerId,
        public readonly string $messageId,
        public readonly string $fromAddress,
        public readonly string $subject,
        public readonly Carbon $receivedAt,
        public readonly bool $hasAttachments,
    ) {}
}
