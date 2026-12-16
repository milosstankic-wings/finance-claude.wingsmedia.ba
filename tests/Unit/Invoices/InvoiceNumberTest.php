<?php

namespace Tests\Unit\Invoices;

use App\Domain\Invoices\InvoiceNumber;
use PHPUnit\Framework\TestCase;

class InvoiceNumberTest extends TestCase
{
    public function test_isti_broj_u_razlicitim_zapisima_daje_isti_kljuc(): void
    {
        $expected = InvoiceNumber::normalize('26 3000 000125');
        $this->assertSame('26/3000/125', $expected);
        $this->assertSame($expected, InvoiceNumber::normalize('26-3000-125'));
        $this->assertSame($expected, InvoiceNumber::normalize('26/3000/000125'));
        $this->assertSame($expected, InvoiceNumber::normalize('  26 / 3000 / 0125 '));
        $this->assertSame($expected, InvoiceNumber::normalize('26.3000.125'));
    }

    public function test_slova_se_cuvaju_i_podizu_u_velika(): void
    {
        $this->assertSame('RN/26/3000/125', InvoiceNumber::normalize('rn 26-3000-000125'));
        $this->assertSame('INV/2026/2041', InvoiceNumber::normalize('INV-2026-2041'));
        $this->assertSame('TO/2026/92', InvoiceNumber::normalize('TO/2026/0092'));
        $this->assertSame('RN125', InvoiceNumber::normalize('RN000125'));
    }

    public function test_razliciti_brojevi_ostaju_razliciti(): void
    {
        $this->assertNotSame(InvoiceNumber::normalize('26-3000-125'), InvoiceNumber::normalize('26-3000-126'));
        $this->assertNotSame(InvoiceNumber::normalize('26-3000-125'), InvoiceNumber::normalize('26-3001-125'));
    }

    public function test_prazno_i_nule(): void
    {
        $this->assertSame('', InvoiceNumber::normalize(null));
        $this->assertSame('', InvoiceNumber::normalize('   '));
        $this->assertSame('0/5', InvoiceNumber::normalize('000-05'));
    }
}
