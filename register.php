<?php
session_start();
require_once 'db.php';
require_once 'helpers.php';

$message = "";
$error = "";

function handleVerificationDocumentUpload(string $fieldName, bool $isRequired, string &$errorMsg): ?string {
    if (!isset($_FILES[$fieldName]) || $_FILES[$fieldName]['error'] === UPLOAD_ERR_NO_FILE) {
        if ($isRequired) {
            $errorMsg = "Please upload your NIC or organization registration document.";
        }
        return null;
    }

    if ($_FILES[$fieldName]['error'] !== UPLOAD_ERR_OK) {
        $errorMsg = "Error uploading verification document. Please try again.";
        return null;
    }

    $max_bytes = 5 * 1024 * 1024;
    if ($_FILES[$fieldName]['size'] > $max_bytes) {
        $errorMsg = "Verification document must be 5 MB or smaller.";
        return null;
    }

    $allowed_mimes = [
        'application/pdf' => 'pdf',
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp'
    ];

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detected_mime = $finfo->file($_FILES[$fieldName]['tmp_name']);

    $ext = strtolower(pathinfo($_FILES[$fieldName]['name'], PATHINFO_EXTENSION));
    $allowed_exts = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    if (!isset($allowed_mimes[$detected_mime]) || !in_array($ext, $allowed_exts, true)) {
        $errorMsg = "Invalid file type. Please upload a PDF, JPG, PNG, or WEBP file.";
        return null;
    }

    $upload_dir = __DIR__ . '/uploads/verifications';
    if (!is_dir($upload_dir) && !mkdir($upload_dir, 0755, true)) {
        $errorMsg = "Failed to create verification upload folder.";
        return null;
    }

    $safe_ext = ($ext === 'jpeg') ? 'jpg' : $allowed_mimes[$detected_mime];
    $filename = 'verify_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $safe_ext;
    $full_path = $upload_dir . '/' . $filename;

    if (!move_uploaded_file($_FILES[$fieldName]['tmp_name'], $full_path)) {
        $errorMsg = "Failed to save uploaded verification document.";
        return null;
    }

    return 'uploads/verifications/' . $filename;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $error = "Invalid form token. Please refresh and try again.";
    } else {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password_raw = $_POST['password'] ?? '';
        $role = trim($_POST['role'] ?? 'donor');
        $nic_or_reg_no = normalizeNicOrReg($_POST['nic_or_reg_no'] ?? '');
        $mobile_number = normalizeMobile($_POST['mobile_number'] ?? '');
        $address = trim($_POST['address'] ?? '');

        $allowed_roles = ['donor', 'requester', 'organization'];
        if (!in_array($role, $allowed_roles, true)) {
            $role = 'donor';
        }

        $doc_required = in_array($role, ['requester', 'organization'], true);

        if ($name === '' || $email === '' || $password_raw === '') {
            $error = "Please fill in all required fields.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "Please enter a valid email address.";
        } elseif (strlen($password_raw) < 6) {
            $error = "Password must be at least 6 characters long.";
        } elseif ($doc_required && $nic_or_reg_no === null) {
            $error = "Please enter your NIC or Registration Number.";
        } else {
            $doc_path = handleVerificationDocumentUpload('verification_document', $doc_required, $error);

            if ($error === '') {
                try {
                    $dup_sql = "SELECT email, nic_or_reg_no, mobile_number FROM users WHERE LOWER(TRIM(email)) = LOWER(?)";
                    $dup_params = [$email];

                    if ($nic_or_reg_no !== null) {
                        $dup_sql .= " OR UPPER(TRIM(nic_or_reg_no)) = ?";
                        $dup_params[] = $nic_or_reg_no;
                    }
                    if ($mobile_number !== null) {
                        $dup_sql .= " OR REPLACE(REPLACE(TRIM(mobile_number), ' ', ''), '-', '') = ?";
                        $dup_params[] = $mobile_number;
                    }
                    $dup_sql .= " LIMIT 1";

                    $check_stmt = $pdo->prepare($dup_sql);
                    $check_stmt->execute($dup_params);
                    $existing = $check_stmt->fetch(PDO::FETCH_ASSOC);

                    if ($existing) {
                        if ($doc_path && file_exists(__DIR__ . '/' . $doc_path)) {
                            unlink(__DIR__ . '/' . $doc_path);
                        }
                        if (strcasecmp((string)$existing['email'], $email) === 0) {
                            $error = "An account with this email address already exists.";
                        } elseif ($nic_or_reg_no !== null && strtoupper(trim((string)$existing['nic_or_reg_no'])) === $nic_or_reg_no) {
                            $error = "An account with this NIC / Registration Number already exists.";
                        } else {
                            $error = "An account with this mobile number already exists.";
                        }
                    } else {
                        $password_hash = password_hash($password_raw, PASSWORD_DEFAULT);
                        $stmt = $pdo->prepare("
                            INSERT INTO users (name, email, password, role, status, nic_or_reg_no, mobile_number, address, verification_document)
                            VALUES (?, ?, ?, ?, 'pending', ?, ?, ?, ?)
                        ");
                        $stmt->execute([
                            $name,
                            $email,
                            $password_hash,
                            $role,
                            $nic_or_reg_no,
                            $mobile_number,
                            $address !== '' ? $address : null,
                            $doc_path
                        ]);
                        $message = "Welcome to the OpenHands family! Your registration is pending administrator verification.";
                    }
                } catch (Exception $e) {
                    if ($doc_path && file_exists(__DIR__ . '/' . $doc_path)) {
                        unlink(__DIR__ . '/' . $doc_path);
                    }
                    $error = "Registration failed: " . $e->getMessage();
                }
            }
        }
    }
}

$selected_role = $_POST['role'] ?? 'requester';
$is_doc_required_ui = in_array($selected_role, ['requester', 'organization'], true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Join OpenHands — Every Helping Hand Matters</title>
    <link rel="stylesheet" href="style.css">
</head>
<body class="login-page">
<div class="auth-card">
    <div class="auth-top-bar">
        <a href="index.php" class="btn btn-xs">Back to Home</a>
    </div>

    <div class="auth-brand-header">
        <div class="auth-logo-badge">
            <img src="Images/Logo.jpg" alt="OpenHands Logo">
        </div>
        <h1 class="auth-brand-title">Join OpenHands</h1>
        <span class="auth-brand-tagline">Every Helping Hand Matters</span>
        <p class="auth-subtext">Become part of our family as a donor, help requester, or charity.</p>
    </div>

    <?php if ($message !== ''): ?>
        <div class="message"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="message error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <form action="register.php" method="POST" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken()); ?>">

        <div class="form-group">
            <label for="name">Full Name / Organization Name</label>
            <input type="text" id="name" name="name" value="<?php echo htmlspecialchars($_POST['name'] ?? ''); ?>" required>
        </div>

        <div class="form-group">
            <label for="email">Email Address</label>
            <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" required>
        </div>

        <div class="form-group">
            <label for="password">Password (min 6 characters)</label>
            <input type="password" id="password" name="password" required>
        </div>

        <div class="form-group">
            <label for="role">Register As</label>
            <select id="role" name="role" required onchange="updateDocRequirement()">
                <option value="requester" <?php echo $selected_role === 'requester' ? 'selected' : ''; ?>>Help Requester (Individual)</option>
                <option value="organization" <?php echo $selected_role === 'organization' ? 'selected' : ''; ?>>Organization / Charity</option>
                <option value="donor" <?php echo $selected_role === 'donor' ? 'selected' : ''; ?>>Donor</option>
            </select>
        </div>

        <div class="form-group">
            <label for="nic_or_reg_no">NIC Number or Registration Number <span id="idReqStar"><?php echo $is_doc_required_ui ? '*' : ''; ?></span></label>
            <input type="text" id="nic_or_reg_no" name="nic_or_reg_no" value="<?php echo htmlspecialchars($_POST['nic_or_reg_no'] ?? ''); ?>" placeholder="e.g., 199512345678 or NGO Reg No">
        </div>

        <div class="form-group">
            <label for="mobile_number">Mobile Number</label>
            <input type="text" id="mobile_number" name="mobile_number" value="<?php echo htmlspecialchars($_POST['mobile_number'] ?? ''); ?>" placeholder="e.g., 0771234567">
        </div>

        <div class="form-group">
            <label for="address">Address</label>
            <textarea id="address" name="address" class="textarea-sm"><?php echo htmlspecialchars($_POST['address'] ?? ''); ?></textarea>
        </div>

        <div class="form-group">
            <label for="verification_document">
                NIC or Registration Document <span id="docReqStar"><?php echo $is_doc_required_ui ? '*' : '(Optional)'; ?></span>
            </label>
            <input
                type="file"
                id="verification_document"
                name="verification_document"
                accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp"
                <?php echo $is_doc_required_ui ? 'required' : ''; ?>
            >
            <small id="docHelpText" class="text-small form-help-text">
                <?php echo $is_doc_required_ui
                    ? 'Required for help requesters and organizations. Upload NIC copy or registration certificate (PDF, JPG, PNG, WEBP — max 5 MB).'
                    : 'Optional for donors. Upload NIC or registration document if desired (PDF, JPG, PNG, WEBP — max 5 MB).'; ?>
            </small>
        </div>

        <button type="submit" class="btn-block">Submit Registration</button>
    </form>

    <p class="text-muted auth-footer-simple">
        Already have an account? <a href="login.php" class="auth-link">Login here</a><br>
        <span class="d-inline-block mt-6">
            <a href="vision_mission.php" class="auth-link">Vision &amp; Mission</a> &middot;
            <a href="contact.php" class="auth-link">Contact Us</a>
        </span>
    </p>
</div>

<script>
function updateDocRequirement() {
    const roleSelect = document.getElementById('role');
    const fileInput = document.getElementById('verification_document');
    const idInput = document.getElementById('nic_or_reg_no');
    const docStar = document.getElementById('docReqStar');
    const idStar = document.getElementById('idReqStar');
    const helpText = document.getElementById('docHelpText');

    const needsDoc = (roleSelect.value === 'requester' || roleSelect.value === 'organization');
    fileInput.required = needsDoc;
    idInput.required = needsDoc;

    if (needsDoc) {
        docStar.textContent = '*';
        idStar.textContent = '*';
        helpText.textContent = 'Required for help requesters and organizations. Upload NIC copy or registration certificate (PDF, JPG, PNG, WEBP — max 5 MB).';
    } else {
        docStar.textContent = '(Optional)';
        idStar.textContent = '';
        helpText.textContent = 'Optional for donors. Upload NIC or registration document if desired (PDF, JPG, PNG, WEBP — max 5 MB).';
    }
}
</script>
</body>
</html>