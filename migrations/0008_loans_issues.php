<?php
// Loans, fault reports/repairs and their settings (4.6.0).
return function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS asset_loans (
        id INT AUTO_INCREMENT PRIMARY KEY,
        asset_id INT NOT NULL,
        borrower VARCHAR(255) NOT NULL,
        loaned_at DATETIME NOT NULL,
        loaned_by INT NULL,
        due_date DATE NULL,
        note VARCHAR(500) NULL,
        signature MEDIUMTEXT NULL,
        prev_status VARCHAR(30) NULL,
        prev_assigned_to VARCHAR(255) NULL,
        returned_at DATETIME NULL,
        returned_by INT NULL,
        return_note VARCHAR(500) NULL,
        FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE,
        FOREIGN KEY (loaned_by) REFERENCES users(id) ON DELETE SET NULL,
        FOREIGN KEY (returned_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS asset_issues (
        id INT AUTO_INCREMENT PRIMARY KEY,
        asset_id INT NOT NULL,
        description TEXT NOT NULL,
        reported_by INT NULL,
        reporter_name VARCHAR(100) NULL,
        created_at DATETIME NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'open',
        supplier VARCHAR(255) NULL,
        cost DECIMAL(10,2) NULL,
        work_notes TEXT NULL,
        prev_status VARCHAR(30) NULL,
        resolved_at DATETIME NULL,
        resolved_by INT NULL,
        KEY idx_issue_status (status),
        FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE CASCADE,
        FOREIGN KEY (reported_by) REFERENCES users(id) ON DELETE SET NULL,
        FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    $columns = [
        'loan_terms'     => 'TEXT NULL',
        'public_reports' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'issue_notify'   => 'TINYINT(1) NOT NULL DEFAULT 0',
    ];
    foreach ($columns as $name => $type) {
        if (!migrationColumnExists($pdo, 'companies', $name)) $pdo->exec("ALTER TABLE companies ADD COLUMN $name $type");
    }
    $pdo->exec("INSERT IGNORE INTO role_permissions (role, permission_key, enabled) VALUES
        ('superadmin','manage_loans',1), ('admin','manage_loans',1), ('user','manage_loans',1), ('visitor','manage_loans',0)");
};
