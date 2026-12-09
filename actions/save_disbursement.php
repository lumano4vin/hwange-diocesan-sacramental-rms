<?php
/**
 * Hwange Diocese Records Management System (RMS)
 * Diocesan Stipends & Reimbursements Action Handler
 *
 * Actions: create | approve | reject | disburse | acknowledge | export_csv
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/disbursements_helper.php';

require_login();
ensure_disbursements_table();

$action = strtolower(trim($_POST['action'] ?? $_GET['action'] ?? ''));
$return_url = 'dashboard/disbursements.php';
if (!empty($_POST['currency']) || !empty($_GET['currency'])) {
    $cur_param = trim($_POST['currency'] ?? $_GET['currency'] ?? 'USD');
    if (in_array($cur_param, ['USD', 'ZiG', 'ZAR'], true)) {
        $return_url .= '?currency=' . urlencode($cur_param);
    }
}

// --- Export Bulk Payout CSV (Admin / Chancellor) ---
if ($action === 'export_csv') {
    require_admin();
    $cur = trim($_GET['currency'] ?? 'USD');
    if (!in_array($cur, ['USD', 'ZiG', 'ZAR'], true)) $cur = 'USD';
    $status_filter = trim($_GET['status'] ?? 'approved');
    if (!in_array($status_filter, ['approved', 'disbursed', 'all'], true)) $status_filter = 'approved';

    $where = "WHERE d.currency = ?";
    $params = [$cur];
    if ($status_filter !== 'all') {
        $where .= " AND d.status = ?";
        $params[] = $status_filter;
    }

    $rows = db_fetchAll("
        SELECT d.*, p.parish_name
        FROM diocesan_disbursements d
        LEFT JOIN parishes p ON d.parish_id = p.parish_id
        $where
        ORDER BY d.disbursement_id DESC
    ", $params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="Hwange_Diocese_Payout_Sheet_' . $cur . '_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Voucher ID', 'Type', 'Category', 'Recipient Name', 'Parish/Mission', 'Currency', 'Amount', 'Payout Method', 'Account / Mobile #', 'Status', 'Reference #', 'Description', 'Date']);
    foreach ($rows as $r) {
        fputcsv($out, [
            'DD-' . str_pad((string)$r['disbursement_id'], 5, '0', STR_PAD_LEFT),
            $r['request_type'],
            $r['category'],
            $r['recipient_name'],
            $r['parish_name'] ?: 'Diocesan Curia',
            $r['currency'],
            number_format((float)$r['amount'], 2, '.', ''),
            $r['payout_method'],
            $r['payout_account'],
            strtoupper($r['status']),
            $r['disbursement_ref'],
            $r['description'],
            $r['created_at']
        ]);
    }
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($return_url);
    exit;
}

$user_id = (int)($_SESSION['user_id'] ?? 0);
$now = date('Y-m-d H:i:s');

function upload_disbursement_file($field_name, $prefix) {
    if (empty($_FILES[$field_name]['name']) || ($_FILES[$field_name]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return '';
    }
    $ext = strtolower(pathinfo($_FILES[$field_name]['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
        return '';
    }
    $dir = dirname(__DIR__) . '/uploads/disbursements';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        return '';
    }
    $fname = $prefix . '_' . time() . '_' . mt_rand(100, 999) . '.' . $ext;
    if (@move_uploaded_file($_FILES[$field_name]['tmp_name'], $dir . '/' . $fname)) {
        return 'uploads/disbursements/' . $fname;
    }
    return '';
}

try {
    if ($action === 'create') {
        if (!can_manage_finances() && !can_edit()) {
            set_flash("Unauthorized: You do not have permission to submit financial claims.", "error");
            redirect($return_url);
            exit;
        }

        $request_type = trim($_POST['request_type'] ?? 'reimbursement');
        if (!in_array($request_type, ['reimbursement', 'clergy_stipend', 'mass_stipend', 'mission_subsidy'], true)) {
            $request_type = 'reimbursement';
        }
        $category = trim($_POST['category'] ?? 'General');
        $amount = (float)($_POST['amount'] ?? 0);
        $currency = trim($_POST['currency'] ?? 'USD');
        if (!in_array($currency, ['USD', 'ZiG', 'ZAR'], true)) $currency = 'USD';
        $payout_method = trim($_POST['payout_method'] ?? 'Bank Transfer');
        $payout_account = trim($_POST['payout_account'] ?? '');
        $description = trim($_POST['description'] ?? '');

        if ($amount <= 0) {
            set_flash("Amount must be greater than zero.", "error");
            redirect($return_url);
            exit;
        }

        // Determine recipient & parish
        $recipient_user_id = !empty($_POST['recipient_user_id']) ? (int)$_POST['recipient_user_id'] : $user_id;
        $recipient_name = trim($_POST['recipient_name'] ?? '');
        if ($recipient_user_id > 0 && $recipient_name === '') {
            $u = db_fetch("SELECT full_name FROM users WHERE user_id = ?", [$recipient_user_id]);
            $recipient_name = $u['full_name'] ?? ($_SESSION['full_name'] ?? 'Clergy / Staff');
        }
        if ($recipient_name === '') {
            $recipient_name = $_SESSION['full_name'] ?? 'Clergy / Staff';
        }

        $parish_id = is_admin()
            ? (!empty($_POST['parish_id']) ? (int)$_POST['parish_id'] : null)
            : (!empty($_SESSION['parish_id']) ? (int)$_SESSION['parish_id'] : null);

        $receipt_path = upload_disbursement_file('receipt_proof', 'claim_u' . $user_id);

        // If Admin/Chancellor initiates a top-down stipend or subsidy, auto-approve it so Bursar can disburse right away
        $initial_status = (is_admin() && !empty($_POST['auto_approve'])) ? 'approved' : 'pending';
        $approved_by = ($initial_status === 'approved') ? $user_id : null;
        $approved_at = ($initial_status === 'approved') ? $now : null;

        db_query("
            INSERT INTO diocesan_disbursements
                (request_type, category, recipient_user_id, recipient_name, parish_id, amount, currency, payout_method, payout_account, description, receipt_proof_path, status, submitted_by, approved_by, approved_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ", [
            $request_type, $category, $recipient_user_id, $recipient_name, $parish_id,
            $amount, $currency, $payout_method, $payout_account, $description, $receipt_path,
            $initial_status, $user_id, $approved_by, $approved_at
        ]);
        $new_id = (int)$pdo->lastInsertId();

        log_audit($user_id, 'CREATE', 'diocesan_disbursements', $new_id, "Submitted {$request_type} ({$category}) of {$currency} " . number_format($amount, 2) . " for {$recipient_name}");
        set_flash("Request #DD-" . str_pad((string)$new_id, 5, '0', STR_PAD_LEFT) . " submitted successfully.", "success");

    } elseif ($action === 'approve') {
        require_admin();
        $id = (int)($_POST['disbursement_id'] ?? 0);
        db_query("UPDATE diocesan_disbursements SET status = 'approved', approved_by = ?, approved_at = ?, rejection_reason = '' WHERE disbursement_id = ? AND status = 'pending'", [$user_id, $now, $id]);
        log_audit($user_id, 'APPROVE', 'diocesan_disbursements', $id, "Approved disbursement #DD-" . str_pad((string)$id, 5, '0', STR_PAD_LEFT));
        set_flash("Disbursement #DD-" . str_pad((string)$id, 5, '0', STR_PAD_LEFT) . " approved and queued for payout.", "success");

    } elseif ($action === 'reject') {
        require_admin();
        $id = (int)($_POST['disbursement_id'] ?? 0);
        $reason = trim($_POST['rejection_reason'] ?? 'Declined by Chancery.');
        db_query("UPDATE diocesan_disbursements SET status = 'rejected', approved_by = ?, approved_at = ?, rejection_reason = ? WHERE disbursement_id = ? AND status IN ('pending', 'approved')", [$user_id, $now, $reason, $id]);
        log_audit($user_id, 'REJECT', 'diocesan_disbursements', $id, "Rejected disbursement #DD-" . str_pad((string)$id, 5, '0', STR_PAD_LEFT) . ": {$reason}");
        set_flash("Disbursement request declined.", "success");

    } elseif ($action === 'disburse') {
        require_admin();
        $id = (int)($_POST['disbursement_id'] ?? 0);
        $ref = trim($_POST['disbursement_ref'] ?? '');
        $method = trim($_POST['payout_method'] ?? '');
        $proof_path = upload_disbursement_file('disbursement_proof', 'payout_' . $id);

        $row = db_fetch("SELECT * FROM diocesan_disbursements WHERE disbursement_id = ?", [$id]);
        if (!$row) {
            throw new Exception("Disbursement record not found.");
        }
        if ($method === '') $method = $row['payout_method'];
        if ($proof_path === '') $proof_path = $row['disbursement_proof_path'] ?? '';

        db_query("
            UPDATE diocesan_disbursements
            SET status = 'disbursed', payout_method = ?, disbursed_by = ?, disbursed_at = ?, disbursement_ref = ?, disbursement_proof_path = ?
            WHERE disbursement_id = ?
        ", [$method, $user_id, $now, $ref, $proof_path, $id]);

        log_audit($user_id, 'DISBURSE', 'diocesan_disbursements', $id, "Disbursed {$row['currency']} " . number_format((float)$row['amount'], 2) . " to {$row['recipient_name']} via {$method} (Ref: {$ref})");
        set_flash("Marked #DD-" . str_pad((string)$id, 5, '0', STR_PAD_LEFT) . " as Disbursed! Awaiting recipient confirmation.", "success");

    } elseif ($action === 'acknowledge') {
        $id = (int)($_POST['disbursement_id'] ?? 0);
        $row = db_fetch("SELECT * FROM diocesan_disbursements WHERE disbursement_id = ?", [$id]);
        if (!$row) {
            throw new Exception("Disbursement record not found.");
        }
        $is_recipient = ((int)$row['recipient_user_id'] === $user_id)
            || (!empty($row['parish_id']) && (int)$row['parish_id'] === (int)($_SESSION['parish_id'] ?? 0));
        if (!is_admin() && !$is_recipient) {
            throw new Exception("Only the recipient or their parish can confirm receipt of these funds.");
        }

        $ledger_id = $row['auto_posted_ledger_id'] ?? null;

        // If this is a Mission Subsidy to a Parish, auto-post to Income Line 1 ('Diocese') in the parish Daily Ledger!
        if (($row['request_type'] ?? '') === 'mission_subsidy' && !empty($row['parish_id']) && empty($ledger_id)) {
            $ref_num = $row['disbursement_ref'] ?: ('DD-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT));
            $acct_type = (stripos($row['payout_method'], 'Cash') !== false) ? 'cash_at_hand' : 'cash_in_bank';
            $desc = 'Diocesan Subsidy: ' . ($row['description'] ?: $row['category']);
            db_query("
                INSERT INTO parish_daily_ledger (parish_id, entry_date, entry_type, category_code, category_name, description, amount, currency, account_type, payment_method, reference_number, recorded_by)
                VALUES (?, ?, 'income', 'inc_1', 'Diocese', ?, ?, ?, ?, ?, ?, ?)
            ", [
                (int)$row['parish_id'], date('Y-m-d'), $desc, (float)$row['amount'],
                $row['currency'] ?: 'USD', $acct_type, $row['payout_method'] ?: 'Bank Transfer',
                $ref_num, $user_id
            ]);
            $ledger_id = (int)$pdo->lastInsertId();
        }

        db_query("
            UPDATE diocesan_disbursements
            SET status = 'acknowledged', acknowledged_by = ?, acknowledged_at = ?, auto_posted_ledger_id = ?
            WHERE disbursement_id = ?
        ", [$user_id, $now, $ledger_id, $id]);

        log_audit($user_id, 'ACKNOWLEDGE', 'diocesan_disbursements', $id, "Confirmed receipt of {$row['currency']} " . number_format((float)$row['amount'], 2));
        $extra = $ledger_id ? " Automatically posted to Parish Daily Ledger (Income Line 1: Diocese)." : "";
        set_flash("Receipt confirmed for #DD-" . str_pad((string)$id, 5, '0', STR_PAD_LEFT) . "!{$extra}", "success");
    }

    if (function_exists('clear_rms_caches')) {
        clear_rms_caches();
    }
} catch (Exception $e) {
    set_flash("Action failed: " . $e->getMessage(), "error");
}

redirect($return_url);
