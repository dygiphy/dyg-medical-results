<?php
/**
 * HealthVault – Reset Password
 *
 * Validates the token received from the emailed reset link and allows the user
 * to set a new password via AdminAuth::resetPasswordWithToken().
 *
 * @package HealthVault
 */

define('APP_ROOT', __DIR__);
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/includes/auth-init.php';

use StandaloneAuth\Auth\AdminAuth;
use StandaloneAuth\Auth\AdminSessionManager;

AdminSessionManager::init();

// Redirect if already authenticated
$sessionId = AdminSessionManager::getSessionId();
if ($sessionId && AdminAuth::validateSession($sessionId)) {
    header('Location: ' . AUTH_DEFAULT_REDIRECT);
    exit;
}

$token   = trim($_GET['token'] ?? $_POST['token'] ?? '');
$error   = '';
$success = '';

// Token must be 64 hex characters
$tokenValid = preg_match('/^[0-9a-f]{64}$/', $token) === 1;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken  = $_POST['csrf_token'] ?? '';
    $password   = $_POST['password'] ?? '';
    $passwordCfm = $_POST['password_confirm'] ?? '';

    if (!AdminSessionManager::validateCsrfToken($csrfToken)) {
        $error = 'Invalid request. Please try again.';
    } elseif (!$tokenValid) {
        $error = 'This reset link is invalid or has already been used.';
    } elseif ($password === '') {
        $error = 'Please enter a new password.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($password !== $passwordCfm) {
        $error = 'Passwords do not match.';
    } else {
        try {
            $ok = AdminAuth::resetPasswordWithToken($token, $password);
            if ($ok) {
                $success = 'Your password has been updated. You can now sign in with your new password.';
                $token   = '';
            } else {
                $error = 'This reset link is invalid or has expired. Please request a new one.';
            }
        } catch (Exception $e) {
            $error = $e->getMessage();
        }
    }
}

$csrfToken = AdminSessionManager::getCsrfToken();
?>
<!DOCTYPE html>
<html lang="en-AU">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0D3B66">
    <title>Reset Password – <?= htmlspecialchars(AUTH_APP_NAME) ?></title>
    <link rel="apple-touch-icon" href="<?= BASE_URL ?>assets/icons/icon-180.png">
    <link rel="icon" type="image/png" sizes="32x32" href="<?= BASE_URL ?>assets/icons/favicon-32.png">
    <link rel="shortcut icon" href="<?= BASE_URL ?>assets/icons/favicon-32.png">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/app.css?v=<?= filemtime(APP_ROOT . '/assets/css/app.css') ?>">
</head>
<body class="login-body">

<div class="login-wrap">
    <div class="login-card">
        <div class="login-logo">
            <svg width="48" height="48" viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                <rect width="48" height="48" rx="12" fill="#0D3B66"/>
                <path d="M24 10C16.268 10 10 16.268 10 24C10 31.732 16.268 38 24 38C31.732 38 38 31.732 38 24C38 16.268 31.732 10 24 10ZM24 14C29.523 14 34 18.477 34 24C34 29.523 29.523 34 24 34C18.477 34 14 29.523 14 24C14 18.477 18.477 14 24 14Z" fill="#17B0BD" opacity="0.4"/>
                <path d="M22 19H26V22H29V26H26V29H22V26H19V22H22V19Z" fill="#17B0BD"/>
            </svg>
        </div>
        <h1 class="login-title"><?= htmlspecialchars(AUTH_APP_NAME) ?></h1>
        <p class="login-subtitle">Set a new password</p>

        <?php if ($error !== ''): ?>
            <div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if ($success !== ''): ?>
            <div class="alert alert-success" role="alert"><?= htmlspecialchars($success) ?></div>
            <a href="<?= htmlspecialchars(AUTH_LOGIN_URL) ?>" class="btn btn-primary btn-full">Sign In</a>

        <?php elseif (!$tokenValid): ?>
            <div class="alert alert-error" role="alert">This reset link is invalid or has already been used.</div>
            <div class="login-footer">
                <a href="<?= htmlspecialchars(AUTH_FORGOT_PASSWORD_URL) ?>" class="login-link">Request a new reset link</a>
            </div>

        <?php else: ?>
            <form method="post" action="" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>">
                <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES) ?>">

                <div class="form-group">
                    <label class="form-label" for="password">New Password</label>
                    <input
                        type="password"
                        id="password"
                        name="password"
                        class="form-input"
                        autocomplete="new-password"
                        placeholder="Minimum 8 characters"
                        minlength="8"
                        autofocus
                        required
                    >
                </div>

                <div class="form-group">
                    <label class="form-label" for="password_confirm">Confirm New Password</label>
                    <input
                        type="password"
                        id="password_confirm"
                        name="password_confirm"
                        class="form-input"
                        autocomplete="new-password"
                        placeholder="Re-enter your new password"
                        minlength="8"
                        required
                    >
                </div>

                <button type="submit" class="btn btn-primary btn-full">Set New Password</button>
            </form>

            <div class="login-footer">
                <a href="<?= htmlspecialchars(AUTH_LOGIN_URL) ?>" class="login-link">&#8592; Back to sign in</a>
            </div>
        <?php endif; ?>
    </div>
</div>

</body>
</html>
