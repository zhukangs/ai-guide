<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiGuideAdminUser;
use App\Services\AiGuide\AdminJwtService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    private $jwt;

    public function __construct(AdminJwtService $jwt)
    {
        $this->jwt = $jwt;
    }

    public function login(Request $request)
    {
        $username = trim((string) $request->input('username', ''));
        $password = (string) $request->input('password', '');
        if ($username === '' || $password === '') {
            return response()->json(['message' => '请输入管理员账号和密码'], 422);
        }

        $admin = AiGuideAdminUser::where('username', $username)->where('enabled', true)->first();
        if (!$admin || !Hash::check($password, $admin->password)) {
            return response()->json(['message' => '管理员账号或密码错误'], 401);
        }

        $admin->last_login_at = now();
        $admin->save();
        $token = $this->jwt->issue($admin);
        return response()->json([
            'access_token' => $token['access_token'],
            'token_type' => 'Bearer',
            'expires_at' => $token['expires_at'],
            'admin' => $this->adminPayload($admin),
        ]);
    }

    public function me(Request $request)
    {
        return response()->json(['admin' => $this->adminPayload($request->attributes->get('admin_user'))]);
    }

    private function adminPayload(AiGuideAdminUser $admin): array
    {
        return [
            'id' => $admin->id,
            'username' => $admin->username,
            'display_name' => $admin->display_name,
            'role' => $admin->role,
            'permissions' => $admin->permissions(),
        ];
    }
}
