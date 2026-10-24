<?php
session_start();
require_once 'db.php';

// Check if user is logged in as admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

$message = "";

// Handle Approve / Reject actions
if (isset($_GET['action']) && isset($_GET['id'])) {
    $request_id = $_GET['id'];
    $action = $_GET['action'];

    if ($action == 'approve') {
        try {
            $pdo->beginTransaction();

            // 1. Get help request details
            $stmt = $pdo->prepare("SELECT * FROM help_requests WHERE id = ?");
            $stmt->execute([$request_id]);
            $req = $stmt->fetch();

            if ($req && $req['status'] == 'pending') {
                // 2. Update help request status to approved
                $update_stmt = $pdo->prepare("UPDATE help_requests SET status = 'approved' WHERE id = ?");
                $update_stmt->execute([$request_id]);

                // 3. Automatically create an active campaign from the approved request
                $camp_stmt = $pdo->prepare("INSERT INTO campaigns (help_request_id, creator_id, title, description, target_amount, status) VALUES (?, ?, ?, ?, ?, 'active')");
                $camp_stmt->execute([$req['id'], $req['user_id'], $req['title'], $req['description'], $req['target_amount']]);

                $pdo->commit();
                $message = "Help request successfully approved and launched as a campaign!";
            } else {
                $pdo->rollBack();
                $message = "Request has already been processed or does not exist.";
            }
        } catch (Exception $e) {
            $pdo->rollBack();
            $message = "Error processing approval: " . $e->getMessage();
        }
    } elseif ($action == 'reject') {
        $stmt = $pdo->prepare("UPDATE help_requests SET status = 'rejected' WHERE id = ?");
        if ($stmt->execute([$request_id])) {
            $message = "Help request has been rejected.";
        } else {
            $message = "Error rejecting request.";
        }
    }
}

// Fetch pending help requests with user info
$pending_stmt = $pdo->query("
    SELECT hr.*, u.name as requester_name, u.role as requester_role 
    FROM help_requests hr 
    JOIN users u ON hr.user_id = u.id 
    WHERE hr.status = 'pending' 
    ORDER BY hr.created_at DESC
");
$pending_requests = $pending_stmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Admin Dashboard - Donation & Fundraising System</title>
    <link rel="stylesheet" href="style.css">
    <style>
        body { font-family: Arial, sans-serif; background-color: #f4f7f6; margin: 0; padding: 20px; }
        .container { max-width: 1000px; background: white; padding: 30px; border-radius: 8px; box-shadow: 0px 4px 10px rgba(0,0,0,0.1); margin: auto; }
        .header { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #ddd; padding-bottom: 15px; margin-bottom: 20px; }
        h2, h3 { color: #333; margin: 0; }
        .logout-btn { background: #dc3545; color: white; padding: 8px 15px; text-decoration: none; border-radius: 4px; }
        .logout-btn:hover { background: #c82333; }
        .message { padding: 10px; margin-bottom: 20px; background: #e2f0d9; color: #385723; border: 1px solid #c8e1b7; border-radius: 4px; text-align: center; }
        table { width: 100%; border-collapse: collapse; margin-top: 15px; }
        th, td { padding: 12px; border: 1px solid #ddd; text-align: left; }
        th { background-color: #f8f9fa; }
        .btn-approve { background: #28a745; color: white; padding: 6px 12px; text-decoration: none; border-radius: 4px; font-size: 14px; }
        .btn-approve:hover { background: #218838; }
        .btn-reject { background: #dc3545; color: white; padding: 6px 12px; text-decoration: none; border-radius: 4px; font-size: 14px; }
        .btn-reject:hover { background: #c82333; }
        .btn-doc { background: #17a2b8; color: white; padding: 6px 12px; text-decoration: none; border-radius: 4px; font-size: 14px; }
        .btn-doc:hover { background: #138496; }
        .no-data { text-align: center; color: #775; padding: 20px; }
    </style>
</head>
<body>

<div class="container">
    <div class="header">
        <h2>Admin Dashboard</h2>
        <div>
            <span>Welcome, <strong><?php echo htmlspecialchars($_SESSION['name']); ?></strong></span> | 
            <a href="logout.php" class="logout-btn">Logout</a>
        </div>
    </div>

    <?php if (!empty($message)): ?>
        <div class="message"><?php echo $message; ?></div>
    <?php endif; ?>

    <h3>Pending Help Requests for Review</h3>
    
    <?php if (count($pending_requests) > 0): ?>
        <table>
            <thead>
                <tr>
                    <th>Requester / Org</th>
                    <th>Title & Description</th>
                    <th>Target ($)</th>
                    <th>Verification Doc</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pending_requests as $req): ?>
                    <tr>
                        <td>
                            <strong><?php echo htmlspecialchars($req['requester_name']); ?></strong><br>
                            <small style="color: #666; text-transform: uppercase;">[<?php echo htmlspecialchars($req['requester_role']); ?>]</small>
                        </td>
                        <td>
                            <strong><?php echo htmlspecialchars($req['title']); ?></strong><br>
                            <p style="font-size: 13px; color: #555; margin: 5px 0 0 0;"><?php echo nl2br(htmlspecialchars($req['description'])); ?></p>
                        </td>
                        <td>$<?php echo number_format($req['target_amount'], 2); ?></td>
                        <td>
                            <a href="<?php echo htmlspecialchars($req['document_path']); ?>" target="_blank" class="btn-doc">View File</a>
                        </td>
                        <td>
                            <a href="admin_dashboard.php?action=approve&id=<?php echo $req['id']; ?>" class="btn-approve" onclick="return confirm('Are you sure you want to approve this request and launch it as a campaign?');">Approve</a>
                            <a href="admin_dashboard.php?action=reject&id=<?php echo $req['id']; ?>" class="btn-reject" onclick="return confirm('Are you sure you want to reject this request?');">Reject</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p class="no-data">No pending help requests at the moment.</p>
    <?php endif; ?>
</div>

</body>
</html>