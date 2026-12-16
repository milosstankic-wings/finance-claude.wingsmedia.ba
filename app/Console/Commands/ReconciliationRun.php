<?php

namespace App\Console\Commands;

use App\Domain\Access\Permissions;
use App\Domain\Reconciliation\PaymentMatcher;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Console\Command;

class ReconciliationRun extends Command
{
    protected $signature = 'reconciliation:run {--from= : Samo transakcije knjižene od ovog datuma (Y-m-d)} {--user= : E-mail korisnika u čije ime se knjiže automatska uparivanja}';

    protected $description = 'Uparuje neuparene eksterne transakcije s fakturama: jedinstven siguran kandidat se knjiži, ostalo postaje prijedlog.';

    public function handle(PaymentMatcher $matcher): int
    {
        foreach (Organization::all() as $organization) {
            $by = $this->option('user')
                ? User::where('email', $this->option('user'))->first()
                : User::where('organization_id', $organization->id)->where('is_active', true)->permission(Permissions::BANK_RECONCILE)->orderBy('id')->first();
            if (! $by) {
                $this->warn("{$organization->name}: nema korisnika s pravom usklađivanja; preskačem.");

                continue;
            }
            $r = $matcher->run($organization, $by, $this->option('from'));
            $this->info(sprintf('%s: automatski upareno %d, prijedloga %d, bez kandidata %d, preskočeno %d.', $organization->name, $r['auto_matched'], $r['suggested'], $r['unmatched'], $r['skipped']));
        }

        return self::SUCCESS;
    }
}
