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

AdminSessionManager::clear();

header('Location: ' . AUTH_LOGIN_URL);
exit;
