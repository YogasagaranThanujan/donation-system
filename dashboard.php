<?php
session_start();
require_once 'db.php';

// Check if user is logged in and is either requester or organization
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['requester', 'organization'])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$message = "";

// Handle Expense Form Submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['expense_campaign_id'])) {
    $campaign_id = $_POST['expense_campaign_id'];
    $amount = trim($_POST['expense_amount']);
    $description = trim($_POST['expense_description']);
    $spent_date = $_POST['spent_date'];

    if (!empty($amount) && !empty($description) && !empty($spent_date)) {
        try {
            $stmt = $pdo->prepare("INSERT INTO expenses (campaign_id, amount, description, spent_date) VALUES (?, ?, ?, ?)");
            $stmt->execute([$campaign_id, $amount, $description, $spent_date]);
            $message = "Expense successfully recorded!";
        } catch (Exception $e) {
            $message = "Error recording expense: " . $e->getMessage();
        }
    } else {
        $message = "Please fill in all expense fields.";
    }
}

// Fetch user's help requests
$requests_stmt = $pdo->prepare("SELECT * FROM help_requests WHERE user_id = ? ORDER BY created_at DESC");
$requests_stmt->execute([$user_id]);
$my_requests = $requests_stmt->fetchAll();

// Fetch campaigns created by this user along with their expenses
$campaigns_stmt = $pdo->prepare("
    SELECT c.* 
    FROM campaigns c 
    WHERE c.creator_id = ? 
    ORDER BY c.created_at DESC
");
$campaigns_stmt->execute([$user_id]);
$my_campaigns = $campaigns_stmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Dashboard - Donation & Fundraising System</title>
    <link rel="stylesheet" href="style.css">
    <style>
        body { font-family: Arial, sans-serif; background-color: #f4f7f6; margin: 0; padding: 20px; }
        .container { max-width: 1000px; margin: auto; }
        .header { display: flex; justify-content: space-between; align-items: center; background: white; padding: 20px; border-radius: 8px; box-shadow: 0px 4px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        h2, h3 { color: #333; margin: 0 0 10px 0; }
        .logout-btn { background: #dc3545; color: white; padding: 8px 15px; text-decoration: none; border-radius: 4px; }
        .logout-btn:hover { background: #c82333; }
        .card { background: white; padding: 20px; border-radius: 8px; box-shadow: 0px 4px 10px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .message { padding: 12px; margin-bottom: 20px; background: #e2f0d9; color: #385723; border: 1px solid #c8e1b7; border-radius: 4px; text-align: center; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 10px; border: 1px solid #ddd; text-align: left; font-size: 14px; }
        th { background-color: #f8f9fa; }
        .btn { background: #007bff; color: white; padding: 8px 15px; text-decoration: none; border-radius: 4px; display: inline-block; margin-bottom: 15px; }
        .btn:hover { background: #0056b3; }
        .expense-form { background: #f8f9fa; padding: 15px; border-radius: 6px; margin-top: 15px; border: 1px solid #eee; }
        .expense-form input, .expense-form textarea { width: 100%; padding: 8px; margin-bottom: 10px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; }
        .btn-submit { background: #28a745; color: white; border: none; padding: 8px 15px; border-radius: 4px; cursor: pointer; }
        .btn-submit:hover { background: #218838; }
        .badge-pending { color: #856404; background: #fff3cd; padding: 4px 8px; border-radius: 4px; font-size: 12px; }
        .badge-approved { color: #155724; background: #d4edda; padding: 4px 8px; border-radius: 4px; font-size: 12px; }
        .badge-rejected { color: #721c24; background: #f8d7da; padding: 4px 8px; border-radius: 4px; font-size: 12px; }
    </style>
</head>
<body>

<div class="container">
    <div class="header">
        <div>
            <h2>Welcome, <?php echo htmlspecialchars($_SESSION['name']); ?></h2>
            <small style="color: #666; text-transform: uppercase;">Role: <?php echo htmlspecialchars($_SESSION['role']); ?></small>
        </div>
        <div>
            <a href="index.php" style="margin-right: 15px; text-decoration: none; color: #007bff;">View Portal</a>
            <a href="logout.php" class="logout-btn">Logout</a>
        </div>
    </div>

    <?php if (!empty($message)): ?>
        <div class="message"><?php echo $message; ?></div>
    <?php endif; ?>

    <div class="card">
        <h3>My Help Requests</h3>
        <a href="request_help.php" class="btn">+ Submit New Help Request</a>
        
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
                            <td>$<?php echo number_format($req['target_amount'], 2); ?></td>
                            <td>
                                <span class="badge-<?php echo $req['status']; ?>">
                                    <?php echo ucfirst($req['status']); ?>
                                </span>
                            </td>
                            <td><?php echo $req['created_at']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p style="color: #666; margin: 0;">You have not submitted any help requests yet.</p>
        <?php endif; ?>
    </div>

    <div class="card">
        <h3>My Active Campaigns & Record Expenses</h3>
        <p style="font-size: 14px; color: #666;">Once your requests are approved and launched as campaigns, you can record your post-campaign expenses here to establish trust and transparency.</p>
        
        <?php if (count($my_campaigns) > 0): ?>
            <?php foreach ($my_campaigns as $camp): ?>
                <div style="border: 1px solid #ddd; padding: 15px; border-radius: 6px; margin-top: 15px; background: #fff;">
                    <h4><?php echo htmlspecialchars($camp['title']); ?></h4>
                    <p style="margin: 5px 0; font-size: 14px;">Target: <strong>$<?php echo number_format($camp['target_amount'], 2); ?></strong> | Collected: <strong style="color: #28a745;">$<?php echo number_format($camp['collected_amount'], 2); ?></strong></p>

                    <!-- Fetch Expenses for this campaign -->
                    <?php
                        $exp_stmt = $pdo->prepare("SELECT * FROM expenses WHERE campaign_id = ? ORDER BY spent_date DESC");
                        $exp_stmt->execute([$camp['id']]);
                        $expenses = $exp_stmt->fetchAll();
                    ?>

                    <div style="margin-top: 10px;">
                        <strong>Recorded Expenses (Post-Campaign Costs):</strong>
                        <?php if (count($expenses) > 0): ?>
                            <ul style="margin: 5px 0; padding-left: 20px; font-size: 14px;">
                                <?php foreach ($expenses as $exp): ?>
                                    <li><?php echo htmlspecialchars($exp['spent_date']); ?> - <strong>$<?php echo number_format($exp['amount'], 2); ?></strong>: <?php echo htmlspecialchars($exp['description']); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <p style="font-size: 13px; color: #888; margin: 5px 0;">No expenses recorded yet.</p>
                        <?php endif; ?>
                    </div>

                    <!-- Expense Form -->
                    <div class="expense-form">
                        <strong style="font-size: 14px; color: #333;">Record a New Expense:</strong>
                        <form action="dashboard.php" method="POST" style="margin-top: 8px;">
                            <input type="hidden" name="expense_campaign_id" value="<?php echo $camp['id']; ?>">
                            <div style="display: flex; gap: 10px;">
                                <input type="number" step="0.01" name="expense_amount" placeholder="Amount Spent ($)" required>
                                <input type="date" name="spent_date" required>
                            </div>
                            <textarea name="expense_description" placeholder="Description of expense (e.g., Paid hospital surgery bill)" required style="height: 60px; margin-top: 8px;"></textarea>
                            <button type="submit" class="btn-submit">Add Expense Record</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <p style="color: #666; margin: 0;">No active campaigns found under your account.</p>
        <?php endif; ?>
    </div>
</div>

</body>
</html>