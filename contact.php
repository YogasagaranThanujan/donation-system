<?php
session_start();
require_once 'db.php';
require_once 'helpers.php';
require_once 'ui_widgets.php';

$message = "";
$error = "";

$default_name = $_SESSION['name'] ?? '';
$default_email = $_SESSION['email'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $error = "Invalid form token. Please refresh and try again.";
    } else {
        $sender_name = trim($_POST['name'] ?? '');
        $sender_email = trim($_POST['email'] ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $body = trim($_POST['message'] ?? '');

        if ($sender_name === '' || $sender_email === '' || $subject === '' || $body === '') {
            $error = "Please fill in all fields before sending your message.";
        } elseif (!filter_var($sender_email, FILTER_VALIDATE_EMAIL)) {
            $error = "Please enter a valid email address.";
        } else {
            try {
                $user_id = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
                $stmt = $pdo->prepare("
                    INSERT INTO contact_messages (user_id, sender_name, sender_email, subject, message)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $stmt->execute([$user_id, $sender_name, $sender_email, $subject, $body]);

                $notif_title = "Contact Message: " . mb_substr($subject, 0, 80);
                $notif_body = "From {$sender_name} ({$sender_email}): " . mb_substr($body, 0, 220);
                notifyAdmins($pdo, $notif_title, $notif_body, 'admin_dashboard.php');

                $message = "Thank you! Your message has been sent to the OpenHands administrators.";
                $subject = '';
                $body = '';
            } catch (Exception $e) {
                $error = "Could not send your message right now. Please try again later.";
            }
        }
    }
}

$is_logged_in = isset($_SESSION['user_id']);
$is_admin = (($_SESSION['role'] ?? '') === 'admin');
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
        </div>
        <?php if ($is_logged_in): ?>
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
            <input type="text" id="name" name="name" value="<?php echo htmlspecialchars($_POST['name'] ?? $default_name); ?>" required>
        </div>

        <div class="form-group">
            <label for="email">Email Address</label>
            <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($_POST['email'] ?? $default_email); ?>" required>
        </div>

        <div class="form-group">
            <label for="subject">Subject</label>
            <input type="text" id="subject" name="subject" value="<?php echo htmlspecialchars($_POST['subject'] ?? ''); ?>" required>
        </div>

        <div class="form-group">
            <label for="message">Message</label>
            <textarea id="message" name="message" required><?php echo htmlspecialchars($_POST['message'] ?? ''); ?></textarea>
        </div>

        <button type="submit" class="btn-block">Send Message</button>
    </form>
</div>
<?php renderFloatingHelpButton($admin_contact_email); ?>
</body>
</html>