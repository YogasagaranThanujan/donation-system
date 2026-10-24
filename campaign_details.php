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
    <style>
        body { font-family: Arial, sans-serif; background-color: #f4f7f6; margin: 0; padding: 20px; }
        .container { max-width: 800px; background: white; padding: 30px; border-radius: 8px; box-shadow: 0px 4px 10px rgba(0,0,0,0.1); margin: auto; }
        .nav-links { margin-bottom: 20px; }
        h2, h3 { color: #333; }
        .progress-bar-container { background: #e9ecef; border-radius: 4px; height: 16px; width: 100%; margin: 15px 0; overflow: hidden; }
        .progress-bar { background: #28a745; height: 100%; }
        .stats-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px; margin: 20px 0; background: #f8f9fa; padding: 15px; border-radius: 6px; text-align: center; }
        .stat-box h4 { margin: 0 0 5px 0; color: #666; font-size: 14px; }
        .stat-box p { margin: 0; font-size: 18px; font-weight: bold; color: #333; }
        .section { margin-top: 25px; padding-top: 15px; border-top: 1px solid #eee; }
        ul { padding-left: 20px; }
        li { margin-bottom: 8px; font-size: 14px; }
        .btn-doc { background: #17a2b8; color: white; padding: 8px 15px; text-decoration: none; border-radius: 4px; display: inline-block; font-size: 14px; }
        .btn-doc:hover { background: #138496; }
    </style>
</head>
<body>

<div class="container">
    <div class="nav-links">
        <a href="index.php">&larr; Back to Active Campaigns</a>
    </div>

    <h2><?php echo htmlspecialchars($camp['title']); ?></h2>
    <small style="color: #666;">Created by: <strong><?php echo htmlspecialchars($camp['creator_name']); ?></strong> [<?php echo htmlspecialchars($camp['creator_role']); ?>]</small>
    
    <p style="margin-top: 15px; color: #444; line-height: 1.6;"><?php echo nl2br(htmlspecialchars($camp['description'])); ?></p>

    <div class="stats-grid">
        <div class="stat-box">
            <h4>Target Amount</h4>
            <p>$<?php echo number_format($camp['target_amount'], 2); ?></p>
        </div>
        <div class="stat-box">
            <h4>Collected Amount</h4>
            <p style="color: #28a745;">$<?php echo number_format($camp['collected_amount'], 2); ?></p>
        </div>
        <div class="stat-box">
            <h4>Total Spent</h4>
            <p style="color: #dc3545;">$<?php echo number_format($total_spent, 2); ?></p>
        </div>
    </div>

    <div style="font-size: 14px; color: #555;">Progress: <strong><?php echo $percent; ?>%</strong> funded</div>
    <div class="progress-bar-container">
        <div class="progress-bar" style="width: <?php echo $percent; ?>%;"></div>
    </div>

    <?php if (!empty($camp['document_path'])): ?>
        <div class="section">
            <h3>Verification Documents</h3>
            <p style="font-size: 14px; color: #666;">This campaign was verified and approved based on submitted supporting records.</p>
            <a href="<?php echo htmlspecialchars($camp['document_path']); ?>" target="_blank" class="btn-doc">View Verified Document</a>
        </div>
    <?php endif; ?>

    <div class="section">
        <h3>Proposed Fund Allocations (The Plan)</h3>
        <?php if (count($allocations) > 0): ?>
            <ul>
                <?php foreach ($allocations as $alloc): ?>
                    <li><?php echo htmlspecialchars($alloc['purpose']); ?>: <strong>$<?php echo number_format($alloc['amount'], 2); ?></strong></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p style="font-size: 14px; color: #666;">No proposed allocations listed.</p>
        <?php endif; ?>
    </div>

    <div class="section">
        <h3>Recorded Expenses (Actual Post-Campaign Costs)</h3>
        <?php if (count($expenses) > 0): ?>
            <ul>
                <?php foreach ($expenses as $exp): ?>
                    <li><strong><?php echo htmlspecialchars($exp['spent_date']); ?></strong> - $<?php echo number_format($exp['amount'], 2); ?>: <?php echo htmlspecialchars($exp['description']); ?></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p style="font-size: 14px; color: #666;">No expenses have been recorded for this campaign yet.</p>
        <?php endif; ?>
    </div>
</div>

</body>
</html>