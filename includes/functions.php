<?php
require_once __DIR__ . '/import.php';
/**
 * General utility functions
 * AssetTrack - IT Asset Management System
 */

require_once __DIR__ . '/db.php';

// ─── Validatie ────────────────────────────────────────────────────────────────

function sanitize(string $data): string {
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

function isValidEmail(string $email): bool {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Makes a stored link safe to put in an href. Only http(s) is allowed; an address
 * without a scheme ("www.dell.com") gets https://. Anything else, such as
 * "javascript:...", returns '' and must not be rendered as a link.
 */
function safeUrl(?string $url): string {
    $url = trim((string)$url);
    if ($url === '' || preg_match('/[\x00-\x20]/', $url)) return '';
    if (preg_match('#^https?://#i', $url)) return $url;
    if (preg_match('#^[a-z0-9-]+(\.[a-z0-9-]+)+([/?\#:].*)?$#i', $url)) return 'https://' . $url;
    return '';
}

function isValidIP(string $ip): bool {
    return filter_var($ip, FILTER_VALIDATE_IP) !== false;
}

function isValidMAC(string $mac): bool {
    // Accepteert met dubbele punt (aa:bb:...), met streepje (aa-bb-...) én
    // helemaal zonder scheidingsteken (aabbccddeeff) -- dat laatste stond al
    // in de handleiding als toegestaan, maar werd hier voorheen afgewezen.
    return preg_match('/^([0-9A-Fa-f]{2}[:-]){5}([0-9A-Fa-f]{2})$/', $mac) === 1
        || preg_match('/^[0-9A-Fa-f]{12}$/', $mac) === 1;
}

// Normaliseert een geldig MAC-adres (met of zonder scheidingstekens) naar het
// vaste weergaveformaat AA:BB:CC:DD:EE:FF, zodat opgeslagen adressen er altijd
// hetzelfde uitzien, ongeacht hoe ze zijn aangeleverd (import, handmatig, met
// streepjes, etc.). Geeft de input ongewijzigd terug als deze geen geldig MAC-
// adres is (roep dus altijd eerst isValidMAC() aan om dat te controleren).
function normalizeMAC(string $mac): string {
    if (!isValidMAC($mac)) return $mac;
    $hex = strtoupper(str_replace([':', '-'], '', $mac));
    return implode(':', str_split($hex, 2));
}

// ─── Datum functies ───────────────────────────────────────────────────────────

function formatDate(?string $date, string $format = 'd-m-Y'): string {
    if (!$date || $date === '0000-00-00') return '';
    $d = DateTime::createFromFormat('Y-m-d', substr($date, 0, 10));
    if (!$d) return '';
    $year = (int)$d->format('Y');
    if ($year < 1970 || $year > 2100) return ''; // onrealistisch jaar negeren
    return $d->format($format);
}

function formatDateTime(?string $datetime, string $format = 'd-m-Y H:i'): string {
    if (!$datetime || $datetime === '0000-00-00 00:00:00') return '';
    $timestamp = strtotime($datetime);
    if (!$timestamp || $timestamp < 0) return '';
    $year = (int)date('Y', $timestamp);
    if ($year < 1970 || $year > 2100) return '';
    return date($format, $timestamp);
}

function calculateAge(?string $date): ?float {
    if (!$date || $date === '0000-00-00') return null;
    $d = DateTime::createFromFormat('Y-m-d', substr($date, 0, 10));
    if (!$d) return null;
    $year = (int)$d->format('Y');
    if ($year < 1970 || $year > 2100) return null; // ongeldige datum
    $i = (new DateTime())->diff($d);
    $age = round($i->y + ($i->m / 12) + ($i->d / 365.25), 1);
    if ($age < 0 || $age > 50) return null; // onrealistisch
    return $age;
}

function isDateInPast(?string $date): bool {
    if (!$date) return false;
    return strtotime($date) < time();
}

function isDateWithinMonths(?string $date, int $months = 6): bool {
    if (!$date) return false;
    $check = strtotime($date);
    return $check >= time() && $check <= strtotime("+$months months");
}

// ─── Keuzelijsten ─────────────────────────────────────────────────────────────

function getAssetStatuses(): array {
    return [
        'In gebruik'     => 'In gebruik',
        'Beschikbaar'    => 'Beschikbaar',
        'In reparatie'   => 'In reparatie',
        'Buiten gebruik' => 'Buiten gebruik',
        'Afgevoerd'      => 'Afgevoerd',
    ];
}

/**
 * Validates one value for a bulk update, before it reaches the database.
 * @return array{0: mixed, 1: ?string} [value to store, error message or null]
 */
function validateBulkValue(string $field, string $label, string $type, string $raw): array {
    $raw = trim($raw);
    if ($field === 'status') {
        return array_key_exists($raw, getAssetStatuses()) ? [$raw, null] : [null, 'Kies een geldige status.'];
    }
    if ($type === 'select_bool') {
        return in_array($raw, ['0', '1'], true) ? [(int)$raw, null] : [null, "Kies Ja of Nee bij '$label'."];
    }
    if ($raw === '') return [null, null];

    if ($type === 'date') {
        foreach (['Y-m-d', 'd-m-Y'] as $format) {
            $date = DateTime::createFromFormat('!' . $format, $raw);
            if ($date && $date->format($format) === $raw && (int)$date->format('Y') >= 1900) {
                return [$date->format('Y-m-d'), null];
            }
        }
        return [null, "'$raw' is geen geldige datum voor '$label'."];
    }
    if ($type === 'number') {
        return ctype_digit($raw) && (int)$raw <= 1000
            ? [(int)$raw, null] : [null, "'$raw' is geen geldig getal voor '$label'."];
    }
    if ($field === 'mac_address') {
        return isValidMAC($raw) ? [normalizeMAC($raw), null] : [null, "'$raw' is geen geldig MAC-adres."];
    }
    if (in_array($field, ['lan_ip_address', 'management_ip'], true)) {
        return isValidIP($raw) ? [$raw, null] : [null, "'$raw' is geen geldig IP-adres."];
    }
    return [$raw, null];
}

function getUserRoles(): array {
    return [
        'superadmin' => 'Superadmin',
        'admin'      => 'Admin',
        'user'       => 'Gebruiker',
        'visitor'    => 'Bezoeker',
    ];
}

function getBrands(): array {
    return query("SELECT name FROM brands WHERE active = 1 ORDER BY use_count DESC, name ASC");
}

function getAssetTypes(): array {
    return query("SELECT name FROM asset_types WHERE active = 1 ORDER BY name");
}

function registerBrandUsage(string $brand): void {
    if (empty($brand)) return;
    $existing = queryOne("SELECT id FROM brands WHERE name = ?", [$brand]);
    if ($existing) {
        execute("UPDATE brands SET use_count = use_count + 1 WHERE name = ?", [$brand]);
    } else {
        execute("INSERT INTO brands (name, active, use_count) VALUES (?, 1, 1)", [$brand]);
    }
}

function getRooms(): array {
    $locationId = getLocationId();
    $sql = "SELECT id, name, location_desc FROM rooms WHERE active = 1";
    if (getRole() !== 'superadmin' && $locationId) {
        $sql .= " AND location_id = " . (int)$locationId;
    }
    $sql .= " ORDER BY name";
    return query($sql);
}

function getRoomsByLocation(int $locationId): array {
    if (!$locationId) return getRooms();
    return query("SELECT id, name, location_desc FROM rooms WHERE active = 1 AND location_id = ? ORDER BY name", [$locationId]);
}

/** Room names for a filter: the defined rooms plus names that assets really use. */
function getRoomNamesInUse(array $locationIds): array {
    $locationIds = array_values(array_unique(array_map('intval', $locationIds)));
    if (!$locationIds) return [];
    $marks = implode(',', array_fill(0, count($locationIds), '?'));
    return array_column(query(
        "SELECT name FROM rooms WHERE active = 1 AND location_id IN ($marks)
         UNION SELECT room FROM assets WHERE location_id IN ($marks) AND room IS NOT NULL AND room <> ''
         ORDER BY 1", array_merge($locationIds, $locationIds)), 'name');
}

/** Checked logo upload: the real image type decides the extension. SVG can hold scripts, so not allowed. */
function checkedLogoExtension(array $file, int $maxBytes = 2097152): array {
    if ($file['size'] > $maxBytes) return [null, 'Het logo mag maximaal 2 MB zijn.'];
    $type = @getimagesize($file['tmp_name'])[2] ?? null;
    $ext  = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'][$type] ?? null;
    return $ext ? [$ext, null] : [null, 'Dit logo kan niet worden gebruikt. Kies een jpg, png, gif of webp.'];
}

// ─── Asset nummer ─────────────────────────────────────────────────────────────

function generateAssetNumber(): string {
    $result = queryOne("SELECT asset_number FROM assets WHERE asset_number LIKE 'AT-%' ORDER BY CAST(SUBSTRING(asset_number, 4) AS UNSIGNED) DESC LIMIT 1");
    $next = $result ? (int)substr($result['asset_number'], 3) + 1 : 1;
    return 'AT-' . str_pad($next, 5, '0', STR_PAD_LEFT);
}

// ─── Asset CRUD ───────────────────────────────────────────────────────────────

function getAssetById(int $id): ?array {
    return queryOne("SELECT a.*, l.name as location_name, o.name as org_name
                     FROM assets a
                     LEFT JOIN locations l ON a.location_id = l.id
                     LEFT JOIN organisations o ON l.organisation_id = o.id
                     WHERE a.id = ?", [$id]);
}

function createAsset(array $data): int {
    $allowedFields = [
        'asset_number', 'location_id', 'room', 'brand', 'model', 'type',
        'serial_number', 'status', 'assigned_to', 'installed_date',
        'purchase_date', 'warranty_end_date', 'depreciation_years',
        'autoupdate_expiry', 'replacement_due_date', 'advised_replacement_date', 'mac_address',
        'lan_ip_address', 'management_ip', 'most_recent_user', 'notes',
        'touchscreen_monitor_type', 'monitor_count', 'monitor_serial',
        'in_repair_since', 'out_of_service_since', 'ram', 'cpu',
        'operating_system', 'business_critical', 'phone_number',
        'access_point_number', 'manufacturer_url', 'created_by',
    ];

    $fields       = [];
    $placeholders = [];
    $params       = [];

    foreach ($allowedFields as $field) {
        if (array_key_exists($field, $data)) {
            $fields[]       = $field;
            $placeholders[] = '?';
            $params[]       = $data[$field] === '' ? null : $data[$field];
        }
    }

    if (!in_array('asset_number', $fields)) {
        $fields[]       = 'asset_number';
        $placeholders[] = '?';
        $params[]       = generateAssetNumber();
    }

    if (!in_array('created_by', $fields)) {
        $fields[]       = 'created_by';
        $placeholders[] = '?';
        $params[]       = getUserId();
    }

    execute(
        "INSERT INTO assets (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")",
        $params
    );

    return (int)lastInsertId();
}

function updateAsset(int $id, array $data): bool {
    $allowedFields = [
        'location_id', 'room', 'brand', 'model', 'type', 'serial_number', 'status',
        'assigned_to', 'installed_date', 'purchase_date', 'warranty_end_date',
        'depreciation_years', 'autoupdate_expiry', 'replacement_due_date', 'advised_replacement_date',
        'mac_address', 'lan_ip_address', 'management_ip', 'most_recent_user',
        'notes', 'touchscreen_monitor_type', 'monitor_count', 'monitor_serial',
        'in_repair_since', 'out_of_service_since', 'ram', 'cpu',
        'operating_system', 'business_critical', 'phone_number',
        'access_point_number', 'manufacturer_url',
    ];

    $fields = [];
    $params = [];

    foreach ($allowedFields as $field) {
        if (array_key_exists($field, $data)) {
            $fields[] = "$field = ?";
            $params[] = $data[$field] === '' ? null : $data[$field];
        }
    }

    if (empty($fields)) return false;

    $params[] = $id;
    return execute("UPDATE assets SET " . implode(', ', $fields) . " WHERE id = ?", $params) > 0;
}

/** Deletes an asset including its photo files. */
function deleteAsset(int $id): bool {
    $images = getAssetImages($id);
    if (execute("DELETE FROM assets WHERE id = ?", [$id]) < 1) return false;
    // The image rows are removed by the foreign key; the files are ours to clean up.
    foreach ($images as $image) {
        $file = __DIR__ . '/../assets/uploads/asset_images/' . basename($image['filename']);
        if (is_file($file)) @unlink($file);
    }
    return true;
}

/** Replacement date of an asset (alias a) in SQL; same rule as calculateAssetFields(). */
const REPLACEMENT_DATE_SQL = "COALESCE(a.replacement_due_date, DATE_ADD(a.purchase_date, INTERVAL a.depreciation_years YEAR))";

function calculateAssetFields(array $asset): array {
    if (!empty($asset['purchase_date'])) {
        $asset['age_years'] = calculateAge($asset['purchase_date']);
    } else {
        $asset['age_years'] = null;
    }

    // Een handmatig ingevulde vervangingsdatum gaat voor aankoopdatum + afschrijvingstermijn.
    // Zelfde regel in SQL: REPLACEMENT_DATE_SQL.
    if (!empty($asset['replacement_due_date'])) {
        // niets te berekenen
    } elseif (!empty($asset['purchase_date']) && !empty($asset['depreciation_years'])) {
        $d = new DateTime($asset['purchase_date']);
        $d->add(new DateInterval('P' . (int)$asset['depreciation_years'] . 'Y'));
        $asset['replacement_due_date'] = $d->format('Y-m-d');
    } else {
        $asset['replacement_due_date'] = null;
    }

    if (empty($asset['advised_replacement_date'])) {
        $asset['advised_replacement_date'] = $asset['replacement_due_date'];
    }

    return $asset;
}

/**
 * Get images for an asset
 * @param int $assetId
 * @return array
 */
function getAssetImages(int $assetId): array {
    return query(
        "SELECT * FROM asset_images WHERE asset_id = ? ORDER BY sort_order ASC, id ASC",
        [$assetId]
    );
}

/**
 * Get main image for an asset
 * @param int $assetId
 * @return array|null
 */
function getAssetMainImage(int $assetId): ?array {
    return queryOne(
        "SELECT * FROM asset_images WHERE asset_id = ? ORDER BY sort_order ASC, id ASC LIMIT 1",
        [$assetId]
    );
}

/**
 * Delete an asset image
 * @param int $imageId
 * @param int $assetId
 * @return bool
 */
function deleteAssetImage(int $imageId, int $assetId): bool {
    $image = queryOne("SELECT * FROM asset_images WHERE id = ? AND asset_id = ?", [$imageId, $assetId]);
    if (!$image) {
        return false;
    }

    $filePath = __DIR__ . '/../assets/uploads/asset_images/' . $image['filename'];
    if (file_exists($filePath)) {
        unlink($filePath);
    }

    execute("DELETE FROM asset_images WHERE id = ?", [$imageId]);
    return true;
}

// ─── Afbeeldingen verkleinen/comprimeren ──────────────────────────────────────

// Langste zijde in pixels na verkleinen. 1600px is ruim voldoende om details op een
// asset-foto (typeplaatje, serienummer) nog goed leesbaar te houden.
if (!defined('ASSET_IMAGE_MAX_DIMENSION')) {
    define('ASSET_IMAGE_MAX_DIMENSION', 1600);
}
// JPEG kwaliteit 0-100. 80 geeft een goede balans tussen bestandsgrootte en kwaliteit.
if (!defined('ASSET_IMAGE_JPEG_QUALITY')) {
    define('ASSET_IMAGE_JPEG_QUALITY', 80);
}

/**
 * Verkleint en comprimeert een geüploade afbeelding en slaat die op als JPEG.
 * Dit voorkomt dat foto's rechtstreeks van een telefooncamera (vaak 3-10MB) de
 * webruimte snel vullen, terwijl de foto functioneel scherp genoeg blijft.
 *
 * - Ondersteunt JPEG, PNG, GIF en WEBP als bron; de output is altijd JPEG.
 * - Corrigeert de EXIF-rotatie van mobiele foto's zodat ze rechtop blijven staan.
 * - Vergroot een afbeelding nooit, alleen verkleinen indien nodig.
 *
 * @param string $sourcePath   Pad naar het (tijdelijke) geüploade bestand
 * @param string $destPath     Doelpad (.jpg) voor het gecomprimeerde resultaat
 * @param int    $maxDimension Maximale breedte/hoogte in pixels
 * @param int    $quality      JPEG kwaliteit 0-100
 * @return bool true bij succes
 */
function compressUploadedImage(
    string $sourcePath,
    string $destPath,
    int $maxDimension = ASSET_IMAGE_MAX_DIMENSION,
    int $quality = ASSET_IMAGE_JPEG_QUALITY
): bool {
    if (!extension_loaded('gd')) {
        return false;
    }

    $info = @getimagesize($sourcePath);
    if ($info === false) {
        return false;
    }
    [$width, $height, $type] = $info;

    if ($width <= 0 || $height <= 0) {
        return false;
    }

    // Bescherm tegen extreem grote camerafoto's die te veel geheugen zouden vragen
    $megapixels = ($width * $height) / 1_000_000;
    if ($megapixels > 40) {
        return false;
    }

    // Geef GD wat extra geheugen als de host dat toestaat (nooit verlagen)
    $currentLimit = ini_get('memory_limit');
    if ($currentLimit !== '-1' && (int)$currentLimit < 256) {
        @ini_set('memory_limit', '256M');
    }

    $source = match ($type) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($sourcePath),
        IMAGETYPE_PNG  => @imagecreatefrompng($sourcePath),
        IMAGETYPE_GIF  => @imagecreatefromgif($sourcePath),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourcePath) : false,
        default        => false,
    };

    if (!$source) {
        return false;
    }

    // EXIF-rotatie corrigeren (alleen relevant voor JPEG, alleen als exif-extensie beschikbaar is)
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($sourcePath);
        $orientation = (int)($exif['Orientation'] ?? 0);
        if (in_array($orientation, [3, 6, 8], true)) {
            $angle = match ($orientation) {
                3 => 180,
                6 => -90,
                8 => 90,
            };
            $rotated = imagerotate($source, $angle, 0);
            if ($rotated !== false) {
                $source = $rotated;
            }
        }
    }

    $width = imagesx($source);
    $height = imagesy($source);

    // Alleen verkleinen, nooit vergroten
    if ($width > $maxDimension || $height > $maxDimension) {
        $ratio = min($maxDimension / $width, $maxDimension / $height);
        $newWidth = max(1, (int)round($width * $ratio));
        $newHeight = max(1, (int)round($height * $ratio));
    } else {
        $newWidth = $width;
        $newHeight = $height;
    }

    $resized = imagecreatetruecolor($newWidth, $newHeight);
    // Witte achtergrond i.p.v. zwart bij een bron met transparantie (PNG/GIF/WEBP)
    $white = imagecolorallocate($resized, 255, 255, 255);
    imagefill($resized, 0, 0, $white);
    imagealphablending($resized, true);

    imagecopyresampled($resized, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

    $ok = imagejpeg($resized, $destPath, $quality);

    return $ok;
}

// Bouwt de publieke URL voor een profielfoto, of null als er geen is. Centraal
// gehouden zodat header.php en modules/users/profile.php dezelfde opbouw
// gebruiken (map: assets/uploads/user_avatars/).
function getUserAvatarUrl(?string $filename): ?string {
    if (empty($filename)) {
        return null;
    }
    return BASE_URL . '/assets/uploads/user_avatars/' . rawurlencode($filename);
}

// Valideert één CSV rij zonder te importeren
/** @param array|null $existing the asset that this row updates, or null for a new asset */
function validateAssetRow(array $data, int $locationId, ?array $existing = null): array {
    $errors   = [];
    $warnings = [];

    // Datums: DD-MM-JJJJ, D/M/JJJJ of JJJJ-MM-DD. Onleesbaar = leeg laten en melden.
    foreach (['purchase_date', 'warranty_end_date', 'installed_date', 'replacement_due_date', 'advised_replacement_date',
              'autoupdate_expiry', 'in_repair_since', 'out_of_service_since'] as $dateField) {
        if (!array_key_exists($dateField, $data)) continue;
        $raw = trim((string)$data[$dateField]);
        $data[$dateField] = $raw === '' ? null : parseImportDate($raw);
        if ($raw !== '' && $data[$dateField] === null) {
            $warnings[] = IMPORT_FIELDS[$dateField] . ": '$raw' is geen geldige datum (overgeslagen). Gebruik DD-MM-JJJJ.";
        }
    }

    // Ja/Nee en getallen
    if (array_key_exists('business_critical', $data)) {
        $raw = (string)$data['business_critical'];
        $data['business_critical'] = parseImportBool($raw);
        if ($data['business_critical'] === null) {
            $warnings[] = "Bedrijfskritisch: '$raw' is geen Ja of Nee, wordt 'Nee'.";
            $data['business_critical'] = 0;
        }
    }
    foreach (['depreciation_years', 'monitor_count'] as $numberField) {
        if (!array_key_exists($numberField, $data)) continue;
        $raw = trim((string)$data[$numberField]);
        if ($raw === '') { $data[$numberField] = null; continue; }
        $data[$numberField] = preg_match('/^(\d{1,3})(\s*(jaar|jr))?$/i', $raw, $m) ? (int)$m[1] : null;
        if ($data[$numberField] === null) {
            $warnings[] = IMPORT_FIELDS[$numberField] . ": '$raw' is geen geldig getal (overgeslagen).";
        }
    }

    // Valideer asset_number uniciteit
    if ($existing) {
        unset($data['asset_number']);
    } elseif (!empty($data['asset_number'])) {
        $existing = queryOne("SELECT id FROM assets WHERE asset_number = ?", [$data['asset_number']]);
        if ($existing) $errors[] = "Assetnummer bestaat al: " . $data['asset_number'];
    } else {
        // Leeg veld helemaal verwijderen, anders zet createAsset() hier NULL in
        // plaats van automatisch een nummer te genereren (asset_number is NOT NULL).
        if (array_key_exists('asset_number', $data)) $warnings[] = "Assetnummer is leeg, wordt auto-gegenereerd";
        unset($data['asset_number']);
    }

    // Valideer serienummer uniciteit (tegen reeds bestaande assets in de database)
    if (!$existing && !empty($data['serial_number'])) {
        $existingSerial = queryOne(
            "SELECT id, asset_number FROM assets WHERE serial_number = ?",
            [$data['serial_number']]
        );
        if ($existingSerial) {
            $errors[] = "Serienummer '" . $data['serial_number'] . "' bestaat al bij asset "
                . $existingSerial['asset_number'] . '.';
        }
    }

    if (!$existing && empty($data['brand']))  $warnings[] = 'Merk is leeg, wordt leeg gelaten.';
    if (!$existing && empty($data['model']))  $warnings[] = 'Model is leeg, wordt leeg gelaten.';

    // Ruimte: haal schone naam op (strip " | Locatie" suffix uit CSV)
    // CSV formaat: "Lokaal 3 | Noordvleugel" → schone naam = "Lokaal 3"
    if (!empty($data['room'])) {
        $roomVal   = trim($data['room']);
        $locId     = $locationId;
        // Strip alles na " | " — dat is de locatienaam toegevoegd door de export
        $cleanName = strpos($roomVal, '|') !== false
            ? trim(explode('|', $roomVal)[0])
            : $roomVal;

        // Zoek of ruimte al bestaat in deze locatie
        $existing = queryOne(
            "SELECT name FROM rooms WHERE location_id = ? AND name = ? AND active = 1",
            [$locId, $cleanName]
        );

        if ($existing) {
            // Ruimte bestaat al — gebruik die naam
            $data['room'] = $existing['name'];
        } else {
            // Ruimte bestaat nog niet → pas aanmaken bij het echte importeren (importAssetFromRow)
            $data['room'] = $cleanName;
            $warnings[] = "Ruimte '$cleanName' bestaat nog niet en wordt bij het importeren aangemaakt.";
        }
    }

    // Valideer en normaliseer status
    $validStatuses = ['In gebruik', 'Beschikbaar', 'In reparatie', 'Buiten gebruik', 'Afgevoerd'];
    if (!empty($data['status'])) {
        if (!in_array($data['status'], $validStatuses)) {
            // Gedeeltelijke match poging
            $statusLower = strtolower($data['status']);
            $mapped = null;
            if (str_contains($statusLower, 'reparatie') || str_contains($statusLower, 'repair')) $mapped = 'In reparatie';
            elseif (str_contains($statusLower, 'gebruik') && !str_contains($statusLower, 'buiten')) $mapped = 'In gebruik';
            elseif (str_contains($statusLower, 'buiten') || str_contains($statusLower, 'vervang') || str_contains($statusLower, 'afgeschrev')) $mapped = 'Buiten gebruik';
            elseif (str_contains($statusLower, 'afgevoerd') || str_contains($statusLower, 'afvoer')) $mapped = 'Afgevoerd';
            elseif (str_contains($statusLower, 'beschikbaar') || str_contains($statusLower, 'vrij')) $mapped = 'Beschikbaar';

            if ($mapped) {
                $warnings[] = "Status '{$data['status']}' herkend als '$mapped'.";
                $data['status'] = $mapped;
            } elseif ($existing) {
                $warnings[] = "Onbekende status '{$data['status']}' (overgeslagen).";
                unset($data['status']);
            } else {
                $warnings[] = "Onbekende status '{$data['status']}', wordt 'Beschikbaar'.";
                $data['status'] = 'Beschikbaar';
            }
        }
    } elseif (!$existing) {
        $data['status'] = 'Beschikbaar';
    }

    // Valideer MAC adres (met of zonder scheidingstekens toegestaan, zie isValidMAC()) --
    // wordt bij een geldig adres genormaliseerd naar AA:BB:CC:DD:EE:FF.
    if (!empty($data['mac_address'])) {
        if (!isValidMAC($data['mac_address'])) {
            $warnings[] = "Ongeldig MAC adres: " . $data['mac_address'];
            $data['mac_address'] = '';
        } else {
            $data['mac_address'] = normalizeMAC($data['mac_address']);
        }
    }

    // Valideer IP adressen
    if (!empty($data['lan_ip_address']) && !isValidIP($data['lan_ip_address'])) {
        $warnings[] = "Ongeldig LAN IP: " . $data['lan_ip_address'];
        $data['lan_ip_address'] = '';
    }
    if (!empty($data['management_ip']) && !isValidIP($data['management_ip'])) {
        $warnings[] = "Ongeldig Management IP: " . $data['management_ip'];
        $data['management_ip'] = '';
    }

    return ['valid' => empty($errors), 'errors' => $errors, 'warnings' => $warnings, 'data' => $data];
}


// Importeert één rij (alleen aanroepen na validateAssetRow)
function ensureRoomExists(int $locationId, string $name): void {
    if (!queryOne("SELECT id FROM rooms WHERE location_id = ? AND name = ? AND active = 1", [$locationId, $name])) {
        execute("INSERT INTO rooms (location_id, name, active) VALUES (?, ?, 1)", [$locationId, $name]);
    }
}

function importAssetFromRow(array $data, int $locationId): array {
    $data['location_id'] = $locationId;
    if (empty($data['status'])) $data['status'] = 'Beschikbaar';
    try {
        $assetId = createAsset($data);
        if (!empty($data['brand'])) registerBrandUsage($data['brand']);
        if (!empty($data['room'])) ensureRoomExists($locationId, $data['room']);
        logAudit('IMPORT', 'assets', $assetId, null, $data);
        return ['success' => true, 'id' => $assetId];
    } catch (Exception $e) {
        return ['success' => false, 'errors' => [$e->getMessage()]];
    }
}


// ─── Zoeken ───────────────────────────────────────────────────────────────────

function searchAssets(string $query = '', array $filters = [], int $limit = 50, int $offset = 0, ?array $locationIds = null): array {
    $where  = [];
    $params = [];

    if ($locationIds !== null) {
        // Expliciete set toegestane locaties (bijv. cross-locatie zoeken voor
        // een superadmin/multi-locatie-gebruiker) - overschrijft de normale
        // sessie-locatie-scoping hieronder.
        if (!empty($locationIds)) {
            $placeholders = implode(',', array_fill(0, count($locationIds), '?'));
            $where[]      = "a.location_id IN ($placeholders)";
            $params       = array_merge($params, $locationIds);
        } else {
            $where[] = "1=0";
        }
    } else {
        $locationId = getLocationId();
        if ($locationId) {
            $where[]  = "a.location_id = ?";
            $params[] = $locationId;
        }
    }

    if (!empty($query)) {
        // Op verzoek van Ton doorzoekt de zoekbalk niet meer alleen
        // assetnummer/merk/model/serienummer/gebruiker, maar zo veel
        // mogelijk velden van een asset (o.a. telefoonnummer, ruimte en
        // aankoopdatum) zodat je met één zoekterm bijna alles kunt
        // terugvinden. Datumvelden staan bij MySQL/MariaDB als DATE
        // opgeslagen, maar een LIKE-vergelijking zet die automatisch om
        // naar tekst (bijv. "2023-09-15"), dus zoeken op (een deel van)
        // een datum of jaartal werkt hierdoor ook gewoon mee.
        $searchableColumns = [
            'a.asset_number', 'a.brand', 'a.model', 'a.type', 'a.serial_number',
            'a.assigned_to', 'a.room', 'a.most_recent_user', 'a.status',
            'a.mac_address', 'a.lan_ip_address', 'a.management_ip',
            'a.phone_number', 'a.access_point_number', 'a.manufacturer_url',
            'a.notes', 'a.operating_system', 'a.cpu', 'a.ram',
            'a.monitor_serial', 'a.touchscreen_monitor_type',
            'a.purchase_date', 'a.installed_date', 'a.warranty_end_date',
            'a.replacement_due_date', 'a.advised_replacement_date',
            'a.autoupdate_expiry', 'a.in_repair_since', 'a.out_of_service_since',
        ];
        $where[]  = '(' . implode(' OR ', array_map(fn($col) => "$col LIKE ?", $searchableColumns)) . ')';
        $term     = "%$query%";
        $params   = array_merge($params, array_fill(0, count($searchableColumns), $term));
    }

    if (!empty($filters['status'])) { $where[] = "a.status = ?"; $params[] = $filters['status']; }
    if (!empty($filters['type']))   { $where[] = "a.type = ?";   $params[] = $filters['type']; }
    if (!empty($filters['room']))   { $where[] = "a.room = ?";   $params[] = $filters['room']; }

    $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $params[] = $limit;
    $params[] = $offset;

    return query("SELECT a.*, l.name as location_name, o.name as org_name
                  FROM assets a
                  LEFT JOIN locations l ON a.location_id = l.id
                  LEFT JOIN organisations o ON l.organisation_id = o.id
                  $whereClause GROUP BY a.id ORDER BY a.asset_number LIMIT ? OFFSET ?", $params);
}

/**
 * Onthoudt de zoekterm/filters/pagina van het laatste bezoek aan het
 * assetoverzicht (modules/assets/index.php), zodat je na het bekijken of
 * bewerken van een asset via "← Terug" weer terugkomt op precies dezelfde
 * zoekresultaten in plaats van een leeg, gereset overzicht. Op verzoek van
 * Ton: "als je iets opgezocht hebt en het is niet wat je zocht ... is het
 * mogelijk dat je terugkeert naar de laatste zoekactie?"
 */
function rememberAssetsListState(string $queryString): void {
    $_SESSION['assets_list_query'] = $queryString;
}

/**
 * Geeft de URL naar het assetoverzicht met de laatst onthouden
 * zoekopdracht/filters/pagina (zie rememberAssetsListState()), of gewoon
 * het lege overzicht als er nog niets onthouden is. Let op: de teruggegeven
 * URL bevat de eerder ingevoerde zoekterm, dus altijd met htmlspecialchars()
 * uitvoeren in een href-attribuut.
 */
function getAssetsListUrl(): string {
    $queryString = $_SESSION['assets_list_query'] ?? '';
    return BASE_URL . '/modules/assets/' . ($queryString !== '' ? '?' . $queryString : '');
}

// ─── Dashboard ────────────────────────────────────────────────────────────────

function getDashboardStats(): array {
    $where  = '';
    $params = [];

    if (getRole() !== 'superadmin') {
        $locationId = getLocationId();
        if ($locationId) {
            $where    = " WHERE location_id = ?";
            $params[] = $locationId;
        }
    }

    $stats = [];
    $total = queryOne("SELECT COUNT(*) as total FROM assets" . $where, $params);
    $stats['total_assets'] = $total['total'] ?? 0;

    $statusStats = query("SELECT status, COUNT(*) as count FROM assets" . $where . " GROUP BY status", $params);
    $stats['assets_by_status'] = [];
    foreach ($statusStats as $s) {
        $stats['assets_by_status'][$s['status']] = $s['count'];
    }

    // Zelfde voorwaarden als de rapporten waar de tegels naartoe linken; afgevoerd telt niet mee.
    $and = ($where ?: ' WHERE 1=1') . " AND a.status <> 'Afgevoerd'";
    $r = queryOne("SELECT COUNT(*) as count FROM assets a$and AND " . REPLACEMENT_DATE_SQL
        . " BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 6 MONTH)", $params);
    $stats['due_for_replacement'] = $r['count'] ?? 0;

    $w = queryOne("SELECT COUNT(*) as count FROM assets a$and AND a.warranty_end_date < CURDATE()", $params);
    $stats['expired_warranties'] = $w['count'] ?? 0;

    return $stats;
}

function getRecentActivity(int $limit = 10): array {
    // Net als getDashboardStats() hierboven: een superadmin (geen vaste locatie)
    // ziet alles, een gewone gebruiker mag alleen activiteit zien die bij zijn
    // EIGEN locatie hoort. audit_log zelf heeft geen location_id-kolom (logt
    // generiek over meerdere tabellen), dus we koppelen hier specifiek aan de
    // assets-tabel om te bepalen bij welke locatie een wijziging hoort. Zonder
    // deze filter zag een gebruiker van locatie B ook wijzigingen die een
    // admin voor locatie A had doorgevoerd — een privacyprobleem, gemeld door
    // de gebruiker op 2026-09-08.
    if (getRole() !== 'superadmin') {
        $locationId = getLocationId();
        if (!$locationId) {
            return [];
        }
        return query(
            "SELECT al.*, u.username, a.id AS asset_id, a.asset_number, a.brand, a.model FROM audit_log al
             LEFT JOIN users u ON al.user_id = u.id
             INNER JOIN assets a ON al.table_name = 'assets' AND al.record_id = a.id
             WHERE a.location_id = ?
             ORDER BY al.created_at DESC LIMIT ?",
            [$locationId, $limit]
        );
    }
    return query("SELECT al.*, u.username, a.id AS asset_id, a.asset_number, a.brand, a.model FROM audit_log al
                  LEFT JOIN users u ON al.user_id = u.id
                  LEFT JOIN assets a ON al.table_name IN ('assets','asset_relations') AND al.record_id = a.id
                  ORDER BY al.created_at DESC LIMIT ?", [$limit]);
}

/** Readable description of an audit row: ['wijzigde', 'AT-00008 (HP ProBook)']. */
function describeActivity(array $row): array {
    $verbs = [
        'INSERT' => 'voegde toe:', 'IMPORT' => 'importeerde', 'UPDATE' => 'wijzigde', 'BULK_UPDATE' => 'wijzigde (bulk)',
        'DELETE' => 'verwijderde', 'COPY_FROM' => 'kopieerde velden naar', 'TEMPLATE_SYNC' => 'werkte bij vanuit een template:',
        'RELATE' => 'maakte een koppeling bij', 'UNRELATE' => 'verwijderde een koppeling bij',
        'ACTIVATE' => 'activeerde', 'DEACTIVATE' => 'deactiveerde', 'RENAME' => 'hernoemde',
        'CLOSE' => 'rondde af:', 'LOAN' => 'leende uit:', 'RETURN' => 'nam in:',
        'ISSUE' => 'meldde een defect aan', 'ISSUE_UPDATE' => 'werkte een melding bij van', 'ISSUE_DONE' => 'loste een melding op van', 'ISSUE_DELETE' => 'verwijderde een melding van',
        'REOPEN' => 'heropende',
    ];
    $data = (json_decode($row['new_values'] ?? '', true) ?: []) + (json_decode($row['old_values'] ?? '', true) ?: []);
    $table = $row['table_name'] ?? '';
    if (in_array($table, ['assets', 'asset_relations'], true)) {
        $number = $row['asset_number'] ?? $data['asset_number'] ?? ('asset ' . $row['record_id']);
        $name   = trim(($row['brand'] ?? $data['brand'] ?? '') . ' ' . ($row['model'] ?? $data['model'] ?? ''));
        $what   = $number . ($name !== '' ? " ($name)" : '');
    } elseif ($table === 'users') {
        $what = 'gebruiker ' . ($data['username'] ?? $row['record_id']);
    } elseif ($table === 'role_permissions') {
        $what = 'de rechten per rol';
    } elseif ($table === 'inventory_rounds') {
        $what = 'inventarisatie ' . ($data['name'] ?? $row['record_id']);
    } elseif ($table === 'service') {
        $what = 'de instellingen voor uitleen en meldingen';
    } elseif ($table === 'reminders') {
        $what = 'de e-mailherinneringen';
    } elseif ($table === 'rooms') {
        $what = 'ruimte ' . ($data['name'] ?? $row['record_id']);
    } else {
        $what = $table . ' ' . $row['record_id'];
    }
    return [$verbs[$row['action']] ?? $row['action'], $what];
}

// ─── Audit log ────────────────────────────────────────────────────────────────

function logAudit(string $action, string $tableName, int $recordId, ?array $oldValues = null, ?array $newValues = null): void {
    try {
        $userId = getUserId();
        $ip     = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        execute(
            "INSERT INTO audit_log (user_id, action, table_name, record_id, old_values, new_values, ip_address, created_at) VALUES (?,?,?,?,?,?,?,NOW())",
            [
                $userId,
                $action,
                $tableName,
                $recordId,
                $oldValues ? json_encode($oldValues) : null,
                $newValues ? json_encode($newValues) : null,
                $ip,
            ]
        );
    } catch (Exception $e) {
        error_log("Audit log fout: " . $e->getMessage());
    }
}

// Alias voor backwards compatibiliteit
function logActivity(string $action, string $table, int $recordId, ?array $oldValues = null, ?array $newValues = null): void {
    logAudit($action, $table, $recordId, $oldValues, $newValues);
}

// ─── Custom velden ────────────────────────────────────────────────────────────

function getActiveCustomFields(): array {
    return query("SELECT * FROM custom_fields WHERE active = 1 ORDER BY sort_order, id");
}

// Geeft [field_id => value] terug voor een asset
function getCustomFieldValues(int $assetId): array {
    $rows = query("SELECT field_id, value FROM custom_field_values WHERE asset_id = ?", [$assetId]);
    $out = [];
    foreach ($rows as $row) {
        $out[$row['field_id']] = $row['value'];
    }
    return $out;
}

// Geeft custom velden mét ingevulde waarde terug voor weergave (view.php)
function getCustomFieldValuesForDisplay(int $assetId): array {
    return query(
        "SELECT cf.id, cf.field_label, cf.field_type, cf.field_options, cfv.value
         FROM custom_fields cf
         LEFT JOIN custom_field_values cfv ON cfv.field_id = cf.id AND cfv.asset_id = ?
         WHERE cf.active = 1
         ORDER BY cf.sort_order, cf.id",
        [$assetId]
    );
}

// Slaat geposte custom-veldwaarden op ($posted = $_POST['custom'] ?? [], keys zijn field_id)
function saveCustomFieldValues(int $assetId, array $posted): void {
    $fields = getActiveCustomFields();
    foreach ($fields as $field) {
        $fid = (int)$field['id'];
        $raw = $posted[$fid] ?? null;

        if ($field['field_type'] === 'boolean') {
            $value = isset($posted[$fid]) ? '1' : '0';
        } else {
            $value = is_string($raw) ? trim($raw) : $raw;
        }

        if ($value === null || $value === '') {
            execute("DELETE FROM custom_field_values WHERE asset_id = ? AND field_id = ?", [$assetId, $fid]);
        } else {
            execute(
                "INSERT INTO custom_field_values (asset_id, field_id, value) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE value = ?",
                [$assetId, $fid, $value, $value]
            );
        }
    }
}

// Rendert één custom-veld input voor het toevoeg-/bewerkformulier
function renderCustomFieldInput(array $field, $value = null): void {
    $fid   = (int)$field['id'];
    $name  = "custom[$fid]";
    $id    = "custom_field_$fid";
    $label = htmlspecialchars($field['field_label']) . ($field['required'] ? ' *' : '');
    echo '<div class="form-group">';

    if ($field['field_type'] !== 'boolean') {
        echo '<label for="' . $id . '">' . $label . '</label>';
    }

    switch ($field['field_type']) {
        case 'boolean':
            echo '<div style="padding-top:6px;"><label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:normal;">';
            echo '<input type="checkbox" id="' . $id . '" name="' . $name . '" value="1" ' . ($value ? 'checked' : '') . '>';
            echo '<span>' . $label . '</span></label></div>';
            break;
        case 'textarea':
            echo '<textarea id="' . $id . '" name="' . $name . '" class="form-control" rows="3"' . ($field['required'] ? ' required' : '') . '>' . htmlspecialchars($value ?? '') . '</textarea>';
            break;
        case 'select':
            $options = $field['field_options'] ? (json_decode($field['field_options'], true) ?? []) : [];
            echo '<select id="' . $id . '" name="' . $name . '" class="form-control"' . ($field['required'] ? ' required' : '') . '>';
            echo '<option value="">- Kies -</option>';
            foreach ($options as $opt) {
                $sel = ((string)$value === (string)$opt) ? 'selected' : '';
                echo '<option value="' . htmlspecialchars($opt) . '" ' . $sel . '>' . htmlspecialchars($opt) . '</option>';
            }
            echo '</select>';
            break;
        case 'number':
            echo '<input type="number" id="' . $id . '" name="' . $name . '" class="form-control" value="' . htmlspecialchars($value ?? '') . '"' . ($field['required'] ? ' required' : '') . '>';
            break;
        case 'date':
            echo '<input type="date" id="' . $id . '" name="' . $name . '" class="form-control" value="' . htmlspecialchars($value ?? '') . '"' . ($field['required'] ? ' required' : '') . '>';
            break;
        case 'ip':
            echo '<input type="text" id="' . $id . '" name="' . $name . '" class="form-control" placeholder="192.168.1.100" value="' . htmlspecialchars($value ?? '') . '"' . ($field['required'] ? ' required' : '') . '>';
            break;
        case 'mac':
            echo '<input type="text" id="' . $id . '" name="' . $name . '" class="form-control" placeholder="00:11:22:33:44:55" value="' . htmlspecialchars($value ?? '') . '"' . ($field['required'] ? ' required' : '') . '>';
            break;
        case 'text':
        default:
            echo '<input type="text" id="' . $id . '" name="' . $name . '" class="form-control" value="' . htmlspecialchars($value ?? '') . '"' . ($field['required'] ? ' required' : '') . '>';
            break;
    }

    echo '</div>';
}

// ─── Hulpfuncties ─────────────────────────────────────────────────────────────

function generateRandomString(int $length = 10): string {
    $chars  = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $result = '';
    for ($i = 0; $i < $length; $i++) {
        $result .= $chars[rand(0, strlen($chars) - 1)];
    }
    return $result;
}
