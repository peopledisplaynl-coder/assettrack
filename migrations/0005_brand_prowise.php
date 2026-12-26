<?php
// Typo in the default brand list: "Prowse" must be "Prowise" (4.4.0). Assets follow the brand.
return function (PDO $pdo): void {
    $exists = fn(string $name) => (bool)$pdo->query("SELECT COUNT(*) FROM brands WHERE name = '$name'")->fetchColumn();
    if (!$exists('Prowse')) return;
    $pdo->exec("UPDATE assets SET brand = 'Prowise' WHERE brand = 'Prowse'");
    $pdo->exec($exists('Prowise') ? "DELETE FROM brands WHERE name = 'Prowse'" : "UPDATE brands SET name = 'Prowise' WHERE name = 'Prowse'");
};
