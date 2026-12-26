<?php
// Stocktaking rounds (4.5.0): expected list, scans, and the permission to do a round.
return function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_rounds (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        location_id INT NOT NULL,
        room VARCHAR(100) NULL,
        asset_type VARCHAR(100) NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'open',
        started_by INT NULL,
        started_at DATETIME NOT NULL,
        closed_by INT NULL,
        closed_at DATETIME NULL,
        FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE CASCADE,
        FOREIGN KEY (started_by) REFERENCES users(id) ON DELETE SET NULL,
        FOREIGN KEY (closed_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        round_id INT NOT NULL,
        asset_id INT NULL,
        asset_number VARCHAR(50) NOT NULL,
        description VARCHAR(255) NULL,
        expected_room VARCHAR(100) NULL,
        expected TINYINT(1) NOT NULL DEFAULT 1,
        found_at DATETIME NULL,
        found_by INT NULL,
        found_room VARCHAR(100) NULL,
        note VARCHAR(255) NULL,
        UNIQUE KEY unique_round_asset (round_id, asset_id),
        FOREIGN KEY (round_id) REFERENCES inventory_rounds(id) ON DELETE CASCADE,
        FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE SET NULL,
        FOREIGN KEY (found_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    $pdo->exec("INSERT IGNORE INTO role_permissions (role, permission_key, enabled) VALUES
        ('superadmin','do_inventory',1), ('admin','do_inventory',1), ('user','do_inventory',1), ('visitor','do_inventory',0)");
};
