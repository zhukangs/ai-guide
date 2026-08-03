<?php

namespace App\Http\Middleware;

use App\Models\AiGuideAdminUser;
use App\Services\AiGuide\AdminJwtService;
use Closure;

class AdminApiToken
{
    private $jwt;

    public function __construct(AdminJwtService $jwt)
    {
        $this->jwt = $jwt;
    }

    public function handle($request, Closure $next)
    {
        $provided = trim((string) $request->bearerToken());
        if ($provided === '') {
            return response()->json(['message' => '管理员认证失败'], 401);
        }

        try {
            $claims = $this->jwt->decode($provided);
            $admin = AiGuideAdminUser::where('id', (int) ($claims['sub'] ?? 0))->where('enabled', true)->first();
        } catch (\Throwable $e) {
            return response()->json(['message' => '管理员登录已失效'], 401);
        }
        if (!$admin) return response()->json(['message' => '管理员账号不可用'], 401);

        $request->attributes->set('admin_operator', (string) $admin->id);
        $request->attributes->set('admin_user', $admin);
        $request->attributes->set('admin_permissions', $claims['permissions'] ?? []);
        return $next($request);
    }
}
