<?php
/**
 * Hwange Diocese Records Management System (RMS)
 * AI Vision Register Extraction Endpoint (Gemini Vision API)
 *
 * Extracts ALL structured sacramental entries from a scanned handwritten
 * or printed register page (image or PDF page) and checks for duplicates.
 */

require_once '../includes/db.php';
require_once '../includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in() || !can_edit()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized access. Sacramental editor privileges required.']);
    exit;
}

// Lightweight status check: GET api/ocr_extract.php?action=status
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'status') {
    $envKey = getenv('GEMINI_API_KEY') ?: '';
    $model  = getenv('GEMINI_OCR_MODEL') ?: 'gemini-2.5-flash';
    echo json_encode([
        'success'        => true,
        'configured'     => !empty($envKey),
        'model'          => $model,
        'env_writable'   => is_admin() && (is_writable(dirname(__DIR__) . '/.env') || (!file_exists(dirname(__DIR__) . '/.env') && is_writable(dirname(__DIR__)))),
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

$rawBody = file_get_contents('php://input');
$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    $payload = $_POST;
}

// Optional action: save API key to local .env (when running locally/portable - Admin only)
if (($payload['action'] ?? '') === 'save_api_key') {
    if (!is_admin()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Only Diocesan Administrators can modify the server-wide API key.']);
        exit;
    }
    $newKey = trim($payload['api_key'] ?? '');
    if (empty($newKey)) {
        echo json_encode(['success' => false, 'error' => 'API key cannot be empty.']);
        exit;
    }
    $envPath = dirname(__DIR__) . '/.env';
    if (!is_writable($envPath) && !(!file_exists($envPath) && is_writable(dirname(__DIR__)))) {
        echo json_encode([
            'success' => false,
            'error'   => 'Server .env file is read-only (e.g. serverless deployment). Set GEMINI_API_KEY in your hosting environment variables, or use session-only key mode.'
        ]);
        exit;
    }
    $lines = file_exists($envPath) ? file($envPath, FILE_IGNORE_NEW_LINES) : [];
    $updated = false;
    foreach ($lines as &$line) {
        if (preg_match('/^\s*GEMINI_API_KEY\s*=/', $line)) {
            $line = 'GEMINI_API_KEY=' . $newKey;
            $updated = true;
            break;
        }
    }
    unset($line);
    if (!$updated) {
        $lines[] = 'GEMINI_API_KEY=' . $newKey;
    }
    if (@file_put_contents($envPath, implode("\n", $lines) . "\n") === false) {
        echo json_encode(['success' => false, 'error' => 'Failed to write .env file.']);
        exit;
    }
    echo json_encode(['success' => true, 'message' => 'GEMINI_API_KEY saved to .env']);
    exit;
}

// --- Main Extraction Request ---
$apiKey = trim($payload['api_key'] ?? '') ?: (getenv('GEMINI_API_KEY') ?: '');
if (empty($apiKey)) {
    http_response_code(400);
    echo json_encode([
        'success'    => false,
        'needs_key'  => true,
        'error'      => 'GEMINI_API_KEY is not configured. Click "AI Settings" to add your Gemini API key.'
    ]);
    exit;
}

$sacramentType = strtolower(trim($payload['sacrament_type'] ?? 'baptism'));
$allowedTypes  = ['baptism', 'confirmation', 'marriage', 'death'];
if (!in_array($sacramentType, $allowedTypes, true)) {
    $sacramentType = 'baptism';
}

$imageData = $payload['image_data'] ?? '';
$mimeType  = trim($payload['mime_type'] ?? 'image/jpeg');

if (empty($imageData)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'No image or PDF page data provided.']);
    exit;
}

// Strip data URL prefix if present (e.g. "data:image/jpeg;base64,...")
if (preg_match('/^data:([^;]+);base64,(.+)$/s', $imageData, $m)) {
    $mimeType  = $m[1];
    $imageData = $m[2];
}
$imageData = preg_replace('/\s+/', '', $imageData);

// Build sacrament-specific structured extraction prompt
$schemaDescription = '';
switch ($sacramentType) {
    case 'baptism':
        $schemaDescription = <<<'TXT'
Each object in "records" MUST have these exact keys:
- "entry_number": string (register entry/serial number if shown, else "")
- "first_name": string (baptismal/given name(s) only, e.g. "John", "Maria Siphiwe")
- "last_name": string (family/surname only, e.g. "Moyo", "Ncube", "Dube"; if only a father's surname is visible, infer carefully or leave "")
- "gender": "Male" or "Female" (infer from name/Latin "filius"/"filia"/"natus"/"nata" if clear, else "")
- "dob": string in "YYYY-MM-DD" format (date of birth if written, else "")
- "place_of_birth": string (village/hospital/town if written, else "")
- "date_of_baptism": string in "YYYY-MM-DD" format (date of baptism; if year is at top of page, apply that year)
- "father_name": string (father's full name)
- "mother_name": string (mother's full name)
- "mother_maiden_name": string (mother's maiden surname if noted, e.g. "nee Ncube", else "")
- "godparents": string (godfather / godmother / sponsors, comma-separated)
- "minister": string (priest/deacon who baptized, e.g. "Rev. Fr. A. Dube")
- "marginal_notations": string (any notes written in the margin such as Confirmation, Marriage, or Death remarks, else "")
- "confidence": "high" | "medium" | "low"
- "uncertain_fields": array of field key names above where handwriting was ambiguous, faded, or partially guessed
TXT;
        break;

    case 'confirmation':
        $schemaDescription = <<<'TXT'
Each object in "records" MUST have these exact keys:
- "entry_number": string
- "first_name": string (given/baptismal + confirmation name(s))
- "last_name": string (surname)
- "gender": "Male" or "Female" (or "")
- "dob": string in "YYYY-MM-DD" format (if written, else "")
- "date_of_confirmation": string in "YYYY-MM-DD" format (if date is written once at top of page for a group confirmation, apply it to all rows)
- "sponsor": string (confirmation sponsor)
- "minister": string (confirming Bishop or Priest; if written once at top of page, apply to all rows)
- "notes": string (baptism parish/date or margin remarks if written, else "")
- "confidence": "high" | "medium" | "low"
- "uncertain_fields": array of field key names where handwriting was ambiguous or faded
TXT;
        break;

    case 'marriage':
        $schemaDescription = <<<'TXT'
Each object in "records" MUST have these exact keys:
- "entry_number": string
- "g_first_name": string (groom's given name(s))
- "g_last_name": string (groom's surname)
- "g_dob": string in "YYYY-MM-DD" format (groom's DOB if written, else "")
- "b_first_name": string (bride's given name(s))
- "b_last_name": string (bride's surname / maiden name)
- "b_dob": string in "YYYY-MM-DD" format (bride's DOB if written, else "")
- "date_of_marriage": string in "YYYY-MM-DD" format
- "officiant": string (priest/deacon officiating)
- "witnesses": string (witnesses names, comma-separated)
- "notes": string (dispensations, convalidation, or margin remarks if written, else "")
- "confidence": "high" | "medium" | "low"
- "uncertain_fields": array of field key names where handwriting was ambiguous or faded
TXT;
        break;

    case 'death':
        $schemaDescription = <<<'TXT'
Each object in "records" MUST have these exact keys:
- "entry_number": string
- "first_name": string (deceased's given name(s))
- "last_name": string (deceased's surname)
- "gender": "Male" or "Female" (or "")
- "dob": string in "YYYY-MM-DD" format (if DOB written, else "")
- "date_of_death": string in "YYYY-MM-DD" format
- "date_of_burial": string in "YYYY-MM-DD" format (if written, else "")
- "place_of_burial": string (cemetery/mission/village if written, else "")
- "minister": string (priest/deacon who conducted burial)
- "notes": string (age at death, cause, sacraments received, margin notes, else "")
- "confidence": "high" | "medium" | "low"
- "uncertain_fields": array of field key names where handwriting was ambiguous or faded
TXT;
        break;
}

$prompt = <<<PROMPT
You are an expert Catholic archival paleographer assisting the Roman Catholic Diocese of Hwange, Zimbabwe.
Analyze this scanned page from a physical {$sacramentType} register book (often handwritten in cursive, faded ink, tabular columns, or containing English, Latin, Ndebele, Tonga, Nambya, or Shona names).

Extract EVERY SINGLE entry/row visible on this page in top-to-bottom order. Do NOT skip rows, and do NOT invent entries that are not on the page.

Important archival rules:
1. If a header at the top of the page gives the Year, Month, Parish, Book Number, Page Number, or Minister/Bishop (common in group baptisms or confirmations) and individual rows use ditto marks (") or leave it blank, propagate that value down to each row.
2. Convert all dates to strict ISO "YYYY-MM-DD" format. If only day & month are shown, use the page's year. If a date is completely unreadable or missing, return "".
3. Separate First/Baptismal Name(s) from Surname carefully. Preserve authentic local spellings (e.g. Ndlovu, Moyo, Sibanda, Ncube, Mpofu, Dube, Nyoni, Muleya, Mudimba, Siamupa, etc.).
4. If a word or date is faint, smudged, or ambiguous, give your best reading AND include that field's key in "uncertain_fields", and set "confidence" to "medium" or "low".

Return ONLY a valid JSON object with this exact top-level structure:
{
  "register_book_number": "string (if visible in header/margin, else \"\")",
  "page_number": "string (if visible in corner/header, else \"\")",
  "detected_parish": "string (if parish/mission name is visible, else \"\")",
  "page_notes": "string (brief summary of page condition or handwriting observations)",
  "records": [ ... ]
}

{$schemaDescription}
PROMPT;

$model = getenv('GEMINI_OCR_MODEL') ?: 'gemini-2.5-flash';
$endpoint = "https://generativelanguage.googleapis.com/v1beta/models/" . rawurlencode($model) . ":generateContent?key=" . rawurlencode($apiKey);

$requestPayload = [
    'contents' => [
        [
            'parts' => [
                ['text' => $prompt],
                [
                    'inline_data' => [
                        'mime_type' => $mimeType,
                        'data'      => $imageData
                    ]
                ]
            ]
        ]
    ],
    'generationConfig' => [
        'temperature'      => 0.1,
        'responseMimeType' => 'application/json'
    ]
];

$jsonBody = json_encode($requestPayload);

// Send HTTP request to Gemini API (cURL primary, stream context fallback)
$httpStatus = 0;
$respBody   = '';
$curlErr    = '';

if (function_exists('curl_init')) {
    $ch = curl_init($endpoint);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_TIMEOUT, 90);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    $respBody   = curl_exec($ch);
    $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr    = curl_error($ch);
    curl_close($ch);
} else {
    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\n",
            'content'       => $jsonBody,
            'timeout'       => 90,
            'ignore_errors' => true
        ],
        'ssl' => [
            'verify_peer'      => false,
            'verify_peer_name' => false
        ]
    ]);
    $respBody = @file_get_contents($endpoint, false, $ctx);
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $hm)) {
        $httpStatus = (int)$hm[1];
    }
}

if ($respBody === false || $httpStatus === 0) {
    http_response_code(502);
    echo json_encode([
        'success' => false,
        'error'   => 'Could not reach Gemini Vision API. Check internet connection. ' . $curlErr
    ]);
    exit;
}

$apiJson = json_decode($respBody, true);
if ($httpStatus >= 400) {
    $apiMsg = $apiJson['error']['message'] ?? ('Gemini API returned HTTP ' . $httpStatus);
    http_response_code($httpStatus === 401 || $httpStatus === 403 ? 401 : 502);
    echo json_encode([
        'success' => false,
        'error'   => $apiMsg
    ]);
    exit;
}

$rawText = $apiJson['candidates'][0]['content']['parts'][0]['text'] ?? '';
if (empty($rawText)) {
    echo json_encode(['success' => false, 'error' => 'AI returned an empty response. Try a clearer scan or crop.']);
    exit;
}

// Strip markdown fences if model wrapped JSON
$cleanJson = trim($rawText);
if (preg_match('/^```(?:json)?\s*(.+?)\s*```$/s', $cleanJson, $fm)) {
    $cleanJson = $fm[1];
}

$extracted = json_decode($cleanJson, true);
if (!is_array($extracted) || !isset($extracted['records']) || !is_array($extracted['records'])) {
    echo json_encode([
        'success' => false,
        'error'   => 'AI response could not be parsed as structured register rows. Please retry.',
        'raw'     => substr($rawText, 0, 500)
    ]);
    exit;
}

// Enrich each extracted record with a lightweight duplicate check against the database
foreach ($extracted['records'] as &$rec) {
    $rec['possible_duplicate'] = false;
    $rec['duplicate_info']     = '';

    try {
        if ($sacramentType === 'marriage') {
            $gFirst = trim($rec['g_first_name'] ?? '');
            $gLast  = trim($rec['g_last_name'] ?? '');
            $bFirst = trim($rec['b_first_name'] ?? '');
            $bLast  = trim($rec['b_last_name'] ?? '');
            $mDate  = trim($rec['date_of_marriage'] ?? '');
            if ($gFirst !== '' && $bFirst !== '' && $mDate !== '') {
                $dup = db_fetch(
                    "SELECT m.marriage_id FROM marriages m
                     JOIN parishioners g ON m.groom_person_id = g.person_id
                     JOIN parishioners b ON m.bride_person_id = b.person_id
                     WHERE LOWER(g.first_name) = LOWER(?) AND LOWER(g.last_name) = LOWER(?)
                       AND LOWER(b.first_name) = LOWER(?) AND LOWER(b.last_name) = LOWER(?)
                       AND m.date_of_marriage = ? LIMIT 1",
                    [$gFirst, $gLast, $bFirst, $bLast, $mDate]
                );
                if ($dup) {
                    $rec['possible_duplicate'] = true;
                    $rec['duplicate_info']     = "Existing Marriage #{$dup['marriage_id']} on {$mDate}";
                }
            }
        } else {
            $fName = trim($rec['first_name'] ?? '');
            $lName = trim($rec['last_name'] ?? '');
            if ($fName !== '' && $lName !== '') {
                $tableMap = [
                    'baptism'      => ['baptisms', 'baptism_id', 'date_of_baptism'],
                    'confirmation' => ['confirmations', 'confirmation_id', 'date_of_confirmation'],
                    'death'        => ['deaths', 'death_id', 'date_of_death']
                ];
                list($tbl, $idCol, $dateCol) = $tableMap[$sacramentType];
                $evDate = trim($rec[$dateCol] ?? '');
                $dup = db_fetch(
                    "SELECT t.{$idCol} AS rec_id, t.{$dateCol} AS ev_date
                     FROM {$tbl} t
                     JOIN parishioners p ON t.person_id = p.person_id
                     WHERE LOWER(p.first_name) = LOWER(?) AND LOWER(p.last_name) = LOWER(?)
                     LIMIT 1",
                    [$fName, $lName]
                );
                if ($dup) {
                    $rec['possible_duplicate'] = true;
                    $rec['duplicate_info']     = "Matches existing {$sacramentType} #{$dup['rec_id']} ({$dup['ev_date']})";
                }
            }
        }
    } catch (Exception $e) {
        // Non-fatal: skip duplicate check on error
    }
}
unset($rec);

echo json_encode([
    'success'              => true,
    'model'                => $model,
    'sacrament_type'       => $sacramentType,
    'register_book_number' => $extracted['register_book_number'] ?? '',
    'page_number'          => $extracted['page_number'] ?? '',
    'detected_parish'      => $extracted['detected_parish'] ?? '',
    'page_notes'           => $extracted['page_notes'] ?? '',
    'records'              => $extracted['records']
]);
