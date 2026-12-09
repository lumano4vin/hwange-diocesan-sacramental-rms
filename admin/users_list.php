<?php
/**
 * Hwange Diocese Records Management System (RMS)
 * User Management List - Modernized
 */
require_once '../includes/db.php';
require_once '../includes/functions.php';

// Protect the page - Only Admins can manage users
require_admin();
ensure_user_deactivation_columns();

// Header metadata
$header_title = "User Management";
$header_subtitle = "Manage Diocesan staff, Clergy, and Parish Secretary accounts.";

// Handle Deactivation / Reactivation with Reason (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['user_action'])) {
    $act = $_POST['user_action'];
    $target_id = (int)($_POST['user_id'] ?? 0);
    $target = $target_id > 0 ? db_fetch("SELECT user_id, full_name, role FROM users WHERE user_id = ?", [$target_id]) : null;

    if (!$target || $target_id === (int)$_SESSION['user_id']) {
        set_flash("Cannot modify your own account status.", "error");
        redirect("users_list.php");
    }

    if ($act === 'deactivate') {
        $reason_sel = trim($_POST['deactivation_reason'] ?? '');
        $reason_notes = trim($_POST['deactivation_notes'] ?? '');
        $full_reason = ($reason_sel !== '' && $reason_notes !== '')
            ? ($reason_sel . ' — ' . $reason_notes)
            : ($reason_sel ?: ($reason_notes ?: 'Deactivated by Admin'));

        db_query(
            "UPDATE users SET status = 'inactive', deactivation_reason = ?, deactivated_at = ?, deactivated_by = ? WHERE user_id = ?",
            [$full_reason, date('Y-m-d H:i:s'), $_SESSION['user_id'], $target_id]
        );
        log_audit($_SESSION['user_id'], 'DEACTIVATE', 'users', $target_id, "Deactivated {$target['full_name']}. Reason: {$full_reason}");
        set_flash("Account for <b>" . h($target['full_name']) . "</b> has been deactivated (" . h($full_reason) . ").", "warning");
        redirect("users_list.php");
    } elseif ($act === 'reactivate') {
        db_query(
            "UPDATE users SET status = 'active', deactivation_reason = NULL, deactivated_at = NULL, deactivated_by = NULL WHERE user_id = ?",
            [$target_id]
        );
        log_audit($_SESSION['user_id'], 'REACTIVATE', 'users', $target_id, "Reactivated {$target['full_name']}");
        set_flash("Account for <b>" . h($target['full_name']) . "</b> has been reactivated.", "success");
        redirect("users_list.php");
    }
}

// Legacy GET Deactivation fallback
if (isset($_GET['deactivate'])) {
    $id = (int)$_GET['deactivate'];
    if ($id != $_SESSION['user_id']) {
        db_query("UPDATE users SET status = 'inactive', deactivated_at = ?, deactivated_by = ? WHERE user_id = ?", [date('Y-m-d H:i:s'), $_SESSION['user_id'], $id]);
        set_flash("User account has been deactivated.", "warning");
    }
    redirect("users_list.php");
}

// Handle Permanent Deletion
if (isset($_GET['delete'])) {
    $id = $_GET['delete'];
    $target = db_fetch("SELECT role, full_name FROM users WHERE user_id = ?", [$id]);
    if ($target && $id != $_SESSION['user_id'] && $target['role'] !== 'admin') {
        db_query("DELETE FROM users WHERE user_id = ?", [$id]);
        set_flash("Account for <b>" . h($target['full_name']) . "</b> has been permanently deleted.", "warning");
    } else {
        set_flash("This account cannot be deleted.", "error");
    }
    redirect("users_list.php");
}

// Fetch all users with parish names
$users = db_fetchAll("
    SELECT u.*, pa.parish_name 
    FROM users u 
    LEFT JOIN parishes pa ON u.parish_id = pa.parish_id 
    ORDER BY u.role, u.username
");

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management - Hwange Diocesan RMS</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=1.6">
    <link rel="stylesheet" href="../assets/css/responsive.css?v=1.1">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&family=Outfit:wght@500;700;900&display=swap" rel="stylesheet">
    <script type="module" src="https://unpkg.com/ionicons@7.1.0/dist/ionicons/ionicons.esm.js"></script>
    <script nomodule src="https://unpkg.com/ionicons@7.1.0/dist/ionicons/ionicons.js"></script>
</head>
<body class="dashboard-body">

    <div class="dashboard-layout" id="app-layout">
        
        <?php include '../includes/sidebar.php'; ?>

        <!-- Main Content -->
        <main class="main-content">
            
            <!-- Header -->
            <?php include '../includes/header.php'; ?>
            
            <div class="content-body" style="padding: 2rem 0;">
                
                <div class="section-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; gap: 2rem;">
                    <div class="stats-brief" style="display: flex; align-items: center; gap: 2rem;">
                        <div class="stat-mini">
                            <span style="font-size: 1.5rem; font-weight: 900; color: var(--accent);"><?php echo count($users); ?></span>
                            <span style="font-size: 0.7rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px; margin-left: 8px;">Total Users</span>
                        </div>
                        <!-- Search Engine -->
                        <div class="search-wrapper" style="position: relative; width: 350px;">
                            <ion-icon name="search-outline" style="position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: var(--text-muted); font-size: 1.2rem;"></ion-icon>
                            <input type="text" id="userSearch" placeholder="Search by name, username, or email..." 
                                style="width: 100%; padding: 12px 15px 12px 45px; background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.1); border-radius: 12px; color: white; font-family: 'Inter'; font-size: 0.9rem; outline: none; transition: all 0.3s ease;">
                        </div>
                    </div>
                    <a href="../dashboard/add_user.php" class="btn btn-primary" style="display: flex; align-items: center; gap: 8px; font-weight: 800; white-space: nowrap;">
                        <ion-icon name="person-add-outline"></ion-icon> Create New Account
                    </a>
                </div>

                <div class="card bg-card no-padding overflow-hidden" style="border-radius: 1.5rem; border: 1px solid rgba(255,255,255,0.05); backdrop-filter: blur(20px);">
                    <div class="table-responsive">
                        <table class="data-table" style="width: 100%; border-collapse: collapse;">
                            <thead>
                                <tr style="background: rgba(255,255,255,0.02); text-align: left;">
                                    <th style="padding: 1.25rem 2rem; font-size: 0.75rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px;">User Identity</th>
                                    <th style="padding: 1.25rem 2rem; font-size: 0.75rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px;">Security Role</th>
                                    <th style="padding: 1.25rem 2rem; font-size: 0.75rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px;">Assignment</th>
                                    <th style="padding: 1.25rem 2rem; font-size: 0.75rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px;">Last Active</th>
                                    <th style="padding: 1.25rem 2rem; font-size: 0.75rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px;">Status</th>
                                    <th style="padding: 1.25rem 2rem; font-size: 0.75rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($users as $user): ?>
                                    <tr style="border-bottom: 1px solid rgba(255,255,255,0.03); transition: background 0.3s;" onmouseover="this.style.background='rgba(255,255,255,0.02)'" onmouseout="this.style.background='transparent'">
                                        <td style="padding: 1.25rem 2rem;">
                                            <div style="font-weight: 700; color: white;"><?php echo h($user['full_name']); ?></div>
                                            <div style="font-size: 0.75rem; color: var(--accent);"><?php echo h($user['username']); ?> • <?php echo h($user['email']); ?></div>
                                        </td>
                                        <td style="padding: 1.25rem 2rem;">
                                            <span style="font-size: 0.8rem; font-weight: 600; color: white; background: rgba(255,255,255,0.05); padding: 4px 10px; border-radius: 6px; text-transform: capitalize;">
                                                <?php echo h($user['role']); ?>
                                            </span>
                                        </td>
                                        <td style="padding: 1.25rem 2rem; font-size: 0.9rem; color: var(--text-muted);">
                                            <?php echo $user['parish_name'] ? h($user['parish_name']) : 'Diocesan Curia'; ?>
                                        </td>
                                        <td style="padding: 1.25rem 2rem; font-size: 0.85rem; color: var(--text-muted);">
                                            <?php echo $user['last_login'] ? date('d M, H:i', strtotime($user['last_login'])) : 'Never'; ?>
                                        </td>
                                        <td style="padding: 1.25rem 2rem;">
                                            <?php $is_active_user = (strtolower(trim((string)($user['status'] ?? 'active'))) !== 'inactive'); ?>
                                            <?php if ($is_active_user): ?>
                                                <span style="color: #10b981; font-size: 0.7rem; font-weight: 800; text-transform: uppercase; display: flex; align-items: center; gap: 4px;">
                                                    <span style="width: 6px; height: 6px; background: #10b981; border-radius: 50%;"></span> Active
                                                </span>
                                            <?php else: ?>
                                                <span style="color: #ef4444; font-size: 0.7rem; font-weight: 800; text-transform: uppercase; display: block;">Inactive</span>
                                                <?php if (!empty($user['deactivation_reason'])): ?>
                                                    <div style="font-size: 0.7rem; color: #fca5a5; margin-top: 3px; max-width: 220px; line-height: 1.3;">
                                                        <?php echo h($user['deactivation_reason']); ?>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if (!empty($user['deactivated_at'])): ?>
                                                    <div style="font-size: 0.65rem; color: var(--text-muted); margin-top: 2px;">
                                                        Since <?php echo date('d M Y', strtotime($user['deactivated_at'])); ?>
                                                    </div>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 1.25rem 2rem;">
                                            <div style="display: flex; gap: 0.75rem; align-items: center;">
                                                <a href="users_edit.php?id=<?php echo $user['user_id']; ?>" title="Edit User" style="color: var(--accent); font-size: 1.25rem;"><ion-icon name="create-outline"></ion-icon></a>
                                                <?php if ($user['user_id'] != $_SESSION['user_id']): ?>
                                                    <?php if ($is_active_user): ?>
                                                        <button type="button" onclick='openDeactivateModal(<?php echo (int)$user['user_id']; ?>, <?php echo json_encode($user['full_name']); ?>)' title="Deactivate Account (with Reason)" style="background:none; border:none; padding:0; cursor:pointer; color: #f59e0b; font-size: 1.25rem; display:inline-flex;"><ion-icon name="ban-outline"></ion-icon></button>
                                                    <?php else: ?>
                                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Reactivate account for <?php echo h($user['full_name']); ?>?');">
                                                            <input type="hidden" name="user_action" value="reactivate">
                                                            <input type="hidden" name="user_id" value="<?php echo (int)$user['user_id']; ?>">
                                                            <button type="submit" title="Reactivate Account" style="background:none; border:none; padding:0; cursor:pointer; color: #10b981; font-size: 1.25rem; display:inline-flex;"><ion-icon name="checkmark-circle-outline"></ion-icon></button>
                                                        </form>
                                                    <?php endif; ?>
                                                    <?php if ($user['role'] !== 'admin'): ?>
                                                        <a href="?delete=<?php echo $user['user_id']; ?>" onclick="return confirm('PERMANENTLY delete the account for &quot;<?php echo h($user['full_name']); ?>&quot;? This cannot be undone.')" title="Delete Permanently" style="color: #ef4444; font-size: 1.25rem;"><ion-icon name="trash-outline"></ion-icon></a>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            <?php include '../includes/privacy_footer.php'; ?>
        </main>
    </div>

    <!-- Deactivate Account Modal -->
    <div id="deactivateModal" style="display:none; position:fixed; inset:0; background:rgba(2,6,23,0.78); backdrop-filter:blur(6px); z-index:9999; align-items:center; justify-content:center; padding:1rem;">
        <div style="background:#0f172a; border:1px solid rgba(255,255,255,0.14); border-radius:16px; max-width:460px; width:100%; padding:1.5rem; box-shadow:0 25px 60px rgba(0,0,0,0.65);">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:0.75rem;">
                <h3 style="margin:0; font-family:'Outfit'; color:#f59e0b; display:flex; align-items:center; gap:8px;">
                    <ion-icon name="ban-outline"></ion-icon> Deactivate User Account
                </h3>
                <button type="button" onclick="closeDeactivateModal()" style="background:none; border:none; color:#94a3b8; font-size:1.5rem; cursor:pointer;">&times;</button>
            </div>
            <p id="deactivateUserLabel" style="font-size:0.84rem; color:#cbd5e1; margin:0 0 1rem 0;"></p>
            <form method="POST">
                <input type="hidden" name="user_action" value="deactivate">
                <input type="hidden" name="user_id" id="deactivate_user_id">

                <label style="display:block; font-size:0.72rem; color:#94a3b8; font-weight:700; text-transform:uppercase; margin-bottom:5px;">Reason for Deactivation *</label>
                <select name="deactivation_reason" required style="width:100%; padding:0.65rem 0.75rem; border-radius:8px; background:#1e293b; border:1px solid rgba(255,255,255,0.14); color:#fff; margin-bottom:0.9rem; font-size:0.85rem;">
                    <?php foreach (get_deactivation_reasons() as $reason): ?>
                        <option value="<?php echo h($reason); ?>"><?php echo h($reason); ?></option>
                    <?php endforeach; ?>
                </select>

                <label style="display:block; font-size:0.72rem; color:#94a3b8; font-weight:700; text-transform:uppercase; margin-bottom:5px;">Additional Details (Optional)</label>
                <textarea name="deactivation_notes" rows="2" placeholder="e.g. Transferred to Archdiocese of Bulawayo effective Jan 2027..." style="width:100%; padding:0.65rem 0.75rem; border-radius:8px; background:#1e293b; border:1px solid rgba(255,255,255,0.14); color:#fff; margin-bottom:1rem; font-size:0.84rem; box-sizing:border-box;"></textarea>

                <div style="display:flex; justify-content:flex-end; gap:8px;">
                    <button type="button" onclick="closeDeactivateModal()" class="btn btn-secondary">Cancel</button>
                    <button type="submit" class="btn btn-primary" style="background:#ef4444; border:none; font-weight:800;">Confirm Deactivation</button>
                </div>
            </form>
        </div>
    </div>

    <script src="../assets/js/main.js?v=1.6.2"></script>
    <script>
        function openDeactivateModal(userId, fullName) {
            document.getElementById('deactivate_user_id').value = userId;
            document.getElementById('deactivateUserLabel').innerHTML =
                'Deactivating <b>' + fullName + '</b> will immediately revoke their login access while preserving all their past archival &amp; financial records.';
            document.getElementById('deactivateModal').style.display = 'flex';
        }
        function closeDeactivateModal() {
            document.getElementById('deactivateModal').style.display = 'none';
        }
        document.getElementById('userSearch').addEventListener('keyup', function() {
            const filter = this.value.toLowerCase();
            const rows = document.querySelectorAll('tbody tr');
            
            rows.forEach(row => {
                const text = row.innerText.toLowerCase();
                if (text.includes(filter)) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });
        });

        // Add focus effect to search input
        const searchInput = document.getElementById('userSearch');
        if (searchInput) {
            searchInput.addEventListener('focus', () => {
                searchInput.style.borderColor = 'var(--accent)';
                searchInput.style.background = 'rgba(255,255,255,0.08)';
                searchInput.style.boxShadow = '0 0 15px rgba(56, 189, 248, 0.1)';
            });
            searchInput.addEventListener('blur', () => {
                searchInput.style.borderColor = 'rgba(255,255,255,0.1)';
                searchInput.style.background = 'rgba(255,255,255,0.05)';
                searchInput.style.boxShadow = 'none';
            });
        }
    </script>
</body>
</html>
