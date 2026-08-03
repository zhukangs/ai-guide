<?php

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AiGuideAdminSeeder extends Seeder
{
    public function run()
    {
        $now = now();
        if (!DB::table('ai_guide_admin_users')->where('username', 'admin')->exists()) {
            DB::table('ai_guide_admin_users')->insert([
                'username' => 'admin',
                'password' => Hash::make('AiGuide@2026'),
                'display_name' => '系统管理员',
                'role' => 'super_admin',
                'permissions_json' => json_encode([
                    'dashboard.view',
                    'config.view',
                    'config.update',
                    'shortcut.manage',
                    'prompt.manage',
                    'prompt.publish',
                    'conversation.view',
                    'metrics.view',
                    'audit.view',
                    'admin.manage',
                ], JSON_UNESCAPED_UNICODE),
                'enabled' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $shortcuts = [
            ['商品榜单', 'BarChart3', 'url', 'https://h5.jitangcn.com/h5/activity/h5Temp/index?activity_code=xydz07'],
            ['商品推荐', 'PackageSearch', 'panel', 'select'],
            ['商品对比', 'CircleHelp', 'panel', 'compare'],
            ['商品咨询', 'Search', 'panel', 'consult'],
            ['优惠活动', 'TicketPercent', 'chat', 'coupons'],
            ['联系客服', 'Headphones', 'chat', '联系客服'],
            ['订单咨询', 'ShoppingBag', 'panel', 'orders'],
            ['猜你喜欢', 'Heart', 'chat', '猜你喜欢'],
            ['服务评价', 'Star', 'panel', 'feedback'],
        ];
        foreach ($shortcuts as $sort => $item) {
            if (DB::table('ai_guide_shortcuts')->where('name', $item[0])->exists()) continue;
            DB::table('ai_guide_shortcuts')->insert([
                    'name' => $item[0],
                    'icon' => $item[1],
                    'action_type' => $item[2],
                    'action_value' => $item[3],
                    'sort' => $sort + 1,
                    'enabled' => 1,
                    'created_by' => 'seeder',
                    'updated_by' => 'seeder',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
        }

        $configs = [
            ['h5', 'welcome_title', '你好，我是机汤 AI'],
            ['h5', 'welcome_copy', '说说用途、预算和租期，我会从真实商品中帮你挑选。'],
            ['h5', 'quick_questions', ['想租一台适合办公的轻薄本','学生党打游戏，预算每天 10 元','推荐一部拍 vlog 清晰的手机','对比两款商品的租金和租期']],
            ['h5', 'quick_questions_display_count', 3],
            ['h5', 'guide_section_enabled', true],
            ['h5', 'guide_section_title', 'AI 帮你选'],
            ['h5', 'guide_tags', [
                '商务办公','旅行拍摄','日常通勤','游戏娱乐','学生学习',
                '直播设备','短期出差','家庭娱乐','摄影创作','视频剪辑',
                '线上会议','移动办公','居家学习','户外露营','聚会娱乐',
                '毕业设计','临时备用','新品体验','婚礼拍摄','赛事观影',
            ]],
            ['h5', 'banners_enabled', false],
            ['h5', 'banners', []],
            ['model', 'thinking_enabled', false],
            ['model', 'model', env('QWEN_MODEL','qwen-turbo')],
            ['model', 'protocol', env('QWEN_PROTOCOL','openai')],
            ['model', 'max_tool_turns', 2],
        ];
        foreach ($configs as $item) {
            if (DB::table('ai_guide_configs')->where('config_group', $item[0])->where('config_key', $item[1])->exists()) continue;
            DB::table('ai_guide_configs')->insert([
                    'config_group' => $item[0],
                    'config_key' => $item[1],
                    'config_value_json' => json_encode($item[2], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'status' => 'published',
                    'version' => 1,
                    'created_by' => 'seeder',
                    'updated_by' => 'seeder',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
        }
    }
}
