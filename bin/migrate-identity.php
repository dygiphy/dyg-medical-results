<?php
/** Explicit additive schema installation. CLI only; no account, role or data changes. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/config/config.php';
require APP_ROOT . '/includes/auth-init.php';
require APP_ROOT . '/includes/identity-schema.php';
medical_install_identity_schema(\StandaloneAuth\Core\Database::getConnection());
echo "Medical Results additive Identity schema ready.\n";
