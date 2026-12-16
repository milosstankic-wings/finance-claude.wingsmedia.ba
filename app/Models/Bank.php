<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bank extends Model
{
    protected $table = 'banks';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'statement_sender_addresses' => 'array',
        ];
    }

    /** Banke kod kojih firma ima račune. NLB Banja Luka i NLB Sarajevo su dvije banke s različitim izvodima. */
    public static function ensureDefaults(): void
    {
        foreach (['nlb' => 'NLB Banka a.d. Banja Luka', 'nlb-sa' => 'NLB Banka d.d. Sarajevo', 'asa' => 'ASA Banka d.d.'] as $code => $name) {
            self::firstOrCreate(['code' => $code], ['name' => $name]);
        }
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(BankAccount::class);
    }
}
