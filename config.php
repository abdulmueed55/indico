<?php
/**
 * Configuration — stored in a local JSON file (no database needed).
 */

define('CONFIG_FILE', __DIR__ . '/data/config.json');
define('LOG_FILE', __DIR__ . '/data/send_log.json');

function load_config(): array
{
    $defaults = [
        'indico_url' => 'https://indico.un.org',
        'api_token'  => '',
    ];

    if (!is_file(CONFIG_FILE)) return $defaults;

    $data = json_decode(file_get_contents(CONFIG_FILE), true);
    return array_merge($defaults, $data ?: []);
}

function save_config(string $url, string $token): void
{
    $dir = dirname(CONFIG_FILE);
    if (!is_dir($dir)) mkdir($dir, 0700, true);

    file_put_contents(CONFIG_FILE, json_encode([
        'indico_url' => rtrim($url, '/'),
        'api_token'  => $token,
    ], JSON_PRETTY_PRINT));
}

function log_send(int $eventId, string $subject, int $count, string $status, ?string $error = null): void
{
    $dir = dirname(LOG_FILE);
    if (!is_dir($dir)) mkdir($dir, 0700, true);

    $log = [];
    if (is_file(LOG_FILE)) {
        $log = json_decode(file_get_contents(LOG_FILE), true) ?: [];
    }

    $log[] = [
        'date'     => date('Y-m-d H:i:s'),
        'event_id' => $eventId,
        'subject'  => $subject,
        'count'    => $count,
        'status'   => $status,
        'error'    => $error,
    ];

    // keep last 100 entries
    $log = array_slice($log, -100);

    file_put_contents(LOG_FILE, json_encode($log, JSON_PRETTY_PRINT));
}

function load_send_log(): array
{
    if (!is_file(LOG_FILE)) return [];
    return json_decode(file_get_contents(LOG_FILE), true) ?: [];
}
