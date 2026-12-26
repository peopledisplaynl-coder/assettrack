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
