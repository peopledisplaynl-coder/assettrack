<?php
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/user_locations.php';
requireLogin();
requirePermission('manage_users');

$id   = (int)($_GET['id'] ?? 0);
$user = queryOne("SELECT * FROM users WHERE id = ?", [$id]);

if (!$user) {
    header('Location: ' . BASE_URL . '/modules/users/?error=Gebruiker+niet+gevonden');
    exit;
}
// Geen accounts met een hogere rol, en geen accounts van locaties die je niet zelf beheert
if (!canManageUser($user)) {
    header('Location: ' . BASE_URL . '/modules/users/?error=' . urlencode('Dit account hoort (ook) bij een locatie die u niet beheert. Vraag een superadmin.'));
    exit;
}

$errors = [];
$data   = $user;
// Je eigen locaties kun je niet wijzigen (je zou jezelf buitensluiten); een superadmin ziet altijd alles.
$canEditRights  = $id !== getUserId() && $user['role'] !== 'superadmin';
$locationRights = getLocationRights($id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Ongeldige CSRF token.';
    } else {
        $data['full_name'] = trim($_POST['full_name'] ?? '');
        $data['username']  = trim($_POST['username'] ?? '');
        $data['email']     = trim($_POST['email'] ?? '');
        $data['role']      = $_POST['role'] ?? 'user';
        $data['active']    = isset($_POST['active']) ? 1 : 0;
        if ($id === getUserId()) {
            // Jezelf degraderen of deactiveren zou je direct buitensluiten.
            $data['role']   = $user['role'];
            $data['active'] = $user['active'];
        }
        $password          = $_POST['password'] ?? '';
        $password2         = $_POST['password2'] ?? '';

        if (!$data['full_name']) $errors[] = 'Volledige naam is verplicht.';
        if (!$data['username'])  $errors[] = 'Gebruikersnaam is verplicht.';
        if (!$data['email'] || !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Geldig e-mailadres is verplicht.';
        if ($password && strlen($password) < 8) $errors[] = 'Wachtwoord moet minimaal 8 tekens zijn.';
        if ($password && $password !== $password2) $errors[] = 'Wachtwoorden komen niet overeen.';
        if (!in_array($data['role'], manageableRoles(), true)) $errors[] = 'U mag deze rol niet toekennen.';

        if (empty($errors)) {
            $existing = queryOne("SELECT id FROM users WHERE (username = ? OR email = ?) AND id != ?", [$data['username'], $data['email'], $id]);
            if ($existing) {
                $errors[] = 'Gebruikersnaam of e-mailadres is al in gebruik.';
            } else {
                if ($password) {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    execute("UPDATE users SET full_name=?, username=?, email=?, password_hash=?, role=?, active=? WHERE id=?",
                        [$data['full_name'], $data['username'], $data['email'], $hash, $data['role'], $data['active'], $id]);
                } else {
                    execute("UPDATE users SET full_name=?, username=?, email=?, role=?, active=? WHERE id=?",
                        [$data['full_name'], $data['username'], $data['email'], $data['role'], $data['active'], $id]);
                }
                $newRights = $canEditRights && isset($_POST['location_rights']) ? postedLocationRights($_POST) : [];
                saveLocationRights($id, $newRights);
                $keep = array_flip(['username', 'full_name', 'email', 'role', 'active']);
                logAudit('UPDATE', 'users', $id,
                    array_intersect_key($user, $keep) + ['locations' => $locationRights],
                    array_intersect_key($data, $keep) + ['locations' => getLocationRights($id), 'password_changed' => $password !== '']);
                if ($password || !$data['active']) {
                    revokeRememberTokens($id);
                }
                if ($password && $id === getUserId()) {
                    $_SESSION['pw_fingerprint'] = passwordFingerprint($hash);
                }
                header('Location: ' . BASE_URL . '/modules/users/?success=Gebruiker+bijgewerkt');
                exit;
            }
        }
    }
}

$pageTitle = 'Gebruiker bewerken';
include __DIR__ . '/../../templates/header.php';
?>
<div class="page-header">
    <h1>Gebruiker bewerken</h1>
    <a href="<?= BASE_URL ?>/modules/users/" class="btn btn-secondary">← Terug</a>
</div>

<?php if ($errors): ?>
<div class="alert alert-danger">
    <ul style="margin:0;padding-left:20px;"><?php foreach ($errors as $e): ?><li><?= htmlspecialchars($e) ?></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
            <div class="form-group">
                <label>Volledige naam *</label>
                <input type="text" name="full_name" class="form-control" value="<?= htmlspecialchars($data['full_name'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label>Gebruikersnaam *</label>
                <input type="text" name="username" class="form-control" value="<?= htmlspecialchars($data['username']) ?>" required>
            </div>
            <div class="form-group">
                <label>E-mailadres *</label>
                <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($data['email']) ?>" required>
            </div>
            <div class="form-group">
                <label>Nieuw wachtwoord (leeg laten = niet wijzigen)</label>
                <input type="password" name="password" class="form-control" minlength="8">
            </div>
            <div class="form-group">
                <label>Wachtwoord bevestigen</label>
                <input type="password" name="password2" class="form-control">
            </div>
            <div class="form-group">
                <label>Rol *</label>
                <select name="role" class="form-control" required>
                    <?php if (getRole() === 'superadmin'): ?>
                    <option value="superadmin" <?= $data['role'] === 'superadmin' ? 'selected' : '' ?>>Superadmin</option>
                    <?php endif; ?>
                    <?php if (in_array('admin', manageableRoles(), true)): ?>
                    <option value="admin"   <?= $data['role'] === 'admin'   ? 'selected' : '' ?>>Admin</option>
                    <?php endif; ?>
                    <option value="user"    <?= $data['role'] === 'user'    ? 'selected' : '' ?>>User</option>
                    <option value="visitor" <?= $data['role'] === 'visitor' ? 'selected' : '' ?>>Visitor</option>
                </select>
            </div>
            <div class="form-group">
                <label><input type="checkbox" name="active" value="1" <?= $data['active'] ? 'checked' : '' ?>> Actief</label>
            </div>
            <?php if ($canEditRights) renderLocationRights($errors && $_POST ? postedLocationRights($_POST) : $locationRights); ?>
            <div style="display:flex;gap:10px;margin-top:20px;">
                <button type="submit" class="btn btn-primary">Opslaan</button>
                <a href="<?= BASE_URL ?>/modules/users/" class="btn btn-secondary">Annuleren</a>
            </div>
        </form>
    </div>
</div>
<?php include __DIR__ . '/../../templates/footer.php'; ?>
