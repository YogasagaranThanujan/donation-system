<?php
session_start();
require_once 'db.php';
require_once 'helpers.php';
require_once 'ui_widgets.php';

$is_logged_in = isset($_SESSION['user_id']);
$is_admin = (($_SESSION['role'] ?? '') === 'admin');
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
            <a href="index.php">&larr; Back</a>
            <?php if ($is_logged_in): ?>
                <?php renderNotificationBell($notif_unread_count, $notif_items, $is_admin); ?>
                <?php if (!$is_admin): ?>
                    <a href="dashboard.php">My Profile</a>
                    <a href="donation_history.php">My Donations</a>
                <?php endif; ?>
                <?php if ($is_admin): ?>
                    <a href="admin_dashboard.php">Admin Panel</a>
                    <a href="reports.php">Reports</a>
                <?php endif; ?>
                <a href="logout.php" class="logout-btn btn-sm">Logout</a>
            <?php else: ?>
                <a href="login.php">Login</a>
                <a href="register.php">Register</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="card card-subtle">
        <h3>Our Vision</h3>
        <p class="text-muted">
            A compassionate community where every verified individual and charity can raise funds with full public transparency, and where every donor can track how their contribution creates real-world impact.
        </p>
    </div>

    <div class="card card-subtle">
        <h3>Our Mission</h3>
        <p class="text-muted">
            To connect donors, help requesters, and charitable organizations through a moderated fundraising platform featuring document verification, clear fund allocation plans, post-campaign expense tracking, and administrator oversight.
        </p>
    </div>
</div>
<?php renderFloatingHelpButton($admin_contact_email); ?>
</body>
</html>