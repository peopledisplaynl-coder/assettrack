<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();
requirePermission('manage_users');

$id   = (int)($_GET['id'] ?? 0);
$csrf = $_GET['csrf'] ?? '';

if (!verifyCsrfToken($csrf)) {
    header('Location: ' . BASE_URL . '/modules/users/?error=Ongeldige+aanvraag');
    exit;
}
if ($id === getUserId()) {
    header('Location: ' . BASE_URL . '/modules/users/?error=U+kunt+uzelf+niet+deactiveren');
    exit;
}
$user = queryOne("SELECT * FROM users WHERE id = ?", [$id]);
if (!canManageUser($user)) {
    header('Location: ' . BASE_URL . '/modules/users/?error=' . urlencode('Dit account hoort (ook) bij een locatie die u niet beheert. Vraag een superadmin.'));
    exit;
}
$newStatus = $user['active'] ? 0 : 1;
execute("UPDATE users SET active = ? WHERE id = ?", [$newStatus, $id]);
logAudit($newStatus ? 'ACTIVATE' : 'DEACTIVATE', 'users', $id, null, ['username' => $user['username']]);
if (!$newStatus) {
    revokeRememberTokens($id);
}
$msg = $newStatus ? 'Gebruiker+geactiveerd' : 'Gebruiker+gedeactiveerd';
header('Location: ' . BASE_URL . '/modules/users/?success=' . $msg);
exit;
