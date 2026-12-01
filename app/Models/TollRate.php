<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Dated platform-wide override of a toll rate from config/tolls.php. */
class TollRate extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['effective_from' => 'date', 'checked_at' => 'datetime', 'cash_cents' => 'float', 'pass_cents' => 'float'];
}
