<?php

namespace App\Console\Commands;

use App\Domain\Banking\TransactionClassifier;
use App\Models\Transaction;
use Illuminate\Console\Command;

/** Nova pravila nad ranije uvezenim izvodima. Ručno određene, uparene i povezane transakcije se ne diraju. */
class BankingReclassify extends Command
{
    protected $signature = 'banking:reclassify';

    protected $description = 'Ponovo određuje vrstu neuparenih transakcija po važećim pravilima.';

    public function handle(TransactionClassifier $classifier): int
    {
        $changed = 0;
        $query = Transaction::where(fn ($q) => $q->whereIn('kind', ['external', 'unclassified'])->orWhere(fn ($q) => $q->where('kind', 'fee')->where('description', 'like', '%Term ID%')))
            ->whereIn('match_status', ['unmatched', 'suggested'])->whereNull('transfer_link_id')
            ->where(fn ($q) => $q->whereNull('classified_by')->orWhere('classified_by', '!=', 'user'));
        foreach ($query->lazyById() as $t) {
            $classifier->apply($t);
            if ($t->isDirty('kind')) {
                $t->match_status = 'unmatched';
                $t->save();
                $changed++;
            }
        }
        $this->info("Promijenjena vrsta: $changed");

        return self::SUCCESS;
    }
}
