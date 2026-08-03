<?php

namespace App\Services\AiGuide;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminAuditService
{
    public function record(Request $request, string $action, string $resourceType, $resourceId, $before, $after): void
    {
        $admin = $request->attributes->get('admin_user');
        DB::table('ai_guide_admin_audit_logs')->insert([
            'operator_id' => (string) $request->attributes->get('admin_operator', 'local-admin'),
            'operator_name' => $admin ? ((string) $admin->display_name ?: (string) $admin->username) : '本地管理员',
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId === null ? null : (string) $resourceId,
            'before_json' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
            'after_json' => $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE),
            'ip' => $request->ip(),
            'user_agent' => (string) $request->userAgent(),
            'created_at' => now(),
        ]);
    }
}
