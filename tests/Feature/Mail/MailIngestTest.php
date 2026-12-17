<?php

namespace Tests\Feature\Mail;

use App\Domain\Documents\Support\MinimalPdf;
use App\Domain\Mail\ArrayMailSource;
use App\Domain\Mail\MailAttachmentInfo;
use App\Domain\Mail\MailEnvelope;
use App\Domain\Mail\MailIngestService;
use App\Models\Document;
use App\Models\IntegrationHealth;
use App\Models\MailMessage;
use App\Models\Statement;
use App\Models\StoredFile;
use Illuminate\Support\Carbon;
use Tests\Feature\Banking\BankingTestCase;

/** Prijem iz mejla: svaka poruka jednom, izvod kroz kontrole, faktura u inbox, ostalo samo evidentirano, greška ne ruši ostale. */
class MailIngestTest extends BankingTestCase
{
    private function envelope(string $id, string $from, string $subject, bool $attachments = true): MailEnvelope
    {
        return new MailEnvelope($id, "<$id@test>", $from, $subject, Carbon::now()->subHour(), $attachments);
    }

    private function service(ArrayMailSource $source): MailIngestService
    {
        return app()->makeWith(MailIngestService::class, ['source' => $source]);
    }

    public function test_bank_statement_from_mail_is_imported_once_and_invoice_becomes_document(): void
    {
        $this->account('NLB USD', 'USD', '1250.00', '99900001');
        $statementText = file_get_contents(__DIR__.'/../../Fixtures/banking/nlb_usd_v1.txt');
        $invoicePdf = MinimalPdf::build(["FAKTURA br. 77/26\nDatum fakture: 10.12.2026\nIzdavalac: Test dobavljac d.o.o. JIB: 4200000000005\nUkupno za placanje: 120,00 KM"]);

        $source = (new ArrayMailSource)
            ->add('izvodi@test.local', $this->envelope('m1', 'izvodi@nlb-rs.ba', 'Izvod 13'), [['info' => new MailAttachmentInfo('a1', 'izvod_13.txt', 'text/plain', strlen($statementText)), 'bytes' => $statementText]])
            ->add('fakture@test.local', $this->envelope('m2', 'racuni@dobavljac.ba', 'Faktura 77/26'), [['info' => new MailAttachmentInfo('a2', 'faktura-77.pdf', 'application/pdf', strlen($invoicePdf)), 'bytes' => $invoicePdf]])
            ->add('fakture@test.local', $this->envelope('m3', 'newsletter@spam.example', 'Ponuda sedmice', false), []);

        $r = $this->service($source)->run($this->org, ['izvodi@test.local', 'fakture@test.local']);

        $this->assertSame(['messages' => 3, 'statements' => 1, 'invoices' => 1, 'other' => 1, 'failed' => 0], $r);
        $this->assertSame(1, Statement::count());
        $this->assertSame('13', Statement::first()->statement_number);
        $this->assertSame(1, Document::count());
        $this->assertSame('mail', StoredFile::whereHas('documents')->first()->source);
        $this->assertSame('ignored', MailMessage::where('message_id', '<m3@test>')->first()->status);
        $this->assertSame('ok', IntegrationHealth::where('integration', 'mail_ingest')->first()->status);

        // Drugi prolaz: ništa novo, ništa duplo.
        $again = $this->service($source)->run($this->org, ['izvodi@test.local', 'fakture@test.local']);
        $this->assertSame(0, $again['messages']);
        $this->assertSame(1, Statement::count());
        $this->assertSame(1, Document::count());
        $this->assertSame(3, MailMessage::count());
    }

    public function test_unreadable_statement_marks_message_failed_but_others_continue(): void
    {
        $this->account('NLB USD', 'USD', '1250.00', '99900001');
        $statementText = file_get_contents(__DIR__.'/../../Fixtures/banking/nlb_usd_v1.txt');
        $source = (new ArrayMailSource)
            ->add('izvodi@test.local', $this->envelope('bad', 'izvodi@nlb-rs.ba', 'Izvod'), [['info' => new MailAttachmentInfo('x', 'izvod.txt', 'text/plain', 10), 'bytes' => 'ovo nije izvod']])
            ->add('izvodi@test.local', $this->envelope('good', 'izvodi@nlb-rs.ba', 'Izvod 13'), [['info' => new MailAttachmentInfo('y', 'izvod_13.txt', 'text/plain', strlen($statementText)), 'bytes' => $statementText]]);

        $r = $this->service($source)->run($this->org, ['izvodi@test.local']);

        $this->assertSame(1, $r['failed']);
        $this->assertSame(1, $r['statements']);
        $this->assertSame('failed', MailMessage::where('message_id', '<bad@test>')->first()->status);
        $this->assertNotEmpty(MailMessage::where('message_id', '<bad@test>')->first()->error);
        $this->assertSame(1, Statement::count());
        $this->assertSame('warning', IntegrationHealth::where('integration', 'mail_ingest')->first()->status);
    }

    public function test_bankin_izvjestaj_koji_nije_izvod_se_preskace(): void
    {
        $source = (new ArrayMailSource)->add('izvodi@test.local', $this->envelope('cms', 'homebank@nlb-rs.ba', 'CMS izv. 30.11.2026. za partiju 1'), [['info' => new MailAttachmentInfo('x', 'izvod.txt', 'text/plain', 5), 'bytes' => 'pregled']]);

        $this->assertSame(['messages' => 1, 'statements' => 0, 'invoices' => 0, 'other' => 1, 'failed' => 0], $this->service($source)->run($this->org, ['izvodi@test.local']));
        $this->assertSame('ignored', MailMessage::sole()->status);
    }

    public function test_classification_by_sender_keywords_and_mailbox(): void
    {
        $service = $this->service(new ArrayMailSource);
        $this->assertSame('statement', $service->classify('posta@test.local', $this->envelope('1', 'noreply@nlb-rs.ba', 'Dnevni promet'), []));
        $this->assertSame('statement', $service->classify('posta@test.local', $this->envelope('2', 'x@y.ba', 'Vaš izvod br. 5'), []));
        $this->assertSame('invoice', $service->classify('posta@test.local', $this->envelope('3', 'x@y.ba', 'Dokument'), ['Racun-123.pdf']));
        $this->assertSame('other', $service->classify('posta@test.local', $this->envelope('4', 'x@y.ba', 'Pozdrav'), ['slika.jpg']));
        $this->assertSame('invoice', $service->classify('fakture@wingsmedia.ba', $this->envelope('5', 'x@y.ba', 'Pozdrav'), []));
    }

    public function test_izvod_iz_sanduceta_na_hostingu_uzima_se_samo_od_banke(): void
    {
        $this->account('NLB USD', 'USD', '1250.00', '99900001');
        $text = file_get_contents(__DIR__.'/../../Fixtures/banking/nlb_usd_v1.txt');
        $root = storage_path('framework/testing/maildir-'.uniqid());
        mkdir($root.'/novac.test/izvodi/new', 0770, true);
        $mail = fn (string $id, string $from) => implode("\r\n", [
            'From: "=?UTF-8?B?'.base64_encode('NLB Banka').'?=" <'.$from.'>', 'Message-ID: <'.$id.'>', 'Subject: =?UTF-8?Q?Izvod_ra=C4=8Duna?=',
            'Content-Type: multipart/mixed;', "\tboundary=\"b1\"", '', '--b1', 'Content-Type: text/html', '', '<p>U prilogu</p>',
            '--b1', 'Content-Type: image/png; name="logo.png"', 'Content-ID: <logo>', 'Content-Transfer-Encoding: base64', '', 'AAAA',
            '--b1', 'Content-Type: text/plain', "Content-Disposition: attachment; filename*=UTF-8''izvod%20ra%C4%8Duna.txt", 'Content-Transfer-Encoding: base64', '', chunk_split(base64_encode($text)), '--b1--', '']);
        file_put_contents($root.'/novac.test/izvodi/new/1.lazni', $mail('lazni@x', 'izvodi@nlb-rs.ba.prevara.example'));
        config(['mail_ingest.driver' => 'maildir', 'mail_ingest.maildir_root' => $root, 'mail_ingest.mailboxes' => ['izvodi@novac.test']]);

        $this->artisan('mail:ingest')->assertSuccessful();
        $this->assertSame(0, Statement::count(), 'nepoznat pošiljalac ne može unijeti izvod');
        $this->assertSame('ignored', MailMessage::sole()->status);

        file_put_contents($root.'/novac.test/izvodi/new/2.pravi', $mail('pravi@x', 'izvodi@nlb-rs.ba'));
        $this->artisan('mail:ingest')->assertSuccessful();
        $message = MailMessage::where('message_id', '<pravi@x>')->sole();
        $this->assertSame(['Izvod računa', 'processed'], [$message->subject, $message->status]);
        $this->assertSame(['izvod računa.txt'], $message->attachments()->pluck('name')->all());
        $this->assertSame('13', Statement::sole()->statement_number);

        mkdir($root.'/novac.test/izvodi/cur');
        rename($root.'/novac.test/izvodi/new/2.pravi', $root.'/novac.test/izvodi/cur/2.pravi');
        $this->artisan('mail:ingest')->assertSuccessful();
        $this->assertSame([1, 2], [Statement::count(), MailMessage::count()]);
        \Illuminate\Support\Facades\File::deleteDirectory($root);
    }

    public function test_command_is_disabled_without_driver(): void
    {
        config(['mail_ingest.driver' => 'none']);
        $this->artisan('mail:ingest')->assertSuccessful();
        $this->assertSame('disabled', IntegrationHealth::where('integration', 'mail_ingest')->first()->status);
    }
}
