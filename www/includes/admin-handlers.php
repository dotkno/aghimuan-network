<?php
/**
 * admin-handlers.php — POST action handlers for the admin panel
 */

declare(strict_types=1);

require_once __DIR__ . '/admin-config.php';
require_once __DIR__ . '/notifications.php';

function sanitize_post_html($html) {
    $allowed = '<div><br><b><i><u><strong><em><font><span><ol><ul><li><p>';
    $html = strip_tags($html, $allowed);
    $html = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
    $html = preg_replace('/(href|src)\s*=\s*(["\'])\s*javascript:[^"\']*\2/i', '', $html);
    return $html;
}

/**
 * Re-encode an announcement photo into a bounded WebP (max 1600px, q80).
 * Same model as api/creation-upload.php: getimagesize() gates real images,
 * GD re-encode strips EXIF/payloads. Returns the 'uploads/...' web path
 * or false when conversion isn't possible (caller falls back to raw move).
 */
function aghi_admin_convert_photo(string $tmp, string $uploads_dir, array &$upload_debug, string $orig_name) {
    $info = @getimagesize($tmp);
    if ($info === false) {
        return false;
    }
    $loaders = [
        IMAGETYPE_JPEG => 'imagecreatefromjpeg',
        IMAGETYPE_PNG  => 'imagecreatefrompng',
        IMAGETYPE_WEBP => 'imagecreatefromwebp',
    ];
    if (!isset($loaders[$info[2]])) {
        return false;
    }
    $loaderFn = $loaders[$info[2]];
    $src = @$loaderFn($tmp);
    if (!$src) {
        return false;
    }
    $srcW = imagesx($src);
    $srcH = imagesy($src);
    $maxSize = 1600;
    if ($srcW > $maxSize || $srcH > $maxSize) {
        $ratio = min($maxSize / $srcW, $maxSize / $srcH);
        $newW = (int) ($srcW * $ratio);
        $newH = (int) ($srcH * $ratio);
        $dest = imagecreatetruecolor($newW, $newH);
        imagealphablending($dest, false);
        imagesavealpha($dest, true);
        $transparent = imagecolorallocatealpha($dest, 0, 0, 0, 127);
        imagefilledrectangle($dest, 0, 0, $newW, $newH, $transparent);
        imagecopyresampled($dest, $src, 0, 0, 0, 0, $newW, $newH, $srcW, $srcH);
        imagedestroy($src);
        $src = $dest;
    }
    $filename = 'announcement_' . time() . '_' . bin2hex(random_bytes(4)) . '.webp';
    $fullPath = rtrim($uploads_dir, '/') . '/' . $filename;
    if (!@imagewebp($src, $fullPath, 80)) {
        imagedestroy($src);
        $upload_debug[] = "\"$orig_name\" skipped: WebP conversion failed, saved original instead.";
        return false;
    }
    imagedestroy($src);
    return 'uploads/' . $filename;
}

function handle_create_announcement(PDO $pdo): array {
    $upload_debug = [];
    $text = sanitize_post_html(trim($_POST['content'] ?? ''));
    $images = [];

    $poster_user_id = null;
    $poster_username = null;
    $poster_pfp_id = null;
    $requested_poster_id = (int) ($_POST['post_as_user_id'] ?? 0);
    if ($requested_poster_id > 0) {
        // Keep in sync with POSTABLE_ROLES in admin-config.php —
        // FACULTY is intentionally excluded (display-only identity).
        $poster_check = $pdo->prepare(
            "SELECT id, username, pfp_id FROM users WHERE id = :id AND main_role IN ('CLUB ADVISER', 'OFFICER', 'COMMITTEE MEMBER')"
        );
        $poster_check->execute([':id' => $requested_poster_id]);
        $poster_row = $poster_check->fetch();
        if ($poster_row) {
            $poster_user_id = (int) $poster_row['id'];
            $poster_username = $poster_row['username'];
            $poster_pfp_id = $poster_row['pfp_id'];
        }
    }

    $uploads_dir = __DIR__ . '/../uploads';
    if (!is_dir($uploads_dir)) {
        mkdir($uploads_dir, 0755, true);
    }

    if (!is_writable($uploads_dir)) {
        $upload_debug[] = "uploads/ directory is not writable (path: $uploads_dir). Fix folder permissions (chmod 755 or 775) or ownership on the server.";
    }

    if (empty($_FILES['images']) || empty($_FILES['images']['name'][0])) {
        $post_max = ini_get('post_max_size');
        $upload_max = ini_get('upload_max_filesize');
        $upload_debug[] = "No files arrived in \$_FILES at all. This usually means the total upload size exceeded post_max_size (currently: $post_max) or the server's request size limit, even if each individual photo was under upload_max_filesize (currently: $upload_max). If you selected several photos at once, try posting fewer at a time, or raise post_max_size / upload_max_filesize in php.ini.";
    }

    $php_upload_errors = [
        UPLOAD_ERR_INI_SIZE   => 'File exceeds upload_max_filesize in php.ini',
        UPLOAD_ERR_FORM_SIZE  => 'File exceeds MAX_FILE_SIZE specified in the form',
        UPLOAD_ERR_PARTIAL    => 'File was only partially uploaded',
        UPLOAD_ERR_NO_FILE    => 'No file was uploaded',
        UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder on the server',
        UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
        UPLOAD_ERR_EXTENSION  => 'A PHP extension stopped the file upload',
    ];

    if (isset($_FILES['images']) && is_array($_FILES['images']['name'])) {
        $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        $file_count = count($_FILES['images']['name']);

        for ($i = 0; $i < $file_count; $i++) {
            $orig_name = $_FILES['images']['name'][$i];
            $err_code = $_FILES['images']['error'][$i];

            if ($err_code !== UPLOAD_ERR_OK) {
                $reason = $php_upload_errors[$err_code] ?? "Unknown upload error (code $err_code)";
                $upload_debug[] = "\"$orig_name\" failed: $reason";
                continue;
            }

            $tmp = $_FILES['images']['tmp_name'][$i];
            $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));

            if (!in_array($ext, $allowed)) {
                $upload_debug[] = "\"$orig_name\" skipped: file extension \".$ext\" is not in the allowed list (jpg, jpeg, png, gif, webp).";
                continue;
            }

            $filename = 'announcement_' . time() . '_' . $i . '_' . rand(100, 999) . '.' . $ext;
            $destination = $uploads_dir . '/' . $filename;

            // Photos: re-encode through GD into a bounded WebP (same pipeline
            // as api/creation-upload.php) so announcement galleries stay fast.
            // GIFs are kept as-is to preserve animation.
            $converted = false;
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) && extension_loaded('gd')) {
                $converted = aghi_admin_convert_photo($tmp, $uploads_dir, $upload_debug, $orig_name);
            }
            if ($converted !== false) {
                $images[] = $converted;
            } elseif (move_uploaded_file($tmp, $destination)) {
                $images[] = 'uploads/' . $filename;
            } else {
                $upload_debug[] = "\"$orig_name\" failed: move_uploaded_file() could not write to $destination. Check that uploads/ is writable by the web server user.";
            }
        }
    }

    if ($text !== '' || !empty($images)) {
        $json_file = __DIR__ . '/../announcements.json';
        $data = file_exists($json_file) ? json_decode(file_get_contents($json_file), true) : [];
        if (!is_array($data)) $data = [];

        $new_post = [
            'id' => time(),
            'timestamp' => time(),
            'date_formatted' => date('F j, Y, g:i a'),
            'text' => $text,
            'images' => $images,
            'poster_user_id' => $poster_user_id,
            'poster_username' => $poster_username,
            'poster_pfp_id' => $poster_pfp_id
        ];

        array_unshift($data, $new_post);
        file_put_contents($json_file, json_encode($data, JSON_PRETTY_PRINT));
        
        $success = 'Announcement posted successfully.';
        if (!empty($upload_debug)) {
            $success .= ' (but see upload warnings below — ' . count($images) . ' of ' . (isset($file_count) ? $file_count : 0) . ' photos actually saved)';
        }
        return ['success' => $success, 'upload_debug' => $upload_debug];
    }
    
    return ['upload_debug' => $upload_debug];
}

function handle_delete_announcement(PDO $pdo): string {
    $delete_id = intval($_POST['post_id'] ?? 0);
    $json_file = __DIR__ . '/../announcements.json';
    $data = file_exists($json_file) ? json_decode(file_get_contents($json_file), true) : [];

    if (is_array($data)) {
        $updated_data = [];
        foreach ($data as $post) {
            if ($post['id'] == $delete_id) {
                $imgs_to_delete = [];
                if (!empty($post['images']) && is_array($post['images'])) {
                    $imgs_to_delete = $post['images'];
                } elseif (!empty($post['image'])) {
                    $imgs_to_delete = [$post['image']];
                }

                foreach ($imgs_to_delete as $img_path) {
                    $full_path = __DIR__ . '/../' . $img_path;
                    if (file_exists($full_path)) {
                        unlink($full_path);
                    }
                }
            } else {
                $updated_data[] = $post;
            }
        }
        file_put_contents($json_file, json_encode($updated_data, JSON_PRETTY_PRINT));

        $stmt = $pdo->prepare('DELETE FROM comments WHERE post_id = :post_id');
        $stmt->execute([':post_id' => $delete_id]);

        return 'Announcement deleted.';
    }
    return '';
}

function handle_toggle_pin(): string {
    $pin_id = intval($_POST['post_id'] ?? 0);
    $json_file = __DIR__ . '/../announcements.json';
    $data = file_exists($json_file) ? json_decode(file_get_contents($json_file), true) : [];

    if (is_array($data)) {
        $found = false;
        foreach ($data as &$post) {
            if ($post['id'] == $pin_id) {
                $post['pinned'] = empty($post['pinned']);
                $post['pinned_at'] = $post['pinned'] ? time() : null;
                $found = true;
                break;
            }
        }
        unset($post);

        if ($found) {
            file_put_contents($json_file, json_encode($data, JSON_PRETTY_PRINT));
            return 'Announcement pin updated.';
        }
    }
    return '';
}

function handle_create_event(): array {
    $ev_title = trim($_POST['event_title'] ?? '');
    $ev_date = trim($_POST['event_date'] ?? '');
    $ev_time = trim($_POST['event_time'] ?? '');
    $ev_location = trim($_POST['event_location'] ?? '');

    if ($ev_title === '' || $ev_date === '') {
        return ['error' => 'Event title and date are required.'];
    } else {
        $events_file = __DIR__ . '/../events.json';
        $events_data = file_exists($events_file) ? json_decode(file_get_contents($events_file), true) : [];
        if (!is_array($events_data)) $events_data = [];

        $new_event = [
            'id' => time() . rand(100, 999),
            'title' => $ev_title,
            'date' => $ev_date,
            'time' => $ev_time,
            'location' => $ev_location
        ];

        $events_data[] = $new_event;
        usort($events_data, fn($a, $b) => strcmp($a['date'], $b['date']));
        file_put_contents($events_file, json_encode($events_data, JSON_PRETTY_PRINT));
        return ['success' => 'Event added successfully.'];
    }
}

function handle_delete_event(): string {
    $delete_event_id = $_POST['event_id'] ?? '';
    $events_file = __DIR__ . '/../events.json';
    $events_data = file_exists($events_file) ? json_decode(file_get_contents($events_file), true) : [];

    if (is_array($events_data)) {
        $events_data = array_values(array_filter($events_data, fn($e) => (string)($e['id'] ?? '') !== (string)$delete_event_id));
        file_put_contents($events_file, json_encode($events_data, JSON_PRETTY_PRINT));
        return 'Event deleted.';
    }
    return '';
}

function handle_create_custom_role(PDO $pdo): array {
    $role_name = trim($_POST['role_name'] ?? '');
    $color1    = trim($_POST['role_color1'] ?? '#3096C7');
    $color2    = trim($_POST['role_color2'] ?? '');
    $isGradient = isset($_POST['role_is_gradient']) && $color2 !== '';
    $textColor = ($_POST['role_text_color'] ?? 'white') === 'black' ? '#111111' : '#ffffff';

    if ($role_name === '') {
        return ['error' => 'Role name is required.'];
    } elseif (!preg_match('/^#[0-9a-fA-F]{6}$/', $color1) || ($isGradient && !preg_match('/^#[0-9a-fA-F]{6}$/', $color2))) {
        return ['error' => 'Invalid color value.'];
    } else {
        $colorCss = $isGradient ? "linear-gradient(90deg, {$color1}, {$color2})" : $color1;
        try {
            $stmt = $pdo->prepare('INSERT INTO custom_roles (name, color_css, text_color) VALUES (:n, :c, :t)');
            $stmt->execute([':n' => $role_name, ':c' => $colorCss, ':t' => $textColor]);
            return ['success' => 'Custom role "' . $role_name . '" created.'];
        } catch (PDOException $e) {
            return ['error' => 'A role with that name already exists.'];
        }
    }
}

function handle_delete_custom_role(PDO $pdo): string {
    $roleId = (int) ($_POST['role_id'] ?? 0);
    if ($roleId > 0) {
        $stmt = $pdo->prepare('DELETE FROM custom_roles WHERE id = :id');
        $stmt->execute([':id' => $roleId]);
        return 'Custom role deleted.';
    }
    return '';
}

function handle_update_user_role(PDO $pdo): array {
    $userId   = (int) ($_POST['user_id'] ?? 0);
    $mainRole = $_POST['main_role'] ?? 'MEMBER';

    if ($userId <= 0) {
        return ['error' => 'No user selected.'];
    } elseif (!in_array($mainRole, MAIN_ROLES, true)) {
        return ['error' => 'Invalid main role.'];
    } else {
        // Free-text title: any non-MEMBER role may carry an admin-typed
        // sub_role (≤40 chars) with SUB_ROLES_BY_MAIN as suggestions only.
        // Blank input falls back to the first suggestion (e.g. Faculty).
        // MEMBER always stores NULL. Grade/strand/club are allowed on EVERY
        // role (including CLUB ADVISER and FACULTY) — all optional.
        $subRole = null;
        $grade   = null;
        $strand  = null;
        $club    = null;

        if ($mainRole !== 'MEMBER') {
            $requestedSub = trim((string) ($_POST['sub_role'] ?? ''));
            $requestedSub = preg_replace('/\s+/', ' ', $requestedSub);
            if ($requestedSub !== '') {
                $subRole = mb_substr($requestedSub, 0, 40);
            } else {
                $suggestions = SUB_ROLES_BY_MAIN[$mainRole] ?? [];
                $subRole = $suggestions[0] ?? null;
            }
        }

        $grade  = $_POST['grade'] ?? '';
        $strand = $_POST['strand'] ?? '';
        $club   = trim($_POST['club'] ?? '');
        if (!in_array($grade, GRADES, true)) $grade = null;
        if (!in_array($strand, STRANDS, true)) $strand = null;
        $allClubs = array_merge(CLUBS['Non-academic'], CLUBS['Academic']);
        if ($club === '' || !in_array($club, $allClubs, true)) $club = null;

        $stmt = $pdo->prepare(
            'UPDATE users SET main_role = :mr, sub_role = :sr, grade = :g, strand = :s, club = :c, updated_at = datetime(\'now\') WHERE id = :id'
        );
        $stmt->execute([
            ':mr' => $mainRole, ':sr' => $subRole, ':g' => $grade, ':s' => $strand, ':c' => $club, ':id' => $userId,
        ]);

        $pdo->prepare('DELETE FROM user_custom_roles WHERE user_id = :id')->execute([':id' => $userId]);
        $customIds = $_POST['custom_role_ids'] ?? [];
        if (is_array($customIds) && !empty($customIds)) {
            $insertRole = $pdo->prepare('INSERT INTO user_custom_roles (user_id, role_id) VALUES (:u, :r)');
            foreach ($customIds as $rid) {
                $rid = (int) $rid;
                if ($rid > 0) {
                    $insertRole->execute([':u' => $userId, ':r' => $rid]);
                }
            }
        }

        return ['success' => 'Role updated.'];
    }
}

function handle_delete_user(PDO $pdo): array {
    $targetId = (int) ($_POST['user_id'] ?? 0);

    $stmt = $pdo->prepare('SELECT id, username, ip_address FROM users WHERE id = :id');
    $stmt->execute([':id' => $targetId]);
    $target = $stmt->fetch();

    if (!$target) {
        return ['error' => 'That account no longer exists.'];
    } else {
        $commentIdsStmt = $pdo->prepare('SELECT id FROM comments WHERE user_id = :id');
        $commentIdsStmt->execute([':id' => $targetId]);
        $commentIds = $commentIdsStmt->fetchAll(PDO::FETCH_COLUMN);

        $dmIdsStmt = $pdo->prepare('SELECT id FROM direct_messages WHERE sender_id = :id OR recipient_id = :id');
        $dmIdsStmt->execute([':id' => $targetId]);
        $dmIds = $dmIdsStmt->fetchAll(PDO::FETCH_COLUMN);

        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $targetId]);

            if (!empty($commentIds)) {
                $placeholders = implode(',', array_fill(0, count($commentIds), '?'));
                $pdo->prepare("DELETE FROM reactions WHERE target_type = 'comment' AND target_id IN ($placeholders)")
                    ->execute($commentIds);
            }
            if (!empty($dmIds)) {
                $placeholders = implode(',', array_fill(0, count($dmIds), '?'));
                $pdo->prepare("DELETE FROM reactions WHERE target_type = 'dm_message' AND target_id IN ($placeholders)")
                    ->execute($dmIds);
            }

            $pdo->commit();
            return [
                'success' => 'Account "' . $target['username'] . '" deleted.',
                'deleted_user_ip' => $target['ip_address'],
                'deleted_user_username' => $target['username']
            ];
        } catch (PDOException $e) {
            $pdo->rollBack();
            return ['error' => 'Failed to delete account: ' . $e->getMessage()];
        }
    }
}

function handle_ban_ip(PDO $pdo): array {
    $me_check = current_admin();
    $banIp = trim($_POST['ip_address'] ?? '');
    $banReason = trim($_POST['ban_reason'] ?? '');

    if ($banIp === '' || $banIp === 'Unknown') {
        return ['error' => 'No IP address on file for that account — nothing to ban.'];
    } else {
        try {
            $stmt = $pdo->prepare('INSERT INTO banned_ips (ip_address, reason, banned_by) VALUES (:ip, :r, :b)');
            $stmt->execute([
                ':ip' => $banIp,
                ':r'  => $banReason !== '' ? $banReason : null,
                ':b'  => $me_check['username'] ?? null,
            ]);
            return ['success' => 'IP address ' . htmlspecialchars($banIp) . ' banned from signing up.'];
        } catch (PDOException $e) {
            return ['error' => 'That IP is already banned.'];
        }
    }
}

function handle_unban_ip(PDO $pdo): string {
    $banId = (int) ($_POST['ban_id'] ?? 0);
    $pdo->prepare('DELETE FROM banned_ips WHERE id = :id')->execute([':id' => $banId]);
    return 'IP address unbanned.';
}

function handle_create_admin(PDO $pdo): array {
    $me_check = current_admin();
    if (!$me_check['is_main']) {
        return ['error' => 'Only the main account can add admin accounts.'];
    } else {
        $newUser = trim($_POST['new_admin_username'] ?? '');
        $newPass = $_POST['new_admin_password'] ?? '';

        if ($newUser === '' || $newPass === '') {
            return ['error' => 'Username and password are required.'];
        } elseif (strlen($newPass) < 6) {
            return ['error' => 'Password must be at least 6 characters.'];
        } else {
            try {
                $stmt = $pdo->prepare('INSERT INTO admin_accounts (username, password_hash, is_main) VALUES (:u, :p, 0)');
                $stmt->execute([':u' => $newUser, ':p' => password_hash($newPass, PASSWORD_DEFAULT)]);
                return ['success' => 'Admin account "' . htmlspecialchars($newUser) . '" created.'];
            } catch (PDOException $e) {
                return ['error' => 'That username is already taken.'];
            }
        }
    }
}

function handle_delete_admin(PDO $pdo): array {
    $me_check = current_admin();
    if (!$me_check['is_main']) {
        return ['error' => 'Only the main account can remove admin accounts.'];
    } else {
        $delId = (int) ($_POST['admin_id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM admin_accounts WHERE id = :id');
        $stmt->execute([':id' => $delId]);
        $target = $stmt->fetch();

        if (!$target) {
            return ['error' => 'Admin account not found.'];
        } elseif ((int) $target['is_main'] === 1) {
            return ['error' => 'The main account cannot be removed.'];
        } else {
            $pdo->prepare('DELETE FROM admin_accounts WHERE id = :id')->execute([':id' => $delId]);
            return ['success' => 'Admin account removed.'];
        }
    }
}

function handle_change_password(PDO $pdo): array {
    $me_check = current_admin();
    $current = $_POST['current_password'] ?? '';
    $new = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    $stmt = $pdo->prepare('SELECT password_hash FROM admin_accounts WHERE id = :id');
    $stmt->execute([':id' => $me_check['id']]);
    $row = $stmt->fetch();

    if (!$row || !password_verify($current, $row['password_hash'])) {
        return ['error' => 'Current password is incorrect.'];
    } elseif (strlen($new) < 6) {
        return ['error' => 'New password must be at least 6 characters.'];
    } elseif ($new !== $confirm) {
        return ['error' => 'New passwords do not match.'];
    } else {
        $pdo->prepare('UPDATE admin_accounts SET password_hash = :p WHERE id = :id')
            ->execute([':p' => password_hash($new, PASSWORD_DEFAULT), ':id' => $me_check['id']]);
        return ['success' => 'Password updated.'];
    }
}

/**
 * Notify a creation's submitter (+ collaborators, if any) about a review
 * decision. Best-effort: a failed insert must never block moderation.
 */
function notify_creation_people(PDO $pdo, array $row, string $type, string $submitterText, string $collabText, ?string $reason = null): void {
    $targets = [(int) $row['submitted_by'] => $submitterText];
    $decoded = json_decode($row['collaborators'] ?? '[]', true);
    if (is_array($decoded)) {
        foreach ($decoded as $cid) {
            $cid = (int) $cid;
            if ($cid > 0 && $cid !== (int) $row['submitted_by']) {
                $targets[$cid] = $collabText;
            }
        }
    }
    foreach ($targets as $uid => $text) {
        try {
            create_notification($pdo, $uid, $type, null, [
                'text' => $text,
                'title' => $row['title'],
                'reason' => $reason,
                'creationId' => (int) $row['id'],
            ]);
        } catch (PDOException $e) {
        }
    }
}

function handle_creation_review(PDO $pdo): array {
    $creationId = (int) ($_POST['creation_id'] ?? 0);
    $decision = $_POST['decision'] ?? '';
    $reason = trim($_POST['rejection_reason'] ?? '');

    if ($creationId <= 0) {
        return ['error' => 'No creation selected.'];
    }
    if (!in_array($decision, ['approve', 'reject'], true)) {
        return ['error' => 'Invalid review decision.'];
    }

    $stmt = $pdo->prepare('SELECT id, title, status, submitted_by, collaborators FROM creations WHERE id = :id');
    $stmt->execute([':id' => $creationId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['error' => 'That creation no longer exists.'];
    }

    if ($decision === 'approve') {
        $pdo->prepare(
            "UPDATE creations SET status = 'approved', rejection_reason = NULL, updated_at = datetime('now') WHERE id = :id"
        )->execute([':id' => $creationId]);
        notify_creation_people(
            $pdo,
            $row,
            'creation_approved',
            'Your project "' . $row['title'] . '" was approved and is now live in the Creations Hub.',
            '"' . $row['title'] . '", a project you collaborated on, was approved and is now live in the Creations Hub.'
        );
        return ['success' => 'Creation "' . $row['title'] . '" approved — it is now live in the hub.'];
    }

    $pdo->prepare(
        "UPDATE creations SET status = 'rejected', rejection_reason = :r, updated_at = datetime('now') WHERE id = :id"
    )->execute([':id' => $creationId, ':r' => $reason !== '' ? $reason : null]);
    $reasonSuffix = $reason !== ''
        ? ' Reason given: "' . $reason . '".'
        : ' You can revise and resubmit.';
    notify_creation_people(
        $pdo,
        $row,
        'creation_rejected',
        'Your project "' . $row['title'] . '" was not approved.' . $reasonSuffix,
        '"' . $row['title'] . '", a project you collaborated on, was not approved.' . $reasonSuffix,
        $reason !== '' ? $reason : null
    );
    return ['success' => 'Creation "' . $row['title'] . '" rejected.'];
}

function handle_creation_feature(PDO $pdo): array {
    $creationId = (int) ($_POST['creation_id'] ?? 0);
    $period = $_POST['featured_period'] ?? '';
    $award = trim($_POST['award'] ?? '');

    if ($creationId <= 0) {
        return ['error' => 'No creation selected.'];
    }

    $stmt = $pdo->prepare('SELECT id, title, status FROM creations WHERE id = :id');
    $stmt->execute([':id' => $creationId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['error' => 'That creation no longer exists.'];
    }
    if ($row['status'] !== 'approved') {
        return ['error' => 'Only approved creations can be featured. Approve it first.'];
    }

    // Empty period = unfeature. Also drop the award label if it was just the
    // auto-derived "Creation of the <Period>" text so it doesn't linger on
    // a non-featured entry; a custom award label is kept.
    if ($period === '' || $period === 'none') {
        $pdo->prepare(
            "UPDATE creations
             SET featured_period = NULL, featured_at = NULL,
                 award = CASE WHEN award LIKE 'Creation of the %' THEN NULL ELSE award END,
                 updated_at = datetime('now')
             WHERE id = :id"
        )->execute([':id' => $creationId]);
        return ['success' => 'Creation "' . $row['title'] . '" removed from the spotlight.'];
    }

    if (!in_array($period, ['week', 'month', 'year'], true)) {
        return ['error' => 'Invalid spotlight period.'];
    }
    if (mb_strlen($award) > 80) {
        return ['error' => 'Award label is too long (max 80 characters).'];
    }

    $pdo->prepare(
        "UPDATE creations
         SET featured_period = :p, featured_at = datetime('now'), award = :a, updated_at = datetime('now')
         WHERE id = :id"
    )->execute([':id' => $creationId, ':p' => $period, ':a' => $award !== '' ? $award : null]);
    return ['success' => 'Creation "' . $row['title'] . '" is now featured as creation of the ' . $period . '.'];
}

function handle_creation_delete(PDO $pdo): array {
    $creationId = (int) ($_POST['creation_id'] ?? 0);
    if ($creationId <= 0) {
        return ['error' => 'No creation selected.'];
    }

    $stmt = $pdo->prepare('SELECT id, title, media_urls FROM creations WHERE id = :id');
    $stmt->execute([':id' => $creationId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['error' => 'That creation no longer exists.'];
    }

    // Remove orphaned upload files so deleted entries leave nothing behind.
    $mediaUrls = json_decode($row['media_urls'] ?? '[]', true);
    if (is_array($mediaUrls)) {
        foreach ($mediaUrls as $u) {
            if (!is_string($u) || !str_starts_with($u, '/uploads/creations/') || str_contains($u, '..')) {
                continue;
            }
            $uploadsBase = realpath(__DIR__ . '/../uploads/creations');
            $full = $uploadsBase ? realpath($uploadsBase . '/' . basename($u)) : false;
            if ($full && $uploadsBase && str_starts_with($full, $uploadsBase) && is_file($full)) {
                @unlink($full);
            }
        }
    }

    $pdo->prepare('DELETE FROM creations WHERE id = :id')->execute([':id' => $creationId]);
    return ['success' => 'Creation "' . $row['title'] . '" deleted.'];
}

/**
 * Notify a resource's suggester about a review decision. Best-effort: a
 * failed insert must never block moderation. Staff-seeded rows (NULL
 * submitted_by) have nobody to notify.
 */
function notify_resource_suggester(PDO $pdo, array $row, string $type, string $text, ?string $reason = null): void {
    $uid = isset($row['submitted_by']) ? (int) $row['submitted_by'] : 0;
    if ($uid <= 0) {
        return;
    }
    try {
        create_notification($pdo, $uid, $type, null, [
            'text' => $text,
            'title' => $row['title'],
            'reason' => $reason,
            'resourceId' => (int) $row['id'],
        ]);
    } catch (PDOException $e) {
    }
}

function handle_resource_review(PDO $pdo): array {
    $resourceId = (int) ($_POST['resource_id'] ?? 0);
    $decision = $_POST['decision'] ?? '';
    $reason = trim($_POST['rejection_reason'] ?? '');

    if ($resourceId <= 0) {
        return ['error' => 'No resource selected.'];
    }
    if (!in_array($decision, ['approve', 'reject'], true)) {
        return ['error' => 'Invalid review decision.'];
    }

    $stmt = $pdo->prepare('SELECT id, title, status, submitted_by FROM resources WHERE id = :id');
    $stmt->execute([':id' => $resourceId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['error' => 'That resource no longer exists.'];
    }

    if ($decision === 'approve') {
        $pdo->prepare(
            "UPDATE resources SET status = 'approved', rejection_reason = NULL, updated_at = datetime('now') WHERE id = :id"
        )->execute([':id' => $resourceId]);
        notify_resource_suggester(
            $pdo,
            $row,
            'resource_approved',
            'Your suggestion "' . $row['title'] . '" was approved and is now live in the Resource Hub.'
        );
        return ['success' => 'Resource "' . $row['title'] . '" approved — it is now live in the hub.'];
    }

    $pdo->prepare(
        "UPDATE resources SET status = 'rejected', rejection_reason = :r, updated_at = datetime('now') WHERE id = :id"
    )->execute([':id' => $resourceId, ':r' => $reason !== '' ? $reason : null]);
    $reasonSuffix = $reason !== ''
        ? ' Reason given: "' . $reason . '".'
        : ' You can revise and suggest it again.';
    notify_resource_suggester(
        $pdo,
        $row,
        'resource_rejected',
        'Your suggestion "' . $row['title'] . '" was not approved.' . $reasonSuffix,
        $reason !== '' ? $reason : null
    );
    return ['success' => 'Resource "' . $row['title'] . '" rejected.'];
}

function handle_resource_feature(PDO $pdo): array {
    $resourceId = (int) ($_POST['resource_id'] ?? 0);
    $featured = $_POST['featured'] ?? '';

    if ($resourceId <= 0) {
        return ['error' => 'No resource selected.'];
    }

    $stmt = $pdo->prepare('SELECT id, title, status, featured FROM resources WHERE id = :id');
    $stmt->execute([':id' => $resourceId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['error' => 'That resource no longer exists.'];
    }
    if ($row['status'] !== 'approved') {
        return ['error' => 'Only approved resources can be featured. Approve it first.'];
    }

    if ($featured === '' || $featured === 'none' || $featured === '0') {
        $pdo->prepare(
            "UPDATE resources
             SET featured = 0, featured_at = NULL, updated_at = datetime('now')
             WHERE id = :id"
        )->execute([':id' => $resourceId]);
        return ['success' => 'Resource "' . $row['title'] . '" removed from staff picks.'];
    }

    $pdo->prepare(
        "UPDATE resources
         SET featured = 1, featured_at = datetime('now'), updated_at = datetime('now')
         WHERE id = :id"
    )->execute([':id' => $resourceId]);
    return ['success' => 'Resource "' . $row['title'] . '" is now a staff pick.'];
}

function handle_resource_delete(PDO $pdo): array {
    $resourceId = (int) ($_POST['resource_id'] ?? 0);
    if ($resourceId <= 0) {
        return ['error' => 'No resource selected.'];
    }

    $stmt = $pdo->prepare('SELECT id, title, image_url FROM resources WHERE id = :id');
    $stmt->execute([':id' => $resourceId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['error' => 'That resource no longer exists.'];
    }

    // Favorites cascade via the resource_favorites foreign key — no orphans.
    // Cover images are files, not rows — remove the file too.
    require_once __DIR__ . '/resources-lib.php';
    $pdo->prepare('DELETE FROM resources WHERE id = :id')->execute([':id' => $resourceId]);
    delete_resource_image($row['image_url'] ?? null);
    return ['success' => 'Resource "' . $row['title'] . '" deleted.'];
}

function handle_resource_image(PDO $pdo): array {
    require_once __DIR__ . '/resources-lib.php';

    $resourceId = (int) ($_POST['resource_id'] ?? 0);
    $imageAction = $_POST['image_action'] ?? '';
    if ($resourceId <= 0) {
        return ['error' => 'No resource selected.'];
    }
    if (!in_array($imageAction, ['replace', 'remove'], true)) {
        return ['error' => 'Invalid cover image action.'];
    }

    $stmt = $pdo->prepare('SELECT id, title, image_url FROM resources WHERE id = :id');
    $stmt->execute([':id' => $resourceId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['error' => 'That resource no longer exists.'];
    }
    $oldUrl = $row['image_url'] ?? null;

    if ($imageAction === 'remove') {
        $pdo->prepare(
            "UPDATE resources SET image_url = NULL, updated_at = datetime('now') WHERE id = :id"
        )->execute([':id' => $resourceId]);
        delete_resource_image($oldUrl);
        return ['success' => 'Cover image removed from "' . $row['title'] . '".'];
    }

    if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
        return ['error' => 'No image uploaded.'];
    }
    try {
        $newUrl = save_resource_image($_FILES['image']);
    } catch (RuntimeException $e) {
        return ['error' => $e->getMessage()];
    }
    if ($newUrl === null) {
        return ['error' => 'No image uploaded.'];
    }
    $pdo->prepare(
        "UPDATE resources SET image_url = :image_url, updated_at = datetime('now') WHERE id = :id"
    )->execute([':image_url' => $newUrl, ':id' => $resourceId]);
    delete_resource_image($oldUrl);
    return ['success' => 'Cover image updated for "' . $row['title'] . '".'];
}

function handle_resource_seed(PDO $pdo): array {
    require_once __DIR__ . '/resources-lib.php';

    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $category = trim($_POST['category'] ?? 'other');
    $resType = trim($_POST['type'] ?? 'website');
    $urlInput = trim($_POST['url'] ?? '');
    $tagsInput = trim($_POST['tags'] ?? '');

    if ($title === '' || mb_strlen($title) > RESOURCE_MAX_TITLE_LENGTH) {
        return ['error' => 'Title is required (max ' . RESOURCE_MAX_TITLE_LENGTH . ' characters).'];
    }
    if ($description === '' || mb_strlen($description) > RESOURCE_MAX_DESCRIPTION_LENGTH) {
        return ['error' => 'Description is required (max ' . RESOURCE_MAX_DESCRIPTION_LENGTH . ' characters).'];
    }
    if (!in_array($category, RESOURCE_CATEGORIES, true)) {
        return ['error' => 'Invalid category.'];
    }
    if (!in_array($resType, RESOURCE_TYPES, true)) {
        return ['error' => 'Invalid type.'];
    }
    $urlNorm = normalize_resource_url($urlInput);
    if ($urlNorm === null) {
        return ['error' => 'Link must be a valid http(s) URL.'];
    }

    $dup = $pdo->prepare('SELECT id, status FROM resources WHERE url_norm = :n');
    $dup->execute([':n' => $urlNorm]);
    if ($existing = $dup->fetch()) {
        return ['error' => 'That link is already in the hub (status: ' . $existing['status'] . ').'];
    }

    $tags = array_values(array_filter(array_map(
        fn($t) => mb_substr(trim((string) $t), 0, RESOURCE_MAX_TAG_LENGTH),
        array_slice(explode(',', $tagsInput), 0, RESOURCE_MAX_TAGS)
    ), fn($t) => $t !== ''));

    // Optional cover image, uploaded inline with the seed form. Validated
    // last so a bad file never orphans itself on disk.
    $imageUrl = null;
    if (isset($_FILES['image']) && is_array($_FILES['image'])) {
        try {
            $imageUrl = save_resource_image($_FILES['image']);
        } catch (RuntimeException $e) {
            return ['error' => $e->getMessage()];
        }
    }

    // Staff-seeded rows go live immediately with no suggester attached.
    $pdo->prepare(
        "INSERT INTO resources
            (title, description, category, type, url, url_norm, tags, image_url,
             submitted_by, status, created_at, updated_at)
         VALUES (:title, :description, :category, :type, :url, :url_norm, :tags, :image_url,
             NULL, 'approved', datetime('now'), datetime('now'))"
    )->execute([
        ':title' => $title,
        ':description' => $description,
        ':category' => $category,
        ':type' => $resType,
        ':url' => $urlInput,
        ':url_norm' => $urlNorm,
        ':tags' => !empty($tags) ? json_encode(array_values($tags)) : null,
        ':image_url' => $imageUrl,
    ]);
    return ['success' => 'Resource "' . $title . '" added to the hub.'];
}

function handle_intervention_toggle(PDO $pdo): array {
    require_once __DIR__ . '/intervention-lib.php';
    $enabled = ($_POST['page_enabled'] ?? '0') === '1';
    $notice = mb_substr(trim($_POST['page_notice'] ?? ''), 0, 500);
    intervention_save_status($pdo, $enabled, $notice);
    return ['success' => $enabled
        ? 'Intervention Program is now LIVE in the library.'
        : 'Intervention Program paused — public access hidden, all data kept.'];
}

function handle_intervention_test_save(PDO $pdo): array {
    require_once __DIR__ . '/intervention-lib.php';

    $testId = (int) ($_POST['test_id'] ?? 0);
    $slug = mb_strtolower(trim($_POST['slug'] ?? ''));
    $title = trim($_POST['title'] ?? '');
    $subject = strtoupper(trim($_POST['subject'] ?? ''));
    $gradeLabel = strtoupper(trim($_POST['grade_label'] ?? ''));
    $part = (int) ($_POST['part'] ?? 1);
    $passingScore = (int) ($_POST['passing_score'] ?? 0);
    $maxAttempts = (int) ($_POST['max_attempts'] ?? 0);
    $isActive = isset($_POST['is_active']) ? 1 : 0;

    if (!preg_match('/^[a-z0-9][a-z0-9\-]{0,39}$/', $slug)) {
        return ['error' => 'Slug must be 1–40 chars: lowercase letters, numbers, dashes.'];
    }
    if ($title === '' || mb_strlen($title) > 120) {
        return ['error' => 'Title is required (max 120 characters).'];
    }
    if (!in_array($subject, INTERVENTION_SUBJECTS, true)) {
        return ['error' => 'Invalid subject.'];
    }
    if (!in_array($gradeLabel, INTERVENTION_GRADES, true)) {
        return ['error' => 'Invalid grade label.'];
    }
    if ($part < 1 || $part > 9) {
        return ['error' => 'Part must be 1–9.'];
    }
    if ($passingScore < 0 || $passingScore > 200) {
        return ['error' => 'Passing score must be 0–200.'];
    }
    if ($maxAttempts < 0 || $maxAttempts > 99) {
        return ['error' => 'Max attempts must be 0–99 (0 = unlimited).'];
    }

    $parsed = intervention_parse_questions_text((string) ($_POST['questions_text'] ?? ''));
    if (isset($parsed['error'])) {
        return ['error' => $parsed['error']];
    }
    $questions = $parsed['questions'];

    $dup = $pdo->prepare('SELECT id FROM intervention_tests WHERE slug = :s AND id != :id');
    $dup->execute([':s' => $slug, ':id' => $testId]);
    if ($dup->fetch()) {
        return ['error' => 'That slug is already used by another test.'];
    }

    if ($testId > 0) {
        $stmt = $pdo->prepare('SELECT id FROM intervention_tests WHERE id = :id');
        $stmt->execute([':id' => $testId]);
        if (!$stmt->fetch()) {
            return ['error' => 'That test no longer exists.'];
        }
        $pdo->prepare(
            "UPDATE intervention_tests SET slug = :slug, title = :title, subject = :subject,
                grade_label = :grade, part = :part, passing_score = :passing, max_attempts = :maxa,
                total_questions = :total, is_active = :active, updated_at = datetime('now')
             WHERE id = :id"
        )->execute([
            ':slug' => $slug, ':title' => $title, ':subject' => $subject, ':grade' => $gradeLabel,
            ':part' => $part, ':passing' => $passingScore, ':maxa' => $maxAttempts,
            ':total' => count($questions), ':active' => $isActive, ':id' => $testId,
        ]);
    } else {
        $pdo->prepare(
            "INSERT INTO intervention_tests
                (slug, title, subject, grade_label, part, passing_score, max_attempts, total_questions, is_active)
             VALUES (:slug, :title, :subject, :grade, :part, :passing, :maxa, :total, :active)"
        )->execute([
            ':slug' => $slug, ':title' => $title, ':subject' => $subject, ':grade' => $gradeLabel,
            ':part' => $part, ':passing' => $passingScore, ':maxa' => $maxAttempts,
            ':total' => count($questions), ':active' => $isActive,
        ]);
        $testId = (int) $pdo->lastInsertId();
    }

    // Questions are replaced wholesale — collected results keep working off
    // their snapshots + stored answers, never off live question rows.
    $pdo->prepare('DELETE FROM intervention_questions WHERE test_id = :id')->execute([':id' => $testId]);
    $ins = $pdo->prepare(
        'INSERT INTO intervention_questions (test_id, position, prompt, choices, correct, points)
         VALUES (:t, :p, :prompt, :choices, :correct, :points)'
    );
    $pos = 0;
    foreach ($questions as $q) {
        $pos++;
        $written = empty($q['choices']);
        $ins->execute([
            ':t' => $testId,
            ':p' => $pos,
            ':prompt' => $q['prompt'],
            ':choices' => $written ? '[]' : json_encode(array_values($q['choices'])),
            ':correct' => $written ? '' : $q['correct'],
            ':points' => max(1, (int) ($q['points'] ?? 1)),
        ]);
    }
    $totalPoints = 0;
    foreach ($questions as $q) {
        $totalPoints += max(1, (int) ($q['points'] ?? 1));
    }
    return ['success' => 'Test "' . $title . '" saved with ' . count($questions) . ' item(s) worth ' . $totalPoints . ' point(s).'];
}

function handle_intervention_test_delete(PDO $pdo): array {
    $testId = (int) ($_POST['test_id'] ?? 0);
    if ($testId <= 0) {
        return ['error' => 'No test selected.'];
    }
    $stmt = $pdo->prepare('SELECT id, title FROM intervention_tests WHERE id = :id');
    $stmt->execute([':id' => $testId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['error' => 'That test no longer exists.'];
    }
    // Questions cascade; results survive with test_id NULL (title snapshot kept).
    $pdo->prepare('DELETE FROM intervention_tests WHERE id = :id')->execute([':id' => $testId]);
    return ['success' => 'Test "' . $row['title'] . '" deleted — past results are preserved.'];
}

function handle_intervention_result_delete(PDO $pdo): array {
    $ids = $_POST['result_ids'] ?? [];
    if (!is_array($ids)) $ids = [$ids];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
    if (empty($ids)) {
        return ['error' => 'No results selected.'];
    }
    // Only delete path for results — doubles as the attempt-reset when a
    // student exhausts a test's max_attempts.
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("DELETE FROM intervention_results WHERE id IN ($placeholders)");
    $stmt->execute($ids);
    $n = $stmt->rowCount();
    return ['success' => $n === 1 ? '1 result deleted.' : $n . ' results deleted.'];
}

function handle_intervention_export(PDO $pdo): void {
    require_once __DIR__ . '/intervention-lib.php';
    $testId = (int) ($_POST['test_id'] ?? 0);
    $format = ($_POST['format'] ?? 'xlsx') === 'csv' ? 'csv' : 'xlsx';
    // Runs before any admin HTML output (dispatcher sits at the top of
    // admin.php), so headers + exit here are safe.
    try {
        if ($format === 'csv') {
            throw new RuntimeException('csv requested');
        }
        $bin = intervention_build_xlsx($pdo, $testId > 0 ? $testId : null);
        $filename = intervention_export_filename('xlsx');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($bin));
        header('Cache-Control: no-store');
        echo $bin;
    } catch (RuntimeException $e) {
        $csv = intervention_build_csv($pdo, $testId > 0 ? $testId : null);
        $filename = intervention_export_filename('csv');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($csv));
        header('Cache-Control: no-store');
        echo $csv;
    }
    exit;
}

function handle_feedback_toggle(PDO $pdo): array {
    require_once __DIR__ . '/feedback-lib.php';
    $enabled = ($_POST['page_enabled'] ?? '0') === '1';
    $notice = mb_substr(trim($_POST['page_notice'] ?? ''), 0, FEEDBACK_MAX_NOTICE_LENGTH);
    $closed = mb_substr(trim($_POST['closed_message'] ?? ''), 0, FEEDBACK_MAX_CLOSED_LENGTH);
    if ($closed === '') {
        $closed = "We're not looking for feedbacks yet. Check back soon!";
    }
    feedback_save_status($pdo, $enabled, $notice, $closed);
    return ['success' => $enabled
        ? 'Feedback form is live. The side panel link works.'
        : 'Feedback paused. Members see the closed message. The side panel link is hidden. All responses are kept.'];
}

function handle_feedback_delete(PDO $pdo): array {
    require_once __DIR__ . '/feedback-lib.php';
    $id = (int) ($_POST['result_id'] ?? 0);
    if ($id <= 0) {
        return ['error' => 'No response selected.'];
    }
    if (!feedback_delete($pdo, $id)) {
        return ['error' => 'That response no longer exists.'];
    }
    return ['success' => 'Response deleted. Tip: download the CSV first if you still need these answers.'];
}

function handle_feedback_delete_all(PDO $pdo): array {
    require_once __DIR__ . '/feedback-lib.php';
    $n = feedback_delete_all($pdo);
    if ($n === 0) {
        return ['success' => 'No responses to delete. The table is already empty.'];
    }
    return ['success' => $n === 1 ? '1 response deleted.' : $n . ' responses deleted.'];
}
function handle_feedback_export(PDO $pdo): void {
    require_once __DIR__ . '/feedback-lib.php';
    // Runs before any admin HTML output (dispatcher sits at the top of
    // admin.php), so headers + exit here are safe.
    $md = feedback_build_md($pdo);
    $filename = feedback_export_filename('md');
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($md));
    header('Cache-Control: no-store');
    echo $md;
    exit;
}

function handle_post_actions(PDO $pdo): array {
    $result = [];
    
    if (isset($_POST['action']) && $_POST['action'] === 'create' && is_logged_in()) {
        $announcement_result = handle_create_announcement($pdo);
        if (isset($announcement_result['success'])) $result['success'] = $announcement_result['success'];
        if (isset($announcement_result['error'])) $result['error'] = $announcement_result['error'];
        if (isset($announcement_result['upload_debug'])) $result['upload_debug'] = $announcement_result['upload_debug'];
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'delete' && is_logged_in()) {
        $result['success'] = handle_delete_announcement($pdo);
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'toggle_pin' && is_logged_in()) {
        $result['success'] = handle_toggle_pin();
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'create_event' && is_logged_in()) {
        $event_result = handle_create_event();
        if (isset($event_result['success'])) $result['event_success'] = $event_result['success'];
        if (isset($event_result['error'])) $result['event_error'] = $event_result['error'];
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'delete_event' && is_logged_in()) {
        $result['event_success'] = handle_delete_event();
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'create_custom_role' && is_logged_in()) {
        $role_result = handle_create_custom_role($pdo);
        if (isset($role_result['success'])) $result['role_success'] = $role_result['success'];
        if (isset($role_result['error'])) $result['role_error'] = $role_result['error'];
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'delete_custom_role' && is_logged_in()) {
        $result['role_success'] = handle_delete_custom_role($pdo);
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'update_user_role' && is_logged_in()) {
        $user_role_result = handle_update_user_role($pdo);
        if (isset($user_role_result['success'])) $result['user_role_success'] = $user_role_result['success'];
        if (isset($user_role_result['error'])) $result['user_role_error'] = $user_role_result['error'];
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'delete_user' && is_logged_in()) {
        $user_mgmt_result = handle_delete_user($pdo);
        if (isset($user_mgmt_result['success'])) $result['user_mgmt_success'] = $user_mgmt_result['success'];
        if (isset($user_mgmt_result['error'])) $result['user_mgmt_error'] = $user_mgmt_result['error'];
        if (isset($user_mgmt_result['deleted_user_ip'])) $result['deleted_user_ip'] = $user_mgmt_result['deleted_user_ip'];
        if (isset($user_mgmt_result['deleted_user_username'])) $result['deleted_user_username'] = $user_mgmt_result['deleted_user_username'];
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'ban_ip' && is_logged_in()) {
        $ban_result = handle_ban_ip($pdo);
        if (isset($ban_result['success'])) $result['user_mgmt_success'] = $ban_result['success'];
        if (isset($ban_result['error'])) $result['user_mgmt_error'] = $ban_result['error'];
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'unban_ip' && is_logged_in()) {
        $result['user_mgmt_success'] = handle_unban_ip($pdo);
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'create_admin' && is_logged_in()) {
        $admin_result = handle_create_admin($pdo);
        if (isset($admin_result['success'])) $result['admin_mgmt_success'] = $admin_result['success'];
        if (isset($admin_result['error'])) $result['admin_mgmt_error'] = $admin_result['error'];
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'delete_admin' && is_logged_in()) {
        $admin_result = handle_delete_admin($pdo);
        if (isset($admin_result['success'])) $result['admin_mgmt_success'] = $admin_result['success'];
        if (isset($admin_result['error'])) $result['admin_mgmt_error'] = $admin_result['error'];
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'change_password' && is_logged_in()) {
        $account_result = handle_change_password($pdo);
        if (isset($account_result['success'])) $result['account_success'] = $account_result['success'];
        if (isset($account_result['error'])) $result['account_error'] = $account_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'creation_review' && is_logged_in()) {
        $creation_result = handle_creation_review($pdo);
        if (isset($creation_result['success'])) $result['creation_success'] = $creation_result['success'];
        if (isset($creation_result['error'])) $result['creation_error'] = $creation_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'creation_feature' && is_logged_in()) {
        $creation_result = handle_creation_feature($pdo);
        if (isset($creation_result['success'])) $result['creation_success'] = $creation_result['success'];
        if (isset($creation_result['error'])) $result['creation_error'] = $creation_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'creation_delete' && is_logged_in()) {
        $creation_result = handle_creation_delete($pdo);
        if (isset($creation_result['success'])) $result['creation_success'] = $creation_result['success'];
        if (isset($creation_result['error'])) $result['creation_error'] = $creation_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'resource_review' && is_logged_in()) {
        $resource_result = handle_resource_review($pdo);
        if (isset($resource_result['success'])) $result['resource_success'] = $resource_result['success'];
        if (isset($resource_result['error'])) $result['resource_error'] = $resource_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'resource_feature' && is_logged_in()) {
        $resource_result = handle_resource_feature($pdo);
        if (isset($resource_result['success'])) $result['resource_success'] = $resource_result['success'];
        if (isset($resource_result['error'])) $result['resource_error'] = $resource_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'resource_delete' && is_logged_in()) {
        $resource_result = handle_resource_delete($pdo);
        if (isset($resource_result['success'])) $result['resource_success'] = $resource_result['success'];
        if (isset($resource_result['error'])) $result['resource_error'] = $resource_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'resource_image' && is_logged_in()) {
        $resource_result = handle_resource_image($pdo);
        if (isset($resource_result['success'])) $result['resource_success'] = $resource_result['success'];
        if (isset($resource_result['error'])) $result['resource_error'] = $resource_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'resource_seed' && is_logged_in()) {
        $resource_result = handle_resource_seed($pdo);
        if (isset($resource_result['success'])) $result['resource_success'] = $resource_result['success'];
        if (isset($resource_result['error'])) $result['resource_error'] = $resource_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'intervention_toggle' && is_logged_in()) {
        $intervention_result = handle_intervention_toggle($pdo);
        if (isset($intervention_result['success'])) $result['intervention_success'] = $intervention_result['success'];
        if (isset($intervention_result['error'])) $result['intervention_error'] = $intervention_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'intervention_test_save' && is_logged_in()) {
        $intervention_result = handle_intervention_test_save($pdo);
        if (isset($intervention_result['success'])) $result['intervention_success'] = $intervention_result['success'];
        if (isset($intervention_result['error'])) $result['intervention_error'] = $intervention_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'intervention_test_delete' && is_logged_in()) {
        $intervention_result = handle_intervention_test_delete($pdo);
        if (isset($intervention_result['success'])) $result['intervention_success'] = $intervention_result['success'];
        if (isset($intervention_result['error'])) $result['intervention_error'] = $intervention_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'intervention_result_delete' && is_logged_in()) {
        $intervention_result = handle_intervention_result_delete($pdo);
        if (isset($intervention_result['success'])) $result['intervention_success'] = $intervention_result['success'];
        if (isset($intervention_result['error'])) $result['intervention_error'] = $intervention_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'intervention_export' && is_logged_in()) {
        handle_intervention_export($pdo);
    }

    if (isset($_POST['action']) && $_POST['action'] === 'feedback_toggle' && is_logged_in()) {
        $feedback_result = handle_feedback_toggle($pdo);
        if (isset($feedback_result['success'])) $result['feedback_success'] = $feedback_result['success'];
        if (isset($feedback_result['error'])) $result['feedback_error'] = $feedback_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'feedback_delete' && is_logged_in()) {
        $feedback_result = handle_feedback_delete($pdo);
        if (isset($feedback_result['success'])) $result['feedback_success'] = $feedback_result['success'];
        if (isset($feedback_result['error'])) $result['feedback_error'] = $feedback_result['error'];
    }

    if (isset($_POST['action']) && $_POST['action'] === 'feedback_export' && is_logged_in()) {
        handle_feedback_export($pdo);
    }

    if (isset($_POST['action']) && $_POST['action'] === 'feedback_delete_all' && is_logged_in()) {
        $feedback_result = handle_feedback_delete_all($pdo);
        if (isset($feedback_result['success'])) $result['feedback_success'] = $feedback_result['success'];
        if (isset($feedback_result['error'])) $result['feedback_error'] = $feedback_result['error'];
    }

    return $result;
}
