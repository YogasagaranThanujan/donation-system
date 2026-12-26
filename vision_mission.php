<?php
session_start();
require_once 'db.php';
require_once 'ui_widgets.php';

$is_admin = (($_SESSION['role'] ?? '') === 'admin');
$back_url = $is_admin ? 'admin_dashboard.php' : 'index.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Our Vision &amp; Mission - OpenHands</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container">
    <div class="header">
        <a href="index.php" class="brand-lockup">
            <div class="brand-logo-wrap">
                <img src="Images/Logo.jpg" alt="OpenHands Logo">
            </div>
            <div class="brand-text">
                <h2>OpenHands</h2>
                <span class="brand-tagline">Every Helping Hand Matters</span>
            </div>
        </a>

        <div class="nav-links">
            <a href="<?php echo htmlspecialchars($back_url); ?>">&larr; Back</a>
            <a href="contact.php">Contact Us</a>
            <?php if (isset($_SESSION['user_id'])): ?>
                <?php renderNotificationBell($notif_unread_count, $notif_items, $is_admin); ?>
                <a href="logout.php" class="logout-btn btn-sm">Logout</a>
            <?php else: ?>
                <a href="login.php">Login</a>
                <a href="register.php">Register</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="card card-subtle">
        <h3>Our Vision</h3>
        <p class="text-md mt-8">
            A compassionate community where every verified individual and charity can raise funds with full public
            transparency, and where every donor can track how their contribution creates real-world impact.
        </p>
    </div>

    <div class="card">
        <h3>Our Mission</h3>
        <p class="text-md mt-8">
            To connect donors, help requesters, and charitable organizations through a moderated fundraising platform
            featuring document verification, clear fund allocation plans, post-campaign expense tracking, and
            administrator oversight.
        </p>
    </div>

    <div class="stats-grid">
        <div class="stat-box">
            <h4>Verification First</h4>
            <p class="stat-text-md">ID &amp; Reg Checks</p>
        </div>
        <div class="stat-box">
            <h4>Planned Allocations</h4>
            <p class="stat-text-md">Upfront Budgets</p>
        </div>
        <div class="stat-box">
            <h4>Expense Audits</h4>
            <p class="stat-text-md">Logged Costs</p>
        </div>
        <div class="stat-box">
            <h4>Admin Governance</h4>
            <p class="stat-text-md">Approved Edits</p>
        </div>
    </div>

    <div class="flex-gap-10 mt-15">
        <a href="index.php" class="btn btn-donate">Explore Active Campaigns</a>
        <a href="register.php" class="btn-secondary">Join OpenHands</a>
        <a href="contact.php" class="btn">Contact Support</a>
    </div>
</div>
<?php renderFloatingHelpButton($admin_contact_email); ?>
</body>
</html>