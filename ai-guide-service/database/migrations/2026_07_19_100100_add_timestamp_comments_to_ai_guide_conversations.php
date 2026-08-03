<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddTimestampCommentsToAiGuideConversations extends Migration
{
    public function up()
    {
        DB::statement("ALTER TABLE ai_guide_conversations MODIFY created_at TIMESTAMP NULL DEFAULT NULL COMMENT '会话记录创建时间', MODIFY updated_at TIMESTAMP NULL DEFAULT NULL COMMENT '会话汇总最后更新时间'");
    }

    public function down()
    {
        // Comments are retained because they are schema documentation metadata.
    }
}
