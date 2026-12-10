<?php
/**
 * Hwange Diocese Records Management System (RMS)
 * Save Archived Records - Batch & Single Transcription Commit Action
 *
 * Supports batch JSON commits from the AI Vision Register Extractor
 * for Baptisms, Confirmations, Marriages, and Deaths.
 */

require_once '../includes/db.php';
require_once '../includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in() || !can_edit()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized access. Sacramental editor privileges required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Invalid request method.']);
    exit;
}

function ocr_uuid_v4() {
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function ocr_clean_date($val, $fallback = '') {
    $val = trim((string)$val);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
        return $val;
    }
    if ($val !== '') {
        $ts = strtotime($val);
        if ($ts !== false) {
            return date('Y-m-d', $ts);
        }
    }
    return $fallback;
}

function ocr_clean_gender($val, $default = 'Male') {
    $v = strtolower(trim((string)$val));
    if ($v === 'f' || $v === 'female') return 'Female';
    if ($v === 'm' || $v === 'male') return 'Male';
    return $default;
}

/**
 * Resolve or create a parishioner safely (handles NOT NULL constraints in SQLite & MySQL).
 */
function ocr_find_or_create_parishioner($pdo, $params, $reuseExisting = false) {
    $first   = trim($params['first_name'] ?? '');
    $last    = trim($params['last_name'] ?? '');
    if ($last === '') $last = 'Unknown';
    $gender  = ocr_clean_gender($params['gender'] ?? '', $params['default_gender'] ?? 'Male');
    $dob     = ocr_clean_date($params['dob'] ?? '', $params['fallback_dob'] ?? '1900-01-01');
    $pob     = trim($params['place_of_birth'] ?? '');
    $father  = trim($params['father_name'] ?? '');
    $mother  = trim($params['mother_name'] ?? '');
    $maiden  = trim($params['mother_maiden_name'] ?? '');
    $parish  = $params['parish_id'] ?? null;
    $status  = $params['status'] ?? 'Active';
    $diocese = $params['diocese_id'] ?? 1;

    if ($reuseExisting && $first !== '' && $last !== 'Unknown') {
        $existing = db_fetch(
            "SELECT person_id FROM parishioners WHERE LOWER(first_name) = LOWER(?) AND LOWER(last_name) = LOWER(?) LIMIT 1",
            [$first, $last]
        );
        if ($existing) {
            if ($status === 'Deceased') {
                db_query("UPDATE parishioners SET status = 'Deceased' WHERE person_id = ?", [$existing['person_id']]);
            }
            return (int)$existing['person_id'];
        }
    }

    $guid = ocr_uuid_v4();
    $sql = "INSERT INTO parishioners (first_name, last_name, gender, dob, place_of_birth, father_name, mother_name, mother_maiden_name, current_parish_id, status, guid, diocese_id, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)";
    db_query($sql, [$first, $last, $gender, $dob, $pob, $father, $mother, $maiden, $parish, $status, $guid, $diocese]);
    return (int)$pdo->lastInsertId();
}

// Parse JSON batch payload OR legacy form POST
$rawBody = file_get_contents('php://input');
$json    = json_decode($rawBody, true);

if (is_array($json) && isset($json['records']) && is_array($json['records'])) {
    $parish_id     = intval($json['parish_id'] ?? 0);
    $sacramentType = strtolower(trim($json['sacrament_type'] ?? 'baptism'));
    $defaultBook   = trim($json['register_book_number'] ?? '');
    $defaultPage   = trim($json['page_number'] ?? '');
    $records       = $json['records'];
} else {
    // Legacy single-record form fallback
    $parish_id     = intval($_POST['parish_id'] ?? 0);
    $sacramentType = strtolower(trim($_POST['sacrament_type'] ?? 'baptism'));
    $defaultBook   = trim($_POST['register_book_number'] ?? 'ARCHIVE-I');
    $defaultPage   = trim($_POST['page_number'] ?? '');
    $records       = [[
        'first_name'         => $_POST['first_name'] ?? '',
        'last_name'          => $_POST['last_name'] ?? 'Archived',
        'gender'             => $_POST['gender'] ?? 'Male',
        'dob'                => $_POST['dob'] ?? '',
        'date_of_baptism'    => $_POST['baptism_date'] ?? '',
        'father_name'        => $_POST['father_name'] ?? '',
        'mother_name'        => $_POST['mother_name'] ?? '',
        'mother_maiden_name' => $_POST['mother_maiden_name'] ?? '',
        'godparents'         => $_POST['godparents'] ?? '',
        'minister'           => $_POST['minister'] ?? '',
        'entry_number'       => $_POST['entry_number'] ?? ''
    ]];
}

// Enforce parish scoping for non-admin parish users
if (!is_admin()) {
    $session_parish = intval($_SESSION['parish_id'] ?? 0);
    if ($session_parish > 0) {
        $parish_id = $session_parish;
    }
}

if ($parish_id <= 0) {
    echo json_encode(['success' => false, 'error' => 'Please select a Parish / Mission of Origin before committing.']);
    exit;
}

if (empty($records)) {
    echo json_encode(['success' => false, 'error' => 'No records selected to commit.']);
    exit;
}

$parishRow  = db_fetch("SELECT parish_name FROM parishes WHERE parish_id = ?", [$parish_id]);
$parishName = $parishRow['parish_name'] ?? 'Unknown Parish';
$dioceseId  = $primary_diocese['diocese_id'] ?? 1;
$userId     = $_SESSION['user_id'] ?? null;
$now        = date('Y-m-d H:i:s');

$savedCount   = 0;
$skippedCount = 0;
$results      = [];

foreach ($records as $idx => $rec) {
    $rowKey = $rec['_row_id'] ?? $idx;
    try {
        $pdo->beginTransaction();

        $book  = trim($rec['register_book_number'] ?? '') ?: $defaultBook;
        $page  = trim($rec['page_number'] ?? '') ?: $defaultPage;
        $entry = trim($rec['entry_number'] ?? '');
        $vHash = bin2hex(random_bytes(16));
        $guid  = ocr_uuid_v4();

        if ($sacramentType === 'baptism') {
            $first = trim($rec['first_name'] ?? '');
            $last  = trim($rec['last_name'] ?? '');
            $bDate = ocr_clean_date($rec['date_of_baptism'] ?? '');
            if ($first === '' || $bDate === '') {
                throw new Exception("Row missing required Baptismal Name or Date of Baptism.");
            }
            $minister = trim($rec['minister'] ?? '') ?: 'Unknown';

            $personId = ocr_find_or_create_parishioner($pdo, [
                'first_name'         => $first,
                'last_name'          => $last,
                'gender'             => $rec['gender'] ?? 'Male',
                'dob'                => $rec['dob'] ?? '',
                'fallback_dob'       => $bDate,
                'place_of_birth'     => $rec['place_of_birth'] ?? '',
                'father_name'        => $rec['father_name'] ?? '',
                'mother_name'        => $rec['mother_name'] ?? '',
                'mother_maiden_name' => $rec['mother_maiden_name'] ?? '',
                'parish_id'          => $parish_id,
                'diocese_id'         => $dioceseId,
                'status'             => 'Active'
            ], false);

            $sql = "INSERT INTO baptisms (person_id, parish_id, date_of_baptism, minister, godparents, witnesses, register_book_number, page_number, entry_number, marginal_notations, verification_hash, guid, diocese_id, status, verified_by, verified_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Verified', ?, ?)";
            db_query($sql, [
                $personId, $parish_id, $bDate, $minister,
                trim($rec['godparents'] ?? ''),
                trim($rec['witnesses'] ?? ''),
                $book, $page, $entry,
                trim($rec['marginal_notations'] ?? ''),
                $vHash, $guid, $dioceseId, $userId, $now
            ]);
            $recordId = (int)$pdo->lastInsertId();
            log_audit($userId, 'CREATE', 'baptisms', $recordId, "AI Archive OCR batch commit for {$first} {$last}");

        } elseif ($sacramentType === 'confirmation') {
            $first = trim($rec['first_name'] ?? '');
            $last  = trim($rec['last_name'] ?? '');
            $cDate = ocr_clean_date($rec['date_of_confirmation'] ?? '');
            if ($first === '' || $cDate === '') {
                throw new Exception("Row missing required Name or Date of Confirmation.");
            }
            $personId = ocr_find_or_create_parishioner($pdo, [
                'first_name'   => $first,
                'last_name'    => $last,
                'gender'       => $rec['gender'] ?? 'Male',
                'dob'          => $rec['dob'] ?? '',
                'fallback_dob' => '1900-01-01',
                'parish_id'    => $parish_id,
                'diocese_id'   => $dioceseId,
                'status'       => 'Active'
            ], true);

            $dup = db_fetch("SELECT confirmation_id FROM confirmations WHERE person_id = ?", [$personId]);
            if ($dup) {
                throw new Exception("Confirmation already exists for {$first} {$last} (#{$dup['confirmation_id']}).");
            }

            $sponsor  = trim($rec['sponsor'] ?? '');
            $minister = trim($rec['minister'] ?? '');
            $sql = "INSERT INTO confirmations (person_id, parish_id, date_of_confirmation, minister, sponsor, register_book_number, page_number, entry_number, verification_hash, guid, diocese_id, status, verified_by, verified_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Verified', ?, ?)";
            db_query($sql, [
                $personId, $parish_id, $cDate, $minister, $sponsor,
                $book, $page, $entry, $vHash, $guid, $dioceseId, $userId, $now
            ]);
            $recordId = (int)$pdo->lastInsertId();

            // Canonical notation if linked baptism exists
            $bap = db_fetch("SELECT baptism_id FROM baptisms WHERE person_id = ?", [$personId]);
            if ($bap) {
                db_query(
                    "INSERT INTO sacraments_notations (baptism_id, sacrament_type, event_date, parish_name, details, status, verified_by, verified_at)
                     VALUES (?, 'Confirmation', ?, ?, ?, 'Verified', ?, ?)",
                    [$bap['baptism_id'], $cDate, $parishName, "Confirmed with sponsor {$sponsor}", $userId, $now]
                );
            }
            log_audit($userId, 'CREATE', 'confirmations', $recordId, "AI Archive OCR batch commit for {$first} {$last}");

        } elseif ($sacramentType === 'marriage') {
            $gFirst = trim($rec['g_first_name'] ?? '');
            $gLast  = trim($rec['g_last_name'] ?? '');
            $bFirst = trim($rec['b_first_name'] ?? '');
            $bLast  = trim($rec['b_last_name'] ?? '');
            $mDate  = ocr_clean_date($rec['date_of_marriage'] ?? '');
            if ($gFirst === '' || $bFirst === '' || $mDate === '') {
                throw new Exception("Row missing required Groom Name, Bride Name, or Marriage Date.");
            }

            $groomId = ocr_find_or_create_parishioner($pdo, [
                'first_name'     => $gFirst,
                'last_name'      => $gLast,
                'gender'         => 'Male',
                'default_gender' => 'Male',
                'dob'            => $rec['g_dob'] ?? '',
                'fallback_dob'   => '1900-01-01',
                'parish_id'      => $parish_id,
                'diocese_id'     => $dioceseId
            ], true);

            $brideId = ocr_find_or_create_parishioner($pdo, [
                'first_name'     => $bFirst,
                'last_name'      => $bLast,
                'gender'         => 'Female',
                'default_gender' => 'Female',
                'dob'            => $rec['b_dob'] ?? '',
                'fallback_dob'   => '1900-01-01',
                'parish_id'      => $parish_id,
                'diocese_id'     => $dioceseId
            ], true);

            $officiant = trim($rec['officiant'] ?? '');
            $witnesses = trim($rec['witnesses'] ?? '');
            $sql = "INSERT INTO marriages (groom_person_id, bride_person_id, parish_id, date_of_marriage, officiant, witnesses_names, register_book_number, page_number, entry_number, verification_hash, guid, diocese_id, status, verified_by, verified_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Verified', ?, ?)";
            db_query($sql, [
                $groomId, $brideId, $parish_id, $mDate, $officiant, $witnesses,
                $book, $page, $entry, $vHash, $guid, $dioceseId, $userId, $now
            ]);
            $recordId = (int)$pdo->lastInsertId();

            // Canonical notations for Groom & Bride
            $gBap = db_fetch("SELECT baptism_id FROM baptisms WHERE person_id = ?", [$groomId]);
            if ($gBap) {
                db_query(
                    "INSERT INTO sacraments_notations (baptism_id, sacrament_type, event_date, parish_name, details, status, verified_by, verified_at)
                     VALUES (?, 'Marriage', ?, ?, ?, 'Verified', ?, ?)",
                    [$gBap['baptism_id'], $mDate, $parishName, "Married to {$bFirst} {$bLast}", $userId, $now]
                );
            }
            $bBap = db_fetch("SELECT baptism_id FROM baptisms WHERE person_id = ?", [$brideId]);
            if ($bBap) {
                db_query(
                    "INSERT INTO sacraments_notations (baptism_id, sacrament_type, event_date, parish_name, details, status, verified_by, verified_at)
                     VALUES (?, 'Marriage', ?, ?, ?, 'Verified', ?, ?)",
                    [$bBap['baptism_id'], $mDate, $parishName, "Married to {$gFirst} {$gLast}", $userId, $now]
                );
            }
            log_audit($userId, 'CREATE', 'marriages', $recordId, "AI Archive OCR batch commit for {$gFirst} {$gLast} & {$bFirst} {$bLast}");

        } elseif ($sacramentType === 'death') {
            $first = trim($rec['first_name'] ?? '');
            $last  = trim($rec['last_name'] ?? '');
            $dDate = ocr_clean_date($rec['date_of_death'] ?? '');
            if ($first === '' || $dDate === '') {
                throw new Exception("Row missing required Name or Date of Death.");
            }
            $burialDate  = ocr_clean_date($rec['date_of_burial'] ?? '', $dDate);
            $burialPlace = trim($rec['place_of_burial'] ?? '');
            $minister    = trim($rec['minister'] ?? '');

            $personId = ocr_find_or_create_parishioner($pdo, [
                'first_name'   => $first,
                'last_name'    => $last,
                'gender'       => $rec['gender'] ?? 'Male',
                'dob'          => $rec['dob'] ?? '',
                'fallback_dob' => '1900-01-01',
                'parish_id'    => $parish_id,
                'diocese_id'   => $dioceseId,
                'status'       => 'Deceased'
            ], true);

            $sql = "INSERT INTO deaths (person_id, parish_id, date_of_death, date_of_burial, place_of_burial, minister, register_book_number, page_number, entry_number, verification_hash, guid, diocese_id, status, verified_by, verified_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Verified', ?, ?)";
            db_query($sql, [
                $personId, $parish_id, $dDate, $burialDate, $burialPlace, $minister,
                $book, $page, $entry, $vHash, $guid, $dioceseId, $userId, $now
            ]);
            $recordId = (int)$pdo->lastInsertId();

            $bap = db_fetch("SELECT baptism_id FROM baptisms WHERE person_id = ?", [$personId]);
            if ($bap) {
                db_query(
                    "INSERT INTO sacraments_notations (baptism_id, sacrament_type, event_date, parish_name, details, status, verified_by, verified_at)
                     VALUES (?, 'Death', ?, ?, ?, 'Verified', ?, ?)",
                    [$bap['baptism_id'], $dDate, $parishName, "Buried at {$burialPlace}", $userId, $now]
                );
            }
            log_audit($userId, 'CREATE', 'deaths', $recordId, "AI Archive OCR batch commit for {$first} {$last}");

        } else {
            throw new Exception("Unsupported sacrament type: {$sacramentType}");
        }

        $pdo->commit();
        $savedCount++;
        $results[] = ['row_id' => $rowKey, 'success' => true, 'record_id' => $recordId];

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $skippedCount++;
        $results[] = ['row_id' => $rowKey, 'success' => false, 'error' => $e->getMessage()];
    }
}

if ($savedCount > 0 && function_exists('clear_rms_caches')) {
    clear_rms_caches();
}

echo json_encode([
    'success'       => $savedCount > 0,
    'saved_count'   => $savedCount,
    'skipped_count' => $skippedCount,
    'results'       => $results,
    'error'         => ($savedCount === 0 && !empty($results[0]['error'])) ? $results[0]['error'] : null
]);
