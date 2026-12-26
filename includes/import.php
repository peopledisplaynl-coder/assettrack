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
    'brand'                    => ['fabrikant', 'brand'],
    'model'                    => ['modelnaam'],
    'type'                     => ['type', 'categorie', 'apparaat', 'soortapparaat'],
    'room'                     => ['lokaal', 'kamer', 'room'],
    'serial_number'            => ['serienr', 'serial', 'serialnumber', 'sn'],
    'assigned_to'              => ['gebruiker', 'ingebruikdoor', 'medewerker', 'toegewezenaan'],
    'purchase_date'            => ['aanschafdatum', 'gekochtop', 'datumaankoop'],
    'warranty_end_date'        => ['garantie', 'eindegarantie', 'eindegarantieperiode', 'garantietotenmet', 'garantiedatum'],
    'depreciation_years'       => ['afschrijving', 'afschrijvingstermijn', 'afschrijvingstermijnjaren', 'afschrjr', 'afschrijvingjr'],
    'mac_address'              => ['mac', 'macadres'],
    'lan_ip_address'           => ['ip', 'ipadres', 'lanip'],
    'operating_system'         => ['os'],
    'ram'                      => ['geheugen', 'werkgeheugen'],
    'cpu'                      => ['processor'],
    'notes'                    => ['opmerkingen', 'notitie', 'notities'],
    'phone_number'             => ['telefoon', 'telefoonnr'],
    'manufacturer_url'         => ['url', 'link'],
    'replacement_due_date'     => ['vervangingsdatum'],
    'advised_replacement_date' => ['adviesvervanging', 'adviesvervangingsdatum', 'adviesdatum'],
    'autoupdate_expiry'        => ['autoupdate', 'aue', 'autoupdatevervalt', 'autoupdatetot', 'autoupdateexpiry'],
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

/** Date from a spreadsheet as Y-m-d, or null when it is not a real date (1970-2100). */
function parseImportDate(string $raw): ?string {
    $raw = preg_replace('/[ T]\d{1,2}:\d{2}(:\d{2})?$/', '', trim($raw)); // Excel: "15-01-2022 00:00"
    if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $raw, $m)) {
        [, $day, $month, $year] = $m;
    } elseif (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $raw, $m)) {
        [, $year, $month, $day] = $m;
    } else {
        return null;
    }
    if ($year < 1970 || $year > 2100 || !checkdate((int)$month, (int)$day, (int)$year)) return null;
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
