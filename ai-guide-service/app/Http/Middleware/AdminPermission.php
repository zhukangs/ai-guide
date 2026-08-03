<?php

namespace App\Http\Middleware;

use Closure;

class AdminPermission
{
    public function handle($request, Closure $next, string $permission)
    {
        $admin = $request->attributes->get('admin_user');
        $permissions = $admin ? $admin->permissions() : [];
        if (!$admin || ($admin->role !== 'super_admin' && !in_array($permission, $permissions, true))) {
            return response()->json(['message' => '没有执行此操作的权限'], 403);
        }
        return $next($request);
    }
}

