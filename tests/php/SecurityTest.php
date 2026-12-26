<?php
test('safeUrl only lets http(s) through', function () {
    assertSame('https://www.dell.com/x', safeUrl('https://www.dell.com/x'));
    assertSame('http://10.0.0.1', safeUrl(' http://10.0.0.1 '));
    assertSame('https://www.dell.com', safeUrl('www.dell.com'));
    foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', "java\tscript:alert(1)", 'data:text/html,x', '//evil.example', 'vbscript:x', '', null, 'geen link'] as $bad) {
        assertSame('', safeUrl($bad), var_export($bad, true));
    }
});

test('validateBulkValue normalises good values and rejects bad ones', function () {
    assertSame(['2026-02-28', null], validateBulkValue('purchase_date', 'Aankoopdatum', 'date', '28-02-2026'));
    assertSame(['2026-02-28', null], validateBulkValue('purchase_date', 'Aankoopdatum', 'date', '2026-02-28'));
    assertTrue(validateBulkValue('purchase_date', 'Aankoopdatum', 'date', '31-02-2026')[1] !== null);
    assertSame([5, null], validateBulkValue('depreciation_years', 'Afschrijving', 'number', '5'));
    assertTrue(validateBulkValue('depreciation_years', 'Afschrijving', 'number', '-1')[1] !== null);
    assertSame([null, null], validateBulkValue('notes', 'Opmerking', 'textarea', ''));
    assertTrue(validateBulkValue('status', 'Status', 'select_status', '')[1] !== null);
});
