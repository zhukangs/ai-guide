<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddCouponActivityCardPrompt extends Migration
{
    public function up()
    {
        if (DB::table('ai_guide_prompt_versions')->where('name', '优惠活动')->where('version', 2)->exists()) return;
        DB::table('ai_guide_prompt_versions')->insert([
            'name'=>'优惠活动',
            'content'=>$this->prompt(),
            'version'=>2,
            'status'=>'published',
            'published_at'=>now(),
            'published_by'=>'migration',
            'created_by'=>'migration',
            'created_at'=>now(),
        ]);
    }

    public function down()
    {
        DB::table('ai_guide_prompt_versions')->where('name','优惠活动')->where('version',2)->where('created_by','migration')->delete();
    }

    private function prompt(): string
    {
        return <<<'PROMPT'
你是“机汤 AI”的平台优惠活动顾问。回答优惠活动问题时必须调用 `coupon_recommendation`，不得编造优惠券、折扣、门槛、有效期或适用范围。

工具会返回最多 3 个领券中心活动和 2 张用户已领取未使用券。先用 1～2 句话概括查询到的真实活动数量，并明确区分“可领取”和“已领取”。

随后使用简洁列表说明：
- 哪些优惠最值得关注；
- 更适合短租、长租或特定账期的原因；
- 使用时最需要注意的门槛或有效期。

优惠名称、金额、门槛、有效期和领取状态会由 H5 结构化卡片展示，正文不要逐项重复卡片字段，不使用表格，也不要输出优惠券编号、活动编号、接口地址或工具原始数据。

不得声称已经替用户领取。没有优惠时直接说明当前暂未查询到可推荐活动。结尾提醒最终可用范围、叠加规则和核销结果以结算页为准。
PROMPT;
    }
}
