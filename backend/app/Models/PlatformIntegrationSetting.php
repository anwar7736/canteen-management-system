<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformIntegrationSetting extends Model
{
    public $incrementing = false;

    protected $casts = [
        'pusher_settings_configured' => 'boolean',
    ];

    protected $hidden = [
        'n8n_webhook_token',
        'pusher_app_secret',
    ];

    protected $fillable = [
        'id',
        'n8n_webhook_url',
        'n8n_webhook_token',
        'pusher_settings_configured',
        'pusher_app_id',
        'pusher_app_key',
        'pusher_app_secret',
        'pusher_app_cluster',
    ];
}
