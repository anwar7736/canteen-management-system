<?php

namespace App\Http\Controllers;

use App\Models\SupportConversation;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use App\Services\BrowserPushNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupportMessageController extends Controller
{
    public function tenantIndex()
    {
        $tenantId = app(TenantContext::class)->id();

        return SupportConversation::query()
            ->where('tenant_id', $tenantId)
            ->with(['creator:id,name,username'])
            ->withCount('messages')
            ->orderByDesc('updated_at')
            ->paginate(20);
    }

    public function create(Request $request)
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
        ]);
        $admin = $request->user();
        $tenantId = app(TenantContext::class)->id();

        $conversation = DB::transaction(function () use ($validated, $admin, $tenantId) {
            $conversation = SupportConversation::create([
                'tenant_id' => $tenantId,
                'created_by_id' => $admin->getKey(),
                'subject' => $validated['subject'],
                'status' => 'open',
            ]);
            $conversation->messages()->create([
                'author_id' => $admin->getKey(),
                'author_role' => 'admin',
                'body' => $validated['body'],
            ]);

            return $conversation;
        });
        $this->notifySupportRecipients($conversation, $admin, $validated['body']);

        return response()->json($this->loadConversation($conversation, false), 201);
    }

    public function tenantShow(int $conversationId)
    {
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->findOrFail($conversationId);

        return $this->loadConversation($conversation, false);
    }

    public function tenantReply(Request $request, int $conversationId)
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:20000'],
        ]);
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->findOrFail($conversationId);

        return $this->addReply($conversation, $request->user(), $validated['body']);
    }

    public function platformIndex()
    {
        return SupportConversation::query()
            ->with([
                'tenant:id,name,slug',
                'creator' => fn ($query) => $query
                    ->withoutGlobalScope(TenantScope::class)
                    ->select('id', 'name', 'username'),
            ])
            ->withCount('messages')
            ->orderByDesc('updated_at')
            ->paginate(25);
    }

    public function platformShow(int $conversationId)
    {
        $conversation = SupportConversation::query()->findOrFail($conversationId);

        return $this->loadConversation($conversation, true);
    }

    public function platformReply(Request $request, int $conversationId)
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:20000'],
        ]);
        $conversation = SupportConversation::query()->findOrFail($conversationId);

        return $this->addReply($conversation, $request->user(), $validated['body']);
    }

    private function addReply(SupportConversation $conversation, User $author, string $body): array
    {
        $conversation->messages()->create([
            'author_id' => $author->getKey(),
            'author_role' => $author->role,
            'body' => $body,
        ]);
        $conversation->touch();
        $this->notifySupportRecipients($conversation, $author, $body);

        return $this->loadConversation($conversation, $author->role === 'platform_admin');
    }

    private function notifySupportRecipients(
        SupportConversation $conversation,
        User $author,
        string $body
    ): void {
        if ($author->role === 'platform_admin') {
            $recipients = User::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $conversation->tenant_id)
                ->where('role', 'admin')
                ->get();
            $tenantSlug = $conversation->tenant()->value('slug');
            $url = $tenantSlug
                ? '/t/'.rawurlencode($tenantSlug).'/admin/support'
                : '/';
        } else {
            $recipients = User::withoutGlobalScope(TenantScope::class)
                ->whereNull('tenant_id')
                ->where('role', 'platform_admin')
                ->get();
            $url = '/platform/support';
        }

        app(BrowserPushNotificationService::class)->sendToUsers($recipients, [
            'title' => 'Support: '.$conversation->subject,
            'body' => mb_substr(trim(strip_tags($body)), 0, 240),
            'url' => $url,
        ]);
    }

    private function loadConversation(SupportConversation $conversation, bool $includeTenant): array
    {
        $conversation->load([
            'messages' => fn ($query) => $query->orderBy('id'),
            'messages.author' => fn ($query) => $query
                ->withoutGlobalScope(TenantScope::class)
                ->select('id', 'name', 'username', 'role'),
        ]);

        if ($includeTenant) {
            $conversation->load('tenant:id,name,slug');
        }

        return $conversation->toArray();
    }
}
