<?php
/**
 * Hwange Diocese Records Management System (RMS)
 * Ordination & Profession Registry - Add Record
 */

require_once '../includes/db.php';
require_once '../includes/functions.php';

// Protect the page
require_login();

// Fetch parishes for dropdown
$parishes = db_fetchAll("SELECT parish_id, parish_name FROM parishes ORDER BY parish_name ASC");

// Smart Reference: Fetch last entry for this parish to suggest numbers
$parish_id = $_SESSION['parish_id'] ?? 1;
$suggested_book = 'Book 01';
$suggested_page = '1';
$suggested_entry = '1';

try {
    $last_ref = db_fetch("SELECT register_book_number, page_number, entry_number FROM ordinations_professions WHERE parish_id = ? ORDER BY record_id DESC LIMIT 1", [$parish_id]);
    
    if ($last_ref) {
        $suggested_book = $last_ref['register_book_number'] ?? 'Book 01';
        $suggested_page = $last_ref['page_number'] ?? '1';
        $last_entry = $last_ref['entry_number'] ?? '0';

        // Increment entry number
        if (preg_match('/(.*?)(\d+)$/', (string)$last_entry, $matches)) {
            $prefix = $matches[1];
            $number = (int)$matches[2] + 1;
            $suggested_entry = $prefix . str_pad($number, strlen($matches[2]), '0', STR_PAD_LEFT);
        } else if (is_numeric($last_entry)) {
            $suggested_entry = (int)$last_entry + 1;
        }
    }
} catch (Exception $e) {
    // Silence error to allow page to load with default values
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Ordination/Profession Record - Hwange Diocese RMS</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&family=Outfit:wght@500;700&display=swap" rel="stylesheet">
    <script type="module" src="https://unpkg.com/ionicons@7.1.0/dist/ionicons/ionicons.esm.js"></script>
    <script nomodule src="https://unpkg.com/ionicons@7.1.0/dist/ionicons/ionicons.js"></script>
</head>
<body class="dashboard-body">

    <div class="dashboard-layout" id="app-layout">
        
        <!-- Sidebar -->
        <?php include '../includes/sidebar.php'; ?>

        <!-- Main Content -->
        <main class="main-content">
            
            <?php 
                $header_title = "Record Ordination or Profession";
                $header_subtitle = "Enter the details for Holy Orders or Religious Vows.";
                $additional_header_actions = '
                    <a href="ordinations.php" class="btn btn-secondary" style="background: #334155 !important; color: #ffffff !important; border: 1px solid #475569 !important; font-weight: 700 !important; text-decoration: none !important;">
                        <ion-icon name="arrow-back-outline" style="color: #ffffff !important;"></ion-icon>
                        Back to List
                    </a>
                ';
                include '../includes/header.php'; 
            ?>


            <form action="../actions/save_ordination.php" method="POST" class="entry-form">
                
                <div class="form-grid">
                    
                    <!-- Section 1: Candidate -->
                    <div class="card bg-card section-card">
                        <div class="card-header">
                            <h3><ion-icon name="person-outline"></ion-icon> Candidate Details</h3>
                        </div>
                        <input type="hidden" name="person_id" id="person_id" value="">
                        <div class="form-group" style="position: relative;">
                            <label for="candidate_lookup">Link Existing Parishioner (Recommended)</label>
                            <input type="text" id="candidate_lookup" autocomplete="off" placeholder="Type name to search existing Baptism/Parishioner records...">
                            <div id="candidate_results" style="display: none; position: absolute; left: 0; right: 0; top: 100%; z-index: 50; background: #1e293b; border: 1px solid #38bdf8; border-radius: 0.5rem; max-height: 220px; overflow-y: auto; box-shadow: 0 12px 30px rgba(0,0,0,0.45);"></div>
                            <div id="linked_badge" style="display: none; margin-top: 6px; font-size: 0.78rem; color: #34d399; font-weight: 600;"></div>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label for="first_name">First Name(s)</label>
                                <input type="text" name="first_name" id="first_name" required placeholder="First name(s)">
                            </div>
                            <div class="form-group">
                                <label for="last_name">Last Name</label>
                                <input type="text" name="last_name" id="last_name" required>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="dob">Date of Birth</label>
                            <input type="date" name="dob" id="dob" required>
                        </div>
                    </div>

                    <!-- Section 2: Category & Type -->
                    <div class="card bg-card section-card">
                        <div class="card-header">
                            <h3><ion-icon name="ribbon-outline"></ion-icon> Event Type</h3>
                        </div>
                        <div class="form-group">
                            <label for="record_type">Category of Record</label>
                            <select name="record_type" id="record_type" required>
                                <option value="">Select Type...</option>
                                <option value="Diaconate">Diaconate (Holy Orders)</option>
                                <option value="Priesthood">Priesthood (Holy Orders)</option>
                                <option value="Episcopate">Episcopate (Bishop)</option>
                                <option value="First Vows">First Religious Profession</option>
                                <option value="Perpetual Profession">Perpetual profession of Vows</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="congregation">Religious Congregation (if any)</label>
                            <input type="text" name="congregation" id="congregation" placeholder="e.g., Dominican Sisters, SJ, etc.">
                        </div>
                        <div class="form-group">
                            <label for="new_title">New Canonical Title</label>
                            <select name="new_title" id="new_title" required>
                                <option value="">Select Title...</option>
                                <option value="Rev. Fr.">Rev. Fr. (Father)</option>
                                <option value="Rev.">Rev. (Deacon)</option>
                                <option value="Sr.">Sr. (Sister)</option>
                                <option value="Br.">Br. (Brother)</option>
                                <option value="Msgr.">Msgr. (Monsignor)</option>
                                <option value="Most Rev.">Most Rev. (Bishop)</option>
                            </select>
                        </div>
                    </div>

                    <!-- Section 3: Event Details -->
                    <div class="card bg-card section-card">
                        <div class="card-header">
                            <h3><ion-icon name="calendar-outline"></ion-icon> Sacrament / Vow Details</h3>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label for="event_date">Date of Event</label>
                                <input type="date" name="event_date" id="event_date" required>
                            </div>
                                <?php
                                $user_parish_id = $_SESSION['parish_id'] ?? null;
                                $user_parish_name = '';
                                if ($user_parish_id) {
                                    foreach ($parishes as $p) {
                                        if ($p['parish_id'] == $user_parish_id) {
                                            $user_parish_name = $p['parish_name'];
                                            break;
                                        }
                                    }
                                }
                                
                                $is_admin = ($_SESSION['role'] === 'admin' || $_SESSION['role'] === 'chancellor');
                                ?>
                                <div class="form-group">
                                    <label>Parish / Mission / Convent of Celebration</label>
                                    <?php if ($is_admin): 
                                        $parish_options = array_map(function($p) {
                                            return ['value' => (string)$p['parish_id'], 'text' => $p['parish_name']];
                                        }, $parishes);
                                        $options_json = htmlspecialchars(json_encode($parish_options), ENT_QUOTES, 'UTF-8');
                                    ?>
                                    <div class="searchable-select-container">
                                        <input type="text" class="searchable-input" placeholder="Type to search Parish/Mission..." 
                                               data-options='<?php echo $options_json; ?>'
                                               autocomplete="off" required>
                                        <input type="hidden" name="parish_id" id="parish_id" value="" required>
                                        <div class="search-select-results"></div>
                                    </div>
                                    <?php else: ?>
                                    <input type="text" value="<?php echo h($user_parish_name); ?>" readonly style="background: #1e293b; color: #94a3b8; cursor: not-allowed; border-color: #334155;">
                                    <input type="hidden" name="parish_id" value="<?php echo $user_parish_id; ?>">
                                    <?php endif; ?>
                                </div>
                        </div>
                        <div class="form-group">
                            <label for="celebrant_superior">Minister / Superior</label>
                            <input type="text" name="celebrant_superior" id="celebrant_superior" required placeholder="Bishop R.M.M. Ncube or Mother Superior">
                        </div>
                        <div class="form-group">
                            <label for="place">Specific Location (optional)</label>
                            <input type="text" name="place" id="place" placeholder="e.g., Regina Mundi Convent">
                        </div>
                    </div>

                    <!-- Section 4: Registry Ref -->
                    <div class="card bg-card section-card">
                        <div class="card-header">
                            <h3><ion-icon name="book-outline"></ion-icon> Register Reference</h3>
                        </div>
                        <div class="form-group">
                            <label for="reg_book">Register Book #</label>
                            <input type="text" name="reg_book" id="reg_book" value="<?php echo h($suggested_book); ?>" required>
                        </div>
                        <div class="form-row">
                            <div class="form-group">
                                <label for="reg_page">Page #</label>
                                <input type="text" name="reg_page" id="reg_page" value="<?php echo h($suggested_page); ?>" required>
                            </div>
                            <div class="form-group">
                                <label for="reg_entry">Entry #</label>
                                <input type="text" name="reg_entry" id="reg_entry" value="<?php echo h($suggested_entry); ?>" required>
                            </div>
                        </div>
                        
                        <div class="form-action-area" style="margin-top: auto;">
                            <button type="submit" class="btn btn-primary btn-large">
                                <ion-icon name="save-outline"></ion-icon>
                                Save Canonical Record
                            </button>
                        </div>
                    </div>

                </div>
            </form>

        </main>
    </div>

    <script src="../assets/js/main.js?v=1.6.2"></script>
    <script>
        (function() {
            const lookup = document.getElementById('candidate_lookup');
            const resultsBox = document.getElementById('candidate_results');
            const badge = document.getElementById('linked_badge');
            const personIdEl = document.getElementById('person_id');
            const firstEl = document.getElementById('first_name');
            const lastEl = document.getElementById('last_name');
            const dobEl = document.getElementById('dob');
            let timer = null;

            function clearLink() {
                personIdEl.value = '';
                badge.style.display = 'none';
            }

            [firstEl, lastEl, dobEl].forEach(el => el.addEventListener('input', clearLink));

            lookup.addEventListener('input', function() {
                const q = this.value.trim();
                clearTimeout(timer);
                if (q.length < 2) {
                    resultsBox.style.display = 'none';
                    return;
                }
                timer = setTimeout(async () => {
                    try {
                        const res = await fetch('../actions/search_parishioner.php?q=' + encodeURIComponent(q));
                        const items = await res.json();
                        if (!Array.isArray(items) || items.length === 0) {
                            resultsBox.innerHTML = '<div style="padding:10px; font-size:0.8rem; color:#94a3b8;">No existing parishioner found — fill fields below to create new profile.</div>';
                            resultsBox.style.display = 'block';
                            return;
                        }
                        resultsBox.innerHTML = items.map(p => `
                            <div class="lookup-item" data-id="${p.person_id}" data-first="${(p.first_name||'').replace(/"/g,'&quot;')}" data-last="${(p.last_name||'').replace(/"/g,'&quot;')}" data-dob="${p.dob||''}" data-bap="${p.has_baptism||0}"
                                 style="padding:10px 12px; cursor:pointer; border-bottom:1px solid rgba(255,255,255,0.06); font-size:0.85rem;">
                                <div style="font-weight:700; color:#f8fafc;">${p.first_name} ${p.last_name} ${Number(p.has_baptism) > 0 ? '<span style="color:#34d399; font-size:0.7rem; margin-left:6px;">● Baptized</span>' : ''}</div>
                                <div style="font-size:0.75rem; color:#94a3b8;">DOB: ${p.dob || 'Unknown'} • ${p.parish_name || 'Diocese of Hwange'}</div>
                            </div>
                        `).join('');
                        resultsBox.style.display = 'block';
                    } catch (e) {
                        resultsBox.style.display = 'none';
                    }
                }, 250);
            });

            resultsBox.addEventListener('click', function(e) {
                const item = e.target.closest('.lookup-item');
                if (!item) return;
                personIdEl.value = item.dataset.id;
                firstEl.value = item.dataset.first;
                lastEl.value = item.dataset.last;
                if (item.dataset.dob) dobEl.value = item.dataset.dob;
                lookup.value = item.dataset.first + ' ' + item.dataset.last;
                resultsBox.style.display = 'none';
                badge.innerHTML = '✓ Linked to existing parishioner #' + item.dataset.id + (Number(item.dataset.bap) > 0 ? ' (Baptismal notation will update automatically)' : '');
                badge.style.display = 'block';
            });

            document.addEventListener('click', function(e) {
                if (!e.target.closest('#candidate_lookup') && !e.target.closest('#candidate_results')) {
                    resultsBox.style.display = 'none';
                }
            });
        })();
    </script>
    <style>
        .entry-form { margin-top: 1rem; }
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(400px, 1fr)); gap: 1.5rem; }
        .section-card { height: 100%; display: flex; flex-direction: column; }
        .card-header h3 { display: flex; align-items: center; gap: 0.75rem; color: var(--accent); font-size: 1.1rem; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1rem; }
        .form-group { margin-bottom: 1.25rem; }
        .form-group label { display: block; font-size: 0.85rem; font-weight: 600; color: var(--text-muted); margin-bottom: 0.4rem; }
        .form-group input, .form-group select { width: 100%; padding: 0.8rem; background: #0f172a; border: 1px solid #334155; border-radius: 0.5rem; color: white; font-size: 0.95rem; }
        .btn-large { width: 100%; padding: 1.25rem; font-size: 1.1rem; }
        .form-action-area { padding-top: 1rem; }
    </style>
</body>
</html>
