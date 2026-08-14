<?php
/**
 * Indico HTTP API client.
 *
 * Supports both the classic Indico HTTP Export API (/export/) and
 * the newer REST API (/api/). Tries multiple endpoint formats
 * to handle different Indico versions.
 */

/**
 * Parse an Indico event URL to extract IDs.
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
 * Make an authenticated request to the Indico API.
 * Tries Bearer token auth first, then falls back to query param.
 */
function indico_request(string $baseUrl, string $token, string $method, string $path, array $queryParams = [], ?string $postBody = null): array
{
    $url = rtrim($baseUrl, '/') . $path;

    $ch = curl_init();
    $headers = [
        'Authorization: Bearer ' . $token,
        'Accept: application/json',
    ];

    if ($queryParams) {
        $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($queryParams);
    }

    if ($method !== 'GET' && $postBody !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
    }

    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_FOLLOWLOCATION => true,
    ]);

    $response = curl_exec($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    $finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);

    if ($curlErr) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'raw' => '', 'error' => 'Connection error: ' . $curlErr];
    }

    $decoded = json_decode($response, true);

    if ($status >= 200 && $status < 300) {
        return ['ok' => true, 'status' => $status, 'data' => $decoded, 'raw' => $response, 'error' => null];
    }

    $msg = '';
    if ($decoded) {
        $msg = $decoded['message'] ?? $decoded['error'] ?? $decoded['title'] ?? '';
    }
    if (!$msg) $msg = "HTTP {$status}";

    return ['ok' => false, 'status' => $status, 'data' => $decoded, 'raw' => $response, 'error' => $msg];
}

/**
 * Fetch all registrants from an event.
 *
 * Tries multiple API endpoint formats:
 * 1. Classic export API: /export/event/{id}/registrants.json
 * 2. REST API with regform: /api/events/{id}/registrations/{regform}/registrations/
 * 3. REST API without regform: /api/events/{id}/registrations/
 */
function indico_fetch_registrants(string $baseUrl, string $token, int $eventId, int $regFormId): array
{
    $endpoints = [];

    // 1. Classic Indico HTTP Export API (most compatible)
    $endpoints[] = [
        'path'  => "/export/event/{$eventId}/registrants.json",
        'label' => 'Classic export API',
    ];

    // 2. REST API with registration form ID
    if ($regFormId > 0) {
        $endpoints[] = [
            'path'  => "/api/events/{$eventId}/registrations/{$regFormId}/registrations/",
            'label' => 'REST API (with regform)',
        ];
    }

    // 3. REST API listing all registrations
    $endpoints[] = [
        'path'  => "/api/events/{$eventId}/registrations/",
        'label' => 'REST API (all registrations)',
    ];

    $lastError = '';
    $tried = [];

    foreach ($endpoints as $ep) {
        $result = indico_request($baseUrl, $token, 'GET', $ep['path']);
        $tried[] = $ep['label'] . ': HTTP ' . $result['status'];

        if ($result['ok'] && $result['data'] !== null) {
            $registrants = parse_registrants($result['data']);
            if (!empty($registrants)) {
                return [
                    'ok'          => true,
                    'registrants' => $registrants,
                    'total'       => count($registrants),
                    'error'       => null,
                    'endpoint'    => $ep['label'],
                ];
            }
        }

        $lastError = $ep['label'] . ' → ' . $result['error'];
    }

    return [
        'ok'          => false,
        'registrants' => [],
        'total'       => 0,
        'error'       => "Could not fetch registrants. Tried: " . implode(' | ', $tried) . ". Last error: {$lastError}",
    ];
}

/**
 * Parse registrant data from different API response formats.
 */
function parse_registrants(mixed $data): array
{
    $registrants = [];

    if (!is_array($data)) return [];

    // Classic API returns: {"results": [{"registrant_id": ..., ...}]}
    $items = $data['results'] ?? $data['registrants'] ?? $data;

    // If it's an associative array with nested registrations
    if (isset($data['registrations'])) {
        $items = $data['registrations'];
    }

    if (!is_array($items)) return [];

    // Check if it's a list of registration forms (REST /registrations/ endpoint)
    // Each form has its own registrations
    if (!empty($items) && isset($items[0]['registrations'])) {
        foreach ($items as $form) {
            foreach (($form['registrations'] ?? []) as $reg) {
                $r = extract_registrant($reg);
                if ($r) $registrants[] = $r;
            }
        }
        return $registrants;
    }

    foreach ($items as $reg) {
        $r = extract_registrant($reg);
        if ($r) $registrants[] = $r;
    }

    return $registrants;
}

/**
 * Extract registrant info from a single registration object.
 */
function extract_registrant(array $reg): ?array
{
    $email = $reg['email'] ?? $reg['personal_data']['email'] ?? '';
    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) return null;

    $firstName = $reg['first_name'] ?? $reg['personal_data']['firstName'] ?? $reg['personal_data']['first_name'] ?? '';
    $lastName  = $reg['last_name']  ?? $reg['personal_data']['lastName']  ?? $reg['personal_data']['last_name']  ?? '';
    $fullName  = trim($reg['full_name'] ?? ($firstName . ' ' . $lastName));

    return [
        'id'    => $reg['registrant_id'] ?? $reg['registration_id'] ?? $reg['id'] ?? null,
        'email' => $email,
        'name'  => $fullName ?: '(no name)',
        'state' => $reg['state'] ?? $reg['status'] ?? $reg['checked_in'] ?? 'registered',
    ];
}

/**
 * Send email to registrants through Indico's email system.
 *
 * Tries multiple email endpoint formats.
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
        $result = indico_request($baseUrl, $token, 'POST', $path, [], $payload);
        if ($result['ok']) {
            return ['ok' => true, 'error' => null];
        }
        $lastError = $result['error'];

        if ($result['status'] === 403) {
            return ['ok' => false, 'error' => 'Permission denied (403). Your API token may not have email/write permissions. Check the token scopes in Indico.'];
        }
    }

    return ['ok' => false, 'error' => $lastError];
}
