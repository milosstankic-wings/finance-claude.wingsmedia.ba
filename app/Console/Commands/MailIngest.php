<?php

namespace App\Console\Commands;

use App\Domain\Banking\TransferMatcher;
use App\Domain\Mail\GraphMailSource;
use App\Domain\Mail\MaildirMailSource;
use App\Domain\Mail\MailIngestService;
use App\Models\IntegrationHealth;
use App\Models\Organization;
use Illuminate\Console\Command;

class MailIngest extends Command
{
    protected $signature = 'mail:ingest {--mailbox=* : Samo ova sandučad (podrazumijevano iz MAIL_INGEST_MAILBOXES)}';

    protected $description = 'Povlači nove poruke iz odobrenih sandučadi: izvodi u uvoz, fakture u inbox, ostalo evidentira. Ne mijenja poruke.';

    public function handle(TransferMatcher $matcher): int
    {
        $driver = config('mail_ingest.driver');
        if (! in_array($driver, ['graph', 'maildir'], true)) {
            IntegrationHealth::updateOrCreate(['integration' => 'mail_ingest'], ['status' => 'disabled', 'last_attempt_at' => now(), 'message' => 'Prijem iz mejla je isključen (MAIL_INGEST_DRIVER). Vidi docs/M365.md.']);
            $this->warn('Prijem iz mejla je isključen: MAIL_INGEST_DRIVER nije graph ni maildir.');

            return self::SUCCESS;
        }
        $graph = config('mail_ingest.graph');
        if ($driver === 'graph' && (empty($graph['tenant_id']) || empty($graph['client_id']) || empty($graph['client_secret']))) {
            $this->error('Nedostaju MS_GRAPH_TENANT_ID, MS_GRAPH_CLIENT_ID ili MS_GRAPH_CLIENT_SECRET.');

            return self::FAILURE;
        }
        $mailboxes = $this->option('mailbox') ?: config('mail_ingest.mailboxes');
        if (! $mailboxes) {
            $this->error('Nema sandučadi: postavi MAIL_INGEST_MAILBOXES.');

            return self::FAILURE;
        }
        $service = app()->makeWith(MailIngestService::class, ['source' => $driver === 'maildir' ? new MaildirMailSource((string) config('mail_ingest.maildir_root'), config('mail_ingest.bank_senders', [])) : new GraphMailSource($graph)]);
        $organization = Organization::where('is_default', true)->first() ?? Organization::first();
        $r = $service->run($organization, $mailboxes);
        if ($r['statements'] > 0) {
            $matcher->match($organization->id);
        }
        $this->info(sprintf('%d novih poruka: %d izvoda, %d faktura, %d ostalo, %d neuspjelih.', $r['messages'], $r['statements'], $r['invoices'], $r['other'], $r['failed']));

        return $r['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
