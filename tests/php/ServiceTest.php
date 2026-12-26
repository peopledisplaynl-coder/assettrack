<?php
require_once dirname(__DIR__, 2) . '/includes/service.php';

test('repair costs: Dutch and plain amounts', function () {
    foreach (['45,50' => 45.5, '€ 1.234,50' => 1234.5, '12' => 12.0, '12.5' => 12.5] as $raw => $value) assertSame($value, parseAmount((string)$raw), (string)$raw);
    foreach (['abc', '-5', '1,234', ''] as $bad) assertSame(null, parseAmount($bad), $bad);
});

test('loan: signature must be a real, small PNG', function () {
    $png = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAEElEQVR4nGP4z8AARAwQCgAf7gP9i18U1AAAAABJRU5ErkJggg==';
    assertSame($png, cleanSignature("data:image/png;base64,$png"));
    foreach (['', 'data:image/svg+xml;base64,PHN2Zz4=', 'data:image/png;base64,' . base64_encode('<script>'), 'data:image/png;base64,' . str_repeat('A', 300001)] as $bad) assertSame(null, cleanSignature($bad));
});

test('loan: late only when open and past the date', function () {
    $day = fn(int $n) => date('Y-m-d', time() + $n * 86400);
    assertSame(true, loanIsLate(['returned_at' => null, 'due_date' => $day(-1)]));
    assertSame(false, loanIsLate(['returned_at' => null, 'due_date' => $day(0)]));
    assertSame(false, loanIsLate(['returned_at' => null, 'due_date' => null]));
    assertSame(false, loanIsLate(['returned_at' => $day(0), 'due_date' => $day(-1)]));
});
