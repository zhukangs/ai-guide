<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddOperatorNameToAiGuideAdminAuditLogs extends Migration
{
    public function up()
    {
        Schema::table('ai_guide_admin_audit_logs', function (Blueprint $table) {
            $table->string('operator_name', 64)->nullable()->after('operator_id')->comment('操作发生时的管理员名称快照');
        });
        DB::statement("UPDATE ai_guide_admin_audit_logs l LEFT JOIN ai_guide_admin_users u ON u.id = CAST(l.operator_id AS UNSIGNED) SET l.operator_name = COALESCE(u.display_name, u.username, l.operator_id) WHERE l.operator_name IS NULL");
    }

    public function down()
    {
        Schema::table('ai_guide_admin_audit_logs', function (Blueprint $table) { $table->dropColumn('operator_name'); });
    }
}

