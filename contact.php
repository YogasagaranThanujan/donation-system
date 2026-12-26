<?php
session_start();
require_once 'db.php';
require_once 'helpers.php';
require_once 'ui_widgets.php';

$is_admin = (($_SESSION['role'] ?? '') === 'admin');
$message = '';
$error = '';

$name = $_SESSION['name'] ?? '';
$email = $_SESSION['email'] ?? '';
$subject = '';
$details = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $error = 'Invalid form token. Please refresh and try again.';
    } else {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $details = trim($_POST['details'] ?? '');

        if ($name === '' || $email === '' || $subject === '' || $details === '') {
            $error = 'Please fill in all required fields.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            try {
                $admins = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'approved'")->fetchAll();
                foreach ($admins as $adm) {
                    addNotification(
                        $pdo,
                        (int)$adm['id'],
                        'Support Inquiry: ' . mb_substr($subject, 0, 60),
                        "From {$name} ({$email}): " . mb_substr($details, 0, 180),
                        'admin_dashboard.php'
                    );
                }
                $message = 'Your message has been sent to our team. You can also email us directly at ' . $admin_contact_email . '.';
                $subject = '';
                $details = '';
            } catch (Exception $e) {
                $error = 'Could not submit your inquiry right now. Please email ' . $admin_contact_email . '.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Contact Us - OpenHands</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container container-medium">
    <div class="nav-links nav-links-split">
        <div class="nav-group">
            <a href="index.php">&larr; Back to Portal</a>
            <a href="vision_mission.php">Vision &amp; Mission</a>
        </div>
        <?php if (isset($_SESSION['user_id'])): ?>
            <?php renderNotificationBell($notif_unread_count, $notif_items, $is_admin); ?>
        <?php endif; ?>
    </div>

    <h2>Contact OpenHands</h2>
    <p class="text-muted mb-20">
        Questions about verification, campaign approvals, or donations? Reach out to
        <strong><?php echo htmlspecialchars($admin_contact_email); ?></strong> or send a note below.
    </p>

    <?php if ($message !== ''): ?>
        <div class="message"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="message error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <form action="contact.php" method="POST">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken()); ?>">

        <div class="form-group">
            <label for="name">Your Name</label>
            <input type="text" id="name" name="name" value="<?php echo htmlspecialchars($name); ?>" required>
        </div>

        <div class="form-group">
            <label for="email">Email Address</label>
            <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($email); ?>" required>
        </div>

        <div class="form-group">
            <label for="subject">Subject</label>
            <input type="text" id="subject" name="subject" value="<?php echo htmlspecialchars($subject); ?>" required>
        </div>

        <div class="form-group">
            <label for="details">Message</label>
            <textarea id="details" name="details" required><?php echo htmlspecialchars($details); ?></textarea>
        </div>

        <button type="submit" class="btn-block">Send Message</button>
    </form>
</div>
<?php renderFloatingHelpButton($admin_contact_email); ?>
</body>
</html>