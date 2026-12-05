<?php
// ui_widgets.php — Notification Bell (Admin pending / User approval) & Floating Help Button

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function addNotification(PDO $pdo, int $userId, string $title, string $message, ?string $link = null): void {
    $stmt = $pdo->prepare("INSERT INTO notifications (user_id, title, message, link) VALUES (?, ?, ?, ?)");
    $stmt->execute([$userId, $title, $message, $link]);
}

// Mark user's stored notifications as read
if (isset($_GET['mark_notifications_read']) && isset($_SESSION['user_id']) && isset($pdo)) {
    $uid = (int)$_SESSION['user_id'];
    $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?")->execute([$uid]);

    $cleanPath = strtok($_SERVER['REQUEST_URI'], '?');
    $params = $_GET;
    unset($params['mark_notifications_read']);
    $qs = http_build_query($params);
    header("Location: " . $cleanPath . ($qs !== '' ? '?' . $qs : ''));
    exit();
}

// Resolve admin email for floating Help button
$admin_contact_email = 'admin@openhands.org';
if (isset($pdo)) {
    $admStmt = $pdo->query("SELECT email FROM users WHERE role = 'admin' AND status = 'approved' ORDER BY id ASC LIMIT 1");
    $admRow = $admStmt ? $admStmt->fetch() : false;
    if ($admRow && !empty($admRow['email'])) {
        $admin_contact_email = $admRow['email'];
    }
}

$notif_items = [];
$notif_unread_count = 0;

if (isset($_SESSION['user_id']) && isset($pdo)) {
    $uid = (int)$_SESSION['user_id'];
    $role = $_SESSION['role'] ?? '';

    if ($role === 'admin') {
        $pendingQueues = [
            [
                'count' => (int)$pdo->query("SELECT COUNT(*) FROM help_requests WHERE status = 'pending'")->fetchColumn(),
                'title' => 'Pending Help Requests',
                'text'  => 'help request(s) awaiting approval.',
                'link'  => 'admin_dashboard.php'
            ],
            [
                'count' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status = 'pending'")->fetchColumn(),
                'title' => 'Pending User Registrations',
                'text'  => 'user registration(s) awaiting verification.',
                'link'  => 'admin_dashboard.php'
            ],
            [
                'count' => (int)$pdo->query("SELECT COUNT(*) FROM pending_profile_edits WHERE status = 'pending'")->fetchColumn(),
                'title' => 'Pending Profile Edits',
                'text'  => 'profile edit(s) awaiting approval.',
                'link'  => 'admin_dashboard.php'
            ],
            [
                'count' => (int)$pdo->query("SELECT COUNT(*) FROM pending_campaign_edits WHERE status = 'pending'")->fetchColumn(),
                'title' => 'Pending Campaign Edits',
                'text'  => 'campaign edit(s) awaiting approval.',
                'link'  => 'admin_dashboard.php'
            ],
        ];

        foreach ($pendingQueues as $pq) {
            if ($pq['count'] > 0) {
                $notif_unread_count += $pq['count'];
                $notif_items[] = [
                    'title'   => $pq['title'] . ' (' . $pq['count'] . ')',
                    'message' => $pq['count'] . ' ' . $pq['text'],
                    'link'    => $pq['link'],
                    'is_read' => 0,
                    'time'    => 'Pending approval'
                ];
            }
        }
    }

    $nStmt = $pdo->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 15");
    $nStmt->execute([$uid]);
    foreach ($nStmt->fetchAll() as $row) {
        if ((int)$row['is_read'] === 0) {
            $notif_unread_count++;
        }
        $notif_items[] = [
            'title'   => $row['title'],
            'message' => $row['message'],
            'link'    => $row['link'] ?: 'dashboard.php',
            'is_read' => (int)$row['is_read'],
            'time'    => $row['created_at']
        ];
    }
}

function renderNotificationBell(int $unreadCount, array $items, bool $isAdmin): void {
    if (!isset($_SESSION['user_id'])) {
        return;
    }
    $markParams = array_merge($_GET, ['mark_notifications_read' => '1']);
    $markUrl = strtok($_SERVER['REQUEST_URI'], '?') . '?' . http_build_query($markParams);
    ?>
    <div class="notif-wrapper" id="notifWrapper">
        <button type="button" class="notif-bell-btn" onclick="toggleNotifMenu(event)" title="Notifications" aria-label="Notifications">
            🔔
            <?php if ($unreadCount > 0): ?>
                <span class="notif-badge"><?php echo $unreadCount > 99 ? '99+' : $unreadCount; ?></span>
            <?php endif; ?>
        </button>

        <div class="notif-dropdown" id="notifDropdown">
            <div class="notif-dropdown-header">
                <strong>Notifications</strong>
                <?php if (!$isAdmin && $unreadCount > 0): ?>
                    <a href="<?php echo htmlspecialchars($markUrl); ?>" class="notif-mark-read">Mark all read</a>
                <?php endif; ?>
            </div>

            <div class="notif-dropdown-body">
                <?php if (count($items) > 0): ?>
                    <?php foreach ($items as $item): ?>
                        <a href="<?php echo htmlspecialchars($item['link']); ?>" class="notif-item <?php echo $item['is_read'] ? '' : 'unread'; ?>">
                            <div class="notif-item-title"><?php echo htmlspecialchars($item['title']); ?></div>
                            <div class="notif-item-msg"><?php echo htmlspecialchars($item['message']); ?></div>
                            <div class="notif-item-time"><?php echo htmlspecialchars($item['time']); ?></div>
                        </a>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="notif-empty">No notifications right now.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
}

function renderFloatingHelpButton(string $adminEmail): void {
    $userName = $_SESSION['name'] ?? 'Guest User';
    $userEmail = $_SESSION['email'] ?? 'Not logged in';
    $currentPage = $_SERVER['REQUEST_URI'] ?? 'index.php';
    $subject = rawurlencode('OpenHands Support Request - ' . $userName);
    $body = rawurlencode("Hello Admin,\n\nI would like assistance regarding OpenHands.\n\nName: {$userName}\nEmail: {$userEmail}\nPage: {$currentPage}\n\nDetails:\n");
    $mailto = "mailto:" . rawurlencode($adminEmail) . "?subject={$subject}&body={$body}";
    ?>
    <a href="<?php echo htmlspecialchars($mailto); ?>" class="floating-help-btn" title="Raise mail to Admin">
        <span class="help-icon">?</span>
        <span class="help-label">Help</span>
    </a>
    <script>
    function toggleNotifMenu(e) {
        e.stopPropagation();
        const dropdown = document.getElementById('notifDropdown');
        if (dropdown) {
            dropdown.classList.toggle('open');
        }
    }
    document.addEventListener('click', function (e) {
        const wrapper = document.getElementById('notifWrapper');
        const dropdown = document.getElementById('notifDropdown');
        if (wrapper && dropdown && !wrapper.contains(e.target)) {
            dropdown.classList.remove('open');
        }
    });
    </script>
    <?php
}
?>