<?php
/**
 * Indico HTTP API client.
 *
 * Handles authentication, fetching registrants, and sending bulk email
 * through Indico's own email system.
 */

/**
 * Parse an Indico event URL to extract IDs.
 *
 * Handles:
 *   https://indico.un.org/event/1024169/manage/registration/26913/registrations/
 *   https://indico.un.org/event/1024169/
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
 */
function indico_request(string $baseUrl, string $token, string $method, string $path, array $body = []): array
{
    $url = rtrim($baseUrl, '/') . $path;

    $ch = curl_init();
    $headers = [
        'Authorization: Bearer ' . $token,
        'Accept: application/json',
    ];

    if ($method === 'GET') {
        if ($body) $url .= '?' . http_build_query($body);
    } else {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }

    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_FOLLOWLOCATION => true,
    ]);

    $response = curl_exec($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Connection error: ' . $curlErr];
    }

    $decoded = json_decode($response, true);

    if ($status >= 200 && $status < 300) {
        return ['ok' => true, 'status' => $status, 'data' => $decoded, 'error' => null];
    }

    $msg = $decoded['message'] ?? $decoded['error'] ?? "HTTP {$status}";
    return ['ok' => false, 'status' => $status, 'data' => $decoded, 'error' => $msg];
}

/**
 * Fetch all registrants from an event's registration form.
 */
function indico_fetch_registrants(string $baseUrl, string $token, int $eventId, int $regFormId): array
{
    $path = "/api/events/{$eventId}/registrations/{$regFormId}/registrations";
    $result = indico_request($baseUrl, $token, 'GET', $path);

    if (!$result['ok']) {
        return ['ok' => false, 'registrants' => [], 'total' => 0, 'error' => $result['error']];
    }

    $registrants = [];
    $items = $result['data'] ?? [];
    if (!is_array($items)) $items = [];

    foreach ($items as $reg) {
        $email = $reg['email'] ?? '';
        $name  = trim(($reg['first_name'] ?? '') . ' ' . ($reg['last_name'] ?? ''));
        if (empty($email)) continue;

        $registrants[] = [
            'id'    => $reg['registration_id'] ?? $reg['id'] ?? null,
            'email' => $email,
            'name'  => $name ?: '(no name)',
            'state' => $reg['state'] ?? $reg['status'] ?? 'unknown',
        ];
    }

    return ['ok' => true, 'registrants' => $registrants, 'total' => count($registrants), 'error' => null];
}

/**
 * Send email to registrants through Indico's email system.
 */
function indico_send_email(string $baseUrl, string $token, int $eventId, int $regFormId, array $registrationIds, string $subject, string $body): array
{
    $path = "/api/events/{$eventId}/registrations/{$regFormId}/registrations/email";

    $payload = [
        'registration_ids' => $registrationIds,
        'subject'          => $subject,
        'body'             => $body,
    ];

    $result = indico_request($baseUrl, $token, 'POST', $path, $payload);

    if (!$result['ok']) {
        return ['ok' => false, 'error' => $result['error']];
    }

    return ['ok' => true, 'error' => null];
}
