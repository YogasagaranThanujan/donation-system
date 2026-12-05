<?php
session_start();
require_once 'db.php';
if (!isset($_GET['id'])) {
    header("Location: index.php");
    exit();
}
$campaign_id = $_GET['id'];
// Fetch campaign and creator info
$stmt = $pdo->prepare("
    SELECT c.*, u.name as creator_name, u.role as creator_role, hr.id as help_request_id, hr.document_path
    FROM campaigns c
    JOIN users u ON c.creator_id = u.id
    LEFT JOIN help_requests hr ON c.help_request_id = hr.id
    WHERE c.id = ?
");
$stmt->execute([$campaign_id]);
$camp = $stmt->fetch();
if (!$camp) {
    echo "Campaign not found.";
    exit();
}
// Calculate progress percentage
$percent = ($camp['target_amount'] > 0) ? min(100, round(($camp['collected_amount'] / $camp['target_amount']) * 100)) : 0;
// Fetch proposed allocations
$alloc_stmt = $pdo->prepare("SELECT * FROM proposed_allocations WHERE help_request_id = ?");
$alloc_stmt->execute([$camp['help_request_id']]);
$allocations = $alloc_stmt->fetchAll();
// Fetch actual expenses
$exp_stmt = $pdo->prepare("SELECT * FROM expenses WHERE campaign_id = ? ORDER BY spent_date DESC");
$exp_stmt->execute([$campaign_id]);
$expenses = $exp_stmt->fetchAll();
// Calculate total spent
$total_spent = 0;
foreach ($expenses as $exp) {
    $total_spent += $exp['amount'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo htmlspecialchars($camp['title']); ?> - Transparency Details</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container">
    <div class="nav-links nav-links-left">
        <a href="index.php">&larr; Back to Active Campaigns</a>
    </div>
    <h2><?php echo htmlspecialchars($camp['title']); ?></h2>
    <small class="text-muted">Created by: <strong><?php echo htmlspecialchars($camp['creator_name']); ?></strong> [<?php echo htmlspecialchars($camp['creator_role']); ?>]</small>

    <?php if (!empty($camp['start_date']) && !empty($camp['end_date'])): ?>
        <p class="text-muted mt-8">
            Campaign Period: <strong><?php echo htmlspecialchars($camp['start_date']); ?></strong> to <strong><?php echo htmlspecialchars($camp['end_date']); ?></strong>
        </p>
    <?php endif; ?>
    
    <p class="text-small mt-15 text-lg"><?php echo nl2br(htmlspecialchars($camp['description'])); ?></p>
    <div class="stats-grid">
        <div class="stat-box">
            <h4>Target Amount</h4>
            <p>Rs. <?php echo number_format($camp['target_amount'], 2); ?></p>
        </div>
        <div class="stat-box">
            <h4>Collected Amount</h4>
            <p class="text-success">Rs. <?php echo number_format($camp['collected_amount'], 2); ?></p>
        </div>
        <div class="stat-box">
            <h4>Total Spent</h4>
            <p class="text-danger">Rs. <?php echo number_format($total_spent, 2); ?></p>
        </div>
    </div>
    <div class="text-muted">Progress: <strong><?php echo $percent; ?>%</strong> funded</div>
    <div class="progress-bar-container">
        <div class="progress-bar" style="width: <?php echo $percent; ?>%;"></div>
    </div>
    <?php if (!empty($camp['document_path'])): ?>
        <div class="section-divider">
            <h3>Verification Documents</h3>
            <p class="text-muted mb-12">This campaign was verified and approved based on submitted supporting records.</p>
            <a href="<?php echo htmlspecialchars($camp['document_path']); ?>" target="_blank" class="btn-doc">View Verified Document</a>
        </div>
    <?php endif; ?>
    <div class="section-divider">
        <h3>Proposed Fund Allocations (The Plan)</h3>
        <?php if (count($allocations) > 0): ?>
            <ul class="styled-list">
                <?php foreach ($allocations as $alloc): ?>
                    <li><?php echo htmlspecialchars($alloc['purpose']); ?>: <strong>Rs. <?php echo number_format($alloc['amount'], 2); ?></strong></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="text-muted">No proposed allocations listed.</p>
        <?php endif; ?>
    </div>
    <div class="section-divider">
        <h3>Recorded Expenses (Actual Post-Campaign Costs)</h3>
        <?php if (count($expenses) > 0): ?>
            <ul class="styled-list">
                <?php foreach ($expenses as $exp): ?>
                    <li><strong><?php echo htmlspecialchars($exp['spent_date']); ?></strong> - Rs. <?php echo number_format($exp['amount'], 2); ?>: <?php echo htmlspecialchars($exp['description']); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="text-muted">No expenses have been recorded for this campaign yet.</p>
        <?php endif; ?>
    </div>
</div>
</body>
</html>