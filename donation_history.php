<?php
session_start();
require_once 'db.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];

$stmt = $pdo->prepare("
    SELECT d.id, d.amount, d.payment_method, d.created_at, c.id AS campaign_id, c.title AS campaign_title, c.status AS campaign_status
    FROM donations d
    JOIN campaigns c ON d.campaign_id = c.id
    WHERE d.donor_id = ?
    ORDER BY d.created_at DESC
");
$stmt->execute([$user_id]);
$donations = $stmt->fetchAll();

$total_donated = 0;
foreach ($donations as $don) {
    $total_donated += (float)$don['amount'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>My Donation History - Donation & Fundraising System</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container">
    <div class="header">
        <div>
            <h2>My Donation History</h2>
            <small class="text-muted">Donor: <strong><?php echo htmlspecialchars($_SESSION['name']); ?></strong></small>
        </div>
        <div class="nav-links">
            <a href="index.php">&larr; Back to Campaigns</a>
            <a href="logout.php" class="logout-btn btn-sm">Logout</a>
        </div>
    </div>

    <div class="stats-grid stats-grid-2">
        <div class="stat-box">
            <h4>Total Donations Made</h4>
            <p><?php echo count($donations); ?></p>
        </div>
        <div class="stat-box">
            <h4>Total Amount Donated</h4>
            <p class="text-success">Rs. <?php echo number_format($total_donated, 2); ?></p>
        </div>
    </div>

    <?php if (count($donations) > 0): ?>
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Campaign</th>
                    <th>Amount (Rs.)</th>
                    <th>Payment Method</th>
                    <th>Date</th>
                </tr>
            </thead>
            <tbody>
                <?php $i = 1; ?>
                <?php foreach ($donations as $don): ?>
                    <tr>
                        <td><?php echo $i++; ?></td>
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
        <div class="no-data">
            <p>You have not made any donations yet.</p>
            <p class="mt-12"><a href="index.php" class="btn btn-donate">Browse Active Campaigns</a></p>
        </div>
    <?php endif; ?>
</div>
</body>
</html>