<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateAiGuideFeedbackTable extends Migration
{
    public function up()
    {
        Schema::create('ai_guide_feedback', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('反馈主键');
            $table->string('feedback_type', 20)->comment('反馈类型：service 服务评价、message 回复评价');
            $table->string('session_id', 64)->nullable()->index()->comment('关联会话标识');
            $table->string('client_id', 64)->nullable()->index()->comment('H5 客户端匿名标识');
            $table->string('message_ref', 64)->nullable()->comment('前端消息标识');
            $table->string('rating', 20)->comment('评价结果：satisfied、unsatisfied、like、dislike');
            $table->longText('tags_json')->nullable()->comment('用户选择的问题标签 JSON');
            $table->text('comment')->nullable()->comment('用户补充意见');
            $table->string('message_excerpt', 500)->nullable()->comment('被评价 AI 回复摘要');
            $table->timestamp('read_at')->nullable()->comment('管理员首次阅读时间');
            $table->timestamp('created_at')->useCurrent()->index()->comment('反馈提交时间');
            $table->index(['feedback_type','rating','created_at']);
        });
        DB::statement("ALTER TABLE ai_guide_feedback COMMENT = 'AI 导购用户服务评价与回复赞踩表'");
    }
    public function down(){Schema::dropIfExists('ai_guide_feedback');}
}

