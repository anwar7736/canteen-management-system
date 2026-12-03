<?php

use App\Models\SupportConversation;
use App\Models\Tenant;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('user-status.{userId}', function ($user, $userId) {
    return (int) $user->getKey() === (int) $userId
        && $user->status === 'active';
});

Broadcast::channel('user-support.{userId}', function ($user, $userId) {
    return $user->role === 'user'
        && (int) $user->getKey() === (int) $userId
        && $user->status === 'active';
});

Broadcast::channel('tenant-data.{tenantSlug}', function ($user, $tenantSlug) {
    $tenant = Tenant::query()
        ->where('slug', $tenantSlug)
        ->where('status', 'active')
        ->first();

    return $tenant !== null
        && in_array($user->role, ['admin', 'user'], true)
        && $user->status === 'active'
        && (int) $user->tenant_id === (int) $tenant->getKey();
});

Broadcast::channel('support-conversations.{conversationId}', function ($user, $conversationId) {
    $conversation = SupportConversation::query()->find($conversationId);
    if (!$conversation) {
        return false;
    }

    if ($conversation->conversation_type === 'member') {
        return (
            $user->role === 'user'
            && (int) $conversation->created_by_id === (int) $user->getKey()
            && (int) $conversation->tenant_id === (int) $user->tenant_id
        ) || (
            $user->role === 'admin'
            && (int) $conversation->tenant_id === (int) $user->tenant_id
        );
    }

    return $conversation->conversation_type === 'platform'
        && (
            ($user->role === 'platform_admin' && $user->tenant_id === null)
            || (
                $user->role === 'admin'
                && (int) $conversation->tenant_id === (int) $user->tenant_id
            )
        );
});

Broadcast::channel('tenant-support.{tenantSlug}', function ($user, $tenantSlug) {
    $tenantId = Tenant::query()->where('slug', $tenantSlug)->value('id');

    return $user->role === 'admin'
        && $tenantId !== null
        && (int) $user->tenant_id === (int) $tenantId;
});

Broadcast::channel('platform-support', function ($user) {
    return $user->role === 'platform_admin' && $user->tenant_id === null;
});
