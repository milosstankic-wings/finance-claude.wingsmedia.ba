<?php

namespace App\Domain\Invoices;

use App\Models\Invoice;

final class DuplicateCheckResult
{
    /** @var list<array{invoice: Invoice, level: string, reason: string}> */
    private array $matches = [];

    public function add(Invoice $invoice, string $level, string $reason): void
    {
        $this->matches[] = ['invoice' => $invoice, 'level' => $level, 'reason' => $reason];
    }

    public function has(int $invoiceId): bool
    {
        foreach ($this->matches as $m) {
            if ($m['invoice']->id === $invoiceId) {
                return true;
            }
        }

        return false;
    }

    public function isBlocking(): bool
    {
        foreach ($this->matches as $m) {
            if ($m['level'] === DuplicateDetector::BLOCKING) {
                return true;
            }
        }

        return false;
    }

    public function hasPossible(): bool
    {
        foreach ($this->matches as $m) {
            if ($m['level'] === DuplicateDetector::POSSIBLE) {
                return true;
            }
        }

        return false;
    }

    public function isClean(): bool
    {
        return $this->matches === [];
    }

    /** @return list<array{invoice: Invoice, level: string, reason: string}> */
    public function all(): array
    {
        return $this->matches;
    }

    public function firstBlocking(): ?Invoice
    {
        foreach ($this->matches as $m) {
            if ($m['level'] === DuplicateDetector::BLOCKING) {
                return $m['invoice'];
            }
        }

        return null;
    }
}
