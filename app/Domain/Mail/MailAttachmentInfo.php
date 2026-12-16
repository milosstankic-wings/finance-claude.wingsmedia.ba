<?php

namespace App\Domain\Mail;

final class MailAttachmentInfo
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $contentType,
        public readonly int $size,
    ) {}
}
