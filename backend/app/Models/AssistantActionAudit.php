<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantActionAudit extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'actor_id',
        'actor_role',
        'tenant_id',
        'action',
        'status',
        'payload',
        'recipient_count',
        'tenant_count',
        'expires_at',
        'confirmed_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'expires_at' => 'datetime',
        'confirmed_at' => 'datetime',
    ];
}
