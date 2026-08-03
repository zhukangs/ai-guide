<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiGuideShortcut;
use App\Services\AiGuide\AdminAuditService;
use Illuminate\Http\Request;
use App\Services\AiGuide\RuntimeConfigService;

class ShortcutController extends Controller
{
    private $audit;

    public function __construct(AdminAuditService $audit) { $this->audit = $audit; }

    public function index()
    {
        return response()->json(['shortcuts' => AiGuideShortcut::orderBy('sort')->orderBy('id')->get()]);
    }

    public function store(Request $request, RuntimeConfigService $runtime)
    {
        $data = $this->validated($request);
        if ($data instanceof \Illuminate\Http\JsonResponse) return $data;
        $operator = (string) $request->attributes->get('admin_operator', 'local-admin');
        $data['created_by'] = $operator;
        $data['updated_by'] = $operator;
        $shortcut = AiGuideShortcut::create($data);
        $this->audit->record($request, 'shortcut.create', 'shortcut', $shortcut->id, null, $shortcut->toArray());
        $runtime->clear();
        return response()->json($shortcut, 201);
    }

    public function update(Request $request, AiGuideShortcut $shortcut, RuntimeConfigService $runtime)
    {
        $data = $this->validated($request);
        if ($data instanceof \Illuminate\Http\JsonResponse) return $data;
        $before = $shortcut->toArray();
        $data['updated_by'] = (string) $request->attributes->get('admin_operator', 'local-admin');
        $shortcut->fill($data)->save();
        $this->audit->record($request, 'shortcut.update', 'shortcut', $shortcut->id, $before, $shortcut->toArray());
        $runtime->clear();
        return response()->json($shortcut);
    }

    public function destroy(Request $request, AiGuideShortcut $shortcut, RuntimeConfigService $runtime)
    {
        $before = $shortcut->toArray();
        $shortcut->delete();
        $this->audit->record($request, 'shortcut.delete', 'shortcut', $before['id'], $before, null);
        $runtime->clear();
        return response()->json(['deleted' => true]);
    }

    private function validated(Request $request)
    {
        $name = trim((string) $request->input('name', ''));
        $type = (string) $request->input('action_type', 'chat');
        if ($name === '' || mb_strlen($name) > 64 || !in_array($type, ['chat', 'url', 'panel'], true)) {
            return response()->json(['message' => '快捷入口参数不合法'], 422);
        }
        return [
            'name' => $name,
            'icon' => trim((string) $request->input('icon', 'Sparkles')) ?: 'Sparkles',
            'action_type' => $type,
            'action_value' => $request->input('action_value'),
            'sort' => max(0, (int) $request->input('sort', 0)),
            'enabled' => filter_var($request->input('enabled', true), FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
