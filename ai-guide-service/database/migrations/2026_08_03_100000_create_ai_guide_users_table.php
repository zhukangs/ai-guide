<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateAiGuideUsersTable extends Migration
{
    public function up()
    {
        Schema::create('ai_guide_users', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('用户主键');
            $table->string('client_id', 64)->unique()->comment('H5 客户端匿名标识，关联 ai_guide_conversations.client_id');
            $table->string('nickname', 32)->nullable()->comment('用户昵称');
            $table->string('phone', 20)->nullable()->comment('手机号（仅存储，不验证）');
            $table->string('avatar', 255)->nullable()->comment('头像 URL（预留）');
            $table->timestamps();
        });
        DB::statement("ALTER TABLE ai_guide_users COMMENT = 'AI 导购用户资料表，通过 client_id 关联匿名会话'");
    }

    public function down()
    {
        Schema::dropIfExists('ai_guide_users');
    }
}
