<?php
session_start();
require_once 'db.php';
require_once 'ui_widgets.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

if (($_SESSION['role'] ?? '') === 'admin') {
    header("Location: admin_dashboard.php");
    exit();
}

function handleCampaignImageUpload(string $fieldName, ?string $fallbackPath = null): array {
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        return ['path' => $fallbackPath, 'error' => null];
    }

    if ($_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) {
        return ['path' => null, 'error' => 'Image upload failed (error code ' . (int)$_FILES[$fieldName]['error'] . ').'];
    }

    $maxBytes = 5 * 1024 * 1024;
    if ($_FILES[$fieldName]['size'] > $maxBytes) {
        return ['path' => null, 'error' => 'Campaign image must be 5 MB or smaller.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($_FILES[$fieldName]['tmp_name']);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    if (!isset($allowed[$mime])) {
        return ['path' => null, 'error' => 'Only JPG, PNG, WEBP, and GIF images are allowed.'];
    }

    $uploadDir = __DIR__ . '/uploads/campaigns';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        return ['path' => null, 'error' => 'Failed to create campaign image upload directory.'];
    }

    $filename = 'camp_' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
    $destination = $uploadDir . '/' . $filename;

    if (!move_uploaded_file($_FILES[$fieldName]['tmp_name'], $destination)) {
        return ['path' => null, 'error' => 'Failed to save uploaded image.'];
    }

    return ['path' => 'uploads/campaigns/' . $filename, 'error' => null];
}

$user_id = (int)$_SESSION['user_id'];
$message = "";
$error = "";

// Fetch logged-in user details
$user_stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$user_stmt->execute([$user_id]);
$user = $user_stmt->fetch();

if (!$user) {
    session_destroy();
    header("Location: login.php");
    exit();
}

$is_creator_role = in_array($user['role'], ['requester', 'organization'], true);

// Handle Edit Own Campaign Form Submission -> Queue for Admin Approval
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'edit_my_campaign') {
    if (!$is_creator_role) {
        $error = "You do not have permission to edit campaigns.";
    } else {
        $camp_id = (int)($_POST['campaign_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $target_amount = trim($_POST['target_amount'] ?? '');
        $start_date = !empty($_POST['start_date']) ? $_POST['start_date'] : null;
        $end_date = !empty($_POST['end_date']) ? $_POST['end_date'] : null;

        if (empty($title) || empty($description) || !is_numeric($target_amount) || (float)$target_amount <= 0) {
            $error = "Please provide a valid title, description, and positive target amount.";
        } elseif ($start_date && $end_date && $end_date < $start_date) {
            $error = "Campaign end date cannot be earlier than the start date.";
        } else {
            try {
                $check_stmt = $pdo->prepare("SELECT * FROM campaigns WHERE id = ? AND creator_id = ?");
                $check_stmt->execute([$camp_id, $user_id]);
                $currentCamp = $check_stmt->fetch();

                if ($currentCamp) {
                    $existing_edit = $pdo->prepare("SELECT * FROM pending_campaign_edits WHERE campaign_id = ? AND user_id = ? AND status = 'pending' LIMIT 1");
                    $existing_edit->execute([$camp_id, $user_id]);
                    $pending_row = $existing_edit->fetch();

                    $defaultImage = $pending_row['campaign_image'] ?? ($currentCamp['campaign_image'] ?? null);
                    $imgUpload = handleCampaignImageUpload('campaign_image', $defaultImage);

                    if ($imgUpload['error']) {
                        $error = $imgUpload['error'];
                    } else {
                        $campaign_image = $imgUpload['path'];

                        if ($pending_row) {
                            $upd_req = $pdo->prepare("
                                UPDATE pending_campaign_edits
                                SET request_type = 'edit', title = ?, description = ?, target_amount = ?, start_date = ?, end_date = ?, campaign_image = ?, created_at = CURRENT_TIMESTAMP
                                WHERE id = ? AND user_id = ? AND status = 'pending'
                            ");
                            $upd_req->execute([$title, $description, $target_amount, $start_date, $end_date, $campaign_image, $pending_row['id'], $user_id]);
                        } else {
                            $ins_req = $pdo->prepare("
                                INSERT INTO pending_campaign_edits (campaign_id, request_type, user_id, title, description, target_amount, start_date, end_date, campaign_image, status)
                                VALUES (?, 'edit', ?, ?, ?, ?, ?, ?, ?, 'pending')
                            ");
                            $ins_req->execute([$camp_id, $user_id, $title, $description, $target_amount, $start_date, $end_date, $campaign_image]);
                        }

                        $message = "Campaign edit (including display image if updated) submitted for admin approval!";
                    }
                } else {
                    $error = "You do not have permission to edit this campaign.";
                }
            } catch (Exception $e) {
                $error = "Error submitting campaign edit: " . $e->getMessage();
            }
        }
    }
}

// Handle Delete Own Campaign Request -> Queue for Admin Approval
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action']) && $_POST['action'] == 'request_delete_campaign') {
    if (!$is_creator_role) {
        $error = "You do not have permission to delete campaigns.";
    } else {
        $camp_id = (int)($_POST['campaign_id'] ?? 0);

        try {
            $check_stmt = $pdo->prepare("SELECT * FROM campaigns WHERE id = ? AND creator_id = ?");
            $check_stmt->execute([$camp_id, $user_id]);
            $currentCamp = $check_stmt->fetch();

            if (!$currentCamp) {
                $error = "Campaign not found or you do not have permission to delete it.";
            } else {
                $existing_req_stmt = $pdo->prepare("SELECT * FROM pending_campaign_edits WHERE campaign_id = ? AND user_id = ? AND status = 'pending' LIMIT 1");
                $existing_req_stmt->execute([$camp_id, $user_id]);
                $pending_row = $existing_req_stmt->fetch();

                if ($pending_row && ($pending_row['request_type'] ?? 'edit') === 'delete') {
                    $error = "A deletion request for this campaign is already pending administrator approval.";
                } elseif ($pending_row) {
                    $upd_del = $pdo->prepare("
                        UPDATE pending_campaign_edits
                        SET request_type = 'delete',
                            title = ?,
                            description = ?,
                            target_amount = ?,
                            start_date = ?,
                            end_date = ?,
                            campaign_image = ?,
                            created_at = CURRENT_TIMESTAMP
                        WHERE id = ? AND user_id = ? AND status = 'pending'
                    ");
                    $upd_del->execute([
                        $currentCamp['title'],
                        $currentCamp['description'],
                        $currentCamp['target_amount'],
                        $currentCamp['start_date'],
                        $currentCamp['end_date'],
                        $currentCamp['campaign_image'],
                        $pending_row['id'],
                        $user_id
                    ]);
                    $message = "Campaign deletion request submitted for administrator approval!";
                } else {
                    $ins_del = $pdo->prepare("
                        INSERT INTO pending_campaign_edits (campaign_id, request_type, user_id, title, description, target_amount, start_date, end_date, campaign_image, status)
                        VALUES (?, 'delete', ?, ?, ?, ?, ?, ?, ?, 'pending')
                    ");
                    $ins_del->execute([
                        $camp_id,
                        $user_id,
                        $currentCamp['title'],
                        $currentCamp['description'],
                        $currentCamp['target_amount'],
                        $currentCamp['start_date'],
                        $currentCamp['end_date'],
                        $currentCamp['campaign_image']
                    ]);
                    $message = "Campaign deletion request submitted for administrator approval!";
                }
            }
        } catch (Exception $e) {
            $error = "Error submitting campaign deletion request: " . $e->getMessage();
        }
    }
}

// Handle Expense Form Submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['expense_campaign_id'])) {
    if (!$is_creator_role) {
        $error = "You do not have permission to record campaign expenses.";
    } else {
        $campaign_id = (int)$_POST['expense_campaign_id'];
        $amount = trim($_POST['expense_amount']);
        $description = trim($_POST['expense_description']);
        $spent_date = $_POST['spent_date'];

        if (!empty($amount) && !empty($description) && !empty($spent_date)) {
            try {
                $own_stmt = $pdo->prepare("SELECT id FROM campaigns WHERE id = ? AND creator_id = ?");
                $own_stmt->execute([$campaign_id, $user_id]);
                if ($own_stmt->fetch()) {
                    $stmt = $pdo->prepare("INSERT INTO expenses (campaign_id, amount, description, spent_date) VALUES (?, ?, ?, ?)");
                    $stmt->execute([$campaign_id, $amount, $description, $spent_date]);
                    $message = "Expense successfully recorded!";
                } else {
                    $error = "Invalid campaign selected.";
                }
            } catch (Exception $e) {
                $error = "Error recording expense: " . $e->getMessage();
            }
        } else {
            $error = "Please fill in all expense fields.";
        }
    }
}

// Check if user has a pending profile edit
$pe_stmt = $pdo->prepare("SELECT id, created_at FROM pending_profile_edits WHERE user_id = ? AND status = 'pending' ORDER BY created_at DESC LIMIT 1");
$pe_stmt->execute([$user_id]);
$pending_profile_edit = $pe_stmt->fetch();

// Check if editing one of user's own campaigns
$edit_campaign = null;
if ($is_creator_role && isset($_GET['edit_campaign']) && ctype_digit($_GET['edit_campaign'])) {
    $edit_id = (int)$_GET['edit_campaign'];
    $edit_stmt = $pdo->prepare("SELECT * FROM campaigns WHERE id = ? AND creator_id = ?");
    $edit_stmt->execute([$edit_id, $user_id]);
    $edit_campaign = $edit_stmt->fetch();
}

// Fetch user's help requests
$requests_stmt = $pdo->prepare("SELECT * FROM help_requests WHERE user_id = ? ORDER BY created_at DESC");
$requests_stmt->execute([$user_id]);
$my_requests = $requests_stmt->fetchAll();

// Fetch campaigns created by this user
$campaigns_stmt = $pdo->prepare("
    SELECT c.*, hr.campaign_image AS req_image
    FROM campaigns c
    LEFT JOIN help_requests hr ON c.help_request_id = hr.id
    WHERE c.creator_id = ?
    ORDER BY c.created_at DESC
");
$campaigns_stmt->execute([$user_id]);
$my_campaigns = $campaigns_stmt->fetchAll();

// Fetch user's pending campaign edits/deletes keyed by campaign_id
$pending_camp_stmt = $pdo->prepare("SELECT * FROM pending_campaign_edits WHERE user_id = ? AND status = 'pending'");
$pending_camp_stmt->execute([$user_id]);
$pending_camp_edits = [];
foreach ($pending_camp_stmt->fetchAll() as $pce) {
    $pending_camp_edits[(int)$pce['campaign_id']] = $pce;
}

// Fetch user's donation summary
$don_summary_stmt = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total FROM donations WHERE donor_id = ?");
$don_summary_stmt->execute([$user_id]);
$don_summary = $don_summary_stmt->fetch();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>My Profile - Donation & Fundraising System</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container">
    <div class="header">
        <div>
            <h2>My Profile</h2>
            <small class="text-muted text-upper">Role: <?php echo htmlspecialchars($user['role']); ?></small>
        </div>
        <div class="nav-links">
            <?php renderNotificationBell($notif_unread_count, $notif_items, false); ?>
            <a href="index.php">View Portal</a>
            <a href="donation_history.php">My Donations</a>
            <a href="logout.php" class="logout-btn">Logout</a>
        </div>
    </div>

    <?php if (!empty($message)): ?>
        <div class="message"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>
    <?php if (!empty($error)): ?>
        <div class="message error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <!-- PROFILE OVERVIEW CARD WITH EDIT PROFILE & SUBMIT REQUEST BUTTONS -->
    <div class="card card-subtle">
        <div class="flex-between-start">
            <div>
                <h3 class="mb-4"><?php echo htmlspecialchars($user['name']); ?></h3>
                <span class="badge-approved"><?php echo htmlspecialchars(ucfirst($user['role'])); ?></span>
                <?php if ($pending_profile_edit): ?>
                    <span class="badge-pending ml-6">Profile Edit Pending Approval</span>
                <?php endif; ?>
            </div>

            <div class="flex-gap-10">
                <a href="profile.php" class="btn-secondary">Edit Profile</a>
                <?php if ($is_creator_role): ?>
                    <a href="request_help.php" class="btn">+ Submit Request</a>
                <?php endif; ?>
            </div>
        </div>

        <div class="details-grid details-grid-flush">
            <span>Email: <strong><?php echo htmlspecialchars($user['email']); ?></strong></span>
            <span>NIC / Reg No: <strong><?php echo htmlspecialchars($user['nic_or_reg_no'] ?: '-'); ?></strong></span>
            <span>Mobile: <strong><?php echo htmlspecialchars($user['mobile_number'] ?: '-'); ?></strong></span>
            <span>Address: <strong><?php echo htmlspecialchars($user['address'] ?: '-'); ?></strong></span>
        </div>

        <div class="stats-grid stats-grid-no-bottom">
            <div class="stat-box">
                <h4>My Campaigns</h4>
                <p><?php echo count($my_campaigns); ?></p>
            </div>
            <div class="stat-box">
                <h4>Help Requests</h4>
                <p><?php echo count($my_requests); ?></p>
            </div>
            <div class="stat-box">
                <h4>My Donations</h4>
                <p class="text-success">Rs. <?php echo number_format((float)$don_summary['total'], 2); ?> <small class="text-muted">(<?php echo (int)$don_summary['cnt']; ?>)</small></p>
            </div>
        </div>
    </div>

    <?php if ($edit_campaign): ?>
        <?php
            $prefill = $pending_camp_edits[(int)$edit_campaign['id']] ?? $edit_campaign;
            $previewImg = $prefill['campaign_image'] ?? ($edit_campaign['campaign_image'] ?? '');
            $isPendingDelete = (($prefill['request_type'] ?? 'edit') === 'delete');
        ?>
        <div class="card card-edit-panel">
            <h3>Edit Campaign #<?php echo (int)$edit_campaign['id']; ?></h3>
            <p class="text-muted text-sm mb-15">Changes or deletion requests will be sent to an administrator for approval before taking effect.</p>

            <?php if ($isPendingDelete): ?>
                <div class="message error mb-15">
                    A deletion request for this campaign is currently pending administrator approval.
                </div>
            <?php endif; ?>

            <form action="dashboard.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="edit_my_campaign">
                <input type="hidden" name="campaign_id" value="<?php echo (int)$edit_campaign['id']; ?>">

                <div class="form-group">
                    <label>Campaign Title</label>
                    <input type="text" name="title" value="<?php echo htmlspecialchars($prefill['title']); ?>" required>
                </div>

                <div class="form-group">
                    <label>Description</label>
                    <textarea name="description" required><?php echo htmlspecialchars($prefill['description']); ?></textarea>
                </div>

                <div class="form-group">
                    <label>Target Amount (Rs.)</label>
                    <input type="number" step="0.01" name="target_amount" value="<?php echo htmlspecialchars($prefill['target_amount']); ?>" required>
                </div>

                <div class="allocation-row form-group">
                    <div>
                        <label>Start Date</label>
                        <input type="date" name="start_date" value="<?php echo htmlspecialchars($prefill['start_date'] ?? ''); ?>">
                    </div>
                    <div>
                        <label>End Date</label>
                        <input type="date" name="end_date" value="<?php echo htmlspecialchars($prefill['end_date'] ?? ''); ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label>Display Image (JPG, PNG, WEBP, GIF — Max 5MB)</label>
                    <?php if (!empty($previewImg)): ?>
                        <div class="preview-img-box">
                            <img src="<?php echo htmlspecialchars($previewImg); ?>" alt="Current Display Image">
                        </div>
                    <?php endif; ?>
                    <input type="file" name="campaign_image" accept="image/jpeg,image/png,image/webp,image/gif">
                </div>

                <div class="flex-between-center mt-15">
                    <div>
                        <button type="submit">Submit Edit for Admin Approval</button>
                        <a href="dashboard.php" class="btn-secondary ml-10">Cancel</a>
                    </div>
                    <button
                        type="submit"
                        form="delete-campaign-form-<?php echo (int)$edit_campaign['id']; ?>"
                        class="btn-reject"
                        <?php echo $isPendingDelete ? 'disabled' : ''; ?>
                    >
                        Delete Campaign
                    </button>
                </div>
            </form>

            <form
                id="delete-campaign-form-<?php echo (int)$edit_campaign['id']; ?>"
                action="dashboard.php"
                method="POST"
                onsubmit="return confirm('Request permanent deletion of this campaign? It will be deleted once an administrator approves.');"
            >
                <input type="hidden" name="action" value="request_delete_campaign">
                <input type="hidden" name="campaign_id" value="<?php echo (int)$edit_campaign['id']; ?>">
            </form>
        </div>
    <?php endif; ?>

    <?php if ($is_creator_role): ?>
        <div class="card">
            <h3 class="mb-12">My Help Requests</h3>

            <?php if (count($my_requests) > 0): ?>
                <table>
                    <thead>
                        <tr>
                            <th>Title</th>
                            <th>Target Amount</th>
                            <th>Status</th>
                            <th>Date Submitted</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($my_requests as $req): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($req['title']); ?></td>
                                <td>Rs. <?php echo number_format($req['target_amount'], 2); ?></td>
                                <td>
                                    <span class="badge-<?php echo htmlspecialchars($req['status']); ?>">
                                        <?php echo ucfirst(htmlspecialchars($req['status'])); ?>
                                    </span>
                                </td>
                                <td><?php echo htmlspecialchars($req['created_at']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="text-muted mt-12">You have not submitted any help requests yet.</p>
            <?php endif; ?>
        </div>

        <div class="card">
            <h3>My Campaigns & Record Expenses</h3>
            <p class="text-muted mb-15">Edits or deletion requests for your campaigns require admin approval; you can also record post-campaign expenses here.</p>

            <?php if (count($my_campaigns) > 0): ?>
                <?php foreach ($my_campaigns as $camp): ?>
                    <?php
                        $displayImg = $camp['campaign_image'] ?? ($camp['req_image'] ?? '');
                        $pendingItem = $pending_camp_edits[(int)$camp['id']] ?? null;
                    ?>
                    <div class="card nested-card">
                        <?php if (!empty($displayImg)): ?>
                            <div class="dashboard-camp-banner">
                                <img src="<?php echo htmlspecialchars($displayImg); ?>" alt="Campaign Display Image">
                            </div>
                        <?php endif; ?>

                        <div class="flex-between-center">
                            <div>
                                <h4 class="m-0 d-inline-block"><?php echo htmlspecialchars($camp['title']); ?></h4>
                                <?php if ($pendingItem): ?>
                                    <?php if (($pendingItem['request_type'] ?? 'edit') === 'delete'): ?>
                                        <span class="badge-rejected ml-8">Deletion Pending Approval</span>
                                    <?php else: ?>
                                        <span class="badge-pending ml-8">Edit Pending Approval</span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                            <a href="dashboard.php?edit_campaign=<?php echo (int)$camp['id']; ?>" class="btn-secondary btn-xs">Edit Campaign</a>
                        </div>

                        <?php if (!empty($camp['start_date']) || !empty($camp['end_date'])): ?>
                            <p class="text-muted mt-6 text-sm">
                                Period: <strong><?php echo htmlspecialchars($camp['start_date'] ?? '-'); ?></strong> to <strong><?php echo htmlspecialchars($camp['end_date'] ?? '-'); ?></strong>
                            </p>
                        <?php endif; ?>

                        <p class="text-muted mt-8 mb-8">
                            Target: <strong>Rs. <?php echo number_format($camp['target_amount'], 2); ?></strong> |
                            Collected: <strong class="text-success">Rs. <?php echo number_format($camp['collected_amount'], 2); ?></strong>
                        </p>

                        <?php
                            $exp_stmt = $pdo->prepare("SELECT * FROM expenses WHERE campaign_id = ? ORDER BY spent_date DESC");
                            $exp_stmt->execute([$camp['id']]);
                            $expenses = $exp_stmt->fetchAll();
                        ?>
                        <div class="mt-10">
                            <strong>Recorded Expenses (Post-Campaign Costs):</strong>
                            <?php if (count($expenses) > 0): ?>
                                <ul class="styled-list">
                                    <?php foreach ($expenses as $exp): ?>
                                        <li><?php echo htmlspecialchars($exp['spent_date']); ?> - <strong>Rs. <?php echo number_format($exp['amount'], 2); ?></strong>: <?php echo htmlspecialchars($exp['description']); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <p class="text-muted text-sm mt-5">No expenses recorded yet.</p>
                            <?php endif; ?>
                        </div>

                        <div class="expense-form">
                            <strong class="text-heading-dark">Record a New Expense:</strong>
                            <form action="dashboard.php" method="POST" class="mt-8">
                                <input type="hidden" name="expense_campaign_id" value="<?php echo (int)$camp['id']; ?>">
                                <div class="allocation-row">
                                    <input type="number" step="0.01" name="expense_amount" placeholder="Amount Spent (Rs.)" required>
                                    <input type="date" name="spent_date" required>
                                </div>
                                <textarea name="expense_description" class="textarea-xs" placeholder="Description of expense (e.g., Paid hospital surgery bill)" required></textarea>
                                <button type="submit" class="btn-submit mt-8">Add Expense Record</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="text-muted m-0">No campaigns found under your account.</p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="no-data">
            <p>You are registered as a <strong>Donor</strong>. View your contributions under <a href="donation_history.php" class="table-link">My Donations</a> or browse active campaigns on the <a href="index.php" class="table-link">Portal</a>.</p>
        </div>
    <?php endif; ?>
</div>
<?php renderFloatingHelpButton($admin_contact_email); ?>
</body>
</html>