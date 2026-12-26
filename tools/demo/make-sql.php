<?php
/**
 * Export the seeded demo school as one SQL file for a public TEST server, where
 * there is no command line to run seed.php:
 *
 *   tools/dev/stack.sh start
 *   ASSETTRACK_CONFIG=tests/.tmp/config.php php tools/demo/make-sql.php
 *   -> dist/assettrack-demoschool.sql   (import with phpMyAdmin after a fresh install)
 *
 * Differences with seed.php, because this one ends up on the internet:
 *  - The administrator made by the installer (user 1) stays. The demo colleagues get
 *    the SAME password as that administrator, so the public password from this
 *    repository (DemoData::PASSWORD) never works there.
 *  - The file refuses to run on a database that already has assets or more than one
 *    user: the very first statements fail, before anything is deleted.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__, 2);
define('ASSETTRACK_SKIP_AUTO_MIGRATE', true);
require $root . '/includes/db.php';
if (!preg_match('/demo|test/i', DB_NAME)) {
    fwrite(STDERR, "Refusing: '" . DB_NAME . "' is not a demo database.\n");
    exit(1);
}
$pdo = getDB();
$tables = ['organisations', 'companies', 'locations', 'rooms', 'asset_types', 'brands', 'custom_fields', 'assets',
    'custom_field_values', 'asset_relations', 'asset_templates', 'kb_categories', 'kb_articles', 'kb_article_assets',
    'user_locations', 'audit_log', 'inventory_rounds', 'inventory_items',
    'asset_loans', 'asset_issues'];
const USER_OFFSET = 100;
$mapUser = fn($id) => $id === null ? null : ((int)$id === 1 ? 1 : (int)$id + USER_OFFSET);

$out = "-- AssetTrack: verzonnen demoschool voor een TESTsite.\n"
     . "-- Alleen importeren direct na een verse installatie. Op een database met assets of met\n"
     . "-- meer dan een gebruiker stopt het bestand bij de eerste regels, zonder iets te wijzigen.\n"
     . "SET NAMES utf8mb4;\n"
     . "CREATE TEMPORARY TABLE demo_alleen_na_verse_installatie (n INT NOT NULL PRIMARY KEY);\n"
     . "INSERT INTO demo_alleen_na_verse_installatie VALUES (1);\n"
     . "INSERT INTO demo_alleen_na_verse_installatie SELECT 1 FROM assets LIMIT 1;\n"
     . "INSERT INTO demo_alleen_na_verse_installatie SELECT 1 FROM users WHERE id <> 1 LIMIT 1;\n"
     . "INSERT INTO demo_alleen_na_verse_installatie SELECT 1 FROM (SELECT COUNT(*) AS c FROM users WHERE id = 1) u WHERE u.c = 0;\n"
     . "SET FOREIGN_KEY_CHECKS = 0;\n";
foreach (array_reverse($tables) as $t) $out .= "DELETE FROM `$t`;\n";

foreach ($pdo->query("SELECT * FROM users WHERE id > 1 ORDER BY id")->fetchAll() as $u) {
    $out .= sprintf("INSERT INTO users (id, full_name, username, email, role, active, last_login, created_at, password_hash)\n"
        . "  SELECT %d, %s, %s, %s, %s, 1, %s, NOW(), password_hash FROM users WHERE id = 1;\n",
        $mapUser($u['id']), $pdo->quote($u['full_name']), $pdo->quote($u['username']), $pdo->quote($u['email']),
        $pdo->quote($u['role']), $u['last_login'] ? $pdo->quote($u['last_login']) : 'NULL');
}

foreach ($tables as $t) {
    $rows = $pdo->query("SELECT * FROM `$t` ORDER BY id")->fetchAll();
    foreach (array_chunk($rows, 100) as $chunk) {
        // The secret and address of this machine do not belong on another server.
        if ($t === 'companies') $chunk = array_map(fn($r) => array_merge($r, ['cron_key' => null, 'app_url' => null]), $chunk);
        $values = array_map(function ($row) use ($pdo, $mapUser) {
            foreach (['created_by', 'user_id', 'started_by', 'closed_by', 'found_by', 'loaned_by', 'returned_by', 'reported_by', 'resolved_by'] as $c) if (array_key_exists($c, $row)) $row[$c] = $mapUser($row[$c]);
            return '(' . implode(', ', array_map(fn($v) => $v === null ? 'NULL' : (is_int($v) ? $v : $pdo->quote((string)$v)), $row)) . ')';
        }, $chunk);
        $out .= "INSERT INTO `$t` (`" . implode('`, `', array_keys($chunk[0])) . "`) VALUES\n" . implode(",\n", $values) . ";\n";
    }
}
$out .= "SET FOREIGN_KEY_CHECKS = 1;\nDROP TEMPORARY TABLE demo_alleen_na_verse_installatie;\n";

@mkdir("$root/dist");
file_put_contents("$root/dist/assettrack-demoschool.sql", $out);
printf("dist/assettrack-demoschool.sql (%d KB)\n", strlen($out) / 1024);
