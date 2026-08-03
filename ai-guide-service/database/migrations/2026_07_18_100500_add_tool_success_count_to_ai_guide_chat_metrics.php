<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddToolSuccessCountToAiGuideChatMetrics extends Migration
{
    public function up()
    {
        Schema::table('ai_guide_chat_metrics', function (Blueprint $table) {
            $table->unsignedInteger('tool_success_count')->default(0)->after('tool_call_count')->comment('成功完成的工具调用数量');
        });
    }
    public function down()
    {
        Schema::table('ai_guide_chat_metrics', function (Blueprint $table) { $table->dropColumn('tool_success_count'); });
    }
}

