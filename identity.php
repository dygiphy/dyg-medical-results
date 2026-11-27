<?php
/** A bounded, body-only form_post route. Never logs callback fields or provider responses. */
define('APP_ROOT', __DIR__);
require APP_ROOT . '/config/config.php';
require APP_ROOT . '/includes/auth-init.php';
require APP_ROOT . '/includes/identity.php';
require APP_ROOT . '/includes/identity-handler.php';
try { $runtime = medical_identity_runtime(); } catch (Throwable) { http_response_code(503); exit('Sign-in service unavailable.'); }
medical_identity_handle($runtime);
