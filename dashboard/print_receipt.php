<?php
/**
 * Hwange Diocese Records Management System (RMS)
 * Official Printable Parish Receipt / Payment Voucher / Mass Stipend Receipt
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';

require_login();

$source = strtolower(trim($_GET['source'] ?? 'ledger'));
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    die('Invalid receipt/voucher ID.');
}

$doc_title = 'OFFICIAL PARISH RECEIPT';
$accent_color = '#059669';
$ref_no = '';
$date_val = date('Y-m-d');
$currency = 'USD';
$amount = 0.0;
$payment_method = 'Cash';
$account_label = 'Cash at Hand';
$category_label = '';
$description = '';
$party_label = 'Received From';
$party_name = '';
$outstation_name = '';
$recorded_by_name = '';
$parish_name = '';
$parish_location = '';
$extra_meta = [];

if ($source === 'disbursement') {
    require_once __DIR__ . '/../includes/disbursements_helper.php';
    ensure_disbursements_table();

    $row = db_fetch("
        SELECT d.*, p.parish_name, p.location as parish_location,
               u_app.full_name as approver_name, u_dis.full_name as bursar_name, u_ack.full_name as ack_name
        FROM diocesan_disbursements d
        LEFT JOIN parishes p ON d.parish_id = p.parish_id
        LEFT JOIN users u_app ON d.approved_by = u_app.user_id
        LEFT JOIN users u_dis ON d.disbursed_by = u_dis.user_id
        LEFT JOIN users u_ack ON d.acknowledged_by = u_ack.user_id
        WHERE d.disbursement_id = ?
    ", [$id]);

    if (!$row) {
        die('Disbursement voucher not found.');
    }
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $pid = (int)($_SESSION['parish_id'] ?? 0);
    if (!is_admin() && (int)$row['recipient_user_id'] !== $uid && (int)$row['submitted_by'] !== $uid && ($pid <= 0 || (int)$row['parish_id'] !== $pid)) {
        http_response_code(403);
        die('Unauthorized: You do not have permission to print this voucher.');
    }

    $doc_title = 'DIOCESAN PAYMENT VOUCHER';
    $accent_color = '#6d28d9';
    $ref_no = 'DD-' . str_pad((string)$row['disbursement_id'], 5, '0', STR_PAD_LEFT);
    $date_val = !empty($row['disbursed_at']) ? $row['disbursed_at'] : ($row['created_at'] ?: date('Y-m-d'));
    $currency = trim((string)($row['currency'] ?? 'USD')) ?: 'USD';
    $amount = (float)($row['amount'] ?? 0);
    $payment_method = $row['payout_method'] ?: 'Bank Transfer';
    $account_label = !empty($row['payout_account']) ? ('Account / Mobile: ' . $row['payout_account']) : 'Diocesan Chancery Treasury';
    $category_label = $row['category'] ?? 'Clergy Disbursement';
    $description = $row['description'] ?? '';
    $party_label = 'Payee / Recipient';
    $party_name = $row['recipient_name'] ?? '';
    $recorded_by_name = $row['bursar_name'] ?: ($row['approver_name'] ?: 'Diocesan Chancery');
    $parish_name = $row['parish_name'] ?: 'Diocesan Chancery Office';
    $parish_location = $row['parish_location'] ?? 'Hwange Diocese';
    if (!empty($row['disbursement_ref'])) $extra_meta['Transaction Reference #'] = $row['disbursement_ref'];
    if (!empty($row['approver_name'])) $extra_meta['Approved By'] = $row['approver_name'];
    if (!empty($row['bursar_name'])) $extra_meta['Disbursed By'] = $row['bursar_name'];
    if (!empty($row['acknowledged_at'])) {
        $extra_meta['Recipient Confirmation'] = 'Confirmed Received by ' . ($row['ack_name'] ?: $party_name) . ' on ' . date('d M Y H:i', strtotime($row['acknowledged_at']));
    }
} elseif ($source === 'intention') {
    $row = db_fetch("
        SELECT m.*, p.parish_name, p.location as parish_location,
               u.full_name as celebrant_name, r.full_name as recorded_by_name
        FROM mass_intentions m
        JOIN parishes p ON m.parish_id = p.parish_id
        LEFT JOIN users u ON m.assigned_priest_id = u.user_id
        LEFT JOIN users r ON m.recorded_by = r.user_id
        WHERE m.intention_id = ?
    ", [$id]);

    if (!$row) {
        die('Mass intention record not found.');
    }
    if (!is_admin() && (int)($_SESSION['parish_id'] ?? 0) !== (int)$row['parish_id']) {
        http_response_code(403);
        die('Unauthorized: You can only print receipts for your own parish.');
    }

    $doc_title = 'MASS INTENTION STIPEND RECEIPT';
    $accent_color = '#b45309';
    $ref_no = 'MI-' . str_pad((string)$row['intention_id'], 5, '0', STR_PAD_LEFT);
    $date_val = $row['requested_date'] ?: date('Y-m-d');
    $currency = trim((string)($row['currency'] ?? 'USD')) ?: 'USD';
    $amount = (float)($row['stipend_amount'] ?? 0);
    $payment_method = !empty($row['payment_method']) ? $row['payment_method'] : 'Cash';
    $account_label = 'Parish Stipend Register';
    $category_label = ucfirst($row['intention_type'] ?? 'Mass Intention');
    $description = $row['intention_text'] ?? '';
    $party_label = 'Donor / Requested By';
    $party_name = $row['donor_name'] ?? 'Parishioner';
    $recorded_by_name = $row['recorded_by_name'] ?? ($_SESSION['full_name'] ?? 'Parish Office');
    $parish_name = $row['parish_name'];
    $parish_location = $row['parish_location'] ?? '';
    if (!empty($row['celebrant_name'])) {
        $extra_meta['Assigned Celebrant'] = $row['celebrant_name'];
    }
    $extra_meta['Status'] = ucfirst($row['status'] ?? 'Pending');
} else {
    $row = db_fetch("
        SELECT l.*, p.parish_name, p.location as parish_location,
               u.full_name as recorded_by_name, o.outstation_name
        FROM parish_daily_ledger l
        JOIN parishes p ON l.parish_id = p.parish_id
        LEFT JOIN users u ON l.recorded_by = u.user_id
        LEFT JOIN parish_outstations o ON l.outstation_id = o.outstation_id
        WHERE l.entry_id = ?
    ", [$id]);

    if (!$row) {
        die('Ledger transaction not found.');
    }
    if (!is_admin() && (int)($_SESSION['parish_id'] ?? 0) !== (int)$row['parish_id']) {
        http_response_code(403);
        die('Unauthorized: You can only print receipts/vouchers for your own parish.');
    }

    $is_income = (($row['entry_type'] ?? 'income') === 'income');
    $doc_title = $is_income ? 'OFFICIAL PARISH RECEIPT' : 'OFFICIAL PAYMENT VOUCHER';
    $accent_color = $is_income ? '#059669' : '#b91c1c';
    $prefix = $is_income ? 'RCP' : 'PV';
    $ref_no = !empty($row['reference_number']) ? $row['reference_number'] : ($prefix . '-' . str_pad((string)$row['entry_id'], 5, '0', STR_PAD_LEFT));
    $date_val = $row['entry_date'] ?: date('Y-m-d');
    $currency = trim((string)($row['currency'] ?? 'USD')) ?: 'USD';
    $amount = (float)($row['amount'] ?? 0);
    $payment_method = $row['payment_method'] ?: 'Cash';
    $account_label = (($row['account_type'] ?? '') === 'cash_in_bank') ? 'Cash in Bank' : 'Cash at Hand';
    $category_label = $row['category_name'] ?? 'General';
    $description = $row['description'] ?? '';
    $party_label = $is_income ? 'Received From / Particulars' : 'Paid To / Particulars';
    $party_name = $row['description'] ?: $category_label;
    $outstation_name = $row['outstation_name'] ?? '';
    $recorded_by_name = $row['recorded_by_name'] ?? ($_SESSION['full_name'] ?? 'Parish Office');
    $parish_name = $row['parish_name'];
    $parish_location = $row['parish_location'] ?? '';
}

$cur_symbol = ($currency === 'USD') ? 'USD $' : (($currency === 'ZAR') ? 'ZAR R' : 'ZiG ');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo h($doc_title . ' - ' . $ref_no); ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@700;900&family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
    <style>
        @page { size: A5 landscape; margin: 10mm; }
        body {
            margin: 0;
            padding: 20px;
            background: #f1f5f9;
            font-family: 'Inter', sans-serif;
            color: #0f172a;
        }
        .toolbar {
            max-width: 740px;
            margin: 0 auto 16px auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .btn {
            padding: 8px 16px;
            border-radius: 8px;
            border: none;
            font-weight: 700;
            font-size: 0.85rem;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .btn-print { background: <?php echo $accent_color; ?>; color: #fff; }
        .btn-back  { background: #e2e8f0; color: #334155; }

        .receipt-card {
            max-width: 740px;
            margin: 0 auto;
            background: #ffffff;
            border: 2px solid #cbd5e1;
            border-top: 8px solid <?php echo $accent_color; ?>;
            border-radius: 12px;
            padding: 28px 34px;
            box-shadow: 0 20px 50px rgba(15, 23, 42, 0.12);
        }
        .receipt-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 2px solid #e2e8f0;
            padding-bottom: 14px;
            margin-bottom: 18px;
        }
        .brand {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .brand img {
            width: 58px;
            height: 58px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid #d4af37;
        }
        .diocese {
            font-family: 'Cinzel', serif;
            font-size: 13px;
            font-weight: 900;
            color: #1e3a8a;
            letter-spacing: 1px;
        }
        .parish {
            font-size: 18px;
            font-weight: 800;
            color: #0f172a;
            margin-top: 2px;
        }
        .loc {
            font-size: 11px;
            color: #64748b;
        }
        .doc-badge {
            text-align: right;
        }
        .doc-title {
            font-size: 14px;
            font-weight: 800;
            color: <?php echo $accent_color; ?>;
            letter-spacing: 0.8px;
        }
        .ref-no {
            font-family: monospace;
            font-size: 14px;
            font-weight: 700;
            color: #334155;
            margin-top: 4px;
        }
        .date-str {
            font-size: 12px;
            color: #64748b;
            margin-top: 2px;
        }

        .amount-banner {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-left: 5px solid <?php echo $accent_color; ?>;
            border-radius: 8px;
            padding: 14px 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 18px;
        }
        .amount-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            color: #64748b;
            letter-spacing: 0.6px;
        }
        .amount-value {
            font-size: 26px;
            font-weight: 800;
            color: <?php echo $accent_color; ?>;
        }

        .details-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 24px;
            font-size: 13px;
        }
        .details-table td {
            padding: 8px 6px;
            border-bottom: 1px dashed #e2e8f0;
            vertical-align: top;
        }
        .details-table td.k {
            width: 32%;
            font-weight: 700;
            color: #475569;
            text-transform: uppercase;
            font-size: 11px;
            letter-spacing: 0.4px;
        }
        .details-table td.v {
            color: #0f172a;
            font-weight: 600;
        }

        .signatures {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 40px;
            margin-top: 32px;
        }
        .sig-line {
            border-top: 1px solid #475569;
            padding-top: 6px;
            font-size: 11px;
            color: #475569;
            font-weight: 700;
            text-align: center;
        }
        .footer-note {
            margin-top: 20px;
            text-align: center;
            font-size: 10px;
            color: #94a3b8;
            border-top: 1px solid #f1f5f9;
            padding-top: 8px;
        }

        @media print {
            body { background: #fff; padding: 0; }
            .no-print { display: none !important; }
            .receipt-card { box-shadow: none; border-width: 1px; border-top-width: 6px; max-width: 100%; }
        }
    </style>
</head>
<body>
    <div class="toolbar no-print">
        <a href="<?php echo $source === 'disbursement' ? 'disbursements.php' : ($source === 'intention' ? 'mass_intentions.php' : 'daily_ledger.php'); ?>" class="btn btn-back">← Back</a>
        <button onclick="window.print()" class="btn btn-print">🖨️ Print Receipt / Voucher</button>
    </div>

    <div class="receipt-card">
        <div class="receipt-header">
            <div class="brand">
                <img src="../assets/img/seal.png" alt="Diocese Seal">
                <div>
                    <div class="diocese"><?php echo h(get_diocese_branding()); ?></div>
                    <div class="parish"><?php echo h($parish_name); ?></div>
                    <?php if ($parish_location): ?>
                        <div class="loc"><?php echo h($parish_location); ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="doc-badge">
                <div class="doc-title"><?php echo h($doc_title); ?></div>
                <div class="ref-no">No: <?php echo h($ref_no); ?></div>
                <div class="date-str">Date: <?php echo date('d M Y', strtotime($date_val)); ?></div>
            </div>
        </div>

        <div class="amount-banner">
            <div>
                <div class="amount-label">Amount (<?php echo h($currency); ?>)</div>
                <div style="font-size: 12px; color: #475569; margin-top: 2px;">
                    <?php echo h($payment_method); ?> • <?php echo h($account_label); ?>
                </div>
            </div>
            <div class="amount-value"><?php echo h($cur_symbol . number_format($amount, 2)); ?></div>
        </div>

        <table class="details-table">
            <tr>
                <td class="k"><?php echo h($party_label); ?></td>
                <td class="v"><?php echo h($party_name); ?></td>
            </tr>
            <tr>
                <td class="k">Category / Purpose</td>
                <td class="v"><?php echo h($category_label); ?></td>
            </tr>
            <?php if ($description && $description !== $party_name): ?>
            <tr>
                <td class="k">Details / Intention</td>
                <td class="v"><?php echo h($description); ?></td>
            </tr>
            <?php endif; ?>
            <?php if ($outstation_name): ?>
            <tr>
                <td class="k">Outstation / Mass Centre</td>
                <td class="v"><?php echo h($outstation_name); ?></td>
            </tr>
            <?php endif; ?>
            <?php foreach ($extra_meta as $mk => $mv): ?>
            <tr>
                <td class="k"><?php echo h($mk); ?></td>
                <td class="v"><?php echo h($mv); ?></td>
            </tr>
            <?php endforeach; ?>
            <tr>
                <td class="k">Recorded By</td>
                <td class="v"><?php echo h($recorded_by_name); ?></td>
            </tr>
        </table>

        <div class="signatures">
            <div>
                <div style="height: 28px;"></div>
                <div class="sig-line">Parish Priest / Treasurer Signature &amp; Stamp</div>
            </div>
            <div>
                <div style="height: 28px;"></div>
                <div class="sig-line"><?php echo ($source === 'ledger' && ($row['entry_type'] ?? '') === 'expenditure') ? 'Payee Signature' : 'Payer / Donor Signature'; ?></div>
            </div>
        </div>

        <div class="footer-note">
            Generated by Hwange Diocesan Sacramental &amp; Financial RMS • Printed <?php echo date('d M Y H:i'); ?>
        </div>
    </div>
</body>
</html>
