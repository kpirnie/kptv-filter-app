<?php

/**
 * main.php
 * 
 * This is the main include for the app
 * 
 * @since 8.4
 * @author Kevin Pirnie <me@kpirnie.com>
 * @package KP Library
 * 
 */

// force off regardless of debug setting -- never expose to browser
@ini_set('display_errors', 0);

// hold the app path
$appPath = dirname(__FILE__, 2) . '/';

// include our vendor autoloader
include_once $appPath . 'vendor/autoload.php';

// define the primary app path if not already defined
defined('KPTV_PATH') || define('KPTV_PATH', $appPath);

// config lives outside webroot
defined('KPTV_CONFIG_PATH') || define('KPTV_CONFIG_PATH', KPTV_PATH . '/config.json');

// create our fake alias if it doesn't already exist
if (! class_exists('KPTV')) {

    // redeclare this
    class KPTV extends KPTV_Static {}
}

// ensure the cache directory exists and is writable
$cachePath = KPTV_PATH . '.cache/';
if (! is_dir($cachePath)) {
    mkdir($cachePath, 0755, true);
}

// configure the cache BEFORE get_full_config() is called
\KPT\Cache::configure([
    'path'             => $cachePath,
    'prefix'           => KPTV::get_cache_prefix(),
    'allowed_backends' => ['array', 'opcache', 'redis'],
]);

// hold our full config to avoid repeated lookups
$_config = KPTV::get_full_config();

// setup the database config definitions
$_db = $_config->database ?? new stdClass();

// hold the database config in the global config for easy access
$_config->database = $_db;

// define the app URI
defined('KPTV_URI') || define('KPTV_URI', rtrim((string)($_config->mainuri ?? ''), '/') . '/');
defined('KPT_URI') || define('KPT_URI', rtrim((string)($_config->mainuri ?? ''), '/') . '/');
defined('KPTV_XC_URI') || define('KPTV_XC_URI', $_config->xcuri ?? '');

// define our app name
defined('APP_NAME') || define('APP_NAME', $_config->appname ?? 'KPTV');

// Export clients authenticate using the URL credentials without a browser session.
$requestPath = \KPT\Router::sanitizePath(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? '';
$xtreamApi = in_array($requestPath, ['/player_api.php', '/xc', '/api/xtream'], true);
$xmltvApi = in_array($requestPath, ['/api/xmltv', '/xmltv.php'], true);
$segments = explode('/', trim($requestPath, '/'));
$playlistPath = $segments[0] === 'playlist';
$playbackPath = in_array($segments[0], ['live', 'movie', 'series', 'episodes'], true);
$statelessRequest = ($xtreamApi && in_array($requestMethod, ['GET', 'POST'], true))
    || ($requestMethod === 'GET' && ($xmltvApi
        || ($playlistPath && in_array(count($segments), [3, 4], true))
        || ($playbackPath && count($segments) === 4)));
$invalidCredentialPath = ($playlistPath || $playbackPath) && !$statelessRequest;

if (!$statelessRequest && !$invalidCredentialPath) {
    \KPT\Session::start();
}

// setup our environment
$_debug = (bool)($_config->debug_app ?? false);
defined('KPTV_DEBUG') || define('KPTV_DEBUG', $_debug);

// if we are debugging
if ($_debug) {
    error_reporting(E_ALL);
    @ini_set('log_errors', 1);
} else {
    error_reporting(0);
}

// The router's debug trace includes route parameters on credential-bearing paths.
$credentialRequest = $xtreamApi || $xmltvApi || $playlistPath || $playbackPath
    || in_array($requestPath, ['/proxy/stream', '/validate', '/users/reset'], true);
new \KPT\Logger(KPTV_DEBUG && !$credentialRequest);

// hold our constant definitions
defined('DB_DRIVER') || define('DB_DRIVER', (string)($_db->driver ?? 'sqlite'));
defined('DB_SERVER') || define('DB_SERVER', (string)($_db->server ?? ''));
defined('DB_SCHEMA') || define('DB_SCHEMA', (string)($_db->schema ?? ''));
defined('DB_PATH') || define('DB_PATH', (string)($_db->path ?? ''));
defined('DB_USER') || define('DB_USER', (string)($_db->username ?? ''));
defined('DB_PASS') || define('DB_PASS', (string)($_db->password ?? ''));
defined('TBL_PREFIX') || define('TBL_PREFIX', (string)($_db->tbl_prefix ?? ''));

// hold the global cli args
global $argv;

// make sure this only runs if called from a web browser
if (
    php_sapi_name() !== 'cli' &&
    (! isset($argv) ||
        ! is_array($argv) ||
        empty($argv) ||
        realpath($argv[0]) !==
        realpath(__FILE__))
) {

    // hold the routes path
    $routes_path = KPTV_PATH . 'views/routes.php';

    // make sure the routes file exists
    if (file_exists($routes_path)) {

        // Initialize the router with explicit base path
        $router = new \KPT\Router('');

        // enable the redis rate limiter
        $router->enableRateLimiter();

        // load the route definitions
        include_once $routes_path;

        // Dispatch the router
        try {
            if (KPTV_DEBUG) {
                // Debug - check if routes are registered
                error_log("Registered routes: " . print_r($router->getRoutes(), true));
            }
            $router->dispatch();

            // whoopsie...
        } catch (Throwable $e) {

            // log the error then throw a json response
            \KPT\Logger::error("Router error: " . $e->getMessage());
            header('Content-Type: application/json');
            $status = filter_var($e->getCode(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 400, 'max_range' => 599]]) ?: 500;
            http_response_code($status);
            echo json_encode([
                'status' => 'error',
                'message' => $status < 500 ? 'Request could not be completed.' : 'Internal server error.',
                'code' => $status
            ]);
        }
    }
}
