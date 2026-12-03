<?php

namespace App\Http\Controllers;

use App\Events\SupportMessageSent;
use App\Events\SupportConversationRead;
use App\Events\SupportTypingStatus;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use App\Services\BrowserPushNotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupportMessageController extends Controller
{
    public function tenantUnreadCounts(Request $request): array
    {
        $tenantId = app(TenantContext::class)->id();
        $reader = $request->user();

        return [
            'platform_support' => $this->countUnreadMessages(
                SupportConversation::query()
                    ->where('tenant_id', $tenantId)
                    ->where('conversation_type', 'platform'),
                $reader
            ),
            'member_chats' => $this->countUnreadMessages(
                SupportConversation::query()
                    ->where('tenant_id', $tenantId)
                    ->where('conversation_type', 'member'),
                $reader
            ),
        ];
    }

    public function memberUnreadCount(Request $request): array
    {
        return [
            'unread_count' => $this->countUnreadMessages(
                SupportConversation::query()
                    ->where('tenant_id', app(TenantContext::class)->id())
                    ->where('conversation_type', 'member')
                    ->where('created_by_id', $request->user()->getKey()),
                $request->user()
            ),
        ];
    }

    public function platformUnreadCount(Request $request): array
    {
        return [
            'unread_count' => $this->countUnreadMessages(
                SupportConversation::query()->where('conversation_type', 'platform'),
                $request->user()
            ),
        ];
    }

    public function tenantIndex(Request $request)
    {
        $tenantId = app(TenantContext::class)->id();

        return $this->withUnreadCount(SupportConversation::query()
            ->where('tenant_id', $tenantId)
            ->where('conversation_type', 'platform'), $request->user())
            ->with([
                'creator:id,name,username,photo',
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

    public function tenantMarkRead(Request $request, int $conversationId)
    {
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'platform')
            ->findOrFail($conversationId);

        return $this->recordConversationRead($conversation, $request->user());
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

    public function platformIndex(Request $request)
    {
        return $this->withUnreadCount(SupportConversation::query()
            ->where('conversation_type', 'platform'), $request->user())
            ->with([
                'tenant:id,name,slug',
                'tenant.adminProfile:id,tenant_id,shop_logo',
                'creator' => fn ($query) => $query
                    ->withoutGlobalScope(TenantScope::class)
                    ->select('id', 'name', 'username', 'photo'),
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

    public function platformMarkRead(Request $request, int $conversationId)
    {
        $conversation = SupportConversation::query()
            ->where('conversation_type', 'platform')
            ->findOrFail($conversationId);

        return $this->recordConversationRead($conversation, $request->user());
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
        return $this->withUnreadCount(SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'member')
            ->where('created_by_id', $request->user()->getKey()), $request->user())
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

    public function memberMarkRead(Request $request, int $conversationId)
    {
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'member')
            ->where('created_by_id', $request->user()->getKey())
            ->findOrFail($conversationId);

        return $this->recordConversationRead($conversation, $request->user());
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

    public function memberAdminIndex(Request $request)
    {
        return $this->withUnreadCount(SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'member'), $request->user())
            ->with(['creator:id,name,username,photo'])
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

    public function memberAdminMarkRead(Request $request, int $conversationId)
    {
        $conversation = SupportConversation::query()
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('conversation_type', 'member')
            ->findOrFail($conversationId);

        return $this->recordConversationRead($conversation, $request->user());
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
            $conversation->conversation_type,
            $conversation->conversation_type === 'member' ? (int) $conversation->created_by_id : null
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
            'creator' => fn ($query) => $query
                ->withoutGlobalScope(TenantScope::class)
                ->select('id', 'name', 'username', 'photo'),
            'messages' => fn ($query) => $query->orderBy('id'),
            'messages.author' => fn ($query) => $query
                ->withoutGlobalScope(TenantScope::class)
                ->select('id', 'name', 'username', 'role', 'photo'),
        ]);

        $recipientRoleByAuthorRole = $conversation->conversation_type === 'member'
            ? ['user' => 'admin', 'admin' => 'user']
            : ['admin' => 'platform_admin', 'platform_admin' => 'admin'];
        $readPositions = DB::table('support_conversation_reads')
            ->join('users', 'users.id', '=', 'support_conversation_reads.user_id')
            ->where('support_conversation_reads.conversation_id', $conversation->getKey())
            ->select('users.role')
            ->selectRaw('MAX(support_conversation_reads.last_read_message_id) as last_read_message_id')
            ->groupBy('users.role')
            ->get()
            ->pluck('last_read_message_id', 'role');

        $conversation->messages->each(function (SupportMessage $message) use ($recipientRoleByAuthorRole, $readPositions) {
            $recipientRole = $recipientRoleByAuthorRole[$message->author_role] ?? null;
            $lastReadMessageId = $recipientRole === null ? 0 : (int) ($readPositions[$recipientRole] ?? 0);
            $message->setAttribute('is_read', $lastReadMessageId >= $message->getKey());
        });

        if ($includeTenant) {
            $conversation->load([
                'tenant:id,name,slug',
                'tenant.adminProfile:id,tenant_id,shop_logo',
            ]);
        }

        return $conversation->toArray();
    }

    private function withUnreadCount(Builder $query, User $reader): Builder
    {
        return $query->withCount([
            'messages as unread_count' => function (Builder $messages) use ($reader) {
                $messages
                    ->where(function (Builder $query) use ($reader) {
                        $query->where('support_messages.author_id', '<>', $reader->getKey())
                            ->orWhereNull('support_messages.author_id');
                    })
                    ->whereRaw(
                        'support_messages.id > COALESCE((
                            SELECT support_conversation_reads.last_read_message_id
                            FROM support_conversation_reads
                            WHERE support_conversation_reads.conversation_id = support_messages.conversation_id
                            AND support_conversation_reads.user_id = ?
                        ), 0)',
                        [$reader->getKey()]
                    );
            },
        ]);
    }

    private function countUnreadMessages(Builder $conversations, User $reader): int
    {
        $unreadConversations = $this->withUnreadCount(
            $conversations->select('support_conversations.id'),
            $reader
        );

        return (int) DB::query()
            ->fromSub($unreadConversations->toBase(), 'unread_conversations')
            ->sum('unread_count');
    }

    private function recordConversationRead(SupportConversation $conversation, User $reader)
    {
        $now = now();
        $lastReadMessageId = $conversation->messages()->max('id') ?? 0;
        $previousReadMessageId = (int) (DB::table('support_conversation_reads')
            ->where('conversation_id', $conversation->getKey())
            ->where('user_id', $reader->getKey())
            ->value('last_read_message_id') ?? 0);

        DB::table('support_conversation_reads')->upsert([[
            'conversation_id' => $conversation->getKey(),
            'user_id' => $reader->getKey(),
            'last_read_message_id' => $lastReadMessageId,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['conversation_id', 'user_id'], ['last_read_message_id', 'updated_at']);

        if ($lastReadMessageId > $previousReadMessageId) {
            event(new SupportConversationRead(
                (int) $conversation->getKey(),
                (int) $reader->getKey(),
                (int) $lastReadMessageId
            ));
        }

        return response()->json([
            'unread_count' => $conversation->messages()
                ->where(function (Builder $query) use ($reader) {
                    $query->where('author_id', '<>', $reader->getKey())
                        ->orWhereNull('author_id');
                })
                ->where('id', '>', $lastReadMessageId)
                ->count(),
        ]);
    }
}
