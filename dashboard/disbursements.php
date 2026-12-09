<?php
/**
 * Hwange Diocese Records Management System (RMS)
 * Diocesan Clergy Stipends, Mission Subsidies & Priest Reimbursements
 *
 * 4-Step Canonical Governance Workflow (Canons 1280-1287):
 * 1. Submitted -> 2. Approved (Chancery) -> 3. Disbursed (Bursar) -> 4. Acknowledged (Recipient)
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/disbursements_helper.php';

require_login();
ensure_disbursements_table();

$is_chancery = is_admin();
$user_id = (int)($_SESSION['user_id'] ?? 0);
$user_parish_id = (int)($_SESSION['parish_id'] ?? 0);

$selected_currency = trim($_GET['currency'] ?? 'USD');
if (!in_array($selected_currency, ['USD', 'ZiG', 'ZAR'], true)) {
    $selected_currency = 'USD';
}
$cur_prefix = ($selected_currency === 'USD') ? '$' : (($selected_currency === 'ZAR') ? 'R ' : 'ZiG ');

$status_filter = trim($_GET['status'] ?? 'all');
$type_filter = trim($_GET['type'] ?? 'all');

// Build scoped query
$where = "WHERE d.currency = ?";
$params = [$selected_currency];

if (!$is_chancery) {
    if ($user_parish_id > 0) {
        $where .= " AND (d.recipient_user_id = ? OR d.submitted_by = ? OR d.parish_id = ?)";
        $params[] = $user_id;
        $params[] = $user_id;
        $params[] = $user_parish_id;
    } else {
        $where .= " AND (d.recipient_user_id = ? OR d.submitted_by = ?)";
        $params[] = $user_id;
        $params[] = $user_id;
    }
}

if ($status_filter !== 'all' && in_array($status_filter, ['pending', 'approved', 'disbursed', 'acknowledged', 'rejected'], true)) {
    $where .= " AND d.status = ?";
    $params[] = $status_filter;
}

if ($type_filter !== 'all' && in_array($type_filter, ['reimbursement', 'clergy_stipend', 'mass_stipend', 'mission_subsidy'], true)) {
    $where .= " AND d.request_type = ?";
    $params[] = $type_filter;
}

$records = db_fetchAll("
    SELECT d.*, p.parish_name,
           u_sub.full_name as submitter_name,
           u_app.full_name as approver_name,
           u_dis.full_name as bursar_name
    FROM diocesan_disbursements d
    LEFT JOIN parishes p ON d.parish_id = p.parish_id
    LEFT JOIN users u_sub ON d.submitted_by = u_sub.user_id
    LEFT JOIN users u_app ON d.approved_by = u_app.user_id
    LEFT JOIN users u_dis ON d.disbursed_by = u_dis.user_id
    $where
    ORDER BY
        CASE d.status WHEN 'pending' THEN 1 WHEN 'approved' THEN 2 WHEN 'disbursed' THEN 3 WHEN 'acknowledged' THEN 4 ELSE 5 END,
        d.disbursement_id DESC
", $params);

// KPI summary (scoped to user/chancery & selected currency)
$kpi_where = "WHERE currency = ?";
$kpi_params = [$selected_currency];
if (!$is_chancery) {
    if ($user_parish_id > 0) {
        $kpi_where .= " AND (recipient_user_id = ? OR submitted_by = ? OR parish_id = ?)";
        $kpi_params[] = $user_id;
        $kpi_params[] = $user_id;
        $kpi_params[] = $user_parish_id;
    } else {
        $kpi_where .= " AND (recipient_user_id = ? OR submitted_by = ?)";
        $kpi_params[] = $user_id;
        $kpi_params[] = $user_id;
    }
}
$kpi_rows = db_fetchAll("SELECT status, COUNT(*) as cnt, SUM(amount) as total FROM diocesan_disbursements $kpi_where GROUP BY status", $kpi_params);
$kpis = [
    'pending' => ['cnt' => 0, 'total' => 0.0],
    'approved' => ['cnt' => 0, 'total' => 0.0],
    'disbursed' => ['cnt' => 0, 'total' => 0.0],
    'acknowledged' => ['cnt' => 0, 'total' => 0.0],
];
foreach ($kpi_rows as $kr) {
    $st = $kr['status'] ?? '';
    if (isset($kpis[$st])) {
        $kpis[$st]['cnt'] = (int)$kr['cnt'];
        $kpis[$st]['total'] = (float)$kr['total'];
    }
}

$clergy_list = $is_chancery ? db_fetchAll("SELECT user_id, full_name, role, parish_id FROM users WHERE role IN ('priest', 'deacon', 'admin', 'chancellor', 'secretary', 'treasurer', 'bookkeeper') ORDER BY full_name ASC") : [];
$parishes = db_fetchAll("SELECT parish_id, parish_name FROM parishes ORDER BY parish_name ASC");

$type_labels = [
    'reimbursement'   => 'Reimbursement Claim',
    'clergy_stipend'  => 'Clergy Stipend / Allowance',
    'mass_stipend'    => 'Mass Stipend Distribution',
    'mission_subsidy' => 'Mission Subsidy / Grant'
];

$header_title = "Diocesan Stipends & Reimbursements";
$header_subtitle = "Clergy allowances, priest reimbursements, and mission subsidies with 4-step Chancery approval & voucher tracking.";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stipends &amp; Reimbursements - Hwange Diocese RMS</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=1.6">
    <link rel="stylesheet" href="../assets/css/responsive.css?v=1.1">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Outfit:wght@500;700;800&display=swap" rel="stylesheet">
    <script type="module" src="https://unpkg.com/ionicons@7.1.0/dist/ionicons/ionicons.esm.js"></script>
    <style>
        .stats-grid-4 { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; margin-bottom: 1.5rem; }
        .card-stat { background: var(--card-bg); border-radius: 16px; padding: 1.2rem 1.4rem; border: 1px solid rgba(255,255,255,0.06); }
        .card-stat .label { font-size: 0.7rem; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-muted); font-weight: 700; }
        .card-stat .val { font-size: 1.55rem; font-family: 'Outfit', sans-serif; font-weight: 800; margin: 5px 0 2px 0; }
        .card-stat .sub { font-size: 0.72rem; color: var(--text-muted); }

        .table-card { background: var(--card-bg); border-radius: 18px; padding: 1.35rem; border: 1px solid rgba(255,255,255,0.06); }
        .disb-table { width: 100%; border-collapse: collapse; font-size: 0.82rem; }
        .disb-table th { text-align: left; padding: 11px 12px; font-size: 0.68rem; text-transform: uppercase; color: var(--text-muted); border-bottom: 1px solid rgba(255,255,255,0.08); }
        .disb-table td { padding: 12px; border-bottom: 1px solid rgba(255,255,255,0.05); vertical-align: middle; }

        .pill { display: inline-flex; align-items: center; gap: 4px; padding: 3px 9px; border-radius: 999px; font-size: 0.68rem; font-weight: 800; text-transform: uppercase; }
        .pill-pending      { background: rgba(245, 158, 11, 0.16); color: #fbbf24; border: 1px solid rgba(245, 158, 11, 0.35); }
        .pill-approved     { background: rgba(56, 189, 248, 0.16); color: #38bdf8; border: 1px solid rgba(56, 189, 248, 0.35); }
        .pill-disbursed    { background: rgba(139, 92, 246, 0.18); color: #c4b5fd; border: 1px solid rgba(139, 92, 246, 0.35); }
        .pill-acknowledged { background: rgba(16, 185, 129, 0.16); color: #34d399; border: 1px solid rgba(16, 185, 129, 0.35); }
        .pill-rejected     { background: rgba(239, 68, 68, 0.16); color: #f87171; border: 1px solid rgba(239, 68, 68, 0.35); }

        .modal-bg { display: none; position: fixed; inset: 0; background: rgba(2, 6, 23, 0.78); backdrop-filter: blur(6px); z-index: 9999; align-items: center; justify-content: center; padding: 1rem; }
        .modal-bg.open { display: flex; }
        .modal-box { background: #0f172a; border: 1px solid rgba(255,255,255,0.14); border-radius: 16px; max-width: 560px; width: 100%; max-height: 92vh; overflow-y: auto; padding: 1.5rem; box-shadow: 0 25px 60px rgba(0,0,0,0.65); }
        .modal-box label { display: block; font-size: 0.72rem; color: #94a3b8; font-weight: 700; margin-bottom: 4px; text-transform: uppercase; }
        .modal-box input, .modal-box select, .modal-box textarea { width: 100%; padding: 0.58rem 0.75rem; border-radius: 8px; background: #1e293b; border: 1px solid rgba(255,255,255,0.12); color: #f8fafc; font-size: 0.85rem; margin-bottom: 0.85rem; }
    </style>
</head>
<body class="dashboard-body">
    <div class="dashboard-layout" id="app-layout">
        <?php include '../includes/sidebar.php'; ?>

        <main class="main-content">
            <?php
            ob_start();
            ?>
            <div class="header-actions" style="display:flex; gap:8px; flex-wrap:wrap;">
                <?php if ($is_chancery): ?>
                    <a href="../actions/save_disbursement.php?action=export_csv&currency=<?php echo urlencode($selected_currency); ?>&status=approved" class="btn btn-secondary" style="font-size:0.8rem; display:inline-flex; align-items:center; gap:6px;">
                        <ion-icon name="download-outline"></ion-icon> Export Payout CSV
                    </a>
                    <button onclick="openCreateModal('clergy_stipend')" class="btn btn-primary" style="background: #10b981; border:none; font-size:0.8rem; font-weight:800; display:inline-flex; align-items:center; gap:6px;">
                        <ion-icon name="send-outline"></ion-icon> Issue Stipend / Subsidy
                    </button>
                <?php endif; ?>
                <?php if (can_manage_finances() || can_edit()): ?>
                    <button onclick="openCreateModal('reimbursement')" class="btn btn-primary" style="font-size:0.8rem; font-weight:800; display:inline-flex; align-items:center; gap:6px;">
                        <ion-icon name="add-circle-outline"></ion-icon> Submit Reimbursement Claim
                    </button>
                <?php endif; ?>
            </div>
            <?php
            $additional_header_actions = ob_get_clean();
            include '../includes/header.php';
            ?>

            <div class="content-body" style="padding: 1rem 0;">
                <?php display_flash(); ?>

                <!-- Currency & Filter Bar -->
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:1.25rem; padding:0.75rem 1rem; background:rgba(15,23,42,0.55); border:1px solid rgba(255,255,255,0.08); border-radius:12px;">
                    <div style="display:flex; gap:8px; align-items:center;">
                        <span style="font-size:0.72rem; color:var(--text-muted); font-weight:700;">CURRENCY:</span>
                        <?php foreach (['USD', 'ZiG', 'ZAR'] as $cur_opt): ?>
                            <a href="disbursements.php?currency=<?php echo urlencode($cur_opt); ?>&status=<?php echo urlencode($status_filter); ?>&type=<?php echo urlencode($type_filter); ?>"
                               style="text-decoration:none; padding:4px 12px; border-radius:8px; font-size:0.76rem; font-weight:700; border:1px solid <?php echo $selected_currency === $cur_opt ? 'var(--accent)' : 'rgba(255,255,255,0.12)'; ?>; background:<?php echo $selected_currency === $cur_opt ? 'rgba(56,189,248,0.18)' : 'transparent'; ?>; color:<?php echo $selected_currency === $cur_opt ? '#fff' : '#94a3b8'; ?>;">
                                <?php echo $cur_opt; ?>
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <form method="GET" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                        <input type="hidden" name="currency" value="<?php echo h($selected_currency); ?>">
                        <select name="status" onchange="this.form.submit()" class="input-field" style="padding:5px 10px; font-size:0.78rem; width:auto;">
                            <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                            <option value="pending" <?php echo $status_filter === 'pending' ? 'selected' : ''; ?>>Pending Approval</option>
                            <option value="approved" <?php echo $status_filter === 'approved' ? 'selected' : ''; ?>>Approved (Ready for Payout)</option>
                            <option value="disbursed" <?php echo $status_filter === 'disbursed' ? 'selected' : ''; ?>>Disbursed (Awaiting Receipt)</option>
                            <option value="acknowledged" <?php echo $status_filter === 'acknowledged' ? 'selected' : ''; ?>>Confirmed Received</option>
                            <option value="rejected" <?php echo $status_filter === 'rejected' ? 'selected' : ''; ?>>Declined</option>
                        </select>
                        <select name="type" onchange="this.form.submit()" class="input-field" style="padding:5px 10px; font-size:0.78rem; width:auto;">
                            <option value="all" <?php echo $type_filter === 'all' ? 'selected' : ''; ?>>All Types</option>
                            <?php foreach ($type_labels as $tk => $tl): ?>
                                <option value="<?php echo $tk; ?>" <?php echo $type_filter === $tk ? 'selected' : ''; ?>><?php echo h($tl); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>

                <!-- 4-Step KPI Strip -->
                <div class="stats-grid-4">
                    <div class="card-stat">
                        <span class="label">1. Pending Approval (<?php echo h($selected_currency); ?>)</span>
                        <div class="val" style="color: #fbbf24;"><?php echo $cur_prefix . number_format($kpis['pending']['total'], 2); ?></div>
                        <span class="sub"><?php echo $kpis['pending']['cnt']; ?> claim(s) awaiting Chancery</span>
                    </div>
                    <div class="card-stat">
                        <span class="label">2. Approved for Payout</span>
                        <div class="val" style="color: #38bdf8;"><?php echo $cur_prefix . number_format($kpis['approved']['total'], 2); ?></div>
                        <span class="sub"><?php echo $kpis['approved']['cnt']; ?> ready for Bursar transfer</span>
                    </div>
                    <div class="card-stat">
                        <span class="label">3. Disbursed (In Transit)</span>
                        <div class="val" style="color: #c4b5fd;"><?php echo $cur_prefix . number_format($kpis['disbursed']['total'], 2); ?></div>
                        <span class="sub"><?php echo $kpis['disbursed']['cnt']; ?> awaiting recipient sign-off</span>
                    </div>
                    <div class="card-stat">
                        <span class="label">4. Confirmed Received</span>
                        <div class="val" style="color: #34d399;"><?php echo $cur_prefix . number_format($kpis['acknowledged']['total'], 2); ?></div>
                        <span class="sub"><?php echo $kpis['acknowledged']['cnt']; ?> completed &amp; vouched</span>
                    </div>
                </div>

                <!-- Disbursements Register Table -->
                <div class="table-card">
                    <?php if (empty($records)): ?>
                        <div style="text-align:center; padding:3rem 1rem; color:var(--text-muted);">
                            <ion-icon name="wallet-outline" style="font-size:3rem; opacity:0.35; margin-bottom:8px;"></ion-icon>
                            <h4 style="color:#fff; margin:0 0 6px 0;">No <?php echo h($selected_currency); ?> stipends or reimbursement claims yet</h4>
                            <p style="font-size:0.82rem; max-width:460px; margin:0 auto;">
                                Priests and parishes can submit reimbursement claims with receipts, and the Chancery can issue monthly clergy stipends or mission subsidies with full voucher tracking.
                            </p>
                        </div>
                    <?php else: ?>
                        <div style="overflow-x:auto;">
                            <table class="disb-table">
                                <thead>
                                    <tr>
                                        <th>Voucher #</th>
                                        <th>Recipient &amp; Parish</th>
                                        <th>Type &amp; Purpose</th>
                                        <th>Payout Channel</th>
                                        <th>Amount</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($records as $r):
                                        $vid = 'DD-' . str_pad((string)$r['disbursement_id'], 5, '0', STR_PAD_LEFT);
                                        $st = $r['status'];
                                        $can_ack = ($st === 'disbursed') && (
                                            $is_chancery
                                            || (int)$r['recipient_user_id'] === $user_id
                                            || ($user_parish_id > 0 && (int)$r['parish_id'] === $user_parish_id)
                                        );
                                    ?>
                                        <tr>
                                            <td style="font-family:monospace; font-weight:700; color:var(--accent); white-space:nowrap;">
                                                <?php echo $vid; ?><br>
                                                <span style="font-family:'Inter'; font-size:0.68rem; color:var(--text-muted);"><?php echo date('d M Y', strtotime($r['created_at'])); ?></span>
                                            </td>
                                            <td>
                                                <div style="font-weight:700; color:#fff;"><?php echo h($r['recipient_name']); ?></div>
                                                <div style="font-size:0.72rem; color:var(--text-muted);"><?php echo h($r['parish_name'] ?: 'Diocesan Curia'); ?></div>
                                            </td>
                                            <td style="max-width:260px;">
                                                <div style="font-weight:700; color:#e2e8f0;"><?php echo h($r['category']); ?></div>
                                                <div style="font-size:0.72rem; color:var(--text-muted);"><?php echo h($type_labels[$r['request_type']] ?? $r['request_type']); ?></div>
                                                <?php if (!empty($r['description'])): ?>
                                                    <div style="font-size:0.72rem; color:#cbd5e1; margin-top:2px;"><?php echo h($r['description']); ?></div>
                                                <?php endif; ?>
                                                <?php if (!empty($r['receipt_proof_path'])): ?>
                                                    <a href="../<?php echo h($r['receipt_proof_path']); ?>" target="_blank" style="font-size:0.7rem; color:#38bdf8; font-weight:700;">View Claim Receipt ↗</a>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div style="font-weight:600; color:#e2e8f0;"><?php echo h($r['payout_method']); ?></div>
                                                <?php if (!empty($r['payout_account'])): ?>
                                                    <div style="font-size:0.72rem; color:var(--text-muted); font-family:monospace;"><?php echo h($r['payout_account']); ?></div>
                                                <?php endif; ?>
                                                <?php if (!empty($r['disbursement_ref'])): ?>
                                                    <div style="font-size:0.7rem; color:#34d399; font-weight:700;">Ref: <?php echo h($r['disbursement_ref']); ?></div>
                                                <?php endif; ?>
                                                <?php if (!empty($r['disbursement_proof_path'])): ?>
                                                    <a href="../<?php echo h($r['disbursement_proof_path']); ?>" target="_blank" style="font-size:0.7rem; color:#c4b5fd; font-weight:700;">Proof of Transfer ↗</a>
                                                <?php endif; ?>
                                            </td>
                                            <td style="font-weight:800; font-size:0.95rem; color:#fff; white-space:nowrap;">
                                                <?php echo h($r['currency']) . ' ' . number_format((float)$r['amount'], 2); ?>
                                            </td>
                                            <td>
                                                <span class="pill pill-<?php echo h($st); ?>"><?php echo h($st); ?></span>
                                                <?php if ($st === 'rejected' && !empty($r['rejection_reason'])): ?>
                                                    <div style="font-size:0.68rem; color:#fca5a5; margin-top:3px;"><?php echo h($r['rejection_reason']); ?></div>
                                                <?php endif; ?>
                                                <?php if (!empty($r['auto_posted_ledger_id'])): ?>
                                                    <div style="font-size:0.66rem; color:#34d399; margin-top:3px;">✓ Posted to Parish Ledger</div>
                                                <?php endif; ?>
                                            </td>
                                            <td style="white-space:nowrap;">
                                                <div style="display:inline-flex; gap:6px; align-items:center; flex-wrap:wrap;">
                                                    <?php if ($is_chancery && $st === 'pending'): ?>
                                                        <form action="../actions/save_disbursement.php" method="POST" style="display:inline;">
                                                            <input type="hidden" name="action" value="approve">
                                                            <input type="hidden" name="disbursement_id" value="<?php echo (int)$r['disbursement_id']; ?>">
                                                            <input type="hidden" name="currency" value="<?php echo h($selected_currency); ?>">
                                                            <button type="submit" class="btn btn-secondary" style="padding:4px 9px; font-size:0.72rem; color:#34d399;">Approve</button>
                                                        </form>
                                                        <button onclick="openRejectModal(<?php echo (int)$r['disbursement_id']; ?>)" class="btn btn-secondary" style="padding:4px 9px; font-size:0.72rem; color:#f87171;">Decline</button>
                                                    <?php endif; ?>

                                                    <?php if ($is_chancery && $st === 'approved'): ?>
                                                        <button onclick='openDisburseModal(<?php echo json_encode($r); ?>)' class="btn btn-primary" style="padding:4px 10px; font-size:0.72rem; background:#8b5cf6; border:none;">
                                                            Mark Disbursed
                                                        </button>
                                                    <?php endif; ?>

                                                    <?php if ($can_ack): ?>
                                                        <form action="../actions/save_disbursement.php" method="POST" onsubmit="return confirm('Confirm that you have received these funds?');" style="display:inline;">
                                                            <input type="hidden" name="action" value="acknowledge">
                                                            <input type="hidden" name="disbursement_id" value="<?php echo (int)$r['disbursement_id']; ?>">
                                                            <input type="hidden" name="currency" value="<?php echo h($selected_currency); ?>">
                                                            <button type="submit" class="btn btn-primary" style="padding:4px 10px; font-size:0.72rem; background:#10b981; border:none; font-weight:800;">
                                                                Confirm Received ✓
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>

                                                    <?php if (in_array($st, ['disbursed', 'acknowledged'], true)): ?>
                                                        <a href="print_receipt.php?source=disbursement&id=<?php echo (int)$r['disbursement_id']; ?>" target="_blank" class="btn btn-secondary" style="padding:4px 8px; font-size:0.72rem; color:#38bdf8;" title="Print Official Diocesan Payment Voucher">
                                                            <ion-icon name="print-outline"></ion-icon> Voucher
                                                        </a>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php include '../includes/privacy_footer.php'; ?>
        </main>
    </div>

    <!-- Modal 1: Submit Reimbursement Claim / Issue Stipend -->
    <div class="modal-bg" id="createModal">
        <div class="modal-box">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                <h3 id="createModalTitle" style="margin:0; font-family:'Outfit'; color:#fff;">Submit Reimbursement Claim</h3>
                <button type="button" onclick="closeModal('createModal')" style="background:none; border:none; color:#94a3b8; font-size:1.5rem; cursor:pointer;">&times;</button>
            </div>
            <form action="../actions/save_disbursement.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="create">
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                    <div>
                        <label>Disbursement Type</label>
                        <select name="request_type" id="f_request_type">
                            <option value="reimbursement">Priest / Parish Reimbursement</option>
                            <?php if ($is_chancery): ?>
                                <option value="clergy_stipend">Clergy Stipend / Allowance</option>
                                <option value="mass_stipend">Mass Stipend Distribution</option>
                                <option value="mission_subsidy">Mission Subsidy / Grant (Auto-posts to Parish Ledger)</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div>
                        <label>Category</label>
                        <select name="category" id="f_category">
                            <option value="Fuel & Travel">Fuel &amp; Travel</option>
                            <option value="Medical & Health">Medical &amp; Health</option>
                            <option value="Vehicle Service / Repair">Vehicle Service / Repair</option>
                            <option value="Pastoral / Retreat Expenses">Pastoral / Retreat Expenses</option>
                            <option value="Monthly Priest Stipend">Monthly Priest Stipend</option>
                            <option value="Mass Stipend Distribution">Mass Stipend Distribution</option>
                            <option value="Mission Subsidy / Support">Mission Subsidy / Support</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                </div>

                <?php if ($is_chancery): ?>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                    <div>
                        <label>Recipient Clergy / Staff</label>
                        <select name="recipient_user_id" id="f_recipient_user" onchange="syncRecipientName()">
                            <option value="">-- Enter Name Below --</option>
                            <?php foreach ($clergy_list as $cl): ?>
                                <option value="<?php echo (int)$cl['user_id']; ?>" data-name="<?php echo h($cl['full_name']); ?>" data-parish="<?php echo (int)($cl['parish_id'] ?? 0); ?>">
                                    <?php echo h($cl['full_name']); ?> (<?php echo h($cl['role']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Parish / Mission (Optional)</label>
                        <select name="parish_id" id="f_parish_id">
                            <option value="">Diocesan Curia / Personal</option>
                            <?php foreach ($parishes as $p): ?>
                                <option value="<?php echo (int)$p['parish_id']; ?>"><?php echo h($p['parish_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <?php endif; ?>

                <label>Recipient Full Name</label>
                <input type="text" name="recipient_name" id="f_recipient_name" value="<?php echo h($_SESSION['full_name'] ?? ''); ?>" required>

                <div style="display:grid; grid-template-columns:2fr 1fr; gap:10px;">
                    <div>
                        <label>Amount *</label>
                        <input type="number" step="0.01" min="0.01" name="amount" required placeholder="0.00">
                    </div>
                    <div>
                        <label>Currency</label>
                        <select name="currency">
                            <option value="USD" <?php echo $selected_currency === 'USD' ? 'selected' : ''; ?>>USD ($)</option>
                            <option value="ZiG" <?php echo $selected_currency === 'ZiG' ? 'selected' : ''; ?>>ZiG</option>
                            <option value="ZAR" <?php echo $selected_currency === 'ZAR' ? 'selected' : ''; ?>>ZAR (R)</option>
                        </select>
                    </div>
                </div>

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                    <div>
                        <label>Preferred Payout Method</label>
                        <select name="payout_method">
                            <option value="Bank Transfer">Bank Transfer</option>
                            <option value="EcoCash / Mobile">EcoCash / Mobile</option>
                            <option value="InnBucks">InnBucks</option>
                            <option value="ZIPIT / RTGS">ZIPIT / RTGS</option>
                            <option value="Cash at Chancery">Cash at Chancery</option>
                        </select>
                    </div>
                    <div>
                        <label>Bank Account / EcoCash / InnBucks #</label>
                        <input type="text" name="payout_account" placeholder="e.g. 0772... or CBZ Acc #">
                    </div>
                </div>

                <label>Description / Justification *</label>
                <textarea name="description" rows="2" required placeholder="Brief purpose, travel dates, or stipend period..."></textarea>

                <label>Attach Supporting Receipt / Invoice (Optional PDF or Photo)</label>
                <input type="file" name="receipt_proof" accept=".pdf,.jpg,.jpeg,.png,.webp">

                <?php if ($is_chancery): ?>
                    <div style="display:flex; align-items:center; gap:8px; margin-bottom:1rem;">
                        <input type="checkbox" name="auto_approve" id="f_auto_approve" value="1" checked style="width:16px; height:16px; margin:0;">
                        <label for="f_auto_approve" style="margin:0; text-transform:none; color:#34d399; font-size:0.8rem;">Auto-Approve immediately (Chancery-initiated)</label>
                    </div>
                <?php endif; ?>

                <div style="display:flex; justify-content:flex-end; gap:8px;">
                    <button type="button" onclick="closeModal('createModal')" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary" style="font-weight:800;">Submit Request</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal 2: Mark Disbursed (Bursar / Admin) -->
    <div class="modal-bg" id="disburseModal">
        <div class="modal-box">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                <h3 style="margin:0; font-family:'Outfit'; color:#c4b5fd;">Record Chancery Payout</h3>
                <button type="button" onclick="closeModal('disburseModal')" style="background:none; border:none; color:#94a3b8; font-size:1.5rem; cursor:pointer;">&times;</button>
            </div>
            <p id="disbSummary" style="font-size:0.84rem; color:#cbd5e1; margin:0 0 1rem 0;"></p>
            <form action="../actions/save_disbursement.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="disburse">
                <input type="hidden" name="disbursement_id" id="d_id">
                <input type="hidden" name="currency" value="<?php echo h($selected_currency); ?>">

                <label>Payout Method Used</label>
                <select name="payout_method" id="d_method">
                    <option value="Bank Transfer">Bank Transfer</option>
                    <option value="EcoCash / Mobile">EcoCash / Mobile</option>
                    <option value="InnBucks">InnBucks</option>
                    <option value="ZIPIT / RTGS">ZIPIT / RTGS</option>
                    <option value="Cash at Chancery">Cash at Chancery</option>
                </select>

                <label>Transaction / EcoCash / Voucher Reference # *</label>
                <input type="text" name="disbursement_ref" required placeholder="e.g. MP261209.1234 or CBZ-99412">

                <label>Upload Proof of Transfer / Slip (Optional)</label>
                <input type="file" name="disbursement_proof" accept=".pdf,.jpg,.jpeg,.png,.webp">

                <div style="display:flex; justify-content:flex-end; gap:8px;">
                    <button type="button" onclick="closeModal('disburseModal')" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary" style="background:#8b5cf6; border:none; font-weight:800;">Confirm Payout Disbursed</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal 3: Reject Claim -->
    <div class="modal-bg" id="rejectModal">
        <div class="modal-box" style="max-width:420px;">
            <h3 style="margin:0 0 0.75rem 0; font-family:'Outfit'; color:#f87171;">Decline Request</h3>
            <form action="../actions/save_disbursement.php" method="POST">
                <input type="hidden" name="action" value="reject">
                <input type="hidden" name="disbursement_id" id="rej_id">
                <input type="hidden" name="currency" value="<?php echo h($selected_currency); ?>">
                <label>Reason for Declining</label>
                <textarea name="rejection_reason" rows="3" required placeholder="Explain missing receipt or reason..."></textarea>
                <div style="display:flex; justify-content:flex-end; gap:8px;">
                    <button type="button" onclick="closeModal('rejectModal')" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary" style="background:#ef4444; border:none;">Decline</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openCreateModal(defaultType) {
            const typeSel = document.getElementById('f_request_type');
            if (typeSel) typeSel.value = defaultType;
            document.getElementById('createModalTitle').textContent = defaultType === 'reimbursement'
                ? 'Submit Reimbursement Claim'
                : 'Issue Diocesan Stipend / Mission Subsidy';
            document.getElementById('createModal').classList.add('open');
        }
        function openDisburseModal(row) {
            document.getElementById('d_id').value = row.disbursement_id;
            document.getElementById('d_method').value = row.payout_method || 'Bank Transfer';
            document.getElementById('disbSummary').innerHTML =
                `Disbursing <b>${row.currency} ${parseFloat(row.amount).toFixed(2)}</b> to <b>${row.recipient_name}</b>` +
                (row.payout_account ? ` (Account/Mobile: <code>${row.payout_account}</code>)` : '');
            document.getElementById('disburseModal').classList.add('open');
        }
        function openRejectModal(id) {
            document.getElementById('rej_id').value = id;
            document.getElementById('rejectModal').classList.add('open');
        }
        function closeModal(id) {
            document.getElementById(id).classList.remove('open');
        }
        function syncRecipientName() {
            const sel = document.getElementById('f_recipient_user');
            const opt = sel.options[sel.selectedIndex];
            if (opt && opt.dataset.name) {
                document.getElementById('f_recipient_name').value = opt.dataset.name;
            }
            if (opt && opt.dataset.parish && document.getElementById('f_parish_id')) {
                document.getElementById('f_parish_id').value = opt.dataset.parish > 0 ? opt.dataset.parish : '';
            }
        }
    </script>
    <script src="../assets/js/main.js?v=1.6.2"></script>
</body>
</html>
