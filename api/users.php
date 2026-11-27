<?php
/**
 * HealthVault – User Management API
 *
 * REST endpoint for user CRUD operations. Delegates to the
 * standalone-auth-package user API. Requires authentication and the 'admin'
 * role or higher.
 *
 * Methods:
 *   GET    – list all users
 *   POST   – create a user  (JSON body)
 *   PUT    – update a user  (JSON body with 'id')
 *   DELETE – delete a user  (?id= query parameter)
 *
 * @package HealthVault
 */

define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/includes/auth-init.php';

require_once APP_ROOT . '/includes/require-auth.php';

require APP_ROOT . '/standalone-auth-package/ui/api/users.php';
