<?php
// Failed logins, for the brute-force protection in includes/auth.php (4.3.1).
return function (PDO $pdo): void {
    if (!migrationTableExists($pdo, 'login_attempts')) {
        $pdo->exec("CREATE TABLE login_attempts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            account_key VARCHAR(80) NOT NULL,
            ip_address VARCHAR(45) NOT NULL DEFAULT '',
            attempted_at DATETIME NOT NULL,
            KEY idx_attempted_at (attempted_at)
        )");
    }
};
