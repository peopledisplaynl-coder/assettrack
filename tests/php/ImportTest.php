<?php
test('import: columns are matched by name, each field once', function () {
    $custom = [['field_name' => 'subsidie', 'field_label' => 'Subsidie']];
    $map = suggestImportMapping(['Assetnummer', 'Fabrikant', 'Lokaal', 'Geïnstalleerd op', 'SUBSIDIE', 'Merk', 'Iets anders', 'LAN IP'], $custom);
    assertSame(['asset_number', 'brand', 'room', 'installed_date', 'custom_subsidie', 'skip', 'skip', 'lan_ip_address'], $map);
});

test('import: the downloadable template is matched completely', function () {
    $line = trim(fgets(fopen(dirname(__DIR__, 2) . '/assets/downloads/import_template.csv', 'r')));
    assertTrue(!in_array('skip', suggestImportMapping(explode(';', $line), []), true));
});

test('import: dates', function () {
    assertSame('2024-08-05', parseImportDate('5-8-2024'));
    assertSame('2024-08-05', parseImportDate('05/08/2024'));
    assertSame('2024-08-05', parseImportDate('2024-08-05 00:00:00'));
    foreach (['31-02-2024', '05-13-2024', 'onbekend', '1-1-1850', ''] as $bad) assertSame(null, parseImportDate($bad), $bad);
});

test('import: Ja/Nee and custom values', function () {
    assertSame(1, parseImportBool('Ja'));
    assertSame(0, parseImportBool('nee'));
    assertSame(null, parseImportBool('misschien'));
    $f = fn(string $type, ?string $options = null) => ['field_label' => 'Veld', 'field_type' => $type, 'field_options' => $options];
    assertSame('2024-08-05', parseImportCustomValue($f('date'), '5-8-2024')[0]);
    assertSame('Rood', parseImportCustomValue($f('select', '["Rood","Blauw"]'), 'rood')[0]);
    assertSame('0', parseImportCustomValue($f('boolean'), 'Nee')[0]);
    assertSame('12.5', parseImportCustomValue($f('number'), '12,5')[0]);
    [$value, $warning] = parseImportCustomValue($f('select', '["Rood"]'), 'Groen');
    assertSame(null, $value);
    assertTrue(str_contains($warning, 'keuzelijst'));
});

test('replacement date: a manual date wins over purchase + depreciation', function () {
    $a = ['purchase_date' => '2022-01-15', 'depreciation_years' => 5];
    assertSame('2027-01-15', calculateAssetFields($a)['replacement_due_date']);
    assertSame('2030-01-01', calculateAssetFields($a + ['replacement_due_date' => '2030-01-01'])['replacement_due_date']);
});

test('import: columns of Google Workspace and Intune, without personal data', function () {
    $google = ['deviceId', 'serialNumber', 'model', 'osVersion', 'orgUnitPath', 'provisionStatus', 'annotatedAssetId', 'annotatedUser',
        'annotatedLocation', 'annotatedNotes', 'macAddress', 'autoUpdateExpiration', 'mostRecentUser', 'lanIpAddress'];
    assertSame(['skip', 'serial_number', 'model', 'skip', 'skip', 'skip', 'skip', 'skip', 'skip', 'notes', 'mac_address', 'autoupdate_expiry', 'skip', 'skip'],
        suggestImportMapping($google, []));
    assertSame('google', detectImportSource($google));
    $intune = ['Device name', 'Managed by', 'Ownership', 'Compliance', 'OS', 'OS version', 'Last check-in', 'Primary user UPN', 'Serial number', 'Manufacturer', 'Model', 'Wi-Fi MAC'];
    assertSame(['skip', 'skip', 'skip', 'skip', 'operating_system', 'skip', 'skip', 'skip', 'serial_number', 'brand', 'model', 'mac_address'],
        suggestImportMapping($intune, []));
    assertSame('intune', detectImportSource($intune));
    assertSame('', detectImportSource(['Assetnummer', 'Merk', 'Serienummer']));
});

test('import: dates as Google and Intune write them', function () {
    foreach (['1874966400000' => '2029-06-01', '2029-06' => '2029-06-30', 'June 2029' => '2029-06-30', 'Jun 1, 2029' => '2029-06-01', '1 juni 2029' => '2029-06-01',
        '2029/6/1' => '2029-06-01', '2020-03-08 17:10:10.4438071' => '2020-03-08', '2029-06-01T00:00:00.000Z' => '2029-06-01', '2029-06-01T00:00:00+01:00' => '2029-06-01',
        '6/15/2029 12:00:00 AM' => '2029-06-15', '15/6/2029' => '2029-06-15'] as $raw => $date) assertSame($date, parseImportDate((string)$raw), (string)$raw);
    foreach (['0-5-2024', '2024-5-0', '2029-13', 'Foo 2029', '123', '5CD1234567'] as $bad) assertSame(null, parseImportDate($bad), $bad);
});

test('import: separator, brand names and fake serial numbers', function () {
    assertSame(',', detectDelimiter("deviceId,serialNumber,\"a;b\"\n1,2,3"));
    assertSame(';', detectDelimiter("Merk;Model, uitvoering;Soort\n"));
    $brands = ['Dell', 'HP', 'Lenovo', 'LG', 'Microsoft'];
    foreach (['Dell Inc.' => 'Dell', 'LENOVO' => 'Lenovo', 'Hewlett-Packard' => 'HP', 'HP' => 'HP', 'Microsoft Corporation' => 'Microsoft', 'Dellware' => 'Dellware', 'HP Teststand' => 'HP Teststand'] as $raw => $brand) {
        assertSame($brand, normalizeImportBrand($raw, $brands), $raw);
    }
    assertSame(['HP', 'Chromebook 11 G8'], splitBrandFromModel('HP Chromebook 11 G8', $brands));
    assertSame(['', 'HPX 5'], splitBrandFromModel('HPX 5', $brands));
    foreach (['System Serial Number', 'To Be Filled By O.E.M.', '0', '0000000'] as $fake) assertTrue(isPlaceholderSerial($fake), $fake);
    assertTrue(!isPlaceholderSerial('PF12345'));
});
