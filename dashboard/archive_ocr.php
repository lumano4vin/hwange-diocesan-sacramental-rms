<?php
/**
 * Hwange Diocese Records Management System (RMS)
 * Historical Digital Archive — AI Vision Register Extractor & Batch Review
 *
 * Upload scanned handwritten register pages (PDF or images), extract ALL
 * entries automatically via Gemini Vision, review highlighted uncertain
 * fields side-by-side, and batch-commit the entire page in one click.
 */

require_once '../includes/db.php';
require_once '../includes/functions.php';

// Protect the page - Authorized sacramental editors (Admin, Chancellor, Priest, Deacon, Secretary)
require_editor();

$ocr_is_admin = is_admin();
$user_parish_id = intval($_SESSION['parish_id'] ?? 0);
if ($ocr_is_admin) {
    $parishes = db_fetchAll("SELECT parish_id, parish_name FROM parishes ORDER BY parish_name ASC");
} else {
    $parishes = db_fetchAll("SELECT parish_id, parish_name FROM parishes WHERE parish_id = ? ORDER BY parish_name ASC", [$user_parish_id]);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AI Register Scanner & Archive OCR - Hwange Diocese RMS</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=1.6">
    <link rel="stylesheet" href="../assets/css/responsive.css?v=1.1">
    <link href="https://fonts.googleapis.com/css2?family=Cinzel+Decorative:wght@700&family=Inter:wght@400;500;600;700&family=Outfit:wght@500;700;800&display=swap" rel="stylesheet">
    <script type="module" src="https://unpkg.com/ionicons@7.1.0/dist/ionicons/ionicons.esm.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
    <style>
        .archive-layout {
            display: grid;
            grid-template-columns: 44% 56%;
            height: calc(100vh - 125px);
            min-height: 620px;
            gap: 1rem;
            padding: 0.75rem 1rem 1rem 1rem;
        }
        @media (max-width: 1100px) {
            .archive-layout { grid-template-columns: 1fr; height: auto; }
            .viewer-panel { min-height: 440px; }
        }

        /* Left Pane: Lightbox */
        .viewer-panel {
            background: #020617;
            border-radius: 18px;
            position: relative;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
            border: 1px solid rgba(255,255,255,0.08);
            box-shadow: inset 0 0 50px rgba(0,0,0,0.6);
            cursor: grab;
        }
        .viewer-panel.drag-over {
            border: 2px dashed var(--accent);
            background: rgba(56, 189, 248, 0.06);
        }
        .viewer-panel:active { cursor: grabbing; }

        .helper-badge {
            position: absolute;
            top: 14px;
            left: 14px;
            z-index: 15;
            font-size: 0.65rem;
            font-weight: 800;
            letter-spacing: 1.2px;
            padding: 5px 10px;
            border-radius: 8px;
            background: rgba(15, 23, 42, 0.85);
            border: 1px solid rgba(255,255,255,0.1);
            color: var(--accent);
            backdrop-filter: blur(8px);
        }
        .page-nav-badge {
            position: absolute;
            top: 14px;
            right: 14px;
            z-index: 15;
            display: none;
            align-items: center;
            gap: 6px;
            background: rgba(15, 23, 42, 0.9);
            border: 1px solid rgba(255,255,255,0.12);
            padding: 4px 8px;
            border-radius: 10px;
            backdrop-filter: blur(8px);
            font-size: 0.75rem;
            color: #e2e8f0;
        }
        .page-nav-badge button {
            background: rgba(255,255,255,0.08);
            border: none;
            color: #fff;
            width: 26px;
            height: 26px;
            border-radius: 6px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .page-nav-badge button:hover:not(:disabled) { background: var(--accent); color: #000; }
        .page-nav-badge button:disabled { opacity: 0.35; cursor: not-allowed; }

        .upload-overlay {
            text-align: center;
            color: var(--text-muted);
            cursor: pointer;
            padding: 40px 24px;
            max-width: 360px;
            transition: all 0.25s ease;
        }
        .upload-overlay:hover { color: var(--accent); transform: scale(1.03); }
        .upload-overlay ion-icon { font-size: 3.8rem; margin-bottom: 1rem; color: var(--accent); filter: drop-shadow(0 0 12px rgba(56, 189, 248, 0.35)); }

        #ocr-image {
            max-width: 96%;
            max-height: 92%;
            display: none;
            transition: transform 0.08s ease-out, filter 0.2s ease;
            transform-origin: center center;
            box-shadow: 0 20px 50px rgba(0,0,0,0.65);
            user-select: none;
        }
        #ocr-image.ink-boost {
            filter: contrast(1.4) brightness(1.06) grayscale(0.4);
        }

        .ocr-progress {
            position: absolute;
            bottom: 0;
            left: 0;
            height: 5px;
            background: linear-gradient(90deg, var(--accent) 0%, #fbbf24 50%, #10b981 100%);
            transition: width 0.3s ease;
            z-index: 25;
        }
        .ocr-progress.indeterminate {
            width: 100% !important;
            background-size: 200% 100%;
            animation: shimmer 1.4s linear infinite;
        }
        @keyframes shimmer {
            0% { background-position: 200% 0; }
            100% { background-position: -200% 0; }
        }

        .viewer-controls {
            position: absolute;
            bottom: 16px;
            left: 50%;
            transform: translateX(-50%);
            display: none;
            gap: 6px;
            background: rgba(15, 23, 42, 0.88);
            padding: 6px 8px;
            border-radius: 12px;
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255,255,255,0.12);
            z-index: 15;
        }
        .control-btn {
            width: 34px;
            height: 34px;
            border-radius: 8px;
            border: none;
            background: rgba(255,255,255,0.06);
            color: #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.2s;
            font-size: 1.05rem;
        }
        .control-btn:hover, .control-btn.active { background: var(--accent); color: #000; }

        /* Right Pane: Batch Review Panel */
        .review-panel {
            background: rgba(15, 23, 42, 0.65);
            border-radius: 18px;
            border: 1px solid rgba(255,255,255,0.08);
            backdrop-filter: blur(20px);
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .review-config-bar {
            padding: 0.9rem 1.15rem;
            background: rgba(30, 41, 59, 0.65);
            border-bottom: 1px solid rgba(255,255,255,0.08);
            display: grid;
            grid-template-columns: 1.1fr 1.5fr 0.7fr 0.6fr;
            gap: 0.65rem;
            align-items: end;
        }
        .review-config-bar label {
            display: block;
            font-size: 0.65rem;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: var(--text-muted);
            font-weight: 700;
            margin-bottom: 4px;
        }
        .review-config-bar select,
        .review-config-bar input {
            width: 100%;
            padding: 0.48rem 0.65rem;
            border-radius: 8px;
            background: rgba(15, 23, 42, 0.85);
            border: 1px solid rgba(255,255,255,0.12);
            color: #f8fafc;
            font-size: 0.8rem;
        }
        .review-config-bar select:focus,
        .review-config-bar input:focus {
            outline: none;
            border-color: var(--accent);
        }

        .review-toolbar {
            padding: 0.6rem 1.15rem;
            background: rgba(15, 23, 42, 0.5);
            border-bottom: 1px solid rgba(255,255,255,0.06);
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            font-size: 0.76rem;
        }
        .stat-pills { display: flex; gap: 0.45rem; align-items: center; flex-wrap: wrap; }
        .stat-pill {
            padding: 3px 9px;
            border-radius: 999px;
            font-weight: 700;
            font-size: 0.7rem;
            background: rgba(255,255,255,0.07);
            color: #cbd5e1;
        }
        .stat-pill.amber { background: rgba(245, 158, 11, 0.16); color: #fbbf24; border: 1px solid rgba(245, 158, 11, 0.3); }
        .stat-pill.red   { background: rgba(239, 68, 68, 0.16); color: #f87171; border: 1px solid rgba(239, 68, 68, 0.3); }
        .stat-pill.green { background: rgba(16, 185, 129, 0.16); color: #34d399; border: 1px solid rgba(16, 185, 129, 0.3); }

        .toolbar-actions { display: flex; gap: 0.4rem; align-items: center; }
        .mini-btn {
            padding: 4px 10px;
            border-radius: 7px;
            border: 1px solid rgba(255,255,255,0.12);
            background: rgba(255,255,255,0.05);
            color: #e2e8f0;
            font-size: 0.72rem;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: 0.15s;
        }
        .mini-btn:hover { background: rgba(56, 189, 248, 0.18); border-color: var(--accent); color: #fff; }
        .mini-btn.active { background: var(--accent); color: #000; border-color: var(--accent); }

        .review-list {
            flex: 1;
            overflow-y: auto;
            padding: 0.9rem 1.1rem;
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
        }

        .empty-state {
            margin: auto;
            text-align: center;
            max-width: 420px;
            padding: 2rem 1rem;
            color: var(--text-muted);
        }
        .empty-state ion-icon { font-size: 3rem; color: var(--accent); opacity: 0.85; margin-bottom: 0.75rem; }
        .empty-state h4 { color: #f8fafc; font-family: 'Outfit', sans-serif; margin: 0 0 0.5rem 0; font-size: 1.05rem; }
        .empty-state p { font-size: 0.82rem; line-height: 1.55; margin: 0; }

        .api-warning-banner {
            display: none;
            margin: 0.75rem 1.1rem 0 1.1rem;
            padding: 0.7rem 0.9rem;
            border-radius: 10px;
            background: rgba(245, 158, 11, 0.12);
            border: 1px solid rgba(245, 158, 11, 0.35);
            color: #fde68a;
            font-size: 0.78rem;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
        }

        .page-notes-bar {
            display: none;
            margin: 0.6rem 1.1rem 0 1.1rem;
            padding: 0.55rem 0.85rem;
            border-radius: 9px;
            background: rgba(56, 189, 248, 0.08);
            border: 1px solid rgba(56, 189, 248, 0.22);
            color: #bae6fd;
            font-size: 0.74rem;
        }

        /* Individual Extracted Row Card */
        .record-card {
            background: rgba(30, 41, 59, 0.65);
            border: 1px solid rgba(255,255,255,0.09);
            border-radius: 12px;
            padding: 0.75rem 0.85rem;
            transition: border-color 0.2s, background 0.2s;
        }
        .record-card.needs-review { border-left: 3px solid #f59e0b; }
        .record-card.is-duplicate { border-left: 3px solid #ef4444; }
        .record-card.committed {
            background: rgba(16, 185, 129, 0.08);
            border-color: rgba(16, 185, 129, 0.35);
            opacity: 0.82;
        }
        .record-card.row-error {
            border-color: rgba(239, 68, 68, 0.6);
            background: rgba(239, 68, 68, 0.06);
        }

        .record-card-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            margin-bottom: 0.6rem;
            padding-bottom: 0.45rem;
            border-bottom: 1px solid rgba(255,255,255,0.06);
        }
        .record-card-title {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-weight: 700;
            font-size: 0.84rem;
            color: #f8fafc;
        }
        .record-card-title input[type="checkbox"] {
            width: 16px;
            height: 16px;
            accent-color: var(--accent);
            cursor: pointer;
        }
        .entry-badge {
            font-size: 0.66rem;
            font-weight: 800;
            padding: 2px 7px;
            border-radius: 6px;
            background: rgba(56, 189, 248, 0.14);
            color: var(--accent);
        }
        .conf-badge {
            font-size: 0.64rem;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 6px;
            text-transform: uppercase;
        }
        .conf-high   { background: rgba(16, 185, 129, 0.15); color: #34d399; }
        .conf-medium { background: rgba(245, 158, 11, 0.18); color: #fbbf24; }
        .conf-low    { background: rgba(239, 68, 68, 0.18); color: #f87171; }

        .dup-badge {
            font-size: 0.66rem;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 6px;
            background: rgba(239, 68, 68, 0.18);
            color: #fca5a5;
        }

        .row-fields-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 0.5rem;
        }
        @media (max-width: 1400px) {
            .row-fields-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        .field-cell label {
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 0.64rem;
            color: #94a3b8;
            font-weight: 600;
            margin-bottom: 3px;
        }
        .field-cell input,
        .field-cell select {
            width: 100%;
            padding: 0.36rem 0.5rem;
            border-radius: 6px;
            background: rgba(15, 23, 42, 0.78);
            border: 1px solid rgba(255,255,255,0.1);
            color: #f1f5f9;
            font-size: 0.77rem;
            transition: border-color 0.15s;
        }
        .field-cell input:focus,
        .field-cell select:focus {
            outline: none;
            border-color: var(--accent);
            background: rgba(15, 23, 42, 0.98);
        }
        .field-cell.uncertain input,
        .field-cell.uncertain select {
            border-color: #f59e0b;
            background: rgba(245, 158, 11, 0.09);
            box-shadow: 0 0 0 1px rgba(245, 158, 11, 0.25);
        }
        .field-cell.uncertain label { color: #fbbf24; }
        .field-cell.span-2 { grid-column: span 2; }

        .row-error-msg {
            margin-top: 0.45rem;
            font-size: 0.73rem;
            color: #fca5a5;
            font-weight: 600;
        }

        /* Sticky Footer */
        .review-footer {
            padding: 0.8rem 1.15rem;
            background: rgba(30, 41, 59, 0.85);
            border-top: 1px solid rgba(255,255,255,0.08);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
        }
        .commit-btn {
            padding: 0.7rem 1.4rem;
            border-radius: 10px;
            border: none;
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: #fff;
            font-weight: 800;
            font-size: 0.85rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            box-shadow: 0 6px 16px rgba(16, 185, 129, 0.28);
            transition: transform 0.15s, opacity 0.15s;
        }
        .commit-btn:hover:not(:disabled) { transform: translateY(-1px); }
        .commit-btn:disabled { opacity: 0.45; cursor: not-allowed; }

        /* Modal for API Key Setup */
        .modal-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(2, 6, 23, 0.78);
            backdrop-filter: blur(6px);
            z-index: 9999;
            align-items: center;
            justify-content: center;
            padding: 1rem;
        }
        .modal-backdrop.open { display: flex; }
        .modal-card {
            background: #0f172a;
            border: 1px solid rgba(255,255,255,0.14);
            border-radius: 16px;
            max-width: 480px;
            width: 100%;
            padding: 1.5rem;
            box-shadow: 0 25px 60px rgba(0,0,0,0.65);
        }
        .modal-card h3 { margin: 0 0 0.5rem 0; font-family: 'Outfit', sans-serif; color: #fff; display: flex; align-items: center; gap: 8px; }
        .modal-card p { font-size: 0.82rem; color: #94a3b8; line-height: 1.5; margin: 0 0 1rem 0; }
        .modal-card input[type="password"], .modal-card input[type="text"] {
            width: 100%;
            padding: 0.65rem 0.8rem;
            border-radius: 8px;
            background: #1e293b;
            border: 1px solid rgba(255,255,255,0.15);
            color: #fff;
            font-size: 0.85rem;
            margin-bottom: 0.85rem;
        }

        .key-status-dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #f59e0b;
            margin-right: 4px;
        }
        .key-status-dot.ready { background: #10b981; }

        .rotating { animation: rotate 1.2s linear infinite; }
        @keyframes rotate { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
    </style>
</head>
<body class="dashboard-body">
    <div class="dashboard-layout" id="app-layout">
        <?php include '../includes/sidebar.php'; ?>

        <main class="main-content">
            <?php
            $header_title = "AI Register Scanner & Archive OCR";
            $header_subtitle = "Upload handwritten register pages (PDF or photos) — AI extracts all rows into a quick review grid for one-click batch commit.";
            $additional_header_actions = '
                <div class="header-actions" style="display:flex; gap:8px; align-items:center;">
                    <button class="btn btn-secondary" onclick="openKeyModal()" id="key-settings-btn" style="background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.14); font-size:0.8rem;">
                        <span class="key-status-dot" id="key-status-dot"></span> AI Settings
                    </button>
                    <button class="btn btn-primary" onclick="extractCurrentPage()" id="ocr-btn" disabled style="background: var(--accent); color: #000; font-weight: 800; border: none;">
                        <ion-icon name="sparkles-outline"></ion-icon> Extract Page with AI
                    </button>
                </div>';
            include '../includes/header.php';
            ?>

            <div class="archive-layout">
                <!-- LEFT PANE: Register Page Lightbox (PDF & Image) -->
                <div class="viewer-panel" id="viewer"
                     onwheel="handleZoom(event)"
                     onmousedown="startDrag(event)"
                     onmousemove="doDrag(event)"
                     onmouseup="stopDrag()"
                     onmouseleave="stopDrag()">

                    <div class="helper-badge" id="viewer-badge">REGISTER LIGHTBOX</div>

                    <div class="page-nav-badge" id="pdf-page-nav">
                        <button type="button" id="prev-page-btn" onclick="changePdfPage(-1)" title="Previous Page">
                            <ion-icon name="chevron-back-outline"></ion-icon>
                        </button>
                        <span id="pdf-page-label">Page 1 / 1</span>
                        <button type="button" id="next-page-btn" onclick="changePdfPage(1)" title="Next Page">
                            <ion-icon name="chevron-forward-outline"></ion-icon>
                        </button>
                    </div>

                    <div class="ocr-progress" id="ocr-progress-bar" style="width: 0%;"></div>

                    <div class="upload-overlay" id="upload-prompt" onclick="document.getElementById('file-upload').click()">
                        <ion-icon name="document-attach-outline"></ion-icon>
                        <p style="font-weight: 700; font-size: 1.15rem; color:#f8fafc; margin-bottom: 6px;">Drop Register Scan or PDF</p>
                        <small style="opacity: 0.75; display:block; line-height:1.5;">
                            Supports multi-page <b>PDFs</b> &amp; <b>JPG / PNG / WebP</b> photos of handwritten parish registers.
                        </small>
                    </div>

                    <input type="file" id="file-upload" style="display: none;" accept="image/*,application/pdf,.pdf" onchange="handleFileSelect(event)">
                    <img id="ocr-image" src="" alt="Historical Register Page" draggable="false">

                    <div class="viewer-controls" id="viewer-controls">
                        <button type="button" class="control-btn" onclick="zoomIn()" title="Zoom In"><ion-icon name="add-outline"></ion-icon></button>
                        <button type="button" class="control-btn" onclick="zoomOut()" title="Zoom Out"><ion-icon name="remove-outline"></ion-icon></button>
                        <button type="button" class="control-btn" onclick="rotateImage()" title="Rotate 90°"><ion-icon name="sync-outline"></ion-icon></button>
                        <button type="button" class="control-btn" id="contrast-btn" onclick="toggleInkBoost()" title="Boost Ink Contrast"><ion-icon name="contrast-outline"></ion-icon></button>
                        <button type="button" class="control-btn" onclick="resetZoom()" title="Reset View"><ion-icon name="scan-outline"></ion-icon></button>
                        <button type="button" class="control-btn" onclick="document.getElementById('file-upload').click()" title="Upload Another File"><ion-icon name="cloud-upload-outline"></ion-icon></button>
                    </div>
                </div>

                <!-- RIGHT PANE: Batch Review & Approve Grid -->
                <div class="review-panel">
                    <!-- Page-Level Metadata Controls -->
                    <div class="review-config-bar">
                        <div>
                            <label>Register Type</label>
                            <select id="sacrament-type" onchange="onSacramentTypeChange()">
                                <option value="baptism">Baptism Register</option>
                                <option value="confirmation">Confirmation Register</option>
                                <option value="marriage">Marriage Register</option>
                                <option value="death">Death / Burial Register</option>
                            </select>
                        </div>
                        <div>
                            <label>Parish / Mission of Origin *</label>
                            <select id="parish-select" required <?php echo (!$ocr_is_admin && $user_parish_id > 0) ? 'disabled' : ''; ?>>
                                <?php if ($ocr_is_admin || empty($parishes)): ?>
                                    <option value="">Select Parish / Mission...</option>
                                <?php endif; ?>
                                <?php foreach ($parishes as $p): ?>
                                    <option value="<?php echo (int)$p['parish_id']; ?>" <?php echo (!$ocr_is_admin && (int)$p['parish_id'] === $user_parish_id) ? 'selected' : ''; ?>><?php echo h($p['parish_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label>Book #</label>
                            <input type="text" id="book-number" placeholder="e.g. Vol III">
                        </div>
                        <div>
                            <label>Page #</label>
                            <input type="text" id="page-number" placeholder="e.g. 42">
                        </div>
                    </div>

                    <!-- API Key Missing Banner -->
                    <div class="api-warning-banner" id="api-warning-banner">
                        <div>
                            <b style="color:#fbbf24;">Gemini Vision API Key Required:</b> Add a Gemini API key to enable automatic handwriting extraction.
                        </div>
                        <button type="button" class="mini-btn" style="border-color:#fbbf24; color:#fbbf24;" onclick="openKeyModal()">Configure Key</button>
                    </div>

                    <!-- AI Page Observations -->
                    <div class="page-notes-bar" id="page-notes-bar"></div>

                    <!-- Review Toolbar -->
                    <div class="review-toolbar">
                        <div class="stat-pills" id="stat-pills">
                            <span class="stat-pill" id="stat-total">0 entries</span>
                            <span class="stat-pill amber" id="stat-review" style="display:none;">0 to review</span>
                            <span class="stat-pill red" id="stat-dups" style="display:none;">0 duplicates</span>
                            <span class="stat-pill green" id="stat-saved" style="display:none;">0 committed</span>
                        </div>
                        <div class="toolbar-actions">
                            <button type="button" class="mini-btn active" id="filter-all-btn" onclick="setFilter('all')">All</button>
                            <button type="button" class="mini-btn" id="filter-review-btn" onclick="setFilter('review')">Needs Review</button>
                            <button type="button" class="mini-btn" onclick="toggleSelectAll()" title="Select / Deselect All">Toggle All</button>
                            <button type="button" class="mini-btn" onclick="addBlankRow()" title="Add a missed entry manually">+ Row</button>
                        </div>
                    </div>

                    <!-- Extracted Rows Container -->
                    <div class="review-list" id="review-list">
                        <div class="empty-state" id="empty-state">
                            <ion-icon name="sparkles-outline"></ion-icon>
                            <h4>Ready to Digitize Register Pages</h4>
                            <p>
                                1. Drop a scanned <b>PDF</b> or <b>photo</b> of a handwritten register page on the left.<br>
                                2. Choose the <b>Register Type</b> and <b>Parish</b> above.<br>
                                3. Click <b>Extract Page with AI</b> — every entry on the page will appear here pre-filled. Verify any amber-highlighted cells and commit the whole page in one click.
                            </p>
                        </div>
                    </div>

                    <!-- Sticky Commit Footer -->
                    <div class="review-footer">
                        <div style="font-size: 0.78rem; color: #94a3b8;">
                            <span id="selection-summary">No entries extracted yet</span>
                        </div>
                        <div style="display:flex; gap:8px; align-items:center;">
                            <button type="button" class="mini-btn" onclick="clearExtractedRows()" id="clear-rows-btn" style="display:none; padding: 0.55rem 0.9rem;">Clear List</button>
                            <button type="button" class="commit-btn" id="commit-btn" onclick="commitSelectedRecords()" disabled>
                                <ion-icon name="checkmark-done-outline"></ion-icon>
                                Commit Selected to Archive
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <?php include '../includes/privacy_footer.php'; ?>
        </main>
    </div>

    <!-- AI Settings Modal -->
    <div class="modal-backdrop" id="key-modal">
        <div class="modal-card">
            <h3><ion-icon name="key-outline" style="color:var(--accent);"></ion-icon> Gemini Vision AI Settings</h3>
            <p>
                Handwritten register extraction uses Google's <b>Gemini Vision</b> model to read cursive columns and tables automatically.
                Get a free API key at <a href="https://aistudio.google.com/apikey" target="_blank" style="color:var(--accent);">aistudio.google.com/apikey</a>.
            </p>
            <label style="display:block; font-size:0.72rem; color:#cbd5e1; font-weight:700; margin-bottom:5px;">GEMINI_API_KEY</label>
            <input type="password" id="gemini-key-input" placeholder="AIzaSy...">
            <div style="display:flex; gap:8px; flex-wrap:wrap; justify-content:flex-end;">
                <button type="button" class="mini-btn" onclick="closeKeyModal()" style="padding:0.55rem 1rem;">Cancel</button>
                <button type="button" class="mini-btn" onclick="saveSessionKey()" style="padding:0.55rem 1rem; border-color:var(--accent); color:var(--accent);">Use This Session</button>
                <button type="button" class="commit-btn" id="save-env-btn" onclick="saveServerKey()" style="padding:0.55rem 1.1rem; font-size:0.78rem;">Save to Server .env</button>
            </div>
        </div>
    </div>

    <script>
        // Configure PDF.js worker
        if (window.pdfjsLib) {
            pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
        }

        // --- State ---
        let scale = 1, rotation = 0, translateX = 0, translateY = 0;
        let isDragging = false, startX = 0, startY = 0;
        let pdfDoc = null, currentPdfPage = 1, totalPdfPages = 0;
        let currentImageDataUrl = '';
        let currentMimeType = 'image/jpeg';
        let extractedRows = [];
        let rowIdCounter = 1;
        let activeFilter = 'all';
        let serverKeyConfigured = false;

        const img = document.getElementById('ocr-image');
        const viewer = document.getElementById('viewer');

        // Field definitions per sacrament type
        const FIELD_SCHEMAS = {
            baptism: [
                { key: 'entry_number',       label: 'Entry #',       type: 'text' },
                { key: 'first_name',         label: 'First Name(s)*',type: 'text' },
                { key: 'last_name',          label: 'Surname*',      type: 'text' },
                { key: 'gender',             label: 'Gender',        type: 'select', options: ['', 'Male', 'Female'] },
                { key: 'dob',                label: 'Date of Birth', type: 'date' },
                { key: 'date_of_baptism',    label: 'Baptism Date*', type: 'date' },
                { key: 'place_of_birth',     label: 'Place of Birth',type: 'text' },
                { key: 'minister',           label: 'Minister',      type: 'text' },
                { key: 'father_name',        label: "Father's Name", type: 'text' },
                { key: 'mother_name',        label: "Mother's Name", type: 'text' },
                { key: 'mother_maiden_name', label: 'Mother Maiden', type: 'text' },
                { key: 'godparents',         label: 'Godparents',    type: 'text' },
                { key: 'marginal_notations', label: 'Margin Notes',  type: 'text', span: 2 }
            ],
            confirmation: [
                { key: 'entry_number',         label: 'Entry #',         type: 'text' },
                { key: 'first_name',           label: 'First Name(s)*',  type: 'text' },
                { key: 'last_name',            label: 'Surname*',        type: 'text' },
                { key: 'gender',               label: 'Gender',          type: 'select', options: ['', 'Male', 'Female'] },
                { key: 'dob',                  label: 'Date of Birth',   type: 'date' },
                { key: 'date_of_confirmation', label: 'Confirm. Date*',  type: 'date' },
                { key: 'sponsor',              label: 'Sponsor',         type: 'text' },
                { key: 'minister',             label: 'Bishop / Priest', type: 'text' }
            ],
            marriage: [
                { key: 'entry_number',     label: 'Entry #',        type: 'text' },
                { key: 'date_of_marriage', label: 'Marriage Date*', type: 'date' },
                { key: 'officiant',        label: 'Officiant',      type: 'text' },
                { key: 'witnesses',        label: 'Witnesses',      type: 'text' },
                { key: 'g_first_name',     label: 'Groom First*',   type: 'text' },
                { key: 'g_last_name',      label: 'Groom Surname*', type: 'text' },
                { key: 'g_dob',            label: 'Groom DOB',      type: 'date' },
                { key: 'b_first_name',     label: 'Bride First*',   type: 'text' },
                { key: 'b_last_name',      label: 'Bride Surname*', type: 'text' },
                { key: 'b_dob',            label: 'Bride DOB',      type: 'date' }
            ],
            death: [
                { key: 'entry_number',    label: 'Entry #',        type: 'text' },
                { key: 'first_name',      label: 'First Name(s)*', type: 'text' },
                { key: 'last_name',       label: 'Surname*',       type: 'text' },
                { key: 'gender',          label: 'Gender',         type: 'select', options: ['', 'Male', 'Female'] },
                { key: 'dob',             label: 'Date of Birth',  type: 'date' },
                { key: 'date_of_death',   label: 'Date of Death*', type: 'date' },
                { key: 'date_of_burial',  label: 'Burial Date',    type: 'date' },
                { key: 'place_of_burial', label: 'Place of Burial',type: 'text' },
                { key: 'minister',        label: 'Minister',       type: 'text' }
            ]
        };

        // --- Init: Check AI Configuration ---
        (async function checkAiStatus() {
            try {
                const res = await fetch('../actions/ocr_extract.php?action=status');
                const data = await res.json();
                serverKeyConfigured = !!data.configured;
                if (!data.env_writable) {
                    document.getElementById('save-env-btn').style.display = 'none';
                }
                updateKeyStatusUI();
            } catch (e) {
                console.warn('Could not check AI status:', e);
            }
        })();

        function getSessionApiKey() {
            return sessionStorage.getItem('hwange_gemini_key') || '';
        }

        function updateKeyStatusUI() {
            const hasKey = serverKeyConfigured || !!getSessionApiKey();
            document.getElementById('key-status-dot').classList.toggle('ready', hasKey);
            document.getElementById('api-warning-banner').style.display = hasKey ? 'none' : 'flex';
        }

        function openKeyModal() {
            document.getElementById('gemini-key-input').value = getSessionApiKey();
            document.getElementById('key-modal').classList.add('open');
        }
        function closeKeyModal() {
            document.getElementById('key-modal').classList.remove('open');
        }
        function saveSessionKey() {
            const k = document.getElementById('gemini-key-input').value.trim();
            if (!k) { notify('Please paste a valid Gemini API key.', 'error'); return; }
            sessionStorage.setItem('hwange_gemini_key', k);
            updateKeyStatusUI();
            closeKeyModal();
            notify('Gemini API key set for this session.', 'success');
        }
        async function saveServerKey() {
            const k = document.getElementById('gemini-key-input').value.trim();
            if (!k) { notify('Please paste a valid Gemini API key.', 'error'); return; }
            try {
                const res = await fetch('../actions/ocr_extract.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'save_api_key', api_key: k })
                });
                const data = await res.json();
                if (data.success) {
                    serverKeyConfigured = true;
                    sessionStorage.removeItem('hwange_gemini_key');
                    updateKeyStatusUI();
                    closeKeyModal();
                    notify('Gemini API key saved to server .env!', 'success');
                } else {
                    notify(data.error || 'Could not save to .env. Use "Use This Session" instead.', 'error');
                }
            } catch (e) {
                notify('Network error saving key.', 'error');
            }
        }

        // --- Drag & Drop Upload ---
        viewer.addEventListener('dragover', e => { e.preventDefault(); viewer.classList.add('drag-over'); });
        viewer.addEventListener('dragleave', () => viewer.classList.remove('drag-over'));
        viewer.addEventListener('drop', e => {
            e.preventDefault();
            viewer.classList.remove('drag-over');
            if (e.dataTransfer.files && e.dataTransfer.files[0]) {
                loadUploadedFile(e.dataTransfer.files[0]);
            }
        });

        function handleFileSelect(event) {
            const file = event.target.files[0];
            if (file) loadUploadedFile(file);
            event.target.value = '';
        }

        async function loadUploadedFile(file) {
            const isPdf = file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf');
            document.getElementById('viewer-badge').innerText = file.name.toUpperCase().slice(0, 32);

            if (isPdf) {
                if (!window.pdfjsLib) {
                    notify('PDF viewer library failed to load. Check internet connection.', 'error');
                    return;
                }
                const buffer = await file.arrayBuffer();
                pdfDoc = await pdfjsLib.getDocument({ data: buffer }).promise;
                totalPdfPages = pdfDoc.numPages;
                currentPdfPage = 1;
                document.getElementById('pdf-page-nav').style.display = 'flex';
                await renderPdfPage(currentPdfPage);
            } else {
                pdfDoc = null;
                totalPdfPages = 0;
                document.getElementById('pdf-page-nav').style.display = 'none';
                const reader = new FileReader();
                reader.onload = async () => {
                    // Normalize large images to crisp max 2200px JPEG for fast, accurate Vision upload
                    currentImageDataUrl = await resizeImageDataUrl(reader.result, 2200);
                    currentMimeType = 'image/jpeg';
                    showImageInLightbox(currentImageDataUrl);
                };
                reader.readAsDataURL(file);
            }
        }

        async function renderPdfPage(pageNum) {
            if (!pdfDoc) return;
            const page = await pdfDoc.getPage(pageNum);
            const viewport = page.getViewport({ scale: 2.0 });
            const canvas = document.createElement('canvas');
            canvas.width = viewport.width;
            canvas.height = viewport.height;
            const ctx = canvas.getContext('2d');
            await page.render({ canvasContext: ctx, viewport }).promise;

            currentImageDataUrl = canvas.toDataURL('image/jpeg', 0.9);
            currentMimeType = 'image/jpeg';
            showImageInLightbox(currentImageDataUrl);

            document.getElementById('pdf-page-label').innerText = `Page ${pageNum} / ${totalPdfPages}`;
            document.getElementById('prev-page-btn').disabled = pageNum <= 1;
            document.getElementById('next-page-btn').disabled = pageNum >= totalPdfPages;
        }

        async function changePdfPage(delta) {
            const target = currentPdfPage + delta;
            if (!pdfDoc || target < 1 || target > totalPdfPages) return;
            currentPdfPage = target;
            await renderPdfPage(currentPdfPage);
        }

        function resizeImageDataUrl(dataUrl, maxDim) {
            return new Promise(resolve => {
                const temp = new Image();
                temp.onload = () => {
                    let w = temp.width, h = temp.height;
                    if (w > maxDim || h > maxDim) {
                        const ratio = Math.min(maxDim / w, maxDim / h);
                        w = Math.round(w * ratio);
                        h = Math.round(h * ratio);
                    }
                    const c = document.createElement('canvas');
                    c.width = w; c.height = h;
                    c.getContext('2d').drawImage(temp, 0, 0, w, h);
                    resolve(c.toDataURL('image/jpeg', 0.9));
                };
                temp.src = dataUrl;
            });
        }

        function showImageInLightbox(src) {
            img.src = src;
            img.style.display = 'block';
            document.getElementById('upload-prompt').style.display = 'none';
            document.getElementById('viewer-controls').style.display = 'flex';
            document.getElementById('ocr-btn').disabled = false;
            resetZoom();
        }

        // --- Lightbox Zoom, Pan, Rotate, Ink Boost ---
        function handleZoom(e) {
            if (!currentImageDataUrl) return;
            e.preventDefault();
            const delta = e.deltaY > 0 ? 0.9 : 1.1;
            scale = Math.min(Math.max(0.25, scale * delta), 5);
            updateTransform();
        }
        function zoomIn()  { scale = Math.min(5, scale * 1.25); updateTransform(); }
        function zoomOut() { scale = Math.max(0.25, scale / 1.25); updateTransform(); }
        function rotateImage() { rotation = (rotation + 90) % 360; updateTransform(); }
        function toggleInkBoost() {
            img.classList.toggle('ink-boost');
            document.getElementById('contrast-btn').classList.toggle('active');
        }
        function resetZoom() { scale = 1; rotation = 0; translateX = 0; translateY = 0; updateTransform(); }
        function updateTransform() {
            img.style.transform = `translate(${translateX}px, ${translateY}px) scale(${scale}) rotate(${rotation}deg)`;
        }
        function startDrag(e) {
            if (e.button !== 0 || !currentImageDataUrl) return;
            if (e.target.closest('.viewer-controls') || e.target.closest('.page-nav-badge')) return;
            isDragging = true;
            startX = e.clientX - translateX;
            startY = e.clientY - translateY;
        }
        function doDrag(e) {
            if (!isDragging) return;
            translateX = e.clientX - startX;
            translateY = e.clientY - startY;
            updateTransform();
        }
        function stopDrag() { isDragging = false; }

        // --- Rotate image data if user rotated the scan before extracting ---
        function getOrientedImageDataUrl() {
            if (rotation === 0) return Promise.resolve(currentImageDataUrl);
            return new Promise(resolve => {
                const temp = new Image();
                temp.onload = () => {
                    const c = document.createElement('canvas');
                    const swap = (rotation === 90 || rotation === 270);
                    c.width  = swap ? temp.height : temp.width;
                    c.height = swap ? temp.width  : temp.height;
                    const ctx = c.getContext('2d');
                    ctx.translate(c.width / 2, c.height / 2);
                    ctx.rotate(rotation * Math.PI / 180);
                    ctx.drawImage(temp, -temp.width / 2, -temp.height / 2);
                    resolve(c.toDataURL('image/jpeg', 0.9));
                };
                temp.src = currentImageDataUrl;
            });
        }

        // --- AI Extraction Call ---
        async function extractCurrentPage() {
            if (!currentImageDataUrl) return;
            const btn = document.getElementById('ocr-btn');
            const progress = document.getElementById('ocr-progress-bar');
            const sacramentType = document.getElementById('sacrament-type').value;

            btn.disabled = true;
            btn.innerHTML = '<ion-icon name="sync-outline" class="rotating"></ion-icon> Reading Handwriting...';
            progress.classList.add('indeterminate');

            try {
                const orientedImage = await getOrientedImageDataUrl();
                const res = await fetch('../actions/ocr_extract.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        image_data: orientedImage,
                        mime_type: currentMimeType,
                        sacrament_type: sacramentType,
                        api_key: getSessionApiKey()
                    })
                });
                const data = await res.json();

                if (!data.success) {
                    if (data.needs_key) openKeyModal();
                    notify(data.error || 'AI extraction failed.', 'error');
                    return;
                }

                // Populate page-level Book # and Page # if detected
                if (data.register_book_number && !document.getElementById('book-number').value) {
                    document.getElementById('book-number').value = data.register_book_number;
                }
                if (data.page_number) {
                    document.getElementById('page-number').value = data.page_number;
                }
                // Try auto-matching Parish dropdown if not selected yet
                if (data.detected_parish && !document.getElementById('parish-select').value) {
                    autoMatchParish(data.detected_parish);
                }

                // Show AI page notes if any
                const notesBar = document.getElementById('page-notes-bar');
                if (data.page_notes) {
                    notesBar.innerHTML = `<b>AI Page Note:</b> ${escapeHtml(data.page_notes)}`;
                    notesBar.style.display = 'block';
                } else {
                    notesBar.style.display = 'none';
                }

                // Replace uncommitted rows with newly extracted rows
                const newRows = (data.records || []).map(r => ({
                    _row_id: rowIdCounter++,
                    _selected: !r.possible_duplicate,
                    _committed: false,
                    _record_id: null,
                    _error: '',
                    _sacrament_type: sacramentType,
                    ...r
                }));

                extractedRows = newRows;
                renderReviewList();

                if (newRows.length === 0) {
                    notify('No register entries were detected on this page. Try rotating or zooming/re-scanning.', 'error');
                } else {
                    notify(`Extracted ${newRows.length} entries! Review any amber fields and commit.`, 'success');
                }
            } catch (err) {
                console.error(err);
                notify('Network error while contacting AI extraction endpoint.', 'error');
            } finally {
                progress.classList.remove('indeterminate');
                progress.style.width = '0%';
                btn.disabled = false;
                btn.innerHTML = '<ion-icon name="sparkles-outline"></ion-icon> Extract Page with AI';
            }
        }

        function autoMatchParish(detectedName) {
            const sel = document.getElementById('parish-select');
            const needle = detectedName.toLowerCase();
            for (const opt of sel.options) {
                if (!opt.value) continue;
                const label = opt.text.toLowerCase();
                if (label.includes(needle) || needle.includes(label.split(' ')[0])) {
                    sel.value = opt.value;
                    break;
                }
            }
        }

        // --- Render Batch Review List ---
        function onSacramentTypeChange() {
            if (extractedRows.length > 0) {
                renderReviewList();
            }
        }

        function setFilter(mode) {
            activeFilter = mode;
            document.getElementById('filter-all-btn').classList.toggle('active', mode === 'all');
            document.getElementById('filter-review-btn').classList.toggle('active', mode === 'review');
            renderReviewList();
        }

        function rowNeedsReview(row) {
            return (row.confidence && row.confidence !== 'high') ||
                   (Array.isArray(row.uncertain_fields) && row.uncertain_fields.length > 0) ||
                   row.possible_duplicate;
        }

        function getRowTitle(row, type) {
            if (type === 'marriage') {
                const g = `${row.g_first_name || ''} ${row.g_last_name || ''}`.trim() || 'Groom';
                const b = `${row.b_first_name || ''} ${row.b_last_name || ''}`.trim() || 'Bride';
                return `${g} & ${b}`;
            }
            return `${row.first_name || ''} ${row.last_name || ''}`.trim() || 'Unnamed Entry';
        }

        function renderReviewList() {
            const listEl = document.getElementById('review-list');
            const clearBtn = document.getElementById('clear-rows-btn');
            const type = document.getElementById('sacrament-type').value;
            const schema = FIELD_SCHEMAS[type] || FIELD_SCHEMAS.baptism;

            if (extractedRows.length === 0) {
                clearBtn.style.display = 'none';
                listEl.innerHTML = `
                    <div class="empty-state">
                        <ion-icon name="sparkles-outline"></ion-icon>
                        <h4>Ready to Digitize Register Pages</h4>
                        <p>Upload a scanned <b>PDF</b> or <b>photo</b> on the left and click <b>Extract Page with AI</b> to populate all register rows automatically.</p>
                    </div>`;
                updateStats();
                return;
            }

            clearBtn.style.display = 'inline-flex';
            const visibleRows = activeFilter === 'review'
                ? extractedRows.filter(r => !r._committed && rowNeedsReview(r))
                : extractedRows;

            if (visibleRows.length === 0) {
                listEl.innerHTML = `<div class="empty-state"><h4>All Clear</h4><p>No rows match the "Needs Review" filter.</p></div>`;
                updateStats();
                return;
            }

            listEl.innerHTML = visibleRows.map((row, idx) => {
                const uncertain = new Set(Array.isArray(row.uncertain_fields) ? row.uncertain_fields : []);
                const conf = row.confidence || 'high';
                const cardClasses = ['record-card'];
                if (row._committed) cardClasses.push('committed');
                else if (row._error) cardClasses.push('row-error');
                else if (row.possible_duplicate) cardClasses.push('is-duplicate');
                else if (rowNeedsReview(row)) cardClasses.push('needs-review');

                const fieldsHtml = schema.map(f => {
                    const val = row[f.key] ?? '';
                    const isUnc = uncertain.has(f.key);
                    const cellCls = ['field-cell'];
                    if (isUnc && !row._committed) cellCls.push('uncertain');
                    if (f.span === 2) cellCls.push('span-2');

                    let inputHtml = '';
                    if (f.type === 'select') {
                        const opts = f.options.map(o => `<option value="${o}" ${val === o ? 'selected' : ''}>${o || '—'}</option>`).join('');
                        inputHtml = `<select onchange="updateField(${row._row_id}, '${f.key}', this.value)" ${row._committed ? 'disabled' : ''}>${opts}</select>`;
                    } else {
                        inputHtml = `<input type="${f.type}" value="${escapeAttr(val)}" oninput="updateField(${row._row_id}, '${f.key}', this.value)" ${row._committed ? 'disabled' : ''}>`;
                    }

                    return `
                        <div class="${cellCls.join(' ')}" ${isUnc ? 'title="AI was uncertain about this handwriting — verify against the scan"' : ''}>
                            <label>${f.label}${isUnc && !row._committed ? ' <span>?</span>' : ''}</label>
                            ${inputHtml}
                        </div>`;
                }).join('');

                return `
                    <div class="${cardClasses.join(' ')}" id="card-${row._row_id}">
                        <div class="record-card-header">
                            <div class="record-card-title">
                                <input type="checkbox" ${row._selected ? 'checked' : ''} ${row._committed ? 'disabled' : ''} onchange="toggleRowSelect(${row._row_id}, this.checked)">
                                <span class="entry-badge">#${escapeHtml(row.entry_number || (idx + 1))}</span>
                                <span id="title-${row._row_id}">${escapeHtml(getRowTitle(row, type))}</span>
                                ${row._committed
                                    ? `<span class="conf-badge conf-high">Committed #${row._record_id} ✓</span>`
                                    : `<span class="conf-badge conf-${conf}">${conf === 'high' ? 'High' : (conf === 'medium' ? 'Review' : 'Low')}</span>`
                                }
                                ${row.possible_duplicate && !row._committed
                                    ? `<span class="dup-badge" title="${escapeAttr(row.duplicate_info)}">Possible Duplicate</span>`
                                    : ''
                                }
                            </div>
                            ${!row._committed ? `
                                <button type="button" class="mini-btn" onclick="removeRow(${row._row_id})" title="Remove row" style="padding:2px 6px; color:#f87171;">
                                    <ion-icon name="trash-outline"></ion-icon>
                                </button>` : ''}
                        </div>
                        <div class="row-fields-grid">${fieldsHtml}</div>
                        ${row._error ? `<div class="row-error-msg">⚠ ${escapeHtml(row._error)}</div>` : ''}
                    </div>`;
            }).join('');

            updateStats();
        }

        function updateField(rowId, key, val) {
            const row = extractedRows.find(r => r._row_id === rowId);
            if (!row) return;
            row[key] = val;
            // Clear uncertain highlight once archivist manually edits the field
            if (Array.isArray(row.uncertain_fields)) {
                row.uncertain_fields = row.uncertain_fields.filter(k => k !== key);
            }
            const titleEl = document.getElementById(`title-${rowId}`);
            if (titleEl) {
                titleEl.innerText = getRowTitle(row, document.getElementById('sacrament-type').value);
            }
        }

        function toggleRowSelect(rowId, checked) {
            const row = extractedRows.find(r => r._row_id === rowId);
            if (row) row._selected = checked;
            updateStats();
        }

        function toggleSelectAll() {
            const pending = extractedRows.filter(r => !r._committed);
            const allSelected = pending.length > 0 && pending.every(r => r._selected);
            pending.forEach(r => r._selected = !allSelected);
            renderReviewList();
        }

        function removeRow(rowId) {
            extractedRows = extractedRows.filter(r => r._row_id !== rowId);
            renderReviewList();
        }

        function addBlankRow() {
            const type = document.getElementById('sacrament-type').value;
            extractedRows.push({
                _row_id: rowIdCounter++,
                _selected: true,
                _committed: false,
                _record_id: null,
                _error: '',
                _sacrament_type: type,
                confidence: 'high',
                uncertain_fields: []
            });
            setFilter('all');
            renderReviewList();
            const list = document.getElementById('review-list');
            list.scrollTop = list.scrollHeight;
        }

        function clearExtractedRows() {
            extractedRows = [];
            document.getElementById('page-notes-bar').style.display = 'none';
            renderReviewList();
        }

        function updateStats() {
            const total    = extractedRows.length;
            const saved    = extractedRows.filter(r => r._committed).length;
            const review   = extractedRows.filter(r => !r._committed && rowNeedsReview(r)).length;
            const dups     = extractedRows.filter(r => !r._committed && r.possible_duplicate).length;
            const selected = extractedRows.filter(r => !r._committed && r._selected).length;

            document.getElementById('stat-total').innerText = `${total} ${total === 1 ? 'entry' : 'entries'}`;

            const revEl = document.getElementById('stat-review');
            revEl.style.display = review > 0 ? 'inline-block' : 'none';
            revEl.innerText = `${review} to review`;

            const dupEl = document.getElementById('stat-dups');
            dupEl.style.display = dups > 0 ? 'inline-block' : 'none';
            dupEl.innerText = `${dups} duplicate${dups > 1 ? 's' : ''}`;

            const savEl = document.getElementById('stat-saved');
            savEl.style.display = saved > 0 ? 'inline-block' : 'none';
            savEl.innerText = `${saved} committed`;

            document.getElementById('selection-summary').innerText = total === 0
                ? 'No entries extracted yet'
                : `${selected} selected of ${total - saved} remaining`;

            const commitBtn = document.getElementById('commit-btn');
            commitBtn.disabled = selected === 0;
            commitBtn.innerHTML = `<ion-icon name="checkmark-done-outline"></ion-icon> Commit ${selected || ''} Selected to Archive`;
        }

        // --- Batch Commit Selected Rows ---
        async function commitSelectedRecords() {
            const parishId = document.getElementById('parish-select').value;
            if (!parishId) {
                notify('Please select a Parish / Mission of Origin before committing.', 'error');
                document.getElementById('parish-select').focus();
                return;
            }

            const toCommit = extractedRows.filter(r => !r._committed && r._selected);
            if (toCommit.length === 0) return;

            const btn = document.getElementById('commit-btn');
            btn.disabled = true;
            btn.innerHTML = '<ion-icon name="sync-outline" class="rotating"></ion-icon> Committing Batch...';

            try {
                const res = await fetch('../actions/save_archived_record.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        parish_id: parishId,
                        sacrament_type: document.getElementById('sacrament-type').value,
                        register_book_number: document.getElementById('book-number').value.trim(),
                        page_number: document.getElementById('page-number').value.trim(),
                        records: toCommit
                    })
                });
                const data = await res.json();

                if (Array.isArray(data.results)) {
                    for (const r of data.results) {
                        const row = extractedRows.find(x => x._row_id === r.row_id);
                        if (!row) continue;
                        if (r.success) {
                            row._committed = true;
                            row._selected = false;
                            row._record_id = r.record_id;
                            row._error = '';
                        } else {
                            row._error = r.error || 'Failed to save row.';
                        }
                    }
                }

                renderReviewList();

                if (data.saved_count > 0 && data.skipped_count === 0) {
                    notify(`Committed all ${data.saved_count} records to the Canonical Archive!`, 'success');
                } else if (data.saved_count > 0) {
                    notify(`Committed ${data.saved_count} records (${data.skipped_count} need attention).`, 'error');
                } else {
                    notify(data.error || 'No records were committed. Check highlighted row errors.', 'error');
                }
            } catch (err) {
                console.error(err);
                notify('Network error during batch commit.', 'error');
                updateStats();
            }
        }

        // --- Utilities ---
        function notify(msg, type) {
            if (typeof showToast === 'function') {
                showToast(msg, type);
            } else {
                alert(msg);
            }
        }
        function escapeHtml(str) {
            return String(str ?? '').replace(/[&<>"']/g, m => ({ '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[m]));
        }
        function escapeAttr(str) {
            return escapeHtml(str);
        }
    </script>
    <script src="../assets/js/main.js?v=1.6.2"></script>
</body>
</html>
