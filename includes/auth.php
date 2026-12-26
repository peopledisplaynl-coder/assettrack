<?php
/**
 * Authentication and session management
 * AssetTrack - IT Asset Management System
 */

// This file queries the database while it loads (session check, "onthoud mij"),
// so it must never depend on the page having included db.php first.
require_once __DIR__ . '/db.php';

// Sessie-timeout na inactiviteit, in seconden. Stond op 1800 (30 minuten) --
// op verzoek van Ton verlengd naar 28800 (8 uur, een hele school-/werkdag)
// zodat je tussendoor niet steeds opnieuw hoeft in te loggen.
if (!defined('SESSION_TIMEOUT_SECONDS')) {
    define('SESSION_TIMEOUT_SECONDS', 28800);
}

// "Onthoud mij" -- optioneel vinkje bij inloggen waarmee een gebruiker tot 30
// dagen ingelogd blijft, los van de gewone sessie-timeout hierboven. Dit werkt
// via een apart, langlevend cookie + een bijbehorend token in de database (zie
// tabel remember_tokens) -- dus niet via PHP's eigen sessiemechanisme, en blijft
// daarom ook werken als de sessie zelf verloopt of door de server wordt
// opgeruimd (zie ook de kanttekening over sessie-opschoning door de hosting-
// provider, waar dit een praktische oplossing voor is).
if (!defined('REMEMBER_ME_COOKIE_NAME')) {
    define('REMEMBER_ME_COOKIE_NAME', 'assettrack_remember');
}
if (!defined('REMEMBER_ME_LIFETIME_SECONDS')) {
    define('REMEMBER_ME_LIFETIME_SECONDS', 30 * 86400); // 30 dagen
}

// Brute-force protection: failed logins are counted over this window. The limit per
// account is what stops password guessing; the limit per IP address is deliberately
// high, because a whole school usually shares one public address.
const LOGIN_WINDOW_MINUTES       = 15;
const LOGIN_MAX_PER_ACCOUNT_IP   = 10;
const LOGIN_MAX_PER_ACCOUNT      = 50;
const LOGIN_MAX_PER_IP           = 100;

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
}

// Sessie instellingen VOOR session_start
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', 1);
    ini_set('session.use_only_cookies', 1);
    ini_set('session.use_strict_mode', 1);
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.cookie_secure', requestIsHttps() ? 1 : 0);
    ini_set('session.gc_maxlifetime', SESSION_TIMEOUT_SECONDS);
    session_start();
}

// Session timeout check
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > SESSION_TIMEOUT_SECONDS) {
    session_unset();
    session_destroy();
    session_start();
}
$_SESSION['last_activity'] = time();

// Is dit account nog actief en ongewijzigd? (zie refreshSessionUser())
refreshSessionUser();

// Nog niet (meer) ingelogd via de sessie? Probeer dan het "onthoud mij"-cookie,
// indien aanwezig en geldig -- zie tryRememberMeLogin() verderop in dit bestand.
if (!isLoggedIn()) {
    tryRememberMeLogin();
}

function isLoggedIn(): bool {
    return !empty($_SESSION['user_id']) && !empty($_SESSION['username']);
}

function requestIsHttps(): bool {
    return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
}

/** Changes whenever the password changes, without exposing the hash itself. */
function passwordFingerprint(string $passwordHash): string {
    return substr(hash('sha256', $passwordHash), 0, 20);
}

function startUserSession(array $user): void {
    session_regenerate_id(true);
    $_SESSION['user_id']        = $user['id'];
    $_SESSION['username']       = $user['username'];
    $_SESSION['email']          = $user['email'];
    $_SESSION['role']           = $user['role'];
    $_SESSION['pw_fingerprint'] = passwordFingerprint($user['password_hash']);
    $_SESSION['last_activity']  = time();
}

/**
 * Re-checks the logged-in account on every request, so that deactivating a user,
 * changing a role, resetting a password or removing a location takes effect at
 * once instead of when the session happens to end.
 */
function refreshSessionUser(): void {
    if (!isLoggedIn()) return;

    $user = queryOne("SELECT id, username, email, role, active, password_hash FROM users WHERE id = ?", [getUserId()]);
    $fingerprint = $user ? passwordFingerprint($user['password_hash']) : '';
    // Sessions from before 4.3.1 have no fingerprint yet: adopt the current one.
    $known = $_SESSION['pw_fingerprint'] ?? $fingerprint;

    if (!$user || (int)$user['active'] !== 1 || !hash_equals($known, $fingerprint)) {
        $_SESSION = [];
        session_regenerate_id(true);
        return;
    }

    $_SESSION['username']       = $user['username'];
    $_SESSION['email']          = $user['email'];
    $_SESSION['role']           = $user['role'];
    $_SESSION['pw_fingerprint'] = $fingerprint;

    if (getLocationId() && !canViewLocation(getLocationId())) {
        unset($_SESSION['location_id']);
    }
}

/** Ends every "onthoud mij" login of a user (password change, deactivation). */
function revokeRememberTokens(int $userId): void {
    try {
        execute("DELETE FROM remember_tokens WHERE user_id = ?", [$userId]);
    } catch (Exception $e) {
        error_log('Onthoud-mij tokens intrekken mislukt: ' . $e->getMessage());
    }
}

function getUserId(): int {
    return (int)($_SESSION['user_id'] ?? 0);
}

function getUserName(): string {
    return $_SESSION['username'] ?? '';
}

function getRole(): string {
    return $_SESSION['role'] ?? 'visitor';
}

function requireLogin(): void {
    if (!isLoggedIn()) {
        header('Location: ' . BASE_URL . '/index.php');
        exit;
    }
}

function hasPermission(string $permission): bool {
    if (!isLoggedIn()) return false;
    if (getRole() === 'superadmin') return true;
    try {
        $result = queryOne(
            "SELECT enabled FROM role_permissions WHERE role = ? AND permission_key = ?",
            [getRole(), $permission]
        );
        return $result && (int)$result['enabled'] === 1;
    } catch (Exception $e) {
        return false;
    }
}

function requirePermission(string $permission): void {
    requireLogin();
    if (!hasPermission($permission)) {
        http_response_code(403);
        die('<div style="font-family:sans-serif;padding:40px;text-align:center;">
            <h2 style="color:#dc2626;">Geen toegang</h2>
            <p>U heeft niet de benodigde rechten voor deze pagina.</p>
            <a href="' . BASE_URL . '/dashboard.php">Terug naar dashboard</a>
        </div>');
    }
}

function loginAccountKey(string $usernameOrEmail): string {
    // One key per account, whether someone types the username or the e-mail address.
    $user = queryOne("SELECT id FROM users WHERE username = ? OR email = ? ORDER BY username = ? DESC LIMIT 1",
        [$usernameOrEmail, $usernameOrEmail, $usernameOrEmail]);
    return $user ? 'user:' . $user['id'] : 'name:' . hash('sha256', mb_strtolower($usernameOrEmail));
}

function loginClientIp(): string {
    return substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
}

/** True when there were too many failed attempts recently. Never blocks on a database error. */
function loginIsBlocked(string $usernameOrEmail): bool {
    try {
        $key    = loginAccountKey($usernameOrEmail);
        $ip     = loginClientIp();
        $counts = queryOne(
            "SELECT COALESCE(SUM(account_key = ? AND ip_address = ?), 0) AS account_ip,
                    COALESCE(SUM(account_key = ?), 0) AS account,
                    COALESCE(SUM(ip_address = ?), 0) AS ip
             FROM login_attempts
             WHERE attempted_at > DATE_SUB(NOW(), INTERVAL " . LOGIN_WINDOW_MINUTES . " MINUTE)",
            [$key, $ip, $key, $ip]
        );
        return (int)$counts['account_ip'] >= LOGIN_MAX_PER_ACCOUNT_IP
            || (int)$counts['account'] >= LOGIN_MAX_PER_ACCOUNT
            || (int)$counts['ip'] >= LOGIN_MAX_PER_IP;
    } catch (Exception $e) {
        error_log('Inlogpogingen controleren mislukt: ' . $e->getMessage());
        return false;
    }
}

function recordLoginFailure(string $usernameOrEmail): void {
    try {
        execute("DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");
        execute("INSERT INTO login_attempts (account_key, ip_address, attempted_at) VALUES (?, ?, NOW())",
            [loginAccountKey($usernameOrEmail), loginClientIp()]);
    } catch (Exception $e) {
        error_log('Inlogpoging vastleggen mislukt: ' . $e->getMessage());
    }
}

function clearLoginFailures(string $usernameOrEmail, array $user): void {
    try {
        execute("DELETE FROM login_attempts WHERE account_key = ? AND ip_address = ?",
            ['user:' . $user['id'], loginClientIp()]);
    } catch (Exception $e) {
        // Opruimen is niet essentieel.
    }
}

function login(string $usernameOrEmail, string $password, bool $rememberMe = false): bool {
    if (loginIsBlocked($usernameOrEmail)) return false;
    try {
        $user = queryOne(
            "SELECT * FROM users WHERE (username = ? OR email = ?) AND active = 1",
            [$usernameOrEmail, $usernameOrEmail]
        );
        if ($user && password_verify($password, $user['password_hash'])) {
            startUserSession($user);
            clearLoginFailures($usernameOrEmail, $user);
            execute("UPDATE users SET last_login = NOW() WHERE id = ?", [$user['id']]);
            if ($rememberMe) {
                issueRememberMeToken((int)$user['id']);
            }
            return true;
        }
    } catch (Exception $e) {
        error_log("Login fout: " . $e->getMessage());
        return false; // storing, geen verkeerd wachtwoord
    }
    recordLoginFailure($usernameOrEmail);
    return false;
}

function logout(): void {
    clearRememberMeToken();
    session_unset();
    session_destroy();
    header('Location: ' . BASE_URL . '/index.php');
    exit;
}

// ─── "Onthoud mij" (30 dagen ingelogd blijven) ─────────────────────────────────
// Selector/validator-opzet (de gangbare, veilige aanpak voor langlevende login-
// cookies): de selector is de publieke zoeksleutel die in de tabel wordt
// opgezocht, de validator wordt nooit in platte tekst opgeslagen (alleen een
// sha256-hash ervan) en bij elk gebruik direct vervangen door een nieuw token.
// Zo is het opgeslagen cookie op zichzelf niet genoeg om iemands account over
// te nemen als de database ooit zou uitlekken, en wordt eenzelfde cookiewaarde
// nooit twee keer gebruikt.

function rememberMeCookieOptions(int $expiresAt): array {
    return [
        'expires'  => $expiresAt,
        'path'     => '/',
        'secure'   => requestIsHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function issueRememberMeToken(int $userId): void {
    try {
        $selector  = bin2hex(random_bytes(9));
        $validator = bin2hex(random_bytes(32));
        $expiresAt = time() + REMEMBER_ME_LIFETIME_SECONDS;
        execute(
            "INSERT INTO remember_tokens (user_id, selector, validator_hash, expires_at) VALUES (?, ?, ?, ?)",
            [$userId, $selector, hash('sha256', $validator), date('Y-m-d H:i:s', $expiresAt)]
        );
        setcookie(REMEMBER_ME_COOKIE_NAME, $selector . ':' . $validator, rememberMeCookieOptions($expiresAt));
    } catch (Exception $e) {
        error_log("Onthoud-mij token aanmaken mislukt: " . $e->getMessage());
    }
}

function clearRememberMeToken(): void {
    if (!empty($_COOKIE[REMEMBER_ME_COOKIE_NAME])) {
        $parts = explode(':', $_COOKIE[REMEMBER_ME_COOKIE_NAME], 2);
        if (!empty($parts[0])) {
            try {
                execute("DELETE FROM remember_tokens WHERE selector = ?", [$parts[0]]);
            } catch (Exception $e) {
                // Negeren -- het cookie wordt hieronder sowieso verwijderd.
            }
        }
    }
    setcookie(REMEMBER_ME_COOKIE_NAME, '', rememberMeCookieOptions(time() - 3600));
    unset($_COOKIE[REMEMBER_ME_COOKIE_NAME]);
}

function tryRememberMeLogin(): void {
    if (empty($_COOKIE[REMEMBER_ME_COOKIE_NAME])) return;

    $parts = explode(':', $_COOKIE[REMEMBER_ME_COOKIE_NAME], 2);
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
        clearRememberMeToken();
        return;
    }
    [$selector, $validator] = $parts;

    try {
        $token = queryOne("SELECT * FROM remember_tokens WHERE selector = ? AND expires_at > NOW()", [$selector]);
    } catch (Exception $e) {
        return; // bijv. tabel bestaat nog niet (migratie nog niet uitgevoerd) -- stil negeren
    }

    if (!$token || !hash_equals($token['validator_hash'], hash('sha256', $validator))) {
        // Ongeldig, verlopen, of een hergebruikt (dus mogelijk gestolen) token --
        // in alle gevallen het cookie opruimen zodat er niet steeds opnieuw een
        // vergeefse database-lookup gebeurt.
        clearRememberMeToken();
        return;
    }

    $user = queryOne("SELECT * FROM users WHERE id = ? AND active = 1", [$token['user_id']]);
    if (!$user) {
        execute("DELETE FROM remember_tokens WHERE id = ?", [$token['id']]);
        clearRememberMeToken();
        return;
    }

    startUserSession($user);
    execute("UPDATE users SET last_login = NOW() WHERE id = ?", [$user['id']]);

    // Rotatie: dit ene token direct vervangen door een nieuw token/cookie, zodat
    // eenzelfde cookiewaarde niet blijvend herbruikbaar is.
    execute("DELETE FROM remember_tokens WHERE id = ?", [$token['id']]);
    issueRememberMeToken((int)$user['id']);
}

function generateCsrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(string $token): bool {
    return !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function getCurrentUsername(): string { return $_SESSION['username'] ?? ''; }
function getCurrentUserId(): int { return (int)($_SESSION['user_id'] ?? 0); }
function getCurrentUserRole(): string { return $_SESSION['role'] ?? 'visitor'; }

// Locatie functies voor multi-locatie ondersteuning
function getLocationId(): int {
    return (int)($_SESSION['location_id'] ?? 0);
}

function setLocationId(int $id): void {
    $_SESSION['location_id'] = $id;
}

function getUserLocations(): array {
    if (!isLoggedIn()) return [];
    if (getRole() === 'superadmin') {
        return query("SELECT l.*, o.name as org_name
                      FROM locations l
                      JOIN organisations o ON l.organisation_id = o.id
                      WHERE l.active = 1 ORDER BY o.name, l.name");
    }
    return query("SELECT l.*, o.name as org_name,
                         ul.can_view, ul.can_edit
                  FROM locations l
                  JOIN organisations o ON l.organisation_id = o.id
                  JOIN user_locations ul ON ul.location_id = l.id
                  WHERE ul.user_id = ? AND l.active = 1
                    AND (ul.can_view = 1 OR ul.can_edit = 1)
                  ORDER BY o.name, l.name", [getUserId()]);
}

function canEditLocation(int $locationId = 0): bool {
    if (getRole() === 'superadmin') return true;
    if ($locationId === 0) $locationId = getLocationId();
    $result = queryOne(
        "SELECT can_edit FROM user_locations
         WHERE user_id = ? AND location_id = ?",
        [getUserId(), $locationId]
    );
    return $result && (int)$result['can_edit'] === 1;
}

/** May the user see this location? Always give a real location id (0 = no). */
function canViewLocation(int $locationId): bool {
    if (getRole() === 'superadmin') return true;
    if ($locationId <= 0) return false;
    return queryOne(
        "SELECT 1 AS ok FROM user_locations ul JOIN locations l ON l.id = ul.location_id
         WHERE ul.user_id = ? AND ul.location_id = ? AND l.active = 1
           AND (ul.can_view = 1 OR ul.can_edit = 1)",
        [getUserId(), $locationId]
    ) !== null;
}

/**
 * Asset access always follows the location of the ASSET, never the location that
 * happens to be selected in the header. Every page that receives an asset id from
 * the browser must go through one of these functions.
 */
function canViewAsset(?array $asset): bool {
    return $asset !== null && canViewLocation((int)($asset['location_id'] ?? 0));
}

function canEditAsset(?array $asset): bool {
    if ($asset === null) return false;
    $locationId = (int)($asset['location_id'] ?? 0);
    if (getRole() === 'superadmin') return true;
    return $locationId > 0 && canEditLocation($locationId);
}

/** @return int[] the given asset ids the user may view (or edit), without duplicates */
function filterAssetIds(array $ids, bool $forEdit = false): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($id) => $id > 0)));
    if (!$ids) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $rows  = query("SELECT id, location_id FROM assets WHERE id IN ($marks)", $ids);
    $allowed = [];
    $byLocation = [];
    foreach ($rows as $row) {
        $loc = (int)$row['location_id'];
        $byLocation[$loc] ??= $forEdit ? canEditAsset($row) : canViewAsset($row);
        if ($byLocation[$loc]) $allowed[(int)$row['id']] = true;
    }
    return array_values(array_filter($ids, fn($id) => isset($allowed[$id])));
}

function denyAccess(string $message = 'U heeft geen toegang tot deze locatie.'): void {
    http_response_code(403);
    die('<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
        <div style="font-family:sans-serif;padding:40px;text-align:center;">
        <h2 style="color:#dc2626;">Geen toegang</h2>
        <p>' . htmlspecialchars($message) . '</p>
        <a href="' . BASE_URL . '/dashboard.php">Terug naar dashboard</a>
    </div>');
}

/** Roles the current user may give to others, and whose accounts may be managed. */
function manageableRoles(): array {
    return match (getRole()) {
        'superadmin' => ['superadmin', 'admin', 'user', 'visitor'],
        'admin'      => ['admin', 'user', 'visitor'],
        default      => ['user', 'visitor'],
    };
}

/**
 * May the current user manage this account (edit, new password, (de)activate)?
 * Whoever can set a password can log in as that person, so the manager needs at
 * least the same rights on EVERY location of the account. Otherwise only a superadmin.
 */
function canManageUser(?array $user): bool {
    if ($user === null || !in_array($user['role'], manageableRoles(), true)) return false;
    if (getRole() === 'superadmin' || (int)$user['id'] === getUserId()) return true;
    return queryOne(
        "SELECT 1 AS missing FROM user_locations t
         LEFT JOIN user_locations m ON m.location_id = t.location_id AND m.user_id = ?
         WHERE t.user_id = ? AND (t.can_view = 1 OR t.can_edit = 1)
           AND (m.id IS NULL OR m.can_edit < t.can_edit OR (m.can_view = 0 AND m.can_edit = 0))
         LIMIT 1",
        [getUserId(), (int)$user['id']]
    ) === null;
}

function requireLocation(): void {
    if (getRole() !== 'superadmin' && !getLocationId()) {
        header('Location: ' . BASE_URL . '/select_location.php');
        exit;
    }
}