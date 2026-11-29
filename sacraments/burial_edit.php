<?php
/**
 * Hwange Diocese Records Management System (RMS)
 * Edit Funeral/Death Record
 */
require_once '../includes/db.php';
require_once '../includes/functions.php';

require_login();

$id = $_GET['id'] ?? null;
if (!$id) {
    set_flash("Death ID is required for editing.", "error");
    redirect("burial_list.php");
}

$record = db_fetch("SELECT * FROM deaths WHERE death_id = ?", [$id]);

if (!$record) {
    set_flash("Canonical record not found.", "error");
    redirect("burial_list.php");
}

if (!has_record_permission($record, 'edit')) {
    set_flash("Access Denied: You do not have permission to edit this verified record.", "error");
    redirect("view_burial.php?id=" . $id);
}

$header_title = "Edit Death Record";
$header_subtitle = "Update canonical death and burial details.";

$user_parish_id = !is_admin() ? ($_SESSION['parish_id'] ?? null) : null;
if ($user_parish_id) {
    $parishioners = db_fetchAll("SELECT person_id, first_name, last_name FROM parishioners WHERE current_parish_id = ? OR person_id = ? ORDER BY last_name, first_name", [$user_parish_id, $record['person_id']]);
} else {
    $parishioners = db_fetchAll("SELECT person_id, first_name, last_name FROM parishioners ORDER BY last_name, first_name");
}
$parishes = db_fetchAll("SELECT parish_id, parish_name FROM parishes ORDER BY parish_name");

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $person_id = $_POST['person_id'] ?? null;
    $parish_id = $_POST['parish_id'] ?? null;
    $date_of_death = $_POST['date_of_death'] ?? '';
    $date_of_burial = $_POST['date_of_burial'] ?? '';
    $place_of_burial = $_POST['place_of_burial'] ?? '';
    $minister = $_POST['minister'] ?? '';
    $register_book = $_POST['register_book_number'] ?? '';
    $page_number = $_POST['page_number'] ?? '';
    $entry_number = $_POST['entry_number'] ?? '';
    $status = $_POST['status'] ?? 'Draft';

    if ($person_id && $parish_id && $date_of_death) {
        try {
            $sql = "UPDATE deaths SET 
                    person_id = ?, 
                    parish_id = ?, 
                    date_of_death = ?, 
                    date_of_burial = ?, 
                    place_of_burial = ?, 
                    minister = ?, 
                    register_book_number = ?, 
                    page_number = ?, 
                    entry_number = ?,
                    status = ?
                    WHERE death_id = ?";
            
            db_query($sql, [$person_id, $parish_id, $date_of_death, $date_of_burial, $place_of_burial, $minister, $register_book, $page_number, $entry_number, $status, $id]);
            
            log_audit($_SESSION['user_id'], 'UPDATE', 'deaths', $id, "Updated death record for id: $id");
            
            set_flash("Death record updated successfully.");
            redirect("view_burial.php?id=" . $id);
        } catch (Exception $e) {
            $error = "System Error: " . $e->getMessage();
        }
    } else {
        $error = "Please provide all required canonical information.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Death Record - Hwange Diocesan RMS</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=1.6">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&family=Outfit:wght@500;700;900&display=swap" rel="stylesheet">
    <script type="module" src="https://unpkg.com/ionicons@7.1.0/dist/ionicons/ionicons.esm.js"></script>
</head>
<body class="dashboard-body">

    <div class="dashboard-layout" id="app-layout">
        
        <?php include '../includes/sidebar.php'; ?>

        <main class="main-content">
            
            <?php include '../includes/header.php'; ?>
            
            <div class="content-body" style="padding: 2rem 0; max-width: 900px; margin: 0 auto;">
                
                <div class="action-bar" style="margin-bottom: 2rem;">
                    <a href="view_burial.php?id=<?php echo $id; ?>" class="btn btn-secondary" style="display: flex; width: max-content; align-items: center; gap: 8px;">
                        <ion-icon name="arrow-back-outline"></ion-icon> Cancel & Return
                    </a>
                </div>

                <div class="card bg-card" style="padding: 3rem; border-radius: 2rem; border: 1px solid rgba(255,255,255,0.05);">
                    
                    <?php if ($error): ?>
                        <div style="background: rgba(239, 68, 68, 0.1); border: 1px solid #ef4444; color: white; padding: 1rem; border-radius: 1rem; margin-bottom: 2rem; text-align: center;">
                            <?php echo h($error); ?>
                        </div>
                    <?php endif; ?>

                    <form action="" method="POST" class="premium-form">
                        
                        <div class="form-section" style="margin-bottom: 3rem;">
                            <h3 style="font-family: 'Outfit', sans-serif; font-size: 1.25rem; color: #94a3b8; margin-bottom: 1.5rem; display: flex; align-items: center; gap: 10px;">
                                <ion-icon name="person-outline"></ion-icon> Deceased Subject
                            </h3>
                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem;">
                                <div class="form-group">
                                    <label>Faithful Subject *</label>
                                    <select name="person_id" required class="input-field">
                                        <option value="">-- Select Parishioner --</option>
                                        <?php foreach ($parishioners as $p): ?>
                                            <option value="<?php echo $p['person_id']; ?>" <?php echo $record['person_id'] == $p['person_id'] ? 'selected' : ''; ?>>
                                                <?php echo h($p['last_name'] . ', ' . $p['first_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label>Parish/Mission of Record *</label>
                                    <select name="parish_id" required class="input-field">
                                        <option value="">-- Select Parish/Mission --</option>
                                        <?php foreach ($parishes as $pa): ?>
                                            <option value="<?php echo $pa['parish_id']; ?>" <?php echo $record['parish_id'] == $pa['parish_id'] ? 'selected' : ''; ?>><?php echo h($pa['parish_name']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div class="form-section" style="margin-bottom: 3rem;">
                            <h3 style="font-family: 'Outfit', sans-serif; font-size: 1.25rem; color: #94a3b8; margin-bottom: 1.5rem; display: flex; align-items: center; gap: 10px;">
                                <ion-icon name="calendar-outline"></ion-icon> Death & Burial Details
                            </h3>
                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem; margin-bottom: 1.5rem;">
                                <div class="form-group">
                                    <label>Date of Death *</label>
                                    <input type="date" name="date_of_death" id="date_of_death_edit" required value="<?php echo h($record['date_of_death']); ?>" class="input-field">
                                </div>
                                <div class="form-group">
                                    <label>Date of Burial</label>
                                    <input type="date" name="date_of_burial" value="<?php echo h($record['date_of_burial']); ?>" class="input-field">
                                </div>
                            </div>
                            <?php
                            // Fetch DOB for the person in this record (for age display)
                            $person_dob = db_fetch("SELECT dob FROM parishioners WHERE person_id = ?", [$record['person_id']])['dob'] ?? null;
                            $current_age = get_age($person_dob, $record['date_of_death']);
                            ?>
                            <!-- Age at Death Live Display -->
                            <div id="age-at-death-container" style="display:<?php echo ($person_dob && $record['date_of_death']) ? 'block' : 'none'; ?>; margin-bottom: 1.5rem;">
                                <label style="display: block; font-size: 0.75rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px; margin-bottom: 8px;">Calculated Age at Time of Death</label>
                                <div style="padding: 1rem; background: rgba(56,189,248,0.08); border: 1px solid rgba(56,189,248,0.4); border-radius: 12px; color: #38bdf8; font-weight: 700; font-size: 1.05rem; display: flex; align-items: center; gap: 0.6rem;">
                                    <ion-icon name="hourglass-outline"></ion-icon>
                                    <span id="age-at-death-value"><?php echo $current_age ? h($current_age) : '—'; ?></span>
                                </div>
                            </div>
                            <input type="hidden" id="person_dob_edit" value="<?php echo h($person_dob ?? ''); ?>">
                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem;">
                                <div class="form-group">
                                    <label>Place of Burial</label>
                                    <input type="text" name="place_of_burial" value="<?php echo h($record['place_of_burial']); ?>" class="input-field">
                                </div>
                                <div class="form-group">
                                    <label>Minister of Sacraments</label>
                                    <input type="text" name="minister" value="<?php echo h($record['minister']); ?>" class="input-field">
                                </div>
                            </div>
                        </div>

                        <div class="form-section" style="margin-bottom: 3rem;">
                            <h3 style="font-family: 'Outfit', sans-serif; font-size: 1.25rem; color: #94a3b8; margin-bottom: 1.5rem; display: flex; align-items: center; gap: 10px;">
                                <ion-icon name="archive-outline"></ion-icon> Registry & Status
                            </h3>
                            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 1.5rem; margin-bottom: 1.5rem;">
                                <div class="form-group">
                                    <label>Book Number *</label>
                                    <select name="register_book_number" required class="input-field">
                                        <option value="">-- Select Volume --</option>
                                        <?php 
                                        $vols = ['Volume I', 'Volume II', 'Volume III', 'Volume IV', 'Volume V', 'Volume VI', 'Volume VII', 'Volume VIII', 'Volume IX', 'Volume X'];
                                        foreach($vols as $vol): 
                                        ?>
                                            <option value="<?php echo $vol; ?>" <?php echo $record['register_book_number'] === $vol ? 'selected' : ''; ?>><?php echo $vol; ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label>Page (Optional)</label>
                                    <input type="number" name="page_number" min="1" value="<?php echo h($record['page_number']); ?>" class="input-field">
                                </div>
                                <div class="form-group">
                                    <label>Entry / Reg No. *</label>
                                    <input type="text" name="entry_number" list="entry_number_formats" required title="Choose or type your entry number format" placeholder="e.g. 1420 or 2026/045" style="width: 100%; padding: 1rem; background: rgba(0,0,0,0.3); border: 1px solid rgba(255,255,255,0.1); border-radius: 12px; color: white;">
                                    <datalist id="entry_number_formats">
                                        <option value="1420" label="General Continuous Number (e.g. 1420)">
                                        <option value="<?php echo date('Y'); ?>/001" label="Annual Notation (e.g. <?php echo date('Y'); ?>/001)">
                                        <option value="VOL I/14" label="Volume & Entry (e.g. VOL I/14)">
                                        <option value="REG-085" label="Prefix Notation (e.g. REG-085)">
                                    </datalist>
                                    <small style="display: block; margin-top: 4px; font-size: 0.72rem; color: var(--text-muted);">
                                        💡 Accepts General No. (e.g. <code>1420</code>), Annual (<code><?php echo date('Y'); ?>/045</code>), or Book codes.
                                    </small>" class="input-field">
                                </div>
                            </div>
                            <div class="form-group">
                                <label>Record Status</label>
                                <select name="status" class="input-field">
                                    <option value="Draft" <?php echo $record['status'] == 'Draft' ? 'selected' : ''; ?>>Draft (Pending Verification)</option>
                                    <option value="Verified" <?php echo $record['status'] == 'Verified' ? 'selected' : ''; ?>>Verified (Canonical Record)</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-footer" style="padding-top: 2rem; border-top: 1px solid rgba(255,255,255,0.05); display: flex; justify-content: flex-end; gap: 1rem;">
                            <button type="submit" class="btn btn-primary" style="background: #94a3b8; color: #fff; font-weight: 800; padding: 1.25rem 3rem; border-radius: 1rem; border: none; font-size: 1.1rem;">Save Death Updates</button>
                        </div>
                    </form>

                </div>

            </div>

        </main>
    </div>

    <script src="../assets/js/main.js?v=1.6.2"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const dodInput = document.getElementById('date_of_death_edit');
        const dobHidden = document.getElementById('person_dob_edit');
        const ageContainer = document.getElementById('age-at-death-container');
        const ageValue = document.getElementById('age-at-death-value');
        if (!dodInput || !dobHidden) return;

        function calcAge(dobStr, dodStr) {
            if (!dobStr || !dodStr) return null;
            const birth = new Date(dobStr);
            const death = new Date(dodStr);
            if (isNaN(birth) || isNaN(death) || death < birth) return null;
            let years = death.getFullYear() - birth.getFullYear();
            let months = death.getMonth() - birth.getMonth();
            let days = death.getDate() - birth.getDate();
            if (days < 0) { months--; days += new Date(death.getFullYear(), death.getMonth(), 0).getDate(); }
            if (months < 0) { years--; months += 12; }
            let parts = [];
            if (years >= 18) {
                parts.push(years + (years === 1 ? ' year' : ' years'));
            } else if (years >= 1) {
                parts.push(years + (years === 1 ? ' year' : ' years'));
                if (months > 0) parts.push(months + (months === 1 ? ' month' : ' months'));
            } else if (months > 0) {
                parts.push(months + (months === 1 ? ' month' : ' months'));
                if (days > 0) parts.push(days + (days === 1 ? ' day' : ' days'));
            } else {
                parts.push(days + (days === 1 ? ' day' : ' days'));
            }
            return parts.join(', ');
        }

        dodInput.addEventListener('change', function() {
            const dob = dobHidden.value;
            const dod = dodInput.value;
            const age = calcAge(dob, dod);
            if (age) {
                ageValue.textContent = age;
                ageContainer.style.display = 'block';
            } else {
                ageContainer.style.display = 'none';
            }
        });
    });
    </script>
</body>
</html>
