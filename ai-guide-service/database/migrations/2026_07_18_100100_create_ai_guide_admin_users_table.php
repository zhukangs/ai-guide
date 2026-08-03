<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateAiGuideAdminUsersTable extends Migration
{
    public function up()
    {
        Schema::create('ai_guide_admin_users', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('username', 64)->unique();
            $table->string('password');
            $table->string('display_name', 64);
            $table->string('role', 32)->default('operator');
            $table->longText('permissions_json')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
            $table->index(['enabled', 'role']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('ai_guide_admin_users');
    }
}
