<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
}
