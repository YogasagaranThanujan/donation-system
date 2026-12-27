<?php
session_start();
require_once 'db.php';
require_once 'helpers.php';
require_once 'ui_widgets.php';

$message = "";
$error = "";
$search_campaign = trim($_GET['search_campaign'] ?? '');

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['donate_campaign_id'])) {
    if (!isset($_SESSION['user_id'])) {
        header("Location: login.php");
        exit();
    }
    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        $error = "Invalid request token. Please refresh and try again.";
    } else {
        $campaign_id = (int)$_POST['donate_campaign_id'];
        $donor_id = (int)$_SESSION['user_id'];
        $amount = trim($_POST['donation_amount'] ?? '');

        if ($campaign_id > 0 && is_numeric($amount) && (float)$amount >= 1) {
            $amt = (float)$amount;
            try {
                $pdo->beginTransaction();
                $camp_check = $pdo->prepare("SELECT id FROM campaigns WHERE id = ? AND status = 'active' LIMIT 1");
                $camp_check->execute([$campaign_id]);
                if (!$camp_check->fetch()) {
                    $pdo->rollBack();
                    $error = "This campaign is not accepting donations.";
                } else {
                    $don_stmt = $pdo->prepare("INSERT INTO donations (campaign_id, donor_id, amount, payment_method) VALUES (?, ?, ?, 'Simulated Direct Pay')");
                    $don_stmt->execute([$campaign_id, $donor_id, $amt]);
                    $up_stmt = $pdo->prepare("UPDATE campaigns SET collected_amount = collected_amount + ? WHERE id = ?");
                    $up_stmt->execute([$amt, $campaign_id]);
                    $pdo->commit();
                    $message = "Thank you! Your donation of Rs. " . number_format($amt, 2) . " was successfully recorded.";
                }
            } catch (Exception $e) {
                $pdo->rollBack();
                $error = "Error processing donation: " . $e->getMessage();
            }
        } else {
            $error = "Please enter a valid donation amount (minimum Rs. 1.00).";
        }
    }
}

$sql = "
    SELECT c.*, u.name as creator_name, u.role as creator_role, hr.id as help_request_id, COALESCE(c.campaign_image, hr.campaign_image) as campaign_image
    FROM campaigns c
    JOIN users u ON c.creator_id = u.id
    LEFT JOIN help_requests hr ON c.help_request_id = hr.id
    WHERE c.status = 'active'
";
$params = [];

if ($search_campaign !== '') {
    $sql .= " AND (c.title LIKE ? OR c.description LIKE ? OR u.name LIKE ?)";
    $like = '%' . $search_campaign . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$sql .= " ORDER BY c.created_at DESC";
$campaigns_stmt = $pdo->prepare($sql);
$campaigns_stmt->execute($params);
$campaigns = $campaigns_stmt->fetchAll();

$allocations_by_req = [];
$req_ids = array_values(array_filter(array_unique(array_column($campaigns, 'help_request_id'))));
if (count($req_ids) > 0) {
    $placeholders = implode(',', array_fill(0, count($req_ids), '?'));
    $alloc_stmt = $pdo->prepare("SELECT * FROM proposed_allocations WHERE help_request_id IN ($placeholders)");
    $alloc_stmt->execute($req_ids);
    foreach ($alloc_stmt->fetchAll() as $alloc_row) {
        $allocations_by_req[$alloc_row['help_request_id']][] = $alloc_row;
    }
}

$today = new DateTimeImmutable('today');
$closing_soon_days = 7;
$recent_launch_days = 7;

$closing_soon_campaigns = [];
$recent_campaigns = [];

foreach ($campaigns as &$camp) {
    $days_left = null;
    if (!empty($camp['end_date'])) {
        $end_dt = DateTimeImmutable::createFromFormat('Y-m-d', substr((string)$camp['end_date'], 0, 10));
        if ($end_dt !== false) {
            $diff = $today->diff($end_dt);
            $days_left = $diff->invert ? -$diff->days : $diff->days;
        }
    }

    $days_since_launch = null;
    if (!empty($camp['created_at'])) {
        $created_dt = new DateTimeImmutable(substr((string)$camp['created_at'], 0, 10));
        $diff_created = $created_dt->diff($today);
        $days_since_launch = $diff_created->invert ? 0 : $diff_created->days;
    }

    $camp['_days_left'] = $days_left;
    $camp['_days_since_launch'] = $days_since_launch;

    if ($days_left !== null && $days_left <= $closing_soon_days) {
        $closing_soon_campaigns[] = $camp;
    }
}
unset($camp);

usort($closing_soon_campaigns, function ($a, $b) {
    return ($a['_days_left'] ?? 9999) <=> ($b['_days_left'] ?? 9999);
});

foreach ($campaigns as $camp) {
    if ($camp['_days_since_launch'] !== null && $camp['_days_since_launch'] <= $recent_launch_days) {
        $recent_campaigns[] = $camp;
    }
}

$hero_slides = [];
foreach ($campaigns as $camp) {
    if (!empty($camp['campaign_image'])) {
        $hero_slides[] = [
            'image'   => $camp['campaign_image'],
            'title'   => $camp['title'],
            'caption' => 'Target Rs. ' . number_format((float)$camp['target_amount'], 2) . ' · Collected Rs. ' . number_format((float)$camp['collected_amount'], 2),
            'url'     => 'campaign_details.php?id=' . (int)$camp['id'],
            'cta'     => 'View Campaign',
        ];
    }
    if (count($hero_slides) >= 5) {
        break;
    }
}

if (empty($hero_slides)) {
    $hero_slides = [
        [
            'image'   => 'Images/Logo.jpg',
            'title'   => 'Every Helping Hand Matters',
            'caption' => 'Verified community appeals, transparent budgets, and tracked impact.',
            'url'     => 'vision_mission.php',
            'cta'     => 'Our Vision & Mission',
        ],
        [
            'image'   => 'Images/Logo.jpg',
            'title'   => 'Support Verified Causes',
            'caption' => 'Join as a donor or submit a request for admin verification.',
            'url'     => 'register.php',
            'cta'     => 'Join OpenHands',
        ],
    ];
}

function renderCampaignCard(array $camp, array $allocations_by_req, string $search_campaign, string $badge_type = ''): void
{
    $percent = ($camp['target_amount'] > 0) ? min(100, round(($camp['collected_amount'] / $camp['target_amount']) * 100)) : 0;
    $allocations = $allocations_by_req[$camp['help_request_id']] ?? [];
    $form_action = 'index.php' . ($search_campaign !== '' ? '?search_campaign=' . urlencode($search_campaign) : '');

    $urgency_label = '';
    $pill_class = 'pill-active';
    if ($badge_type === 'closing' && $camp['_days_left'] !== null) {
        $pill_class = 'pill-closing';
        if ($camp['_days_left'] < 0) {
            $urgency_label = 'Final Hours';
        } elseif ($camp['_days_left'] === 0) {
            $urgency_label = 'Ends Today';
        } elseif ($camp['_days_left'] === 1) {
            $urgency_label = '1 Day Left';
        } else {
            $urgency_label = $camp['_days_left'] . ' Days Left';
        }
    } elseif ($badge_type === 'recent') {
        $pill_class = 'pill-recent';
        $urgency_label = 'New Launch';
    } elseif ($badge_type === 'active') {
        $pill_class = 'pill-active';
        $urgency_label = 'Active';
    }
    ?>
    <div class="campaign-card">
        <div class="campaign-card-body">
            <?php if (!empty($camp['campaign_image'])): ?>
                <div class="campaign-photo-box">
                    <img src="<?php echo htmlspecialchars($camp['campaign_image']); ?>" alt="<?php echo htmlspecialchars($camp['title']); ?>">
                    <?php if ($urgency_label !== ''): ?>
                        <span class="campaign-status-pill <?php echo $pill_class; ?>">
                            <?php echo htmlspecialchars($urgency_label); ?>
                        </span>
                    <?php endif; ?>
                </div>
            <?php elseif ($urgency_label !== ''): ?>
                <div class="inline-pill-wrap">
                    <span class="campaign-status-pill inline-pill <?php echo $pill_class; ?>">
                        <?php echo htmlspecialchars($urgency_label); ?>
                    </span>
                </div>
            <?php endif; ?>

            <div class="campaign-title-highlight">
                <span class="campaign-num"><?php echo (int)$camp['id']; ?></span>
                <a href="campaign_details.php?id=<?php echo (int)$camp['id']; ?>">
                    <?php echo htmlspecialchars($camp['title']); ?>
                </a>
            </div><br>

            <small class="text-muted">Created by: <strong><?php echo htmlspecialchars($camp['creator_name']); ?></strong> [<?php echo htmlspecialchars($camp['creator_role']); ?>]</small>

            <?php if (!empty($camp['start_date']) && !empty($camp['end_date'])): ?>
                <p class="text-muted mt-6 text-sm">
                    Campaign Period: <strong><?php echo htmlspecialchars($camp['start_date']); ?></strong> to <strong><?php echo htmlspecialchars($camp['end_date']); ?></strong>
                </p>
            <?php endif; ?>

            <p class="text-small mt-10 text-md"><?php echo nl2br(htmlspecialchars($camp['description'])); ?></p>

            <div class="details-grid">
                <span>Target: <strong>Rs. <?php echo number_format($camp['target_amount'], 2); ?></strong></span>
                <span>Collected: <strong class="text-success">Rs. <?php echo number_format($camp['collected_amount'], 2); ?></strong></span>
                <span>Progress: <strong><?php echo $percent; ?>%</strong></span>
            </div>
            <div class="progress-bar-container">
                <div class="progress-bar" style="width: <?php echo $percent; ?>%;"></div>
            </div>

            <?php if (count($allocations) > 0): ?>
                <div class="allocations-box">
                    <strong>Proposed Fund Allocations (The Plan):</strong>
                    <ul class="styled-list mt-5">
                        <?php foreach ($allocations as $alloc): ?>
                            <li><?php echo htmlspecialchars($alloc['purpose']); ?>: <strong>Rs. <?php echo number_format($alloc['amount'], 2); ?></strong></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </div>

        <div class="campaign-card-footer">
            <?php if (isset($_SESSION['user_id'])): ?>
                <form action="<?php echo htmlspecialchars($form_action); ?>" method="POST" class="donate-form">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken()); ?>">
                    <input type="hidden" name="donate_campaign_id" value="<?php echo (int)$camp['id']; ?>">
                    <input type="number" step="0.01" name="donation_amount" placeholder="Enter Amount (Rs.)" required min="1">
                    <button type="submit" class="btn-donate">Donate Now</button>
                </form>
            <?php else: ?>
                <p class="text-muted m-0"><a href="login.php" class="btn btn-secondary btn-sm">Login</a> to donate to this campaign.</p>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

$is_admin = (($_SESSION['role'] ?? '') === 'admin');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>OpenHands - Every Helping Hand Matters</title>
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
            <a href="vision_mission.php" class="btn btn-secondary btn-sm">Vision &amp; Mission</a>
            <a href="contact.php" class="btn btn-secondary btn-sm">Contact Us</a>
            <?php if (isset($_SESSION['user_id'])): ?>
                <span>Hello, <?php echo htmlspecialchars($_SESSION['name']); ?></span>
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
                <a href="login.php" class="btn btn-secondary btn-sm">Login</a>
                <a href="register.php" class="btn btn-secondary btn-sm">Register</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($message)): ?>
        <div class="message"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>
    <?php if (!empty($error)): ?>
        <div class="message error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <div class="hero-slider" id="heroSlider" aria-label="Featured Campaigns">
        <div class="hero-slides-track" id="heroSlidesTrack">
            <?php foreach ($hero_slides as $idx => $slide): ?>
                <div class="hero-slide">
                    <img
                        src="<?php echo htmlspecialchars($slide['image']); ?>"
                        alt="<?php echo htmlspecialchars($slide['title']); ?>"
                        class="<?php echo ($slide['image'] === 'Images/Logo.jpg') ? 'hero-slide-logo-fallback' : ''; ?>"
                    >
                    <div class="hero-slide-overlay">
                        <span class="hero-badge">Featured <?php echo $idx + 1; ?> / <?php echo count($hero_slides); ?></span>
                        <h3><?php echo htmlspecialchars($slide['title']); ?></h3>
                        <p><?php echo htmlspecialchars($slide['caption']); ?></p>
                        <a href="<?php echo htmlspecialchars($slide['url']); ?>" class="btn btn-donate btn-sm">
                            <?php echo htmlspecialchars($slide['cta']); ?>
                        </a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if (count($hero_slides) > 1): ?>
            <button type="button" class="hero-arrow hero-prev" id="heroPrev" aria-label="Previous slide">&#10094;</button>
            <button type="button" class="hero-arrow hero-next" id="heroNext" aria-label="Next slide">&#10095;</button>
            <div class="hero-dots" id="heroDots" role="tablist" aria-label="Slide navigation">
                <?php foreach ($hero_slides as $idx => $_): ?>
                    <button
                        type="button"
                        class="hero-dot <?php echo $idx === 0 ? 'active' : ''; ?>"
                        data-slide="<?php echo $idx; ?>"
                        aria-label="Go to slide <?php echo $idx + 1; ?>"
                    ></button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="sub-header-bar">
        <h3>Fundraising Campaigns</h3>
        <form action="index.php" method="GET" class="inline-search-form">
            <input
                type="text"
                name="search_campaign"
                value="<?php echo htmlspecialchars($search_campaign); ?>"
                placeholder="Search campaigns..."
            >
            <button type="submit" class="btn btn-sm">Search</button>
            <?php if ($search_campaign !== ''): ?>
                <a href="index.php" class="btn-secondary btn-sm">Clear</a>
            <?php endif; ?>
        </form>
    </div>

    <?php if (count($campaigns) > 0): ?>
        <div class="section-band section-band-closing">
            <div class="section-header-row">
                <div class="section-heading-group">
                    <h3 class="section-title-highlight">
                        <span class="section-title-icon">&#9203;</span>
                        <span>Campaigns Going to Finish Soon</span>
                    </h3>
                    <span class="section-count-pill"><?php echo count($closing_soon_campaigns); ?></span>
                </div>
                <span class="text-muted text-xs">Ending within <?php echo $closing_soon_days; ?> days</span>
            </div>

            <?php if (count($closing_soon_campaigns) > 0): ?>
                <div class="campaigns-grid">
                    <?php foreach ($closing_soon_campaigns as $camp): ?>
                        <?php renderCampaignCard($camp, $allocations_by_req, $search_campaign, 'closing'); ?>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty-band-note">No campaigns are closing within the next <?php echo $closing_soon_days; ?> days.</div>
            <?php endif; ?>
        </div>

        <div class="section-band section-band-recent">
            <div class="section-header-row">
                <div class="section-heading-group">
                    <h3 class="section-title-highlight">
                        <span class="section-title-icon">&#10024;</span>
                        <span>Recently Launched Campaigns</span>
                    </h3>
                    <span class="section-count-pill"><?php echo count($recent_campaigns); ?></span>
                </div>
                <span class="text-muted text-xs">Launched in the last <?php echo $recent_launch_days; ?> days</span>
            </div>

            <?php if (count($recent_campaigns) > 0): ?>
                <div class="campaigns-grid">
                    <?php foreach ($recent_campaigns as $camp): ?>
                        <?php renderCampaignCard($camp, $allocations_by_req, $search_campaign, 'recent'); ?>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="empty-band-note">No newly launched campaigns in the last <?php echo $recent_launch_days; ?> days.</div>
            <?php endif; ?>
        </div>

        <div class="section-band section-band-all">
            <div class="section-header-row">
                <div class="section-heading-group">
                    <h3 class="section-title-highlight">
                        <span class="section-title-icon">&#128150;</span>
                        <span>All Active Campaigns</span>
                    </h3>
                    <span class="section-count-pill"><?php echo count($campaigns); ?></span>
                </div>
                <span class="text-muted text-xs">Complete active directory</span>
            </div>

            <div class="campaigns-grid">
                <?php foreach ($campaigns as $camp): ?>
                    <?php renderCampaignCard($camp, $allocations_by_req, $search_campaign, 'active'); ?>
                <?php endforeach; ?>
            </div>
        </div>
    <?php else: ?>
        <div class="no-data">
            <?php if ($search_campaign !== ''): ?>
                <p>No active fundraising campaigns matched "<strong><?php echo htmlspecialchars($search_campaign); ?></strong>".</p>
                <p class="mt-10"><a href="index.php" class="btn-secondary btn-sm">Reset Search</a></p>
            <?php else: ?>
                <p>No active fundraising campaigns available at the moment.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<?php renderFloatingHelpButton($admin_contact_email); ?>
<script>
(function () {
    const slider = document.getElementById('heroSlider');
    const track = document.getElementById('heroSlidesTrack');
    if (!slider || !track) return;

    const slides = track.querySelectorAll('.hero-slide');
    const dots = slider.querySelectorAll('.hero-dot');
    const prevBtn = document.getElementById('heroPrev');
    const nextBtn = document.getElementById('heroNext');
    const total = slides.length;
    if (total <= 1) return;

    let current = 0;
    let timer = null;

    function goTo(index) {
        current = (index + total) % total;
        track.style.transform = `translateX(-${current * 100}%)`;
        dots.forEach((dot, i) => dot.classList.toggle('active', i === current));
    }

    function startAuto() {
        stopAuto();
        timer = setInterval(() => goTo(current + 1), 4500);
    }

    function stopAuto() {
        if (timer) clearInterval(timer);
    }

    prevBtn?.addEventListener('click', () => { goTo(current - 1); startAuto(); });
    nextBtn?.addEventListener('click', () => { goTo(current + 1); startAuto(); });
    dots.forEach(dot => {
        dot.addEventListener('click', () => {
            goTo(Number(dot.dataset.slide));
            startAuto();
        });
    });

    slider.addEventListener('mouseenter', stopAuto);
    slider.addEventListener('mouseleave', startAuto);
    startAuto();
})();
</script>
</body>
</html>