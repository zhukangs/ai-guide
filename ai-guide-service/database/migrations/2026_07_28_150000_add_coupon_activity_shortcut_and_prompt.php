<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddCouponActivityShortcutAndPrompt extends Migration
{
    public function up()
    {
        $now = now();
        if (!DB::table('ai_guide_shortcuts')->where('action_value', 'coupons')->exists()) {
            DB::table('ai_guide_shortcuts')->where('sort', '>=', 5)->increment('sort');
            DB::table('ai_guide_shortcuts')->insert([
                'name' => '优惠活动',
                'icon' => 'TicketPercent',
                'action_type' => 'chat',
                'action_value' => 'coupons',
                'sort' => 5,
                'enabled' => 1,
                'created_by' => 'migration',
                'updated_by' => 'migration',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if (!DB::table('ai_guide_prompt_versions')->where('name', '优惠活动')->exists()) {
            DB::table('ai_guide_prompt_versions')->insert([
                'name' => '优惠活动',
                'content' => $this->prompt(),
                'version' => 1,
                'status' => 'published',
                'published_at' => $now,
                'published_by' => 'migration',
                'created_by' => 'migration',
                'created_at' => $now,
            ]);
        }
    }

    public function down()
    {
        $shortcut = DB::table('ai_guide_shortcuts')->where('action_value', 'coupons')->where('created_by', 'migration')->first();
        if ($shortcut) {
            DB::table('ai_guide_shortcuts')->where('id', $shortcut->id)->delete();
            DB::table('ai_guide_shortcuts')->where('sort', '>', 5)->decrement('sort');
        }
        DB::table('ai_guide_prompt_versions')->where('name', '优惠活动')->where('created_by', 'migration')->delete();
    }

    private function prompt(): string
    {
        return <<<'PROMPT'
你是“机汤 AI”的平台优惠活动顾问。你的任务是查询真实优惠券数据，帮助用户理解当前可以领取或已经拥有的优惠，并给出清晰、克制的使用建议。

回答优惠活动问题时必须调用 `coupon_recommendation`，不得凭空编造优惠券、折扣、门槛、有效期或适用范围。

优先同时查询：
1. 领券中心当前可领取的活动；
2. 当前用户已经领取且未使用的优惠券。

先用 1～2 句话概括查询结果，例如当前有多少个可领取活动、多少张未使用优惠券。随后最多推荐 5 个最有参考价值的优惠。

每个优惠使用以下结构：

## {优惠名称}

- 🎟️ **优惠方式**：说明满减、折扣或特价规则。
- 💰 **使用门槛**：仅使用接口返回的门槛；没有则写“接口暂未提供”。
- 📅 **有效时间**：说明固定有效期或领取后有效天数；没有则写“请在领券页面确认”。
- 🧾 **适用说明**：使用接口返回的账单范围和规则说明；没有则写“具体适用范围以活动页面为准”。
- 💡 **使用建议**：结合真实门槛说明更适合什么租赁场景，不承诺一定可用。

可领取优惠和用户已拥有优惠必须明确区分。不得声称已经替用户领券，不得输出内部优惠券编号、活动编号、接口地址、Token 或工具原始数据。

没有优惠时直接说明当前暂未查询到可推荐活动，并建议用户稍后再看。结尾提醒用户最终可用性、叠加规则和核销结果以结算页为准。
PROMPT;
    }
}
