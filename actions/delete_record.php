<?php
/**
 * Hwange Diocese Records Management System (RMS)
 * Universal Deletion Handler - Parish-Scoped & Fully Audit-Logged
 *
 * Allows Admins/Chancellors to delete any record and Parish Editors
 * (Priests, Deacons, Secretaries) to remove mistaken/duplicate entries
 * belonging to their own parish.
 */
require_once '../includes/db.php';
require_once '../includes/functions.php';

// Require editor privileges (admin, chancellor, priest, deacon, secretary)
require_editor();

$type = $_GET['type'] ?? '';
$id = $_GET['id'] ?? null;

if (!$type || !$id) {
    set_flash("Invalid deletion request.", "error");
    redirect("../dashboard/index.php");
}

$table = '';
$redirect_to = '';
$pk = '';

switch ($type) {
    case 'baptism':
        $table = 'baptisms';
        $pk = 'baptism_id';
        $redirect_to = '../sacraments/baptism_list.php';
        break;
    case 'marriage':
        $table = 'marriages';
        $pk = 'marriage_id';
        $redirect_to = '../sacraments/marriage_list.php';
        break;
    case 'confirmation':
        $table = 'confirmations';
        $pk = 'confirmation_id';
        $redirect_to = '../sacraments/confirmation_list.php';
        break;
    case 'reception':
        $table = 'receptions';
        $pk = 'reception_id';
        $redirect_to = '../sacraments/reception_list.php';
        break;
    case 'death':
    case 'burial':
        $table = 'deaths';
        $pk = 'death_id';
        $redirect_to = '../sacraments/burial_list.php';
        break;
    case 'communion':
        $table = 'first_holy_communions';
        $pk = 'communion_id';
        $redirect_to = '../sacraments/communion_list.php';
        break;
    case 'ordination':
        $table = 'ordinations_professions';
        $pk = 'record_id';
        $redirect_to = '../dashboard/ordinations.php';
        break;
    case 'pni':
        $table = 'prenuptial_investigations';
        $pk = 'pni_id';
        $redirect_to = '../sacraments/marriage_pni_list.php';
        break;
    case 'parishioner':
        $table = 'parishioners';
        $pk = 'person_id';
        $redirect_to = '../parishioners.php';
        break;
    default:
        set_flash("Unsupported record type for deletion.", "error");
        redirect("../dashboard/index.php");
}

// Perform Deletion with Parish Ownership & Integrity Guards
try {
    $record = db_fetch("SELECT * FROM $table WHERE $pk = ?", [$id]);
    if (!$record) {
        set_flash("Record not found.", "error");
        redirect($redirect_to);
    }

    // Verify ownership/permission (admins can delete any; parish users only their own parish)
    if (!has_record_permission($record, 'delete')) {
        set_flash("Unauthorized: You can only delete records belonging to your own parish.", "error");
        redirect($redirect_to);
    }

    // Safety guard for Parishioners: block deleting a parishioner who still has attached sacramental records
    // (Important for SQLite where foreign keys may not be enforced by default)
    if ($type === 'parishioner') {
        $linked = [];
        $checks = [
            ['baptisms', 'person_id', 'Baptism'],
            ['confirmations', 'person_id', 'Confirmation'],
            ['first_holy_communions', 'person_id', 'First Communion'],
            ['receptions', 'person_id', 'Profession of Faith'],
            ['deaths', 'person_id', 'Burial/Death'],
            ['ordinations_professions', 'person_id', 'Ordination/Profession']
        ];
        foreach ($checks as $chk) {
            $cnt = db_fetch("SELECT COUNT(*) AS c FROM {$chk[0]} WHERE {$chk[1]} = ?", [$id])['c'] ?? 0;
            if ((int)$cnt > 0) $linked[] = $chk[2];
        }
        $mCnt = db_fetch("SELECT COUNT(*) AS c FROM marriages WHERE groom_person_id = ? OR bride_person_id = ?", [$id, $id])['c'] ?? 0;
        if ((int)$mCnt > 0) $linked[] = 'Marriage';

        if (!empty($linked)) {
            set_flash("Deletion blocked: This parishioner still has attached " . implode(', ', $linked) . " record(s). Please delete the empty duplicate profile instead, or remove the mistaken sacrament entry first.", "error");
            redirect($redirect_to);
        }
    }

    db_query("DELETE FROM $table WHERE $pk = ?", [$id]);

    // Audit Log with full snapshot of deleted record
    $actorRole = $_SESSION['role'] ?? 'user';
    log_audit($_SESSION['user_id'], 'DELETE', $table, $id, ucfirst($actorRole) . " deleted record. Previous data: " . json_encode($record));

    if (function_exists('clear_rms_caches')) {
        clear_rms_caches();
    }

    set_flash("Record successfully deleted and logged in the audit trail.", "success");
    redirect($redirect_to);
} catch (PDOException $e) {
    if ($e->getCode() == 23000 || strpos($e->getMessage(), '1451') !== false) {
        set_flash("Deletion blocked! This record is linked to another sacramental record. Please delete the empty duplicate instead.", "error");
    } else {
        set_flash("Deletion failed: " . $e->getMessage(), "error");
    }
    redirect($redirect_to);
} catch (Exception $e) {
    set_flash("Deletion failed: " . $e->getMessage(), "error");
    redirect($redirect_to);
}
