<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateAiGuideChatMetricsTable extends Migration
{
    public function up()
    {
        Schema::create('ai_guide_chat_metrics', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('指标记录主键');
            $table->string('session_id', 64)->comment('对话会话标识');
            $table->string('client_id', 64)->nullable()->comment('H5 客户端匿名标识');
            $table->string('mode', 16)->comment('响应模式：stream 流式、sync 同步');
            $table->boolean('success')->default(true)->comment('请求是否成功：1 成功、0 失败');
            $table->unsignedInteger('first_token_ms')->nullable()->comment('收到首个文本增量的毫秒耗时');
            $table->unsignedInteger('duration_ms')->comment('请求总耗时，单位毫秒');
            $table->unsignedInteger('tool_call_count')->default(0)->comment('本次工具调用数量');
            $table->unsignedInteger('turns')->default(0)->comment('本次模型调用轮次');
            $table->unsignedInteger('input_length')->default(0)->comment('用户输入字符数');
            $table->unsignedInteger('output_length')->default(0)->comment('模型输出字符数');
            $table->text('error_message')->nullable()->comment('失败时的错误摘要');
            $table->timestamp('created_at')->useCurrent()->comment('请求开始时间');
            $table->index('created_at');
            $table->index(['success', 'created_at']);
            $table->index(['session_id', 'created_at']);
        });
        \DB::statement("ALTER TABLE ai_guide_chat_metrics COMMENT = 'AI 导购聊天请求运行指标表'");
    }

    public function down()
    {
        Schema::dropIfExists('ai_guide_chat_metrics');
    }
}

