<?php
/**
 * Loans ("uitleen") and fault reports/repairs ("meldingen"). Both keep the status and
 * "in gebruik bij" of the asset in step, and put back the old values afterwards.
 * Callers check the rights (canEditAsset / canViewAsset) first.
 */

const ISSUE_STATUSES = ['open' => 'Open', 'repair' => 'In reparatie', 'done' => 'Opgelost'];
const LOAN_FROM_STATUSES = ['Beschikbaar', 'In gebruik'];
const PUBLIC_REPORTS_PER_HOUR = 30;     // for the whole site: a school shares one IP address
const PUBLIC_REPORTS_OPEN_PER_ASSET = 3;

function serviceSettings(): array {
    return queryOne("SELECT * FROM companies WHERE active = 1 ORDER BY id LIMIT 1") ?? [];
}

// ─── Loans ───────────────────────────────────────────────────────────────────

function getActiveLoan(int $assetId): ?array {
    return queryOne("SELECT * FROM asset_loans WHERE asset_id = ? AND returned_at IS NULL ORDER BY id DESC LIMIT 1", [$assetId]);
}

function getLoan(int $id): ?array {
    return queryOne("SELECT l.*, u.full_name AS loaned_name, r.full_name AS returned_name FROM asset_loans l
                     LEFT JOIN users u ON u.id = l.loaned_by LEFT JOIN users r ON r.id = l.returned_by WHERE l.id = ?", [$id]);
}

/** Reason why an asset cannot be lent now, or null. */
function loanBlocker(array $asset): ?string {
    if (getActiveLoan((int)$asset['id'])) return 'Dit apparaat is al uitgeleend.';
    if (!in_array($asset['status'], LOAN_FROM_STATUSES, true)) return "Dit apparaat heeft de status '{$asset['status']}' en kan niet worden uitgeleend.";
    return null;
}

/** Drawn signature as sent by the browser, checked: a small real PNG. Returns base64 or null. */
function cleanSignature(string $dataUrl): ?string {
    if (!str_starts_with($dataUrl, 'data:image/png;base64,') || strlen($dataUrl) > 300000) return null;
    $png = base64_decode(substr($dataUrl, 22), true);
    if ($png === false || (@getimagesizefromstring($png)[2] ?? null) !== IMAGETYPE_PNG) return null;
    return base64_encode($png);
}

/** @return int loan id, or 0 when somebody else just lent the asset */
function loanAsset(int $assetId, string $borrower, ?string $dueDate, ?string $note, ?string $signature): int {
    $db = getDB();
    $db->beginTransaction();
    // Lock the asset row, so that two people cannot lend the same device at once.
    $asset = queryOne("SELECT * FROM assets WHERE id = ? FOR UPDATE", [$assetId]);
    if (!$asset || loanBlocker($asset)) { $db->rollBack(); return 0; }
    execute("INSERT INTO asset_loans (asset_id, borrower, loaned_at, loaned_by, due_date, note, signature, prev_status, prev_assigned_to)
             VALUES (?, ?, NOW(), ?, ?, ?, ?, ?, ?)",
        [$assetId, $borrower, getUserId(), $dueDate, $note, $signature, $asset['status'], $asset['assigned_to']]);
    $id = (int)lastInsertId();
    updateAsset($assetId, ['status' => 'In gebruik', 'assigned_to' => $borrower]);
    $db->commit();
    logAudit('LOAN', 'assets', $assetId, null, ['loan_id' => $id, 'due_date' => $dueDate]);
    return $id;
}

/** Takes an asset back. The signature is no longer needed and is erased. */
function returnLoan(array $loan, string $status, ?string $note): bool {
    $done = execute("UPDATE asset_loans SET returned_at = NOW(), returned_by = ?, return_note = ?, signature = NULL WHERE id = ? AND returned_at IS NULL",
        [getUserId(), $note, $loan['id']]);
    if (!$done) return false;
    updateAsset((int)$loan['asset_id'], ['status' => $status, 'assigned_to' => $loan['prev_assigned_to']]);
    logAudit('RETURN', 'assets', (int)$loan['asset_id'], null, ['loan_id' => $loan['id'], 'status' => $status]);
    return true;
}

function loanIsLate(array $loan): bool {
    return empty($loan['returned_at']) && !empty($loan['due_date']) && $loan['due_date'] < date('Y-m-d');
}

// ─── Fault reports and repairs ───────────────────────────────────────────────

function getIssue(int $id): ?array {
    return queryOne("SELECT i.*, u.full_name AS user_name, r.full_name AS resolved_name FROM asset_issues i
                     LEFT JOIN users u ON u.id = i.reported_by LEFT JOIN users r ON r.id = i.resolved_by WHERE i.id = ?", [$id]);
}

function createIssue(int $assetId, string $description, ?int $userId, ?string $name): int {
    execute("INSERT INTO asset_issues (asset_id, description, reported_by, reporter_name, created_at) VALUES (?, ?, ?, ?, NOW())",
        [$assetId, mb_substr($description, 0, 2000), $userId, $name !== null ? mb_substr($name, 0, 100) : null]);
    $id = (int)lastInsertId();
    logAudit('ISSUE', 'assets', $assetId, null, ['issue_id' => $id]);
    try { notifyIssue($id); } catch (Throwable $e) { error_log('AssetTrack melding mailen: ' . $e->getMessage()); }
    return $id;
}

/** May one more report come in from somebody who is not logged in? */
function publicReportAllowed(int $assetId): bool {
    $hour = (int)queryOne("SELECT COUNT(*) AS n FROM asset_issues WHERE reported_by IS NULL AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)")['n'];
    $open = (int)queryOne("SELECT COUNT(*) AS n FROM asset_issues WHERE reported_by IS NULL AND status <> 'done' AND asset_id = ?", [$assetId])['n'];
    return $hour < PUBLIC_REPORTS_PER_HOUR && $open < PUBLIC_REPORTS_OPEN_PER_ASSET;
}

/** Mail about a new report, to the same people as the reminders. Off by default. */
function notifyIssue(int $issueId): void {
    require_once __DIR__ . '/reminders.php';
    $settings = serviceSettings();
    if (empty($settings['issue_notify'])) return;
    $issue = getIssue($issueId);
    $asset = getAssetById((int)$issue['asset_id']);
    $e     = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $app   = $settings['app_name'] ?: 'AssetTrack';
    $url   = rtrim((string)$settings['app_url'], '/') . '/modules/issues/issue.php?id=' . $issueId;
    $lines = [
        'Apparaat' => $asset['asset_number'] . ' ' . trim($asset['brand'] . ' ' . $asset['model']),
        'Plek'     => $asset['location_name'] . ($asset['room'] ? ', ' . $asset['room'] : ''),
        'Gemeld door' => $issue['user_name'] ?: ($issue['reporter_name'] ?: 'onbekend') . ' (niet ingelogd)',
        'Melding'  => $issue['description'],
    ];
    $text = $html = '';
    foreach ($lines as $label => $value) {
        $text .= "$label: $value\n";
        $html .= '<p style="margin:0 0 8px;"><strong>' . $e($label) . ':</strong> ' . nl2br($e($value)) . '</p>';
    }
    if (!empty($settings['app_url'])) {
        $text .= "\n$url\n";
        $html .= '<p><a href="' . $e($url) . '">Melding openen</a></p>';
    }
    $html = '<!DOCTYPE html><html lang="nl"><body style="font-family:Arial,sans-serif;color:#1f2937;">' . $html . '</body></html>';
    foreach (reminderRecipients($settings) as $email => $locationIds) {
        if (in_array((int)$asset['location_id'], $locationIds, true)) {
            sendAppMail($email, "$app: defect gemeld aan {$asset['asset_number']}", $html, $text, reminderFromAddress($settings), $app);
        }
    }
}

/** Saves the handling of a report and, when asked, moves the status of the asset along. */
function updateIssue(array $issue, string $status, ?string $supplier, ?float $cost, ?string $notes, bool $syncAsset): void {
    $asset = getAssetById((int)$issue['asset_id']);
    $prev  = $issue['prev_status'];
    if ($syncAsset && $status !== $issue['status']) {
        // Another report about the same asset may be in repair too: then the asset stays there.
        $other = queryOne("SELECT id, prev_status FROM asset_issues WHERE asset_id = ? AND id <> ? AND status = 'repair' LIMIT 1", [$asset['id'], $issue['id']]);
        if ($status === 'repair' && $asset['status'] === 'In reparatie') {
            $prev = $other['prev_status'] ?? null;
        } elseif ($status === 'repair') {
            $prev = $asset['status'];
            updateAsset((int)$asset['id'], ['status' => 'In reparatie', 'in_repair_since' => date('Y-m-d')]);
        } elseif ($issue['status'] === 'repair' && $asset['status'] === 'In reparatie' && !$other) {
            updateAsset((int)$asset['id'], ['status' => $prev ?: 'Beschikbaar', 'in_repair_since' => null]);
            $prev = null;
        }
    }
    $done = $status === 'done';
    execute("UPDATE asset_issues SET status = ?, supplier = ?, cost = ?, work_notes = ?, prev_status = ?, resolved_at = ?, resolved_by = ? WHERE id = ?",
        [$status, $supplier, $cost, $notes, $prev,
         $done ? ($issue['resolved_at'] ?: date('Y-m-d H:i:s')) : null, $done ? ($issue['resolved_by'] ?: getUserId()) : null, $issue['id']]);
    if ($status !== $issue['status']) {
        logAudit($done ? 'ISSUE_DONE' : 'ISSUE_UPDATE', 'assets', (int)$issue['asset_id'], ['status' => $issue['status']], ['issue_id' => $issue['id'], 'status' => $status]);
    }
}

/** "1.234,50" or "1234.5" -> 1234.5; null when it is not an amount. */
function parseAmount(string $raw): ?float {
    $raw = str_replace(['€', ' '], '', trim($raw));
    if (str_contains($raw, ',')) $raw = str_replace(['.', ','], ['', '.'], $raw);
    return preg_match('/^\d{1,7}(\.\d{1,2})?$/', $raw) ? (float)$raw : null;
}

/** Numbers for the dashboard and the overview buttons, for one location. */
function serviceCounts(int $locationId): array {
    return [
        'loans'  => (int)queryOne("SELECT COUNT(*) AS n FROM asset_loans l JOIN assets a ON a.id = l.asset_id WHERE l.returned_at IS NULL AND a.location_id = ?", [$locationId])['n'],
        'late'   => (int)queryOne("SELECT COUNT(*) AS n FROM asset_loans l JOIN assets a ON a.id = l.asset_id WHERE l.returned_at IS NULL AND l.due_date < ? AND a.location_id = ?", [date('Y-m-d'), $locationId])['n'],
        'issues' => (int)queryOne("SELECT COUNT(*) AS n FROM asset_issues i JOIN assets a ON a.id = i.asset_id WHERE i.status <> 'done' AND a.location_id = ?", [$locationId])['n'],
    ];
}

function issueBadge(string $status): string {
    $class = ['open' => 'badge-danger', 'repair' => 'badge-warning', 'done' => 'badge-success'][$status] ?? 'badge-secondary';
    return '<span class="badge ' . $class . '">' . (ISSUE_STATUSES[$status] ?? htmlspecialchars($status)) . '</span>';
}

/** CSV download, same format as the reports. */
function sendCsv(string $name, array $header, array $rows): never {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $header, ';', '"', '\\');
    foreach ($rows as $row) fputcsv($out, $row, ';', '"', '\\');
    exit;
}
