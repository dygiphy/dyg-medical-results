<?php
/**
 * HealthVault – Forgot Password
 *
 * Accepts an email address, generates a secure reset token via
 * AdminAuth::requestPasswordReset(), and emails a reset link to the user.
 * Always shows the same success message regardless of whether the email
 * matches a registered account, to prevent user enumeration.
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

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email     = trim($_POST['email'] ?? '');
    $csrfToken = $_POST['csrf_token'] ?? '';

    if (!AdminSessionManager::validateCsrfToken($csrfToken)) {
        $error = 'Invalid request. Please try again.';
    } elseif ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        $token = AdminAuth::requestPasswordReset($email);

        if ($token !== null) {
            $resetLink = AUTH_RESET_PASSWORD_URL . '?token=' . urlencode($token);
            $subject   = AUTH_APP_NAME . ' – Password Reset';
            $body      = "Hi,\n\nA password reset was requested for your " . AUTH_APP_NAME . " account.\n\n"
                       . "Click the link below to set a new password (valid for 60 minutes):\n\n"
                       . $resetLink . "\n\n"
                       . "If you did not request this, you can safely ignore this email – your password has not been changed.\n\n"
                       . AUTH_APP_NAME;
            $headers   = implode("\r\n", [
                'From: ' . AUTH_APP_NAME . ' <' . AUTH_EMAIL_FROM . '>',
                'Reply-To: ' . AUTH_EMAIL_FROM,
                'Content-Type: text/plain; charset=UTF-8',
                'X-Mailer: PHP/' . PHP_VERSION,
            ]);

            mail($email, $subject, $body, $headers);
        }

        // Always show success – prevents account enumeration
        $success = "If that address is registered, you'll receive a reset link shortly. Check your spam folder if it doesn't arrive within a few minutes.";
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
    <title>Forgot Password – <?= htmlspecialchars(AUTH_APP_NAME) ?></title>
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
        <p class="login-subtitle">Reset your password</p>

        <?php if ($error !== ''): ?>
            <div class="alert alert-error" role="alert"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if ($success !== ''): ?>
            <div class="alert alert-success" role="alert"><?= htmlspecialchars($success) ?></div>
        <?php else: ?>
            <p class="form-hint" style="margin-bottom:1.25rem;">
                Enter the email address for your account and we'll send you a reset link.
            </p>
            <form method="post" action="" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>">
                <div class="form-group">
                    <label class="form-label" for="email">Email Address</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        class="form-input"
                        value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
                        autocomplete="email"
                        placeholder="your@email.com"
                        autofocus
                        required
                    >
                </div>
                <button type="submit" class="btn btn-primary btn-full">Send Reset Link</button>
            </form>
        <?php endif; ?>

        <div class="login-footer">
            <a href="<?= htmlspecialchars(AUTH_LOGIN_URL) ?>" class="login-link">&#8592; Back to sign in</a>
        </div>
    </div>
</div>

</body>
</html>
