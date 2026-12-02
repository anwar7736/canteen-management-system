<?php

namespace App\Http\Controllers;

use App\Events\SupportMessageSent;
use App\Events\SupportTypingStatus;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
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
            ->where('conversation_type', 'platform')
            ->with([
                'creator:id,name,username',
                'latestMessage',
            ])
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

        [$conversation, $message] = DB::transaction(function () use ($validated, $admin, $tenantId) {
            $conversation = SupportConversation::create([
                'tenant_id' => $tenantId,
                'conversation_type' => 'platform',
                'created_by_id' => $admin->getKey(),
                'subject' => $validated['subject'],
                'status' => 'open',
            ]);
            $message = $conversation->messages()->create([
                'author_id' => $admin->getKey(),
                'author_role' => 'admin',
                'body' => $validated['body'],
            ]);

            return [$conversation, $message];
        });
        $this->broadcastMessage($conversation, $message);
        $this->notifySupportRecipients($conversation, $admin, $validated['body']);

        return response()->json($this->loadConversation($conversation, false), 201);
    }

    public function tenantShow(int $conversationId)
    {
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'platform')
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
            ->where('conversation_type', 'platform')
            ->findOrFail($conversationId);

        return $this->addReply($conversation, $request->user(), $validated['body']);
    }

    public function platformIndex()
    {
        return SupportConversation::query()
            ->where('conversation_type', 'platform')
            ->with([
                'tenant:id,name,slug',
                'creator' => fn ($query) => $query
                    ->withoutGlobalScope(TenantScope::class)
                    ->select('id', 'name', 'username'),
                'latestMessage',
            ])
            ->withCount('messages')
            ->orderByDesc('updated_at')
            ->paginate(25);
    }

    public function platformShow(int $conversationId)
    {
        $conversation = SupportConversation::query()
            ->where('conversation_type', 'platform')
            ->findOrFail($conversationId);

        return $this->loadConversation($conversation, true);
    }

    public function platformReply(Request $request, int $conversationId)
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:20000'],
        ]);
        $conversation = SupportConversation::query()
            ->where('conversation_type', 'platform')
            ->findOrFail($conversationId);

        return $this->addReply($conversation, $request->user(), $validated['body']);
    }

    public function memberIndex(Request $request)
    {
        return SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'member')
            ->where('created_by_id', $request->user()->getKey())
            ->with('latestMessage')
            ->withCount('messages')
            ->orderByDesc('updated_at')
            ->paginate(20);
    }

    public function memberCreate(Request $request)
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
        ]);
        $member = $request->user();
        $tenantId = app(TenantContext::class)->id();

        [$conversation, $message] = DB::transaction(function () use ($validated, $member, $tenantId) {
            $conversation = SupportConversation::create([
                'tenant_id' => $tenantId,
                'conversation_type' => 'member',
                'created_by_id' => $member->getKey(),
                'subject' => $validated['subject'],
                'status' => 'open',
            ]);
            $message = $conversation->messages()->create([
                'author_id' => $member->getKey(),
                'author_role' => 'user',
                'body' => $validated['body'],
            ]);

            return [$conversation, $message];
        });

        $this->broadcastMessage($conversation, $message);
        $this->notifySupportRecipients($conversation, $member, $validated['body']);

        return response()->json($this->loadConversation($conversation, false), 201);
    }

    public function memberShow(Request $request, int $conversationId)
    {
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'member')
            ->where('created_by_id', $request->user()->getKey())
            ->findOrFail($conversationId);

        return $this->loadConversation($conversation, false);
    }

    public function memberReply(Request $request, int $conversationId)
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:20000'],
        ]);
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'member')
            ->where('created_by_id', $request->user()->getKey())
            ->findOrFail($conversationId);

        return $this->addReply($conversation, $request->user(), $validated['body']);
    }

    public function memberAdminIndex()
    {
        return SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'member')
            ->with(['creator:id,name,username'])
            ->with('latestMessage')
            ->withCount('messages')
            ->orderByDesc('updated_at')
            ->paginate(20);
    }

    public function memberAdminShow(int $conversationId)
    {
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'member')
            ->findOrFail($conversationId);

        return $this->loadConversation($conversation, false);
    }

    public function memberAdminReply(Request $request, int $conversationId)
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:20000'],
        ]);
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'member')
            ->findOrFail($conversationId);

        return $this->addReply($conversation, $request->user(), $validated['body']);
    }

    public function memberTyping(Request $request, int $conversationId)
    {
        $validated = $request->validate(['is_typing' => ['required', 'boolean']]);
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'member')
            ->where('created_by_id', $request->user()->getKey())
            ->findOrFail($conversationId);

        return $this->broadcastTyping($conversation, $request->user(), (bool) $validated['is_typing']);
    }

    public function memberAdminTyping(Request $request, int $conversationId)
    {
        $validated = $request->validate(['is_typing' => ['required', 'boolean']]);
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'member')
            ->findOrFail($conversationId);

        return $this->broadcastTyping($conversation, $request->user(), (bool) $validated['is_typing']);
    }

    public function tenantTyping(Request $request, int $conversationId)
    {
        $validated = $request->validate(['is_typing' => ['required', 'boolean']]);
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'platform')
            ->findOrFail($conversationId);

        return $this->broadcastTyping($conversation, $request->user(), (bool) $validated['is_typing']);
    }

    public function platformTyping(Request $request, int $conversationId)
    {
        $validated = $request->validate(['is_typing' => ['required', 'boolean']]);
        $conversation = SupportConversation::query()
            ->where('conversation_type', 'platform')
            ->findOrFail($conversationId);

        return $this->broadcastTyping($conversation, $request->user(), (bool) $validated['is_typing']);
    }

    private function broadcastTyping(
        SupportConversation $conversation,
        User $author,
        bool $isTyping
    ) {
        event(new SupportTypingStatus(
            (int) $conversation->getKey(),
            (string) $conversation->tenant()->value('slug'),
            $conversation->conversation_type,
            $author->role,
            $isTyping
        ));

        return response()->noContent();
    }

    private function addReply(SupportConversation $conversation, User $author, string $body): array
    {
        $message = DB::transaction(function () use ($conversation, $author, $body) {
            $message = $conversation->messages()->create([
                'author_id' => $author->getKey(),
                'author_role' => $author->role,
                'body' => $body,
            ]);
            $conversation->touch();

            return $message;
        });

        $this->broadcastMessage($conversation, $message);
        $this->notifySupportRecipients($conversation, $author, $body);

        return $this->loadConversation($conversation, $author->role === 'platform_admin');
    }

    private function broadcastMessage(SupportConversation $conversation, SupportMessage $message): void
    {
        event(new SupportMessageSent(
            (int) $conversation->getKey(),
            (int) $message->getKey(),
            (int) $conversation->tenant_id,
            (string) $conversation->tenant()->value('slug'),
            $conversation->conversation_type
        ));
    }

    private function notifySupportRecipients(
        SupportConversation $conversation,
        User $author,
        string $body
    ): void {
        $tenantSlug = $conversation->tenant()->value('slug');

        if ($conversation->conversation_type === 'member' && $author->role === 'user') {
            $recipients = User::query()
                ->where('tenant_id', $conversation->tenant_id)
                ->where('role', 'admin')
                ->where('status', 'active')
                ->get();
            $url = '/t/'.rawurlencode((string) $tenantSlug).'/admin/member-chats';
        } elseif ($conversation->conversation_type === 'member') {
            $recipients = User::withoutGlobalScope(TenantScope::class)
                ->whereKey($conversation->created_by_id)
                ->where('tenant_id', $conversation->tenant_id)
                ->get();
            $url = '/t/'.rawurlencode((string) $tenantSlug).'/support_chat';
        } elseif ($author->role === 'platform_admin') {
            $recipients = User::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $conversation->tenant_id)
                ->where('role', 'admin')
                ->get();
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
