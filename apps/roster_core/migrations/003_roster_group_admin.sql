-- 部員名簿 第3段階（kintone管理サイトの団体管理で ID7 に保存する）の追加分
-- 対象DB: fitsc_forms（001・002 を適用済みであること）
-- 既存データは書き換えない。CREATE TABLE IF NOT EXISTS / ADD COLUMN IF NOT EXISTS のため再実行できる（MariaDB 10.0.2 以降）。
-- 生成: php tools/roster_migration_sql.php 003 （apps/roster_core/schema.php が正）

SET NAMES utf8mb4;

-- roster_group_changes
CREATE TABLE IF NOT EXISTS roster_group_changes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    group_code VARCHAR(32) NOT NULL,
    action VARCHAR(16) NOT NULL,
    kintone_app_id INT UNSIGNED DEFAULT NULL,
    kintone_record_id BIGINT UNSIGNED DEFAULT NULL,
    revision_before INT UNSIGNED DEFAULT NULL,
    revision_after INT UNSIGNED DEFAULT NULL,
    changes_json LONGTEXT NOT NULL,
    effects_json LONGTEXT DEFAULT NULL,
    actor_login VARCHAR(190) DEFAULT NULL,
    actor_name VARCHAR(190) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_roster_group_changes_group (group_code, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- roster_group_verifications.revoked_at
ALTER TABLE roster_group_verifications ADD COLUMN IF NOT EXISTS revoked_at DATETIME DEFAULT NULL AFTER verified_at;

