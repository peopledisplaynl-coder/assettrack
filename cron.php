<?php
/**
 * Daily task: sends the e-mail reminders when it is time.
 *   command line: php cron.php        (Plesk: "PHP-script uitvoeren")
 *   web:          /cron.php?key=...   (Plesk: "Een URL ophalen"; key in Instellingen -> Herinneringen)
 */
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/reminders.php';

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    $key = getReminderSettings()['cron_key'] ?? '';
    if (!is_string($_GET['key'] ?? null) || strlen((string)$key) < 32 || !hash_equals($key, $_GET['key'])) {
        http_response_code(403);
        exit("Geen toegang.\n");
    }
}
try {
    echo runReminders() . "\n";
} catch (Throwable $e) {
    error_log('AssetTrack cron: ' . $e->getMessage());
    if (PHP_SAPI !== 'cli') http_response_code(500);
    echo "Mislukt, zie de foutenlog van de server.\n";
    exit(1);
}
