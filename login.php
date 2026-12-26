<?php
session_start();
require_once 'db.php';

$message = "";

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!empty($email) && !empty($password)) {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            if ($user['status'] === 'pending') {
                $message = "Your account is pending administrator approval.";
            } elseif ($user['status'] === 'rejected') {
                $message = "Your registration was rejected by an administrator.";
            } else {
                session_regenerate_id(true);
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['name'] = $user['name'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['role'] = $user['role'];

                if ($user['role'] === 'admin') {
                    header("Location: admin_dashboard.php");
                } else {
                    header("Location: index.php");
                }
                exit();
            }
        } else {
            $message = "Invalid email or password.";
        }
    } else {
        $message = "Please fill in all fields.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Login - OpenHands</title>
    <link rel="stylesheet" href="style.css">
</head>
<body class="login-page">
<div class="auth-card auth-card-sm">
    <div class="auth-top-bar">
        <a href="index.php" class="btn btn-xs">Back to Home</a>
    </div>

    <div class="auth-brand-header">
        <div class="auth-logo-badge">
            <img src="Images/Logo.jpg" alt="OpenHands Logo">
        </div>
        <h1 class="auth-brand-title">OpenHands</h1>
        <span class="auth-brand-tagline">Every Helping Hand Matters</span>
        <p class="auth-subtext">Welcome back to our caring family — sign in to continue</p>
    </div>

    <?php if (!empty($message)): ?>
        <div class="message error"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>

    <form action="login.php" method="POST">
        <div class="form-group">
            <label>Email Address</label>
            <input type="email" name="email" required placeholder="name@example.com">
        </div>
        <div class="form-group">
            <label>Password</label>
            <input type="password" name="password" required placeholder="********">
        </div>
        <button type="submit" class="btn-login-submit">Login to Account</button>
    </form>

    <div class="auth-footer-links">
        <p class="text-muted">Don't have an account? <a href="register.php" class="auth-link">Register here</a></p>
        <p class="text-muted mt-8">
            <a href="vision_mission.php" class="auth-link">Vision &amp; Mission</a> &middot;
            <a href="contact.php" class="auth-link">Contact Us</a>
        </p>
    </div>
</div>
</body>
</html>