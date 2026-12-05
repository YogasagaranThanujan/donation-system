<?php
session_start();
require_once 'db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

$active_tab = $_GET['tab'] ?? 'users';
if (!in_array($active_tab, ['users', 'campaigns', 'donors'], true)) {
    $active_tab = 'users';
}

$export_type = $_GET['export'] ?? '';

// ---------------------------------------------------------
// 1. TOTAL USER DETAILS REPORT (Individual vs Charity vs Total)
// ---------------------------------------------------------
$user_type = $_GET['user_type'] ?? 'all'; // all | individual | charity
if (!in_array($user_type, ['all', 'individual', 'charity'], true)) {
    $user_type = 'all';
}
$user_status = $_GET['user_status'] ?? 'all';
$user_search = trim($_GET['user_search'] ?? '');

// Overall counts for summary cards (all users in system)
$all_users_raw = $pdo->query("SELECT id, name, email, role, status, nic_or_reg_no, mobile_number, address, created_at FROM users ORDER BY created_at DESC")->fetchAll();
$total_all_users = count($all_users_raw);
$total_individual_users = 0;
$total_charity_users = 0;
$total_approved_users = 0;
$total_pending_users = 0;

foreach ($all_users_raw as $u) {
    if ($u['role'] === 'organization') {
        $total_charity_users++;
    } elseif (in_array($u['role'], ['donor', 'requester'], true)) {
        $total_individual_users++;
    }
    if ($u['status'] === 'approved') {
        $total_approved_users++;
    } elseif ($u['status'] === 'pending') {
        $total_pending_users++;
    }
}

$user_sql = "SELECT id, name, email, role, status, nic_or_reg_no, mobile_number, address, created_at FROM users WHERE 1=1";
$user_params = [];

if ($user_type === 'individual') {
    $user_sql .= " AND role IN ('donor', 'requester')";
} elseif ($user_type === 'charity') {
    $user_sql .= " AND role = 'organization'";
}

if (in_array($user_status, ['approved', 'pending', 'rejected'], true)) {
    $user_sql .= " AND status = ?";
    $user_params[] = $user_status;
}

if ($user_search !== '') {
    $user_sql .= " AND (name LIKE ? OR email LIKE ? OR nic_or_reg_no LIKE ? OR mobile_number LIKE ?)";
    $like = '%' . $user_search . '%';
    $user_params[] = $like;
    $user_params[] = $like;
    $user_params[] = $like;
    $user_params[] = $like;
}

$user_sql .= " ORDER BY created_at DESC, id DESC";
$user_stmt = $pdo->prepare($user_sql);
$user_stmt->execute($user_params);
$filtered_users = $user_stmt->fetchAll();

// ---------------------------------------------------------
// 2. TOTAL CAMPAIGNS RAN FOR THE PERIOD REPORT (DATE RANGE)
// ---------------------------------------------------------
$camp_from = $_GET['camp_from'] ?? date('Y-m-01');
$camp_to   = $_GET['camp_to'] ?? date('Y-m-d');
$camp_status = $_GET['camp_status'] ?? 'all';

$camp_sql = "
    SELECT
        c.id,
        c.title,
        c.status,
        c.target_amount,
        c.collected_amount,
        c.start_date,
        c.end_date,
        c.created_at,
        u.name AS creator_name,
        u.role AS creator_role,
        COALESCE((SELECT SUM(e.amount) FROM expenses e WHERE e.campaign_id = c.id), 0) AS total_expenses,
        COALESCE((SELECT COUNT(d.id) FROM donations d WHERE d.campaign_id = c.id), 0) AS donation_count
    FROM campaigns c
    JOIN users u ON c.creator_id = u.id
    WHERE 1=1
";
$camp_params = [];

if (!empty($camp_from) && !empty($camp_to)) {
    $camp_sql .= " AND (
        (
            c.start_date IS NOT NULL AND c.end_date IS NOT NULL
            AND c.start_date <= ? AND c.end_date >= ?
        )
        OR (
            c.start_date IS NOT NULL AND c.end_date IS NULL
            AND c.start_date <= ?
        )
        OR (
            c.start_date IS NULL AND c.end_date IS NOT NULL
            AND c.end_date >= ?
        )
        OR (
            c.start_date IS NULL AND c.end_date IS NULL
            AND DATE(c.created_at) BETWEEN ? AND ?
        )
    )";
    $camp_params[] = $camp_to;
    $camp_params[] = $camp_from;
    $camp_params[] = $camp_to;
    $camp_params[] = $camp_from;
    $camp_params[] = $camp_from;
    $camp_params[] = $camp_to;
}

if (in_array($camp_status, ['active', 'completed', 'closed', 'pending'], true)) {
    $camp_sql .= " AND c.status = ?";
    $camp_params[] = $camp_status;
}

$camp_sql .= " ORDER BY COALESCE(c.start_date, DATE(c.created_at)) DESC, c.id DESC";
$camp_stmt = $pdo->prepare($camp_sql);
$camp_stmt->execute($camp_params);
$period_campaigns = $camp_stmt->fetchAll();

$camp_total_count = count($period_campaigns);
$camp_total_target = 0.0;
$camp_total_collected = 0.0;
$camp_total_expenses = 0.0;

foreach ($period_campaigns as $pc) {
    $camp_total_target += (float)$pc['target_amount'];
    $camp_total_collected += (float)$pc['collected_amount'];
    $camp_total_expenses += (float)$pc['total_expenses'];
}

// ---------------------------------------------------------
// 3. DONOR CONTRIBUTION REPORT
// ---------------------------------------------------------
$donor_from = $_GET['donor_from'] ?? '';
$donor_to   = $_GET['donor_to'] ?? '';
$donor_id_filter = $_GET['donor_id'] ?? 'all';
$donor_camp_filter = $_GET['donor_campaign_id'] ?? 'all';
$donor_search = trim($_GET['donor_search'] ?? '');

$donors_list = $pdo->query("SELECT id, name, email FROM users WHERE role = 'donor' OR id IN (SELECT DISTINCT donor_id FROM donations) ORDER BY name ASC")->fetchAll();
$campaigns_list = $pdo->query("SELECT id, title FROM campaigns ORDER BY title ASC")->fetchAll();

$donor_sql = "
    SELECT
        d.id,
        d.amount,
        d.payment_method,
        d.created_at,
        u.id AS donor_id,
        u.name AS donor_name,
        u.email AS donor_email,
        u.role AS donor_role,
        c.id AS campaign_id,
        c.title AS campaign_title
    FROM donations d
    JOIN users u ON d.donor_id = u.id
    JOIN campaigns c ON d.campaign_id = c.id
    WHERE 1=1
";
$donor_params = [];

if ($donor_from !== '') {
    $donor_sql .= " AND DATE(d.created_at) >= ?";
    $donor_params[] = $donor_from;
}
if ($donor_to !== '') {
    $donor_sql .= " AND DATE(d.created_at) <= ?";
    $donor_params[] = $donor_to;
}
if ($donor_id_filter !== 'all' && ctype_digit((string)$donor_id_filter)) {
    $donor_sql .= " AND d.donor_id = ?";
    $donor_params[] = (int)$donor_id_filter;
}
if ($donor_camp_filter !== 'all' && ctype_digit((string)$donor_camp_filter)) {
    $donor_sql .= " AND d.campaign_id = ?";
    $donor_params[] = (int)$donor_camp_filter;
}
if ($donor_search !== '') {
    $donor_sql .= " AND (u.name LIKE ? OR u.email LIKE ? OR c.title LIKE ?)";
    $dlike = '%' . $donor_search . '%';
    $donor_params[] = $dlike;
    $donor_params[] = $dlike;
    $donor_params[] = $dlike;
}

$donor_sql .= " ORDER BY d.created_at DESC, d.id DESC";
$donor_stmt = $pdo->prepare($donor_sql);
$donor_stmt->execute($donor_params);
$donor_contributions = $donor_stmt->fetchAll();

$contrib_count = count($donor_contributions);
$contrib_total_amount = 0.0;
$unique_donor_ids = [];

foreach ($donor_contributions as $dc) {
    $contrib_total_amount += (float)$dc['amount'];
    $unique_donor_ids[(int)$dc['donor_id']] = true;
}
$unique_donor_count = count($unique_donor_ids);

// ---------------------------------------------------------
// CSV EXPORT HANDLER
// ---------------------------------------------------------
if ($export_type === 'csv') {
    $filename = 'report_' . $active_tab . '_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');

    if ($active_tab === 'users') {
        fputcsv($out, ['ID', 'Name', 'Email', 'Category', 'Role', 'Status', 'NIC / Reg No', 'Mobile', 'Address', 'Joined Date']);
        foreach ($filtered_users as $u) {
            $category = ($u['role'] === 'organization') ? 'Charity / Organization' : (in_array($u['role'], ['donor', 'requester'], true) ? 'Individual' : ucfirst($u['role']));
            fputcsv($out, [
                $u['id'],
                $u['name'],
                $u['email'],
                $category,
                $u['role'],
                $u['status'],
                $u['nic_or_reg_no'] ?? '',
                $u['mobile_number'] ?? '',
                $u['address'] ?? '',
                $u['created_at']
            ]);
        }
    } elseif ($active_tab === 'campaigns') {
        fputcsv($out, ['ID', 'Campaign Title', 'Creator', 'Creator Role', 'Status', 'Start Date', 'End Date', 'Target (Rs.)', 'Collected (Rs.)', 'Expenses (Rs.)', 'Balance / Remaining (Rs.)', 'Donations Count']);
        foreach ($period_campaigns as $pc) {
            $balance = (float)$pc['collected_amount'] - (float)$pc['total_expenses'];
            fputcsv($out, [
                $pc['id'],
                $pc['title'],
                $pc['creator_name'],
                $pc['creator_role'],
                $pc['status'],
                $pc['start_date'] ?? '',
                $pc['end_date'] ?? '',
                number_format((float)$pc['target_amount'], 2, '.', ''),
                number_format((float)$pc['collected_amount'], 2, '.', ''),
                number_format((float)$pc['total_expenses'], 2, '.', ''),
                number_format($balance, 2, '.', ''),
                $pc['donation_count']
            ]);
        }
    } elseif ($active_tab === 'donors') {
        fputcsv($out, ['Donation ID', 'Donor Name', 'Donor Email', 'Campaign', 'Amount (Rs.)', 'Payment Method', 'Date']);
        foreach ($donor_contributions as $dc) {
            fputcsv($out, [
                $dc['id'],
                $dc['donor_name'],
                $dc['donor_email'],
                $dc['campaign_title'],
                number_format((float)$dc['amount'], 2, '.', ''),
                $dc['payment_method'] ?? 'Simulated Direct Pay',
                $dc['created_at']
            ]);
        }
    }

    fclose($out);
    exit();
}

function buildReportUrl(array $overrides = []): string {
    $query = array_merge($_GET, $overrides);
    unset($query['export']);
    $qs = http_build_query($query);
    return 'reports.php' . ($qs !== '' ? '?' . $qs : '');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>System Reports - Donation & Fundraising System</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<div class="container">
    <div class="header">
        <h2>System Reports</h2>
        <div class="no-print header-actions">
            <a href="admin_dashboard.php" class="btn-secondary btn-sm">Admin Dashboard</a>
            <a href="index.php" class="btn-secondary btn-sm">View Portal</a>
            <a href="logout.php" class="logout-btn">Logout</a>
        </div>
    </div>

    <!-- Report Switcher Tabs -->
    <div class="report-tabs no-print">
        <a href="<?php echo htmlspecialchars(buildReportUrl(['tab' => 'users'])); ?>" class="report-tab-btn <?php echo $active_tab === 'users' ? 'active' : ''; ?>">
            1. Total User Details
        </a>
        <a href="<?php echo htmlspecialchars(buildReportUrl(['tab' => 'campaigns'])); ?>" class="report-tab-btn <?php echo $active_tab === 'campaigns' ? 'active' : ''; ?>">
            2. Campaigns Ran (Date Range)
        </a>
        <a href="<?php echo htmlspecialchars(buildReportUrl(['tab' => 'donors'])); ?>" class="report-tab-btn <?php echo $active_tab === 'donors' ? 'active' : ''; ?>">
            3. Donor Contribution Report
        </a>
    </div>

    <div class="report-export-bar no-print">
        <a href="<?php echo htmlspecialchars(buildReportUrl(['tab' => $active_tab, 'export' => 'csv'])); ?>" class="btn btn-sm">
            Export CSV
        </a>
        <button type="button" onclick="window.print();" class="btn-secondary btn-sm">
            Print Report
        </button>
    </div>

    <?php if ($active_tab === 'users'): ?>
        <!-- =======================================================
             REPORT 1: TOTAL USER DETAILS (Individual / Charity / Total)
             ======================================================= -->
        <h3>1. Total User Details Report</h3>

        <div class="stats-grid stats-grid-compact">
            <div class="stat-box">
                <h4>Total Users</h4>
                <p><?php echo $total_all_users; ?></p>
            </div>
            <div class="stat-box">
                <h4>Individual Users</h4>
                <p><?php echo $total_individual_users; ?></p>
            </div>
            <div class="stat-box">
                <h4>Charity / Organization</h4>
                <p><?php echo $total_charity_users; ?></p>
            </div>
            <div class="stat-box">
                <h4>Approved / Pending</h4>
                <p class="stat-text-md"><?php echo $total_approved_users; ?> / <span class="text-muted"><?php echo $total_pending_users; ?></span></p>
            </div>
        </div>

        <div class="filter-box no-print">
            <div class="filter-label-heading">Filter Key (Account Type):</div>
            <div class="key-filter-group">
                <a href="<?php echo htmlspecialchars(buildReportUrl(['tab' => 'users', 'user_type' => 'all'])); ?>" class="key-pill <?php echo $user_type === 'all' ? 'active' : ''; ?>">
                    Total Users (All)
                </a>
                <a href="<?php echo htmlspecialchars(buildReportUrl(['tab' => 'users', 'user_type' => 'individual'])); ?>" class="key-pill <?php echo $user_type === 'individual' ? 'active' : ''; ?>">
                    Individual (Donor / Requester)
                </a>
                <a href="<?php echo htmlspecialchars(buildReportUrl(['tab' => 'users', 'user_type' => 'charity'])); ?>" class="key-pill <?php echo $user_type === 'charity' ? 'active' : ''; ?>">
                    Charity (Organization)
                </a>
            </div>

            <form action="reports.php" method="GET" class="filter-grid">
                <input type="hidden" name="tab" value="users">
                <div class="form-group">
                    <label>User Type Key</label>
                    <select name="user_type">
                        <option value="all" <?php echo $user_type === 'all' ? 'selected' : ''; ?>>Total (All)</option>
                        <option value="individual" <?php echo $user_type === 'individual' ? 'selected' : ''; ?>>Individual</option>
                        <option value="charity" <?php echo $user_type === 'charity' ? 'selected' : ''; ?>>Charity (Organization)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Status</label>
                    <select name="user_status">
                        <option value="all" <?php echo $user_status === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                        <option value="approved" <?php echo $user_status === 'approved' ? 'selected' : ''; ?>>Approved</option>
                        <option value="pending" <?php echo $user_status === 'pending' ? 'selected' : ''; ?>>Pending</option>
                        <option value="rejected" <?php echo $user_status === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Search (Name / Email / NIC / Mobile)</label>
                    <input type="text" name="user_search" value="<?php echo htmlspecialchars($user_search); ?>" placeholder="Search...">
                </div>
                <div class="filter-btn-group">
                    <button type="submit" class="btn btn-sm">Apply</button>
                    <a href="reports.php?tab=users" class="btn-secondary btn-sm">Reset</a>
                </div>
            </form>
        </div>

        <p class="text-muted text-sm mb-10">
            Showing <strong><?php echo count($filtered_users); ?></strong> matching user record(s) under filter: <strong><?php echo strtoupper(htmlspecialchars($user_type)); ?></strong>.
        </p>

        <?php if (count($filtered_users) > 0): ?>
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Type</th>
                        <th>Role</th>
                        <th>NIC / Reg No</th>
                        <th>Mobile</th>
                        <th>Status</th>
                        <th>Joined</th>
                    </tr>
                </thead>
                <tbody>
                    <?php $idx = 1; ?>
                    <?php foreach ($filtered_users as $u): ?>
                        <?php
                            $typeLabel = ($u['role'] === 'organization')
                                ? 'Charity'
                                : (in_array($u['role'], ['donor', 'requester'], true) ? 'Individual' : 'Admin');
                        ?>
                        <tr>
                            <td><?php echo $idx++; ?></td>
                            <td><strong><?php echo htmlspecialchars($u['name']); ?></strong></td>
                            <td><?php echo htmlspecialchars($u['email']); ?></td>
                            <td><span class="badge-pending"><?php echo htmlspecialchars($typeLabel); ?></span></td>
                            <td><?php echo htmlspecialchars($u['role']); ?></td>
                            <td><?php echo htmlspecialchars($u['nic_or_reg_no'] ?? '-'); ?></td>
                            <td><?php echo htmlspecialchars($u['mobile_number'] ?? '-'); ?></td>
                            <td><span class="badge-<?php echo htmlspecialchars($u['status']); ?>"><?php echo ucfirst(htmlspecialchars($u['status'])); ?></span></td>
                            <td><?php echo htmlspecialchars($u['created_at']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="no-data">No user records found for the selected filters.</p>
        <?php endif; ?>

    <?php elseif ($active_tab === 'campaigns'): ?>
        <!-- =======================================================
             REPORT 2: TOTAL CAMPAIGNS RAN FOR THE PERIOD (DATE RANGE)
             ======================================================= -->
        <h3>2. Total Campaigns Ran for the Period Report</h3>

        <div class="filter-box no-print">
            <form action="reports.php" method="GET" class="filter-grid">
                <input type="hidden" name="tab" value="campaigns">
                <div class="form-group">
                    <label>From Date</label>
                    <input type="date" name="camp_from" value="<?php echo htmlspecialchars($camp_from); ?>" required>
                </div>
                <div class="form-group">
                    <label>To Date</label>
                    <input type="date" name="camp_to" value="<?php echo htmlspecialchars($camp_to); ?>" required>
                </div>
                <div class="form-group">
                    <label>Campaign Status</label>
                    <select name="camp_status">
                        <option value="all" <?php echo $camp_status === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                        <option value="active" <?php echo $camp_status === 'active' ? 'selected' : ''; ?>>Active</option>
                        <option value="completed" <?php echo $camp_status === 'completed' ? 'selected' : ''; ?>>Completed</option>
                        <option value="closed" <?php echo $camp_status === 'closed' ? 'selected' : ''; ?>>Closed</option>
                    </select>
                </div>
                <div class="filter-btn-group">
                    <button type="submit" class="btn btn-sm">Generate</button>
                    <a href="reports.php?tab=campaigns" class="btn-secondary btn-sm">Reset</a>
                </div>
            </form>
        </div>

        <div class="stats-grid stats-grid-compact">
            <div class="stat-box">
                <h4>Campaigns Ran</h4>
                <p><?php echo $camp_total_count; ?></p>
            </div>
            <div class="stat-box">
                <h4>Total Target</h4>
                <p>Rs. <?php echo number_format($camp_total_target, 2); ?></p>
            </div>
            <div class="stat-box">
                <h4>Total Collected</h4>
                <p class="text-success">Rs. <?php echo number_format($camp_total_collected, 2); ?></p>
            </div>
            <div class="stat-box">
                <h4>Total Expenses</h4>
                <p>Rs. <?php echo number_format($camp_total_expenses, 2); ?></p>
            </div>
        </div>

        <p class="text-muted text-sm mb-10">
            Reporting Period: <strong><?php echo htmlspecialchars($camp_from); ?></strong> to <strong><?php echo htmlspecialchars($camp_to); ?></strong>.
        </p>

        <?php if (count($period_campaigns) > 0): ?>
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Campaign</th>
                        <th>Creator</th>
                        <th>Period</th>
                        <th>Status</th>
                        <th>Target (Rs.)</th>
                        <th>Collected (Rs.)</th>
                        <th>Expenses (Rs.)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php $idx = 1; ?>
                    <?php foreach ($period_campaigns as $pc): ?>
                        <tr>
                            <td><?php echo $idx++; ?></td>
                            <td>
                                <a href="campaign_details.php?id=<?php echo (int)$pc['id']; ?>" class="table-link">
                                    <?php echo htmlspecialchars($pc['title']); ?>
                                </a>
                            </td>
                            <td><?php echo htmlspecialchars($pc['creator_name']); ?> <small class="text-muted">[<?php echo htmlspecialchars($pc['creator_role']); ?>]</small></td>
                            <td>
                                <?php
                                    $s = $pc['start_date'] ?? '-';
                                    $e = $pc['end_date'] ?? '-';
                                    echo htmlspecialchars($s) . ' &rarr; ' . htmlspecialchars($e);
                                ?>
                            </td>
                            <td><span class="badge-<?php echo $pc['status'] === 'active' ? 'approved' : 'pending'; ?>"><?php echo ucfirst(htmlspecialchars($pc['status'])); ?></span></td>
                            <td>Rs. <?php echo number_format((float)$pc['target_amount'], 2); ?></td>
                            <td><strong class="text-success">Rs. <?php echo number_format((float)$pc['collected_amount'], 2); ?></strong></td>
                            <td>Rs. <?php echo number_format((float)$pc['total_expenses'], 2); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="no-data">No campaigns ran during the selected date range.</p>
        <?php endif; ?>

    <?php else: ?>
        <!-- =======================================================
             REPORT 3: DONOR CONTRIBUTION REPORT
             ======================================================= -->
        <h3>3. Donor Contribution Report</h3>

        <div class="filter-box no-print">
            <form action="reports.php" method="GET" class="filter-grid">
                <input type="hidden" name="tab" value="donors">
                <div class="form-group">
                    <label>From Date</label>
                    <input type="date" name="donor_from" value="<?php echo htmlspecialchars($donor_from); ?>">
                </div>
                <div class="form-group">
                    <label>To Date</label>
                    <input type="date" name="donor_to" value="<?php echo htmlspecialchars($donor_to); ?>">
                </div>
                <div class="form-group">
                    <label>Donor</label>
                    <select name="donor_id">
                        <option value="all">All Donors</option>
                        <?php foreach ($donors_list as $dl): ?>
                            <option value="<?php echo (int)$dl['id']; ?>" <?php echo ((string)$donor_id_filter === (string)$dl['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($dl['name']); ?> (<?php echo htmlspecialchars($dl['email']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Campaign</label>
                    <select name="donor_campaign_id">
                        <option value="all">All Campaigns</option>
                        <?php foreach ($campaigns_list as $cl): ?>
                            <option value="<?php echo (int)$cl['id']; ?>" <?php echo ((string)$donor_camp_filter === (string)$cl['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($cl['title']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Keyword</label>
                    <input type="text" name="donor_search" value="<?php echo htmlspecialchars($donor_search); ?>" placeholder="Donor or campaign...">
                </div>
                <div class="filter-btn-group">
                    <button type="submit" class="btn btn-sm">Filter</button>
                    <a href="reports.php?tab=donors" class="btn-secondary btn-sm">Reset</a>
                </div>
            </form>
        </div>

        <div class="stats-grid stats-grid-compact">
            <div class="stat-box">
                <h4>Total Contributions</h4>
                <p><?php echo $contrib_count; ?></p>
            </div>
            <div class="stat-box">
                <h4>Contributing Donors</h4>
                <p><?php echo $unique_donor_count; ?></p>
            </div>
            <div class="stat-box">
                <h4>Total Donated Amount</h4>
                <p class="text-success">Rs. <?php echo number_format($contrib_total_amount, 2); ?></p>
            </div>
        </div>

        <?php if (count($donor_contributions) > 0): ?>
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Donor</th>
                        <th>Campaign</th>
                        <th>Amount (Rs.)</th>
                        <th>Payment Method</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    <?php $idx = 1; ?>
                    <?php foreach ($donor_contributions as $dc): ?>
                        <tr>
                            <td><?php echo $idx++; ?></td>
                            <td>
                                <strong><?php echo htmlspecialchars($dc['donor_name']); ?></strong><br>
                                <small class="text-muted"><?php echo htmlspecialchars($dc['donor_email']); ?></small>
                            </td>
                            <td>
                                <a href="campaign_details.php?id=<?php echo (int)$dc['campaign_id']; ?>" class="table-link">
                                    <?php echo htmlspecialchars($dc['campaign_title']); ?>
                                </a>
                            </td>
                            <td><strong class="text-success">Rs. <?php echo number_format((float)$dc['amount'], 2); ?></strong></td>
                            <td><?php echo htmlspecialchars($dc['payment_method'] ?? 'Simulated Direct Pay'); ?></td>
                            <td><?php echo htmlspecialchars($dc['created_at']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="no-data">No donor contributions matched the selected filters.</p>
        <?php endif; ?>
    <?php endif; ?>

</div>
</body>
</html>