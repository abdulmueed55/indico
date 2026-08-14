<?php
/**
 * Indico HTTP API client.
 *
 * Supports multiple authentication methods and endpoint formats
 * to work with different Indico versions and configurations.
 */

function indico_parse_url(string $url): array
{
    $out = ['event_id' => null, 'regform_id' => null, 'base_url' => null];

    if (preg_match('#(https?://[^/]+)/event/(\d+)#', $url, $m)) {
        $out['base_url']  = $m[1];
        $out['event_id']  = (int) $m[2];
    }
    if (preg_match('#/registration/(\d+)#', $url, $m)) {
        $out['regform_id'] = (int) $m[1];
    }

    return $out;
}

/**
 * Make an HTTP request to Indico with the given auth method.
 */
function indico_http(string $url, string $method, array $headers = [], ?string $postBody = null, int $timeout = 60): array
{
    $ch = curl_init();

    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT      => 'IndicoBulkEmail/1.0',
    ]);

    if ($method !== 'GET' && $postBody !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
    }

    $response = curl_exec($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'raw' => '', 'error' => 'Connection error: ' . $curlErr];
    }

    $decoded = json_decode($response, true);
    $isJson  = $decoded !== null || $response === 'null';

    if ($status >= 200 && $status < 300 && $isJson) {
        return ['ok' => true, 'status' => $status, 'data' => $decoded, 'raw' => $response, 'error' => null];
    }

    $msg = '';
    if ($decoded && is_array($decoded)) {
        $msg = $decoded['message'] ?? $decoded['error'] ?? $decoded['title'] ?? '';
    }
    if (!$msg) $msg = "HTTP {$status}";

    return ['ok' => false, 'status' => $status, 'data' => $decoded, 'raw' => substr($response, 0, 500), 'error' => $msg];
}

/**
 * Try a request with multiple auth methods.
 */
function indico_request_multi_auth(string $baseUrl, string $token, string $method, string $path, ?string $postBody = null): array
{
    $url = rtrim($baseUrl, '/') . $path;

    // Method 1: Bearer token header
    $result = indico_http($url, $method, [
        'Authorization: Bearer ' . $token,
        'Accept: application/json',
        'Content-Type: application/json',
    ], $postBody);

    if ($result['ok']) return $result;

    // Method 2: Token as query parameter
    $sep = str_contains($url, '?') ? '&' : '?';
    $result2 = indico_http($url . $sep . 'token=' . urlencode($token), $method, [
        'Accept: application/json',
        'Content-Type: application/json',
    ], $postBody);

    if ($result2['ok']) return $result2;

    // Method 3: Old-style API key parameter
    $result3 = indico_http($url . $sep . 'ak=' . urlencode($token), $method, [
        'Accept: application/json',
        'Content-Type: application/json',
    ], $postBody);

    if ($result3['ok']) return $result3;

    // Return the most informative error
    if ($result['status'] !== 0) return $result;
    if ($result2['status'] !== 0) return $result2;
    return $result3;
}

/**
 * Fetch registrants — tries every known Indico endpoint format.
 */
function indico_fetch_registrants(string $baseUrl, string $token, int $eventId, int $regFormId): array
{
    $baseUrl = rtrim($baseUrl, '/');
    $tried = [];

    // Build list of endpoints to try
    $endpoints = [
        // Indico 3.x REST API
        "/api/events/{$eventId}/registrations/{$regFormId}/registrations/",
        "/api/events/{$eventId}/registrations/{$regFormId}/registrations",
        "/api/events/{$eventId}/registrations/",

        // Classic export API (Indico 2.x / 3.x)
        "/export/event/{$eventId}/registrants.json",
        "/export/event/{$eventId}/registrants.json?detail=full",

        // Management API variations
        "/event/{$eventId}/manage/registration/{$regFormId}/registrations/api/registrations",
        "/event/{$eventId}/api/registrations/",
    ];

    foreach ($endpoints as $path) {
        $result = indico_request_multi_auth($baseUrl, $token, 'GET', $path);
        $tried[] = $path . ' → HTTP ' . $result['status'];

        if ($result['ok'] && $result['data'] !== null) {
            $registrants = parse_registrants($result['data']);
            if (!empty($registrants)) {
                return [
                    'ok'          => true,
                    'registrants' => $registrants,
                    'total'       => count($registrants),
                    'error'       => null,
                    'endpoint'    => $path,
                ];
            }
        }
    }

    $debugInfo = "Tried " . count($tried) . " endpoints with 3 auth methods each:\n" . implode("\n", $tried);

    return [
        'ok'          => false,
        'registrants' => [],
        'total'       => 0,
        'error'       => "Could not fetch registrants from any endpoint.",
        'debug'       => $debugInfo,
    ];
}

/**
 * Parse registrant data from different response formats.
 */
function parse_registrants(mixed $data): array
{
    $registrants = [];
    if (!is_array($data)) return [];

    // Classic: {"results": [...]}
    // REST: [...] or {"registrations": [...]}
    $items = $data['results'] ?? $data['registrants'] ?? $data['registrations'] ?? $data;
    if (!is_array($items)) return [];

    // Nested registration forms
    if (!empty($items) && isset($items[0]['registrations'])) {
        foreach ($items as $form) {
            foreach (($form['registrations'] ?? []) as $reg) {
                $r = extract_registrant($reg);
                if ($r) $registrants[] = $r;
            }
        }
        return $registrants;
    }

    foreach ($items as $key => $reg) {
        if (!is_array($reg)) continue;
        $r = extract_registrant($reg);
        if ($r) $registrants[] = $r;
    }

    return $registrants;
}

function extract_registrant(array $reg): ?array
{
    $email = $reg['email']
        ?? $reg['personal_data']['email']
        ?? $reg['Email']
        ?? '';

    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) return null;

    $firstName = $reg['first_name'] ?? $reg['personal_data']['firstName'] ?? $reg['personal_data']['first_name'] ?? $reg['First Name'] ?? '';
    $lastName  = $reg['last_name']  ?? $reg['personal_data']['lastName']  ?? $reg['personal_data']['last_name']  ?? $reg['Last Name'] ?? '';
    $fullName  = trim($reg['full_name'] ?? $reg['Full Name'] ?? ($firstName . ' ' . $lastName));

    return [
        'id'    => $reg['registrant_id'] ?? $reg['registration_id'] ?? $reg['id'] ?? null,
        'email' => $email,
        'name'  => $fullName ?: '(no name)',
        'state' => $reg['state'] ?? $reg['status'] ?? 'registered',
    ];
}

/**
 * Send email through Indico.
 */
function indico_send_email(string $baseUrl, string $token, int $eventId, int $regFormId, array $registrationIds, string $subject, string $body): array
{
    $payload = json_encode([
        'registration_ids' => $registrationIds,
        'subject'          => $subject,
        'body'             => $body,
    ]);

    $endpoints = [];
    if ($regFormId > 0) {
        $endpoints[] = "/api/events/{$eventId}/registrations/{$regFormId}/registrations/email";
    }
    $endpoints[] = "/api/events/{$eventId}/registrations/email";
    $endpoints[] = "/api/events/{$eventId}/email";

    $lastError = '';
    foreach ($endpoints as $path) {
        $result = indico_request_multi_auth(rtrim($baseUrl, '/'), $token, 'POST', $path, $payload);
        if ($result['ok']) {
            return ['ok' => true, 'error' => null];
        }
        $lastError = $result['error'];
        if ($result['status'] === 403) {
            return ['ok' => false, 'error' => 'Permission denied (403). Check your API token scopes in Indico.'];
        }
    }

    return ['ok' => false, 'error' => $lastError];
}
