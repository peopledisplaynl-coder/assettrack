<?php
/**
 * "Locatie rechten" on the add and edit user screens. The manager only sees and
 * changes locations of his own, and cannot give more rights than he has.
 */

/** @return array<int, array{can_view: int, can_edit: int}> rights per location id */
function getLocationRights(int $userId): array {
    $rights = [];
    foreach (query("SELECT location_id, can_view, can_edit FROM user_locations WHERE user_id = ?", [$userId]) as $row) {
        $rights[(int)$row['location_id']] = ['can_view' => (int)$row['can_view'], 'can_edit' => (int)$row['can_edit']];
    }
    return $rights;
}

/** Rights as filled in on the form, limited to what the manager may give. */
function postedLocationRights(array $post): array {
    $rights = [];
    foreach (getUserLocations() as $location) {
        $id   = (int)$location['id'];
        $edit = isset($post["location_{$id}_edit"]) && canEditLocation($id) ? 1 : 0;
        $view = isset($post["location_{$id}_view"]) || $edit ? 1 : 0; // bewerken zonder bekijken bestaat niet
        $rights[$id] = ['can_view' => $view, 'can_edit' => $edit];
    }
    return $rights;
}

function saveLocationRights(int $userId, array $rights): void {
    foreach ($rights as $locationId => $r) {
        if ($r['can_view'] || $r['can_edit']) {
            execute("INSERT INTO user_locations (user_id, location_id, can_view, can_edit) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE can_view = VALUES(can_view), can_edit = VALUES(can_edit)",
                [$userId, $locationId, $r['can_view'], $r['can_edit']]);
        } else {
            execute("DELETE FROM user_locations WHERE user_id = ? AND location_id = ?", [$userId, $locationId]);
        }
    }
}

function renderLocationRights(array $rights): void { ?>
            <div class="form-group">
                <input type="hidden" name="location_rights" value="1">
                <label><strong>Locatie rechten:</strong></label>
                <div style="margin-top:10px;">
                    <?php foreach (getUserLocations() as $location): $id = (int)$location['id']; ?>
                    <div style="margin-bottom:10px;padding:10px;border:1px solid #ddd;border-radius:4px;">
                        <strong><?= htmlspecialchars($location['org_name'] . ' - ' . $location['name']) ?></strong><br>
                        <label style="margin-right:20px;">
                            <input type="checkbox" name="location_<?= $id ?>_view" value="1" <?= !empty($rights[$id]['can_view']) ? 'checked' : '' ?>>
                            Kan bekijken
                        </label>
                        <?php if (canEditLocation($id)): ?>
                        <label>
                            <input type="checkbox" name="location_<?= $id ?>_edit" value="1" <?= !empty($rights[$id]['can_edit']) ? 'checked' : '' ?>>
                            Kan bewerken
                        </label>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
<?php }
