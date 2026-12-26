<?php
/**
 * E-mail reminders: ending warranties, upcoming replacements, expiring auto-updates and
 * long repairs. cron.php runs this every day; it only mails on the chosen moment.
 * Needs db.php and functions.php. No session needed.
 */

const REMINDER_MAX_ROWS = 40; // per list and school, the rest is behind the link

function reminderNow(): DateTimeImmutable {
    return new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam'));
}

function getReminderSettings(): array {
    return queryOne("SELECT * FROM companies WHERE active = 1 ORDER BY id LIMIT 1") ?? [];
}

/** The address of this site, for links and the sender: mails also go out without a web request. */
function rememberAppUrl(array $settings): array {
    $url = (requestIsHttps() ? 'https' : 'http') . '://' . preg_replace('/[^A-Za-z0-9.:\-]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost') . BASE_URL;
    if (empty($settings['cron_key']) || $settings['app_url'] !== $url) {
        execute("UPDATE companies SET app_url = ?, cron_key = ? WHERE id = ?", [$url, $settings['cron_key'] ?: bin2hex(random_bytes(24)), $settings['id']]);
        $settings = getReminderSettings();
    }
    return $settings;
}

/**
 * Splits a text field with addresses (comma, semicolon, space or new line).
 * @return array{0: string[], 1: string[]} [valid unique addresses, invalid parts]
 */
function parseEmailList(?string $text): array {
    $valid = $invalid = [];
    foreach (preg_split('/[\s,;]+/', (string)$text, -1, PREG_SPLIT_NO_EMPTY) as $part) {
        if (filter_var($part, FILTER_VALIDATE_EMAIL)) $valid[mb_strtolower($part)] ??= $part;
        else $invalid[] = $part;
    }
    return [array_values($valid), $invalid];
}

/** Most recent moment (date) on which a mail should have gone out. */
function reminderLastPlannedDate(string $frequency, int $weekday, DateTimeImmutable $now): string {
    if ($frequency === 'monthly') return $now->format('Y-m-01');
    $weekday = max(1, min(7, $weekday));
    return $now->modify('-' . (((int)$now->format('N') - $weekday + 7) % 7) . ' days')->format('Y-m-d');
}

/** Due when enabled and nothing was sent since the last planned day; a missed day is caught up. */
function reminderIsDue(array $settings, DateTimeImmutable $now): bool {
    if (empty($settings['reminder_enabled'])) return false;
    $last = substr((string)($settings['reminder_last_sent'] ?? ''), 0, 10);
    return $last < reminderLastPlannedDate($settings['reminder_frequency'] ?? 'weekly', (int)($settings['reminder_weekday'] ?? 1), $now);
}

/** @return array<string, int[]> e-mail address => location ids it gets */
function reminderRecipients(array $settings): array {
    $locations = query("SELECT id, reminder_emails FROM locations WHERE active = 1 ORDER BY name");
    $all = array_map('intval', array_column($locations, 'id'));
    $recipients = [];
    foreach (parseEmailList($settings['reminder_recipients'] ?? '')[0] as $email) $recipients[mb_strtolower($email)] = $all;
    foreach ($locations as $l) {
        foreach (parseEmailList($l['reminder_emails'])[0] as $email) {
            $email = mb_strtolower($email);
            $recipients[$email] = array_values(array_unique(array_merge($recipients[$email] ?? [], [(int)$l['id']])));
        }
    }
    return $recipients;
}

/**
 * Everything to report, per location. Locations without anything are left out.
 * @return array<int, array{name: string, lists: array<string, array{title: string, column: string, rows: array}>}>
 */
function collectReminders(array $settings, array $locationIds, DateTimeImmutable $now): array {
    $today = $now->format('Y-m-d');
    $lists = [
        'warranty' => ['Garantie loopt af', 'Garantie tot', 'a.warranty_end_date', $today, $now->modify('+' . (int)$settings['reminder_warranty_days'] . ' days')->format('Y-m-d'), ''],
        'replace'  => ['Aan vervanging toe', 'Vervangen', REPLACEMENT_DATE_SQL, $today, $now->modify('+' . (int)$settings['reminder_replace_months'] . ' months')->format('Y-m-d'), ''],
        'update'   => ['Automatische updates stoppen', 'Updates tot', 'a.autoupdate_expiry', $today, $now->modify('+' . (int)$settings['reminder_replace_months'] . ' months')->format('Y-m-d'), ''],
        'repair'   => ['Lang in reparatie', 'Sinds', 'a.in_repair_since', '1970-01-01', $now->modify('-' . (int)$settings['reminder_repair_days'] . ' days')->format('Y-m-d'), " AND a.status = 'In reparatie'"],
    ];
    $result = [];
    foreach ($locationIds as $locationId) {
        $found = [];
        foreach ($lists as $key => [$title, $column, $sql, $from, $to, $extra]) {
            $rows = query("SELECT a.id, a.asset_number, a.brand, a.model, a.type, a.room, a.assigned_to, $sql AS due_date FROM assets a
                           WHERE a.location_id = ? AND a.status <> 'Afgevoerd'$extra AND $sql BETWEEN ? AND ? ORDER BY due_date, a.asset_number",
                [$locationId, $from, $to]);
            if ($rows) $found[$key] = ['title' => $title, 'column' => $column, 'rows' => $rows];
        }
        $late = query("SELECT a.id, a.asset_number, a.brand, a.model, l.borrower AS room, l.due_date FROM asset_loans l JOIN assets a ON a.id = l.asset_id
                       WHERE l.returned_at IS NULL AND l.due_date < ? AND a.location_id = ? ORDER BY l.due_date", [$today, $locationId]);
        if ($late) $found['late'] = ['title' => 'Uitgeleend en te laat terug', 'column' => 'Terug op', 'info' => 'Uitgeleend aan', 'rows' => $late];
        $issues = query("SELECT a.id, a.asset_number, a.brand, a.model, a.room, i.created_at AS due_date FROM asset_issues i JOIN assets a ON a.id = i.asset_id
                         WHERE i.status = 'open' AND i.created_at < ? AND a.location_id = ? ORDER BY i.created_at", [$now->modify('-7 days')->format('Y-m-d H:i:s'), $locationId]);
        if ($issues) $found['issues'] = ['title' => 'Melding langer dan een week open', 'column' => 'Gemeld', 'rows' => $issues];
        if ($found) {
            $result[$locationId] = ['name' => queryOne("SELECT name FROM locations WHERE id = ?", [$locationId])['name'] ?? '', 'lists' => $found];
        }
    }
    return $result;
}

/** @return array{subject: string, html: string, text: string} */
function renderReminderMail(array $reminders, string $appName, string $appUrl): array {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $total = 0;
    $html  = $text = '';
    foreach ($reminders as $location) {
        $html .= '<h2 style="font-size:18px;color:#1a2332;margin:28px 0 4px;">' . $e($location['name']) . '</h2>';
        $text .= "\n== {$location['name']} ==\n";
        foreach ($location['lists'] as $list) {
            $n = count($list['rows']);
            $total += $n;
            $html .= '<h3 style="font-size:15px;color:#374151;margin:18px 0 6px;">' . $e($list['title']) . " ($n)</h3>"
                . '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;font-size:14px;">'
                . '<tr>' . implode('', array_map(fn($h) => '<th align="left" style="padding:6px 8px;border-bottom:2px solid #e5e7eb;color:#6b7280;font-size:12px;">' . $e($h) . '</th>', [$list['column'], 'Asset', $list['info'] ?? 'Ruimte'])) . '</tr>';
            $text .= "\n{$list['title']} ($n)\n";
            foreach (array_slice($list['rows'], 0, REMINDER_MAX_ROWS) as $r) {
                $name = trim($r['brand'] . ' ' . $r['model']);
                $date = formatDate($r['due_date']);
                $cell = 'style="padding:6px 8px;border-bottom:1px solid #f1f5f9;vertical-align:top;"';
                $number = $appUrl !== '' ? '<a href="' . $e($appUrl . '/modules/assets/view.php?id=' . $r['id']) . '" style="color:#2563eb;">' . $e($r['asset_number']) . '</a>' : $e($r['asset_number']);
                $html .= "<tr><td $cell>" . $e($date) . "</td><td $cell>$number<br>" . $e($name) . "</td><td $cell>" . $e($r['room'] ?: '-') . '</td></tr>';
                $text .= "- $date  {$r['asset_number']}  $name" . ($r['room'] ? "  ({$r['room']})" : '') . "\n";
            }
            $html .= '</table>';
            if ($n > REMINDER_MAX_ROWS) {
                $more  = 'En nog ' . ($n - REMINDER_MAX_ROWS) . ' andere. De hele lijst staat bij Rapporten.';
                $html .= '<p style="font-size:13px;color:#6b7280;">' . $e($more) . '</p>';
                $text .= "$more\n";
            }
        }
    }
    $intro   = $total === 1 ? 'Er is 1 apparaat dat aandacht vraagt.' : "Er zijn $total meldingen over apparaten die aandacht vragen.";
    $footer  = "Deze mail is automatisch verstuurd door $appName. Een beheerder kan dit aanpassen bij Instellingen → Herinneringen.";
    return [
        'subject' => "$appName: " . ($total === 1 ? '1 apparaat vraagt' : "$total meldingen vragen") . ' aandacht',
        'html'    => '<!DOCTYPE html><html lang="nl"><body style="margin:0;background:#f0f4f8;"><div style="max-width:640px;margin:0 auto;padding:24px;background:#ffffff;font-family:Arial,sans-serif;color:#1f2937;">'
            . '<p style="font-size:15px;margin:0;">' . $e($intro) . "</p>$html"
            . '<p style="font-size:12px;color:#6b7280;margin-top:32px;border-top:1px solid #e5e7eb;padding-top:12px;">' . $e($footer) . '</p></div></body></html>',
        'text'    => "$intro\n$text\n--\n$footer\n",
    ];
}

/** Sender address: the setting, or assettrack@ the domain of this site. */
function reminderFromAddress(array $settings): string {
    if (!empty($settings['reminder_from']) && filter_var($settings['reminder_from'], FILTER_VALIDATE_EMAIL)) return $settings['reminder_from'];
    $host = parse_url((string)($settings['app_url'] ?? ''), PHP_URL_HOST) ?: 'localhost';
    return "assettrack@$host";
}

/**
 * Sends one mail through the mail server of the hosting. With ASSETTRACK_MAIL_DIR
 * (tests and demo) the mail is written to a file instead.
 */
function sendAppMail(string $to, string $subject, string $html, string $text, string $from, string $fromName): bool {
    foreach ([$to, $from] as $address) {
        if (!filter_var($address, FILTER_VALIDATE_EMAIL) || !preg_match('/^[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+$/', $address)) return false;
    }
    $boundary = 'at-' . bin2hex(random_bytes(12));
    $encode   = fn(string $s) => '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], ' ', $s)) . '?=';
    $part     = fn(string $type, string $body) => "--$boundary\r\nContent-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body));
    $body     = $part('text/plain', $text) . $part('text/html', $html) . "--$boundary--\r\n";
    $headers  = ['From' => $encode($fromName) . " <$from>", 'MIME-Version' => '1.0', 'Auto-Submitted' => 'auto-generated',
        'Date' => date('r'), 'Content-Type' => "multipart/alternative; boundary=\"$boundary\""];

    if ($dir = getenv('ASSETTRACK_MAIL_DIR')) {
        $lines = "To: $to\r\nSubject: " . $encode($subject) . "\r\n";
        foreach ($headers as $k => $v) $lines .= "$k: $v\r\n";
        return file_put_contents($dir . '/' . str_replace('.', '', sprintf('%.6F', microtime(true))) . '-' . bin2hex(random_bytes(3)) . '.eml', "$lines\r\n$body") !== false;
    }
    if (!function_exists('mail')) return false;
    return @mail($to, $encode($subject), $body, $headers, "-f$from");
}

/** Sends the reminders when it is time (or always with $force). @return string result for the log */
function runReminders(bool $force = false): string {
    $settings = getReminderSettings();
    $now = reminderNow();
    if (!$force && empty($settings['reminder_enabled'])) return 'Herinneringen staan uit.';
    if (!$force && !reminderIsDue($settings, $now)) return 'Vandaag geen herinnering gepland.';
    // Two cron calls at the same moment must not send twice.
    if ((int)(queryOne("SELECT GET_LOCK('assettrack_reminders', 0) AS l")['l'] ?? 0) !== 1) return 'Er loopt al een verzending.';
    try {
        if (!$force && !reminderIsDue(getReminderSettings(), $now)) return 'Al verstuurd.';
        $recipients = reminderRecipients($settings);
        $sent = $failed = $empty = 0;
        foreach ($recipients as $email => $locationIds) {
            $reminders = collectReminders($settings, $locationIds, $now);
            if (!$reminders) { $empty++; continue; }
            $mail = renderReminderMail($reminders, $settings['app_name'] ?: 'AssetTrack', (string)$settings['app_url']);
            sendAppMail($email, $mail['subject'], $mail['html'], $mail['text'], reminderFromAddress($settings), $settings['app_name'] ?: 'AssetTrack') ? $sent++ : $failed++;
        }
        if (!$recipients) {
            $result = 'Geen ontvangers ingesteld.';
        } else {
            $parts = ["$sent mail(s) verstuurd"];
            if ($failed) $parts[] = "$failed mislukt";
            if ($empty)  $parts[] = "$empty ontvanger(s) zonder meldingen";
            $result = implode(', ', $parts) . '.';
        }
        // Nothing got through at all: leave the date, so the next cron run tries again.
        if ($recipients && !($failed && !$sent)) {
            execute("UPDATE companies SET reminder_last_sent = ? WHERE id = ?", [$now->format('Y-m-d H:i:s'), $settings['id']]);
        }
        execute("UPDATE companies SET reminder_last_result = ? WHERE id = ?", [$now->format('d-m-Y H:i') . ': ' . $result, $settings['id']]);
        return $result;
    } finally {
        queryOne("SELECT RELEASE_LOCK('assettrack_reminders') AS l");
    }
}
