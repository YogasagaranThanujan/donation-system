<?php
session_start();
require_once 'db.php';
require_once 'helpers.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['requester', 'organization'], true)) {
    header("Location: login.php");
    exit();
}

$message = "";
$is_success = false;

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $message = "Invalid form token. Please refresh and try again.";
    } else {
        $user_id = (int)$_SESSION['user_id'];
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $target_amount = trim($_POST['target_amount'] ?? '');
        $start_date = $_POST['start_date'] ?? '';
        $end_date = $_POST['end_date'] ?? '';

        $purposes = $_POST['purpose'] ?? [];
        $amounts = $_POST['allocation_amount'] ?? [];

        if (empty($start_date) || empty($end_date)) {
            $message = "Please select both a campaign start date and end date.";
        } elseif ($end_date < $start_date) {
            $message = "Campaign end date cannot be earlier than the start date.";
        } elseif (
            isset($_FILES['verification_doc']) && $_FILES['verification_doc']['error'] === UPLOAD_ERR_OK &&
            isset($_FILES['campaign_image']) && $_FILES['campaign_image']['error'] === UPLOAD_ERR_OK
        ) {
            $maxBytes = 5 * 1024 * 1024;
            if ($_FILES['verification_doc']['size'] > $maxBytes || $_FILES['campaign_image']['size'] > $maxBytes) {
                $message = "Uploaded files must be 5 MB or smaller.";
            } else {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $doc_mime = $finfo->file($_FILES['verification_doc']['tmp_name']);
                $img_mime = $finfo->file($_FILES['campaign_image']['tmp_name']);

                $doc_mimes = [
                    'application/pdf' => 'pdf',
                    'image/jpeg'      => 'jpg',
                    'image/png'       => 'png',
                ];
                $img_mimes = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                ];

                if (isset($doc_mimes[$doc_mime]) && isset($img_mimes[$img_mime])) {
                    $upload_dir = __DIR__ . '/uploads/';
                    if (!is_dir($upload_dir) && !mkdir($upload_dir, 0755, true)) {
                        $message = "Failed to create upload directory.";
                    } else {
                        $new_doc_filename = uniqid('doc_', true) . '.' . $doc_mimes[$doc_mime];
                        $doc_rel = 'uploads/' . $new_doc_filename;
                        $doc_destination = $upload_dir . $new_doc_filename;

                        $new_img_filename = uniqid('campaign_', true) . '.' . $img_mimes[$img_mime];
                        $img_rel = 'uploads/' . $new_img_filename;
                        $img_destination = $upload_dir . $new_img_filename;

                        if (move_uploaded_file($_FILES['verification_doc']['tmp_name'], $doc_destination) && move_uploaded_file($_FILES['campaign_image']['tmp_name'], $img_destination)) {
                            try {
                                $pdo->beginTransaction();

                                $stmt = $pdo->prepare(
                                    "INSERT INTO help_requests (user_id, title, description, target_amount, start_date, end_date, document_path, campaign_image, status)
                                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending')"
                                );
                                $stmt->execute([
                                    $user_id, $title, $description, $target_amount,
                                    $start_date, $end_date, $doc_rel, $img_rel
                                ]);
                                $help_request_id = $pdo->lastInsertId();

                                $alloc_stmt = $pdo->prepare("INSERT INTO proposed_allocations (help_request_id, amount, purpose) VALUES (?, ?, ?)");
                                for ($i = 0; $i < count($purposes); $i++) {
                                    if (!empty($purposes[$i]) && is_numeric($amounts[$i] ?? null) && (float)$amounts[$i] > 0) {
                                        $alloc_stmt->execute([$help_request_id, (float)$amounts[$i], trim($purposes[$i])]);
                                    }
                                }

                                $pdo->commit();
                                $message = "Help request submitted successfully! It is pending admin review.";
                                $is_success = true;
                            } catch (Exception $e) {
                                $pdo->rollBack();
                                $message = "Database error: " . $e->getMessage();
                            }
                        } else {
                            $message = "Error moving uploaded files.";
                        }
                    }
                } else {
                    $message = "Invalid file type. Ensure verification doc is PDF/JPG/PNG and campaign image is JPG/PNG.";
                }
            }
        } else {
            $message = "Please upload both a mandatory verification document and a campaign image.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Request Help - Donation &amp; Fundraising System</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container">
    <div class="nav-links nav-links-left">
        <a href="dashboard.php">&larr; Back to Dashboard</a>
        <a href="vision_mission.php">Vision &amp; Mission</a>
        <a href="contact.php">Contact Us</a>
    </div>

    <h2>Submit a Help Request</h2>
    <p class="text-muted mb-20">Please provide your campaign details, dates, verification document, cover picture, and planned fund allocations.</p>

    <?php if (!empty($message)): ?>
        <div class="message <?php echo !$is_success ? 'error' : ''; ?>">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <form action="request_help.php" method="POST" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken()); ?>">

        <div class="form-group">
            <label>Campaign / Request Title</label>
            <input type="text" name="title" required placeholder="e.g., Emergency Surgery for John">
        </div>

        <div class="form-group">
            <label>Description / Story</label>
            <textarea name="description" required placeholder="Explain why help is needed in detail..."></textarea>
        </div>

        <div class="form-group">
            <label>Target Amount (Rs.)</label>
            <input type="number" step="0.01" name="target_amount" required placeholder="e.g., 50000.00">
        </div>

        <div class="allocation-row form-group">
            <div>
                <label>Campaign Start Date</label>
                <input type="date" id="start_date" name="start_date" required>
            </div>
            <div>
                <label>Campaign End Date</label>
                <input type="date" id="end_date" name="end_date" required>
            </div>
        </div>

        <div class="form-group">
            <label>Campaign Display Picture (JPG, PNG)</label>
            <input type="file" name="campaign_image" accept="image/jpeg,image/png" required>
        </div>

        <div class="form-group">
            <label>Mandatory Verification Document (PDF, JPG, PNG)</label>
            <input type="file" name="verification_doc" accept=".pdf,.jpg,.jpeg,.png" required>
        </div>

        <div class="section-divider"></div>
        <h3>Proposed Fund Allocations (The Plan)</h3>
        <p class="text-muted mb-12">Break down how the funds will be used so donors can see your plan.</p>

        <div id="allocations-container">
            <div class="allocation-row">
                <input type="text" name="purpose[]" placeholder="Purpose (e.g., Hospital Surgery Fee)" required>
                <input type="number" step="0.01" name="allocation_amount[]" placeholder="Amount (Rs.)" required>
            </div>
        </div>

        <button type="button" class="btn-secondary" onclick="addAllocationRow()">+ Add Another Allocation</button>

        <div class="mt-25">
            <button type="submit" class="btn-block">Submit Help Request for Review</button>
        </div>
    </form>
</div>
<script>
function addAllocationRow() {
    const container = document.getElementById('allocations-container');
    const newRow = document.createElement('div');
    newRow.className = 'allocation-row';
    newRow.innerHTML = `
        <input type="text" name="purpose[]" placeholder="Purpose (e.g., Medication)" required>
        <input type="number" step="0.01" name="allocation_amount[]" placeholder="Amount (Rs.)" required>
    `;
    container.appendChild(newRow);
}

const startDateInput = document.getElementById('start_date');
const endDateInput = document.getElementById('end_date');

startDateInput.addEventListener('change', function () {
    endDateInput.min = this.value;
    if (endDateInput.value && endDateInput.value < this.value) {
        endDateInput.value = this.value;
    }
});
</script>
</body>
</html>