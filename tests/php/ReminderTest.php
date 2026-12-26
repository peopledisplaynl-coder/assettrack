<?php
require_once dirname(__DIR__, 2) . '/includes/reminders.php';
require_once dirname(__DIR__, 2) . '/includes/inventory.php';

test('reminders: weekly on the chosen day, a missed day is caught up, never twice', function () {
    $at  = fn(string $d) => new DateTimeImmutable("$d 07:00", new DateTimeZone('Europe/Amsterdam'));
    $set = fn(?string $last, int $on = 1) => ['reminder_enabled' => $on, 'reminder_frequency' => 'weekly', 'reminder_weekday' => 1, 'reminder_last_sent' => $last];
    // 2026-12-28 is a Monday
    assertSame(true,  reminderIsDue($set('2026-12-21 07:00:00'), $at('2026-12-28')));
    assertSame(false, reminderIsDue($set('2026-12-28 07:00:00'), $at('2026-12-28')));
    assertSame(false, reminderIsDue($set('2026-12-28 07:00:00'), $at('2027-01-03')));
    assertSame(true,  reminderIsDue($set('2026-12-21 07:00:00'), $at('2026-12-30')), 'server was down on Monday');
    assertSame(false, reminderIsDue($set('2026-12-21 07:00:00'), $at('2026-12-27')));
    assertSame(true,  reminderIsDue($set(null), $at('2026-12-25')));
    assertSame(false, reminderIsDue($set(null, 0), $at('2026-12-28')));
});

test('reminders: monthly on the first', function () {
    $s = ['reminder_enabled' => 1, 'reminder_frequency' => 'monthly', 'reminder_last_sent' => '2026-12-01 07:00:00'];
    $tz = new DateTimeZone('Europe/Amsterdam');
    assertSame(false, reminderIsDue($s, new DateTimeImmutable('2026-12-31 07:00', $tz)));
    assertSame(true,  reminderIsDue($s, new DateTimeImmutable('2027-01-01 07:00', $tz)));
});

test('reminders: address lists', function () {
    assertSame([['a@x.nl', 'b@y.nl'], ['fout']], parseEmailList("a@x.nl, fout;b@y.nl\nA@X.nl"));
    assertSame([[], []], parseEmailList(null));
    foreach (["a@x.nl\r\nBcc: z@z.nl", '"a b"@x.nl'] as $bad) assertSame(false, sendAppMail($bad, 's', 'h', 't', 'a@x.nl', 'n'));
});

test('reminders: mail escapes HTML and cuts long lists', function () {
    $row  = ['id' => 5, 'asset_number' => 'AT-5', 'brand' => '<b>X', 'model' => 'Y', 'room' => null, 'due_date' => '2027-01-15'];
    $mail = renderReminderMail([1 => ['name' => 'School', 'lists' => ['warranty' => ['title' => 'Garantie', 'column' => 'Tot', 'rows' => array_fill(0, 45, $row)]]]], 'AssetTrack', 'https://x.nl');
    assertTrue(!str_contains($mail['html'], '<b>X') && str_contains($mail['html'], '&lt;b&gt;X'));
    assertTrue(str_contains($mail['html'], 'https://x.nl/modules/assets/view.php?id=5') && str_contains($mail['text'], '15-01-2027'));
    assertTrue(str_contains($mail['text'], 'En nog 5 andere'));
    assertSame('AssetTrack: 45 meldingen vragen aandacht', $mail['subject']);
});

test('inventory: codes from labels', function () {
    assertSame([12, ''], parseAssetCode('https://oud-domein.nl/modules/assets/scan.php?id=12'));
    assertSame([0, 'AT-1'], parseAssetCode('http://x/scan.php?asset=AT-1'));
    assertSame([0, 'AT-00008'], parseAssetCode(" AT-00008\n"));
    assertSame([0, ''], parseAssetCode('https://example.nl/?id[]=1'));
});
