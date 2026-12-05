<?php

namespace App\Http\Controllers;

use App\Support\RichTextContent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlatformAdminNotificationController extends Controller
{
    public function index(Request $request)
    {
        return DB::table('notification_details')
            ->join('notifications', function ($join) {
                $join->on('notification_details.notification_id', '=', 'notifications.id')
                    ->on('notification_details.tenant_id', '=', 'notifications.tenant_id');
            })
            ->join('tenants', 'tenants.id', '=', 'notifications.tenant_id')
            ->where('notification_details.user_id', $request->user()->getKey())
            ->whereNotNull('notification_details.tenant_id')
            ->select([
                'notification_details.id',
                'notification_details.notification_id',
                'notification_details.status',
                'notification_details.create_date',
                'notification_details.create_time',
                'notifications.author_name',
                'notifications.msg_title',
                'notifications.msg_body',
                'tenants.name as tenant_name',
            ])
            ->orderByDesc('notification_details.id')
            ->paginate(25);
    }

    public function markRead(Request $request, int $notificationId)
    {
        $recipient = DB::table('notification_details')
            ->where('notification_id', $notificationId)
            ->where('user_id', $request->user()->getKey())
            ->whereNotNull('tenant_id')
            ->first();
        abort_if($recipient === null, 404);

        DB::table('notification_details')
            ->where('id', $recipient->id)
            ->update(['status' => 'Read']);

        return response()->json(['status' => 'Read']);
    }

    public function sent(Request $request)
    {
        $groups = DB::table('platform_notice_groups')
            ->where('platform_admin_id', $request->user()->getKey())
            ->select([
                'id as group_id',
                'title as msg_title',
                'body as msg_body',
                'tenant_count',
                'recipient_count',
                'created_at',
            ])
            ->orderByDesc('created_at')
            ->paginate(25);

        return $groups;
    }

    public function updateSent(Request $request, string $groupId): array
    {
        $validated = $request->validate([
            'msg_title' => ['required', 'string', 'max:255'],
            'msg_body' => ['required', 'string', 'max:20000'],
        ]);
        $this->ensureMessageBodyHasContent($validated['msg_body']);

        return DB::transaction(function () use ($request, $groupId, $validated) {
            $group = DB::table('platform_notice_groups')
                ->where('id', $groupId)
                ->where('platform_admin_id', $request->user()->getKey())
                ->first();
            abort_if($group === null, 404);

            DB::table('platform_notice_groups')
                ->where('id', $groupId)
                ->where('platform_admin_id', $request->user()->getKey())
                ->update([
                    'title' => $validated['msg_title'],
                    'body' => $validated['msg_body'],
                    'updated_at' => now(),
                ]);
            DB::table('notifications')
                ->where('platform_notice_group_id', $groupId)
                ->where('author_id', $group->platform_admin_id)
                ->update([
                    'msg_title' => $validated['msg_title'],
                    'msg_body' => $validated['msg_body'],
                ]);

            return ['updated' => true];
        });
    }

    public function deleteSent(Request $request, string $groupId): array
    {
        return DB::transaction(function () use ($request, $groupId) {
            $group = DB::table('platform_notice_groups')
                ->where('id', $groupId)
                ->where('platform_admin_id', $request->user()->getKey())
                ->first();
            abort_if($group === null, 404);

            $notificationIds = DB::table('notifications')
                ->where('platform_notice_group_id', $groupId)
                ->where('author_id', $group->platform_admin_id)
                ->pluck('id');
            DB::table('notification_details')->whereIn('notification_id', $notificationIds)->delete();
            DB::table('notifications')->whereIn('id', $notificationIds)->delete();
            DB::table('platform_notice_groups')
                ->where('id', $groupId)
                ->where('platform_admin_id', $request->user()->getKey())
                ->delete();

            return ['deleted' => true];
        });
    }

    private function ensureMessageBodyHasContent(string $body): void
    {
        if (!RichTextContent::hasContent($body)) {
            throw ValidationException::withMessages(['msg_body' => ['Enter your message.']]);
        }
    }
}
