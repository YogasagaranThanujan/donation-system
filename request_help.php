<?php
session_start();
require_once 'db.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['requester', 'organization'])) {
    header("Location: login.php");
    exit();
}

$message = "";

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $user_id = $_SESSION['user_id'];
    $title = trim($_POST['title']);
    $description = trim($_POST['description']);
    $target_amount = trim($_POST['target_amount']);
    $start_date = $_POST['start_date'] ?? '';
    $end_date = $_POST['end_date'] ?? '';

    $purposes = $_POST['purpose'] ?? [];
    $amounts = $_POST['allocation_amount'] ?? [];

    if (empty($start_date) || empty($end_date)) {
        $message = "Please select both a campaign start date and end date.";
    } elseif ($end_date < $start_date) {
        $message = "Campaign end date cannot be earlier than the start date.";
    } elseif (
        isset($_FILES['verification_doc']) && $_FILES['verification_doc']['error'] == 0 &&
        isset($_FILES['campaign_image']) && $_FILES['campaign_image']['error'] == 0
    ) {
        $allowed = ['pdf', 'jpg', 'jpeg', 'png'];

        $doc_name = $_FILES['verification_doc']['name'];
        $doc_tmp = $_FILES['verification_doc']['tmp_name'];
        $doc_ext = strtolower(pathinfo($doc_name, PATHINFO_EXTENSION));

        $img_name = $_FILES['campaign_image']['name'];
        $img_tmp = $_FILES['campaign_image']['tmp_name'];
        $img_ext = strtolower(pathinfo($img_name, PATHINFO_EXTENSION));
        $img_allowed = ['jpg', 'jpeg', 'png'];

        if (in_array($doc_ext, $allowed) && in_array($img_ext, $img_allowed)) {
            $upload_dir = 'uploads/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }

            $new_doc_filename = uniqid('doc_', true) . '.' . $doc_ext;
            $doc_destination = $upload_dir . $new_doc_filename;

            $new_img_filename = uniqid('campaign_', true) . '.' . $img_ext;
            $img_destination = $upload_dir . $new_img_filename;

            if (move_uploaded_file($doc_tmp, $doc_destination) && move_uploaded_file($img_tmp, $img_destination)) {
                try {
                    $pdo->beginTransaction();

                    $stmt = $pdo->prepare(
                        "INSERT INTO help_requests (user_id, title, description, target_amount, start_date, end_date, document_path, campaign_image, status)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending')"
                    );
                    $stmt->execute([
                        $user_id,
                        $title,
                        $description,
                        $target_amount,
                        $start_date,
                        $end_date,
                        $doc_destination,
                        $img_destination
                    ]);
                    $help_request_id = $pdo->lastInsertId();

                    $alloc_stmt = $pdo->prepare("INSERT INTO proposed_allocations (help_request_id, amount, purpose) VALUES (?, ?, ?)");
                    for ($i = 0; $i < count($purposes); $i++) {
                        if (!empty($purposes[$i]) && !empty($amounts[$i])) {
                            $alloc_stmt->execute([$help_request_id, $amounts[$i], $purposes[$i]]);
                        }
                    }

                    $pdo->commit();
                    $message = "Help request submitted successfully! It is pending admin review.";
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $message = "Database error: " . $e->getMessage();
                }
            } else {
                $message = "Error moving uploaded files.";
            }
        } else {
            $message = "Invalid file type. Ensure verification doc is PDF/JPG/PNG and campaign image is JPG/PNG.";
        }
    } else {
        $message = "Please upload both a mandatory verification document and a campaign image.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Request Help - Donation & Fundraising System</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container">
    <div class="nav-links nav-links-left">
        <a href="dashboard.php">&larr; Back to Dashboard</a>
    </div>

    <h2>Submit a Help Request</h2>
    <p class="text-muted mb-20">Please provide your campaign details, dates, verification document, cover picture, and planned fund allocations.</p>

    <?php if (!empty($message)): ?>
        <div class="message <?php echo strpos($message, 'success') === false ? 'error' : ''; ?>">
            <?php echo $message; ?>
        </div>
    <?php endif; ?>

    <form action="request_help.php" method="POST" enctype="multipart/form-data">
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
            <input type="file" name="campaign_image" accept="image/*" required>
        </div>

        <div class="form-group">
            <label>Mandatory Verification Document (PDF, JPG, PNG)</label>
            <input type="file" name="verification_doc" required>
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