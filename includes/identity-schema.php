<?php
declare(strict_types=1);
/** @param PDO $db App-owned connection. @return void Explicit, repeatable additive migration. */
function medical_install_identity_schema(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS medical_identity_links (
        issuer VARBINARY(512) NOT NULL, subject VARBINARY(255) NOT NULL,
        admin_user_id BIGINT NOT NULL, PRIMARY KEY (issuer, subject),
        UNIQUE KEY medical_identity_user (admin_user_id)) ENGINE=InnoDB');
    if (!$db->query("SHOW COLUMNS FROM auth_tokens LIKE 'second_factor_verified'")->fetch()) {
        $db->exec('ALTER TABLE auth_tokens ADD second_factor_verified TINYINT(1) NOT NULL DEFAULT 0');
    }
    (new \Dygiphy\Auth\Adapters\Standalone\AttemptStore($db))->install();
    $engine = $db->query('SELECT @@SESSION.default_storage_engine')->fetchColumn();
    $db->exec('SET SESSION default_storage_engine = InnoDB');
    try { \Dygiphy\Auth\Identity\RememberedSession::install($db); }
    finally { $db->exec('SET SESSION default_storage_engine = ' . $db->quote($engine)); }
    $tables = $db->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('admin_users','admin_sessions','auth_tokens',
        'medical_identity_links','dyg_identity_remember')")->fetchAll(PDO::FETCH_KEY_PAIR);
    if (count($tables) !== 5 || array_diff($tables, ['InnoDB'])) {
        throw new RuntimeException('Medical Results auth requires InnoDB storage.');
    }
}
