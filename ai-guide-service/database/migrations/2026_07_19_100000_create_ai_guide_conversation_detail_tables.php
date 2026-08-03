<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateAiGuideConversationDetailTables extends Migration
{
    public function up()
    {
        Schema::create('ai_guide_conversations', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('会话主键');
            $table->string('session_id', 64)->unique()->comment('前端会话唯一标识');
            $table->string('client_id', 64)->nullable()->index()->comment('H5 客户端匿名标识');
            $table->string('title', 128)->comment('由首条用户消息生成的会话标题');
            $table->string('status', 20)->default('active')->comment('会话状态：active 活跃、completed 已完成、failed 异常');
            $table->unsignedInteger('message_count')->default(0)->comment('用户和助手消息总数');
            $table->unsignedInteger('request_count')->default(0)->comment('用户请求轮次数');
            $table->unsignedInteger('model_call_count')->default(0)->comment('模型调用总次数');
            $table->unsignedInteger('tool_call_count')->default(0)->comment('工具调用总次数');
            $table->unsignedBigInteger('input_tokens')->default(0)->comment('累计输入 Token');
            $table->unsignedBigInteger('output_tokens')->default(0)->comment('累计输出 Token');
            $table->unsignedBigInteger('cache_read_tokens')->default(0)->comment('累计缓存读取 Token');
            $table->unsignedBigInteger('cache_creation_tokens')->default(0)->comment('累计缓存创建 Token');
            $table->unsignedBigInteger('total_tokens')->default(0)->comment('累计总 Token');
            $table->unsignedInteger('first_token_ms')->nullable()->comment('最近一次请求首字耗时，毫秒');
            $table->unsignedInteger('total_duration_ms')->default(0)->comment('累计请求耗时，毫秒');
            $table->timestamp('first_message_at')->nullable()->comment('首条消息时间');
            $table->timestamp('last_message_at')->nullable()->index()->comment('最后消息时间');
            $table->timestamps();
            $table->index(['status', 'last_message_at']);
        });
        DB::statement("ALTER TABLE ai_guide_conversations COMMENT = 'AI 导购持久化会话汇总表'");

        Schema::create('ai_guide_conversation_requests', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('请求轮次主键');
            $table->unsignedBigInteger('conversation_id')->index()->comment('所属会话主键');
            $table->string('request_id', 64)->unique()->comment('单轮请求唯一标识');
            $table->string('mode', 16)->comment('响应模式：stream 流式、sync 同步');
            $table->boolean('success')->default(true)->comment('请求是否成功');
            $table->unsignedInteger('first_token_ms')->nullable()->comment('首字响应耗时，毫秒');
            $table->unsignedInteger('duration_ms')->default(0)->comment('请求总耗时，毫秒');
            $table->unsignedInteger('input_tokens')->default(0)->comment('本轮输入 Token');
            $table->unsignedInteger('output_tokens')->default(0)->comment('本轮输出 Token');
            $table->unsignedInteger('cache_read_tokens')->default(0)->comment('本轮缓存读取 Token');
            $table->unsignedInteger('cache_creation_tokens')->default(0)->comment('本轮缓存创建 Token');
            $table->unsignedInteger('total_tokens')->default(0)->comment('本轮总 Token');
            $table->string('token_source', 20)->default('estimated')->comment('Token 来源：upstream、estimated、unavailable');
            $table->text('error_message')->nullable()->comment('失败错误摘要');
            $table->timestamp('created_at')->useCurrent()->index()->comment('请求开始时间');
        });
        DB::statement("ALTER TABLE ai_guide_conversation_requests COMMENT = 'AI 导购用户请求轮次明细表'");

        Schema::create('ai_guide_conversation_messages', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('消息主键');
            $table->unsignedBigInteger('conversation_id')->index()->comment('所属会话主键');
            $table->unsignedBigInteger('request_record_id')->nullable()->index()->comment('所属请求轮次主键');
            $table->string('role', 16)->comment('消息角色：user、assistant、system、tool');
            $table->longText('content')->comment('消息正文');
            $table->string('content_format', 20)->default('plain_text')->comment('内容格式：plain_text、markdown、json');
            $table->unsignedInteger('sequence')->comment('会话内消息顺序');
            $table->unsignedInteger('prompt_version')->nullable()->comment('生成消息使用的 Prompt 版本');
            $table->timestamp('created_at')->useCurrent()->comment('消息时间');
            $table->unique(['conversation_id', 'sequence']);
        });
        DB::statement("ALTER TABLE ai_guide_conversation_messages COMMENT = 'AI 导购会话消息明细表'");

        Schema::create('ai_guide_model_calls', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('模型调用主键');
            $table->unsignedBigInteger('conversation_id')->index()->comment('所属会话主键');
            $table->unsignedBigInteger('request_record_id')->index()->comment('所属请求轮次主键');
            $table->unsignedInteger('call_index')->comment('本轮请求中的模型调用序号');
            $table->string('model', 64)->comment('模型名称');
            $table->string('protocol', 20)->comment('调用协议：openai、anthropic');
            $table->boolean('stream')->default(true)->comment('是否为流式调用');
            $table->boolean('thinking_enabled')->default(false)->comment('是否开启深度思考');
            $table->unsignedInteger('input_tokens')->default(0)->comment('输入 Token');
            $table->unsignedInteger('output_tokens')->default(0)->comment('输出 Token');
            $table->unsignedInteger('cache_read_tokens')->default(0)->comment('缓存读取 Token');
            $table->unsignedInteger('cache_creation_tokens')->default(0)->comment('缓存创建 Token');
            $table->unsignedInteger('total_tokens')->default(0)->comment('总 Token');
            $table->string('token_source', 20)->default('estimated')->comment('Token 来源：upstream、estimated');
            $table->unsignedInteger('duration_ms')->default(0)->comment('模型调用耗时，毫秒');
            $table->string('finish_reason', 32)->nullable()->comment('模型结束原因');
            $table->boolean('success')->default(true)->comment('调用是否成功');
            $table->text('error_message')->nullable()->comment('调用失败错误摘要');
            $table->timestamp('created_at')->useCurrent()->comment('调用时间');
        });
        DB::statement("ALTER TABLE ai_guide_model_calls COMMENT = 'AI 导购模型调用及 Token 明细表'");

        Schema::create('ai_guide_tool_calls', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('工具调用主键');
            $table->unsignedBigInteger('conversation_id')->index()->comment('所属会话主键');
            $table->unsignedBigInteger('request_record_id')->index()->comment('所属请求轮次主键');
            $table->string('tool_name', 64)->comment('工具名称');
            $table->longText('arguments_json')->nullable()->comment('脱敏后的工具调用参数 JSON');
            $table->longText('result_summary_json')->nullable()->comment('工具结果摘要 JSON');
            $table->boolean('success')->default(true)->comment('工具调用是否成功');
            $table->unsignedInteger('duration_ms')->default(0)->comment('工具调用耗时，毫秒');
            $table->text('error_message')->nullable()->comment('工具失败错误摘要');
            $table->timestamp('created_at')->useCurrent()->comment('调用时间');
        });
        DB::statement("ALTER TABLE ai_guide_tool_calls COMMENT = 'AI 导购工具调用明细表'");
    }

    public function down()
    {
        Schema::dropIfExists('ai_guide_tool_calls');
        Schema::dropIfExists('ai_guide_model_calls');
        Schema::dropIfExists('ai_guide_conversation_messages');
        Schema::dropIfExists('ai_guide_conversation_requests');
        Schema::dropIfExists('ai_guide_conversations');
    }
}
