<?php

namespace App\Http\Controllers;
use App\Models\User;
use App\Models\Notification as Notify;
use App\Models\NotificationDetail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Notifications\AdminNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use App\Tenancy\TenantContext;
use App\Services\BrowserPushNotificationService;
use App\Services\NotificationDeliveryService;
use App\Support\RichTextContent;

class NotificationController extends Controller
{
    function SendEmailNotification(Request $req, NotificationDeliveryService $delivery)
    {
        $validated = $req->validate([
            'receivers' => ['required', 'string', 'max:4000'],
            'msg_title' => ['required', 'string', 'max:255'],
            'msg_body' => ['required', 'string', 'max:5000'],
        ]);
        $receivers = $validated['receivers'];
        $msg_title = $validated['msg_title'];
        $msg_body = $validated['msg_body'];
        $this->ensureMessageBodyHasContent($msg_body);

        if($receivers === 'ForAllUser')
        {
            $data = ['title' => $msg_title, 'body' => $msg_body];
            User::where('role', 'user')->orderBy('id')->chunkById(500, function ($users) use ($data) {
                Notification::send($users, new AdminNotification($data));
            });

            $delivery->send(
                $req->user(),
                User::where('role', 'user')->orderBy('id')->cursor(),
                $msg_title,
                $msg_body,
                '/admin_notification'
            );

            return 1;
        }

        $emails = array_values(array_unique(array_filter(array_map('trim', explode(',', $receivers)))));
        if (!$emails || count(array_filter($emails, fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL))) !== count($emails)) {
            throw ValidationException::withMessages(['receivers' => 'Enter valid recipient email addresses.']);
        }

        $users = User::where('role', 'user')->whereIn('email', $emails)->get();
        Notification::send($users, new AdminNotification([
            'title' => $msg_title,
            'body' => $msg_body,
        ]));
        $delivery->send($req->user(), $users, $msg_title, $msg_body, '/admin_notification');

        return 1;
    }

    function InsertNotification(Request $req)
    {
        $validated = $req->validate([
            'msg_title' => ['required', 'string', 'max:255'],
            'msg_body' => ['required', 'string', 'max:20000'],
        ]);
        $this->ensureMessageBodyHasContent($validated['msg_body']);
        $author = $req->user();
        $createdAt = now('Asia/Dhaka');
        $tenantId = app(TenantContext::class)->id();

        return DB::transaction(function () use ($author, $validated, $createdAt, $tenantId) {
            if ($author->role !== 'admin' && !User::where('role', 'admin')->exists()) {
                return 0;
            }

            $notificationId = DB::table('notifications')->insertGetId([
                'tenant_id' => $tenantId,
                'author_id' => $author->getKey(),
                'author_name' => $author->name,
                'msg_title' => $validated['msg_title'],
                'msg_body' => $validated['msg_body'],
                'create_date' => $createdAt->toDateString(),
                'create_time' => $createdAt->format('H:i:s'),
            ]);

            $insertRecipients = function ($userIds) use ($notificationId, $createdAt, $tenantId) {
                $rows = collect($userIds)->map(fn ($userId) => [
                    'tenant_id' => $tenantId,
                    'notification_id' => $notificationId,
                    'user_id' => $userId,
                    'status' => 'Latest',
                    'create_date' => $createdAt->toDateString(),
                    'create_time' => $createdAt->format('H:i:s'),
                ])->all();

                if ($rows) {
                    NotificationDetail::insert($rows);
                }
            };

            if ($author->role === 'admin') {
                User::where('role', 'user')
                    ->select('id')
                    ->chunkById(500, function ($users) use ($insertRecipients) {
                        $insertRecipients($users->pluck('id'));
                    });
            } else {
                $adminId = User::where('role', 'admin')->value('id');
                if ($adminId !== null) {
                    $insertRecipients([$adminId]);
                }
            }

            DB::afterCommit(function () use ($notificationId, $author, $validated) {
                app(BrowserPushNotificationService::class)->sendToNotificationRecipients(
                    $notificationId,
                    [
                        'title' => $validated['msg_title'],
                        'body' => $validated['msg_body'],
                        'url' => $author->role === 'admin' ? '/admin_notification' : '/admin/notification',
                    ]
                );
            });

            return 1;
        });
    }

    function GetAllNotificationForAdmin(Request $req)
    {
        $validated = $req->validate([
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);
        $notifications = Notify::where('author_id', $req->user()->getKey())
            ->where('tenant_id', app(TenantContext::class)->id())
            ->whereBetween('create_date', [$validated['from_date'], $validated['to_date']])
            ->orderByDesc('id')
            ->get();
        return $notifications;
    }

    function EditNotification(Request $req)
    {
        $validated = $req->validate([
            'notify_id' => ['required', 'integer'],
            'msg_title' => ['required', 'string', 'max:255'],
            'msg_body' => ['required', 'string', 'max:20000'],
        ]);
        $this->ensureMessageBodyHasContent($validated['msg_body']);

        $notification = $this->senderNotificationQuery($req, $validated['notify_id'])->firstOrFail();
        $notification->msg_title = $validated['msg_title'];
        $notification->msg_body = $validated['msg_body'];
        $notification->save();

        return 1;
    }

    function DeleteNotification(Request $req, int $notify_id)
    {
        return DB::transaction(function () use ($req, $notify_id) {
            $notification = $this->senderNotificationQuery($req, $notify_id)->firstOrFail();
            NotificationDetail::where('notification_id', $notification->getKey())
                ->where('tenant_id', $notification->tenant_id)
                ->delete();

            return $notification->delete() ? 1 : 0;
        });
    }

    public function deleteAdminInboxNotification(Request $request, int $notificationId): array
    {
        $deleted = NotificationDetail::query()
            ->where('notification_id', $notificationId)
            ->where('user_id', $request->user()->getKey())
            ->delete();

        abort_if($deleted === 0, 404);

        return ['deleted' => true];
    }

    function GetNotification(Request $req, int $notify_id)
    {
        $notification = $this->senderNotificationQuery($req, $notify_id)->firstOrFail();

        return collect([$notification]);
    }

    public function GetNotificationDetail(Request $request, int $notificationId): array
    {
        $user = $request->user();
        $notification = Notify::query()->findOrFail($notificationId);
        $recipient = NotificationDetail::query()
            ->where('notification_id', $notificationId)
            ->where('user_id', $user->getKey())
            ->first();

        abort_unless(
            (int) $notification->author_id === (int) $user->getKey() || $recipient !== null,
            403
        );

        return [
            'notification_id' => $notification->getKey(),
            'author_id' => $notification->author_id,
            'author_name' => $notification->author_name,
            'msg_title' => $notification->msg_title,
            'msg_body' => $notification->msg_body,
            'create_date' => $notification->create_date,
            'create_time' => $notification->create_time,
            'status' => $recipient?->status,
        ];
    }

    function GetSelfCreatedNotification(Request $req)
    {
        $tenantId = app(TenantContext::class)->id();
        $data = DB::table('notifications')
                ->leftJoin('notification_details', function ($join) use ($tenantId) {
                    $join->on('notifications.id', '=', 'notification_details.notification_id')
                        ->where('notification_details.tenant_id', '=', $tenantId);
                })
                ->where('notifications.author_id', $req->user()->getKey())
                ->where('notifications.tenant_id', $tenantId)
                ->select('notifications.*', 'notifications.id as notification_id', 'notification_details.status')
                ->orderBy('notifications.id', 'desc')
                ->get();
        return $data;
        
    }

    function GetAdminNotificationByUser(Request $req)
    {
        $user_id = $req->user_id;
        $tenantId = app(TenantContext::class)->id();
        $data = DB::table('notification_details')
                ->join('notifications', 'notification_details.notification_id', 'notifications.id')
                ->where('notification_details.user_id', $user_id)
                ->where('notification_details.tenant_id', $tenantId)
                ->where('notifications.tenant_id', $tenantId)
                ->select('notification_details.*', 'notifications.author_name', 'notifications.msg_title', 'notifications.msg_body')
                ->orderBy('notification_details.id', 'desc')
                ->get();
        return $data;
    }
    
    function CountLastestNotification(Request $req)
    {
        $user_id = $req->user_id;
        $count_latest_row = NotificationDetail::where(['user_id'=>$user_id, 'status'=>'Latest'])->count();
        return $count_latest_row;

    }

    function SetUnreadStatus(Request $req)
    {
        $user_id = $req->user_id;
        $unreadStatus =  NotificationDetail::where(['user_id'=>$user_id, 'status'=>'Latest'])->update(['status' => 'Unread']);
        return $unreadStatus;
    }
    function SetReadStatus(Request $req)
    {
        $user_id = $req->user_id;
        $notification_id = $req->notification_id;
        $unreadStatus =  NotificationDetail::where(['user_id'=>$user_id, 'notification_id'=>$notification_id])->update(['status' => 'Read']);
        return $unreadStatus;
    }

    public function editOwnNotification(Request $request, int $notificationId): int
    {
        abort_unless($request->user()->role === 'user', 403);
        $validated = $request->validate([
            'msg_title' => ['required', 'string', 'max:255'],
            'msg_body' => ['required', 'string', 'max:20000'],
        ]);
        $this->ensureMessageBodyHasContent($validated['msg_body']);

        $notification = Notify::query()
            ->whereKey($notificationId)
            ->where('author_id', $request->user()->getKey())
            ->where('tenant_id', app(TenantContext::class)->id())
            ->firstOrFail();

        $notification->msg_title = $validated['msg_title'];
        $notification->msg_body = $validated['msg_body'];
        $notification->save();

        return 1;
    }

    public function deleteOwnNotification(Request $request, int $notificationId): int
    {
        abort_unless($request->user()->role === 'user', 403);
        return DB::transaction(function () use ($request, $notificationId) {
            $notification = Notify::query()
                ->whereKey($notificationId)
                ->where('author_id', $request->user()->getKey())
                ->where('tenant_id', app(TenantContext::class)->id())
                ->firstOrFail();

            NotificationDetail::query()
                ->where('notification_id', $notification->getKey())
                ->where('tenant_id', $notification->tenant_id)
                ->delete();

            return $notification->delete() ? 1 : 0;
        });
    }

    private function senderNotificationQuery(Request $request, int $notificationId)
    {
        return Notify::query()
            ->whereKey($notificationId)
            ->where('author_id', $request->user()->getKey())
            ->where('tenant_id', app(TenantContext::class)->id());
    }

    private function ensureMessageBodyHasContent(string $body): void
    {
        if (!RichTextContent::hasContent($body)) {
            throw ValidationException::withMessages(['msg_body' => ['Enter your message.']]);
        }
    }
}
