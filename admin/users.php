<?php
/**
 * HealthVault – User Management
 *
 * Admin-only interface for listing, creating, editing, and deactivating user
 * accounts. Wraps the standalone-auth-package user management UI.
 * Requires the 'admin' role or higher.
 *
 * @package HealthVault
 */

define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/includes/auth-init.php';

// The package's UI reads AUTH_USERS_API_URL for the AJAX endpoint
if (!defined('AUTH_USERS_API_URL')) {
    define('AUTH_USERS_API_URL', BASE_URL . 'api/users.php');
}

require_once APP_ROOT . '/includes/require-auth.php';

require APP_ROOT . '/standalone-auth-package/ui/users.php';
