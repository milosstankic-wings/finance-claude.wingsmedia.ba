<?php

namespace Tests\Unit\Banking;

use App\Domain\Banking\Dto\StatementDraft;
use App\Domain\Banking\Parsers\ParserRegistry;
use App\Domain\Banking\Pdf\SimplePdfTextExtractor;
use PHPUnit\Framework\TestCase;

class DailyStatementParsersTest extends TestCase
{
    private function parse(string $fixture, string $parser): StatementDraft
    {
        $text = file_get_contents(__DIR__.'/../../Fixtures/banking/'.$fixture);
        $found = ParserRegistry::default()->find($text);
        $this->assertSame($parser, $found?->name());

        return $found->parse($text, []);
    }

    public function test_nlb_promet_cita_polog_pazara_kartice_i_proviziju(): void
    {
        $d = $this->parse('nlb_promet_v1.txt', 'nlb_promet_pdf_v1');

        $this->assertSame(['9', '2026-01-14', '562-004-00000011-18', '50000.0000'], [$d->statementNumber, $d->statementDate, $d->accountNumber, $d->meta['credit_limit']]);
        $this->assertSame(['1000.0000', '4.0000', '2334.0000', '3330.0000'], [$d->openingBalance, $d->totalDebit, $d->totalCredit, $d->closingBalance]);
        $this->assertSame([['0.0000', '1928.0000'], ['0.0000', '100.0000'], ['4.0000', '0.0000'], ['0.0000', '306.0000']], array_map(fn ($l) => [$l->debit, $l->credit], $d->lines));
        [$deposit, $card, $fee, $buyer] = $d->lines;
        $this->assertSame(['Polog pazara - CDS uredjaj', '3040000001/0', '2026-01-12'], [$deposit->description, $deposit->bankReference, $deposit->valueDate]);
        $this->assertSame(['XX000001', 'XX000001'], [$card->raw['terminal_id'], $fee->raw['terminal_id']]);
        $this->assertSame(['KUPAC JEDAN ULICA 2 ODZAK', '3386000000000019', '1413,1401'], [$buyer->counterpartyName, $buyer->counterpartyAccount, $buyer->description]);
    }

    public function test_asa_cita_stavke_preko_stranica_i_dug_po_okvirnom_kreditu(): void
    {
        $d = $this->parse('asa_v1.txt', 'asa_pdf_v1');

        $this->assertSame([], $d->warnings);
        $this->assertSame(['10', '2026-01-14', '134-001-00000011-40'], [$d->statementNumber, $d->statementDate, $d->accountNumber]);
        $this->assertSame(['0.0000', '3100.0000', '3100.0000', '0.0000'], [$d->openingBalance, $d->totalDebit, $d->totalCredit, $d->closingBalance]);
        $this->assertSame(['100000.0000', '55211.5900'], [$d->meta['credit_limit'], $d->meta['credit_drawn']]);
        $this->assertSame([['0.0000', '3000.5000'], ['0.0000', '99.5000'], ['2000.0000', '0.0000'], ['1098.6000', '0.0000'], ['1.4000', '0.0000']], array_map(fn ($l) => [$l->debit, $l->credit], $d->lines));
        $this->assertSame(['Kupac Dva', '3380000000000002', '1648260000000002-4', 'predračun 26-0101-000002', '2026-01-14'],
            [$d->lines[1]->counterpartyName, $d->lines[1]->counterpartyAccount, $d->lines[1]->bankReference, $d->lines[1]->description, $d->lines[1]->valueDate]);
        $this->assertSame('STRANI DOBAVLJAC AS', $d->lines[3]->counterpartyName);
        $this->assertNull($d->lines[4]->counterpartyName);
    }

    public function test_asa_prijavi_stavku_koja_nedostaje(): void
    {
        $text = file_get_contents(__DIR__.'/../../Fixtures/banking/asa_v1.txt');
        $text = str_replace('Ukupno stavki duguje:  3', 'Ukupno stavki duguje:  4', $text);
        $this->assertStringContainsString('dugovnih', implode(' ', ParserRegistry::default()->find($text)->parse($text, [])->warnings));
    }

    public function test_asa_vrsta_javnog_prihoda_ide_uz_svoju_uplatu_a_ne_u_naziv_sljedece(): void
    {
        $text = file_get_contents(__DIR__.'/../../Fixtures/banking/asa_v1.txt');
        $lines = explode("\n", $text);
        $at = array_keys(array_filter($lines, fn ($l) => str_contains($l, 'Datum: 14.01.2026') || preg_match('/^\s*14\.01\.2026\s*$/', $l)))[0];
        array_splice($lines, $at + 1, 0, ['     Javni prihodi: Period od: 01.01.2026 Period do: 31.01.2026             Poreski broj: 0000000000000', '      Vrsta uplate: REDOVNA UPLATA', '      Vrsta prihoda: 712113-Doprinos za osiguranje']);
        $d = ParserRegistry::default()->find($text)->parse(implode("\n", $lines), []);

        $this->assertStringEndsWith('712113-Doprinos za osiguranje', $d->lines[0]->description);
        $this->assertSame('Kupac Dva', $d->lines[1]->counterpartyName);
    }

    public function test_asa_devizni_izvod_nosi_valutu_i_obje_strane_placanja(): void
    {
        $text = file_get_contents(__DIR__.'/../../Fixtures/banking/asa_devizni_v1.txt');
        $d = ParserRegistry::default()->find($text)->parse($text, []);

        $this->assertSame(['3', '2026-07-13', 'USD', '0.0000', '5043.4400', '5043.4400', '0.0000'], [$d->statementNumber, $d->statementDate, $d->currency, $d->openingBalance, $d->totalDebit, $d->totalCredit, $d->closingBalance]);
        $this->assertSame([['0.0000', '5043.4400'], ['5043.4400', '0.0000']], array_map(fn ($l) => [$l->debit, $l->credit], $d->lines));
        $this->assertSame('STRANI, INC.', $d->lines[1]->counterpartyName);
        $this->assertSame([], $d->warnings);
    }

    public function test_nlb_iznosi_u_dva_reda_evropski_zapis_i_nalozi_na_cekanju(): void
    {
        $text = file_get_contents(__DIR__.'/../../Fixtures/banking/nlb_promet_v1.txt');
        $text = str_replace(
            ["                4.00               0.00 3040000003/0", '1,000.00                4.00           2,334.00                                              3,330.00', '        NAPOMENA:'],
            ["                                   0,00 3040000003/0\n                                           4,00", '1.000,00                4,00           2.334,00                                              3.330,00', "         NALOZI NA CEKANJU\n        338-690-00000000-47             251.55              0.00 5622600000000954  Uplata po fakturi\n        NAPOMENA:"], $text);
        $d = ParserRegistry::default()->find($text)->parse($text, []);

        $this->assertSame(['1000.0000', '3330.0000'], [$d->openingBalance, $d->closingBalance]);
        $this->assertCount(4, $d->lines, 'nalog na čekanju nije promet');
        $this->assertSame(['4.0000', '0.0000'], [$d->lines[2]->debit, $d->lines[2]->credit]);
        $this->assertStringNotContainsString('Strana', implode(' ', array_map(fn ($l) => $l->description, $d->lines)));
    }

    /** NLB KM izvod je RC4 zaštićen bez lozinke za otvaranje, a tok je ASCII85 + Flate. */
    public function test_cita_zasticen_pdf_bez_lozinke_a_odbija_onaj_s_lozinkom(): void
    {
        foreach (['' => 'Zdravo izvod', 'tajna' => null] as $password => $expected) {
            $path = tempnam(sys_get_temp_dir(), 'wfpdf');
            file_put_contents($path, $this->encryptedPdf((string) $password));
            $result = (new SimplePdfTextExtractor())->extract($path);
            unlink($path);
            $this->assertSame($expected, $result === null ? null : trim($result->text));
        }
    }

    private function encryptedPdf(string $password): string
    {
        $rc4 = (new \ReflectionClass(SimplePdfTextExtractor::class))->getMethod('rc4');
        $pad = hex2bin('28BF4E5E4E758A4164004E56FFFA01082E2E00B6D0683E802F0CA9FE6453697A');
        $id = str_repeat("\x11", 16);
        $owner = str_repeat('o', 32);
        $key = md5(substr($password.$pad, 0, 32).$owner.pack('V', -2076).$id, true);
        for ($i = 0; $i < 50; $i++) {
            $key = md5($key, true);
        }
        $user = md5($pad.$id, true);
        for ($i = 0; $i < 20; $i++) {
            $user = $rc4->invoke(null, $key ^ str_repeat(chr($i), 16), $user);
        }
        $a85 = '';
        foreach (str_split(gzcompress('BT 10 700 Td (Zdravo izvod) Tj ET'), 4) as $chunk) {
            $n = unpack('N', str_pad($chunk, 4, "\0"))[1];
            $group = '';
            for ($i = 0; $i < 5; $i++, $n = intdiv($n, 85)) {
                $group = chr($n % 85 + 33).$group;
            }
            $a85 .= substr($group, 0, strlen($chunk) + 1);
        }
        $stream = $rc4->invoke(null, md5($key."\x05\0\0\0\0", true), $a85.'~>');

        return "%PDF-1.4\n5 0 obj\n<</Length 12 0 R\n/Filter [/ASCII85Decode /FlateDecode]\n>>\nstream\n$stream\nendstream\nendobj\n"
            ."4 0 obj\n<</Type /Page /Contents 5 0 R>>\nendobj\n3 0 obj\n<</Type /Pages /Kids [4 0 R]>>\nendobj\n2 0 obj\n<</Type /Catalog /Pages 3 0 R>>\nendobj\n"
            ."15 0 obj\n<</Filter /Standard /R 3 /O ($owner) /U (".addcslashes($user.str_repeat("\0", 16), '()\\').") /P -2076 /V 2 /Length 128>>\nendobj\n"
            .'trailer <</Root 2 0 R /Encrypt 15 0 R /ID[<'.bin2hex($id).'><'.bin2hex($id).'>]>>';
    }
}
