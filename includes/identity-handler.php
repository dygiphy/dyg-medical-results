<?php
declare(strict_types=1);
use Dygiphy\Auth\Identity\{BrowserLogin, Rejected};
use StandaloneAuth\Auth\{AdminSessionManager, RememberMeManager};
use StandaloneAuth\Core\Database;
/** @param array|null $runtime Reviewed app adapters. @return void */
function medical_identity_handle(?array $runtime): void
{
    AdminSessionManager::init();
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    try {

        if (!$runtime) { http_response_code(404); exit; }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $_GET !== []
            || preg_match('~\Aapplication/x-www-form-urlencoded(?:\s*;\s*charset\s*=\s*(?:utf-8|"utf-8"))?\z~iD', $_SERVER['CONTENT_TYPE'] ?? '') !== 1
            || (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192) { throw new Rejected('Invalid request.'); }
        $body = file_get_contents('php://input', false, null, 0, 8193);
        if (!is_string($body) || strlen($body) > 8192) { throw new Rejected('Invalid request.'); }
        if (($_POST['intent'] ?? null) === 'begin') {
            $fields = \Dygiphy\Auth\Identity\FormPost::fields($body);
            if (array_diff(array_keys($fields), ['intent', 'csrf_token', 'remember_me'])
                || !AdminSessionManager::validateCsrfToken($fields['csrf_token'] ?? '')
                || !in_array($fields['remember_me'] ?? null, ['0', '1'], true)) { throw new Rejected('Invalid launch.'); }
            medical_identity_end();
            unset($_SESSION['dyg_identity_session']);
            if (AdminSessionManager::getSessionId() !== null) { throw new Rejected('Already signed in.'); }
            $url = $runtime['login']->begin($_SESSION);
            $_SESSION['medical_identity_pending_remember'] = ($fields['remember_me'] ?? '0') === '1';
            if (!session_write_close()) { throw new Rejected('Session unavailable.'); }
            header('Location: ' . $url, true, 303);
            exit;
        }
        $remember = ($_SESSION['medical_identity_pending_remember'] ?? false) === true;
        if (AdminSessionManager::getSessionId() !== null) { throw new Rejected('Already signed in.'); }
        $subject = $runtime['login']->completePost($_SESSION, $body);
        unset($_SESSION['medical_identity_pending_remember']);
        $id = $runtime['gate']->establish($_SESSION, $subject);
        $user = $id ? Database::findOne('admin_users', ['id' => $id, 'is_active' => 1]) : null;
        if (!$user) { throw new Rejected('Access unavailable.'); }
        RememberMeManager::revokePresentedToken();
        RememberMeManager::clearCookie(AdminSessionManager::getCookieDomain(), 'Central sign-in');
        medical_identity_start($user, $remember);
        if ($remember) { $runtime['remember']->issue($_SESSION); }
        if (!session_write_close()) { throw new Rejected('Session unavailable.'); }
        header('Location: ' . AUTH_DEFAULT_REDIRECT, true, 303);
    } catch (Throwable) {
        unset($_SESSION[BrowserLogin::PENDING_KEY], $_SESSION['medical_identity_pending_remember']);
        try { medical_identity_end($runtime['remember'] ?? null); } catch (Throwable) {}
        http_response_code(400);
        echo 'Unable to sign in. Return to the sign-in page and try again.';
    }


}
