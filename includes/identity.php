<?php
declare(strict_types=1);

use Dygiphy\Auth\Identity\{BrowserLogin, Config, GrantReader, GrantUnavailable, RememberedSession, Rejected, SessionGate, Subject};
use StandaloneAuth\Auth\{AdminAuth, AdminSessionManager, RememberMeManager};
use StandaloneAuth\Core\Database;

const MEDICAL_IDENTITY_COOKIE = 'healthvault_identity_remember';
const MEDICAL_IDENTITY_BINDING = 'healthvault_identity_native';

/** @return array|null Trusted, app-private configuration; absent means disabled. */
function medical_identity_runtime(): ?array
{
    static $runtime = null;
    if ($runtime !== null) { return $runtime; }
    $path = defined('MEDICAL_IDENTITY_CONFIG') ? MEDICAL_IDENTITY_CONFIG : '';
    if ($path === '') { return null; }
    $real = realpath($path);
    $web = realpath($_SERVER['DOCUMENT_ROOT'] ?? APP_ROOT) ?: realpath(APP_ROOT);
    if (!$real || is_link($path) || str_starts_with(strtolower(str_replace('\\', '/', $real)),
        rtrim(strtolower(str_replace('\\', '/', $web)), '/') . '/')
        || (DIRECTORY_SEPARATOR === '/' && (fileperms($real) & 0077) !== 0)) {
        throw new RuntimeException('Medical Results Identity configuration unavailable.');
    }
    $s = json_decode(file_get_contents($real), true, 16, JSON_THROW_ON_ERROR);
    if (($s['enabled'] ?? false) !== true) { return null; }
    if (($s['provisioning_enabled'] ?? false) !== false) {
        throw new Rejected('First-sign-in provisioning is not enabled for Medical Results.');
    }
    if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
        throw new Rejected('Identity requires HTTPS.');
    }
    $issuer = 'https://login.dygiphy.com.au';
    foreach (['authorization_endpoint', 'token_endpoint'] as $key) {
        if (!is_string($s[$key] ?? null) || !str_starts_with($s[$key], $issuer . '/')) {
            throw new Rejected('Identity endpoints unavailable.');
        }
    }
    // This app deliberately enables existing exact links only. No profile/role import.
    $config = new Config(true, $issuer, 'medical-results', $s['client_secret'],
        $s['authorization_endpoint'], $s['token_endpoint'],
        'https://apps.dygiphy.com.au/medical-results/identity.php', $s['rsa_public_keys'],
        $s['client_auth_method'], 'form_post', false);
    if (empty($s['entitlement_client_cert']) || empty($s['entitlement_client_key'])) {
        throw new Rejected('Identity transport unavailable.');
    }
    foreach (['entitlement_client_cert', 'entitlement_client_key'] as $field) {
        $credential = realpath($s[$field]);
        if (!$credential || is_link($s[$field]) || !is_file($credential)
            || str_starts_with(strtolower(str_replace('\\', '/', $credential)),
                rtrim(strtolower(str_replace('\\', '/', $web)), '/') . '/')
            || str_starts_with(strtolower(str_replace('\\', '/', $credential)),
                rtrim(strtolower(str_replace('\\', '/', realpath(APP_ROOT))), '/') . '/')) {
            throw new Rejected('Identity credentials must be outside application and document roots.');
        }
    }
    $reader = new GrantReader('https://identity-grants.dygiphy.com.au/v1/grants/check',
        $config->clientId, $issuer, $s['entitlement_key'], null,
        $s['entitlement_client_cert'], $s['entitlement_client_key']);
    $gate = new SessionGate($config, $reader(...), medical_identity_link(...),
        static fn(int $id): bool => Database::findOne('admin_users', ['id' => $id, 'is_active' => 1]) !== null);
    return $runtime = ['login' => new BrowserLogin($config), 'gate' => $gate,
        'remember' => new RememberedSession(Database::getConnection(), $gate, MEDICAL_IDENTITY_COOKIE,
            BASE_URL, RememberMeManager::getTokenLifetimeDays())];
}

/** @param Subject $subject Verified issuer/subject. @return int|null Exact preapproved local ID. */
function medical_identity_link(Subject $subject): ?int
{
    $q = Database::getConnection()->prepare('SELECT admin_user_id FROM medical_identity_links WHERE issuer = ? AND subject = ?');
    $q->execute([$subject->issuer, $subject->sub]);
    $id = $q->fetchColumn();
    return $id === false ? null : (int) $id;
}

/** @return bool A central credential must be handled before native fallback. */
function medical_identity_present(): bool
{
    return SessionGate::isFederated($_SESSION) || isset($_SESSION[MEDICAL_IDENTITY_BINDING])
        || array_key_exists(MEDICAL_IDENTITY_COOKIE, $_COOKIE);
}

/** @param array $user Existing active account. @param bool $remember Extended native lifetime. @return void */
function medical_identity_start(array $user, bool $remember): void
{
    if (!session_regenerate_id(true)) { throw new Rejected('Session unavailable.'); }
    $session = AdminAuth::createSession((int) $user['id'], $_SERVER['REMOTE_ADDR'] ?? '', $_SERVER['HTTP_USER_AGENT'] ?? '', $remember);
    $_SESSION[MEDICAL_IDENTITY_BINDING] = $session['session_id'];
    AdminSessionManager::store($session, $user);
}

/** @param RememberedSession|null $remember Callback adapter, including newly issued credentials. @return void */
function medical_identity_end(?RememberedSession $remember = null): void
{
    $bound = $_SESSION[MEDICAL_IDENTITY_BINDING] ?? null;
    unset($_SESSION[MEDICAL_IDENTITY_BINDING], $_SESSION[SessionGate::SESSION_KEY]);
    try {
        try {
            if (is_string($bound)) { AdminAuth::destroySession($bound); }
        } finally {
            if ($remember !== null) { $remember->revoke($_COOKIE); }
            elseif (isset($_COOKIE[MEDICAL_IDENTITY_COOKIE])) {
                RememberedSession::revokeCredential(Database::getConnection(), $_COOKIE[MEDICAL_IDENTITY_COOKIE]);
            }
        }
    } finally {
        if ($bound === AdminSessionManager::getSessionId()) {
            unset($_SESSION['admin_session_id'], $_SESSION['admin_user']);
        }
        setcookie(MEDICAL_IDENTITY_COOKIE, '', ['expires' => time() - 3600, 'path' => BASE_URL,
            'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
        unset($_COOKIE[MEDICAL_IDENTITY_COOKIE]);
    }
}

/** @param array|null $user Validated native account. @param array|null $runtime Injectable synthetic runtime for fixtures. @return array|null */
function medical_identity_user(?array $user, ?array $runtime): ?array
{
    $marked = SessionGate::isFederated($_SESSION) || isset($_SESSION[MEDICAL_IDENTITY_BINDING]);
    try {
        $id = $marked && $runtime ? $runtime['gate']->current($_SESSION) : null;
        $bound = $_SESSION[MEDICAL_IDENTITY_BINDING] ?? null;
        if ($id !== null && $user && $bound === AdminSessionManager::getSessionId() && (int) $user['id'] === $id) {
            return $user;
        }
        if ($runtime && !$user && (!$marked || ($id !== null && $bound === AdminSessionManager::getSessionId()))
            && $runtime['remember']->presented($_COOKIE)) {
            $saved = [];
            $restored = $runtime['remember']->restore($saved, $_COOKIE);
            $account = $restored ? Database::findOne('admin_users', ['id' => $restored, 'is_active' => 1]) : null;
            if ($account && (!$marked || $id === $restored)) {
                $_SESSION[SessionGate::SESSION_KEY] = $saved[SessionGate::SESSION_KEY];
                medical_identity_start($account, true);
                return $account;
            }
        }
    } catch (GrantUnavailable $error) {
        throw $error; // 503, retain credentials, never fall through to native remember.
    } catch (Throwable) {
        // Definitive failure retires this browser's central credentials.
    }
    try { medical_identity_end($runtime['remember'] ?? null); RememberMeManager::revokePresentedToken(); }
    finally {
        unset($_SESSION['admin_session_id'], $_SESSION['admin_user']);
        RememberMeManager::clearCookie(AdminSessionManager::getCookieDomain(), 'Central session ended');
        $_SESSION[SessionGate::SESSION_KEY] = false;
    }
    return null;
}
