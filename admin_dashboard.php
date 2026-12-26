<?php
session_start();
require_once 'db.php';
require_once 'helpers.php';
require_once 'ui_widgets.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

$message = "";
$error = "";
$search_camp = trim($_GET['search_camp'] ?? '');
$search_user = trim($_GET['search_user'] ?? '');

function adminUrl(array $extra = []): string {
    $params = [];
    if (isset($_GET['search_camp']) && trim($_GET['search_camp']) !== '') {
        $params['search_camp'] = trim($_GET['search_camp']);
    }
    if (isset($_GET['search_user']) && trim($_GET['search_user']) !== '') {
        $params['search_user'] = trim($_GET['search_user']);
    }
    foreach ($extra as $k => $v) {
        if ($v === null) {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    $qs = http_build_query($params);
    return 'admin_dashboard.php' . ($qs !== '' ? '?' . $qs : '');
}

function renderDiffLine(string $label, string $currentVal, string $proposedVal, bool $isTextarea = false): string {
    $changed = ($currentVal !== $proposedVal);
    $rowClass = $changed ? 'diff-row-changed' : 'diff-row-unchanged';
    $badge = $changed ? ' <span class="diff-badge-changed">Changed</span>' : '';

    $currFormatted = $isTextarea ? nl2br(htmlspecialchars($currentVal)) : htmlspecialchars($currentVal);
    $propFormatted = $isTextarea ? nl2br(htmlspecialchars($proposedVal)) : htmlspecialchars($proposedVal);

    if ($changed) {
        return '<div class="' . $rowClass . '">'
            . '<strong>' . htmlspecialchars($label) . ':</strong>' . $badge . '<br>'
            . '<small class="diff-old-val">Old: ' . ($currFormatted !== '' ? $currFormatted : '<em>(empty)</em>') . '</small><br>'
            . '<strong class="diff-new-val">New: ' . ($propFormatted !== '' ? $propFormatted : '<em>(empty)</em>') . '</strong>'
            . '</div>';
    }

    return '<div class="' . $rowClass . '">'
        . '<strong>' . htmlspecialchars($label) . ':</strong> ' . ($propFormatted !== '' ? $propFormatted : '<em>(empty)</em>')
        . '</div>';
}

function renderImageDiffLine(string $label, ?string $currentImg, ?string $proposedImg): string {
    $oldVal = (string)($currentImg ?? '');
    $newVal = (string)($proposedImg ?? '');
    $changed = ($oldVal !== $newVal);

    $rowClass = $changed ? 'diff-row-changed' : 'diff-row-unchanged';
    $badge = $changed ? ' <span class="diff-badge-changed">Changed</span>' : '';

    $html = '<div class="' . $rowClass . '"><strong>' . htmlspecialchars($label) . ':</strong>' . $badge . '<br>';

    if ($changed) {
        $html .= '<div class="diff-img-compare">';
        $html .= '<div><small class="diff-img-label-old">Old Image:</small><br>';
        $html .= $oldVal !== ''
            ? '<img src="' . htmlspecialchars($oldVal) . '" alt="Old Image" class="diff-thumb-old">'
            : '<small class="text-muted"><em>(none)</em></small>';
        $html .= '</div>';

        $html .= '<div><small class="diff-img-label-new">New Image:</small><br>';
        $html .= $newVal !== ''
            ? '<img src="' . htmlspecialchars($newVal) . '" alt="New Image" class="diff-thumb-new">'
            : '<small class="text-muted"><em>(none)</em></small>';
        $html .= '</div></div>';
    } else {
        $html .= $newVal !== ''
            ? '<img src="' . htmlspecialchars($newVal) . '" alt="Display Image" class="diff-thumb-neutral">'
            : '<em>(none)</em>';
    }

    $html .= '</div>';
    return $html;
}

function handleAdminCampaignImageUpload(string $fieldName, ?string $existingImage, string &$errorMsg): ?string {
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        return $existingImage;
    }

    if ($_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) {
        $errorMsg = "Error uploading display image.";
        return null;
    }

    $allowed_types = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif'
    ];

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($_FILES[$fieldName]['tmp_name']);

    if (!isset($allowed_types[$mime])) {
        $errorMsg = "Invalid image format. Allowed formats: JPG, PNG, WEBP, GIF.";
        return null;
    }

    if ($_FILES[$fieldName]['size'] > 5 * 1024 * 1024) {
        $errorMsg = "Display image size must be 5 MB or less.";
        return null;
    }

    $upload_dir = 'uploads/campaigns';
    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0755, true);
    }

    $filename = 'camp_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $allowed_types[$mime];
    $target_path = $upload_dir . '/' . $filename;

    if (!move_uploaded_file($_FILES[$fieldName]['tmp_name'], $target_path)) {
        $errorMsg = "Failed to save uploaded display image.";
        return null;
    }

    return $target_path;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $error = "Invalid form token. Please refresh and try again.";
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'edit_campaign') {
            $camp_id = (int)($_POST['campaign_id'] ?? 0);
            $title = trim($_POST['title'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $target_amount = trim($_POST['target_amount'] ?? '');
            $start_date = !empty($_POST['start_date']) ? $_POST['start_date'] : null;
            $end_date = !empty($_POST['end_date']) ? $_POST['end_date'] : null;

            if ($start_date && $end_date && $end_date < $start_date) {
                $error = "Error updating campaign: End date cannot be earlier than start date.";
            } else {
                try {
                    $cur_stmt = $pdo->prepare("
                        SELECT c.campaign_image, hr.campaign_image AS req_image
                        FROM campaigns c
                        LEFT JOIN help_requests hr ON c.help_request_id = hr.id
                        WHERE c.id = ?
                    ");
                    $cur_stmt->execute([$camp_id]);
                    $cur_row = $cur_stmt->fetch();
                    $existing_img = $cur_row['campaign_image'] ?? ($cur_row['req_image'] ?? null);

                    $upload_err = "";
                    $new_img = handleAdminCampaignImageUpload('campaign_image', $existing_img, $upload_err);

                    if (!empty($upload_err)) {
                        $error = $upload_err;
                    } else {
                        $stmt = $pdo->prepare("UPDATE campaigns SET title = ?, description = ?, target_amount = ?, start_date = ?, end_date = ?, campaign_image = ? WHERE id = ?");
                        $stmt->execute([$title, $description, $target_amount, $start_date, $end_date, $new_img, $camp_id]);
                        $message = "Campaign updated successfully!";
                    }
                } catch (Exception $e) {
                    $error = "Error updating campaign: " . $e->getMessage();
                }
            }
        } elseif ($action === 'add_user') {
            $name = trim($_POST['name'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $password = password_hash($_POST['password'] ?? '', PASSWORD_DEFAULT);
            $role = $_POST['role'] ?? 'donor';

            try {
                $u_check = $pdo->prepare("SELECT id FROM users WHERE LOWER(TRIM(email)) = LOWER(?) LIMIT 1");
                $u_check->execute([$email]);
                if ($u_check->fetch()) {
                    $error = "Error creating user: An account with this email address already exists.";
                } else {
                    $stmt = $pdo->prepare("INSERT INTO users (name, email, password, role, status) VALUES (?, ?, ?, ?, 'approved')");
                    $stmt->execute([$name, $email, $password, $role]);
                    $message = "New user created and approved successfully!";
                }
            } catch (Exception $e) {
                $error = "Error creating user: " . $e->getMessage();
            }
        } elseif (isset($_POST['id']) && ctype_digit((string)$_POST['id'])) {
            $id = (int)$_POST['id'];

            if ($action === 'approve_profile_edit') {
                try {
                    $pdo->beginTransaction();
                    $pe_stmt = $pdo->prepare("SELECT * FROM pending_profile_edits WHERE id = ? AND status = 'pending'");
                    $pe_stmt->execute([$id]);
                    $pe = $pe_stmt->fetch();

                    if ($pe) {
                        $clean_nic = normalizeNicOrReg($pe['nic_or_reg_no'] ?? null);
                        $clean_mobile = normalizeMobile($pe['mobile_number'] ?? null);

                        if (!empty($pe['password_hash'])) {
                            $u_upd = $pdo->prepare("UPDATE users SET name = ?, email = ?, password = ?, nic_or_reg_no = ?, mobile_number = ?, address = ? WHERE id = ?");
                            $u_upd->execute([$pe['name'], $pe['email'], $pe['password_hash'], $clean_nic, $clean_mobile, $pe['address'], $pe['user_id']]);
                        } else {
                            $u_upd = $pdo->prepare("UPDATE users SET name = ?, email = ?, nic_or_reg_no = ?, mobile_number = ?, address = ? WHERE id = ?");
                            $u_upd->execute([$pe['name'], $pe['email'], $clean_nic, $clean_mobile, $pe['address'], $pe['user_id']]);
                        }

                        $pdo->prepare("UPDATE pending_profile_edits SET status = 'approved' WHERE id = ?")->execute([$id]);
                        addNotification($pdo, (int)$pe['user_id'], 'Profile Edit Approved', 'Your profile changes have been approved and applied to your account.', 'dashboard.php');
                        $pdo->commit();
                        $message = "Pending profile edit approved and applied!";
                    } else {
                        $pdo->rollBack();
                        $error = "Profile edit request not found or already processed.";
                    }
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $error = "Error approving profile edit: " . $e->getMessage();
                }
            } elseif ($action === 'reject_profile_edit') {
                $pdo->prepare("UPDATE pending_profile_edits SET status = 'rejected' WHERE id = ? AND status = 'pending'")->execute([$id]);
                $message = "Pending profile edit rejected.";
            } elseif ($action === 'approve_campaign_edit') {
                try {
                    $pdo->beginTransaction();
                    $ce_stmt = $pdo->prepare("SELECT * FROM pending_campaign_edits WHERE id = ? AND status = 'pending'");
                    $ce_stmt->execute([$id]);
                    $ce = $ce_stmt->fetch();

                    if ($ce) {
                        if (($ce['request_type'] ?? 'edit') === 'delete') {
                            $pdo->prepare("DELETE FROM expenses WHERE campaign_id = ?")->execute([$ce['campaign_id']]);
                            $pdo->prepare("DELETE FROM donations WHERE campaign_id = ?")->execute([$ce['campaign_id']]);
                            $pdo->prepare("UPDATE pending_campaign_edits SET status = 'approved' WHERE id = ?")->execute([$id]);
                            $pdo->prepare("DELETE FROM campaigns WHERE id = ?")->execute([$ce['campaign_id']]);
                            addNotification($pdo, (int)$ce['user_id'], 'Campaign Deletion Approved', 'Your request to delete campaign "' . $ce['title'] . '" has been approved and the campaign has been removed.', 'dashboard.php');
                            $pdo->commit();
                            $message = "Campaign deletion request approved and campaign deleted!";
                        } else {
                            $pdo->prepare("UPDATE campaigns SET title = ?, description = ?, target_amount = ?, start_date = ?, end_date = ?, campaign_image = ? WHERE id = ?")
                                ->execute([$ce['title'], $ce['description'], $ce['target_amount'], $ce['start_date'], $ce['end_date'], $ce['campaign_image'], $ce['campaign_id']]);
                            $pdo->prepare("UPDATE pending_campaign_edits SET status = 'approved' WHERE id = ?")->execute([$id]);
                            addNotification($pdo, (int)$ce['user_id'], 'Campaign Edit Approved', 'Your edits to campaign "' . $ce['title'] . '" have been approved.', 'campaign_details.php?id=' . (int)$ce['campaign_id']);
                            $pdo->commit();
                            $message = "Pending campaign edit approved and applied!";
                        }
                    } else {
                        $pdo->rollBack();
                        $error = "Campaign request not found or already processed.";
                    }
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $error = "Error processing campaign request: " . $e->getMessage();
                }
            } elseif ($action === 'reject_campaign_edit') {
                $pdo->prepare("UPDATE pending_campaign_edits SET status = 'rejected' WHERE id = ? AND status = 'pending'")->execute([$id]);
                $message = "Pending campaign request rejected.";
            } elseif ($action === 'approve_user') {
                $pdo->prepare("UPDATE users SET status = 'approved' WHERE id = ? AND status = 'pending'")->execute([$id]);
                addNotification($pdo, $id, 'Account Approved', 'Your OpenHands account has been approved. You can now access all account features.', 'index.php');
                $message = "User account approved successfully!";
            } elseif ($action === 'reject_user') {
                if ($id === (int)$_SESSION['user_id']) {
                    $error = "Error: You cannot reject your own admin account!";
                } else {
                    $pdo->prepare("UPDATE users SET status = 'rejected' WHERE id = ? AND status = 'pending'")->execute([$id]);
                    $message = "User registration rejected.";
                }
            } elseif ($action === 'approve') {
                try {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare("SELECT * FROM help_requests WHERE id = ?");
                    $stmt->execute([$id]);
                    $req = $stmt->fetch();
                    if ($req && $req['status'] == 'pending') {
                        $pdo->prepare("UPDATE help_requests SET status = 'approved' WHERE id = ?")->execute([$id]);
                        $pdo->prepare("INSERT INTO campaigns (help_request_id, creator_id, title, description, target_amount, start_date, end_date, status, campaign_image) VALUES (?, ?, ?, ?, ?, ?, ?, 'active', ?)")
                            ->execute([$req['id'], $req['user_id'], $req['title'], $req['description'], $req['target_amount'], $req['start_date'], $req['end_date'], $req['campaign_image']]);
                        $newCampaignId = (int)$pdo->lastInsertId();
                        addNotification($pdo, (int)$req['user_id'], 'Help Request Approved', 'Your help request "' . $req['title'] . '" has been approved and launched as an active campaign.', 'campaign_details.php?id=' . $newCampaignId);
                        $pdo->commit();
                        $message = "Help request successfully approved and launched as a campaign!";
                    } else {
                        $pdo->rollBack();
                        $error = "Request has already been processed or does not exist.";
                    }
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $error = "Error processing approval: " . $e->getMessage();
                }
            } elseif ($action === 'reject') {
                $pdo->prepare("UPDATE help_requests SET status = 'rejected' WHERE id = ?")->execute([$id]);
                $message = "Help request has been rejected.";
            } elseif ($action === 'delete_campaign') {
                try {
                    $pdo->beginTransaction();
                    $pdo->prepare("DELETE FROM expenses WHERE campaign_id = ?")->execute([$id]);
                    $pdo->prepare("DELETE FROM donations WHERE campaign_id = ?")->execute([$id]);
                    $pdo->prepare("DELETE FROM campaigns WHERE id = ?")->execute([$id]);
                    $pdo->commit();
                    $message = "Campaign successfully deleted.";
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $error = "Error deleting campaign: " . $e->getMessage();
                }
            } elseif ($action === 'delete_user') {
                if ($id === (int)$_SESSION['user_id']) {
                    $error = "Error: You cannot delete your own admin account!";
                } else {
                    $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
                    $message = "User successfully deleted.";
                }
            }
        }
    }
}

$pending_requests = $pdo->query("SELECT hr.*, u.name as requester_name, u.role as requester_role FROM help_requests hr JOIN users u ON hr.user_id = u.id WHERE hr.status = 'pending' ORDER BY hr.created_at DESC")->fetchAll();
$pending_users = $pdo->query("SELECT id, name, email, role, nic_or_reg_no, mobile_number, verification_document, created_at FROM users WHERE status = 'pending' ORDER BY created_at DESC")->fetchAll();
$pending_profile_edits = $pdo->query("
    SELECT ppe.*, u.name AS current_name, u.email AS current_email, u.nic_or_reg_no AS current_nic_or_reg_no, u.mobile_number AS current_mobile_number, u.address AS current_address, u.role
    FROM pending_profile_edits ppe JOIN users u ON ppe.user_id = u.id WHERE ppe.status = 'pending' ORDER BY ppe.created_at DESC
")->fetchAll();
$pending_campaign_edits = $pdo->query("
    SELECT pce.*, c.title AS current_title, c.description AS current_description, c.target_amount AS current_target_amount, c.start_date AS current_start_date, c.end_date AS current_end_date, c.campaign_image AS current_campaign_image, hr.campaign_image AS req_campaign_image, u.name AS editor_name
    FROM pending_campaign_edits pce JOIN campaigns c ON pce.campaign_id = c.id LEFT JOIN help_requests hr ON c.help_request_id = hr.id JOIN users u ON pce.user_id = u.id WHERE pce.status = 'pending' ORDER BY pce.created_at DESC
")->fetchAll();

$camp_sql = "SELECT c.*, u.name as creator_name, hr.campaign_image as req_image FROM campaigns c JOIN users u ON c.creator_id = u.id LEFT JOIN help_requests hr ON c.help_request_id = hr.id";
$camp_params = [];
if ($search_camp !== '') {
    $camp_sql .= " WHERE (c.title LIKE ? OR c.description LIKE ? OR u.name LIKE ?)";
    $camp_like = '%' . $search_camp . '%';
    $camp_params = [$camp_like, $camp_like, $camp_like];
}
$camp_sql .= " ORDER BY c.created_at DESC";
$camp_stmt = $pdo->prepare($camp_sql);
$camp_stmt->execute($camp_params);
$all_campaigns = $camp_stmt->fetchAll();

$user_sql = "SELECT * FROM users";
$user_params = [];
if ($search_user !== '') {
    $user_sql .= " WHERE (name LIKE ? OR email LIKE ? OR role LIKE ? OR nic_or_reg_no LIKE ? OR mobile_number LIKE ?)";
    $user_like = '%' . $search_user . '%';
    $user_params = [$user_like, $user_like, $user_like, $user_like, $user_like];
}
$user_sql .= " ORDER BY created_at DESC";
$user_stmt = $pdo->prepare($user_sql);
$user_stmt->execute($user_params);
$all_users = $user_stmt->fetchAll();

$all_donations = $pdo->query("
    SELECT d.id, d.amount, d.payment_method, d.created_at, u.name AS donor_name, u.email AS donor_email, c.id AS campaign_id, c.title AS campaign_title
    FROM donations d JOIN users u ON d.donor_id = u.id JOIN campaigns c ON d.campaign_id = c.id ORDER BY d.created_at DESC, d.id DESC
")->fetchAll();

$total_donations_amount = 0;
foreach ($all_donations as $don) {
    $total_donations_amount += (float)$don['amount'];
}

$edit_campaign = null;
if (isset($_GET['action']) && $_GET['action'] == 'edit_campaign_form' && isset($_GET['id']) && ctype_digit($_GET['id'])) {
    $edit_stmt = $pdo->prepare("SELECT c.*, hr.campaign_image AS req_image FROM campaigns c LEFT JOIN help_requests hr ON c.help_request_id = hr.id WHERE c.id = ?");
    $edit_stmt->execute([(int)$_GET['id']]);
    $edit_campaign = $edit_stmt->fetch();
}

$csrf = csrfToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Admin Dashboard - Donation System</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container container-wide">
    <div class="header">
        <h2>Admin Dashboard</h2>
        <div class="header-actions">
            <span>Welcome, <strong><?php echo htmlspecialchars($_SESSION['name']); ?></strong></span>
            <?php renderNotificationBell($notif_unread_count, $notif_items, true); ?>
            <a href="reports.php" class="btn btn-secondary btn-sm">Reports</a>
            <a href="vision_mission.php" class="btn btn-secondary btn-sm">Vision &amp; Mission</a>
            <a href="contact.php" class="btn btn-secondary btn-sm">Contact Us</a>
            <a href="index.php" class="btn btn-secondary btn-sm">View Portal</a>
            <a href="logout.php" class="logout-btn">Logout</a>
        </div>
    </div>

    <?php if (!empty($message)): ?>
        <div class="message"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>
    <?php if (!empty($error)): ?>
        <div class="message error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <?php if ($edit_campaign): ?>
        <?php $admin_edit_img = $edit_campaign['campaign_image'] ?? ($edit_campaign['req_image'] ?? ''); ?>
        <div class="card card-edit-panel">
            <h3>Edit Campaign #<?php echo (int)$edit_campaign['id']; ?></h3>
            <form action="<?php echo htmlspecialchars(adminUrl()); ?>" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                <input type="hidden" name="action" value="edit_campaign">
                <input type="hidden" name="campaign_id" value="<?php echo (int)$edit_campaign['id']; ?>">
                <div class="form-group">
                    <label>Campaign Title</label>
                    <input type="text" name="title" value="<?php echo htmlspecialchars($edit_campaign['title']); ?>" required>
                </div>
                <div class="form-group">
                    <label>Description</label>
                    <textarea name="description" required><?php echo htmlspecialchars($edit_campaign['description']); ?></textarea>
                </div>
                <div class="form-group">
                    <label>Target Amount (Rs.)</label>
                    <input type="number" step="0.01" name="target_amount" value="<?php echo htmlspecialchars($edit_campaign['target_amount']); ?>" required>
                </div>
                <div class="allocation-row form-group">
                    <div>
                        <label>Start Date</label>
                        <input type="date" name="start_date" value="<?php echo htmlspecialchars($edit_campaign['start_date'] ?? ''); ?>">
                    </div>
                    <div>
                        <label>End Date</label>
                        <input type="date" name="end_date" value="<?php echo htmlspecialchars($edit_campaign['end_date'] ?? ''); ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label>Display Image (Optional - JPG, PNG, WEBP, GIF, max 5MB)</label>
                    <?php if (!empty($admin_edit_img)): ?>
                        <div class="preview-img-box">
                            <img src="<?php echo htmlspecialchars($admin_edit_img); ?>" alt="Current Campaign Image">
                        </div>
                    <?php endif; ?>
                    <input type="file" name="campaign_image" accept="image/jpeg,image/png,image/webp,image/gif">
                </div>
                <button type="submit">Update Campaign</button>
                <a href="<?php echo htmlspecialchars(adminUrl(['action' => null, 'id' => null])); ?>" class="btn-secondary ml-10">Cancel</a>
            </form>
        </div>
    <?php endif; ?>

    <!-- 1. PENDING HELP REQUESTS -->
    <h3>Pending Help Requests</h3>
    <?php if (count($pending_requests) > 0): ?>
        <table>
            <thead>
                <tr>
                    <th>Requester / Org</th>
                    <th>Title &amp; Description</th>
                    <th>Target (Rs.) &amp; Dates</th>
                    <th>Verification Doc</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pending_requests as $req): ?>
                    <tr>
                        <td>
                            <strong><?php echo htmlspecialchars($req['requester_name']); ?></strong><br>
                            <small class="badge-pending"><?php echo htmlspecialchars($req['requester_role']); ?></small>
                        </td>
                        <td>
                            <strong><?php echo htmlspecialchars($req['title']); ?></strong><br>
                            <p class="text-small"><?php echo nl2br(htmlspecialchars($req['description'])); ?></p>
                        </td>
                        <td>
                            Rs. <?php echo number_format($req['target_amount'], 2); ?>
                            <?php if (!empty($req['start_date']) || !empty($req['end_date'])): ?>
                                <br><small class="text-muted"><?php echo htmlspecialchars($req['start_date'] ?? ''); ?> to <?php echo htmlspecialchars($req['end_date'] ?? ''); ?></small>
                            <?php endif; ?>
                        </td>
                        <td><a href="<?php echo htmlspecialchars($req['document_path']); ?>" target="_blank" class="btn-doc">View File</a></td>
                        <td>
                            <form method="POST" action="<?php echo htmlspecialchars(adminUrl()); ?>" class="d-inline-block" onsubmit="return confirm('Approve this request?');">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                                <input type="hidden" name="action" value="approve">
                                <input type="hidden" name="id" value="<?php echo (int)$req['id']; ?>">
                                <button type="submit" class="btn-approve btn-xs">Approve</button>
                            </form>
                            <form method="POST" action="<?php echo htmlspecialchars(adminUrl()); ?>" class="d-inline-block" onsubmit="return confirm('Reject this request?');">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                                <input type="hidden" name="action" value="reject">
                                <input type="hidden" name="id" value="<?php echo (int)$req['id']; ?>">
                                <button type="submit" class="btn-reject btn-xs">Reject</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p class="no-data mb-30">No pending help requests at the moment.</p>
    <?php endif; ?>

    <div class="section-divider-lg"></div>

    <!-- 2. PENDING USER REGISTRATIONS -->
    <h3>Pending User Registrations</h3>
    <?php if (count($pending_users) > 0): ?>
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>NIC / Reg No</th>
                    <th>Verification Doc</th>
                    <th>Registered Date</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pending_users as $p_user): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($p_user['name']); ?></strong></td>
                        <td><?php echo htmlspecialchars($p_user['email']); ?></td>
                        <td><span class="badge-pending"><?php echo htmlspecialchars($p_user['role']); ?></span></td>
                        <td><?php echo htmlspecialchars($p_user['nic_or_reg_no'] ?? '-'); ?></td>
                        <td>
                            <?php if (!empty($p_user['verification_document'])): ?>
                                <a href="<?php echo htmlspecialchars($p_user['verification_document']); ?>" target="_blank" class="btn-doc btn-xs">View Doc</a>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($p_user['created_at']); ?></td>
                        <td>
                            <form method="POST" action="<?php echo htmlspecialchars(adminUrl()); ?>" class="d-inline-block" onsubmit="return confirm('Approve this user account?');">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                                <input type="hidden" name="action" value="approve_user">
                                <input type="hidden" name="id" value="<?php echo (int)$p_user['id']; ?>">
                                <button type="submit" class="btn-approve btn-xs">Approve</button>
                            </form>
                            <form method="POST" action="<?php echo htmlspecialchars(adminUrl()); ?>" class="d-inline-block" onsubmit="return confirm('Reject this user registration?');">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                                <input type="hidden" name="action" value="reject_user">
                                <input type="hidden" name="id" value="<?php echo (int)$p_user['id']; ?>">
                                <button type="submit" class="btn-reject btn-xs">Reject</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p class="no-data mb-30">No pending user registrations at the moment.</p>
    <?php endif; ?>

    <div class="section-divider-lg"></div>

    <!-- 3. PENDING USER PROFILE EDITS -->
    <h3>Pending User Profile Edits</h3>
    <?php if (count($pending_profile_edits) > 0): ?>
        <table>
            <thead>
                <tr>
                    <th>Current User</th>
                    <th>Highlighted Changes</th>
                    <th>Submitted</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pending_profile_edits as $ppe): ?>
                    <tr>
                        <td>
                            <strong><?php echo htmlspecialchars($ppe['current_name']); ?></strong><br>
                            <small class="text-muted"><?php echo htmlspecialchars($ppe['current_email']); ?> [<?php echo htmlspecialchars($ppe['role']); ?>]</small>
                        </td>
                        <td>
                            <?php
                                echo renderDiffLine('Name', (string)$ppe['current_name'], (string)$ppe['name']);
                                echo renderDiffLine('Email', (string)$ppe['current_email'], (string)$ppe['email']);
                                echo renderDiffLine('NIC / Reg No', (string)($ppe['current_nic_or_reg_no'] ?? ''), (string)$ppe['nic_or_reg_no']);
                                echo renderDiffLine('Mobile', (string)($ppe['current_mobile_number'] ?? ''), (string)$ppe['mobile_number']);
                                echo renderDiffLine('Address', (string)($ppe['current_address'] ?? ''), (string)$ppe['address'], true);
                            ?>
                            <?php if (!empty($ppe['password_hash'])): ?>
                                <div class="diff-row-changed">
                                    <strong>Password:</strong>
                                    <span class="diff-badge-changed">Changed</span><br>
                                    <strong class="diff-new-val">New password requested</strong>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($ppe['created_at']); ?></td>
                        <td>
                            <form method="POST" action="<?php echo htmlspecialchars(adminUrl()); ?>" class="d-inline-block" onsubmit="return confirm('Approve this profile edit?');">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                                <input type="hidden" name="action" value="approve_profile_edit">
                                <input type="hidden" name="id" value="<?php echo (int)$ppe['id']; ?>">
                                <button type="submit" class="btn-approve btn-xs">Approve</button>
                            </form>
                            <form method="POST" action="<?php echo htmlspecialchars(adminUrl()); ?>" class="d-inline-block" onsubmit="return confirm('Reject this profile edit?');">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                                <input type="hidden" name="action" value="reject_profile_edit">
                                <input type="hidden" name="id" value="<?php echo (int)$ppe['id']; ?>">
                                <button type="submit" class="btn-reject btn-xs">Reject</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p class="no-data mb-30">No pending user profile edits at the moment.</p>
    <?php endif; ?>

    <div class="section-divider-lg"></div>

    <!-- 4. PENDING CAMPAIGN EDITS & DELETION REQUESTS -->
    <h3>Pending Campaign Edits &amp; Deletion Requests</h3>
    <?php if (count($pending_campaign_edits) > 0): ?>
        <table>
            <thead>
                <tr>
                    <th>Campaign &amp; Requester</th>
                    <th>Requested Action / Changes</th>
                    <th>Submitted</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pending_campaign_edits as $pce): ?>
                    <?php
                        $isDeleteReq = (($pce['request_type'] ?? 'edit') === 'delete');
                        $oldTarget = number_format((float)$pce['current_target_amount'], 2, '.', '');
                        $newTarget = number_format((float)$pce['target_amount'], 2, '.', '');
                        $oldPeriod = ((string)($pce['current_start_date'] ?? '-')) . ' to ' . ((string)($pce['current_end_date'] ?? '-'));
                        $newPeriod = ((string)($pce['start_date'] ?? '-')) . ' to ' . ((string)($pce['end_date'] ?? '-'));
                        $oldImg = $pce['current_campaign_image'] ?? ($pce['req_campaign_image'] ?? '');
                        $newImg = $pce['campaign_image'] ?? $oldImg;
                    ?>
                    <tr>
                        <td>
                            <strong><?php echo htmlspecialchars($pce['current_title']); ?></strong><br>
                            <small class="text-muted">By: <?php echo htmlspecialchars($pce['editor_name']); ?></small><br>
                            <?php if ($isDeleteReq): ?>
                                <span class="badge-rejected">Delete Request</span>
                            <?php else: ?>
                                <span class="badge-pending">Edit Request</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($isDeleteReq): ?>
                                <div class="diff-row-changed">
                                    <strong>Action Requested:</strong> <span class="diff-badge-changed">Permanent Campaign Deletion</span><br>
                                    <small class="text-muted">Target: Rs. <?php echo $oldTarget; ?> | Period: <?php echo htmlspecialchars($oldPeriod); ?></small>
                                </div>
                            <?php else: ?>
                                <?php
                                    echo renderDiffLine('Title', (string)$pce['current_title'], (string)$pce['title']);
                                    echo renderDiffLine('Target (Rs.)', $oldTarget, $newTarget);
                                    echo renderDiffLine('Campaign Period', $oldPeriod, $newPeriod);
                                    echo renderDiffLine('Description', (string)$pce['current_description'], (string)$pce['description'], true);
                                    echo renderImageDiffLine('Display Image', $oldImg, $newImg);
                                ?>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($pce['created_at']); ?></td>
                        <td>
                            <form method="POST" action="<?php echo htmlspecialchars(adminUrl()); ?>" class="d-inline-block" onsubmit="return confirm('<?php echo $isDeleteReq ? 'Approve permanent deletion of this campaign?' : 'Approve this campaign edit?'; ?>');">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                                <input type="hidden" name="action" value="approve_campaign_edit">
                                <input type="hidden" name="id" value="<?php echo (int)$pce['id']; ?>">
                                <button type="submit" class="btn-approve btn-xs">Approve</button>
                            </form>
                            <form method="POST" action="<?php echo htmlspecialchars(adminUrl()); ?>" class="d-inline-block" onsubmit="return confirm('Reject this campaign request?');">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                                <input type="hidden" name="action" value="reject_campaign_edit">
                                <input type="hidden" name="id" value="<?php echo (int)$pce['id']; ?>">
                                <button type="submit" class="btn-reject btn-xs">Reject</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p class="no-data mb-30">No pending campaign edits or deletion requests at the moment.</p>
    <?php endif; ?>

    <div class="section-divider-lg"></div>

    <!-- 5. MANAGE ALL CAMPAIGNS -->
    <div class="sub-header-bar mb-15">
        <h3>Manage All Campaigns</h3>
        <form action="admin_dashboard.php" method="GET" class="inline-search-form">
            <?php if ($search_user !== ''): ?>
                <input type="hidden" name="search_user" value="<?php echo htmlspecialchars($search_user); ?>">
            <?php endif; ?>
            <input type="text" name="search_camp" value="<?php echo htmlspecialchars($search_camp); ?>" placeholder="Search campaigns...">
            <button type="submit" class="btn btn-sm">Search</button>
            <?php if ($search_camp !== ''): ?>
                <a href="<?php echo htmlspecialchars(adminUrl(['search_camp' => null])); ?>" class="btn-secondary btn-sm">Clear</a>
            <?php endif; ?>
        </form>
    </div>

    <?php if (count($all_campaigns) > 0): ?>
        <table>
            <thead>
                <tr>
                    <th>Campaign Title</th>
                    <th>Creator</th>
                    <th>Status</th>
                    <th>Target (Rs.)</th>
                    <th>Collected (Rs.)</th>
                    <th>Period</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($all_campaigns as $camp): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($camp['title']); ?></strong></td>
                        <td><?php echo htmlspecialchars($camp['creator_name']); ?></td>
                        <td><span class="badge-<?php echo $camp['status'] === 'active' ? 'approved' : 'pending'; ?>"><?php echo htmlspecialchars(ucfirst($camp['status'])); ?></span></td>
                        <td>Rs. <?php echo number_format($camp['target_amount'], 2); ?></td>
                        <td><strong class="text-success">Rs. <?php echo number_format($camp['collected_amount'], 2); ?></strong></td>
                        <td>
                            <?php if (!empty($camp['start_date']) || !empty($camp['end_date'])): ?>
                                <small class="text-muted"><?php echo htmlspecialchars($camp['start_date'] ?? ''); ?> &rarr; <?php echo htmlspecialchars($camp['end_date'] ?? ''); ?></small>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <a href="<?php echo htmlspecialchars(adminUrl(['action' => 'edit_campaign_form', 'id' => $camp['id']])); ?>" class="btn-secondary btn-xs">Edit</a>
                            <form method="POST" action="<?php echo htmlspecialchars(adminUrl()); ?>" class="d-inline-block" onsubmit="return confirm('Delete this campaign?');">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                                <input type="hidden" name="action" value="delete_campaign">
                                <input type="hidden" name="id" value="<?php echo (int)$camp['id']; ?>">
                                <button type="submit" class="btn-reject btn-xs">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p class="no-data mb-30">
            <?php echo $search_camp !== '' ? 'No campaigns matched "' . htmlspecialchars($search_camp) . '".' : 'No campaigns found.'; ?>
        </p>
    <?php endif; ?>

    <div class="section-divider-lg"></div>

    <!-- 6. MANAGE ALL USERS -->
    <div class="sub-header-bar mb-15">
        <h3>Manage All Users</h3>
        <form action="admin_dashboard.php" method="GET" class="inline-search-form">
            <?php if ($search_camp !== ''): ?>
                <input type="hidden" name="search_camp" value="<?php echo htmlspecialchars($search_camp); ?>">
            <?php endif; ?>
            <input type="text" name="search_user" value="<?php echo htmlspecialchars($search_user); ?>" placeholder="Search users...">
            <button type="submit" class="btn btn-sm">Search</button>
            <?php if ($search_user !== ''): ?>
                <a href="<?php echo htmlspecialchars(adminUrl(['search_user' => null])); ?>" class="btn-secondary btn-sm">Clear</a>
            <?php endif; ?>
        </form>
    </div>

    <div class="card card-subtle mb-25">
        <h4 class="mb-15">+ Add New User</h4>
        <form action="<?php echo htmlspecialchars(adminUrl()); ?>" method="POST" class="add-user-grid">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
            <input type="hidden" name="action" value="add_user">
            <div class="form-group">
                <label>Name</label>
                <input type="text" name="name" required placeholder="Full Name">
            </div>
            <div class="form-group">
                <label>Email</label>
                <input type="email" name="email" required placeholder="Email Address">
            </div>
            <div class="form-group">
                <label>Password</label>
                <input type="password" name="password" required placeholder="Password">
            </div>
            <div class="form-group">
                <label>Role</label>
                <select name="role" required>
                    <option value="donor">Donor</option>
                    <option value="requester">Requester</option>
                    <option value="organization">Organization</option>
                    <option value="admin">Admin</option>
                </select>
            </div>
            <button type="submit">Add User</button>
        </form>
    </div>

    <?php if (count($all_users) > 0): ?>
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Verification Doc</th>
                    <th>Status</th>
                    <th>Joined Date</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($all_users as $usr): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($usr['name']); ?></strong></td>
                        <td><?php echo htmlspecialchars($usr['email']); ?></td>
                        <td><span class="badge-approved"><?php echo htmlspecialchars($usr['role']); ?></span></td>
                        <td>
                            <?php if (!empty($usr['verification_document'])): ?>
                                <a href="<?php echo htmlspecialchars($usr['verification_document']); ?>" target="_blank" class="btn-doc btn-xs">View Doc</a>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge-<?php echo htmlspecialchars($usr['status']); ?>"><?php echo ucfirst(htmlspecialchars($usr['status'])); ?></span></td>
                        <td><?php echo htmlspecialchars($usr['created_at']); ?></td>
                        <td>
                            <?php if ($usr['id'] !== $_SESSION['user_id']): ?>
                                <a href="profile.php?user_id=<?php echo (int)$usr['id']; ?>" class="btn-secondary btn-xs">Edit Profile</a>
                                <form method="POST" action="<?php echo htmlspecialchars(adminUrl()); ?>" class="d-inline-block" onsubmit="return confirm('Delete user <?php echo htmlspecialchars($usr['name'], ENT_QUOTES); ?>?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf); ?>">
                                    <input type="hidden" name="action" value="delete_user">
                                    <input type="hidden" name="id" value="<?php echo (int)$usr['id']; ?>">
                                    <button type="submit" class="btn-reject btn-xs">Delete</button>
                                </form>
                            <?php else: ?>
                                <span class="text-muted">Current Admin</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p class="no-data">
            <?php echo $search_user !== '' ? 'No users matched "' . htmlspecialchars($search_user) . '".' : 'No registered users found.'; ?>
        </p>
    <?php endif; ?>

    <div class="section-divider-lg"></div>

    <!-- 7. DONATION HISTORY (ALL USERS) -->
    <h3>Donation History (All Users)</h3>
    <div class="stats-grid stats-grid-2">
        <div class="stat-box">
            <h4>Total Donations</h4>
            <p><?php echo count($all_donations); ?></p>
        </div>
        <div class="stat-box">
            <h4>Total Donated Amount</h4>
            <p class="text-success">Rs. <?php echo number_format($total_donations_amount, 2); ?></p>
        </div>
    </div>

    <?php if (count($all_donations) > 0): ?>
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Donor</th>
                    <th>Campaign</th>
                    <th>Amount (Rs.)</th>
                    <th>Payment Method</th>
                    <th>Date</th>
                </tr>
            </thead>
            <tbody>
                <?php $d_idx = 1; ?>
                <?php foreach ($all_donations as $don): ?>
                    <tr>
                        <td><?php echo $d_idx++; ?></td>
                        <td>
                            <strong><?php echo htmlspecialchars($don['donor_name']); ?></strong><br>
                            <small class="text-muted"><?php echo htmlspecialchars($don['donor_email']); ?></small>
                        </td>
                        <td>
                            <a href="campaign_details.php?id=<?php echo (int)$don['campaign_id']; ?>" class="table-link">
                                <?php echo htmlspecialchars($don['campaign_title']); ?>
                            </a>
                        </td>
                        <td><strong class="text-success">Rs. <?php echo number_format($don['amount'], 2); ?></strong></td>
                        <td><?php echo htmlspecialchars($don['payment_method'] ?? 'Simulated Direct Pay'); ?></td>
                        <td><?php echo htmlspecialchars($don['created_at']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p class="no-data">No donations have been recorded yet.</p>
    <?php endif; ?>
</div>
<?php renderFloatingHelpButton($admin_contact_email); ?>
</body>
</html>