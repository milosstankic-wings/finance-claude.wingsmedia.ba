<?php

namespace Database\Seeders;

use App\Domain\Documents\DocumentPipeline;
use App\Domain\Documents\DocumentService;
use App\Domain\Documents\FileIntake;
use App\Domain\Documents\Support\MinimalPdf;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Seeder;

/** Tri sintetička PDF dokumenta provučena kroz prijem, tekst, polja i klasifikaciju. */
class DocumentsDemoSeeder extends Seeder
{
    public function run(): void
    {
        $org = Organization::query()->orderByDesc('is_default')->first();
        if ($org === null) {
            return;
        }
        $ena = User::where('email', 'ena@demo.local')->first();
        $orgJib = $org->tax_id ?? '4600000000000';

        $docs = [
            'demo-faktura-bts.pdf' => [
                "FAKTURA br. 26-3000-000125\nDatum fakture: 10.12.2026\nRok placanja: 09.01.2027\n"
                ."Izdavalac: BTS Brcko (demo dobavljac)  JIB: 4600000000001\nKupac: Wings Media d.o.o.  JIB: {$orgJib}\n"
                ."IBAN: BA39 1610 0000 0000 0011\nStavke:\n1. Djecije patike model A  kom 40  12,50  500,00\n2. Djecije patike model B  kom 20  15,00  300,00\n"
                ."Osnovica: 800,00 KM\nPDV 17%: 136,00 KM\nUkupno za placanje: 936,00 KM",
            ],
            'demo-predracun-vesna.pdf' => [
                "PREDRACUN / PROFORMA INVOICE No. PF-2026-0458\nInvoice date: 2026-12-05\nDue date: 2026-12-20\n"
                ."Seller: Vesna d.o.o. (demo dobavljac)  VAT: SI00000001\nBill to: Wings Media d.o.o. Brcko  JIB {$orgJib}\n"
                ."Shoes autumn collection 400 pcs  25.00  10,000.00\nSubtotal: 10,000.00 EUR\nVAT 0%: 0.00\nTotal due: 10,000.00 EUR\nAdvance payment 30% requested: 3,000.00 EUR",
                "Page 2\nBank: NLB Banka  IBAN SI56 0000 0000 0000 001\nTerms: 30% advance, 70% before shipment",
            ],
            'demo-knjizno-odobrenje.pdf' => [
                "KNJIZNO ODOBRENJE br. KO-26-0007\nDatum: 12.12.2026\nIzdavalac: BTS Brcko (demo dobavljac) JIB 4600000000001\nPrimalac: Wings Media d.o.o. JIB {$orgJib}\n"
                ."Povrat robe po fakturi 26-3000-000125\nOsnovica: -100,00 KM\nPDV 17%: -17,00 KM\nUkupno za placanje: -117,00 KM",
            ],
        ];

        $intake = app(FileIntake::class);
        $service = app(DocumentService::class);
        $pipeline = app(DocumentPipeline::class);
        $tmpDir = storage_path('app/private/demo-pdf');
        if (! is_dir($tmpDir)) {
            mkdir($tmpDir, 0775, true);
        }
        foreach ($docs as $name => $pages) {
            $path = $tmpDir.DIRECTORY_SEPARATOR.$name;
            file_put_contents($path, MinimalPdf::build($pages));
            $file = $intake->store($path, $org, $ena, FileIntake::SOURCE_UPLOAD, 'demo-seed');
            if ($file->duplicateUpload || ! $file->isQuarantineClean()) {
                continue;
            }
            $doc = $service->createFromFile($file, $ena);
            $pipeline->run($doc, queueOcr: false);
        }
    }
}
