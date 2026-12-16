<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Narudžba kupca (webshop, veleprodaja) kao izvor rezervacije. Podaci o kupcu se ne čuvaju. */
class SalesOrder extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_SHIPPED = 'shipped';

    public const STATUS_CANCELLED = 'cancelled';

    /** Status iz fajla nije prepoznat: roba ostaje rezervisana, a narudžba se prijavljuje. */
    public const STATUS_UNKNOWN = 'unknown';

    public const RESERVING = [self::STATUS_OPEN, self::STATUS_UNKNOWN];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['ordered_on' => 'date'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesOrderLine::class);
    }
}
