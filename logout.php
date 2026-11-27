<?php
/**
 * HealthVault – Logout
 *
 * Destroys the session, removes remember-me cookies, and redirects to login.
 *
 * @package HealthVault
 */

define('APP_ROOT', __DIR__);
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/includes/auth-init.php';

use StandaloneAuth\Auth\AdminSessionManager;
use StandaloneAuth\Auth\AdminAuth;
use StandaloneAuth\Auth\RememberMeManager;

AdminSessionManager::init();
require_once APP_ROOT . '/includes/identity.php';
try { medical_identity_end(); } catch (Throwable) { /* Continue native logout even when storage is unavailable. */ }

$sessionId = AdminSessionManager::getSessionId();
if ($sessionId) {
    $sessionUser = AdminAuth::validateSession($sessionId);
    $userId      = $sessionUser ? (int) $sessionUser['id'] : 0;

    if ($userId > 0) {
        AdminAuth::logout(
            $sessionId,
            $userId,
            $_SERVER['REMOTE_ADDR'] ?? '',
            $_SERVER['HTTP_USER_AGENT'] ?? ''
        );
        RememberMeManager::revokeAllUserTokens($userId);
    }
}

$sessionCfg = AdminSessionManager::getConfig();
RememberMeManager::clearCookie(
    AdminSessionManager::getCookieDomain(),
    'User logged out manually',
    $sessionCfg['is_https'] ?? false
);

// Clear the app-scoped host-only cookie as well as the package's legacy root cookies.
$cookie = session_get_cookie_params();
setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $cookie['path'],
    'domain' => $cookie['domain'], 'secure' => $cookie['secure'], 'httponly' => true, 'samesite' => 'Lax']);
AdminSessionManager::clear();

header('Location: ' . AUTH_LOGIN_URL);
exit;
