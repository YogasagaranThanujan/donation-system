<?php
session_start();
require_once 'db.php';

// Check if user is logged in and is either a requester or an organization
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['requester', 'organization'])) {[cite: 10]}
    header("Location: login.php");
    exit();
}

$message = "";

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $user_id =$_SESSION['user_id'];
    $title = trim($_POST['title']);
    $description = trim($_POST['description']);
    $target_amount = trim($_POST['target_amount']);
    
    // Allocation arrays
    $purposes =$_POST['purpose'] ?? [];
    $amounts =$_POST['allocation_amount'] ?? [];

    // Handle File Upload
    if (isset($_FILES['verification_doc']) && $_FILES['verification_doc']['error'] == 0) {$allowed = ['pdf', 'jpg', 'jpeg', 'png'];
        $filename =$_FILES['verification_doc']['name'];
        $filetmp =$_FILES['verification_doc']['tmp_name'];
        $fileext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if (in_array($fileext,$allowed)) {
            // Create uploads folder if it doesn't exist
            $upload_dir = 'uploads/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }

            $new_filename = uniqid('doc_', true) . '.' .$fileext;
            $destination = $upload_dir .$new_filename;

            if (move_uploaded_file($filetmp,$destination)) {
                try {
                    $pdo->beginTransaction();

                    // 1. Insert into help_requests
                    $stmt =$pdo->prepare("INSERT INTO help_requests (user_id, title, description, target_amount, document_path, status) VALUES (?, ?, ?, ?, ?, 'pending')");
                    $stmt->execute([$user_id, $title,$description, $target_amount,$destination]);
                    $help_request_id =$pdo->lastInsertId();

                    // 2. Insert into proposed_allocations
                    $alloc_stmt =$pdo->prepare("INSERT INTO proposed_allocations (help_request_id, amount, purpose) VALUES (?, ?, ?)");
                    for ($i = 0; $i < count($purposes);$i++) {
                        if (!empty($purposes[$i]) && !empty($amounts[$i])) {
                            $alloc_stmt->execute([$help_request_id, $amounts[$i], $purposes[$i]]);
                        }
                    }

                    $pdo->commit();$message = "Help request submitted successfully! It is pending admin review.";
                } catch (Exception $e) {
                    $pdo->rollBack();$message = "Database error: " . $e->getMessage();
                }
            } else {
                $message = "Error moving uploaded file.";
            }
        } else {
            $message = "Invalid file type. Only PDF, JPG, JPEG, and PNG files are allowed.";
        }
    } else {
        $message = "Please upload a mandatory verification document.";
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
    <div class="nav-links">
        <a href="dashboard.php">&larr; Back to Dashboard</a>
    </div>
    
    <h2>Submit a Help Request</h2>
    <p>Please provide your campaign details, verification document, and planned fund allocations.</p>
    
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
            <label>Target Amount ($)</label>
            <input type="number" step="0.01" name="target_amount" required placeholder="e.g., 3000.00">
        </div>
        
        <div class="form-group">
            <label>Mandatory Verification Document (PDF, JPG, PNG)</label>
            <input type="file" name="verification_doc" required>
        </div>

        <hr style="margin: 20px 0; border: 0; border-top: 1px solid #e2e8f0;">

        <h3>Proposed Fund Allocations (The Plan)</h3>
        <p style="font-size: 14px; color: #64748b; margin-bottom: 12px;">Break down how the funds will be used so donors can see your plan.</p>
        
        <div id="allocations-container">
            <div class="allocation-row">
                <input type="text" name="purpose[]" placeholder="Purpose (e.g., Hospital Surgery Fee)" required>
                <input type="number" step="0.01" name="allocation_amount[]" placeholder="Amount ($)" required>
            </div>
        </div>
        
        <button type="button" class="btn-secondary" onclick="addAllocationRow()">+ Add Another Allocation</button>
        
        <div style="margin-top: 25px;">
            <button type="submit" style="width: 100%;">Submit Help Request for Review</button>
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
        <input type="number" step="0.01" name="allocation_amount[]" placeholder="Amount ($)" required>
    `;
    container.appendChild(newRow);
}
</script>

</body>
</html>