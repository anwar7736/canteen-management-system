<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class TenantDeliverySetting extends Model
{
    use BelongsToTenant;

    protected $fillable = ['default_charge'];

    protected $casts = [
        'default_charge' => 'integer',
    ];
}
