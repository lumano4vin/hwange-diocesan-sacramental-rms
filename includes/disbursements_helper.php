<?php
/**
 * Hwange Diocese Records Management System (RMS)
 * Diocesan Stipends, Allowances & Priest Reimbursements Schema Helper
 *
 * Ensures the `diocesan_disbursements` table exists cleanly on both SQLite and MySQL.
 */

function ensure_disbursements_table() {
    global $pdo;
    static $checked = false;
    if ($checked) return;
    $checked = true;

    $driver = $pdo ? $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) : 'sqlite';

    if ($driver === 'mysql') {
        $sql = "CREATE TABLE IF NOT EXISTS diocesan_disbursements (
            disbursement_id INT AUTO_INCREMENT PRIMARY KEY,
            request_type VARCHAR(40) NOT NULL DEFAULT 'reimbursement',
            category VARCHAR(100) NOT NULL,
            recipient_user_id INT DEFAULT NULL,
            recipient_name VARCHAR(150) NOT NULL,
            parish_id INT DEFAULT NULL,
            amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            currency VARCHAR(10) NOT NULL DEFAULT 'USD',
            payout_method VARCHAR(60) NOT NULL DEFAULT 'Bank Transfer',
            payout_account VARCHAR(160) DEFAULT '',
            description TEXT,
            receipt_proof_path VARCHAR(255) DEFAULT '',
            status VARCHAR(30) NOT NULL DEFAULT 'pending',
            submitted_by INT DEFAULT NULL,
            approved_by INT DEFAULT NULL,
            approved_at DATETIME DEFAULT NULL,
            rejection_reason TEXT,
            disbursed_by INT DEFAULT NULL,
            disbursed_at DATETIME DEFAULT NULL,
            disbursement_ref VARCHAR(120) DEFAULT '',
            disbursement_proof_path VARCHAR(255) DEFAULT '',
            acknowledged_by INT DEFAULT NULL,
            acknowledged_at DATETIME DEFAULT NULL,
            auto_posted_ledger_id INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )";
    } else {
        $sql = "CREATE TABLE IF NOT EXISTS diocesan_disbursements (
            disbursement_id INTEGER PRIMARY KEY AUTOINCREMENT,
            request_type VARCHAR(40) NOT NULL DEFAULT 'reimbursement',
            category VARCHAR(100) NOT NULL,
            recipient_user_id INTEGER DEFAULT NULL,
            recipient_name VARCHAR(150) NOT NULL,
            parish_id INTEGER DEFAULT NULL,
            amount REAL NOT NULL DEFAULT 0.00,
            currency VARCHAR(10) NOT NULL DEFAULT 'USD',
            payout_method VARCHAR(60) NOT NULL DEFAULT 'Bank Transfer',
            payout_account VARCHAR(160) DEFAULT '',
            description TEXT,
            receipt_proof_path VARCHAR(255) DEFAULT '',
            status VARCHAR(30) NOT NULL DEFAULT 'pending',
            submitted_by INTEGER DEFAULT NULL,
            approved_by INTEGER DEFAULT NULL,
            approved_at DATETIME DEFAULT NULL,
            rejection_reason TEXT,
            disbursed_by INTEGER DEFAULT NULL,
            disbursed_at DATETIME DEFAULT NULL,
            disbursement_ref VARCHAR(120) DEFAULT '',
            disbursement_proof_path VARCHAR(255) DEFAULT '',
            acknowledged_by INTEGER DEFAULT NULL,
            acknowledged_at DATETIME DEFAULT NULL,
            auto_posted_ledger_id INTEGER DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )";
    }

    try {
        $pdo->exec($sql);
    } catch (Exception $e) {
        // Ignore if already created
    }
}
