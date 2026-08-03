<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddReleaseNoteToAiGuidePromptVersions extends Migration
{
    public function up()
    {
        Schema::table('ai_guide_prompt_versions', function (Blueprint $table) {
            $table->string('release_note', 255)->nullable()->after('status')->comment('版本发布说明或回滚来源说明');
        });
    }

    public function down()
    {
        Schema::table('ai_guide_prompt_versions', function (Blueprint $table) { $table->dropColumn('release_note'); });
    }
}

