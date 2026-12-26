<?php
session_start();
require_once 'db.php';
require_once 'helpers.php';
require_once 'ui_widgets.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$logged_in_id = (int)$_SESSION['user_id'];
$is_admin = (($_SESSION['role'] ?? '') === 'admin');

if ($is_admin) {
    $target_user_id = 0;
    if (isset($_GET['user_id']) && ctype_digit($_GET['user_id'])) {
        $target_user_id = (int)$_GET['user_id'];
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['target_user_id']) && ctype_digit($_POST['target_user_id'])) {
        $target_user_id = (int)$_POST['target_user_id'];
    }

    if ($target_user_id <= 0 || $target_user_id === $logged_in_id) {
        header("Location: admin_dashboard.php");
        exit();
    }
} else {
    $target_user_id = $logged_in_id;
}

$message = "";
$error = "";

$stmt = $pdo->prepare("SELECT id, name, email, role, nic_or_reg_no, address, mobile_number, status FROM users WHERE id = ?");
$stmt->execute([$target_user_id]);
$user = $stmt->fetch();

if (!$user) {
    die("User account not found.");
}

$pending_stmt = $pdo->prepare("SELECT * FROM pending_profile_edits WHERE user_id = ? AND status = 'pending' ORDER BY created_at DESC LIMIT 1");
$pending_stmt->execute([$target_user_id]);
$pending_edit = $pending_stmt->fetch();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $error = "Invalid form token. Please refresh and try again.";
    } else {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $nic_or_reg_no = normalizeNicOrReg($_POST['nic_or_reg_no'] ?? '');
        $mobile_number = normalizeMobile($_POST['mobile_number'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($name === '' || $email === '' || $nic_or_reg_no === null || $mobile_number === null || $address === '') {
            $error = "Please fill in all required profile fields.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "Please enter a valid email address.";
        } else {
            $dup_sql = "
                SELECT email, nic_or_reg_no, mobile_number
                FROM users
                WHERE id != ?
                  AND (
                        LOWER(TRIM(email)) = LOWER(?)
                     OR UPPER(TRIM(nic_or_reg_no)) = ?
                     OR REPLACE(REPLACE(TRIM(mobile_number), ' ', ''), '-', '') = ?
                  )
                LIMIT 1
            ";
            $dup_stmt = $pdo->prepare($dup_sql);
            $dup_stmt->execute([$target_user_id, $email, $nic_or_reg_no, $mobile_number]);
            $dup_user = $dup_stmt->fetch(PDO::FETCH_ASSOC);

            if ($dup_user) {
                if (strcasecmp((string)$dup_user['email'], $email) === 0) {
                    $error = "That email address is already used by another account.";
                } elseif (strtoupper(trim((string)$dup_user['nic_or_reg_no'])) === $nic_or_reg_no) {
                    $error = "That NIC / Registration Number is already used by another account.";
                } else {
                    $error = "That mobile number is already used by another account.";
                }
            } else {
                try {
                    if ($is_admin) {
                        $role = $user['role'];
                        $status = $user['status'];
                        $allowed_roles = ['donor', 'requester', 'organization', 'admin'];
                        $allowed_statuses = ['pending', 'approved', 'rejected'];
                        if (in_array($_POST['role'] ?? '', $allowed_roles, true)) {
                            $role = $_POST['role'];
                        }
                        if (in_array($_POST['status'] ?? '', $allowed_statuses, true)) {
                            $status = $_POST['status'];
                        }

                        if (!empty($password)) {
                            $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                            $upd_stmt = $pdo->prepare("
                                UPDATE users
                                SET name = ?, email = ?, password = ?, role = ?, nic_or_reg_no = ?, address = ?, mobile_number = ?, status = ?
                                WHERE id = ?
                            ");
                            $upd_stmt->execute([
                                $name, $email, $hashed_password, $role, $nic_or_reg_no, $address, $mobile_number, $status, $target_user_id
                            ]);
                        } else {
                            $upd_stmt = $pdo->prepare("
                                UPDATE users
                                SET name = ?, email = ?, role = ?, nic_or_reg_no = ?, address = ?, mobile_number = ?, status = ?
                                WHERE id = ?
                            ");
                            $upd_stmt->execute([
                                $name, $email, $role, $nic_or_reg_no, $address, $mobile_number, $status, $target_user_id
                            ]);
                        }

                        $stmt->execute([$target_user_id]);
                        $user = $stmt->fetch();
                        $message = "User profile updated successfully!";
                    } else {
                        $password_hash = !empty($password)
                            ? password_hash($password, PASSWORD_DEFAULT)
                            : ($pending_edit['password_hash'] ?? null);

                        if ($pending_edit) {
                            $req_upd = $pdo->prepare("
                                UPDATE pending_profile_edits
                                SET name = ?, email = ?, password_hash = ?, nic_or_reg_no = ?, mobile_number = ?, address = ?, created_at = CURRENT_TIMESTAMP
                                WHERE id = ? AND user_id = ? AND status = 'pending'
                            ");
                            $req_upd->execute([
                                $name, $email, $password_hash, $nic_or_reg_no, $mobile_number, $address, $pending_edit['id'], $target_user_id
                            ]);
                        } else {
                            $req_ins = $pdo->prepare("
                                INSERT INTO pending_profile_edits (user_id, name, email, password_hash, nic_or_reg_no, mobile_number, address, status)
                                VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')
                            ");
                            $req_ins->execute([
                                $target_user_id, $name, $email, $password_hash, $nic_or_reg_no, $mobile_number, $address
                            ]);
                        }

                        $pending_stmt->execute([$target_user_id]);
                        $pending_edit = $pending_stmt->fetch();
                        $message = "Your profile changes have been submitted for admin approval!";
                    }
                } catch (Exception $e) {
                    $error = "Error saving profile changes: " . $e->getMessage();
                }
            }
        }
    }
}

$back_url = 'index.php';
if ($is_admin) {
    $back_url = 'admin_dashboard.php';
} elseif (in_array($_SESSION['role'] ?? '', ['requester', 'organization'], true)) {
    $back_url = 'dashboard.php';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo $is_admin ? 'Manage User Profile' : 'My Profile'; ?> - Donation &amp; Fundraising System</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container container-medium">
    <div class="nav-links nav-links-split">
        <div class="nav-group">
            <a href="<?php echo htmlspecialchars($back_url); ?>">&larr; Back</a>
            <?php if (!$is_admin): ?>
                <a href="index.php">Portal</a>
            <?php endif; ?>
            <a href="vision_mission.php">Vision &amp; Mission</a>
            <a href="contact.php">Contact Us</a>
        </div>
        <?php renderNotificationBell($notif_unread_count, $notif_items, $is_admin); ?>
    </div>

    <h2><?php echo $is_admin ? 'Manage User Profile #' . (int)$user['id'] : 'My Profile'; ?></h2>
    <p class="text-muted mb-20">
        <?php if ($is_admin): ?>
            Updating account details for <strong><?php echo htmlspecialchars($user['name']); ?></strong>.
        <?php else: ?>
            Any changes you save will be sent to an administrator for approval before updating your live profile.
        <?php endif; ?>
    </p>

    <?php if (!$is_admin && $pending_edit): ?>
        <div class="card card-pending-banner">
            <span class="badge-pending mb-8">Pending Admin Approval</span>
            <p class="text-small mt-6">
                Submitted update: <strong><?php echo htmlspecialchars($pending_edit['name']); ?></strong> (<?php echo htmlspecialchars($pending_edit['email']); ?>),
                NIC/Reg: <strong><?php echo htmlspecialchars($pending_edit['nic_or_reg_no']); ?></strong>,
                Mobile: <strong><?php echo htmlspecialchars($pending_edit['mobile_number']); ?></strong>.
            </p>
        </div>
    <?php endif; ?>

    <?php if (!empty($message)): ?>
        <div class="message"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>
    <?php if (!empty($error)): ?>
        <div class="message error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <form action="profile.php<?php echo $is_admin ? '?user_id=' . (int)$user['id'] : ''; ?>" method="POST">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken()); ?>">
        <input type="hidden" name="target_user_id" value="<?php echo (int)$user['id']; ?>">

        <div class="form-group">
            <label>Full Name / Organization Name</label>
            <input type="text" name="name" value="<?php echo htmlspecialchars($pending_edit['name'] ?? $user['name']); ?>" required>
        </div>

        <div class="form-group">
            <label>Email Address</label>
            <input type="email" name="email" value="<?php echo htmlspecialchars($pending_edit['email'] ?? $user['email']); ?>" required>
        </div>

        <div class="form-group">
            <label>NIC Number / Registration Number</label>
            <input type="text" name="nic_or_reg_no" value="<?php echo htmlspecialchars($pending_edit['nic_or_reg_no'] ?? ($user['nic_or_reg_no'] ?? '')); ?>" required>
        </div>

        <div class="form-group">
            <label>Mobile Number</label>
            <input type="text" name="mobile_number" value="<?php echo htmlspecialchars($pending_edit['mobile_number'] ?? ($user['mobile_number'] ?? '')); ?>" required>
        </div>

        <div class="form-group">
            <label>Address</label>
            <textarea name="address" required class="textarea-sm"><?php echo htmlspecialchars($pending_edit['address'] ?? ($user['address'] ?? '')); ?></textarea>
        </div>

        <?php if ($is_admin): ?>
            <div class="allocation-row form-group">
                <div>
                    <label>Role</label>
                    <select name="role" required>
                        <option value="donor" <?php echo $user['role'] === 'donor' ? 'selected' : ''; ?>>Donor</option>
                        <option value="requester" <?php echo $user['role'] === 'requester' ? 'selected' : ''; ?>>Requester</option>
                        <option value="organization" <?php echo $user['role'] === 'organization' ? 'selected' : ''; ?>>Organization</option>
                        <option value="admin" <?php echo $user['role'] === 'admin' ? 'selected' : ''; ?>>Admin</option>
                    </select>
                </div>
                <div>
                    <label>Account Status</label>
                    <select name="status" required>
                        <option value="pending" <?php echo ($user['status'] ?? '') === 'pending' ? 'selected' : ''; ?>>Pending</option>
                        <option value="approved" <?php echo ($user['status'] ?? '') === 'approved' ? 'selected' : ''; ?>>Approved</option>
                        <option value="rejected" <?php echo ($user['status'] ?? '') === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                    </select>
                </div>
            </div>
        <?php endif; ?>

        <div class="form-group">
            <label>New Password (Leave blank to keep current password)</label>
            <input type="password" name="password" placeholder="Enter new password only if changing">
        </div>

        <button type="submit" class="btn-success btn-block">
            <?php echo $is_admin ? 'Save Profile Changes' : 'Submit Profile Changes for Approval'; ?>
        </button>
    </form>
</div>
<?php renderFloatingHelpButton($admin_contact_email); ?>
</body>
</html>