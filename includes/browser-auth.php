<?php
/** Host-owned authentication resolver shared by login, pages and nested APIs. */
require_once __DIR__ . '/identity.php';
use StandaloneAuth\Auth\{AdminAuth, AdminSessionManager, RememberMeManager};
use StandaloneAuth\Core\Database;

/**
 * @param Closure|null $identityRuntime Trusted adapter factory substitute for isolated fixtures only.
 * @return array|null Validated account with original role and ownership ID.
 */
function medical_browser_user(?Closure $identityRuntime = null): ?array
{
    AdminSessionManager::init();
    $token = AdminSessionManager::getSessionId();
    $user = $token ? AdminAuth::validateSession($token) : null;
    if (medical_identity_present()) {
        try { return medical_identity_user($user, ($identityRuntime ?? medical_identity_runtime(...))()); }
        catch (\Dygiphy\Auth\Identity\GrantUnavailable) {
            http_response_code(503);
            header('Cache-Control: no-store');
            header('Content-Type: application/json');
            exit(json_encode(['success' => false, 'error' => 'Sign-in service temporarily unavailable. Please retry.']));
        } catch (Throwable) {
            return medical_identity_user($user, null);
        }
    }
    if ($user) { return $user; }
    $restored = null;
    $id = RememberMeManager::validateToken(static function(int $id) use (&$restored): void {
        $account = Database::findOne('admin_users', ['id' => $id, 'is_active' => 1]);
        if (!$account) { throw new RuntimeException('Account unavailable.'); }
        $session = AdminAuth::createSession($id, $_SERVER['REMOTE_ADDR'] ?? '', $_SERVER['HTTP_USER_AGENT'] ?? '', true);
        $restored = ['account' => $account, 'session' => $session];
    }, AdminSessionManager::getCookieDomain(), AdminSessionManager::getConfig()['is_https'] ?? false);
    if (!$id || !$restored) { return null; }
    if (!session_regenerate_id(true)) {
        AdminAuth::destroySession($restored['session']['session_id']);
        return null;
    }
    AdminSessionManager::store($restored['session'], $restored['account']);
    return $restored['account'];
}
