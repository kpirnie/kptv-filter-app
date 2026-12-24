<?php

/**
 * KPT_Routes
 * 
 * This class provides a comprehensive routing solution for the KPTV Manager application.
 * 
 * @since 8.4
 * @author Kevin Pirnie <me@kpirnie.com>
 * @package KP Library
 */
defined('KPTV_PATH') || die('Direct Access is not allowed!');

// =============================================================
// ==================== MIDDLEWARE DEFINITIONS ===============
// =============================================================

$countRequest = static function (string $scope, int $limit, int $window, string $userId = ''): object {
    // only use the address supplied by the server, not request forwarding headers
    $address = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP);
    $ip = $address === false ? '' : bin2hex(inet_pton($address));
    $key = hash('sha256', $ip . ':' . $userId);

    $db = new \KPT\Database(KPTV::get_setting('database'));
    $result = $db->query('CALL CountRequestInRateWindow(?, ?, ?, ?)')
        ->bind([$scope, $key, $limit, $window])
        ->single()
        ->fetch();

    if (!$result) {
        throw new RuntimeException('Request rate limit is unavailable.', 503);
    }

    return $result;
};

$sendAuthFailure = static function (int $status, string $message, string $redirect = '/users/login'): void {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (\KPT\Router::sanitizePath(is_string($path) ? $path : null) === '/proxy/stream') {
        http_response_code($status);
        header('Cache-Control: private, no-store');
        header('Content-Type: text/plain; charset=UTF-8');
        echo $message;
        return;
    }

    if (\KPT\Http::isAjax() || isset($_SERVER['HTTP_X_KPT_DATATABLES_TOKEN'])) {
        http_response_code($status);
        header('Cache-Control: private, no-store');
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $message]);
        return;
    }

    KPTV::message_with_redirect($redirect, 'danger', $message);
};

$middlewareDefinitions = [

    // Guest-only middleware (user must NOT be logged in)
    'guest_only' => function () {
        if (KPTV_User::is_user_logged_in()) {
            KPTV::message_with_redirect('/', 'danger', 'You are already logged in.');
            return false;
        }
        return true;
    },

    // Authentication required middleware
    'auth_required' => function () use ($sendAuthFailure) {
        if (! KPTV_User::is_user_logged_in()) {
            $sendAuthFailure(401, 'You must be logged in to access this page.');
            return false;
        }
        return true;
    },

    // Admin-only middleware
    'admin_required' => function () use ($sendAuthFailure) {
        $user = KPTV_User::get_current_user();
        if (!$user) {
            $sendAuthFailure(401, 'You must be logged in to access this page.');
            return false;
        }

        if ((int)$user->role !== 99) {
            $sendAuthFailure(403, 'You do not have permission to access this page.', '/');
            return false;
        }

        return true;
    },

    // csrf protection
    'csrf_protection' => function () {
        // only check POST requests
        if (\KPT\Http::method() !== 'POST') return true;

        // exempt non-browser API endpoints
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        $exempt = ['/api/xtream', '/xc', '/player_api.php', '/live/', '/movie/', '/series/', '/episodes/'];
        foreach ($exempt as $path) {
            if (str_starts_with($uri, $path)) return true;
        }

        // check POST field or AJAX header
        $tokenName = $uri === '/users/logout' ? 'logout_csrf' : 'csrf';
        $token = $_POST[$tokenName] ?? \KPT\Sanitize::string($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $isAjax = \KPT\Http::isAjax() || !empty($_SERVER['HTTP_X_CSRF_TOKEN']);

        if (!is_string($token) || !\KPT\Token::verify($token, $tokenName, false)) {
            if ($isAjax) {
                header('Content-Type: application/json');
                http_response_code(403);
                echo json_encode(['error' => 'Invalid CSRF token. Please refresh and try again.']);
                exit;
            }
            KPTV::message_with_redirect(
                KPTV::get_local_referer(),
                'danger',
                'Invalid security token. Please try again.'
            );
            exit;
        }

        return true;
    },

    'auth_rate_limit' => function () use ($countRequest) {
        $result = $countRequest('auth', 10, 300);
        if ((int)$result->allowed === 1) {
            return true;
        }

        header('Retry-After: ' . (int)$result->retry_after);
        if (\KPT\Http::isAjax()) {
            header('Content-Type: application/json');
            http_response_code(429);
            echo json_encode(['error' => 'Too many attempts. Please try again later.']);
            exit;
        }

        KPTV::message_with_redirect(
            '/users/login',
            'danger',
            'Too many attempts. Please try again in a few minutes.'
        );
        exit;
    },

    'api_rate_limit' => function () use ($countRequest) {
        $userId = (string)(\KPTV_User::get_current_user()->id ?? 'anon');
        $result = $countRequest('api', 4096, 15, $userId);
        if ((int)$result->allowed === 1) {
            return true;
        }

        header('Retry-After: ' . (int)$result->retry_after);
        header('Content-Type: application/json');
        http_response_code(429);
        echo json_encode(['error' => 'Too many requests. Please slow down.']);
        exit;
    },

];

// =============================================================
// ===================== ROUTE DEFINITIONS ====================
// =============================================================

// =============================================================
// ===================== GET ROUTES ============================
// =============================================================

// Static page routes
$get_static_routes = [
    // Home page route
    [
        'method' => 'GET',
        'path' => '/',
        'handler' => 'view:pages/home.php'
    ],
    // Stream FAQ
    [
        'method' => 'GET',
        'path' => '/streams/faq',
        'handler' => 'view:pages/stream/faq.php'
    ],
    // Account FAQ
    [
        'method' => 'GET',
        'path' => '/users/faq',
        'handler' => 'view:pages/users/faq.php'
    ],

];

// User-related GET routes
$get_user_routes = [
    // Login page
    [
        'method' => 'GET',
        'path' => '/users/login',
        'middleware' => ['guest_only'],
        'handler' => 'view:pages/users/login.php'
    ],

    // Registration page
    [
        'method' => 'GET',
        'path' => '/users/register',
        'middleware' => ['guest_only'],
        'handler' => 'view:pages/users/register.php'
    ],

    // Forgot password page
    [
        'method' => 'GET',
        'path' => '/users/forgot',
        'middleware' => ['guest_only'],
        'handler' => 'view:pages/users/forgot.php'
    ],

    // Password reset confirmation form
    [
        'method' => 'GET',
        'path' => '/users/reset',
        'handler' => 'view:pages/users/reset.php',
        'should_cache' => false,
    ],

    // Change password page
    [
        'method' => 'GET',
        'path' => '/users/changepass',
        'middleware' => ['auth_required'],
        'handler' => 'view:pages/users/changepass.php'
    ],

    // User admin page
    [
        'method' => 'GET',
        'path' => '/users/admin',
        'middleware' => ['admin_required'],
        'handler' => 'view:pages/users/admin.php'
    ],

    // Account validation (using controller)
    [
        'method' => 'GET',
        'path' => '/validate',
        'handler' => 'view:pages/users/activate.php',
        'should_cache' => false,
    ],
];

// Stream-related GET routes
$get_stream_routes = [
    // Providers management
    [
        'method' => 'GET',
        'path' => '/providers',
        'middleware' => ['auth_required'],
        'handler' => 'view:pages/stream/providers.php'
    ],

    // Filters management
    [
        'method' => 'GET',
        'path' => '/filters',
        'middleware' => ['auth_required'],
        'handler' => 'view:pages/stream/filters.php'
    ],

    // missing streams
    [
        'method' => 'GET',
        'path' => '/missing',
        'middleware' => ['auth_required'],
        'handler' => 'view:pages/stream/missing.php'
    ],

    // Streams management
    [
        'method' => 'GET',
        'path' => '/streams/{which}',
        'middleware' => ['auth_required'],
        'handler' => 'view:pages/stream/streams.php',
        'data' => ['currentRoute' => true]
    ],
    [
        'method' => 'GET',
        'path' => '/streams/{which}/{type}',
        'middleware' => ['auth_required'],
        'handler' => 'view:pages/stream/streams.php',
        'data' => ['currentRoute' => true]
    ],

    // M3U Playlist export (user + which)
    [
        'method' => 'GET',
        'path' => '/playlist/{user}/{which}',
        'handler' => 'KPTV_Stream_Playlists@handleUserPlaylist',
        'should_cache' => false,
    ],

    // M3U Playlist export (user + provider + which)
    [
        'method' => 'GET',
        'path' => '/playlist/{user}/{provider}/{which}',
        'handler' => 'KPTV_Stream_Playlists@handleProviderPlaylist',
        'should_cache' => false,
    ],

    // stream player proxy
    [
        'method' => 'GET',
        'path' => '/proxy/stream',
        'middleware' => ['auth_required'],
        'handler' => 'KPTV_Proxy@handleStreamPlayback'
    ],

    [
        'method' => 'HEAD',
        'path' => '/proxy/stream',
        'middleware' => ['auth_required'],
        'handler' => 'KPTV_Proxy@handleStreamPlayback'
    ],
    [
        'method' => 'OPTIONS',
        'path' => '/proxy/stream',
        'handler' => 'KPTV_Proxy@handleStreamPlayback'
    ],

    // XtreamCodes API routes - Standard player_api.php endpoint
    [
        'method' => 'GET',
        'path' => '/player_api.php',
        'handler' => 'KPTV_Xtream_API@handleRequest',
        'should_cache' => false,
    ],
    // XtreamCodes API short endpoint
    [
        'method' => 'GET',
        'path' => '/xc',
        'handler' => 'KPTV_Xtream_API@handleRequest',
        'should_cache' => false,
    ],

    // XtreamCodes API routes - Legacy endpoint (keep for backward compatibility)
    [
        'method' => 'GET',
        'path' => '/api/xtream',
        'handler' => 'KPTV_Xtream_API@handleRequest',
        'should_cache' => false,
    ],

    // XtreamCodes stream redirect
    [
        'method' => 'GET',
        'path' => '/live/{username}/{password}/{streamId}',
        'handler' => 'KPTV_Xtream_API@handleStreamRedirect',
        'should_cache' => false,
    ],
    [
        'method' => 'GET',
        'path' => '/movie/{username}/{password}/{streamId}',
        'handler' => 'KPTV_Xtream_API@handleMovieRedirect',
        'should_cache' => false,
    ],
    [
        'method' => 'GET',
        'path' => '/series/{username}/{password}/{streamId}',
        'handler' => 'KPTV_Xtream_API@handleSeriesRedirect',
        'should_cache' => false,
    ],

    [
        'method' => 'GET',
        'path' => '/episodes/{username}/{password}/{streamId}',
        'handler' => 'KPTV_Xtream_API@handleSeriesRedirect',
        'should_cache' => false,
    ],

    [
        'method' => 'GET',
        'path' => '/xmltv.php',
        'handler' => 'KPTV_Xtream_API@handleXmltvRequest',
        'should_cache' => false,
    ],
    [
        'method' => 'GET',
        'path' => '/api/xmltv',
        'handler' => 'KPTV_Xtream_API@handleXmltvRequest',
        'should_cache' => false,
    ],

];

// Admin-related GET routes
$get_admin_routes = [
    // Legal notice
    [
        'method' => 'GET',
        'path' => '/terms-of-use',
        'handler' => 'view:pages/terms.php'
    ],
];

// =============================================================
// ===================== POST ROUTES ===========================
// =============================================================

// User-related POST routes
$post_user_routes = [

    // Account activation confirmation
    [
        'method' => 'POST',
        'path' => '/validate',
        'middleware' => ['csrf_protection', 'auth_rate_limit'],
        'handler' => 'KPTV_User@validate_user'
    ],

    // Logout form submission
    [
        'method' => 'POST',
        'path' => '/users/logout',
        'middleware' => ['auth_required', 'csrf_protection'],
        'handler' => 'KPTV_User@logout'
    ],

    // Login form submission (using controller)
    [
        'method' => 'POST',
        'path' => '/users/login',
        'middleware' => ['guest_only', 'csrf_protection', 'auth_rate_limit'],
        'handler' => 'KPTV_User@login' // Class@Method
    ],

    // Registration form submission (using controller)
    [
        'method' => 'POST',
        'path' => '/users/register',
        'middleware' => ['guest_only', 'csrf_protection', 'auth_rate_limit'],
        'handler' => 'KPTV_User@register' // Class@Method
    ],

    // Change password form submission (using controller)
    [
        'method' => 'POST',
        'path' => '/users/changepass',
        'middleware' => ['auth_required', 'csrf_protection'],
        'handler' => 'KPTV_User@change_pass' // Class@Method
    ],

    // Forgot password form submission (using controller)
    [
        'method' => 'POST',
        'path' => '/users/forgot',
        'middleware' => ['guest_only', 'csrf_protection', 'auth_rate_limit'],
        'handler' => 'KPTV_User@forgot' // Class@Method
    ],

    // Password reset confirmation
    [
        'method' => 'POST',
        'path' => '/users/reset',
        'middleware' => ['csrf_protection', 'auth_rate_limit'],
        'handler' => 'KPTV_User@resetPassword',
    ],

    [
        'method'     => 'POST',
        'path'       => '/users/export-token/regenerate',
        'middleware' => ['auth_required', 'csrf_protection'],
        'handler'    => 'KPTV_User@regenerateExportToken'
    ],

    [
        'method' => 'POST',
        'path' => '/users/admin',
        'middleware' => ['admin_required', 'api_rate_limit'],
        'handler' => 'view:pages/users/admin.php', // Class@Method
        //'handler' => 'KPTV_Stream_Filters@handleFormSubmission', // Class@Method
    ],

];

// Stream-related POST routes
$post_stream_routes = [
    // Filters form submission
    [
        'method' => 'POST',
        'path' => '/filters',
        'middleware' => ['auth_required', 'api_rate_limit'],
        'handler' => 'view:pages/stream/filters.php', // Class@Method
        //'handler' => 'KPTV_Stream_Filters@handleFormSubmission', // Class@Method
    ],

    // Providers form submission
    [
        'method' => 'POST',
        'path' => '/providers',
        'middleware' => ['auth_required', 'api_rate_limit'],
        'handler' => 'view:pages/stream/providers.php', // Class@Method
        //'handler' => 'KPTV_Stream_Providers@handleFormSubmission', // Class@Method
    ],

    // Streams form submission with parameters
    [
        'method' => 'POST',
        'path' => '/streams/{which}',
        'middleware' => ['auth_required', 'api_rate_limit'],
        'handler' => 'view:pages/stream/streams.php',
        'data' => ['currentRoute' => true]
    ],
    [
        'method' => 'POST',
        'path' => '/streams/{which}/{type}',
        'middleware' => ['auth_required', 'api_rate_limit'],
        'handler' => 'view:pages/stream/streams.php',
        //'handler' => 'KPTV_Streams@handleFormSubmission', // Class@Method
        'data' => ['currentRoute' => true]
    ],

    // missing streams
    [
        'method' => 'POST',
        'path' => '/missing',
        'middleware' => ['auth_required', 'api_rate_limit'],
        'handler' => 'view:pages/stream/missing.php'
    ],

    // XtreamCodes API routes - POST support for IPTV apps
    [
        'method' => 'POST',
        'path' => '/player_api.php',
        'handler' => 'KPTV_Xtream_API@handleRequest',
        'should_cache' => false,
    ],
    [
        'method' => 'POST',
        'path' => '/xc',
        'handler' => 'KPTV_Xtream_API@handleRequest',
        'should_cache' => false,
    ],
    [
        'method' => 'POST',
        'path' => '/api/xtream',
        'handler' => 'KPTV_Xtream_API@handleRequest',
        'should_cache' => false,
    ],
];

// =============================================================
// ==================== MERGE ALL ROUTES =====================
// =============================================================

// Merge all route arrays into one comprehensive routes array
$routes = array_merge(
    $get_static_routes,
    $get_user_routes,
    $get_stream_routes,
    $get_admin_routes,
    $post_user_routes,
    $post_stream_routes,
);

// =============================================================
// ==================== ROUTE CACHING ========================
// =============================================================

// Setup the cache settings
$routesFile = __FILE__;
$cacheKey = 'compiled_routes_' . md5($routesFile . filemtime($routesFile));
$cacheTTL = \KPT\DateTime::DAY_IN_SECONDS; // Cache for 1 day

// Try to get cached routes (NOTE: We can't cache middleware definitions with closures)
$cachedData = \KPT\Cache::get($cacheKey);

if ($cachedData !== false && is_array($cachedData) && isset($cachedData['routes'])) {

    // Use cached routes (but always define middleware fresh since they contain closures)
    $routes = $cachedData['routes'];

    // Log cache hit for debugging (optional)
    \KPT\Logger::debug("Route cache HIT for key: {$cacheKey}");
} else {

    // Cache miss - store routes for next time (but not middleware definitions)
    $cacheData = [
        'routes' => $routes,
        'cached_at' => time(),
        'expires_at' => time() + $cacheTTL
    ];

    \KPT\Cache::set($cacheKey, $cacheData, $cacheTTL);

    // Log cache miss for debugging (optional)  
    \KPT\Logger::debug("Route cache MISS for key: {$cacheKey} - Routes cached");
}

// =============================================================
// ==================== REGISTER ROUTES ======================
// =============================================================

// Register middleware definitions (always fresh since they contain closures)
$router->registerMiddlewareDefinitions($middlewareDefinitions);

// Register all routes
$router->registerRoutes($routes);

// =============================================================
// ==================== GLOBAL MIDDLEWARE ====================
// =============================================================

// Maintenance mode middleware
$router->addMiddleware(function () {

    // Check for maintenance mode configuration
    $maintenanceConfigFile = dirname($_SERVER['DOCUMENT_ROOT']) . '/.maintenance.json';

    // Skip if no maintenance config exists
    if (! file_exists($maintenanceConfigFile)) return true;

    // Load maintenance configuration
    $config = json_decode(file_get_contents($maintenanceConfigFile), true);
    $enabled = $config['enabled'] ?? false;
    $allowedIPs = $config['allowed_ips'] ?? ['127.0.0.1/32'];
    $message = $config['message'] ?? 'Down for maintenance';

    // Skip if maintenance not enabled
    if (! $enabled) return true;

    // use REMOTE_ADDR only - cannot be spoofed unlike proxy headers
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '';

    // Check if client IP is in any allowed CIDR range
    foreach ($allowedIPs as $allowed) {
        if (\KPT\Http::cidrMatch($clientIp, $allowed)) {
            return true;
        }
    }

    // Return maintenance mode response
    http_response_code(503);
    header('Content-Type: application/json');
    header('Retry-After: 3600'); // Retry after 1 hour
    die(json_encode([
        'error' => 'maintenance',
        'message' => $message,
        'until' => $config['until'] ?? null,
        'status' => 503
    ]));
});

// =============================================================
// ==================== ERROR HANDLING =========================
// =============================================================

// The router logs unmatched path parameters. Reject malformed credential paths first.
if ($invalidCredentialPath) {
    $router->addMiddleware(static function (): bool {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: private, no-store');
        echo 'Page Not Found';
        return false;
    });
}

// 404 Not Found handler
$router->notFound(function () {

    if (ob_get_length() > 0 || headers_sent()) {
        return; // Page already rendered, don't output 404
    }

    // Log the 404 error
    $uri = $_SERVER['REQUEST_URI'] ?? 'unknown';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN';
    \KPT\Logger::error('404 Not Found', ['method' => $method]);

    // Check if it's an API request
    if (strpos($uri, '/api/') !== false) {
        // Return JSON 404 response for API
        header('Content-Type: application/json');
        http_response_code(404);
        echo json_encode([
            'status' => 'error',
            'message' => 'API endpoint not found',
            'method' => $method,
            'timestamp' => date('c')
        ]);

        // otherwise it's a normal request
    } else {

        // Return HTML 404 response for web
        http_response_code(404);
        header('Content-Type: text/html; charset=UTF-8');
        echo 'Page Not Found';
    }
    exit; // Make sure we exit after 404
});
