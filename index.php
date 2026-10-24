<?php
session_start();
require_once 'db.php';

$message = "";

// Handle Donation Form Submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['donate_campaign_id'])) {
    if (!isset($_SESSION['user_id'])) {
        header("Location: login.php");
        exit();
    }

    $campaign_id = $_POST['donate_campaign_id'];
    $donor_id = $_SESSION['user_id'];
    $amount = trim($_POST['donation_amount']);

    if ($amount > 0) {
        try {
            $pdo->beginTransaction();

            // 1. Insert into donations table
            $don_stmt = $pdo->prepare("INSERT INTO donations (campaign_id, donor_id, amount, payment_method) VALUES (?, ?, ?, 'Simulated Direct Pay')");
            $don_stmt->execute([$campaign_id, $donor_id, $amount]);

            // 2. Update campaign collected_amount
            $up_stmt = $pdo->prepare("UPDATE campaigns SET collected_amount = collected_amount + ? WHERE id = ?");
            $up_stmt->execute([$amount, $campaign_id]);

            $pdo->commit();
            $message = "Thank you! Your donation of $" . number_format($amount, 2) . " was successfully recorded.";
        } catch (Exception $e) {
            $pdo->rollBack();
            $message = "Error processing donation: " . $e->getMessage();
        }
    } else {
        $message = "Please enter a valid donation amount.";
    }
}

// Fetch all active campaigns with their creator/organization info
$campaigns_stmt = $pdo->query("
    SELECT c.*, u.name as creator_name, u.role as creator_role, hr.id as help_request_id
    FROM campaigns c
    JOIN users u ON c.creator_id = u.id
    LEFT JOIN help_requests hr ON c.help_request_id = hr.id
    WHERE c.status = 'active'
    ORDER BY c.created_at DESC
");
$campaigns = $campaigns_stmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Active Campaigns - Donation & Fundraising System</title>
    <link rel="stylesheet" href="style.css">
    <style>
        body { font-family: Arial, sans-serif; background-color: #f4f7f6; margin: 0; padding: 20px; }
        .container { max-width: 1000px; margin: auto; }
        .header { display: flex; justify-content: space-between; align-items: center; background: white; padding: 20px; border-radius: 8px; box-shadow: 0px 4px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        h2, h3 { color: #333; margin: 0; }
        .nav-links a { margin-left: 15px; text-decoration: none; color: #007bff; font-weight: bold; }
        .nav-links a:hover { text-decoration: underline; }
        .message { padding: 12px; margin-bottom: 20px; background: #e2f0d9; color: #385723; border: 1px solid #c8e1b7; border-radius: 4px; text-align: center; }
        .campaign-card { background: white; padding: 20px; border-radius: 8px; box-shadow: 0px 4px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .progress-bar-container { background: #e9ecef; border-radius: 4px; height: 16px; width: 100%; margin: 10px 0; overflow: hidden; }
        .progress-bar { background: #28a745; height: 100%; }
        .details-grid { display: flex; justify-content: space-between; margin-top: 15px; font-size: 14px; color: #555; }
        .allocations-box { background: #f8f9fa; padding: 10px 15px; border-radius: 4px; margin-top: 15px; font-size: 14px; }
        .donate-form { margin-top: 15px; display: flex; gap: 10px; align-items: center; }
        .donate-form input { padding: 8px; width: 150px; border: 1px solid #ccc; border-radius: 4px; }
        .btn-donate { background: #28a745; color: white; border: none; padding: 8px 15px; border-radius: 4px; cursor: pointer; font-weight: bold; }
        .btn-donate:hover { background: #218838; }
        .no-data { text-align: center; color: #666; padding: 40px; background: white; border-radius: 8px; }
    </style>
</head>
<body>

<div class="container">
    <div class="header">
        <h2>Donation & Fundraising Portal</h2>
        <div class="nav-links">
            <?php if (isset($_SESSION['user_id'])): ?>
                <span>Hello, <?php echo htmlspecialchars($_SESSION['name']); ?></span>
                <?php if (in_array($_SESSION['role'], ['requester', 'organization'])): ?>
                    <a href="request_help.php">Submit Request</a>
                <?php endif; ?>
                <a href="logout.php" style="color: #dc3545;">Logout</a>
            <?php else: ?>
                <a href="login.php">Login</a>
                <a href="register.php">Register</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($message)): ?>
        <div class="message"><?php echo $message; ?></div>
    <?php endif; ?>

    <h3>Active Fundraising Campaigns</h3>

    <?php if (count($campaigns) > 0): ?>
        <?php foreach ($campaigns as $camp): ?>
            <?php 
                // Calculate progress percentage
                $percent = ($camp['target_amount'] > 0) ? min(100, round(($camp['collected_amount'] / $camp['target_amount']) * 100)) : 0;
                
                // Fetch proposed allocations for this campaign
                $alloc_stmt = $pdo->prepare("SELECT * FROM proposed_allocations WHERE help_request_id = ?");
                $alloc_stmt->execute([$camp['help_request_id']]);
                $allocations = $alloc_stmt->fetchAll();
            ?>
            <div class="campaign-card">
                <h3><?php echo htmlspecialchars($camp['title']); ?></h3>
                <small style="color: #666;">Created by: <strong><?php echo htmlspecialchars($camp['creator_name']); ?></strong> [<?php echo htmlspecialchars($camp['creator_role']); ?>]</small>
                
                <p style="margin-top: 10px; color: #444;"><?php echo nl2br(htmlspecialchars($camp['description'])); ?></p>
                
                <div class="details-grid">
                    <span>Target: <strong>$<?php echo number_format($camp['target_amount'], 2); ?></strong></span>
                    <span>Collected: <strong style="color: #28a745;">$<?php echo number_format($camp['collected_amount'], 2); ?></strong></span>
                    <span>Progress: <strong><?php echo $percent; ?>%</strong></span>
                </div>

                <div class="progress-bar-container">
                    <div class="progress-bar" style="width: <?php echo $percent; ?>%;"></div>
                </div>

                <?php if (count($allocations) > 0): ?>
                    <div class="allocations-box">
                        <strong>Proposed Fund Allocations (The Plan):</strong>
                        <ul style="margin: 5px 0 0 20px; padding: 0;">
                            <?php foreach ($allocations as $alloc): ?>
                                <li><?php echo htmlspecialchars($alloc['purpose']); ?>: <strong>$<?php echo number_format($alloc['amount'], 2); ?></strong></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <div style="margin-top: 15px; border-top: 1px solid #eee; padding-top: 15px;">
                    <?php if (isset($_SESSION['user_id'])): ?>
                        <form action="index.php" method="POST" class="donate-form">
                            <input type="hidden" name="donate_campaign_id" value="<?php echo $camp['id']; ?>">
                            <input type="number" step="0.01" name="donation_amount" placeholder="Enter Amount ($)" required min="1">
                            <button type="submit" class="btn-donate">Donate Now</button>
                        </form>
                    <?php else: ?>
                        <p style="font-size: 14px; margin: 0;"><a href="login.php">Login</a> to donate to this campaign.</p>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    <?php else: ?>
        <div class="no-data">
            <p>No active fundraising campaigns available at the moment.</p>
        </div>
    <?php endif; ?>
</div>

</body>
</html>