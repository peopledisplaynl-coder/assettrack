<?php
/**
 * Helpers for the CSV import (modules/assets/import.php).
 */

/** Standard asset fields that can be imported: field => label on screen. */
const IMPORT_FIELDS = [
    'asset_number'             => 'Assetnummer',
    'brand'                    => 'Merk',
    'model'                    => 'Model',
    'type'                     => 'Soort',
    'room'                     => 'Ruimte',
    'serial_number'            => 'Serienummer',
    'status'                   => 'Status',
    'assigned_to'              => 'In gebruik bij',
    'purchase_date'            => 'Aankoopdatum',
    'warranty_end_date'        => 'Garantie tot',
    'depreciation_years'       => 'Afschrijving jaren',
    'mac_address'              => 'MAC adres',
    'lan_ip_address'           => 'LAN IP adres',
    'management_ip'            => 'Management IP',
    'operating_system'         => 'Besturingssysteem',
    'ram'                      => 'RAM',
    'cpu'                      => 'CPU',
    'notes'                    => 'Opmerking',
    'business_critical'        => 'Bedrijfskritisch',
    'phone_number'             => 'Telefoonnummer',
    'manufacturer_url'         => 'Fabrikant URL',
    'replacement_due_date'     => 'Vervangingsdatum (handmatig)',
    'advised_replacement_date' => 'Advies datum vervangen',
    'autoupdate_expiry'        => 'Vervaldatum autoupdate',
    'installed_date'           => 'Geïnstalleerd op',
    'in_repair_since'          => 'In reparatie sinds',
    'out_of_service_since'     => 'Buiten gebruik sinds',
    'most_recent_user'         => 'Meest recente gebruiker',
    'access_point_number'      => 'Access Point nummer',
    'touchscreen_monitor_type' => 'Monitor type',
    'monitor_count'            => 'Aantal monitoren',
    'monitor_serial'           => 'Serienummer monitor',
];

/** Other column names that people use for the same field (normalised, see importKey()). */
const IMPORT_SYNONYMS = [
    'asset_number'             => ['asset', 'assetnr', 'assetid', 'inventarisnummer', 'inventarisnr'],
    'brand'                    => ['fabrikant', 'brand', 'manufacturer', 'merknaam'],
    'model'                    => ['modelnaam', 'devicemodel'],
    'type'                     => ['type', 'categorie', 'apparaat', 'soortapparaat'],
    'room'                     => ['lokaal', 'kamer', 'room'],
    'serial_number'            => ['serienr', 'serial', 'serialnumber', 'sn'],
    'assigned_to'              => ['gebruiker', 'ingebruikdoor', 'medewerker', 'toegewezenaan'],
    'purchase_date'            => ['aanschafdatum', 'gekochtop', 'datumaankoop'],
    'warranty_end_date'        => ['garantie', 'eindegarantie', 'eindegarantieperiode', 'garantietotenmet', 'garantiedatum'],
    'depreciation_years'       => ['afschrijving', 'afschrijvingstermijn', 'afschrijvingstermijnjaren', 'afschrjr', 'afschrijvingjr'],
    'mac_address'              => ['mac', 'macadres', 'macaddress', 'wifimac', 'wifimacaddress', 'wifimacadres'],
    'lan_ip_address'           => ['ip', 'ipadres', 'lanip'],
    'operating_system'         => ['os', 'operatingsystem'],
    'ram'                      => ['geheugen', 'werkgeheugen'],
    'cpu'                      => ['processor'],
    'notes'                    => ['opmerkingen', 'notitie', 'notities', 'notes', 'annotatednotes'],
    'phone_number'             => ['telefoon', 'telefoonnr'],
    'manufacturer_url'         => ['url', 'link'],
    'replacement_due_date'     => ['vervangingsdatum'],
    'advised_replacement_date' => ['adviesvervanging', 'adviesvervangingsdatum', 'adviesdatum'],
    'autoupdate_expiry'        => ['autoupdate', 'aue', 'autoupdatevervalt', 'autoupdatetot', 'autoupdateexpiry', 'autoupdateexpiration'],
    'access_point_number'      => ['accesspoint'],
];

/** "Geïnstalleerd op " -> "geinstalleerdop" */
function importKey(string $name): string {
    $plain = strtr(mb_strtolower($name), ['é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e', 'ï' => 'i', 'í' => 'i',
        'ö' => 'o', 'ó' => 'o', 'ü' => 'u', 'ú' => 'u', 'á' => 'a', 'à' => 'a', 'ä' => 'a', 'ç' => 'c']);
    return preg_replace('/[^a-z0-9]/', '', $plain);
}

/**
 * Suggests a field for every CSV column by its name. A field is used at most once.
 * @return array<int,string> column index => field, "custom_<name>" or "skip"
 */
function suggestImportMapping(array $headers, array $customFields): array {
    $lookup = [];
    foreach ($customFields as $cf) $lookup[importKey($cf['field_label'])] = 'custom_' . $cf['field_name'];
    foreach (IMPORT_SYNONYMS as $field => $names) {
        foreach ($names as $name) $lookup[$name] = $field;
    }
    foreach (IMPORT_FIELDS as $field => $label) $lookup[importKey($label)] = $field; // exact label wins

    $mapping = [];
    $used    = [];
    foreach (array_values($headers) as $i => $header) {
        $field = $lookup[importKey((string)$header)] ?? 'skip';
        if ($field !== 'skip' && isset($used[$field])) $field = 'skip';
        $used[$field] = true;
        $mapping[$i]  = $field;
    }
    return $mapping;
}

/** Month names in Dutch and English, first three letters. */
const IMPORT_MONTHS = ['jan' => 1, 'feb' => 2, 'mrt' => 3, 'maa' => 3, 'mar' => 3, 'apr' => 4, 'mei' => 5, 'may' => 5, 'jun' => 6,
    'jul' => 7, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10, 'nov' => 11, 'dec' => 12];

/**
 * Date from a spreadsheet or export as Y-m-d, or null when it is not a real date (1970-2100).
 * Also reads what Google and Intune write: milliseconds since 1970, a time behind the date and
 * month names. Only a month ("2029-06", "June 2029") becomes the last day of that month.
 */
function parseImportDate(string $raw): ?string {
    $raw = trim($raw);
    if (preg_match('/^\d{12,13}$/', $raw)) return gmdate('Y-m-d', intdiv((int)$raw, 1000));
    // "6/1/2029 12:00:00 AM": only American exports write AM/PM, and they put the month first
    $american = (bool)preg_match('/\d\s*[AP]M$/i', $raw);
    $raw = preg_replace('/[ T]+\d{1,2}:\d{2}(:\d{2}(\.\d+)?)?\s*([AP]M|Z|[+-]\d{2}:?\d{2})?$/i', '', $raw); // Excel: "15-01-2022 00:00"
    if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $raw, $m)) {
        [, $day, $month, $year] = $m;
        if ($american) [$day, $month] = [$month, $day];
    } elseif (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})$/', $raw, $m)) {
        [, $year, $month, $day] = $m;
    } elseif (preg_match('/^(\d{4})-(\d{1,2})$/', $raw, $m)) {
        [, $year, $month] = $m;
        $day = 0;
    } elseif (preg_match('/^(\d{1,2}\s+)?([a-z]{3,9})\.?\s+(?:(\d{1,2}),?\s+)?(\d{4})$/i', $raw, $m)
              && isset(IMPORT_MONTHS[strtolower(substr($m[2], 0, 3))])) {
        $month = IMPORT_MONTHS[strtolower(substr($m[2], 0, 3))];
        $day   = (int)trim($m[1]) ?: (int)$m[3];
        $year  = $m[4];
    } else {
        return null;
    }
    if ($year < 1970 || $year > 2100 || $month < 1 || $month > 12) return null;
    if ((int)$day === 0 && !preg_match('/^\d{1,2}[-\/.]/', $raw) && !preg_match('/^\d{4}[-\/]\d+[-\/]/', $raw)) {
        $day = (int)date('t', mktime(0, 0, 0, (int)$month, 1, (int)$year));
    }
    if (!checkdate((int)$month, (int)$day, (int)$year)) return null;
    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

/** Ja/Nee-like text as 1 or 0, or null when it is neither. */
function parseImportBool(string $raw): ?int {
    $value = mb_strtolower(trim($raw));
    if (in_array($value, ['ja', 'j', 'yes', 'y', 'waar', 'true', '1', 'x'], true)) return 1;
    if (in_array($value, ['nee', 'n', 'no', 'onwaar', 'false', '0', '-', ''], true)) return 0;
    return null;
}

/**
 * Checks one value for a custom field.
 * @return array{0: ?string, 1: ?string} [value to store or null, warning or null]
 */
function parseImportCustomValue(array $field, string $raw): array {
    $raw = trim($raw);
    if ($raw === '') return [null, null];
    $skipped = fn(string $why) => [null, "{$field['field_label']}: '$raw' $why (overgeslagen)."];
    switch ($field['field_type']) {
        case 'boolean':
            $bool = parseImportBool($raw);
            return $bool === null ? $skipped('is geen Ja of Nee') : [(string)$bool, null];
        case 'date':
            $date = parseImportDate($raw);
            return $date === null ? $skipped('is geen geldige datum') : [$date, null];
        case 'number':
            $number = str_replace(',', '.', $raw);
            return is_numeric($number) ? [$number, null] : $skipped('is geen getal');
        case 'select':
            foreach (json_decode((string)$field['field_options'], true) ?: [] as $option) {
                if (mb_strtolower((string)$option) === mb_strtolower($raw)) return [(string)$option, null];
            }
            return $skipped('staat niet in de keuzelijst');
        case 'ip':
            return isValidIP($raw) ? [$raw, null] : $skipped('is geen geldig IP-adres');
        case 'mac':
            return isValidMAC($raw) ? [normalizeMAC($raw), null] : $skipped('is geen geldig MAC-adres');
        default:
            return [$raw, null];
    }
}

/** Which program made this list: 'google', 'intune' or ''. */
function detectImportSource(array $headers): string {
    $keys = array_map(fn($h) => importKey((string)$h), $headers);
    if (array_intersect(['annotatedassetid', 'provisionstatus', 'autoupdateexpiration'], $keys)) return 'google';
    $intune = ['managedby', 'compliance', 'primaryuserupn', 'lastcheckin', 'enrollmentdate', 'ownership', 'azureaddeviceid', 'entradeviceid'];
    if (in_array('devicename', $keys, true) && array_intersect($intune, $keys)) return 'intune';
    return '';
}

/** Separator of the first line: the one that gives the most columns. */
function detectDelimiter(string $content): string {
    $line = strtok($content, "\r\n") ?: '';
    $best = ';';
    foreach ([';', ',', "\t"] as $candidate) {
        if (count(str_getcsv($line, $candidate, '"', '\\')) > count(str_getcsv($line, $best, '"', '\\'))) $best = $candidate;
    }
    return $best;
}

/** Texts that some computers report instead of a real serial number. */
function isPlaceholderSerial(string $serial): bool {
    return in_array(importKey($serial), ['systemserialnumber', 'tobefilledbyoem', 'defaultstring', 'none', 'na', 'notapplicable',
        'notspecified', 'unknown', 'onbekend', 'geen', 'invalid', 'serialnumber'], true) || preg_match('/^[0\-. ]+$/', $serial);
}

/** "Dell Inc." -> "Dell", "LENOVO" -> "Lenovo": the name from our own brand list, or the text itself. */
function normalizeImportBrand(string $raw, array $brands): string {
    $raw   = trim($raw);
    $plain = mb_strtolower($raw);
    $alias = ['hewlett-packard' => 'HP', 'hewlett packard' => 'HP', 'asustek computer inc.' => 'Asus', 'asustek' => 'Asus'][$plain] ?? null;
    if ($alias) return $alias;
    foreach ($brands as $brand) {
        $rest = str_starts_with($plain, mb_strtolower($brand)) ? mb_substr($plain, mb_strlen($brand)) : null;
        if ($rest !== null && preg_match('/^([ ,.]+(inc|corp|corporation|electronics|computer|ltd|co|company|b\.?v|gmbh|ag)?)*$/', $rest)) return $brand;
    }
    return $raw;
}

/** "HP Chromebook 11 G8" -> ["HP", "Chromebook 11 G8"], or ['', model] when no known brand is in front. */
function splitBrandFromModel(string $model, array $brands): array {
    foreach ($brands as $brand) {
        if (stripos($model, $brand . ' ') === 0) return [$brand, trim(substr($model, strlen($brand)))];
    }
    return ['', $model];
}

/**
 * Decides what happens with one row of the file. Nothing is stored here.
 * An existing asset is found by serial number, or else by asset number.
 *
 * @param array    $data     field => text from the file
 * @param string   $mode     existing assets: 'fill' (only empty fields), 'overwrite' or 'skip'
 * @param array    $defaults type/status for new assets that have none in the file
 * @param string[] $brands   known brands
 * @return array validateAssetRow() result plus action (new|update|same|error), asset and changes
 */
function planImportRow(array $data, int $locationId, string $mode, array $defaults, array $brands): array {
    $data = array_map(fn($v) => trim((string)$v), $data);
    $notes = [];
    if (($data['serial_number'] ?? '') !== '' && isPlaceholderSerial($data['serial_number'])) {
        $notes[] = "Serienummer '{$data['serial_number']}' is geen echt serienummer (overgeslagen).";
        $data['serial_number'] = '';
    }
    if (($data['brand'] ?? '') !== '') {
        $data['brand'] = normalizeImportBrand($data['brand'], $brands);
    } elseif (($data['model'] ?? '') !== '') {
        [$brand, $model] = splitBrandFromModel($data['model'], $brands);
        if ($brand !== '') { $data['brand'] = $brand; $data['model'] = $model; }
    }

    $serial = $data['serial_number'] ?? '';
    $number = $data['asset_number'] ?? '';
    $found  = $serial !== '' ? query("SELECT * FROM assets WHERE serial_number = ? LIMIT 2", [$serial]) : [];
    if (!$found && $number !== '') $found = query("SELECT * FROM assets WHERE asset_number = ?", [$number]);

    $refuse = fn(string $why, ?array $asset = null) => ['valid' => false, 'action' => 'error', 'errors' => [$why], 'warnings' => $notes,
        'data' => $data, 'asset' => $asset, 'changes' => []];
    if (!$found) {
        foreach (['type', 'status'] as $field) {
            if (($data[$field] ?? '') === '' && ($defaults[$field] ?? '') !== '') $data[$field] = $defaults[$field];
        }
        $result = validateAssetRow($data, $locationId);
        $result['warnings'] = array_merge($notes, $result['warnings']);
        return $result + ['action' => $result['valid'] ? 'new' : 'error', 'asset' => null, 'changes' => []];
    }
    if (count($found) > 1) return $refuse("Serienummer '$serial' staat bij meer dan één asset in AssetTrack.");
    $asset = $found[0];
    if (!canEditAsset($asset)) return $refuse(($serial !== '' ? "Serienummer '$serial'" : "Assetnummer '$number'") . ' bestaat al bij een locatie waar u geen bewerkrechten heeft.');
    if ($serial !== '' && (string)$asset['serial_number'] !== '' && mb_strtolower($asset['serial_number']) !== mb_strtolower($serial)) {
        return $refuse("Assetnummer '$number' bestaat al, met een ander serienummer ({$asset['serial_number']}).", $asset);
    }
    if ($mode === 'skip') {
        return $refuse(($serial !== '' ? "Serienummer '$serial'" : "Assetnummer '$number'") . " bestaat al bij asset {$asset['asset_number']}.", $asset);
    }

    if ($number !== '' && mb_strtolower($number) !== mb_strtolower($asset['asset_number'])) {
        $notes[] = "Assetnummer '$number' uit het bestand wordt niet overgenomen; dit apparaat heet al {$asset['asset_number']}.";
    }
    unset($data['asset_number']);
    if ((int)$asset['location_id'] !== $locationId) {
        $name = queryOne("SELECT name FROM locations WHERE id = ?", [(int)$asset['location_id']])['name'] ?? 'geen locatie';
        $notes[] = "Staat bij $name en blijft daar.";
        unset($data['room']);
    }
    if ($asset['status'] === 'Afgevoerd') $notes[] = "Let op: dit apparaat staat als 'Afgevoerd'.";

    // An empty cell never clears a field, and an unreadable value never replaces a good one.
    $data = array_filter($data, fn($v) => $v !== '');
    if ($mode === 'fill') $data = array_filter($data, fn($f) => trim((string)$asset[$f]) === '', ARRAY_FILTER_USE_KEY);
    elseif (isset($data['business_critical']) && parseImportBool($data['business_critical']) === null) unset($data['business_critical']);
    if (($data['type'] ?? '') === '' && (string)$asset['type'] === '' && ($defaults['type'] ?? '') !== '') $data['type'] = $defaults['type'];
    $result = validateAssetRow($data, $locationId, $asset);
    $changes = [];
    foreach ($result['data'] as $field => $value) {
        if ($value === null || $value === '' || (string)$value === (string)$asset[$field]) continue;
        if ($field === 'serial_number' && (string)$asset[$field] !== '') continue;
        $changes[$field] = $value;
    }
    return ['valid' => true, 'action' => $changes ? 'update' : 'same', 'errors' => [], 'warnings' => array_merge($notes, $result['warnings']),
        'data' => $result['data'], 'asset' => $asset, 'changes' => $changes];
}

/** Stores the changes of an 'update' row. */
function importUpdateAsset(array $asset, array $changes): void {
    updateAsset((int)$asset['id'], $changes);
    if (isset($changes['brand'])) registerBrandUsage($changes['brand']);
    if (isset($changes['room'])) ensureRoomExists((int)$asset['location_id'], $changes['room']);
    logAudit('UPDATE', 'assets', (int)$asset['id'], array_intersect_key($asset, $changes), $changes);
}
