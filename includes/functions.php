<?php
/**
 * Hwange Diocese Records Management System (RMS)
 * Helper Functions & Session Management
 */

require_once __DIR__ . '/db.php';

/**
 * Stateless HMAC-signed auth token helpers (prevents session loss across serverless instances or SQLite locks)
 */
function get_auth_secret() {
    $env_secret = getenv('APP_SECRET') ?: getenv('DB_PASSWORD') ?: 'hwange_diocesan_canonical_rms_secret_key_2026';
    return hash('sha256', 'HWANGE_AUTH_' . $env_secret);
}

function sync_auth_cookie() {
    if (empty($_SESSION['user_id']) || headers_sent()) {
        return;
    }
    $payload = [
        'u' => (int)$_SESSION['user_id'],
        'un' => (string)($_SESSION['username'] ?? ''),
        'fn' => (string)($_SESSION['full_name'] ?? ''),
        'r' => (string)($_SESSION['role'] ?? ''),
        'p' => $_SESSION['parish_id'] ?? null,
        'e' => $_SESSION['email'] ?? null,
        'm' => (int)($_SESSION['must_change_password'] ?? 0),
        'x' => time() + (86400 * 2)
    ];
    $json = json_encode($payload);
    $b64 = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    $sig = hash_hmac('sha256', $b64, get_auth_secret());
    $token = $b64 . '.' . $sig;

    if (($_COOKIE['HWANGE_AUTH_TOKEN'] ?? '') !== $token) {
        setcookie('HWANGE_AUTH_TOKEN', $token, [
            'expires' => time() + (86400 * 2),
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        $_COOKIE['HWANGE_AUTH_TOKEN'] = $token;
    }
}

function restore_auth_from_cookie() {
    if (!empty($_SESSION['user_id'])) {
        return true;
    }
    $token = $_COOKIE['HWANGE_AUTH_TOKEN'] ?? '';
    if (empty($token) || strpos($token, '.') === false) {
        return false;
    }
    list($b64, $sig) = explode('.', $token, 2);
    $expected = hash_hmac('sha256', $b64, get_auth_secret());
    if (!hash_equals($expected, $sig)) {
        return false;
    }
    $json = base64_decode(strtr($b64, '-_', '+/'));
    $data = json_decode($json, true);
    if (!is_array($data) || empty($data['u']) || (isset($data['x']) && $data['x'] < time())) {
        return false;
    }
    $_SESSION['user_id'] = $data['u'];
    $_SESSION['username'] = $data['un'] ?? '';
    $_SESSION['full_name'] = $data['fn'] ?? '';
    $_SESSION['role'] = $data['r'] ?? '';
    $_SESSION['parish_id'] = $data['p'] ?? null;
    $_SESSION['email'] = $data['e'] ?? null;
    $_SESSION['must_change_password'] = $data['m'] ?? 0;
    return true;
}

function clear_auth_cookie() {
    unset($_COOKIE['HWANGE_AUTH_TOKEN']);
    if (!headers_sent()) {
        setcookie('HWANGE_AUTH_TOKEN', '', [
            'expires' => time() - 3600,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
}

function clear_rms_caches() {
    $tmp = sys_get_temp_dir();
    foreach (['dash_cache_*.json', 'header_cache_*.json'] as $pattern) {
        $files = @glob($tmp . '/' . $pattern);
        if (is_array($files)) {
            foreach ($files as $f) {
                @unlink($f);
            }
        }
    }
}

if (session_status() === PHP_SESSION_NONE) {
    if (!headers_sent()) {
        session_set_cookie_params([
            'lifetime' => 86400 * 2,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
    session_start();
}

if (empty($_SESSION['user_id'])) {
    restore_auth_from_cookie();
} else {
    sync_auth_cookie();
}

// 2FA Security Engine
require_once __DIR__ . '/totp_helper.php';
require_once __DIR__ . '/config_diocese.php';

/**
 * Convert a datetime string into a human-readable "time ago" string
 */
function time_elapsed_string($datetime, $full = false) {
    $now = new DateTime;
    $ago = new DateTime($datetime);
    $diff = $now->diff($ago);

    $diff->w = floor($diff->d / 7);
    $diff->d -= $diff->w * 7;

    $string = array(
        'y' => 'year',
        'm' => 'month',
        'w' => 'week',
        'd' => 'day',
        'h' => 'hour',
        'i' => 'minute',
        's' => 'second',
    );
    foreach ($string as $k => &$v) {
        if ($diff->$k) {
            $v = $diff->$k . ' ' . $v . ($diff->$k > 1 ? 's' : '');
        } else {
            unset($string[$k]);
        }
    }

    if (!$full) $string = array_slice($string, 0, 1);
    return $string ? implode(', ', $string) . ' ago' : 'just now';
}

/**
 * Calculate age at a specific point in time (canonical accuracy)
 * Returns a string (e.g. "24 years" or "3 months") or null
 */
function get_age($dob, $reference_date = null) {
    if (!$dob || $dob === '0000-00-00') return null;
    
    try {
        $birthDate = new DateTime($dob);
        $targetDate = $reference_date ? new DateTime($reference_date) : new DateTime();
        
        if ($targetDate < $birthDate) return "Infant"; 

        $diff = $targetDate->diff($birthDate);
        
        if ($diff->y >= 18) {
            return $diff->y . ($diff->y == 1 ? " year" : " years");
        } elseif ($diff->y >= 1) {
            $parts = [];
            $parts[] = $diff->y . ($diff->y == 1 ? " year" : " years");
            if ($diff->m > 0) {
                $parts[] = $diff->m . ($diff->m == 1 ? " month" : " months");
            }
            return implode(', ', $parts);
        } elseif ($diff->m > 0) {
            $parts = [];
            $parts[] = $diff->m . ($diff->m == 1 ? " month" : " months");
            if ($diff->d > 0) {
                $parts[] = $diff->d . ($diff->d == 1 ? " day" : " days");
            }
            return implode(', ', $parts);
        } else {
            return $diff->d . ($diff->d == 1 ? " day" : " days");
        }
    } catch (Exception $e) {
        return null;
    }
}
/**
 * Format a date for certificate display with superscript ordinal suffixes
 * Example: 25th -> 25<sup>TH</sup>
 */
function format_certificate_date($date_string) {
    if (!$date_string || $date_string === '0000-00-00') return '-';
    $time = strtotime($date_string);
    $day = date('j', $time);
    $suffix = strtoupper(date('S', $time));
    $month = strtoupper(date('F', $time));
    $year = date('Y', $time);
    return "{$day}<sup>{$suffix}</sup> OF {$month}, {$year}";
}

/**
 * Calculate the relative path to the root directory
 */
function get_base_url() {
    $script_path = $_SERVER['REQUEST_URI'] ?? ($_SERVER['SCRIPT_NAME'] ?? '');
    if (($pos = strpos($script_path, '?')) !== false) {
        $script_path = substr($script_path, 0, $pos);
    }
    $folders = ['/sacraments/', '/dashboard/', '/admin/', '/parishioners/', '/actions/', '/profile/', '/auth/', '/docs/'];
    foreach ($folders as $folder) {
        if (strpos($script_path, $folder) !== false) {
            return '../';
        }
    }
    return '';
}

/**
 * Check if a user is logged in
 */
function is_logged_in() {
    if (!isset($_SESSION['user_id'])) {
        restore_auth_from_cookie();
    }
    return isset($_SESSION['user_id']);
}

/**
 * Require a user to be logged in, else redirect to login
 */
function require_login() {
    if (!is_logged_in()) {
        header("Location: " . get_base_url() . "index.php?error=unauthorized");
        exit;
    }
    // Enforce live account deactivation: immediately log out deactivated users
    try {
        $u_check = db_fetch("SELECT status FROM users WHERE user_id = ?", [(int)$_SESSION['user_id']]);
        if ($u_check && strtolower(trim((string)($u_check['status'] ?? 'active'))) === 'inactive') {
            session_unset();
            session_destroy();
            if (function_exists('clear_auth_cookie')) {
                clear_auth_cookie();
            }
            header("Location: " . get_base_url() . "index.php?error=account_disabled");
            exit;
        }
    } catch (Exception $e) {
        // Non-fatal
    }
}

/**
 * Require a specific role for access
 */
function require_role($role) {
    require_login();
    $user_role = strtolower($_SESSION['role'] ?? '');
    // Observers can access anything that a priest/deacon can view, but require_role is usually for mutations
    if ($user_role !== strtolower($role) && $user_role !== 'admin' && $user_role !== 'chancellor') {
        header("Location: " . get_base_url() . "dashboard/index.php?error=access_denied");
        exit;
    }
}

/**
 * Check if the current user can EDIT records
 */
function can_edit() {
    $role = strtolower($_SESSION['role'] ?? '');
    return in_array($role, ['admin', 'chancellor', 'priest', 'deacon', 'secretary']);
}

function get_deactivation_reasons() {
    return [
        'Transferred out of Diocese',
        'No longer part of Parish / Diocesan Team',
        'End of Appointment / Contract',
        'Retired from Active Ministry',
        'Study Leave / Sabbatical',
        'Suspended / Administrative Hold',
        'Deceased (RIP)',
        'Other'
    ];
}

function ensure_user_deactivation_columns() {
    global $pdo;
    static $done = false;
    if ($done || !$pdo) return;
    $done = true;
    try {
        if (function_exists('db_add_column_if_missing')) {
            db_add_column_if_missing($pdo, 'users', "deactivation_reason TEXT DEFAULT NULL");
            db_add_column_if_missing($pdo, 'users', "deactivated_at DATETIME DEFAULT NULL");
            db_add_column_if_missing($pdo, 'users', "deactivated_by INTEGER DEFAULT NULL");
        }
    } catch (Exception $e) {
        // Non-fatal if column already exists
    }
}

function get_supported_payment_methods() {
    return [
        'Cash'                 => 'Cash',
        'EcoCash / Mobile'     => 'EcoCash / Mobile Money',
        'InnBucks'             => 'InnBucks',
        'OneMoney / Omari'     => 'OneMoney / O\'mari',
        'Bank Transfer'        => 'Bank Transfer (EFT)',
        'ZIPIT / RTGS'         => 'ZIPIT / RTGS',
        'Bank Deposit'         => 'Bank Cash Deposit',
        'Swipe / POS'          => 'Swipe / POS Card',
        'Mukuru / Remittance'  => 'Mukuru / Western Union / Remittance',
        'Cheque'               => 'Cheque',
        'Other'                => 'Other',
    ];
}

function render_payment_method_options($selected = 'Cash', $blank_label = '') {
    $html = '';
    if ($blank_label !== '') {
        $html .= '<option value="">' . h($blank_label) . '</option>';
    }
    $methods = get_supported_payment_methods();
    if ($selected !== '' && !isset($methods[$selected])) {
        $methods[$selected] = $selected;
    }
    foreach ($methods as $val => $label) {
        $sel = ($val === $selected) ? ' selected' : '';
        $html .= '<option value="' . h($val) . '"' . $sel . '>' . h($label) . '</option>';
    }
    return $html;
}

/**
 * Check if the current user can manage parish finances
 */
function can_manage_finances() {
    $role = strtolower($_SESSION['role'] ?? '');
    return in_array($role, ['admin', 'chancellor', 'priest', 'deacon', 'secretary', 'bookkeeper', 'treasurer']);
}

/**
 * Require editing rights
 */
function require_editor() {
    require_login();
    if (!can_edit()) {
        header("Location: " . get_base_url() . "dashboard/observer.php?error=read_only");
        exit;
    }
}

/**
 * Check if the current user is a Diocesan Admin
 */
function is_admin() {
    $role = strtolower($_SESSION['role'] ?? '');
    return $role === 'admin' || $role === 'chancellor';
}

/**
 * Check if the current user has diocesan-wide oversight view access
 */
function is_diocesan_viewer() {
    $role = strtolower($_SESSION['role'] ?? '');
    return in_array($role, ['admin', 'chancellor', 'observer', 'viewer', 'bishop']);
}

/**
 * Resolve active parish context for parish-scoped registers.
 * Refreshes stale session parish_id from DB, supports diocesan oversight roles,
 * and falls back gracefully to read-only parish browsing for unassigned accounts.
 */
function resolve_parish_context($finance_mode = false) {
    $is_admin_role = is_admin();
    $is_oversight = is_diocesan_viewer();

    $session_parish_id = (int)($_SESSION['parish_id'] ?? 0);

    // Refresh from DB if session/cookie has no parish_id (e.g. newly assigned parish)
    if ($session_parish_id <= 0 && !empty($_SESSION['user_id'])) {
        $u_row = db_fetch("SELECT parish_id FROM users WHERE user_id = ?", [(int)$_SESSION['user_id']]);
        if (!empty($u_row['parish_id'])) {
            $session_parish_id = (int)$u_row['parish_id'];
            $_SESSION['parish_id'] = $session_parish_id;
            sync_auth_cookie();
        }
    }

    $is_unassigned_fallback = (!$is_oversight && $session_parish_id <= 0);
    $can_switch_parish = ($is_oversight || $is_unassigned_fallback);

    $parish_id = $session_parish_id;
    if ($can_switch_parish) {
        if (!empty($_GET['parish_id'])) {
            $parish_id = (int)$_GET['parish_id'];
        } elseif ($parish_id <= 0) {
            $first_parish = db_fetch("SELECT parish_id FROM parishes ORDER BY parish_name ASC LIMIT 1");
            $parish_id = (int)($first_parish['parish_id'] ?? 0);
        }
    }

    $parish = $parish_id > 0 ? db_fetch("SELECT * FROM parishes WHERE parish_id = ?", [$parish_id]) : null;
    if (!$parish && $can_switch_parish) {
        $parish = db_fetch("SELECT * FROM parishes ORDER BY parish_name ASC LIMIT 1");
        $parish_id = (int)($parish['parish_id'] ?? 0);
    }

    $all_parishes = $can_switch_parish
        ? db_fetchAll("SELECT parish_id, parish_name FROM parishes ORDER BY parish_name ASC")
        : [];

    $has_write_role = $finance_mode ? can_manage_finances() : can_edit();
    $can_modify = $is_admin_role || ($has_write_role && $session_parish_id > 0 && $session_parish_id === $parish_id);

    return [
        'parish_id' => $parish_id,
        'parish' => $parish,
        'all_parishes' => $all_parishes,
        'can_switch_parish' => $can_switch_parish,
        'can_modify' => $can_modify,
        'is_unassigned_fallback' => $is_unassigned_fallback,
        'is_admin_role' => $is_admin_role,
    ];
}

/**
 * Check if the current user is a Cleric (Priest/Deacon)
 */
function is_cleric() {
    $role = strtolower($_SESSION['role'] ?? '');
    return $role === 'priest' || $role === 'deacon' || $role === 'admin' || $role === 'chancellor';
}

/**
 * Require Admin access for the current page
 */
function require_admin() {
    require_login();
    if (!is_admin()) {
        header("Location: " . get_base_url() . "dashboard/index.php?error=access_denied");
        exit;
    }
}

// Aliases for backward compatibility if any
function isDiocesanAdmin() { return is_admin(); }
function isAdmin() { return is_admin(); }
function requireLogin() { require_login(); }

/**
 * Log an action to the audit trail
 */
/**
 * Get localized text for Sacramental Certificates
 * Supports: English (en), Tonga (to), Ndebele (nd), Shona (sh)
 */
function get_certificate_text($lang = 'en') {
    $texts = [
        'en' => [
            'diocese' => get_diocese_branding(),
            'country' => get_country_branding(),
            'cert_baptism' => 'Certificate of Baptism',
            'cert_marriage' => 'Certificate of Holy Matrimony',
            'cert_confirmation' => 'Certificate of Confirmation',
            'cert_communion' => 'Certificate of First Holy Communion',
            'cert_death' => 'Certificate of Christian Burial',
            'certify' => 'This is to certify that',
            'born_at' => 'Born at',
            'on_date' => 'on the',
            'baptized' => 'The Sacrament of Baptism',
            'confirmed' => 'The Sacrament of Confirmation',
            'married' => 'The Sacrament of Holy Matrimony',
            'communion' => 'The Sacrament of First Holy Communion',
            'buried' => 'Given Christian Burial',
            'in_parish' => 'in the Parish/Mission of',
            'minister' => 'Minister of the Sacrament',
            'officiant' => 'Officiant',
            'godparents' => 'Godparent(s)',
            'sponsors' => 'Sponsors',
            'witnesses' => 'Witnesses',
            'father' => 'Father',
            'mother' => 'Mother',
            'spouse' => 'Spouse',
            'date_issue' => 'Date of Issue',
            'given_at' => 'Given at the Diocesan Office, Hwange this',
            'priest' => 'Parish/Mission Priest',
            'seal_text' => 'Official Diocesan Archival Seal - ZCRE Verified',
            'canonical_ref' => 'Registry Reference',
            'full_name' => 'Full Name',
            'born_on' => 'Born on the',
            'solemnly_received' => 'solemnly received',
            'groom' => 'Groom (Husband)',
            'bride' => 'Bride (Wife)',
            'and' => 'and',
            'joined_in' => 'were solemnly joined in',
            'confirmand' => 'Confirmand',
            'prev_baptized' => 'having been previously Baptized,',
            'communion_name' => 'Full Name of Parishioner',
            'prepared_catechized' => 'Having been duly prepared and catechized,',
            'deceased_name' => 'Full Name of Deceased',
            'departed' => 'departed this life',
            'was_solemnly' => 'and was solemnly',
        ],
        'to' => [ // Tonga
            'diocese' => 'Diyoziisi ya Katolika ya Hwange',
            'country' => 'Cisi ca Zimbabwe',
            'cert_baptism' => 'Cisumbya ca Lulubatizo',
            'cert_marriage' => 'Cisumbya ca Cikwati Cisalala',
            'cert_confirmation' => 'Cisumbya ca Kusungidwa',
            'cert_communion' => 'Cisumbya ca Komuniyo Yakusaanguna',
            'certify' => 'Oolu ndilusalazyu lwakuti',
            'born_at' => 'Wakazyalilwa ku',
            'on_date' => 'mubuzuba bwa',
            'baptized' => 'Wakalubatizigwa',
            'confirmed' => 'Wakasungidwa',
            'married' => 'Wakasunganyigwa mu Cikwati',
            'communion' => 'Wakatambula Komuniyo Yakusaanguna',
            'in_parish' => 'mu Parishi/Mishoni ya',
            'minister' => 'Mupaili',
            'godparents' => 'Muzyali wa Kumuuya',
            'father' => 'Bauso',
            'mother' => 'Banyina',
            'priest' => 'Mupaili uulangania Parishi/Mishoni',
        ],
        'nd' => [ // Ndebele
            'diocese' => 'Idayozisi yeKhatholika yeHwange',
            'country' => 'Ilizwe laseZimbabwe',
            'cert_baptism' => 'Isitifiketi soBhabhatizo',
            'cert_marriage' => 'Isitifiketi somTshado oNgcwele',
            'cert_confirmation' => 'Isitifiketi sokuQiniseka',
            'certify' => 'Lokhu kuyafakaza ukuthi',
            'born_at' => 'Wazalelwa e',
            'on_date' => 'ngelanga lika',
            'baptized' => 'Wabhabhatizwa',
            'confirmed' => 'Waqiniswa',
            'married' => 'Wahlanganiswa emTshadweni',
            'in_parish' => 'ePharishi/eMishoni le',
            'minister' => 'Umphristi',
            'father' => 'Uyise',
            'mother' => 'Unina',
            'priest' => 'Umphristi wePharishi/weMishoni',
        ],
        'sh' => [ // Shona
            'diocese' => 'Dhiyozisi yeKatorike yeHwange',
            'country' => 'Nyika yeZimbabwe',
            'cert_baptism' => 'Chitupa choRubhabhatidzo',
            'cert_marriage' => 'Chitupa choMuchato Unoyera',
            'certify' => 'Izvi ndezvokupupura kuti',
            'born_at' => 'Akazvarirwa pa',
            'on_date' => 'nezuva ra',
            'baptized' => 'Akabhabhatidzwa',
            'in_parish' => 'muParishi/Mishoni ye',
            'minister' => 'Muprista',
            'father' => 'Baba',
            'mother' => 'Amai',
            'priest' => 'Muprista weParishi/weMishoni',
        ],
        'nb' => [ // Nambya (Authentic Diocesan)
            'diocese' => 'Diyoziisi yeKhatholika yeHwange',
            'country' => 'Ilizwe leZimbabwe',
            'cert_baptism' => 'Chitupa chombhabhatiso',
            'cert_marriage' => 'Chitupa chokulobolana kuchena',
            'certify' => 'Yozu zunosumikija kuti',
            'born_at' => 'Wakazwalilwa ku',
            'on_date' => 'Nonsi wa',
            'baptized' => 'Wakabhabhatiswa',
            'in_parish' => 'Kugubungano lyoku/Mishoni ya',
            'minister' => 'Unshingili/Untebuji',
            'father' => 'Dade',
            'mother' => 'Amai',
            'priest' => 'Umpristi weParishi/weMishoni',
        ],
        'cw' => [ // Chewa
            'diocese' => 'Dayosizi ya Katolika ya Hwange',
            'country' => 'Dziko la Zimbabwe',
            'cert_baptism' => 'Setifikeiti ya Ubatizo',
            'cert_marriage' => 'Setifikeiti ya Ukwati Woyera',
            'certify' => 'Izi ndi zotsimikizira kuti',
            'born_at' => 'Anabadwira ku',
            'on_date' => 'pa tsiku la',
            'baptized' => 'Anabatizidwa',
            'in_parish' => 'mu Parishi/Mishoni ya',
            'minister' => 'Mbusa',
            'father' => 'Atate',
            'mother' => 'Amayi',
            'priest' => 'Mbusa wa Parishi/Mishoni',
        ],
        'la' => [ // Latin (Traditional Church Language)
            'diocese' => 'Dioecesis Hwangeensis',
            'country' => 'Zimbabuia',
            'cert_baptism' => 'Testimonium Baptismi',
            'cert_marriage' => 'Testimonium Matrimonii',
            'cert_confirmation' => 'Testimonium Confirmationis',
            'cert_communion' => 'Testimonium Primae Communionis',
            'cert_death' => 'Testimonium Sepulturae Christianae',
            'certify' => 'His litteris testamur',
            'born_at' => 'Natum/am in',
            'on_date' => 'die',
            'baptized' => 'Sacramentum Baptismi recepisse',
            'confirmed' => 'Sacramentum Confirmationis recepisse',
            'married' => 'Sacramentum Matrimonii contraxisse',
            'communion' => 'Sacramentum Primae Communionis recepisse',
            'buried' => 'Sepultura Christiana donatum/am esse',
            'in_parish' => 'in Paroecia/Missione',
            'minister' => 'Minister Sacramentorum',
            'officiant' => 'Officians',
            'godparents' => 'Patrini',
            'sponsors' => 'Sponsores',
            'witnesses' => 'Testes',
            'father' => 'Pater',
            'mother' => 'Mater',
            'spouse' => 'Sponsus/Sponsa',
            'date_issue' => 'Datum die',
            'given_at' => 'Datum ex officio dioecesano, Hwange, die',
            'priest' => 'Parochus/Administrator Missionis',
            'seal_text' => 'Sigillum Archivi Dioecesani - ZCRE Verificatum',
            'canonical_ref' => 'Referentia Archivi',
            'full_name' => 'Nomen Integrum',
            'born_on' => 'Natus/a die',
            'solemnly_received' => 'sollemniter suscepit',
            'groom' => 'Sponsus',
            'bride' => 'Sponsa',
            'and' => 'et',
            'joined_in' => 'in matrimonio coniuncti sunt in',
            'confirmand' => 'Confirmandus/a',
            'prev_baptized' => 'antea baptizatus/a,',
            'communion_name' => 'Nomen Communicantis',
            'prepared_catechized' => 'Debite praeparatus/a et catechizatus/a,',
            'deceased_name' => 'Nomen Defuncti',
            'departed' => 'ex hac vita migravit',
            'was_solemnly' => 'et sollemniter',
        ]
    ];

    // Fallback to English if language or specific key is missing
    $merged = array_merge($texts['en'], $texts[$lang] ?? []);
    
    // Inject Dynamic Branding if not already provided by the language array
    if ($lang !== 'la' && $lang !== 'nb' && $lang !== 'to' && $lang !== 'nd' && $lang !== 'sh' && $lang !== 'cw') {
        $merged['diocese'] = get_diocese_branding();
        $merged['country'] = get_country_branding();
    }
    
    return $merged;
}

/**
 * Log an action to the audit trail
 */
function log_audit($user_id, $action, $table, $record_id, $details = '') {
    try {
        $sql = "INSERT INTO audit_logs (user_id, action_type, table_name, record_id, details) 
                VALUES (?, ?, ?, ?, ?)";
        db_query($sql, [$user_id ?: 0, $action, $table, $record_id ?: 0, $details]);
    } catch (Exception $e) {
        error_log("Audit log failure: " . $e->getMessage());
    }
    clear_rms_caches();
}

/**
 * Redirect to a specific page while guaranteeing session & auth cookie persistence
 */
function redirect($url) {
    if (preg_match('#^(dashboard|admin|sacraments|actions|auth|parishioners|profile|docs)/#i', $url)) {
        $url = get_base_url() . $url;
    }
    if (function_exists('rms_sync_db_to_cloud')) {
        rms_sync_db_to_cloud();
    }
    if (function_exists('sync_auth_cookie')) {
        sync_auth_cookie();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header("Location: $url");
    exit;
}

/**
 * Sanitize and force uppercase for canonical data
 */
function upper($string) {
    if (is_array($string)) return $string;
    return mb_strtoupper(trim((string)$string), 'UTF-8');
}

/**
 * Sanitize output data (Aliases for legacy)
 */
function h($string) {
    return htmlspecialchars((string)$string, ENT_QUOTES, 'UTF-8');
}
function e($string) { return h($string); }

/**
 * Log an action (Legacy Alias)
 */
function logAction($details, $table = 'system', $record_id = 0) {
    $user_id = $_SESSION['user_id'] ?? 0;
    log_audit($user_id, 'Action', $table, $record_id, $details);
}

/**
 * Flash messages (for success/error alerts)
 */
function set_flash($message, $type = 'success') {
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

/**
 * Get SQL fragment for parish identification (Isolation)
 * Returns AND parish_id = ? if not admin
 */
function get_parish_filter(&$params, $table_prefix = '', $column_name = 'parish_id') {
    if (is_admin()) {
        return "";
    }
    $params[] = $_SESSION['parish_id'];
    $column = !empty($table_prefix) ? "$table_prefix.$column_name" : $column_name;
    return " AND $column = ? ";
}

/**
 * Check if the user has specific access to a record from a parish
 * OBSOLETE: Use has_record_permission() for more granular status-aware checks
 */
function has_record_access($record_parish_id, $action = 'view') {
    if (!is_logged_in()) return false;
    
    $user_role = strtolower($_SESSION['role'] ?? '');
    $user_parish_id = $_SESSION['parish_id'] ?? null;

    // Admins and Chancellors have full access to everything
    if ($user_role === 'admin' || $user_role === 'chancellor') {
        return true;
    }

    // Parish owners
    if ($record_parish_id == $user_parish_id && !empty($user_parish_id)) {
        return true;
    }

    // Cross-parish view for clergy
    if ($action === 'view') {
        return (strpos($user_role, 'priest') !== false || strpos($user_role, 'deacon') !== false);
    }

    return false;
}

/**
 * Granular Permission Engine for Sacramental Records
 * @param array $record The database record row
 * @param string $action 'view', 'edit', 'print', 'verify', 'delete'
 */
function has_record_permission($record, $action = 'view') {
    if (!is_logged_in()) return false;
    
    $user_role = strtolower($_SESSION['role'] ?? '');
    $user_parish_id = $_SESSION['parish_id'] ?? null;
    $record_parish_id = $record['parish_id'] ?? ($record['current_parish_id'] ?? null);
    $status = $record['status'] ?? 'Verified';

    // 1. Super Admins
    if ($user_role === 'admin' || $user_role === 'chancellor') return true;

    // 2. Ownership Check (Same Parish)
    $is_owner = ($record_parish_id == $user_parish_id && !empty($user_parish_id));

    if (!$is_owner) {
        // Cross-parish rules: Priests/Deacons can view anything in the Diocese for verification
        if ($action === 'view') {
           return (strpos($user_role, 'priest') !== false || strpos($user_role, 'deacon') !== false);
        }
        return false;
    }

    // 3. Parish-Specific Rules
    switch ($action) {
        case 'view':
        case 'print':
            return true;

        case 'edit':
            // Parish editors (Priest, Deacon, Secretary) can correct typos/mistakes in their own parish
            return can_edit();

        case 'verify':
            // RULE: Only clergy can verify canonical data
            return ($user_role === 'priest' || $user_role === 'deacon');

        case 'delete':
            // Parish editors (Priest, Deacon, Secretary) can delete duplicate/mistaken entries in their own parish
            // All deletions are fully audit-logged with previous data preserved.
            return can_edit();

        default:
            return false;
    }
}

function display_flash() {
    if (isset($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        echo "<div class='alert alert-{$flash['type']}'>{$flash['message']}</div>";
    }
}

/**
 * Handle Session Timeout (Auto-Logout)
 */
function handle_session_timeout($timeout_seconds = 7200) { // 2 hours (for exhaustive archival tasks)
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $timeout_seconds)) {
        session_unset();
        session_destroy();
        if (function_exists('clear_auth_cookie')) {
            clear_auth_cookie();
        }
        header("Location: " . get_base_url() . "index.php?error=session_expired");
        exit;
    }
    $_SESSION['last_activity'] = time();
}

/**
 * Get Localized Label for Certificates
 */
function get_localized_label($key, $lang = 'en') {
    $translations = [
        'cert_title' => [
            'en' => 'Certificate of Baptism',
            'nd' => 'Isitifiketi Sokubhabhatidzwa',
            'sh' => 'Chitupa cheRubhabhatidzo',
            'nb' => 'Chitupa chombhabhatiso',
            'to' => 'Chitupa chaKubbapatizigwa',
            'cw' => 'Setifikeiti ya Ubatizo',
            'la' => 'Testimonium Baptismi'
        ],
        'marriage_cert_title' => [
            'en' => 'Certificate of Marriage',
            'nd' => 'Isitifiketi Somtshado',
            'sh' => 'Chitupa cheMuchato',
            'nb' => 'Chitupa chokulobolana kuchena',
            'to' => 'Chitupa chaLukwatano',
            'cw' => 'Setifikeiti ya Ukwati',
            'la' => 'Testimonium Matrimonii'
        ],
        'certify' => [
            'en' => 'This is to certify that',
            'nd' => 'Lokhu kuyafakaza ukuthi',
            'sh' => 'Izvi ndezvokupupura kuti',
            'nb' => 'Yozu zunosumikija kuti',
            'to' => 'Oolu ndilusalazyu lwakuti',
            'cw' => 'Izi ndi zotsimikizira kuti',
            'la' => 'His litteris testamur'
        ],
        'priest' => [
            'en' => 'Parish/Mission Priest',
            'nd' => 'Umphristi wePharishi/weMishoni',
            'sh' => 'Muprista weParishi/weMishoni',
            'nb' => 'Umpristi weParishi/weMishoni',
            'to' => 'Mupaili uulangania Parishi/Mishoni',
            'cw' => 'Mbusa wa Parishi/Mishoni',
            'la' => 'Parochus/Administrator Missionis'
        ],
        'full_name' => [
            'en' => 'Full Name',
            'nd' => 'Ibizo Elipheleleyo',
            'sh' => 'Zita rakazara',
            'nb' => 'Zina Izhele',
            'to' => 'Izina lyoonse',
            'cw' => 'Dzina lathunthu',
            'la' => 'Nomen Integrum'
        ],
        'date_of_birth' => [
            'en' => 'Date of Birth',
            'nd' => 'Usuku Lokuzalwa',
            'sh' => 'Zuva rokuzvarwa',
            'nb' => 'Izhuba lyokuzwalwa',
            'to' => 'Buzuba bwaKuzyalwa',
            'cw' => 'Tsiku loBadwa',
            'la' => 'Dies Nativitatis'
        ],
        'place_of_birth' => [
            'en' => 'Place of Birth',
            'nd' => 'INDAWO YOKUZALWA',
            'sh' => 'Nzvimbo yokuberekwa',
            'nb' => 'Butala bwa Kuzwalwa',
            'to' => 'Busena bwaKuzyalwa',
            'cw' => 'Malo a Badwa',
            'la' => 'Locus Nativitatis'
        ],
        'date_of_baptism' => [
            'en' => 'Date of Baptism',
            'nd' => 'Usuku Lokubhabhathizwa',
            'sh' => 'Zuva rerubhabhatidzo',
            'nb' => 'Izhuba lyoKubhabhatidzwa',
            'to' => 'Buzuba bwaKubbapatizigwa',
            'cw' => 'Tsiku la Ubatizo',
            'la' => 'Dies Baptismi'
        ],
        'register_ref' => [
            'en' => 'Register Ref',
            'nd' => 'Inkomba yeRejista',
            'sh' => 'Inkomba yeRejista',
            'nb' => 'Butala bwe Rejista',
            'to' => 'Inkomba yeRejista',
            'cw' => 'Inkomba yeRejista',
            'la' => 'Referentia Archivi'
        ],
        'date_of_marriage' => [
            'en' => 'Date of Marriage',
            'nd' => 'Usuku loMtshado',
            'sh' => 'Zuva remuchato',
            'nb' => 'Izhuba lyoLukwatano',
            'to' => 'Buzuba bwaLukwatano',
            'cw' => 'Tsiku la Ukwati',
            'la' => 'Dies Matrimonii'
        ],
        'minister_officiant' => [
            'en' => 'Minister of Sacraments/Officiant',
            'nd' => 'Umukhokheli / Umpristi',
            'sh' => 'Mupristi / Mushumiri',
            'nb' => 'Umpristi / Mushumiri',
            'to' => 'Mupaili',
            'cw' => 'Mbusa',
            'la' => 'Minister Sacramentorum'
        ],
        'witnesses' => [
            'en' => 'Witnesses',
            'nd' => 'Abafakazi',
            'sh' => 'Zvapupu',
            'nb' => 'Bakamboni',
            'to' => 'Bakamboni',
            'cw' => 'Mboni',
            'la' => 'Testes'
        ],
        'date_of_confirmation' => [
            'en' => 'Date of Confirmation',
            'nd' => 'Usuku lokuNcinciswa',
            'sh' => 'Zuva reSimbiso',
            'nb' => 'Izhuba lyoZizhibizho',
            'to' => 'Buzuba bwaZizhibizho',
            'cw' => 'Tsiku la Simbiso',
            'la' => 'Dies Confirmationis'
        ],
        'sponsor' => [
            'en' => 'Sponsor',
            'nd' => 'Umsekeli',
            'sh' => 'Muperekedzi',
            'nb' => 'Mukuzhi',
            'to' => 'Mukuzhi',
            'cw' => 'Sponsor',
            'la' => 'Patrinus'
        ],
        'date_of_death' => [
            'en' => 'Date of Death',
            'nd' => 'Usuku lokuFa',
            'sh' => 'Zuva rekufa',
            'nb' => 'Izhuba lyoKufa',
            'to' => 'Buzuba bwaKufwa',
            'cw' => 'Tsiku loMwalira',
            'la' => 'Dies Obitus'
        ],
        'place_of_burial' => [
            'en' => 'Place of Burial',
            'nd' => 'Indawo yokuGatshwa',
            'sh' => 'Nzvimbo yokuvigwa',
            'nb' => 'Butala bwoKuzhalwa',
            'to' => 'Busena bwaKuzhalwa',
            'cw' => 'Malo o Ikhwa',
            'la' => 'Locus Sepulturae'
        ],
        'father' => [
            'en' => 'Father',
            'nd' => 'Uyise',
            'sh' => 'Baba',
            'nb' => 'Dade',
            'to' => 'Ba-tata',
            'cw' => 'Atate',
            'la' => 'Pater'
        ],
        'mother' => [
            'en' => 'Mother',
            'nd' => 'Unina',
            'sh' => 'Mai',
            'nb' => 'Amai',
            'to' => 'Ba-mama',
            'cw' => 'Amayi',
            'la' => 'Mater'
        ],
        'godparents' => [
            'en' => 'Godparents',
            'nd' => 'Abafakazi',
            'sh' => 'Vabereki veMweya',
            'nb' => 'Bazwali boMpepo',
            'to' => 'Bakamboni',
            'cw' => 'Ankhoswe',
            'la' => 'Patrini'
        ],
        'minister' => [
            'en' => 'Minister of Sacraments/Priest',
            'nd' => 'Umpristi',
            'sh' => 'Mupristi',
            'nb' => 'Umpristi',
            'to' => 'Mupaili',
            'cw' => 'Mbusa',
            'la' => 'Sacerdos/Minister'
        ],
        'parish' => [
            'en' => 'Parish/Mission',
            'nd' => 'Ipharishi/iMishoni',
            'sh' => 'Parishi/Mishoni',
            'nb' => 'Parishi/Mishoni',
            'to' => 'Parishi/Mishoni',
            'cw' => 'Parishi/Mishoni',
            'la' => 'Paroecia/Missio'
        ],
        'notations_title' => [
            'en' => 'Subsequent Sacramental Notations (Canon 535)',
            'nd' => 'Imibhalo Yeluvuko Lwemizila (Canon 535)',
            'sh' => 'Zviziviso zveMweya (Canon 535)',
            'nb' => 'Zizhibizho zhoMuyo (Canon 535)',
            'to' => 'Bakamboni baMuuya (Canon 535)',
            'cw' => 'Zidziwitso za Sakramenti (Canon 535)',
            'la' => 'Adnotationes Sacramentalium (Canon 535)'
        ],
        'official_notice' => [
            'en' => 'This document is an official extract from the Diocesan Parochial Registers.',
            'nd' => 'Leli phepha liyisiqalo esisemthethweni esivela emizileni yeDiocese.',
            'sh' => 'Gwaro iri chiratidzo chechokwadi chinobva mumanyorerwo eDiocese.',
            'nb' => 'Phepala ili nelyechizhibizho choKuZhinji choMuParishi.',
            'to' => 'Pepa eli nelyabukkamboni bwakasilumamba bwaParish.',
            'cw' => 'Chikalata ichi ndi umbono weniweni wochokera m`mabuku a Parish.',
            'la' => 'Hoc documentum est extractum authenticum ex Registris Paroecialibus Dioecesanis.'
        ],
        'no_notations' => [
            'en' => '[No subsequent notations recorded at time of issue]',
            'nd' => '[Akula mi-bhalo eyengeziweyo ngalesi sikhathi]',
            'sh' => '[Hapana zvimwe zvakanyorwa panguva ino]',
            'nb' => '[Akuna zizhibizho zhomuyo panguva iyi]',
            'to' => '[Taakuna bakamboni baMuuya kuciindi niciputudwa]',
            'cw' => '[Palibe zidziwitso zina pakanthawi kano]',
            'la' => '[Nullae adnotationes inscriptae sunt ad praesens]'
        ]
    ];

    return $translations[$key][$lang] ?? ($translations[$key]['en'] ?? $key);
}

/**
 * Generic Audit Log Helper (supports both 4-arg and 5-arg signatures)
 */
function log_action($action, $table = null, $id = null, $details = null, $extra_details = null) {
    if (is_numeric($action) && $table !== null) {
        // Called as log_action($user_id, $action, $table, $id, $details)
        $user_id = (int)$action;
        $action_type = (string)$table;
        $table_name = (string)$id;
        $record_id = is_numeric($details) ? (int)$details : 0;
        $log_details = $extra_details ?? '';
    } else {
        $user_id = $_SESSION['user_id'] ?? 0;
        $action_type = (string)$action;
        $table_name = (string)$table;
        $record_id = is_numeric($id) ? (int)$id : 0;
        $log_details = $details ?? '';
    }
    if (!$user_id) return;

    try {
        db_query("INSERT INTO audit_logs (user_id, action_type, table_name, record_id, details) VALUES (?, ?, ?, ?, ?)", 
            [$user_id, $action_type, $table_name, $record_id, $log_details]);
    } catch (Exception $e) {
        error_log("Log action failure: " . $e->getMessage());
    }
    clear_rms_caches();
}

/**
 * Generate a secure temporary password for new users or resets
 */
function generateTempPassword($length = 10) {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789!@#$';
    $password = '';
    $max = strlen($chars) - 1;
    for ($i = 0; $i < $length; $i++) {
        $password .= $chars[random_int(0, $max)];
    }
    return $password;
}

/**
 * Log access to sensitive canonical records (PNI, Clergy Dossiers, etc.)
 */
function log_sensitive_access($table_name, $record_id, $details = '') {
    log_action('SENSITIVE_VIEW', $table_name, $record_id, "Privileged Data Viewed: " . $details);
}

/**
 * Extract a friendly greeting name from a full name (e.g., "Fr. Vincent Banda" -> "Fr. Banda Vincent", "Vincent Banda" -> "Banda Vincent")
 */
function get_user_greeting_name($full_name) {
    $full_name = trim((string)$full_name);
    if (empty($full_name)) return 'Minister';
    
    // Specially handle the Bishop of Hwange
    if (strpos(strtolower($full_name), 'mabuza') !== false || strpos(strtolower($full_name), 'bishop') !== false) {
        return 'Rt. Rev. Raphael Mabuza Ncube';
    }
    
    // Specially handle Diocesan Administrator role/name
    if (strtolower($full_name) === 'diocesan' || strtolower($full_name) === 'diocesan admin' || strtolower($full_name) === 'diocesan administrator' || strtolower($full_name) === 'admin') {
        return 'Diocesan Administrator';
    }
    
    $parts = explode(' ', $full_name);
    // If it starts with common clerical/religious titles
    $titles = ['fr', 'fr.', 'father', 'msgr', 'msgr.', 'mons.', 'bishop', 'bp', 'bp.', 'sr', 'sr.', 'sister', 'deacon', 'rev', 'rev.', 'rev. fr.'];
    
    $title = '';
    if (count($parts) > 1 && in_array(strtolower($parts[0]), $titles)) {
        $title = $parts[0] . ' ';
        array_shift($parts); // Remove the title from parts
    }
    
    if (strtolower($parts[0]) === 'diocesan') {
        return 'Diocesan Administrator';
    }
    
    // Format other users as "Surname Firstname"
    if (count($parts) > 1) {
        $surname = array_pop($parts); // Extract last name/surname
        $firstname = implode(' ', $parts); // Combine remaining part as firstname
        return $title . $surname . ' ' . $firstname;
    }
    
    return $title . $parts[0];
}

/**
 * Generate verification URLs for certificates
 */
function get_certificate_verification_url($type, $id, $hash = '', $guid = '') {
    $current_host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1:8000';
    $host_only = explode(':', $current_host)[0];
    $is_local = in_array($host_only, ['localhost', '127.0.0.1', '::1']);
    
    // Configurable public base URL (fallback to Vercel production portal)
    $configured_base = getenv('RMS_PUBLIC_BASE_URL') ?: (getenv('VERIFICATION_BASE_URL') ?: '');
    $public_base = !empty($configured_base) ? rtrim($configured_base, '/') : 'https://hwange-diocesan-sacramental-rms.vercel.app';
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https://' : 'http://';
    
    $base_for_qr = $is_local ? $public_base : ($protocol . $current_host);
    $base_for_click = $protocol . $current_host;
    
    // Optimize QR code data payload for fast smartphone camera detection:
    // If $guid is provided, it is globally unique and significantly reduces the QR matrix size for rapid recognition.
    $params = [];
    if (!empty($guid)) {
        $params['guid'] = $guid;
        if (!empty($type)) $params['type'] = $type;
    } else {
        $params['type'] = $type;
        $params['id']   = $id;
        if (!empty($hash)) $params['hash'] = $hash;
    }
    $query = http_build_query($params);
    
    return [
        'qr_url'    => $base_for_qr . '/verify.php?' . $query,
        'click_url' => $base_for_click . '/verify.php?' . $query
    ];
}



