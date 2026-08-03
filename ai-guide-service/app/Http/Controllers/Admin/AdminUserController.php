<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiGuideAdminUser;
use App\Services\AiGuide\AdminAuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AdminUserController extends Controller
{
    private $audit;
    private const PERMISSIONS = ['dashboard.view','config.view','config.update','shortcut.manage','prompt.manage','prompt.publish','conversation.view','metrics.view','audit.view','admin.manage'];

    public function __construct(AdminAuditService $audit) { $this->audit = $audit; }

    public function index()
    {
        return response()->json(['admins' => AiGuideAdminUser::orderBy('id')->get()->map(function ($admin) {
            return $this->payload($admin);
        }), 'available_permissions' => self::PERMISSIONS]);
    }

    public function store(Request $request)
    {
        $data = $this->validateData($request, true);
        if ($data instanceof \Illuminate\Http\JsonResponse) return $data;
        if (AiGuideAdminUser::where('username', $data['username'])->exists()) return response()->json(['message' => '管理员账号已存在'], 422);
        $data['password'] = Hash::make($data['password']);
        $data['permissions_json'] = json_encode($data['permissions'], JSON_UNESCAPED_UNICODE);
        unset($data['permissions']);
        $admin = AiGuideAdminUser::create($data);
        $this->audit->record($request, 'admin.create', 'admin_user', $admin->id, null, $this->payload($admin));
        return response()->json($this->payload($admin), 201);
    }

    public function update(Request $request, AiGuideAdminUser $admin)
    {
        $data = $this->validateData($request, false);
        if ($data instanceof \Illuminate\Http\JsonResponse) return $data;
        $current = $request->attributes->get('admin_user');
        if ($current && $current->id === $admin->id && empty($data['enabled'])) return response()->json(['message' => '不能停用当前登录账号'], 422);
        $before = $this->payload($admin);
        if (!empty($data['password'])) $data['password'] = Hash::make($data['password']); else unset($data['password']);
        $data['permissions_json'] = json_encode($data['permissions'], JSON_UNESCAPED_UNICODE);
        unset($data['permissions'], $data['username']);
        $admin->fill($data)->save();
        $this->audit->record($request, 'admin.update', 'admin_user', $admin->id, $before, $this->payload($admin));
        return response()->json($this->payload($admin));
    }

    private function validateData(Request $request, bool $creating)
    {
        $username = trim((string) $request->input('username', ''));
        $password = (string) $request->input('password', '');
        $displayName = trim((string) $request->input('display_name', ''));
        $role = (string) $request->input('role', 'operator');
        $permissions = array_values(array_intersect((array) $request->input('permissions', []), self::PERMISSIONS));
        if (($creating && !preg_match('/^[A-Za-z][A-Za-z0-9_.-]{2,63}$/', $username)) || $displayName === '' || !in_array($role, ['super_admin','operator'], true)) return response()->json(['message' => '管理员参数不合法'], 422);
        if (($creating || $password !== '') && strlen($password) < 10) return response()->json(['message' => '密码至少需要 10 位'], 422);
        return ['username'=>$username,'password'=>$password,'display_name'=>$displayName,'role'=>$role,'permissions'=>$permissions,'enabled'=>filter_var($request->input('enabled', true), FILTER_VALIDATE_BOOLEAN)];
    }

    private function payload(AiGuideAdminUser $admin): array
    {
        return ['id'=>$admin->id,'username'=>$admin->username,'display_name'=>$admin->display_name,'role'=>$admin->role,'permissions'=>$admin->permissions(),'enabled'=>(bool)$admin->enabled,'last_login_at'=>$admin->last_login_at,'created_at'=>$admin->created_at];
    }
}

