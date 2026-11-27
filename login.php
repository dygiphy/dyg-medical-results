<?php
/** HealthVault uses the canonical package's native and central login screen. */
define('APP_ROOT', __DIR__);
require APP_ROOT . '/config/config.php';
require APP_ROOT . '/includes/auth-init.php';
require APP_ROOT . '/includes/browser-auth.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
if (medical_browser_user()) {
    header('Location: ' . AUTH_DEFAULT_REDIRECT);
    exit;
}
// A new explicit sign-in may start after a central denial; protected routes never clear this marker.
unset($_SESSION[\Dygiphy\Auth\Identity\SessionGate::SESSION_KEY], $_SESSION[MEDICAL_IDENTITY_BINDING]);
unset($_SESSION['redirect_after_login']);
define('AUTH_USE_SHARED_LOGIN', true);
define('AUTH_UI_ASSET_URL', BASE_URL . 'assets/auth');
define('AUTH_UI_ASSET_VERSION', 'e33940f');
try {
    if (medical_identity_runtime()) {
        define('AUTH_IDENTITY_LOGIN_URL', BASE_URL . 'identity.php');
        define('AUTH_IDENTITY_LOGIN_METHOD', 'POST');
        define('AUTH_IDENTITY_LOGIN_FIELDS', ['intent' => 'begin']);
    }
} catch (Throwable) { $authLoginError = 'Dygiphy sign-in is temporarily unavailable. Please retry later.'; }
require APP_ROOT . '/standalone-auth-package/ui/login.php';
