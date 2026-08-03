<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddCommentsToAiGuideAdminTables extends Migration
{
    public function up()
    {
        $statements = [
            "ALTER TABLE ai_guide_configs COMMENT = 'AI 导购运行配置表'",
            "ALTER TABLE ai_guide_configs MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '配置主键', MODIFY config_group VARCHAR(64) NOT NULL COMMENT '配置分组，如 h5、model', MODIFY config_key VARCHAR(128) NOT NULL COMMENT '配置项唯一键', MODIFY config_value_json LONGTEXT NOT NULL COMMENT 'JSON 编码的配置值', MODIFY status VARCHAR(20) NOT NULL DEFAULT 'published' COMMENT '配置状态：draft 草稿、published 已发布', MODIFY version INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '配置版本号', MODIFY created_by VARCHAR(64) NOT NULL DEFAULT 'system' COMMENT '创建人账号或标识', MODIFY updated_by VARCHAR(64) NOT NULL DEFAULT 'system' COMMENT '最后更新人账号或标识', MODIFY created_at TIMESTAMP NULL DEFAULT NULL COMMENT '创建时间', MODIFY updated_at TIMESTAMP NULL DEFAULT NULL COMMENT '最后更新时间'",

            "ALTER TABLE ai_guide_shortcuts COMMENT = 'AI 导购 H5 快捷入口配置表'",
            "ALTER TABLE ai_guide_shortcuts MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '快捷入口主键', MODIFY name VARCHAR(64) NOT NULL COMMENT '前端展示名称', MODIFY icon VARCHAR(64) NOT NULL DEFAULT 'Sparkles' COMMENT '前端图标组件名称', MODIFY action_type VARCHAR(20) NOT NULL DEFAULT 'chat' COMMENT '动作类型：chat、panel、url', MODIFY action_value TEXT NULL COMMENT '动作参数：消息文本、面板标识或跳转地址', MODIFY sort INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '排序值，越小越靠前', MODIFY enabled TINYINT(1) NOT NULL DEFAULT 1 COMMENT '是否启用：1 启用、0 停用', MODIFY created_by VARCHAR(64) NOT NULL DEFAULT 'system' COMMENT '创建人账号或标识', MODIFY updated_by VARCHAR(64) NOT NULL DEFAULT 'system' COMMENT '最后更新人账号或标识', MODIFY created_at TIMESTAMP NULL DEFAULT NULL COMMENT '创建时间', MODIFY updated_at TIMESTAMP NULL DEFAULT NULL COMMENT '最后更新时间'",

            "ALTER TABLE ai_guide_prompt_versions COMMENT = 'AI 导购提示词版本表'",
            "ALTER TABLE ai_guide_prompt_versions MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '提示词版本主键', MODIFY name VARCHAR(128) NOT NULL COMMENT '提示词名称，用于区分使用场景', MODIFY content LONGTEXT NOT NULL COMMENT '提示词完整内容', MODIFY version INT UNSIGNED NOT NULL COMMENT '同名提示词的递增版本号', MODIFY status VARCHAR(20) NOT NULL DEFAULT 'draft' COMMENT '版本状态：draft 草稿、published 已发布、archived 已归档', MODIFY published_at TIMESTAMP NULL DEFAULT NULL COMMENT '发布时间', MODIFY published_by VARCHAR(64) NULL DEFAULT NULL COMMENT '发布人账号或标识', MODIFY created_by VARCHAR(64) NOT NULL DEFAULT 'system' COMMENT '创建人账号或标识', MODIFY created_at TIMESTAMP NULL DEFAULT NULL COMMENT '创建时间', MODIFY updated_at TIMESTAMP NULL DEFAULT NULL COMMENT '最后更新时间'",

            "ALTER TABLE ai_guide_config_releases COMMENT = 'AI 导购配置发布与回滚记录表'",
            "ALTER TABLE ai_guide_config_releases MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '发布记录主键', MODIFY release_version INT UNSIGNED NOT NULL COMMENT '全局发布版本号', MODIFY snapshot_json LONGTEXT NOT NULL COMMENT '本次发布的完整配置快照 JSON', MODIFY action VARCHAR(20) NOT NULL DEFAULT 'publish' COMMENT '发布动作：publish 发布、rollback 回滚', MODIFY operator_id VARCHAR(64) NOT NULL COMMENT '操作人账号或标识', MODIFY created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '操作时间'",

            "ALTER TABLE ai_guide_admin_audit_logs COMMENT = 'AI 导购后台管理操作审计日志表'",
            "ALTER TABLE ai_guide_admin_audit_logs MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '审计日志主键', MODIFY operator_id VARCHAR(64) NOT NULL COMMENT '操作人账号或标识', MODIFY action VARCHAR(64) NOT NULL COMMENT '操作动作标识', MODIFY resource_type VARCHAR(64) NOT NULL COMMENT '被操作资源类型', MODIFY resource_id VARCHAR(64) NULL DEFAULT NULL COMMENT '被操作资源主键或标识', MODIFY before_json LONGTEXT NULL COMMENT '变更前数据 JSON', MODIFY after_json LONGTEXT NULL COMMENT '变更后数据 JSON', MODIFY ip VARCHAR(64) NULL DEFAULT NULL COMMENT '操作者 IP 地址', MODIFY user_agent TEXT NULL COMMENT '操作者浏览器 User-Agent', MODIFY created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '操作时间'",

            "ALTER TABLE ai_guide_admin_users COMMENT = 'AI 导购后台独立管理员账号表'",
            "ALTER TABLE ai_guide_admin_users MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '管理员主键', MODIFY username VARCHAR(64) NOT NULL COMMENT '管理员登录账号', MODIFY password VARCHAR(255) NOT NULL COMMENT '加密后的登录密码', MODIFY display_name VARCHAR(64) NOT NULL COMMENT '管理员显示名称', MODIFY role VARCHAR(32) NOT NULL DEFAULT 'operator' COMMENT '角色标识，如 super_admin、operator', MODIFY permissions_json LONGTEXT NULL COMMENT '权限标识数组 JSON', MODIFY enabled TINYINT(1) NOT NULL DEFAULT 1 COMMENT '账号是否启用：1 启用、0 停用', MODIFY last_login_at TIMESTAMP NULL DEFAULT NULL COMMENT '最后登录时间', MODIFY created_at TIMESTAMP NULL DEFAULT NULL COMMENT '创建时间', MODIFY updated_at TIMESTAMP NULL DEFAULT NULL COMMENT '最后更新时间'",
        ];

        foreach ($statements as $statement) {
            DB::statement($statement);
        }
    }

    public function down()
    {
        // Comments are documentation metadata and are intentionally retained on rollback.
    }
}
