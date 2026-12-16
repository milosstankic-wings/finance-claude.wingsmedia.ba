<?php

namespace Tests\Unit;

use App\Domain\Money\Money;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_parsira_oba_decimalna_formata_i_zagrade_kao_negativno(): void
    {
        $this->assertSame('1234.5600', Money::parse('1.234,56'));
        $this->assertSame('1234.5600', Money::parse('1,234.56'));
        $this->assertSame('1234.5600', Money::parse('1234.56'));
        $this->assertSame('12.5000', Money::parse('12,5'));
        $this->assertSame('-41.1100', Money::parse('-41,11'));
        $this->assertSame('-100.0000', Money::parse('(100,00)'));
        $this->assertSame('10000.0000', Money::parse('10.000'));
        $this->assertSame('2832.0000', Money::parse('2832'));
        $this->assertSame('468.5000', Money::parse('468.5000'), 'četiri decimale iz baze nisu hiljade');
        $this->assertSame('-0.1200', Money::parse('-0.1200'));
        $this->assertSame('10.0000', Money::fromMachine('10.000'), 'u ERP paketu tačka je uvijek decimalna');
        $this->assertSame('1234.5600', Money::fromMachine('1.234,56'));
        $this->assertNull(Money::fromMachine(null));
    }

    public function test_necitljiv_iznos_je_null_nikad_nula(): void
    {
        $this->assertNull(Money::parse(''));
        $this->assertNull(Money::parse(null));
        $this->assertNull(Money::parse('abc'));
        $this->assertNull(Money::parse('12,34,56x'));
    }

    public function test_aritmetika_je_decimalna(): void
    {
        $this->assertSame('0.3000', Money::add('0.1', '0.2'));
        $this->assertSame('7000.0000', Money::sub('10000', '3000'));
        $this->assertSame('2.68', Money::round('2.675'));
        $this->assertSame('-2.68', Money::round('-2.675'));
        $this->assertSame('15000.0000', Money::min('40000', '15000', '65000'));
        $this->assertSame('0.0000', Money::max('0', '-5000'));
    }

    public function test_format_je_po_domacem_pravilu(): void
    {
        $this->assertSame('1.234,50 KM', Money::format('1234.5'));
        $this->assertSame('−71.852,39 KM', Money::format('-71852.39'));
        $this->assertSame('10.000,00 EUR', Money::format('10000', 'EUR'));
        $this->assertSame('nedostupno', Money::format(null));
    }
}
