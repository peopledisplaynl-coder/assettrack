<?php
// Settings for the e-mail reminders (4.5.0), see includes/reminders.php and cron.php.
return function (PDO $pdo): void {
    $columns = [
        'reminder_enabled'        => 'TINYINT(1) NOT NULL DEFAULT 0',
        'reminder_frequency'      => "VARCHAR(10) NOT NULL DEFAULT 'weekly'",
        'reminder_weekday'        => 'TINYINT NOT NULL DEFAULT 1',
        'reminder_recipients'     => 'TEXT NULL',
        'reminder_from'           => 'VARCHAR(255) NULL',
        'reminder_warranty_days'  => 'INT NOT NULL DEFAULT 60',
        'reminder_replace_months' => 'INT NOT NULL DEFAULT 3',
        'reminder_repair_days'    => 'INT NOT NULL DEFAULT 30',
        'reminder_last_sent'      => 'DATETIME NULL',
        'reminder_last_result'    => 'VARCHAR(255) NULL',
        'app_url'                 => 'VARCHAR(255) NULL',
        'cron_key'                => 'VARCHAR(64) NULL',
    ];
    foreach ($columns as $name => $type) {
        if (!migrationColumnExists($pdo, 'companies', $name)) $pdo->exec("ALTER TABLE companies ADD COLUMN $name $type");
    }
    if (!migrationColumnExists($pdo, 'locations', 'reminder_emails')) {
        $pdo->exec('ALTER TABLE locations ADD COLUMN reminder_emails TEXT NULL');
    }
};
