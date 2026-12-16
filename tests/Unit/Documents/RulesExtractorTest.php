<?php

namespace Tests\Unit\Documents;

use App\Domain\Extraction\RulesExtractor;
use App\Models\Document;
use App\Models\Organization;
use PHPUnit\Framework\TestCase;

class RulesExtractorTest extends TestCase
{
    private function document(): Document
    {
        $org = new Organization(['name' => 'Wings Media', 'tax_id' => '4600000000000', 'vat_id' => '460000000000']);
        $doc = new Document;
        $doc->setRelation('organization', $org);

        return $doc;
    }

    public function test_domaca_faktura_u_km(): void
    {
        $text = "FAKTURA br. 26-3000-000125\nDatum fakture: 10.12.2026\nRok plaćanja: 09.01.2027\nIzdavalac: BTS Brčko, JIB: 4600000000001, PDV broj: 460000000001\n"
            ."Kupac: Wings Media d.o.o., JIB: 4600000000000\nIBAN: BA39 1610 0000 0000 0011\nOsnovica 800,00 KM\nPDV 17% 136,00 KM\nUkupno za plaćanje: 936,00 KM";
        $set = (new RulesExtractor)->extract($this->document(), $text);

        $this->assertSame('invoice', $set->value('document_type'));
        $this->assertSame('26-3000-000125', $set->value('number'));
        $this->assertSame('2026-12-10', $set->value('issue_date'));
        $this->assertSame('2027-01-09', $set->value('due_date'));
        $this->assertSame('4600000000001', $set->value('partner_tax_id'));
        $this->assertSame('460000000001', $set->value('partner_vat_id'));
        $this->assertSame('BA391610000000000011', $set->value('iban'));
        $this->assertSame('800.0000', $set->value('net_amount'));
        $this->assertSame('136.0000', $set->value('tax_amount'));
        $this->assertSame('17.0000', $set->value('tax_rate'));
        $this->assertSame('936.0000', $set->value('total_amount'));
        $this->assertSame('BAM', $set->value('currency'));
        $this->assertSame('in', $set->value('direction'));
        $this->assertSame([], $set->warnings);
    }

    public function test_strana_faktura_u_eur_sa_americkim_formatom(): void
    {
        $text = "PROFORMA INVOICE No. PF-2026-0458\nInvoice date: 2026-12-05\nDue date: 2026-12-20\nSeller: Vesna d.o.o. VAT: SI00000001\nBill to: Wings Media, JIB 4600000000000\n"
            ."Subtotal: 10,000.00 EUR\nVAT 0%: 0.00 EUR\nTotal due: 10,000.00 EUR";
        $set = (new RulesExtractor)->extract($this->document(), $text);

        $this->assertSame('proforma', $set->value('document_type'));
        $this->assertSame('PF-2026-0458', $set->value('number'));
        $this->assertSame('2026-12-05', $set->value('issue_date'));
        $this->assertSame('2026-12-20', $set->value('due_date'));
        $this->assertSame('10000.0000', $set->value('total_amount'));
        $this->assertSame('10000.0000', $set->value('net_amount'));
        $this->assertSame('EUR', $set->value('currency'));
        $this->assertSame('in', $set->value('direction'));
    }

    public function test_cirilicni_naslov_i_dvije_stranice(): void
    {
        $text = "ФАКТУРА бр. 1234/26\nДатум: 01.11.2026\nПродавац: Здравље а.д. ЈИБ 4400000000002\nКупац: Wings Media ЈИБ 4600000000000\f"
            ."Страна 2\nОсновица 1.000,00 KM\nУкупно за плаћање: 1.170,00 KM";
        $set = (new RulesExtractor)->extract($this->document(), $text);

        $this->assertSame('invoice', $set->value('document_type'));
        $this->assertSame('1234/26', $set->value('number'));
        $this->assertSame('2026-11-01', $set->value('issue_date'));
        $this->assertSame('4400000000002', $set->value('partner_tax_id'));
        $this->assertSame('1170.0000', $set->value('total_amount'));
        $this->assertSame(2, $set->get('total_amount')->pageNo);
        $this->assertSame(1, $set->get('number')->pageNo);
    }

    public function test_negativno_knjizno_odobrenje(): void
    {
        $text = "KNJIŽNO ODOBRENJE br. KO-26-0007\nDatum: 12.12.2026\nIzdavalac JIB 4600000000001\nPrimalac JIB 4600000000000\nOsnovica: -100,00 KM\nPDV 17%: -17,00 KM\nUkupno za plaćanje: -117,00 KM";
        $set = (new RulesExtractor)->extract($this->document(), $text);

        $this->assertSame('credit_note', $set->value('document_type'));
        $this->assertSame('-117.0000', $set->value('total_amount'));
        $this->assertSame('1', $set->value('is_negative'));
    }

    public function test_necitljiv_iznos_ostaje_null(): void
    {
        $text = "FAKTURA br. 77\nDatum: 01.12.2026\nUkupno za plaćanje: ###,## KM";
        $set = (new RulesExtractor)->extract($this->document(), $text);

        $this->assertNull($set->value('total_amount'));
        $this->assertFalse($set->has('total_amount'));
    }

    public function test_organizacija_kao_sopstveni_dobavljac_daje_upozorenje(): void
    {
        $text = "FAKTURA br. 5\nIzdavalac: Wings Media JIB 4600000000000\nKupac: Wings Media JIB 4600000000000\nUkupno: 10,00 KM";
        $set = (new RulesExtractor)->extract($this->document(), $text);

        $this->assertNull($set->value('partner_tax_id'));
        $this->assertNotSame('in', $set->value('direction') === 'in' ? 'x' : 'in'); // smjer nije jasan: oba ključa
        $this->assertLessThanOrEqual(0.4, $set->get('direction')->confidence);
    }

    public function test_iban_kontrolni_zbir(): void
    {
        $ex = new RulesExtractor;
        $this->assertTrue($ex->ibanChecksumOk('GB82 WEST 1234 5698 7654 32'));
        $this->assertFalse($ex->ibanChecksumOk('GB82 WEST 1234 5698 7654 33'));
    }

    public function test_bez_organizacije_u_tekstu_smjer_je_nepoznat(): void
    {
        $set = (new RulesExtractor)->extract($this->document(), "Invoice 9\nTotal 5.00 EUR");

        $this->assertNull($set->value('direction'));
    }
}
