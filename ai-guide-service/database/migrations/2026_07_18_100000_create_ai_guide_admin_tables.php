<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateAiGuideAdminTables extends Migration
{
    public function up()
    {
        Schema::create('ai_guide_configs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('config_group', 64);
            $table->string('config_key', 128);
            $table->longText('config_value_json');
            $table->string('status', 20)->default('published');
            $table->unsignedInteger('version')->default(1);
            $table->string('created_by', 64)->default('system');
            $table->string('updated_by', 64)->default('system');
            $table->timestamps();
            $table->unique(['config_group', 'config_key'], 'ai_config_group_key_unique');
            $table->index(['config_group', 'status']);
        });

        Schema::create('ai_guide_shortcuts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name', 64);
            $table->string('icon', 64)->default('Sparkles');
            $table->string('action_type', 20)->default('chat');
            $table->text('action_value')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->boolean('enabled')->default(true);
            $table->string('created_by', 64)->default('system');
            $table->string('updated_by', 64)->default('system');
            $table->timestamps();
            $table->index(['enabled', 'sort']);
        });

        Schema::create('ai_guide_prompt_versions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name', 128);
            $table->longText('content');
            $table->unsignedInteger('version');
            $table->string('status', 20)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->string('published_by', 64)->nullable();
            $table->string('created_by', 64)->default('system');
            $table->timestamps();
            $table->unique(['name', 'version']);
            $table->index(['name', 'status']);
        });

        Schema::create('ai_guide_config_releases', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('release_version');
            $table->longText('snapshot_json');
            $table->string('action', 20)->default('publish');
            $table->string('operator_id', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->unique('release_version');
        });

        Schema::create('ai_guide_admin_audit_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('operator_id', 64);
            $table->string('action', 64);
            $table->string('resource_type', 64);
            $table->string('resource_id', 64)->nullable();
            $table->longText('before_json')->nullable();
            $table->longText('after_json')->nullable();
            $table->string('ip', 64)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['resource_type', 'resource_id']);
            $table->index(['operator_id', 'created_at']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('ai_guide_admin_audit_logs');
        Schema::dropIfExists('ai_guide_config_releases');
        Schema::dropIfExists('ai_guide_prompt_versions');
        Schema::dropIfExists('ai_guide_shortcuts');
        Schema::dropIfExists('ai_guide_configs');
    }
}
