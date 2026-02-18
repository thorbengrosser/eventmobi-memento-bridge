<?php

declare(strict_types=1);

/**
 * Simple EventMobi → Memento bridge.
 *
 * Required environment variables (set these via your hosting control panel or
 * inject them in your web server configuration):
 *   - EVENTMOBI_API_KEY
 *   - EVENTMOBI_EVENT_ID
 *   - EVENTMOBI_USER_PARAM (optional, defaults to "people_id")
 *   - EVENTMOBI_API_VERSION (optional, defaults to "4")
 *   - MEMENTO_CONNECTOR
 *   - MEMENTO_PHOTOSPACE_ID
 *   - MEMENTO_SECRET_TOKEN
 *   - MEMENTO_BASE_URL (optional, defaults to https://memento.photo/partners/join-event)
 *   - MEMENTO_SSO_ENABLED (optional, defaults to true)
 *   - MEMENTO_JOIN_URL (required when SSO disabled)
 */

$config = loadConfiguration();
if (!defined('APP_DEBUG')) {
    define('APP_DEBUG', $config['debug']);
}

if ($config['sso_enabled'] !== true) {
    renderRedirectPage($config['memento_static_join_url'], $config['cta_copy']['share']);
}

$userParam = $config['eventmobi_user_param'];
$personId = trim($_GET[$userParam] ?? '');
if ($personId === '') {
    renderError(
        400,
        sprintf('Missing required "%s" query parameter. Ensure your EventMobi embed URL includes ?%s=<people_id>.', $userParam, $userParam)
    );
}

try {
    $person = fetchEventMobiPerson($config, $personId);
} catch (RuntimeException $e) {
    renderError(502, $e->getMessage());
}

$email = trim((string) ($person['email'] ?? ''));
if ($email === '') {
    renderError(409, 'The EventMobi profile does not include an email address, which Memento requires.');
}

$mementoUrl = buildMementoUrl(
    $config,
    [
        'email' => $email,
        'firstname' => trim((string) ($person['first_name'] ?? '')),
        'lastname' => trim((string) ($person['last_name'] ?? '')),
        'profile_picture_url' => extractProfileImageUrl($person),
    ]
);

renderRedirectPage($mementoUrl, $config['cta_copy']['sso']);

/**
 * Resolve a configuration string from local overrides or environment variables.
 */
function resolveConfigString(array $overrides, string $key, string $default = ''): string
{
    if (array_key_exists($key, $overrides)) {
        $value = $overrides[$key];
        if ($value !== null && $value !== '') {
            return trim((string) $value);
        }
    }

    $env = getenv($key);
    if ($env !== false && $env !== null && $env !== '') {
        return trim((string) $env);
    }

    return $default;
}

/**
 * Load configuration from environment variables and validate required fields.
 */
function loadConfiguration(): array
{
    $overrides = loadLocalOverrides(__DIR__ . '/config.php');

    $config = [
        'eventmobi_api_key' => ($overrides['EVENTMOBI_API_KEY'] ?? getenv('EVENTMOBI_API_KEY')) ?: '',
        'eventmobi_event_id' => ($overrides['EVENTMOBI_EVENT_ID'] ?? getenv('EVENTMOBI_EVENT_ID')) ?: '',
        'eventmobi_api_version' => ($overrides['EVENTMOBI_API_VERSION'] ?? getenv('EVENTMOBI_API_VERSION')) ?: '4',
        'eventmobi_user_param' => ($overrides['EVENTMOBI_USER_PARAM'] ?? getenv('EVENTMOBI_USER_PARAM')) ?: 'people_id',
        'eventmobi_identifier_type' => strtolower(($overrides['EVENTMOBI_IDENTIFIER_TYPE'] ?? getenv('EVENTMOBI_IDENTIFIER_TYPE')) ?: 'people_id'),
        'eventmobi_api_base' => rtrim(($overrides['EVENTMOBI_API_BASE'] ?? getenv('EVENTMOBI_API_BASE')) ?: 'https://uapi.eventmobi.com', '/'),
        'memento_connector' => ($overrides['MEMENTO_CONNECTOR'] ?? getenv('MEMENTO_CONNECTOR')) ?: '',
        'memento_photospace_id' => ($overrides['MEMENTO_PHOTOSPACE_ID'] ?? getenv('MEMENTO_PHOTOSPACE_ID')) ?: '',
        'memento_secret_token' => ($overrides['MEMENTO_SECRET_TOKEN'] ?? getenv('MEMENTO_SECRET_TOKEN')) ?: '',
        'memento_base_url' => rtrim(($overrides['MEMENTO_BASE_URL'] ?? getenv('MEMENTO_BASE_URL')) ?: 'https://memento.photo/partners/join-event', '/'),
        'debug' => normalizeToBool($overrides['DEBUG'] ?? getenv('APP_DEBUG') ?? getenv('DEBUG') ?? false),
        'sso_enabled' => normalizeToBool($overrides['SSO'] ?? $overrides['MEMENTO_SSO_ENABLED'] ?? getenv('MEMENTO_SSO_ENABLED') ?? getenv('SSO') ?? true),
        'memento_static_join_url' => trim((string) ($overrides['MEMENTO_JOIN_URL'] ?? getenv('MEMENTO_JOIN_URL') ?? '')),
    ];

    $config['cta_copy'] = [
        'sso' => [
            'title' => resolveConfigString($overrides, 'CTA_TITLE', 'Ready to view your photos'),
            'subtitle' => resolveConfigString($overrides, 'CTA_SUBTITLE', 'Tap the button below to open Memento in the EventMobi browser.'),
            'button' => resolveConfigString($overrides, 'CTA_BUTTON_LABEL', 'Open Memento'),
            'tip' => resolveConfigString($overrides, 'CTA_TIP_TEXT', 'If nothing happens, long-press and choose “Open in browser”.'),
        ],
        'share' => [
            'title' => resolveConfigString($overrides, 'CTA_SHARE_TITLE', 'View the shared gallery'),
            'subtitle' => resolveConfigString($overrides, 'CTA_SHARE_SUBTITLE', 'This event uses a single share link. Tap below to continue.'),
            'button' => resolveConfigString($overrides, 'CTA_SHARE_BUTTON_LABEL', resolveConfigString($overrides, 'CTA_BUTTON_LABEL', 'Open Memento')),
            'tip' => resolveConfigString($overrides, 'CTA_SHARE_TIP_TEXT', resolveConfigString($overrides, 'CTA_TIP_TEXT', 'If nothing happens, long-press and choose “Open in browser”.')),
        ],
    ];

    if ($config['sso_enabled']) {
        $required = [
            'eventmobi_api_key',
            'eventmobi_event_id',
            'memento_connector',
            'memento_photospace_id',
            'memento_secret_token',
        ];

        foreach ($required as $key) {
            if ($config[$key] === '') {
                renderError(500, sprintf('Missing required configuration value: %s.', strtoupper($key)));
            }
        }

        if (!ctype_digit((string) $config['eventmobi_event_id'])) {
            renderError(500, 'EVENTMOBI_EVENT_ID must be the numeric Event ID.');
        }

        if (!ctype_digit((string) $config['memento_photospace_id'])) {
            renderError(500, 'MEMENTO_PHOTOSPACE_ID must be numeric.');
        }

        if (!in_array($config['eventmobi_identifier_type'], ['people_id', 'external_id'], true)) {
            renderError(500, 'EVENTMOBI_IDENTIFIER_TYPE must be either "people_id" or "external_id".');
        }
    } else {
        if ($config['memento_static_join_url'] === '' || !filter_var($config['memento_static_join_url'], FILTER_VALIDATE_URL)) {
            renderError(500, 'MEMENTO_JOIN_URL is required (valid URL) when SSO is disabled.');
        }
    }

    return $config;
}

/**
 * Normalize truthy string/bool values.
 */
function normalizeToBool(mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }

    if (is_numeric($value)) {
        return ((int) $value) !== 0;
    }

    if (is_string($value)) {
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    return false;
}

/**
 * Load overrides from config.php if present.
 */
function loadLocalOverrides(string $path): array
{
    if (!is_readable($path)) {
        return [];
    }

    $data = require $path;

    if ($data === false) {
        return [];
    }

    if (!is_array($data)) {
        renderError(500, 'config.php must return an array of key/value pairs.');
    }

    return $data;
}

/**
 * Fetch a person from EventMobi's API.
 *
 * @return array<string,mixed>
 */
function fetchEventMobiPerson(array $config, string $identifier): array
{
    if ($config['eventmobi_identifier_type'] === 'external_id') {
        return fetchEventMobiPersonByExternalId($config, $identifier, false);
    }

    $path = sprintf(
        'events/%s/people/%s?include=profile_image,profile_picture_urls',
        rawurlencode($config['eventmobi_event_id']),
        rawurlencode($identifier)
    );

    $response = performEventMobiRequest($config, $path);

    if ($response['status'] === 404) {
        debugLog('EventMobi lookup', [
            'message' => 'people_id not found, retrying with external_id search',
            'identifier' => $identifier,
        ]);

        return fetchEventMobiPersonByExternalId($config, $identifier, true);
    }

    if ($response['status'] >= 400 || $response['status'] === 0) {
        throw new RuntimeException(sprintf('EventMobi API returned HTTP %d. Check the person ID and API key.', $response['status']));
    }

    return extractEventMobiPersonFromResponse($response['json']);
}

/**
 * Fetch a person via external_id filter when people_id lookup fails.
 */
function fetchEventMobiPersonByExternalId(array $config, string $externalId, bool $includeFilterFallback): array
{
    $attempts = [];

    // Preferred query style: direct external_id parameter
    $attempts[] = [
        'query' => [
            'include' => 'profile_image,profile_picture_urls',
            'external_id' => $externalId,
            'per_page' => 1,
        ],
        'label' => 'external_id param',
    ];

    if ($includeFilterFallback) {
        $attempts[] = [
            'query' => [
                'include' => 'profile_image,profile_picture_urls',
                'filter' => [
                    'external_id' => $externalId,
                ],
                'per_page' => 1,
            ],
            'label' => 'filter[external_id]',
        ];
    }

    foreach ($attempts as $attempt) {
        $queryString = http_build_query($attempt['query'], '', '&', PHP_QUERY_RFC3986);
        $path = sprintf('events/%s/people?%s', rawurlencode($config['eventmobi_event_id']), $queryString);

        $response = performEventMobiRequest($config, $path);
        debugLog('EventMobi lookup attempt', [
            'mode' => $attempt['label'],
            'status' => $response['status'],
        ]);

        if ($response['status'] >= 400 || $response['status'] === 0) {
            continue;
        }

        try {
            return extractEventMobiPersonFromResponse($response['json']);
        } catch (RuntimeException $e) {
            // continue to next attempt
        }
    }

    throw new RuntimeException('EventMobi could not find an attendee with that external ID.');
}

/**
 * Execute an HTTP GET to EventMobi and return status/body.
 *
 * @return array{status:int,json:mixed}
 */
function performEventMobiRequest(array $config, string $path): array
{
    $url = $config['eventmobi_api_base'] . '/' . ltrim($path, '/');

    $headers = [
        'Accept: application/vnd.eventmobi+json; version=' . $config['eventmobi_api_version'],
        'Authorization: Bearer ' . $config['eventmobi_api_key'],
    ];

    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('Unable to initialize cURL.');
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => $headers,
    ]);

    $raw = curl_exec($ch);
    $curlError = curl_error($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE) ?: 0;
    curl_close($ch);

    if ($raw === false) {
        throw new RuntimeException('EventMobi request failed: ' . ($curlError ?: 'Unknown cURL error.'));
    }

    $decoded = json_decode($raw, true);
    debugLog('EventMobi response', [
        'url' => $url,
        'status' => $status,
        'body' => $decoded ?? $raw,
    ]);

    return [
        'status' => $status,
        'json' => $decoded,
    ];
}

/**
 * Validate and normalize the data payload from EventMobi.
 */
function extractEventMobiPersonFromResponse(mixed $response): array
{
    if (!is_array($response) || !array_key_exists('data', $response)) {
        throw new RuntimeException('Unexpected EventMobi API response format.');
    }

    $dataNode = $response['data'];

    if (is_array($dataNode) && isSequentialArray($dataNode)) {
        $dataNode = $dataNode[0] ?? [];
    }

    if (!is_array($dataNode) || $dataNode === []) {
        throw new RuntimeException('EventMobi API returned empty data for this attendee.');
    }

    return normalizeEventMobiPerson($dataNode);
}

/**
 * Normalize JSON:API style payloads into a flat associative array.
 */
function normalizeEventMobiPerson(array $data): array
{
    if (isset($data['attributes']) && is_array($data['attributes'])) {
        $flat = $data['attributes'];

        foreach (['id', 'type', 'event_id', 'external_id'] as $key) {
            if (array_key_exists($key, $data) && !array_key_exists($key, $flat)) {
                $flat[$key] = $data[$key];
            }
        }

        if (isset($data['relationships']) && is_array($data['relationships'])) {
            foreach (['profile_image', 'profile_picture_urls'] as $relationship) {
                if (isset($data['relationships'][$relationship]['data'])) {
                    $flat[$relationship] = $data['relationships'][$relationship]['data'];
                }
            }
        }

        return $flat;
    }

    return $data;
}

/**
 * Determine if an array uses sequential numeric indexes (list-like).
 */
function isSequentialArray(array $array): bool
{
    $expectedKey = 0;
    foreach ($array as $key => $_) {
        if ($key !== $expectedKey) {
            return false;
        }
        $expectedKey++;
    }

    return true;
}

/**
 * Build the signed Memento URL.
 */
function buildMementoUrl(array $config, array $guest): string
{
    $payload = [
        'guest_infos' => [
            'email' => $guest['email'],
            'firstname' => $guest['firstname'] ?? '',
            'lastname' => $guest['lastname'] ?? '',
        ],
        'connector' => $config['memento_connector'],
        'photospace_id' => (int) $config['memento_photospace_id'],
    ];

    if (!empty($guest['profile_picture_url'])) {
        $payload['guest_infos']['profile_picture_url'] = $guest['profile_picture_url'];
    }

    $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($payloadJson === false) {
        renderError(500, 'Failed to encode Memento payload.');
    }

    $signature = hash_hmac('sha256', $payloadJson, $config['memento_secret_token']);
    $query = http_build_query(
        [
            'payload' => $payloadJson,
            'sig' => $signature,
        ],
        '',
        '&',
        PHP_QUERY_RFC3986
    );

    return $config['memento_base_url'] . '?' . $query;
}

/**
 * Attempt to extract the best profile image URL from EventMobi data.
 */
function extractProfileImageUrl(array $person): ?string
{
    $candidates = [];

    if (isset($person['profile_image']) && is_array($person['profile_image'])) {
        $candidates = array_merge($candidates, flattenProfileImageField($person['profile_image']));
    }

    if (isset($person['profile_picture_urls']) && is_array($person['profile_picture_urls'])) {
        $candidates = array_merge($candidates, flattenProfileImageField($person['profile_picture_urls']));
    }

    foreach ($candidates as $url) {
        if (is_string($url) && filter_var($url, FILTER_VALIDATE_URL)) {
            return $url;
        }
    }

    return null;
}

/**
 * Normalize possible EventMobi profile image structures into a flat array.
 */
function flattenProfileImageField(array $field): array
{
    $results = [];

    foreach ($field as $value) {
        if (is_string($value)) {
            $results[] = $value;
        } elseif (is_array($value)) {
            $results = array_merge($results, flattenProfileImageField($value));
        }
    }

    return $results;
}

/**
 * Render a button-only redirect page (works in iframe/browser contexts).
 */
function renderRedirectPage(string $url, array $copy): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');

    $title = $copy['title'] ?? 'Ready to view your photos';
    $subtitle = $copy['subtitle'] ?? 'Tap the button below to open Memento in the EventMobi browser.';
    $button = $copy['button'] ?? 'Open Memento';
    $tip = $copy['tip'] ?? 'If nothing happens, long-press and choose “Open in browser”.';

    $stylesLink = '';
    $stylesPath = __DIR__ . '/styles.css';
    if (is_readable($stylesPath)) {
        $version = (string) @filemtime($stylesPath);
        $versionQuery = $version !== '' ? '?v=' . rawurlencode($version) : '';
        $stylesLink = '<link rel="stylesheet" href="styles.css' . $versionQuery . '">';
    }

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>';
    echo $stylesLink;
    echo '<style>';
    echo '.bridge-body{margin:0;min-height:100vh;background:#eef2f7;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,sans-serif;color:#111;display:flex;align-items:center;justify-content:center;padding:1.5rem;}';
    echo '.bridge-main{width:100%;max-width:640px;}';
    echo '.bridge-panel{background:#fff;border-radius:20px;padding:2.5rem;text-align:center;box-shadow:0 12px 30px rgba(15,23,42,0.12);}';
    echo '.bridge-title{font-size:1.9rem;margin:0 0 0.75rem;}';
    echo '.bridge-subtitle{font-size:1.05rem;margin:0 0 1.5rem;color:#3b3f45;}';
    echo '.bridge-button{display:inline-flex;align-items:center;justify-content:center;padding:0.95rem 2.5rem;font-size:1.05rem;border-radius:999px;background:#111;color:#fff;text-decoration:none;border:2px solid #111;transition:background 0.2s,color 0.2s;}';
    echo '.bridge-button:focus,.bridge-button:hover{background:#fff;color:#111;}';
    echo '.bridge-tip{margin-top:1.5rem;font-size:0.95rem;color:#555;}';
    echo '</style></head><body class="bridge-body"><main class="bridge-main"><section class="bridge-panel">';
    echo '<h1 class="bridge-title">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>';
    echo '<p class="bridge-subtitle">' . htmlspecialchars($subtitle, ENT_QUOTES, 'UTF-8') . '</p>';
    echo '<p><a class="bridge-button" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">' . htmlspecialchars($button, ENT_QUOTES, 'UTF-8') . '</a></p>';
    if ($tip !== '') {
        echo '<p class="bridge-tip">' . htmlspecialchars($tip, ENT_QUOTES, 'UTF-8') . '</p>';
    }
    echo '</section></main>';
    echo renderDebugScripts();
    echo '</body></html>';
    exit;
}

/**
 * Render an error message and halt execution.
 */
function renderError(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Error</title>';
    echo '<style>body{font-family:-apple-system,BlinkMacSystemFont,Segoe UI,sans-serif;padding:2rem;background:#fff;color:#111;}';
    echo 'main{max-width:480px;margin:0 auto;text-align:center;}code{background:#f4f4f4;padding:0.2rem 0.4rem;border-radius:4px;}</style>'; 
    echo '</head><body><main>';
    echo '<h1>Cannot continue</h1>';
    echo '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
    echo '</main>';
    echo renderDebugScripts();
    echo '</body></html>';
    exit;
}

/**
 * Record debug info for later console output.
 */
function debugLog(string $label, mixed $payload): void
{
    if (!defined('APP_DEBUG') || APP_DEBUG !== true) {
        return;
    }

    if (!isset($GLOBALS['__debug_messages'])) {
        $GLOBALS['__debug_messages'] = [];
    }

    $GLOBALS['__debug_messages'][] = [$label, $payload];
}

/**
 * Output queued debug messages to the browser console.
 */
function renderDebugScripts(): string
{
    if (!defined('APP_DEBUG') || APP_DEBUG !== true) {
        return '';
    }

    $messages = $GLOBALS['__debug_messages'] ?? [];
    if ($messages === []) {
        return '';
    }

    $json = json_encode($messages, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
    if ($json === false) {
        return '';
    }

    return '<script>(function(){var logs=' . $json . ';logs.forEach(function(entry){if(!Array.isArray(entry)){return;}try{console.log("[MementoBridge]", entry[0], entry[1]);}catch(e){}});})();</script>';
}
