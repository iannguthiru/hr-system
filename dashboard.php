<?php
require_once 'config.php';
requireStaffLogin();
checkSessionTimeout();

// AJAX polling endpoint for notifications
if (isset($_GET['poll_notifications']) && !empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
    header('Content-Type: application/json');
    $s = getCurrentStaff();
    $notifs = $s ? getStaffNotifications($s) : [];
    echo json_encode(['count' => count($notifs)]);
    exit;
}

// AJAX endpoint: View collection report details
if (isset($_GET['view_collection']) && !empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
    header('Content-Type: application/json');
    $s = getCurrentStaff();
    if (!$s || !canViewCollections($s)) {
        echo json_encode(['error' => 'Access denied']);
        exit;
    }
    $report = getCollectionReportById($_GET['view_collection']);
    if (!$report) {
        echo json_encode(['error' => 'Report not found']);
        exit;
    }
    $entries = getCollectionEntries($report['id']);
    echo json_encode(['report' => $report, 'entries' => $entries]);
    exit;
}

// AJAX endpoint: View technician EOD report details
if (isset($_GET['ajax']) && $_GET['ajax'] === 'view_tech_eod' && !empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
    header('Content-Type: application/json');
    $s = getCurrentStaff();
    if (!$s || !canViewTracking($s)) {
        echo json_encode(['error' => 'Access denied']);
        exit;
    }
    $report = getTechEodReportById(intval($_GET['id'] ?? 0));
    if (!$report) {
        echo json_encode(['error' => 'Report not found']);
        exit;
    }
    $entries = getTechEodEntries($report['id']);
    echo json_encode(['report' => $report, 'entries' => $entries]);
    exit;
}

$staff = getCurrentStaff();
if (!$staff) { header('Location: login.php'); exit; }

$firstName = explode(' ', $staff['full_name'])[0];
$myLeaves = getStaffLeaves($staff['id']);
$pendingApprovals = getPendingApprovals($staff['id']);
$allStaff = getActiveStaff();

// EOD Report data (sales team only)
$isAdmin = ($staff['role'] === 'admin' || $staff['role'] === 'general_manager');
$showEod = canViewEodReports($staff);
if ($isAdmin) $showEod = true; // Admin sees everything
$myEodReports = $showEod ? getStaffEodReports($staff['id']) : [];
$isManager = isManagementRole($staff['role']);
$isSalesMgr = $staff['role'] === 'sales_manager';
$todayEod = $showEod ? getEodReportByDate($staff['id'], date('Y-m-d')) : null;

// All managers and admins can view sales team performance reports
$teamEodReports = [];
if ($isManager || $isAdmin) {
    $eodMonth = intval($_GET['eod_month'] ?? date('n'));
    $eodYear = intval($_GET['eod_year'] ?? date('Y'));
    $teamEodReports = getEodReportsByMonth($eodYear, $eodMonth);
}

// Marketing Sheet data
$myMarketingSheets = getStaffMarketingSheets($staff['id']);
$todaySheet = getMarketingSheetByDate($staff['id'], date('Y-m-d'));
$teamMarketingSheets = [];
if ($isManager || $isAdmin) {
    $mktMonth = intval($_GET['mkt_month'] ?? date('n'));
    $mktYear = intval($_GET['mkt_year'] ?? date('Y'));
    $teamMarketingSheets = getMarketingSheetsByMonth($mktYear, $mktMonth);
}

// Leave balance calculations
$leaveTypes = getGenderFilteredLeaveTypes($staff['gender'] ?? '');
$branches = getBranches();

// Gender stats (for management overview)
$genderStats = ($isManager || $isAdmin) ? getGenderStats() : null;

// Branch Comparison data (for management)
$branchComparisonData = [];
if ($isManager || $isAdmin) {
    $allEodReports = getEodReports();
    $staffLookup = [];
    foreach ($allStaff as $s) {
        $staffLookup[$s['id']] = $s;
    }
    // Build monthly aggregation per branch for last 6 months
    $branchMonthly = [];
    foreach ($branches as $br) {
        $branchMonthly[$br['id']] = [
            'name' => $br['name'],
            'total_disbursements' => 0,
            'total_mtd' => 0,
            'total_pipeline' => 0,
            'total_projections' => 0,
            'staff_count' => count(array_filter($allStaff, fn($s) => ($s['branch'] ?? '') === $br['id'])),
            'monthly' => [],
        ];
    }
    // Collect last 6 months labels
    $monthLabels = [];
    for ($m = 5; $m >= 0; $m--) {
        $dt = strtotime("-{$m} months");
        $key = date('Y-m', $dt);
        $label = date('M Y', $dt);
        $monthLabels[$key] = $label;
        foreach ($branches as $br) {
            $branchMonthly[$br['id']]['monthly'][$key] = [
                'label' => $label,
                'disbursements' => 0,
                'mtd' => 0,
                'pipeline' => 0,
                'reports' => 0,
            ];
        }
    }
    // Aggregate EOD reports by branch
    foreach ($allEodReports as $rpt) {
        $sid = $rpt['staff_id'];
        if (!isset($staffLookup[$sid])) continue;
        $branchId = $staffLookup[$sid]['branch'] ?? '';
        if (!$branchId || !isset($branchMonthly[$branchId])) continue;
        $rptMonth = substr($rpt['report_date'], 0, 7); // e.g. 2026-02
        $branchMonthly[$branchId]['total_disbursements'] += floatval($rpt['disbursements_total'] ?? 0);
        $branchMonthly[$branchId]['total_mtd'] += floatval($rpt['mtd_achieved'] ?? 0);
        $branchMonthly[$branchId]['total_pipeline'] += floatval($rpt['pipeline_total'] ?? 0);
        $branchMonthly[$branchId]['total_projections'] += floatval($rpt['projections_total'] ?? 0);
        if (isset($branchMonthly[$branchId]['monthly'][$rptMonth])) {
            $branchMonthly[$branchId]['monthly'][$rptMonth]['disbursements'] += floatval($rpt['disbursements_total'] ?? 0);
            $branchMonthly[$branchId]['monthly'][$rptMonth]['mtd'] += floatval($rpt['mtd_achieved'] ?? 0);
            $branchMonthly[$branchId]['monthly'][$rptMonth]['pipeline'] += floatval($rpt['pipeline_total'] ?? 0);
            $branchMonthly[$branchId]['monthly'][$rptMonth]['reports']++;
        }
    }
    $branchComparisonData = $branchMonthly;
    $branchMonthLabels = $monthLabels;
}

$leaveBalances = [];
foreach ($leaveTypes as $key => $type) {
    $used = getUsedLeaveDays($staff['id'], $key);
    $leaveBalances[$key] = [
        'label' => $type['label'],
        'entitled' => $type['days'],
        'used' => $used,
        'remaining' => max(0, $type['days'] - $used),
    ];
}

// Stats
$totalLeaves = count($myLeaves);
$approvedLeaves = count(array_filter($myLeaves, fn($l) => $l['status'] === 'approved'));
$pendingLeaves = count(array_filter($myLeaves, fn($l) => $l['status'] === 'pending'));
$rejectedLeaves = count(array_filter($myLeaves, fn($l) => $l['status'] === 'rejected'));

// Handle staff registration (manager only)
$addMsg = '';
$addError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_staff') {
    verifyCsrfToken();
    if (!isManagementRole($staff['role'])) {
        $addError = 'Only management staff can add new members.';
    } else {
        $newEmail = trim($_POST['new_email'] ?? '');
        $newName = trim($_POST['new_name'] ?? '');
        $newPhone = trim($_POST['new_phone'] ?? '');
        $newBranch = trim($_POST['new_branch'] ?? '');
        $newDept = trim($_POST['new_department'] ?? '');
        $newPosition = trim($_POST['new_position'] ?? '');
        $newRole = trim($_POST['new_role'] ?? 'staff');
        $newSupervisor = trim($_POST['new_supervisor'] ?? '');
        $newPassword = trim($_POST['new_password'] ?? '');

        if (!$newEmail || !$newName || !$newPassword) {
            $addError = 'Name, email and password are required.';
        } elseif (findStaffByEmail($newEmail)) {
            $addError = 'A staff member with this email already exists.';
        } else {
            $allStaffList = getStaff();
            $allStaffList[] = [
                'id' => uniqid('staff_', true),
                'full_name' => $newName,
                'email' => strtolower($newEmail),
                'phone' => $newPhone,
                'branch' => $newBranch ?: null,
                'department' => $newDept,
                'position' => $newPosition,
                'role' => $newRole,
                'supervisor_id' => $newSupervisor ?: null,
                'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                'email_verified' => true,
                'verification_code' => null,
                'verification_expiry' => null,
                'registered_at' => date('Y-m-d H:i:s'),
                'status' => 'active',
            ];
            saveStaff($allStaffList);
            $addMsg = "Staff member {$newName} has been added successfully.";
            auditLog('staff_added', "Added staff: {$newName} ({$newEmail})");
            $allStaff = getActiveStaff(); // Refresh
        }
    }
}

// Handle profile update
$profileMsg = '';
$profileError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_profile') {
    verifyCsrfToken();
    $updatePhone = trim($_POST['profile_phone'] ?? '');
    $updatePosition = trim($_POST['profile_position'] ?? '');
    $updateSupervisor = trim($_POST['profile_supervisor'] ?? '');
    $updateGender = trim($_POST['profile_gender'] ?? '');
    $allStaffList = getStaff();
    foreach ($allStaffList as &$s) {
        if ($s['id'] === $staff['id']) {
            if ($updatePhone) $s['phone'] = $updatePhone;
            if ($updatePosition) $s['position'] = $updatePosition;
            if ($updateGender) $s['gender'] = $updateGender;
            $s['supervisor_id'] = $updateSupervisor ?: null;
            break;
        }
    }
    unset($s);
    saveStaff($allStaffList);
    $staff = findStaffById($staff['id']);
    $supervisor = $staff['supervisor_id'] ? findStaffById($staff['supervisor_id']) : null;
    $profileMsg = 'Profile updated successfully.';
    auditLog('profile_update', 'Updated profile info');
}

// Handle password change
$pwMsg = '';
$pwError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change_password') {
    verifyCsrfToken();
    $currentPw = $_POST['current_password'] ?? '';
    $newPw = $_POST['new_password'] ?? '';
    $confirmPw = $_POST['confirm_new_password'] ?? '';
    if (!password_verify($currentPw, $staff['password_hash'])) {
        $pwError = 'Current password is incorrect.';
    } elseif (strlen($newPw) < 8) {
        $pwError = 'New password must be at least 8 characters.';
    } elseif (!preg_match('/[A-Z]/', $newPw)) {
        $pwError = 'New password must contain at least one uppercase letter.';
    } elseif (!preg_match('/[0-9]/', $newPw)) {
        $pwError = 'New password must contain at least one number.';
    } elseif ($newPw !== $confirmPw) {
        $pwError = 'New passwords do not match.';
    } else {
        $allStaffList = getStaff();
        foreach ($allStaffList as &$s) {
            if ($s['id'] === $staff['id']) {
                $s['password_hash'] = password_hash($newPw, PASSWORD_DEFAULT);
                break;
            }
        }
        unset($s);
        saveStaff($allStaffList);
        $pwMsg = 'Password changed successfully.';
        auditLog('password_change', 'Staff changed their password');
    }
}

$supervisor = $staff['supervisor_id'] ? findStaffById($staff['supervisor_id']) : null;

// Notifications & Announcements
$notifications = getStaffNotifications($staff['id']);
$notifCount = count($notifications);
$announcements = getVisibleAnnouncements($staff['branch'] ?? '');
$lastLogin = getLastLoginTime($staff['id']);
$activityLog = getStaffActivityLog($staff['id'], 15);

// Leave calendar data (all approved leaves this month for calendar view)
$calendarLeaves = [];
$allLeaves = getLeaves();
foreach ($allLeaves as $lv) {
    if ($lv['status'] === 'approved' || $lv['status'] === 'pending') {
        $calendarLeaves[] = [
            'staff_name' => $lv['staff_name'],
            'leave_type' => $lv['leave_type'],
            'start_date' => $lv['start_date'],
            'end_date' => $lv['end_date'],
            'status' => $lv['status'],
        ];
    }
}

// Kenyan Public Holidays
$calYear = (int)date('Y');
function getKenyanHolidays($year) {
    $holidays = [
        ['name' => "New Year's Day",       'date' => "$year-01-01"],
        ['name' => 'Labour Day',            'date' => "$year-05-01"],
        ['name' => 'Madaraka Day',          'date' => "$year-06-01"],
        ['name' => 'Utamaduni Day',         'date' => "$year-10-10"],
        ['name' => 'Mashujaa Day',          'date' => "$year-10-20"],
        ['name' => 'Jamhuri Day',           'date' => "$year-12-12"],
        ['name' => 'Christmas Day',         'date' => "$year-12-25"],
        ['name' => 'Boxing Day',            'date' => "$year-12-26"],
    ];
    // Easter-based holidays (Good Friday & Easter Monday)
    // Use easter_days() + mktime() to avoid timezone-related off-by-one errors
    $easterDays = easter_days($year);
    $easterTs = mktime(0, 0, 0, 3, 21 + $easterDays, $year); // March 21 + offset
    $holidays[] = ['name' => 'Good Friday',    'date' => date('Y-m-d', strtotime('-2 days', $easterTs))];
    $holidays[] = ['name' => 'Easter Monday',  'date' => date('Y-m-d', strtotime('+1 day', $easterTs))];
    // Eid holidays (approximate — varies yearly)
    // These are approximate; in production use an API or manual update
    $eidDates = [
        2024 => ['eid_fitr' => '2024-04-10', 'eid_adha' => '2024-06-17'],
        2025 => ['eid_fitr' => '2025-03-31', 'eid_adha' => '2025-06-07'],
        2026 => ['eid_fitr' => '2026-03-20', 'eid_adha' => '2026-05-27'],
        2027 => ['eid_fitr' => '2027-03-10', 'eid_adha' => '2027-05-17'],
    ];
    if (isset($eidDates[$year])) {
        $holidays[] = ['name' => 'Eid ul-Fitr',   'date' => $eidDates[$year]['eid_fitr']];
        $holidays[] = ['name' => 'Eid ul-Adha',   'date' => $eidDates[$year]['eid_adha']];
    }
    // If a holiday falls on Sunday, Monday is observed
    $final = [];
    foreach ($holidays as $h) {
        $final[] = $h;
        if (date('N', strtotime($h['date'])) == 7) {
            $final[] = ['name' => $h['name'] . ' (Observed)', 'date' => date('Y-m-d', strtotime($h['date'] . ' +1 day'))];
        }
    }
    return $final;
}
$kenyanHolidays = getKenyanHolidays($calYear);
// Index holidays by date for quick lookup
$holidaysByDate = [];
foreach ($kenyanHolidays as $kh) {
    $holidaysByDate[$kh['date']][] = $kh['name'];
}

// Handle announcement add (management only)
$annMsg = '';
$annError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_announcement') {
    verifyCsrfToken();
    if (!isManagementRole($staff['role'])) {
        $annError = 'Only management can post announcements.';
    } else {
        $annTitle = trim($_POST['ann_title'] ?? '');
        $annBody = trim($_POST['ann_body'] ?? '');
        $annPriority = trim($_POST['ann_priority'] ?? 'normal');
        $annBranch = trim($_POST['ann_branch'] ?? '');
        if (!$annTitle || !$annBody) {
            $annError = 'Title and message are required.';
        } else {
            addAnnouncement($annTitle, $annBody, $staff['id'], $annPriority, $annBranch);
            $annMsg = 'Announcement posted successfully.';
            auditLog('announcement_added', 'Posted announcement: ' . $annTitle);
            $announcements = getVisibleAnnouncements($staff['branch'] ?? '');
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_announcement') {
    verifyCsrfToken();
    if (isManagementRole($staff['role'])) {
        deleteAnnouncement(trim($_POST['ann_id'] ?? ''));
        $annMsg = 'Announcement deleted.';
        $announcements = getVisibleAnnouncements($staff['branch'] ?? '');
    }
}

// Handle admin edit staff
$editMsg = '';
$editError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_staff') {
    verifyCsrfToken();
    if (!isManagementRole($staff['role'])) {
        $editError = 'Only management staff can edit members.';
    } else {
        $editId = trim($_POST['edit_id'] ?? '');
        $target = $editId ? findStaffById($editId) : null;
        if (!$target) {
            $editError = 'Staff member not found.';
        } else {
            $allStaffList = getStaff();
            foreach ($allStaffList as &$s) {
                if ($s['id'] === $editId) {
                    if (isset($_POST['edit_name']) && trim($_POST['edit_name'])) $s['full_name'] = trim($_POST['edit_name']);
                    if (isset($_POST['edit_phone'])) $s['phone'] = trim($_POST['edit_phone']);
                    if (isset($_POST['edit_department'])) $s['department'] = trim($_POST['edit_department']);
                    if (isset($_POST['edit_gender'])) $s['gender'] = trim($_POST['edit_gender']);
                    if (isset($_POST['edit_branch'])) $s['branch'] = trim($_POST['edit_branch']) ?: null;
                    if (isset($_POST['edit_position'])) $s['position'] = trim($_POST['edit_position']);
                    if (isset($_POST['edit_role'])) $s['role'] = trim($_POST['edit_role']);
                    $s['supervisor_id'] = trim($_POST['edit_supervisor'] ?? '') ?: null;
                    // Reset password if provided
                    $resetPw = trim($_POST['edit_reset_password'] ?? '');
                    if ($resetPw) $s['password_hash'] = password_hash($resetPw, PASSWORD_DEFAULT);
                    break;
                }
            }
            unset($s);
            saveStaff($allStaffList);
            $editMsg = 'Staff member updated successfully.';
            auditLog('staff_edited', 'Edited staff: ' . $target['full_name']);
            $allStaff = getActiveStaff();
        }
    }
}

// Handle staff removal (management only)
$removeMsg = '';
$removeError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_staff') {
    verifyCsrfToken();
    if (!isManagementRole($staff['role'])) {
        $removeError = 'Only management staff can remove members.';
    } else {
        $removeId = trim($_POST['remove_id'] ?? '');
        if (!$removeId) {
            $removeError = 'Invalid staff member.';
        } elseif ($removeId === $staff['id']) {
            $removeError = 'You cannot remove your own account.';
        } else {
            $target = findStaffById($removeId);
            if (!$target) {
                $removeError = 'Staff member not found.';
            } else {
                $allStaffList = getStaff();
                $allStaffList = array_values(array_filter($allStaffList, fn($s) => $s['id'] !== $removeId));
                saveStaff($allStaffList);
                $removeMsg = "Staff member " . htmlspecialchars($target['full_name']) . " has been removed.";
                auditLog('staff_removed', "Removed staff: " . $target['full_name'] . " (" . $target['email'] . ")");
                $allStaff = getActiveStaff(); // Refresh
            }
        }
    }
}

// Handle branch add (admin only)
$branchMsg = '';
$branchError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_branch') {
    verifyCsrfToken();
    if ($staff['role'] !== 'admin') {
        $branchError = 'Only the system administrator can add branches.';
    } else {
        $result = addBranch(trim($_POST['branch_name'] ?? ''));
        if ($result['success']) {
            $branchMsg = 'Branch "' . htmlspecialchars(trim($_POST['branch_name'])) . '" added successfully.';
            auditLog('branch_added', 'Added branch: ' . trim($_POST['branch_name']));
            $branches = getBranches(); // Refresh
        } else {
            $branchError = $result['error'];
        }
    }
}

// Handle branch delete (admin only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_branch') {
    verifyCsrfToken();
    if ($staff['role'] !== 'admin') {
        $branchError = 'Only the system administrator can delete branches.';
    } else {
        $result = deleteBranch(trim($_POST['branch_id'] ?? ''));
        if ($result['success']) {
            $branchMsg = 'Branch "' . htmlspecialchars($result['name']) . '" has been deleted.';
            auditLog('branch_deleted', 'Deleted branch: ' . $result['name']);
            $branches = getBranches(); // Refresh
        } else {
            $branchError = $result['error'];
        }
    }
}

// ===== Performance Management POST Handlers =====
$perfMsg = '';
$perfError = '';

// Create Review Cycle (admin/management)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_review_cycle') {
    verifyCsrfToken();
    if (!isManagementRole($staff['role'])) {
        $perfError = 'Only management can create review cycles.';
    } else {
        $result = createReviewCycle([
            'name' => trim($_POST['cycle_name'] ?? ''),
            'cycle_type' => trim($_POST['cycle_type'] ?? 'annual'),
            'start_date' => trim($_POST['cycle_start'] ?? ''),
            'end_date' => trim($_POST['cycle_end'] ?? ''),
            'status' => 'draft',
            'created_by' => $staff['id'],
        ]);
        if ($result['success'] ?? false) {
            $perfMsg = 'Review cycle created successfully.';
            auditLog('review_cycle_created', 'Created review cycle: ' . trim($_POST['cycle_name']));
        } else {
            $perfError = $result['error'] ?? 'Failed to create review cycle. Please check all fields.';
        }
    }
}

// Initiate reviews for a cycle
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'initiate_reviews') {
    verifyCsrfToken();
    if (!isManagementRole($staff['role'])) {
        $perfError = 'Only management can initiate reviews.';
    } else {
        $cycleId = trim($_POST['cycle_id'] ?? '');
        $result = initiateReviewsForCycle($cycleId, $staff['id']);
        if ($result['success'] ?? false) {
            $created = $result['created'] ?? 0;
            $perfMsg = "Reviews initiated for {$created} staff members.";
            auditLog('reviews_initiated', "Initiated {$created} reviews for cycle {$cycleId}");
        } else {
            $perfError = $result['error'] ?? 'Failed to initiate reviews.';
        }
    }
}

// Submit self-review
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_self_review') {
    verifyCsrfToken();
    $reviewId = trim($_POST['review_id'] ?? '');
    $result = submitSelfReview($reviewId, $staff['id'], [
        'kpi_scores' => $_POST['kpi_score'] ?? [],
        'kpi_comments' => $_POST['kpi_comment'] ?? [],
        'staff_comments' => trim($_POST['self_comment'] ?? ''),
    ]);
    if ($result['success'] ?? false) {
        $perfMsg = 'Self-review submitted successfully.';
        auditLog('self_review_submitted', "Submitted self-review #{$reviewId}");
    } else {
        $perfError = $result['error'] ?? 'Failed to submit self-review.';
    }
}

// Submit manager review
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_manager_review') {
    verifyCsrfToken();
    if (!isManagementRole($staff['role']) && $staff['role'] !== 'supervisor') {
        $perfError = 'Only managers can submit reviews.';
    } else {
        $reviewId = trim($_POST['review_id'] ?? '');
        $result = submitManagerReview($reviewId, $staff['id'], [
            'kpi_scores' => $_POST['mgr_kpi_score'] ?? [],
            'kpi_comments' => $_POST['mgr_kpi_comment'] ?? [],
            'reviewer_comments' => trim($_POST['manager_comment'] ?? ''),
        ]);
        if ($result['success'] ?? false) {
            $perfMsg = 'Manager review submitted. Score: ' . ($result['score'] ?? '') . '% (' . getRatingLabel($result['rating'] ?? '') . ')';
            auditLog('manager_review_submitted', "Submitted manager review #{$reviewId}");
        } else {
            $perfError = $result['error'] ?? 'Failed to submit manager review.';
        }
    }
}

// Acknowledge review
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'acknowledge_review') {
    verifyCsrfToken();
    $reviewId = trim($_POST['review_id'] ?? '');
    $result = acknowledgeReview($reviewId, $staff['id']);
    if ($result['success'] ?? false) {
        $perfMsg = 'Review acknowledged.';
        auditLog('review_acknowledged', "Acknowledged review #{$reviewId}");
    } else {
        $perfError = $result['error'] ?? 'Failed to acknowledge review.';
    }
}

// Create/update goal
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_goal') {
    verifyCsrfToken();
    $goalData = [
        'title' => trim($_POST['goal_title'] ?? ''),
        'description' => trim($_POST['goal_description'] ?? ''),
        'category' => trim($_POST['goal_category'] ?? 'performance'),
        'target_date' => trim($_POST['goal_target_date'] ?? ''),
        'progress' => intval($_POST['goal_progress'] ?? 0),
        'status' => trim($_POST['goal_status'] ?? 'not_started'),
    ];
    if (!$goalData['title']) {
        $perfError = 'Goal title is required.';
    } else {
        $goalId = trim($_POST['goal_id'] ?? '');
        if ($goalId) {
            updateGoal($goalId, $goalData);
            $perfMsg = 'Goal updated successfully.';
        } else {
            $goalData['staff_id'] = $staff['id'];
            createGoal($goalData);
            $perfMsg = 'Goal created successfully.';
        }
        auditLog('goal_saved', 'Saved goal: ' . $goalData['title']);
    }
}

// Delete goal
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_goal') {
    verifyCsrfToken();
    $goalId = trim($_POST['goal_id'] ?? '');
    if ($goalId) {
        deleteGoal($goalId);
        $perfMsg = 'Goal deleted.';
        auditLog('goal_deleted', "Deleted goal #{$goalId}");
    }
}

// Create PIP plan (management)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_pip') {
    verifyCsrfToken();
    if (!isManagementRole($staff['role']) && $staff['role'] !== 'supervisor') {
        $perfError = 'Only managers can create PIP plans.';
    } else {
        $pipData = [
            'staff_id' => trim($_POST['pip_staff_id'] ?? ''),
            'reason' => trim($_POST['pip_reason'] ?? ''),
            'objectives' => array_filter(array_map('trim', explode("\n", $_POST['pip_objectives'] ?? ''))),
            'start_date' => trim($_POST['pip_start_date'] ?? ''),
            'end_date' => trim($_POST['pip_end_date'] ?? ''),
        ];
        if (!$pipData['staff_id'] || !$pipData['reason']) {
            $perfError = 'Staff member and reason are required for a PIP.';
        } else {
            $pipData['initiated_by'] = $staff['id'];
            createPipPlan($pipData);
            $perfMsg = 'Performance Improvement Plan created.';
            auditLog('pip_created', 'Created PIP for staff ' . $pipData['staff_id']);
        }
    }
}

// ===== Performance Data Loading =====
$myPendingReviews = getMyPendingReviews($staff['id']);
$myGoals = getStaffGoals($staff['id']);
$reviewCycles = ($isManager || $isAdmin) ? getReviewCycles() : [];
$reviewsToManage = ($isManager || $isAdmin || $staff['role'] === 'supervisor') ? getReviewsToManage($staff['id']) : [];
$activePipPlans = ($isManager || $isAdmin) ? getAllActivePipPlans() : [];
$kpiTemplates = ($isManager || $isAdmin) ? getKpiTemplates() : [];
$performanceSummary = ($isManager || $isAdmin) ? getPerformanceSummary() : null;
$myPipPlans = getStaffPipPlans($staff['id']);

// ===== Collections / Portfolio Management =====
$showCollections = canViewCollections($staff);
$isPortfolio = isPortfolioManager($staff);
$isCollSupervisor = isCollectionsSupervisor($staff);
// Admin sees all sections
if ($isAdmin) { $showCollections = true; $isPortfolio = true; $isCollSupervisor = true; }
$collMsg = '';
$collError = '';

// Collections POST handlers
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $showCollections) {
    $action = $_POST['action'] ?? '';

    // Submit monthly collection report
    if ($action === 'submit_collection_report') {
        $reportData = [
            'report_month' => $_POST['coll_report_month'] ?? date('Y-m'),
            'total_collected' => $_POST['coll_total_collected'] ?? 0,
            'total_due' => $_POST['coll_total_due'] ?? 0,
            'total_overdue' => $_POST['coll_total_overdue'] ?? 0,
            'clients_contacted' => $_POST['coll_clients_contacted'] ?? 0,
            'clients_paid' => $_POST['coll_clients_paid'] ?? 0,
            'clients_promised' => $_POST['coll_clients_promised'] ?? 0,
            'clients_defaulted' => $_POST['coll_clients_defaulted'] ?? 0,
            'notes' => $_POST['coll_notes'] ?? '',
            'entries' => [],
        ];

        // Collect individual client entries
        $entryCount = intval($_POST['coll_entry_count'] ?? 0);
        for ($i = 0; $i < $entryCount; $i++) {
            $entry = [
                'client_name' => $_POST["entry_client_{$i}"] ?? '',
                'loan_account' => $_POST["entry_account_{$i}"] ?? '',
                'loan_type' => $_POST["entry_loan_type_{$i}"] ?? '',
                'amount_due' => $_POST["entry_amount_due_{$i}"] ?? 0,
                'amount_collected' => $_POST["entry_amount_collected_{$i}"] ?? 0,
                'due_date' => $_POST["entry_due_date_{$i}"] ?? '',
                'payment_date' => $_POST["entry_payment_date_{$i}"] ?? '',
                'status' => $_POST["entry_status_{$i}"] ?? 'pending',
                'follow_up_date' => $_POST["entry_follow_up_{$i}"] ?? '',
                'remarks' => $_POST["entry_remarks_{$i}"] ?? '',
            ];
            if (!empty(trim($entry['client_name']))) {
                $reportData['entries'][] = $entry;
            }
        }

        $result = submitCollectionReport($staff, $reportData);
        if ($result['success']) {
            $collMsg = $result['updated'] ? 'Collection report updated successfully.' : 'Collection report submitted successfully.';
            // Send email to supervisors
            $report = getCollectionReportById($result['report_id']);
            $entries = getCollectionEntries($result['report_id']);
            if ($report) {
                sendCollectionReportEmail($report, $entries, $staff);
            }
            auditLog('collection_report', ($result['updated'] ? 'Updated' : 'Submitted') . ' collection report for ' . $reportData['report_month']);
        } else {
            $collError = $result['error'] ?? 'Failed to submit collection report.';
        }
    }

    // Create payment reminder
    if ($action === 'create_reminder') {
        $reminderData = [
            'client_name' => $_POST['rem_client_name'] ?? '',
            'loan_account' => $_POST['rem_loan_account'] ?? '',
            'phone' => $_POST['rem_phone'] ?? '',
            'loan_type' => $_POST['rem_loan_type'] ?? '',
            'amount_due' => $_POST['rem_amount_due'] ?? 0,
            'due_date' => $_POST['rem_due_date'] ?? '',
            'reminder_date' => $_POST['rem_reminder_date'] ?? '',
            'reminder_notes' => $_POST['rem_notes'] ?? '',
        ];
        if (empty($reminderData['client_name']) || empty($reminderData['due_date'])) {
            $collError = 'Client name and due date are required.';
        } else {
            $result = createPaymentReminder($staff['id'], $reminderData);
            if ($result['success']) {
                $collMsg = 'Payment reminder created successfully.';
                auditLog('reminder_created', 'Created payment reminder for ' . $reminderData['client_name']);
            } else {
                $collError = $result['error'] ?? 'Failed to create reminder.';
            }
        }
    }

    // Update reminder status
    if ($action === 'update_reminder') {
        $remId = intval($_POST['reminder_id'] ?? 0);
        $updateData = [
            'status' => $_POST['rem_status'] ?? '',
            'last_contact_date' => $_POST['rem_contact_date'] ?? date('Y-m-d'),
            'last_contact_outcome' => $_POST['rem_contact_outcome'] ?? '',
            'reminder_notes' => $_POST['rem_update_notes'] ?? '',
        ];
        if ($remId > 0) {
            updatePaymentReminder($remId, $updateData);
            $collMsg = 'Reminder updated successfully.';
            auditLog('reminder_updated', 'Updated payment reminder #' . $remId);
        }
    }

    // Delete reminder
    if ($action === 'delete_reminder') {
        $remId = intval($_POST['reminder_id'] ?? 0);
        if ($remId > 0) {
            deletePaymentReminder($remId);
            $collMsg = 'Reminder deleted.';
            auditLog('reminder_deleted', 'Deleted payment reminder #' . $remId);
        }
    }
}

// Collections data loading
$myCollectionReports = $showCollections ? getStaffCollectionReports($staff['id']) : [];
$thisMonthCollection = $showCollections ? getCollectionReportByMonth($staff['id'], date('Y-m')) : null;
$allReminders = $showCollections ? getPaymentReminders($isPortfolio ? $staff['id'] : null) : [];
$upcomingReminders = $showCollections ? getUpcomingReminders(7) : [];
$overdueReminders = $showCollections ? getOverdueReminders() : [];
$collectionSummary = ($showCollections && ($isCollSupervisor || $isPortfolio)) ? getCollectionSummary() : null;
$collectionTrend = ($showCollections && ($isCollSupervisor || $isPortfolio)) ? getCollectionTrend(6) : [];
// Filter trend to only show if there's actual data
$hasCollectionData = false;
foreach ($collectionTrend as $ct) {
    if ($ct['reports'] > 0) { $hasCollectionData = true; break; }
}
if ($collectionSummary && $collectionSummary['report_count'] === 0) $collectionSummary = null;

// Team collection reports for supervisors
$teamCollectionReports = [];
$teamAnalytics = [];
$submissionGrid = [];
if ($showCollections && $isCollSupervisor) {
    $collMonth = intval($_GET['coll_month'] ?? date('n'));
    $collYear = intval($_GET['coll_year'] ?? date('Y'));
    $teamCollectionReports = getCollectionReportsByMonth($collYear, $collMonth);
    $teamAnalytics = getTeamCollectionAnalytics($collYear, $collMonth);
    $submissionGrid = getSubmissionCompliance($collYear, $collMonth);
}

// ===== Tracking / Technician Module =====
$showTracking = canViewTracking($staff);
$isTechnician = isTrackingTechnician($staff);
$isTrackMgr = isTrackingManager($staff);
$isMonitor = isMonitoringStaff($staff);
$isMonitorMgr = isMonitoringManager($staff);
// Admin sees all tracking sections
if ($isAdmin) { $showTracking = true; $isTechnician = true; $isTrackMgr = true; $isMonitor = true; $isMonitorMgr = true; }
$trackMsg = '';
$trackError = '';
$monMsg = '';
$monError = '';

// ===== Insurance Module =====
$showInsurance = canViewInsurance($staff);
$isInsStaff = isInsuranceStaff($staff);
$isInsMgr = isInsuranceManager($staff);
if ($isAdmin) { $showInsurance = true; $isInsStaff = true; $isInsMgr = true; }
$insMsg = '';
$insError = '';

// Tracking POST handlers
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $showTracking) {
    $action = $_POST['action'] ?? '';

    // Submit new installation
    if ($action === 'submit_installation') {
        $instData = [
            'technician_name' => $_POST['inst_technician'] ?? $staff['full_name'],
            'veh_reg_no' => $_POST['inst_reg'] ?? '',
            'vehicle_make' => $_POST['inst_make'] ?? '',
            'vehicle_model' => $_POST['inst_model'] ?? '',
            'vehicle_color' => $_POST['inst_color'] ?? '',
            'client_name' => $_POST['inst_client'] ?? '',
            'client_contact' => $_POST['inst_contact'] ?? '',
            'tracker_type' => $_POST['inst_tracker_type'] ?? 'Wired',
            'tracker_imei' => $_POST['inst_imei'] ?? '',
            'sim_serial' => $_POST['inst_sim'] ?? '',
            'phone_number' => $_POST['inst_phone'] ?? '',
            'tracker_location' => $_POST['inst_tl'] ?? '',
            'immobilizer_installed' => $_POST['inst_immobilizer'] ?? 'No',
            'installation_site' => $_POST['inst_site'] ?? '',
            'installation_date' => $_POST['inst_date'] ?? date('Y-m-d'),
            'notes' => $_POST['inst_notes'] ?? '',
        ];
        if (empty(trim($instData['veh_reg_no']))) {
            $trackError = 'Vehicle registration number is required.';
        } else {
            $result = submitInstallation($staff, $instData);
            if ($result['success']) {
                $trackMsg = 'Installation recorded successfully.';
                auditLog('installation_submit', 'Recorded installation for ' . $instData['veh_reg_no']);
            } else {
                $trackError = $result['error'] ?? 'Failed to record installation.';
            }
        }
    }

    // Submit technician EOD report
    if ($action === 'submit_tech_eod') {
        $eodData = [
            'report_date' => $_POST['teod_date'] ?? date('Y-m-d'),
            'installations_done' => $_POST['teod_installations'] ?? 0,
            'removals_done' => $_POST['teod_removals'] ?? 0,
            'repairs_done' => $_POST['teod_repairs'] ?? 0,
            'inspections_done' => $_POST['teod_inspections'] ?? 0,
            'immobilizers_installed' => $_POST['teod_immobilizers'] ?? 0,
            'vehicles_checked' => $_POST['teod_vehicles_checked'] ?? 0,
            'mileage_covered' => $_POST['teod_mileage'] ?? 0,
            'areas_visited' => $_POST['teod_areas'] ?? '',
            'challenges' => $_POST['teod_challenges'] ?? '',
            'pending_tasks' => $_POST['teod_pending'] ?? '',
            'next_day_plan' => $_POST['teod_plan'] ?? '',
            'notes' => $_POST['teod_notes'] ?? '',
            'entry_count' => $_POST['teod_entry_count'] ?? 0,
        ];
        // Forward job entries
        $ec = intval($eodData['entry_count']);
        for ($i = 0; $i < $ec; $i++) {
            foreach (['job_type','job_reg','job_make','job_model','job_client','job_contact','job_tracker_type','job_imei','job_tl','job_immobilizer','job_site','job_status','job_remarks'] as $fk) {
                $eodData["{$fk}_{$i}"] = $_POST["{$fk}_{$i}"] ?? '';
            }
        }
        $result = submitTechEodReport($staff, $eodData);
        if ($result['success']) {
            $trackMsg = $result['updated'] ? 'EOD report updated.' : 'EOD report submitted.';
            $rpt = getTechEodReportById($result['report_id']);
            $ent = getTechEodEntries($result['report_id']);
            if ($rpt) sendTechEodReportEmail($rpt, $ent, $staff);
            auditLog('tech_eod_submit', ($result['updated'] ? 'Updated' : 'Submitted') . ' tech EOD for ' . $eodData['report_date']);
        } else {
            $trackError = $result['error'] ?? 'Failed to submit EOD report.';
        }
    }

    // Delete installation
    if ($action === 'delete_installation') {
        $instId = intval($_POST['installation_id'] ?? 0);
        if ($instId > 0) {
            deleteInstallation($instId);
            $trackMsg = 'Installation record deleted.';
            auditLog('installation_delete', 'Deleted installation #' . $instId);
        }
    }
}

// Monitoring EOD POST handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $showTracking && $isMonitor) {
    $action = $_POST['action'] ?? '';
    if ($action === 'submit_monitoring_eod') {
        $monData = [
            'report_date' => $_POST['meod_date'] ?? date('Y-m-d'),
            'fuel_drains' => $_POST['meod_fuel_drains'] ?? 0,
            'cmd_sent_offline' => $_POST['meod_cmd_sent'] ?? 0,
            'online_vehicles' => $_POST['meod_online'] ?? 0,
            'offline_vehicles' => $_POST['meod_offline'] ?? 0,
            'geofence_alerts' => $_POST['meod_geofence'] ?? 0,
            'sos_alerts' => $_POST['meod_sos'] ?? 0,
            'overspeed_alerts' => $_POST['meod_overspeed'] ?? 0,
            'immobilizer_activations' => $_POST['meod_immobilizer'] ?? 0,
            'new_activations' => $_POST['meod_new_activations'] ?? 0,
            'expired_subscriptions' => $_POST['meod_expired_subs'] ?? 0,
            'client_calls' => $_POST['meod_client_calls'] ?? 0,
            'escalations' => $_POST['meod_escalations'] ?? 0,
            'areas_monitored' => $_POST['meod_areas'] ?? '',
            'challenges' => $_POST['meod_challenges'] ?? '',
            'pending_tasks' => $_POST['meod_pending'] ?? '',
            'next_day_plan' => $_POST['meod_plan'] ?? '',
            'notes' => $_POST['meod_notes'] ?? '',
        ];
        $result = submitMonitoringEodReport($staff, $monData);
        if ($result['success']) {
            $monMsg = $result['updated'] ? 'Monitoring EOD report updated.' : 'Monitoring EOD report submitted.';
            $rpt = getMonitoringEodReportById($result['report_id']);
            if ($rpt) sendMonitoringEodReportEmail($rpt, $staff);
            auditLog('monitoring_eod_submit', ($result['updated'] ? 'Updated' : 'Submitted') . ' monitoring EOD for ' . $monData['report_date']);
        } else {
            $monError = $result['error'] ?? 'Failed to submit monitoring EOD report.';
        }
    }
}

// Insurance EOD POST handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $showInsurance && $isInsStaff) {
    $action = $_POST['action'] ?? '';
    if ($action === 'submit_insurance_eod') {
        $insData = [
            'report_date' => $_POST['ieod_date'] ?? date('Y-m-d'),
            'new_policies' => $_POST['ieod_new_policies'] ?? 0,
            'renewals' => $_POST['ieod_renewals'] ?? 0,
            'quotations_sent' => $_POST['ieod_quotations'] ?? 0,
            'follow_ups' => $_POST['ieod_follow_ups'] ?? 0,
            'client_meetings' => $_POST['ieod_meetings'] ?? 0,
            'claims_reported' => $_POST['ieod_claims_reported'] ?? 0,
            'claims_settled' => $_POST['ieod_claims_settled'] ?? 0,
            'ipf_applications' => $_POST['ieod_ipf'] ?? 0,
            'premium_collected' => $_POST['ieod_premium'] ?? 0,
            'commission_earned' => $_POST['ieod_commission'] ?? 0,
            'cancellations' => $_POST['ieod_cancellations'] ?? 0,
            'lapsed_recovered' => $_POST['ieod_lapsed'] ?? 0,
            'policy_types_sold' => $_POST['ieod_policy_types'] ?? '',
            'areas_visited' => $_POST['ieod_areas'] ?? '',
            'challenges' => $_POST['ieod_challenges'] ?? '',
            'pending_tasks' => $_POST['ieod_pending'] ?? '',
            'next_day_plan' => $_POST['ieod_plan'] ?? '',
            'notes' => $_POST['ieod_notes'] ?? '',
        ];
        $result = submitInsuranceEodReport($staff, $insData);
        if ($result['success']) {
            $insMsg = $result['updated'] ? 'Insurance EOD report updated.' : 'Insurance EOD report submitted.';
            $rpt = getInsuranceEodReportById($result['report_id']);
            if ($rpt) sendInsuranceEodReportEmail($rpt, $staff);
            auditLog('insurance_eod_submit', ($result['updated'] ? 'Updated' : 'Submitted') . ' insurance EOD for ' . $insData['report_date']);
        } else {
            $insError = $result['error'] ?? 'Failed to submit insurance EOD report.';
        }
    }
}

// Tracking data loading
$myInstallations = $showTracking ? getInstallationsByStaff($staff['id']) : [];
$todayTechEod = ($showTracking && $isTechnician) ? getTechEodReportByDate($staff['id'], date('Y-m-d')) : null;
$myTechEodReports = ($showTracking && $isTechnician) ? getStaffTechEodReports($staff['id']) : [];
$installationStats = $showTracking ? getInstallationStats($isTechnician ? $staff['id'] : null) : null;
$installationTrend = $showTracking ? getInstallationTrend(6, $isTechnician ? $staff['id'] : null) : [];
$hasInstallationData = false;
foreach ($installationTrend as $it) {
    if ($it['count'] > 0) { $hasInstallationData = true; break; }
}
$techLeaderboard = ($showTracking && $isTrackMgr) ? getTechnicianLeaderboard(intval(date('Y'))) : [];
$teamTechEodReports = [];
if ($showTracking && $isTrackMgr) {
    $trkMonth = intval($_GET['trk_month'] ?? date('n'));
    $trkYear = intval($_GET['trk_year'] ?? date('Y'));
    $teamTechEodReports = getTechEodReportsByMonth($trkYear, $trkMonth);
}
$allInstallations = ($showTracking && $isTrackMgr) ? getInstallations(500) : [];

// Monitoring EOD data loading
$todayMonEod = ($showTracking && $isMonitor) ? getMonitoringEodReportByDate($staff['id'], date('Y-m-d')) : null;
$myMonEodReports = ($showTracking && $isMonitor) ? getStaffMonitoringEodReports($staff['id']) : [];
$teamMonEodReports = [];
if ($showTracking && $isMonitorMgr) {
    $monMonth = intval($_GET['mon_month'] ?? date('n'));
    $monYear = intval($_GET['mon_year'] ?? date('Y'));
    $teamMonEodReports = getMonitoringEodReportsByMonth($monYear, $monMonth);
}

// Insurance EOD data loading
$todayInsEod = ($showInsurance && $isInsStaff) ? getInsuranceEodReportByDate($staff['id'], date('Y-m-d')) : null;
$myInsEodReports = ($showInsurance && $isInsStaff) ? getStaffInsuranceEodReports($staff['id']) : [];
$teamInsEodReports = [];
if ($showInsurance && $isInsMgr) {
    $insMonth = intval($_GET['ins_month'] ?? date('n'));
    $insYear = intval($_GET['ins_year'] ?? date('Y'));
    $teamInsEodReports = getInsuranceEodReportsByMonth($insYear, $insMonth);
}

// Tracking Sales data loading
$isTrackSales = isTrackingSalesPerson($staff);
$canViewTrkSales = canViewTrackingSales($staff);
if ($isAdmin) { $isTrackSales = true; $canViewTrkSales = true; }
$todayTsEod = ($canViewTrkSales && $isTrackSales) ? getTrackingSalesReportByDate($staff['id'], date('Y-m-d')) : null;
$myTsEodReports = ($canViewTrkSales && $isTrackSales) ? getStaffTrackingSalesReports($staff['id']) : [];
$tsEodSuccess = $_SESSION['ts_eod_success'] ?? null; unset($_SESSION['ts_eod_success']);
$tsEodErrors = $_SESSION['ts_eod_errors'] ?? []; unset($_SESSION['ts_eod_errors']);
$teamTsReports = [];
if ($canViewTrkSales && $isTrackMgr) {
    $tsMonth = intval($_GET['ts_month'] ?? date('n'));
    $tsYear = intval($_GET['ts_year'] ?? date('Y'));
    $teamTsReports = getTrackingSalesReportsByMonth($tsYear, $tsMonth);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Dashboard | OnePay Insurance Brokers</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.sheetjs.com/xlsx-0.20.3/package/dist/xlsx.full.min.js"></script>
    <style>
        @keyframes slideDown {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        :root {
            --primary: #0a3d8c;
            --primary-dark: #072d66;
            --accent: #d95b26;
            --bg: #f0f2f5;
            --sidebar-bg: #1a1a2e;
            --white: #ffffff;
            --gray-50: #f8f9fa;
            --gray-100: #f0f1f3;
            --gray-200: #e2e5e9;
            --gray-500: #6c757d;
            --gray-700: #495057;
            --gray-900: #212529;
            --success: #10b981;
            --warning: #f59e0b;
            --danger: #ef4444;
            --info: #3b82f6;
            --sidebar-w: 260px;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', sans-serif;
            background: var(--bg);
            color: var(--gray-900);
            display: flex;
            min-height: 100vh;
        }

        /* ===== Sidebar ===== */
        .sidebar {
            width: var(--sidebar-w);
            background: var(--sidebar-bg);
            color: white;
            position: fixed;
            top: 0; left: 0; bottom: 0;
            display: flex;
            flex-direction: column;
            z-index: 100;
            transition: transform 0.3s ease;
        }
        .sidebar-logo {
            padding: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.75rem;
            border-bottom: 1px solid rgba(255,255,255,0.08);
        }
        .sidebar-logo i { font-size: 1.5rem; color: var(--accent); }
        .sidebar-logo span { font-size: 0.95rem; font-weight: 700; }
        .sidebar-logo small { display: block; font-size: 0.7rem; color: rgba(255,255,255,0.5); font-weight: 400; margin-top: 2px; }
        .sidebar-nav { flex: 1; padding: 1rem 0; overflow-y: auto; }
        .nav-section-label {
            padding: 0.5rem 1.5rem;
            font-size: 0.65rem;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: rgba(255,255,255,0.3);
            font-weight: 700;
            margin-top: 0.5rem;
        }
        .sidebar-nav a {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            padding: 0.7rem 1.5rem;
            color: rgba(255,255,255,0.65);
            text-decoration: none;
            font-size: 0.875rem;
            font-weight: 500;
            transition: all 0.2s;
            position: relative;
        }
        .sidebar-nav a:hover, .sidebar-nav a.active {
            background: rgba(255,255,255,0.08);
            color: white;
        }
        .sidebar-nav a.active { border-right: 3px solid var(--accent); }
        .sidebar-nav a .badge-count {
            margin-left: auto;
            background: var(--accent);
            color: white;
            font-size: 0.7rem;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 10px;
            min-width: 20px;
            text-align: center;
        }
        .sidebar-user {
            padding: 1rem 1.5rem;
            border-top: 1px solid rgba(255,255,255,0.08);
            display: flex;
            align-items: center;
            gap: 0.75rem;
            cursor: pointer;
            transition: background 0.2s;
        }
        .sidebar-user:hover { background: rgba(255,255,255,0.06); }
        .sidebar-avatar {
            width: 36px; height: 36px;
            border-radius: 50%;
            background: linear-gradient(135deg, var(--primary), var(--accent));
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.8rem;
            font-weight: 700;
            flex-shrink: 0;
        }
        .sidebar-user-info { flex: 1; min-width: 0; }
        .sidebar-user-info .name { font-size: 0.82rem; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .sidebar-user-info .role { font-size: 0.7rem; color: rgba(255,255,255,0.5); }
        .sidebar-footer { padding: 0.75rem 1.5rem; border-top: 1px solid rgba(255,255,255,0.08); }
        .sidebar-footer a {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.4rem 0;
            color: rgba(255,255,255,0.5);
            text-decoration: none;
            font-size: 0.8rem;
            transition: color 0.2s;
        }
        .sidebar-footer a:hover { color: var(--danger); }

        /* ===== Main Content ===== */
        .main-content {
            margin-left: var(--sidebar-w);
            flex: 1;
            padding: 1.5rem 2rem;
            max-width: 100%;
        }
        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.5rem;
            flex-wrap: wrap;
            gap: 1rem;
        }
        .topbar h2 { font-size: 1.35rem; font-weight: 700; }
        .topbar-left { display: flex; align-items: center; gap: 0.75rem; }
        .topbar-right { display: flex; align-items: center; gap: 0.75rem; }
        .sidebar-toggle {
            display: none;
            background: none;
            border: 1px solid var(--gray-200);
            border-radius: 8px;
            padding: 0.5rem 0.65rem;
            cursor: pointer;
            font-size: 1rem;
        }
        .user-badge {
            background: var(--primary);
            color: white;
            padding: 0.35rem 0.8rem;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
        }

        /* ===== Sections ===== */
        .page-section { display: none; }
        .page-section.active { display: block; }

        /* Welcome Banner */
        .welcome-card {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: white;
            border-radius: 16px;
            padding: 1.75rem 2rem;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1rem;
        }
        .welcome-card h3 { font-size: 1.25rem; margin-bottom: 0.25rem; }
        .welcome-card p { opacity: 0.85; font-size: 0.9rem; }
        .welcome-card .btn-accent {
            background: var(--accent);
            color: white;
            border: none;
            padding: 0.6rem 1.25rem;
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.85rem;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.2s;
        }
        .welcome-card .btn-accent:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(217,91,38,0.4); }

        /* Stats Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        .stat-card {
            background: var(--white);
            border-radius: 12px;
            padding: 1.25rem;
            border: 1px solid var(--gray-100);
            display: flex;
            align-items: center;
            gap: 1rem;
        }
        .stat-icon {
            width: 48px; height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.1rem;
            flex-shrink: 0;
        }
        .stat-icon.blue { background: rgba(59,130,246,0.1); color: var(--info); }
        .stat-icon.green { background: rgba(16,185,129,0.1); color: var(--success); }
        .stat-icon.orange { background: rgba(245,158,11,0.1); color: var(--warning); }
        .stat-icon.red { background: rgba(239,68,68,0.1); color: var(--danger); }
        .stat-info .label { font-size: 0.75rem; color: var(--gray-500); font-weight: 500; }
        .stat-info .value { font-size: 1.5rem; font-weight: 800; color: var(--gray-900); line-height: 1.2; }

        /* Cards */
        .card {
            background: var(--white);
            border-radius: 14px;
            border: 1px solid var(--gray-100);
            margin-bottom: 1.5rem;
            overflow: hidden;
        }
        .card-header {
            padding: 1.25rem 1.5rem;
            border-bottom: 1px solid var(--gray-100);
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 0.5rem;
        }
        .card-header h3 { font-size: 1rem; font-weight: 700; display: flex; align-items: center; gap: 0.5rem; }
        .card-body { padding: 1.5rem; }

        /* Leave Balance Grid */
        .leave-balance-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1rem;
        }
        .balance-card {
            padding: 1rem;
            border-radius: 10px;
            border: 1px solid var(--gray-100);
            text-align: center;
        }
        .balance-card .type-label { font-size: 0.78rem; font-weight: 600; color: var(--gray-500); margin-bottom: 0.5rem; }
        .balance-remaining { font-size: 1.75rem; font-weight: 800; color: var(--primary); }
        .balance-detail { font-size: 0.7rem; color: var(--gray-500); margin-top: 0.25rem; }
        .balance-bar { width: 100%; height: 6px; background: var(--gray-100); border-radius: 3px; margin-top: 0.5rem; overflow: hidden; }
        .balance-bar-fill { height: 100%; border-radius: 3px; background: var(--primary); transition: width 0.5s ease; }
        .balance-bar-fill.warning { background: var(--warning); }
        .balance-bar-fill.danger { background: var(--danger); }

        /* Table */
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
        thead th {
            text-align: left;
            padding: 0.75rem 1rem;
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--gray-500);
            font-weight: 600;
            border-bottom: 2px solid var(--gray-100);
            white-space: nowrap;
        }
        tbody td {
            padding: 0.75rem 1rem;
            border-bottom: 1px solid var(--gray-100);
            vertical-align: middle;
        }
        tbody tr:hover { background: var(--gray-50); }
        tbody tr:last-child td { border-bottom: none; }

        /* Status badges */
        .status { display: inline-flex; align-items: center; gap: 4px; padding: 3px 10px; border-radius: 20px; font-size: 0.72rem; font-weight: 600; }
        .status.pending { background: rgba(245,158,11,0.1); color: #d97706; }
        .status.approved { background: rgba(16,185,129,0.1); color: #059669; }
        .status.rejected { background: rgba(239,68,68,0.1); color: #dc2626; }
        .status.awaiting { background: var(--gray-50); color: var(--gray-400); }

        /* Approval Cards */
        .approval-card {
            border: 1px solid var(--gray-100);
            border-radius: 12px;
            padding: 1.25rem;
            margin-bottom: 1rem;
            background: var(--white);
            transition: box-shadow 0.2s;
        }
        .approval-card:hover { box-shadow: 0 4px 16px rgba(0,0,0,0.06); }
        .approval-card .topline {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 0.75rem;
            flex-wrap: wrap;
            gap: 0.5rem;
        }
        .approval-card .staff-name { font-weight: 700; font-size: 0.95rem; }
        .approval-card .leave-type-badge {
            background: rgba(10,61,140,0.08);
            color: var(--primary);
            padding: 3px 10px;
            border-radius: 6px;
            font-size: 0.75rem;
            font-weight: 600;
        }
        .approval-card .details { display: grid; grid-template-columns: 1fr 1fr; gap: 0.5rem; margin-bottom: 0.75rem; }
        .approval-card .detail-item { font-size: 0.8rem; color: var(--gray-500); }
        .approval-card .detail-item strong { color: var(--gray-700); }
        .approval-card .reason { font-size: 0.85rem; color: var(--gray-700); background: var(--gray-50); padding: 0.75rem; border-radius: 8px; margin-bottom: 0.75rem; font-style: italic; }
        .approval-steps { display: flex; gap: 0.75rem; margin-bottom: 0.75rem; flex-wrap: wrap; }
        .approval-step { display: flex; align-items: center; gap: 4px; font-size: 0.72rem; font-weight: 600; padding: 4px 10px; border-radius: 6px; background: var(--gray-50); }
        .approval-step.done { background: rgba(16,185,129,0.1); color: #059669; }
        .approval-step.waiting { background: rgba(245,158,11,0.1); color: #d97706; }
        .approval-step.rejected { background: rgba(239,68,68,0.1); color: #dc2626; }
        .approval-step.locked { background: var(--gray-50); color: var(--gray-400); }

        /* Marketing sheet styles */
        #prospectTable input, #prospectTable select { width: 100%; min-width: 80px; padding: 6px 8px; border: 1px solid var(--gray-200); border-radius: 6px; font-size: 0.8rem; }
        #prospectTable input:focus, #prospectTable select:focus { border-color: var(--primary); outline: none; box-shadow: 0 0 0 2px rgba(30,58,138,0.1); }
        .btn-remove-row { background: none; border: none; color: var(--gray-400); cursor: pointer; font-size: 0.85rem; padding: 4px; }
        .btn-remove-row:hover { color: #dc2626; }
        .mkt-detail-modal { background: var(--gray-50); border: 1px solid var(--gray-200); border-radius: 12px; padding: 1.25rem; margin-top: 1rem; }
        .approval-actions { display: flex; gap: 0.5rem; align-items: center; }
        .approval-actions textarea {
            flex: 1;
            border: 2px solid var(--gray-200);
            border-radius: 8px;
            padding: 0.5rem;
            font-size: 0.82rem;
            font-family: inherit;
            resize: none;
            min-height: 38px;
            outline: none;
        }
        .approval-actions textarea:focus { border-color: var(--primary); }
        .btn-approve, .btn-reject {
            padding: 0.5rem 1rem;
            border: none;
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.8rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: all 0.2s;
            font-family: inherit;
        }
        .btn-approve { background: var(--success); color: white; }
        .btn-approve:hover { background: #059669; }
        .btn-reject { background: var(--danger); color: white; }
        .btn-reject:hover { background: #dc2626; }

        /* Form Styles */
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
        .form-group { margin-bottom: 1rem; }
        .form-group.full { grid-column: 1 / -1; }
        .form-group label { display: block; font-size: 0.8rem; font-weight: 600; color: var(--gray-700); margin-bottom: 0.4rem; }
        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            padding: 0.65rem 0.85rem;
            border: 2px solid var(--gray-200);
            border-radius: 8px;
            font-size: 0.88rem;
            font-family: inherit;
            outline: none;
            transition: all 0.2s;
        }
        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(10,61,140,0.08);
        }
        .btn-submit {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: white;
            border: none;
            padding: 0.75rem 2rem;
            border-radius: 10px;
            font-weight: 600;
            font-size: 0.9rem;
            cursor: pointer;
            font-family: inherit;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.2s;
        }
        .btn-submit:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(10,61,140,0.3); }

        .btn-remove {
            background: #fee2e2; color: #dc2626; border: 1px solid #fecaca; border-radius: 6px;
            padding: 6px 10px; cursor: pointer; font-size: 0.8rem; transition: all 0.2s;
        }
        .btn-remove:hover { background: #dc2626; color: #fff; }

        .alert { padding: 0.75rem 1rem; border-radius: 8px; font-size: 0.85rem; margin-bottom: 1rem; display: flex; align-items: center; gap: 8px; }
        .alert-success { background: #f0fdf4; color: #16a34a; border: 1px solid #bbf7d0; }
        .alert-error { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; }
        .alert-info { background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; }

        .empty-state {
            text-align: center;
            padding: 3rem 1rem;
            color: var(--gray-500);
        }
        .empty-state i { font-size: 2.5rem; margin-bottom: 1rem; opacity: 0.3; }
        .empty-state p { font-size: 0.9rem; }

        /* Staff list */
        .staff-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            background: var(--gray-50);
            border-radius: 20px;
            font-size: 0.78rem;
            font-weight: 500;
        }
        .staff-chip .dot {
            width: 8px; height: 8px;
            border-radius: 50%;
            background: var(--success);
        }

        /* ===== Responsive ===== */
        @media (max-width: 1024px) {
            .stats-grid { grid-template-columns: repeat(2, 1fr); }
            .leave-balance-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 768px) {
            .sidebar {
                transform: translateX(-100%);
            }
            .sidebar.open {
                transform: translateX(0);
            }
            .main-content {
                margin-left: 0;
                padding: 1rem;
            }
            .sidebar-toggle { display: block; }
            .stats-grid { grid-template-columns: 1fr 1fr; }
            .leave-balance-grid { grid-template-columns: 1fr; }
            .form-grid { grid-template-columns: 1fr; }
            .welcome-card { flex-direction: column; text-align: center; }
            .approval-card .details { grid-template-columns: 1fr; }
        }
        @media (max-width: 480px) {
            .stats-grid { grid-template-columns: 1fr; }
            .topbar { flex-direction: column; align-items: flex-start; }
        }

        /* Sidebar overlay for mobile */
        .sidebar-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.5);
            z-index: 99;
        }
        .sidebar-overlay.active { display: block; }

        /* ===== EOD Report Styles ===== */
        .eod-input {
            width: 100%;
            padding: 6px 8px;
            border: 1px solid var(--gray-200);
            border-radius: 6px;
            font-size: 0.8rem;
            font-family: inherit;
            outline: none;
            transition: border-color 0.2s;
            min-width: 100px;
        }
        .eod-input:focus { border-color: var(--primary); }
        select.eod-input { min-width: 120px; }
        #pipeline-table td, #proj-table td, #disb-table td, #val-table td, #opt-table td {
            padding: 6px 4px;
        }

        /* EOD Detail Modal */
        .eod-modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.5);
            z-index: 1000;
            align-items: center;
            justify-content: center;
            padding: 1rem;
        }
        .eod-modal-overlay.active { display: flex; }
        .eod-modal {
            background: var(--white);
            border-radius: 16px;
            width: 100%;
            max-width: 900px;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
        }
        .eod-modal-header {
            padding: 1.25rem 1.5rem;
            border-bottom: 1px solid var(--gray-100);
            display: flex;
            align-items: center;
            justify-content: space-between;
            position: sticky;
            top: 0;
            background: var(--white);
            border-radius: 16px 16px 0 0;
            z-index: 1;
        }
        .eod-modal-header h3 { font-size: 1rem; display: flex; align-items: center; gap: 8px; }
        .eod-modal-close {
            background: none;
            border: none;
            font-size: 1.25rem;
            color: var(--gray-500);
            cursor: pointer;
            padding: 4px;
        }
        .eod-modal-close:hover { color: var(--danger); }
        .eod-modal-body { padding: 1.5rem; }
        .eod-modal-section {
            margin-bottom: 1.25rem;
            background: var(--gray-50);
            border-radius: 10px;
            padding: 1rem 1.25rem;
            border: 1px solid var(--gray-100);
        }
        .eod-modal-section h4 {
            font-size: 0.82rem;
            font-weight: 700;
            color: var(--primary);
            margin-bottom: 0.75rem;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
            gap: 0.75rem;
        }
        .kpi-item {
            text-align: center;
            padding: 0.75rem;
            background: var(--white);
            border-radius: 8px;
            border: 1px solid var(--gray-100);
        }
        .kpi-item .kpi-label { font-size: 0.68rem; color: var(--gray-500); font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; }
        .kpi-item .kpi-value { font-size: 1.15rem; font-weight: 800; color: var(--primary); margin-top: 2px; }

        /* Dark Mode */
        body.dark-mode {
            --bg: #0f1419;
            --white: #1a2332;
            --gray-50: #1e2a3a;
            --gray-100: #263545;
            --gray-200: #334155;
            --gray-500: #94a3b8;
            --gray-700: #cbd5e1;
            --gray-900: #f1f5f9;
            --sidebar-bg: #0c1220;
        }
        body.dark-mode .main-content { background: var(--bg); }
        body.dark-mode .sidebar { background: var(--sidebar-bg); }
        body.dark-mode .card { border-color: var(--gray-200); background: var(--white); }
        body.dark-mode .stat-card { border-color: var(--gray-200); background: var(--white); }
        body.dark-mode input, body.dark-mode select, body.dark-mode textarea {
            background: var(--gray-50); color: var(--gray-900); border-color: var(--gray-200);
        }
        body.dark-mode input::placeholder { color: var(--gray-500); }
        body.dark-mode input:disabled { background: var(--gray-100); color: var(--gray-500); }
        body.dark-mode input:focus, body.dark-mode select:focus, body.dark-mode textarea:focus {
            border-color: #3b82f6;
            box-shadow: 0 0 0 2px rgba(59,130,246,0.2);
        }
        body.dark-mode .welcome-card { background: linear-gradient(135deg, #1e3a5f, #162d4a); border: 1px solid #2d4a6f; }
        body.dark-mode table thead th { border-color: var(--gray-200); color: var(--gray-500); background: var(--gray-50); }
        body.dark-mode table tbody td { border-color: var(--gray-200); color: var(--gray-700); }
        body.dark-mode table tbody tr:hover { background: rgba(59,130,246,0.06); }
        body.dark-mode .alert { border-color: var(--gray-200); background: var(--gray-50); }
        body.dark-mode .topbar h2 { color: var(--gray-900); }
        body.dark-mode .card-header { border-bottom-color: var(--gray-200); }
        body.dark-mode .card-header h3 { color: var(--gray-900); }

        /* Dark mode — EOD form sections */
        body.dark-mode .eod-section-box {
            background: var(--gray-50) !important;
            border-color: var(--gray-200) !important;
        }
        body.dark-mode .eod-section-box h4 { color: #60a5fa !important; }
        body.dark-mode .table-wrap {
            background: var(--white) !important;
            border-color: var(--gray-200) !important;
        }
        body.dark-mode .eod-input {
            background: var(--gray-50); color: var(--gray-900); border-color: var(--gray-200);
        }
        body.dark-mode .eod-input:focus { border-color: #3b82f6; }
        body.dark-mode .eod-input::placeholder { color: var(--gray-500); }

        /* Dark mode — EOD modal */
        body.dark-mode .eod-modal { background: var(--white); border: 1px solid var(--gray-200); }
        body.dark-mode .eod-modal-header { background: var(--white); border-bottom-color: var(--gray-200); }
        body.dark-mode .eod-modal-header h3 { color: var(--gray-900); }
        body.dark-mode .eod-modal-section { background: var(--gray-50); border-color: var(--gray-200); }
        body.dark-mode .eod-modal-section h4 { color: #60a5fa; }

        /* Dark mode — stat icon backgrounds */
        body.dark-mode .stat-icon.blue { background: rgba(59,130,246,0.15); }
        body.dark-mode .stat-icon.green { background: rgba(16,185,129,0.15); }
        body.dark-mode .stat-icon.orange { background: rgba(245,158,11,0.15); }
        body.dark-mode .stat-icon.red { background: rgba(239,68,68,0.15); }

        /* Dark mode — approval cards */
        body.dark-mode .approval-card { background: var(--white); border-color: var(--gray-200); }
        body.dark-mode .approval-card:hover { box-shadow: 0 4px 16px rgba(0,0,0,0.3); }
        body.dark-mode .approval-card .reason { background: var(--gray-50); color: var(--gray-700); }
        body.dark-mode .approval-step { background: var(--gray-50); }

        /* Dark mode — status badges */
        body.dark-mode .status.pending { background: rgba(245,158,11,0.15); }
        body.dark-mode .status.approved { background: rgba(16,185,129,0.15); }
        body.dark-mode .status.rejected { background: rgba(239,68,68,0.15); }

        /* Dark mode — balance cards */
        body.dark-mode .balance-card { background: var(--gray-50); border-color: var(--gray-200); }
        body.dark-mode .balance-bar { background: var(--gray-200); }

        /* Dark mode — notifications */
        body.dark-mode .notif-dropdown { background: var(--white); border-color: var(--gray-200); box-shadow: 0 10px 40px rgba(0,0,0,0.4); }
        body.dark-mode .notif-dropdown-header { border-bottom-color: var(--gray-200); color: var(--gray-900); }
        body.dark-mode .notif-item { border-bottom-color: var(--gray-200); }
        body.dark-mode .notif-item:hover { background: var(--gray-50); }

        /* Dark mode — KPI items */
        body.dark-mode .kpi-item { background: var(--gray-50); border-color: var(--gray-200); }

        /* Dark mode — calendar */
        body.dark-mode .cal-day { color: var(--gray-700); }
        body.dark-mode .cal-day:hover { background: var(--gray-200); }

        /* Dark mode — scrollbar */
        body.dark-mode ::-webkit-scrollbar { width: 8px; }
        body.dark-mode ::-webkit-scrollbar-track { background: var(--bg); }
        body.dark-mode ::-webkit-scrollbar-thumb { background: var(--gray-200); border-radius: 4px; }
        body.dark-mode ::-webkit-scrollbar-thumb:hover { background: var(--gray-500); }

        /* Dark mode — btn-add-row */
        body.dark-mode .btn-add-row { background: #2563eb !important; }

        /* Dark mode — Technician EOD & inline-styled sections */
        body.dark-mode #page-tech-eod > div:first-child {
            background: linear-gradient(135deg, #0f2942 0%, #1a3f6b 50%, #244f82 100%) !important;
        }
        body.dark-mode #page-tech-eod div[style*="background:white"],
        body.dark-mode #page-tech-eod div[style*="background: white"],
        body.dark-mode #page-tracking-sales-eod div[style*="background:white"],
        body.dark-mode #page-tracking-sales-eod div[style*="background: white"],
        body.dark-mode .page-section div[style*="background:white"],
        body.dark-mode .page-section div[style*="background: white"] {
            background: var(--white) !important;
            border-color: var(--gray-200) !important;
        }
        /* Tinted info cards in Additional Info */
        body.dark-mode #page-tech-eod div[style*="background:#eff6ff"],
        body.dark-mode #page-tech-eod div[style*="background:#fef2f2"],
        body.dark-mode #page-tech-eod div[style*="background:#fffbeb"],
        body.dark-mode #page-tech-eod div[style*="background:#ecfdf5"],
        body.dark-mode #page-tech-eod div[style*="background:#f5f3ff"] {
            background: var(--gray-50) !important;
            border-color: var(--gray-200) !important;
        }
        /* Summary stat cards with alpha-hex backgrounds */
        body.dark-mode #page-tech-eod div[style*="background:#3b82f608"],
        body.dark-mode #page-tech-eod div[style*="background:#f59e0b08"],
        body.dark-mode #page-tech-eod div[style*="background:#ef444408"],
        body.dark-mode #page-tech-eod div[style*="background:#8b5cf608"],
        body.dark-mode #page-tech-eod div[style*="background:#10b98108"],
        body.dark-mode #page-tech-eod div[style*="background:#06b6d408"],
        body.dark-mode #page-tech-eod div[style*="background:#6366f108"] {
            background: var(--gray-50) !important;
            border-color: var(--gray-200) !important;
        }
        /* Job entry cards */
        body.dark-mode .tech-job-entry {
            background: var(--white) !important;
            border-color: var(--gray-200) !important;
        }
        body.dark-mode .tech-job-entry > div:first-child {
            background: linear-gradient(135deg, #42320a, #523f0d) !important;
            border-bottom-color: var(--gray-200) !important;
        }
        body.dark-mode .tech-job-entry > div:first-child strong { color: #fbbf24 !important; }
        /* Empty state placeholder */
        body.dark-mode #tech-jobs-empty {
            border-color: var(--gray-200) !important;
            color: var(--gray-500) !important;
        }
        /* Labels in dark mode */
        body.dark-mode #page-tech-eod label,
        body.dark-mode #page-tech-eod span[style*="font-weight:700"],
        body.dark-mode #page-tracking-sales-eod label {
            color: var(--gray-700) !important;
        }
        /* Section headers (Daily Summary, Job Details, etc) */
        body.dark-mode #page-tech-eod h3,
        body.dark-mode #page-tracking-sales-eod h3 {
            color: var(--gray-900) !important;
        }
        /* Report date label */
        body.dark-mode #page-tech-eod > div:nth-child(3) label,
        body.dark-mode #page-tech-eod > div:nth-child(4) label {
            color: var(--gray-700) !important;
        }
        /* Today submitted banner */
        body.dark-mode div[style*="background:linear-gradient(135deg,#ecfdf5,#d1fae5)"] {
            background: rgba(16,185,129,0.1) !important;
            border-color: rgba(16,185,129,0.3) !important;
        }
        body.dark-mode div[style*="background:linear-gradient(135deg,#ecfdf5,#d1fae5)"] div[style*="color:#065f46"] { color: #6ee7b7 !important; }
        body.dark-mode div[style*="background:linear-gradient(135deg,#ecfdf5,#d1fae5)"] div[style*="color:#047857"] { color: #34d399 !important; }
        /* Form control override for dark mode */
        body.dark-mode .form-control {
            background: var(--gray-50) !important;
            color: var(--gray-900) !important;
            border-color: var(--gray-200) !important;
        }
        body.dark-mode .form-control:focus {
            box-shadow: 0 0 0 3px rgba(59,130,246,0.2) !important;
        }
        /* data-table in dark mode */
        body.dark-mode .data-table { background: var(--white); }
        body.dark-mode .data-table th { background: var(--gray-50) !important; color: var(--gray-500) !important; border-color: var(--gray-200) !important; }
        body.dark-mode .data-table td { border-color: var(--gray-200) !important; color: var(--gray-700) !important; }
        /* Page headers */
        body.dark-mode .page-header .page-title { color: var(--gray-900) !important; }
        body.dark-mode .page-header p { color: var(--gray-500) !important; }
        /* Collections & Tracking team pages */
        body.dark-mode div[style*="background:var(--gray-50)"] {
            background: var(--gray-50) !important;
        }
        /* Topbar dark mode */
        body.dark-mode .topbar {
            background: var(--white) !important;
            border-bottom-color: var(--gray-200) !important;
        }
        /* Sidebar section labels dark mode */
        body.dark-mode .sidebar-section { color: var(--gray-500) !important; }
        /* Overview/Installation pages inline white backgrounds */
        body.dark-mode div[style*="background:linear-gradient(135deg,#f8fafc,#f1f5f9)"] {
            background: var(--gray-50) !important;
        }
        /* Team reports summary cards */
        body.dark-mode div[style*="background:var(--gray-50)"][style*="border-radius:12px"] {
            background: var(--gray-50) !important;
            border-color: var(--gray-200) !important;
        }

        /* ═══════════════════════════════════════════════════
           COMPREHENSIVE DARK MODE — ALL INLINE STYLES
           ═══════════════════════════════════════════════════ */

        /* Generic: any element with background:#fff or background:white */
        body.dark-mode [style*="background:#fff"],
        body.dark-mode [style*="background: #fff"],
        body.dark-mode [style*="background:white"],
        body.dark-mode [style*="background: white"] {
            background: var(--white) !important;
            border-color: var(--gray-200) !important;
        }

        /* Generic: hardcoded text colors → use CSS variable equivalents */
        body.dark-mode [style*="color:#111827"],
        body.dark-mode [style*="color: #111827"] { color: var(--gray-900) !important; }
        body.dark-mode [style*="color:#374151"],
        body.dark-mode [style*="color: #374151"] { color: var(--gray-700) !important; }
        body.dark-mode [style*="color:#6b7280"],
        body.dark-mode [style*="color: #6b7280"] { color: var(--gray-500) !important; }
        body.dark-mode [style*="color:#9ca3af"],
        body.dark-mode [style*="color: #9ca3af"] { color: var(--gray-500) !important; }
        body.dark-mode [style*="color:#1f2937"],
        body.dark-mode [style*="color: #1f2937"] { color: var(--gray-700) !important; }
        body.dark-mode [style*="color:#4b5563"],
        body.dark-mode [style*="color: #4b5563"] { color: var(--gray-500) !important; }

        /* Generic: hardcoded border colors */
        body.dark-mode [style*="border:1px solid #e5e7eb"],
        body.dark-mode [style*="border: 1px solid #e5e7eb"] { border-color: var(--gray-200) !important; }
        body.dark-mode [style*="border:1px solid #f3f4f6"],
        body.dark-mode [style*="border: 1px solid #f3f4f6"] { border-color: var(--gray-200) !important; }
        body.dark-mode [style*="border-bottom:1px solid #f3f4f6"] { border-bottom-color: var(--gray-200) !important; }

        /* Generic: light gray backgrounds */
        body.dark-mode [style*="background:#f9fafb"],
        body.dark-mode [style*="background: #f9fafb"],
        body.dark-mode [style*="background:#f3f4f6"],
        body.dark-mode [style*="background: #f3f4f6"],
        body.dark-mode [style*="background:#fafbfc"] {
            background: var(--gray-50) !important;
        }

        /* Collection Overview — Gauge hero panel (keep dark gradient) */
        body.dark-mode #page-collection-overview [style*="background:linear-gradient(135deg, #0a3d8c"] {
            background: linear-gradient(135deg, #0c1a3d 0%, #132952 100%) !important;
        }
        /* Collection Overview — disposition bar area */
        body.dark-mode #page-collection-overview [style*="background:#d1d5db"] {
            background: var(--gray-200) !important;
        }

        /* Overdue panel */
        body.dark-mode [style*="border:1px solid #fecaca"],
        body.dark-mode [style*="border: 1px solid #fecaca"] {
            border-color: #5a2020 !important;
        }
        body.dark-mode [style*="background:#fef2f2"],
        body.dark-mode [style*="background: #fef2f2"] {
            background: rgba(239, 68, 68, 0.08) !important;
        }
        body.dark-mode [style*="background:#fffbeb"],
        body.dark-mode [style*="background: #fffbeb"] {
            background: rgba(245, 158, 11, 0.08) !important;
        }

        /* Team Collections — dark banner */
        body.dark-mode [style*="background:linear-gradient(135deg,#1e293b"] {
            background: linear-gradient(135deg, #0f172a 0%, #1a2332 100%) !important;
        }

        /* Team Collections — leaderboard / medals */
        body.dark-mode [style*="background:linear-gradient(90deg,#fef3c7"] {
            background: linear-gradient(90deg, rgba(217, 119, 6, 0.12), transparent) !important;
        }
        body.dark-mode [style*="background:linear-gradient(90deg,#e5e7eb"] {
            background: linear-gradient(90deg, rgba(156, 163, 175, 0.12), transparent) !important;
        }
        body.dark-mode [style*="background:linear-gradient(90deg,#fed7aa"] {
            background: linear-gradient(90deg, rgba(234, 88, 12, 0.12), transparent) !important;
        }

        /* Sticky header rows in tables */
        body.dark-mode tr[style*="background:#f9fafb"],
        body.dark-mode [style*="position:sticky"][style*="background:#f9fafb"] {
            background: var(--gray-50) !important;
        }
        body.dark-mode [style*="position:sticky"][style*="background:#fef2f2"] {
            background: rgba(239, 68, 68, 0.1) !important;
        }

        /* Gradient icon boxes — keep gradients but darken slightly */
        body.dark-mode [style*="background:linear-gradient(135deg,#10b981"] { opacity: 0.9; }
        body.dark-mode [style*="background:linear-gradient(135deg,#3b82f6"] { opacity: 0.9; }
        body.dark-mode [style*="background:linear-gradient(135deg,#ef4444"] { opacity: 0.9; }
        body.dark-mode [style*="background:linear-gradient(135deg,#f59e0b"] { opacity: 0.9; }

        /* Rate badge pills */
        body.dark-mode span[style*="border-radius:10px"][style*="font-weight:700"] { opacity: 0.95; }

        /* Select dropdowns with inline background:white */
        body.dark-mode select[style*="background:white"],
        body.dark-mode select[style*="background: white"] {
            background: var(--gray-50) !important;
            color: var(--gray-900) !important;
            border-color: var(--gray-200) !important;
        }

        /* Heatmap compliance grid */
        body.dark-mode [style*="background:linear-gradient(135deg,#f0fdf4"] {
            background: rgba(16, 185, 129, 0.08) !important;
        }

        /* Form controls inside dark mode */
        body.dark-mode input[style*="background:white"],
        body.dark-mode input[style*="background: white"],
        body.dark-mode textarea[style*="background:white"],
        body.dark-mode textarea[style*="background: white"] {
            background: var(--gray-50) !important;
            color: var(--gray-900) !important;
            border-color: var(--gray-200) !important;
        }

        /* Alert backgrounds in dark mode */
        body.dark-mode .alert-success { background: rgba(16,185,129,0.1) !important; border-color: rgba(16,185,129,0.2) !important; color: #6ee7b7 !important; }
        body.dark-mode .alert-error { background: rgba(239,68,68,0.1) !important; border-color: rgba(239,68,68,0.2) !important; color: #fca5a5 !important; }
        body.dark-mode .alert-info { background: rgba(59,130,246,0.1) !important; border-color: rgba(59,130,246,0.2) !important; color: #93c5fd !important; }

        /* Stacked progress bar in dark mode — keep colors vivid */
        body.dark-mode [style*="background:#f3f4f6"][style*="border-radius:8px"][style*="overflow:hidden"] {
            background: var(--gray-200) !important;
        }

        /* Box shadow for hover on dark mode */
        body.dark-mode [style*="box-shadow:0 1px 4px rgba(0,0,0,0.04)"] {
            box-shadow: 0 1px 4px rgba(0,0,0,0.2) !important;
        }
        body.dark-mode [style*="box-shadow:0 1px 3px rgba(0,0,0,0.04)"] {
            box-shadow: 0 1px 3px rgba(0,0,0,0.2) !important;
        }

        /* Daily collection table alternate row */
        body.dark-mode tr[style*="background:#fafbfc"] {
            background: var(--gray-50) !important;
        }

        /* Marketing detail modal */
        body.dark-mode .mkt-detail-modal { background: var(--gray-50) !important; border-color: var(--gray-200) !important; }

        /* Empty state color */
        body.dark-mode .empty-state { color: var(--gray-500) !important; }

        /* User badge in topbar */
        body.dark-mode .user-badge { background: #1e40af; }

        /* Leave balance cards */
        body.dark-mode .balance-remaining { color: #60a5fa; }

        /* Staff chip */
        body.dark-mode .staff-chip { background: var(--gray-50); color: var(--gray-700); }

        /* Form labels in dark mode */
        body.dark-mode .form-group label { color: var(--gray-700) !important; }

        /* Btn-submit stays vivid */
        body.dark-mode .btn-submit { box-shadow: 0 6px 20px rgba(30,58,200,0.3); }

        /* Btn-remove in dark mode */
        body.dark-mode .btn-remove { background: rgba(239,68,68,0.15); border-color: rgba(239,68,68,0.3); color: #fca5a5; }
        body.dark-mode .btn-remove:hover { background: #dc2626; color: #fff; }

        /* Modal overlay background */
        body.dark-mode .eod-modal-overlay { background: rgba(0,0,0,0.7); }

        /* Approval card leave type badge */
        body.dark-mode .approval-card .leave-type-badge { background: rgba(59,130,246,0.15); color: #93c5fd; }

        /* Body text in sidebar footer */
        body.dark-mode .sidebar-footer a { color: rgba(255,255,255,0.5); }

        /* Topbar search */
        body.dark-mode .search-input { background: var(--gray-50); color: var(--gray-900); border-color: var(--gray-200); }
        body.dark-mode .search-input:focus { border-color: #3b82f6; }

        /* Calendar */
        body.dark-mode .cal-day { background: var(--white); border-color: var(--gray-200); }
        body.dark-mode .cal-day.other-month { background: var(--gray-50); }
        body.dark-mode .cal-day.today { border-color: #3b82f6; }
        body.dark-mode .cal-day.holiday-day { background: rgba(239,68,68,0.08); }

        /* Export button */
        body.dark-mode .btn-export { background: var(--gray-50); border-color: var(--gray-200); color: var(--gray-700); }

        /* Transition for dark mode smoothness */
        body { transition: background-color 0.3s ease, color 0.3s ease; }
        .card, .stat-card, .main-content, .sidebar, input, select, textarea {
            transition: background-color 0.3s ease, color 0.3s ease, border-color 0.3s ease;
        }

        /* Notification Bell */
        .notif-wrapper { position: relative; }
        .notif-btn {
            background: none; border: 1px solid var(--gray-200); border-radius: 10px;
            padding: 8px 10px; cursor: pointer; font-size: 1rem; color: var(--gray-700);
            position: relative; transition: all 0.2s;
        }
        .notif-btn:hover { background: var(--gray-50); }
        .notif-badge {
            position: absolute; top: -4px; right: -4px;
            background: var(--danger); color: white; font-size: 0.6rem; font-weight: 700;
            width: 18px; height: 18px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
        }
        .notif-dropdown {
            display: none; position: absolute; right: 0; top: calc(100% + 8px);
            width: 360px; max-height: 450px; overflow-y: auto;
            background: var(--white); border: 1px solid var(--gray-200);
            border-radius: 12px; box-shadow: 0 10px 40px rgba(0,0,0,0.15); z-index: 200;
        }
        .notif-dropdown.show { display: block; }
        .notif-dropdown-header { padding: 12px 16px; border-bottom: 1px solid var(--gray-100); font-weight: 700; font-size: 0.9rem; }
        .notif-item {
            display: flex; gap: 10px; padding: 10px 16px; border-bottom: 1px solid var(--gray-100);
            cursor: pointer; transition: background 0.2s; font-size: 0.82rem;
        }
        .notif-item:hover { background: var(--gray-50); }
        .notif-item:last-child { border-bottom: none; }
        .notif-icon { width: 32px; height: 32px; border-radius: 8px; display: flex; align-items: center; justify-content: center; font-size: 0.8rem; flex-shrink: 0; }
        .notif-content { flex: 1; min-width: 0; }
        .notif-content .notif-title { font-weight: 600; margin-bottom: 2px; }
        .notif-content .notif-body { color: var(--gray-500); font-size: 0.75rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .notif-content .notif-time { color: var(--gray-500); font-size: 0.68rem; margin-top: 2px; }

        /* Dark mode toggle */
        .dark-toggle {
            background: none; border: 1px solid var(--gray-200); border-radius: 10px;
            padding: 8px 10px; cursor: pointer; font-size: 1rem; color: var(--gray-700);
            transition: all 0.2s;
        }
        .dark-toggle:hover { background: var(--gray-50); }

        /* Search input */
        .search-input {
            padding: 8px 12px 8px 34px; border: 1px solid var(--gray-200); border-radius: 8px;
            font-size: 0.82rem; font-family: inherit; outline: none; width: 100%; max-width: 300px;
            transition: border-color 0.2s; background: var(--white);
        }
        .search-input:focus { border-color: var(--primary); }
        .search-wrap { position: relative; display: inline-block; width: 100%; max-width: 300px; }
        .search-wrap i { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); color: var(--gray-500); font-size: 0.8rem; }

        /* Calendar styles */
        .cal-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 2px; }
        .cal-header { text-align: center; font-size: 0.68rem; font-weight: 700; color: var(--gray-500); padding: 6px; text-transform: uppercase; }
        .cal-day {
            min-height: 70px; padding: 4px; border: 1px solid var(--gray-100); border-radius: 6px;
            font-size: 0.72rem; background: var(--white); position: relative; overflow: hidden;
        }
        .cal-day.other-month { background: var(--gray-50); opacity: 0.5; }
        .cal-day.today { border-color: var(--primary); border-width: 2px; }
        .cal-day-num { font-weight: 700; font-size: 0.75rem; margin-bottom: 2px; }
        .cal-event {
            font-size: 0.62rem; padding: 1px 4px; border-radius: 3px; margin-bottom: 1px;
            overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
        }
        .cal-event.approved { background: rgba(16,185,129,0.15); color: #059669; }
        .cal-event.pending { background: rgba(245,158,11,0.15); color: #d97706; }
        .cal-event.holiday { background: rgba(239,68,68,0.12); color: #dc2626; font-weight: 600; }
        .cal-day.holiday-day { background: #fef2f2; }

        /* Export button */
        .btn-export {
            display: inline-flex; align-items: center; gap: 4px;
            padding: 6px 12px; border: 1px solid var(--gray-200); border-radius: 6px;
            background: var(--white); color: var(--gray-700); font-size: 0.75rem;
            font-weight: 600; cursor: pointer; transition: all 0.2s; text-decoration: none;
            font-family: inherit;
        }
        .btn-export:hover { background: var(--gray-50); border-color: var(--primary); color: var(--primary); }

        /* Announcement card */
        .ann-card { border-left: 4px solid var(--info); padding: 12px 16px; margin-bottom: 10px; background: var(--gray-50); border-radius: 0 8px 8px 0; }
        .ann-card.urgent { border-left-color: var(--danger); }
        .ann-card .ann-title { font-weight: 700; font-size: 0.9rem; margin-bottom: 4px; }
        .ann-card .ann-body { font-size: 0.82rem; color: var(--gray-700); line-height: 1.5; }
        .ann-card .ann-meta { font-size: 0.7rem; color: var(--gray-500); margin-top: 6px; }
    </style>
</head>
<body>
    <!-- Sidebar -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-logo">
            <i class="fas fa-building-user"></i>
            <div>
                <span>OnePay HR</span>
                <small>Staff Portal</small>
            </div>
        </div>
        <nav class="sidebar-nav">
            <div class="nav-section-label">Main</div>
            <a href="#" class="active" data-page="overview"><i class="fas fa-th-large"></i> Dashboard</a>
            <a href="#" data-page="request-leave"><i class="fas fa-calendar-plus"></i> Request Leave</a>
            <a href="#" data-page="my-leaves"><i class="fas fa-calendar-check"></i> My Leaves</a>
            <a href="#" data-page="leave-calendar"><i class="fas fa-calendar-days"></i> Leave Calendar</a>
            <a href="#" data-page="announcements"><i class="fas fa-bullhorn"></i> Announcements
                <?php if (count($announcements) > 0): ?><span class="badge-count"><?= count($announcements) ?></span><?php endif; ?>
            </a>

            <?php if (count($pendingApprovals) > 0 || isManagementRole($staff['role']) || $staff['role'] === 'supervisor'): ?>
            <div class="nav-section-label">Approvals</div>
            <a href="#" data-page="approvals">
                <i class="fas fa-clipboard-check"></i> Pending Approvals
                <?php if (count($pendingApprovals) > 0): ?>
                    <span class="badge-count"><?= count($pendingApprovals) ?></span>
                <?php endif; ?>
            </a>
            <?php endif; ?>

            <?php if ($showEod): ?>
            <div class="nav-section-label">Sales</div>
            <a href="#" data-page="eod-report"><i class="fas fa-file-pen"></i> EOD Report</a>
            <a href="#" data-page="eod-history"><i class="fas fa-clock-rotate-left"></i> My Reports</a>
            <a href="#" data-page="marketing-sheet"><i class="fas fa-bullhorn"></i> Marketing Sheet</a>
            <a href="#" data-page="marketing-history"><i class="fas fa-rectangle-list"></i> My Sheets</a>
            <?php endif; ?>

            <?php if ($isManager || $isAdmin): ?>
            <a href="#" data-page="team-reports"><i class="fas fa-chart-line"></i> Team Reports</a>
            <a href="#" data-page="team-marketing"><i class="fas fa-bullhorn"></i> Team Marketing</a>
            <?php endif; ?>

            <?php if (isManagementRole($staff['role'])): ?>
            <div class="nav-section-label">Management</div>
            <a href="#" data-page="all-leaves"><i class="fas fa-list-check"></i> All Leave Requests</a>
            <a href="#" data-page="manage-staff"><i class="fas fa-users-gear"></i> Manage Staff</a>
            <a href="#" data-page="branch-comparison"><i class="fas fa-chart-bar"></i> Branch Performance</a>
            <?php endif; ?>
            <?php if ($staff['role'] === 'admin'): ?>
            <a href="#" data-page="manage-branches"><i class="fas fa-building-flag"></i> Manage Branches</a>
            <?php endif; ?>

            <div class="nav-section-label">Performance</div>
            <a href="#" data-page="my-reviews"><i class="fas fa-clipboard-list"></i> My Reviews
                <?php if (count($myPendingReviews) > 0): ?><span class="badge-count"><?= count($myPendingReviews) ?></span><?php endif; ?>
            </a>
            <a href="#" data-page="my-goals"><i class="fas fa-bullseye"></i> My Goals</a>
            <?php if ($isManager || $isAdmin || $staff['role'] === 'supervisor'): ?>
            <a href="#" data-page="performance-reviews"><i class="fas fa-user-check"></i> Team Reviews
                <?php if (count($reviewsToManage) > 0): ?><span class="badge-count"><?= count($reviewsToManage) ?></span><?php endif; ?>
            </a>
            <?php endif; ?>
            <?php if ($isManager || $isAdmin): ?>
            <a href="#" data-page="review-cycles"><i class="fas fa-rotate"></i> Review Cycles</a>
            <?php endif; ?>

            <?php if ($showTracking): ?>
            <div class="nav-section-label">Tracking</div>
            <?php if ($isTechnician): ?>
            <a href="#" data-page="new-installation"><i class="fas fa-satellite-dish"></i> New Installation</a>
            <a href="#" data-page="tech-eod"><i class="fas fa-clipboard-check"></i> Daily EOD
                <?php if (!$todayTechEod): ?><span class="badge-count" style="background:var(--warning)">!</span><?php endif; ?>
            </a>
            <a href="#" data-page="my-installations"><i class="fas fa-list-check"></i> My Installations</a>
            <a href="#" data-page="my-tech-eods"><i class="fas fa-clock-rotate-left"></i> My EOD Reports</a>
            <?php endif; ?>
            <a href="#" data-page="installation-overview"><i class="fas fa-chart-bar"></i> Overview</a>
            <?php if ($isTrackMgr): ?>
            <a href="#" data-page="all-installations"><i class="fas fa-database"></i> All Installations</a>
            <a href="#" data-page="team-tech-eods"><i class="fas fa-users-gear"></i> Team Tech EODs</a>
            <?php endif; ?>
            <?php if ($isTrackSales): ?>
            <div class="nav-section-label" style="font-size:0.6rem; margin-top:4px;">Tracking Sales</div>
            <a href="#" data-page="tracking-sales-eod"><i class="fas fa-file-pen"></i> Sales EOD
                <?php if (!$todayTsEod): ?><span class="badge-count" style="background:var(--warning)">!</span><?php endif; ?>
            </a>
            <a href="#" data-page="tracking-sales-history"><i class="fas fa-clock-rotate-left"></i> My Sales Reports</a>
            <?php endif; ?>
            <?php if ($isTrackMgr): ?>
            <a href="#" data-page="team-tracking-sales"><i class="fas fa-chart-line"></i> Team Sales Reports</a>
            <?php endif; ?>
            <?php if ($isMonitor): ?>
            <div class="nav-section-label" style="font-size:0.6rem; margin-top:4px;">Monitoring</div>
            <a href="#" data-page="monitoring-eod"><i class="fas fa-tower-broadcast"></i> Monitoring EOD
                <?php if (!$todayMonEod): ?><span class="badge-count" style="background:var(--warning)">!</span><?php endif; ?>
            </a>
            <a href="#" data-page="my-monitoring-eods"><i class="fas fa-clock-rotate-left"></i> My EOD Reports</a>
            <?php endif; ?>
            <?php if ($isMonitorMgr): ?>
            <?php if (!$isMonitor): ?>
            <div class="nav-section-label" style="font-size:0.6rem; margin-top:4px;">Monitoring</div>
            <?php endif; ?>
            <a href="#" data-page="team-monitoring-eods"><i class="fas fa-users-viewfinder"></i> Team Monitoring EODs</a>
            <?php endif; ?>
            <?php endif; ?>

            <?php if ($showCollections): ?>
            <div class="nav-section-label">Collections</div>
            <?php if ($isPortfolio): ?>
            <a href="#" data-page="monthly-collection"><i class="fas fa-money-bill-wave"></i> Monthly Report
                <?php if (!$thisMonthCollection): ?><span class="badge-count" style="background:var(--warning)">!</span><?php endif; ?>
            </a>
            <a href="#" data-page="collection-history"><i class="fas fa-clock-rotate-left"></i> My Reports</a>
            <a href="#" data-page="payment-reminders"><i class="fas fa-bell"></i> Reminders
                <?php if (count($overdueReminders) > 0): ?><span class="badge-count"><?= count($overdueReminders) ?></span><?php endif; ?>
            </a>
            <?php endif; ?>
            <a href="#" data-page="collection-overview"><i class="fas fa-chart-pie"></i> Collection Overview
            </a>
            <?php if ($isCollSupervisor): ?>
            <a href="#" data-page="team-collections"><i class="fas fa-users-between-lines"></i> Team Collections</a>
            <?php endif; ?>
            <?php endif; ?>

            <?php if ($showInsurance): ?>
            <div class="nav-section-label">Insurance</div>
            <?php if ($isInsStaff): ?>
            <a href="#" data-page="insurance-eod"><i class="fas fa-shield-halved"></i> Insurance EOD
                <?php if (!$todayInsEod): ?><span class="badge-count" style="background:var(--warning)">!</span><?php endif; ?>
            </a>
            <a href="#" data-page="my-insurance-eods"><i class="fas fa-clock-rotate-left"></i> My EOD Reports</a>
            <?php endif; ?>
            <?php if ($isInsMgr): ?>
            <?php if (!$isInsStaff): ?>
            <div class="nav-section-label" style="font-size:0.6rem; margin-top:4px;">Insurance</div>
            <?php endif; ?>
            <a href="#" data-page="team-insurance-eods"><i class="fas fa-users-viewfinder"></i> Team Insurance EODs</a>
            <?php endif; ?>
            <?php endif; ?>
        </nav>
        <div class="sidebar-user" onclick="switchPage('my-account')" title="My Account">
            <div class="sidebar-avatar"><?= strtoupper(substr($staff['full_name'], 0, 1)) ?></div>
            <div class="sidebar-user-info">
                <div class="name"><?= htmlspecialchars($staff['full_name']) ?></div>
                <div class="role"><?= htmlspecialchars($staff['position'] ?? $staff['role']) ?></div>
            </div>
            <i class="fas fa-chevron-right" style="font-size:0.65rem; opacity:0.4;"></i>
        </div>
        <div class="sidebar-footer">
            <a href="logout.php"><i class="fas fa-sign-out-alt"></i> Log Out</a>
        </div>
    </aside>

    <!-- Main -->
    <main class="main-content">
        <div class="topbar">
            <div class="topbar-left">
                <button class="sidebar-toggle" id="menuToggle"><i class="fas fa-bars"></i></button>
                <h2 id="pageTitle">Dashboard</h2>
            </div>
            <div class="topbar-right">
                <button class="dark-toggle" onclick="toggleDarkMode()" title="Toggle dark mode"><i class="fas fa-moon" id="darkModeIcon"></i></button>
                <div class="notif-wrapper">
                    <button class="notif-btn" onclick="toggleNotifDropdown()" title="Notifications">
                        <i class="fas fa-bell"></i>
                        <?php if ($notifCount > 0): ?><span class="notif-badge"><?= $notifCount > 9 ? '9+' : $notifCount ?></span><?php endif; ?>
                    </button>
                    <div class="notif-dropdown" id="notifDropdown">
                        <div class="notif-dropdown-header">Notifications (<?= $notifCount ?>)</div>
                        <?php if (empty($notifications)): ?>
                        <div style="padding:20px; text-align:center; color:var(--gray-500); font-size:0.82rem;"><i class="fas fa-bell-slash" style="font-size:1.5rem; opacity:0.3; display:block; margin-bottom:8px;"></i>No notifications</div>
                        <?php else: ?>
                        <?php foreach (array_slice($notifications, 0, 10) as $notif): ?>
                        <div class="notif-item" onclick="switchPage('<?= $notif['page'] ?>'); toggleNotifDropdown();">
                            <div class="notif-icon" style="background:<?= $notif['color'] ?>15; color:<?= $notif['color'] ?>;"><i class="fas fa-<?= $notif['icon'] ?>"></i></div>
                            <div class="notif-content">
                                <div class="notif-title"><?= htmlspecialchars($notif['title']) ?></div>
                                <div class="notif-body"><?= htmlspecialchars($notif['body']) ?></div>
                                <div class="notif-time"><?= date('M j, g:i A', strtotime($notif['time'])) ?></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <span class="user-badge"><i class="fas fa-circle" style="font-size:6px;color:#10b981;margin-right:4px"></i> <?= htmlspecialchars($firstName) ?></span>
            </div>
        </div>

        <!-- Flash Messages -->
        <?php if (!empty($_SESSION['leave_success'])): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($_SESSION['leave_success']) ?></div>
            <?php unset($_SESSION['leave_success']); ?>
        <?php endif; ?>
        <?php if (!empty($_SESSION['leave_errors'])): ?>
            <?php foreach ($_SESSION['leave_errors'] as $err): ?>
            <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($err) ?></div>
            <?php endforeach; unset($_SESSION['leave_errors']); ?>
        <?php endif; ?>
        <?php if (!empty($_SESSION['approval_success'])): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($_SESSION['approval_success']) ?></div>
            <?php unset($_SESSION['approval_success']); ?>
        <?php endif; ?>
        <?php if (!empty($_SESSION['approval_error'])): ?>
            <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($_SESSION['approval_error']) ?></div>
            <?php unset($_SESSION['approval_error']); ?>
        <?php endif; ?>
        <?php if (!empty($_SESSION['eod_success'])): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($_SESSION['eod_success']) ?></div>
            <?php unset($_SESSION['eod_success']); ?>
        <?php endif; ?>
        <?php if (!empty($_SESSION['eod_errors'])): ?>
            <?php foreach ($_SESSION['eod_errors'] as $err): ?>
            <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($err) ?></div>
            <?php endforeach; unset($_SESSION['eod_errors']); ?>
        <?php endif; ?>
        <?php if ($perfMsg): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($perfMsg) ?></div>
        <?php endif; ?>
        <?php if ($perfError): ?>
            <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($perfError) ?></div>
        <?php endif; ?>
        <?php if ($collMsg): ?>
            <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($collMsg) ?></div>
        <?php endif; ?>
        <?php if ($collError): ?>
            <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($collError) ?></div>
        <?php endif; ?>

        <!-- ===== Overview Section ===== -->
        <div class="page-section active" id="page-overview">
            <div class="welcome-card">
                <div>
                    <h3>Welcome back, <?= htmlspecialchars($firstName) ?>!</h3>
                    <p>Manage your leave requests and approvals from your HR dashboard.</p>
                </div>
                <a href="#" class="btn-accent" onclick="switchPage('request-leave'); return false;">
                    <i class="fas fa-plus"></i> Request Leave
                </a>
            </div>

            <?php
            // EOD Reminder — show if today is a weekday and no EOD submitted today
            $todayDate = date('Y-m-d');
            $dayOfWeek = date('N'); // 1=Mon, 7=Sun
            $submittedToday = false;
            foreach ($myEodReports as $r) {
                if (($r['date'] ?? substr($r['submitted_at'] ?? '', 0, 10)) === $todayDate) { $submittedToday = true; break; }
            }
            if ($dayOfWeek <= 5 && !$submittedToday && (int)date('H') >= 15):
            ?>
            <div style="background:linear-gradient(135deg,#fef3c7,#fde68a); border:1px solid #f59e0b; border-radius:12px; padding:16px 20px; margin-bottom:1.5rem; display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
                <i class="fas fa-file-pen" style="font-size:1.5rem; color:#d97706;"></i>
                <div style="flex:1; min-width:200px;">
                    <strong style="color:#92400e;">EOD Report Reminder</strong>
                    <p style="margin:2px 0 0; font-size:0.82rem; color:#92400e;">You haven't submitted your End-of-Day report for today. Please submit before leaving.</p>
                </div>
                <a href="#" onclick="switchPage('eod-report'); return false;" class="btn-submit" style="background:#d97706; font-size:0.8rem; padding:8px 18px;"><i class="fas fa-pen"></i> Submit EOD</a>
            </div>
            <?php endif; ?>

            <?php
            // Announcements banner on overview
            $recentAnns = array_slice(getVisibleAnnouncements(), 0, 2);
            if (!empty($recentAnns)):
            ?>
            <div style="margin-bottom:1.5rem;">
                <?php foreach ($recentAnns as $ann): ?>
                <div class="ann-card <?= $ann['priority'] === 'urgent' ? 'urgent' : ($ann['priority'] === 'important' ? 'important' : '') ?>" style="margin-bottom:0.5rem; cursor:pointer;" onclick="switchPage('announcements')">
                    <div class="ann-title" style="font-size:0.85rem;">
                        <?php if ($ann['priority'] === 'urgent'): ?><i class="fas fa-exclamation-triangle" style="color:#ef4444;"></i> <?php endif; ?>
                        <?php if ($ann['priority'] === 'important'): ?><i class="fas fa-star" style="color:#f59e0b;"></i> <?php endif; ?>
                        <i class="fas fa-bullhorn" style="color:var(--gray-400); margin-right:4px;"></i>
                        <?= htmlspecialchars($ann['title']) ?>
                    </div>
                    <div class="ann-meta"><span><i class="fas fa-clock"></i> <?= date('M j', strtotime($ann['created_at'])) ?></span></div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-icon blue"><i class="fas fa-calendar-days"></i></div>
                    <div class="stat-info">
                        <div class="label">Total Requests</div>
                        <div class="value"><?= $totalLeaves ?></div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon green"><i class="fas fa-circle-check"></i></div>
                    <div class="stat-info">
                        <div class="label">Approved</div>
                        <div class="value"><?= $approvedLeaves ?></div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon orange"><i class="fas fa-clock"></i></div>
                    <div class="stat-info">
                        <div class="label">Pending</div>
                        <div class="value"><?= $pendingLeaves ?></div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon red"><i class="fas fa-bell"></i></div>
                    <div class="stat-info">
                        <div class="label">To Approve</div>
                        <div class="value"><?= count($pendingApprovals) ?></div>
                    </div>
                </div>
            </div>

            <?php if ($genderStats && $genderStats['total'] > 0): ?>
            <div class="card" style="margin-bottom:1.5rem;">
                <div class="card-header"><h3><i class="fas fa-venus-mars" style="color:var(--accent)"></i> Company Demographics</h3></div>
                <div class="card-body">
                    <div style="display:flex; gap:1.5rem; flex-wrap:wrap; align-items:center;">
                        <div style="display:flex; gap:1.5rem; flex-wrap:wrap; flex:1; min-width:200px;">
                            <div style="text-align:center; padding:1rem 1.5rem; background:linear-gradient(135deg,#dbeafe,#eff6ff); border-radius:12px; flex:1; min-width:100px;">
                                <i class="fas fa-mars" style="font-size:1.5rem; color:#3b82f6;"></i>
                                <div style="font-size:1.8rem; font-weight:800; color:#1e40af;"><?= $genderStats['male'] ?></div>
                                <div style="font-size:0.75rem; color:#3b82f6; font-weight:600;">Male</div>
                                <div style="font-size:0.7rem; color:#64748b;"><?= $genderStats['total'] > 0 ? round($genderStats['male'] / $genderStats['total'] * 100) : 0 ?>%</div>
                            </div>
                            <div style="text-align:center; padding:1rem 1.5rem; background:linear-gradient(135deg,#fce7f3,#fdf2f8); border-radius:12px; flex:1; min-width:100px;">
                                <i class="fas fa-venus" style="font-size:1.5rem; color:#ec4899;"></i>
                                <div style="font-size:1.8rem; font-weight:800; color:#be185d;"><?= $genderStats['female'] ?></div>
                                <div style="font-size:0.75rem; color:#ec4899; font-weight:600;">Female</div>
                                <div style="font-size:0.7rem; color:#64748b;"><?= $genderStats['total'] > 0 ? round($genderStats['female'] / $genderStats['total'] * 100) : 0 ?>%</div>
                            </div>
                            <?php if ($genderStats['other'] > 0): ?>
                            <div style="text-align:center; padding:1rem 1.5rem; background:linear-gradient(135deg,#e0e7ff,#eef2ff); border-radius:12px; flex:1; min-width:100px;">
                                <i class="fas fa-genderless" style="font-size:1.5rem; color:#6366f1;"></i>
                                <div style="font-size:1.8rem; font-weight:800; color:#4338ca;"><?= $genderStats['other'] ?></div>
                                <div style="font-size:0.75rem; color:#6366f1; font-weight:600;">Other</div>
                                <div style="font-size:0.7rem; color:#64748b;"><?= round($genderStats['other'] / $genderStats['total'] * 100) ?>%</div>
                            </div>
                            <?php endif; ?>
                            <div style="text-align:center; padding:1rem 1.5rem; background:linear-gradient(135deg,#f0fdf4,#ecfdf5); border-radius:12px; flex:1; min-width:100px;">
                                <i class="fas fa-users" style="font-size:1.5rem; color:#22c55e;"></i>
                                <div style="font-size:1.8rem; font-weight:800; color:#15803d;"><?= $genderStats['total'] ?></div>
                                <div style="font-size:0.75rem; color:#22c55e; font-weight:600;">Total Staff</div>
                            </div>
                        </div>
                        <div style="width:160px; height:160px; flex-shrink:0;">
                            <canvas id="genderChart" width="160" height="160"></canvas>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Leave Balances -->
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-chart-pie"></i> Leave Balances (<?= date('Y') ?>)</h3>
                </div>
                <div class="card-body">
                    <div class="leave-balance-grid">
                        <?php foreach ($leaveBalances as $key => $bal): ?>
                        <?php
                            $pct = $bal['entitled'] > 0 ? round(($bal['used'] / $bal['entitled']) * 100) : 0;
                            $barClass = $pct > 80 ? 'danger' : ($pct > 50 ? 'warning' : '');
                        ?>
                        <div class="balance-card">
                            <div class="type-label"><?= $bal['label'] ?></div>
                            <div class="balance-remaining"><?= $bal['remaining'] ?></div>
                            <div class="balance-detail"><?= $bal['used'] ?> used of <?= $bal['entitled'] ?> days</div>
                            <div class="balance-bar"><div class="balance-bar-fill <?= $barClass ?>" style="width: <?= $pct ?>%"></div></div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Recent Leaves -->
            <?php if (!empty($myLeaves)): ?>
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-history"></i> Recent Leave Requests</h3>
                    <a href="#" onclick="switchPage('my-leaves'); return false;" style="font-size:0.8rem; color:var(--primary); font-weight:600;">View All &rarr;</a>
                </div>
                <div class="card-body">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Type</th>
                                    <th>Dates</th>
                                    <th>Days</th>
                                    <th>Relief</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (array_slice($myLeaves, 0, 5) as $leave): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($leaveTypes[$leave['leave_type']]['label'] ?? $leave['leave_type']) ?></strong></td>
                                    <td><?= date('M j', strtotime($leave['start_date'])) ?> - <?= date('M j, Y', strtotime($leave['end_date'])) ?></td>
                                    <td><?= $leave['total_days'] ?></td>
                                    <td><?= htmlspecialchars($leave['relief_staff_name']) ?></td>
                                    <td><span class="status <?= $leave['status'] ?>"><?= ucfirst($leave['status']) ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Pending Approvals Preview -->
            <?php if (!empty($pendingApprovals)): ?>
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-exclamation-circle" style="color:var(--warning)"></i> Pending Your Approval</h3>
                    <a href="#" onclick="switchPage('approvals'); return false;" style="font-size:0.8rem; color:var(--primary); font-weight:600;">View All &rarr;</a>
                </div>
                <div class="card-body">
                    <?php foreach (array_slice($pendingApprovals, 0, 3) as $pa): ?>
                    <div class="approval-card">
                        <div class="topline">
                            <span class="staff-name"><?= htmlspecialchars($pa['staff_name']) ?></span>
                            <span class="leave-type-badge"><?= htmlspecialchars($leaveTypes[$pa['leave_type']]['label'] ?? $pa['leave_type']) ?></span>
                        </div>
                        <div class="details">
                            <div class="detail-item"><strong>Dates:</strong> <?= date('M j', strtotime($pa['start_date'])) ?> - <?= date('M j, Y', strtotime($pa['end_date'])) ?></div>
                            <div class="detail-item"><strong>Days:</strong> <?= $pa['total_days'] ?> working days</div>
                        </div>
                        <a href="#" onclick="switchPage('approvals'); return false;" style="font-size:0.82rem; color:var(--primary); font-weight:600;"><i class="fas fa-arrow-right"></i> Review & Approve</a>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- ===== Request Leave Section ===== -->
        <div class="page-section" id="page-request-leave">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-calendar-plus"></i> New Leave Request</h3>
                </div>
                <div class="card-body">
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle"></i>
                        Your leave requires approval from: <strong>Immediate Supervisor</strong>, <strong>Operations Manager</strong>, and <strong>Relief Person</strong>.
                    </div>

                    <form method="POST" action="submit-leave.php">
                        <?= csrfTokenField() ?>
                        <div class="form-grid">
                            <div class="form-group">
                                <label>Leave Type *</label>
                                <select name="leave_type" required>
                                    <option value="">Select leave type</option>
                                    <?php foreach ($leaveTypes as $key => $type): ?>
                                    <option value="<?= $key ?>"><?= $type['label'] ?> (<?= $leaveBalances[$key]['remaining'] ?> days remaining)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Relief Person *</label>
                                <select name="relief_staff_id" required>
                                    <option value="">Select colleague to cover your duties</option>
                                    <?php foreach ($allStaff as $s): ?>
                                        <?php if ($s['id'] !== $staff['id']): ?>
                                        <option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['full_name']) ?> (<?= htmlspecialchars($s['position'] ?? $s['department'] ?? '') ?>)</option>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Start Date *</label>
                                <input type="date" name="start_date" required min="<?= date('Y-m-d') ?>">
                            </div>
                            <div class="form-group">
                                <label>End Date *</label>
                                <input type="date" name="end_date" required min="<?= date('Y-m-d') ?>">
                            </div>
                            <div class="form-group full">
                                <label>Reason *</label>
                                <textarea name="reason" rows="3" placeholder="Please describe the reason for your leave request..." required></textarea>
                            </div>
                        </div>

                        <div style="margin-top: 0.5rem; margin-bottom: 1rem; padding: 0.75rem; background: var(--gray-50); border-radius: 8px; font-size: 0.82rem; color: var(--gray-500);">
                            <strong>Approval Chain:</strong>
                            <?php if ($staff['supervisor_id']):
                                $sup = findStaffById($staff['supervisor_id']);
                            ?>
                                Supervisor: <?= $sup ? htmlspecialchars($sup['full_name']) : 'Not assigned' ?>
                            <?php else: ?>
                                Supervisor: <em>Not assigned</em>
                            <?php endif; ?>
                             &rarr; Operations Manager: <?php $manager = getOperationsManager(); echo $manager ? htmlspecialchars($manager['full_name']) : 'Not assigned'; ?>
                             &rarr; Relief Person: <em>(selected above)</em>
                        </div>

                        <button type="submit" class="btn-submit">
                            <i class="fas fa-paper-plane"></i> Submit Leave Request
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- ===== My Leaves Section ===== -->
        <div class="page-section" id="page-my-leaves">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-calendar-check"></i> My Leave History</h3>
                    <button class="btn-export" onclick="exportCSV('my-leaves')"><i class="fas fa-download"></i> Export CSV</button>
                </div>
                <div class="card-body">
                    <?php if (empty($myLeaves)): ?>
                        <div class="empty-state">
                            <i class="fas fa-calendar-xmark"></i>
                            <p>You haven't submitted any leave requests yet.</p>
                        </div>
                    <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Type</th>
                                    <th>From</th>
                                    <th>To</th>
                                    <th>Days</th>
                                    <th>Relief</th>
                                    <th>Supervisor</th>
                                    <th>Relief OK</th>
                                    <th>Operations</th>
                                    <th>Status</th>
                                    <th>Submitted</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($myLeaves as $leave): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($leaveTypes[$leave['leave_type']]['label'] ?? $leave['leave_type']) ?></strong></td>
                                    <td><?= date('M j, Y', strtotime($leave['start_date'])) ?></td>
                                    <td><?= date('M j, Y', strtotime($leave['end_date'])) ?></td>
                                    <td><?= $leave['total_days'] ?></td>
                                    <td><?= htmlspecialchars($leave['relief_staff_name']) ?></td>
                                    <td><span class="status <?= $leave['approvals']['supervisor']['status'] ?>"><?= ucfirst($leave['approvals']['supervisor']['status']) ?></span></td>
                                    <td><span class="status <?= $leave['approvals']['relief']['status'] ?>"><?= ucfirst($leave['approvals']['relief']['status']) ?></span></td>
                                    <td><span class="status <?= $leave['approvals']['manager']['status'] ?>"><?= ucfirst($leave['approvals']['manager']['status']) ?></span></td>
                                    <td><span class="status <?= $leave['status'] ?>"><?= ucfirst($leave['status']) ?></span></td>
                                    <td><?= date('M j, Y', strtotime($leave['submitted_at'])) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ===== Approvals Section ===== -->
        <div class="page-section" id="page-approvals">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-clipboard-check"></i> Pending Your Approval (<?= count($pendingApprovals) ?>)</h3>
                </div>
                <div class="card-body">
                    <?php if (empty($pendingApprovals)): ?>
                        <div class="empty-state">
                            <i class="fas fa-clipboard-check"></i>
                            <p>No leave requests pending your approval.</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($pendingApprovals as $pa): ?>
                        <?php
                            // Determine what role this staff has in this approval
                            $approverRoles = [];
                            if ($pa['supervisor_id'] === $staff['id'] && $pa['approvals']['supervisor']['status'] === 'pending') $approverRoles[] = 'supervisor';
                            if ($pa['manager_id'] === $staff['id'] && $pa['approvals']['manager']['status'] === 'pending') $approverRoles[] = 'manager';
                            if ($pa['relief_staff_id'] === $staff['id'] && $pa['approvals']['relief']['status'] === 'pending') $approverRoles[] = 'relief';
                        ?>
                        <div class="approval-card">
                            <div class="topline">
                                <div>
                                    <span class="staff-name"><?= htmlspecialchars($pa['staff_name']) ?></span>
                                    <div style="font-size:0.75rem; color:var(--gray-500); margin-top: 2px;">
                                        Submitted <?= date('M j, Y', strtotime($pa['submitted_at'])) ?>
                                    </div>
                                </div>
                                <span class="leave-type-badge"><?= htmlspecialchars($leaveTypes[$pa['leave_type']]['label'] ?? $pa['leave_type']) ?></span>
                            </div>
                            <div class="details">
                                <div class="detail-item"><strong>From:</strong> <?= date('M j, Y', strtotime($pa['start_date'])) ?></div>
                                <div class="detail-item"><strong>To:</strong> <?= date('M j, Y', strtotime($pa['end_date'])) ?></div>
                                <div class="detail-item"><strong>Working Days:</strong> <?= $pa['total_days'] ?></div>
                                <div class="detail-item"><strong>Relief:</strong> <?= htmlspecialchars($pa['relief_staff_name']) ?></div>
                            </div>
                            <div class="reason">"<?= htmlspecialchars($pa['reason']) ?>"</div>

                            <!-- Approval Progress -->
                            <div class="approval-steps">
                                <div class="approval-step <?= $pa['approvals']['supervisor']['status'] === 'approved' ? 'done' : ($pa['approvals']['supervisor']['status'] === 'rejected' ? 'rejected' : ($pa['approvals']['supervisor']['status'] === 'awaiting' ? 'locked' : 'waiting')) ?>">
                                    <i class="fas fa-<?= $pa['approvals']['supervisor']['status'] === 'approved' ? 'check' : ($pa['approvals']['supervisor']['status'] === 'rejected' ? 'times' : ($pa['approvals']['supervisor']['status'] === 'awaiting' ? 'lock' : 'clock')) ?>"></i>
                                    1. Supervisor
                                </div>
                                <div class="approval-step <?= $pa['approvals']['relief']['status'] === 'approved' ? 'done' : ($pa['approvals']['relief']['status'] === 'rejected' ? 'rejected' : ($pa['approvals']['relief']['status'] === 'awaiting' ? 'locked' : 'waiting')) ?>">
                                    <i class="fas fa-<?= $pa['approvals']['relief']['status'] === 'approved' ? 'check' : ($pa['approvals']['relief']['status'] === 'rejected' ? 'times' : ($pa['approvals']['relief']['status'] === 'awaiting' ? 'lock' : 'clock')) ?>"></i>
                                    2. Relief
                                </div>
                                <div class="approval-step <?= $pa['approvals']['manager']['status'] === 'approved' ? 'done' : ($pa['approvals']['manager']['status'] === 'rejected' ? 'rejected' : ($pa['approvals']['manager']['status'] === 'awaiting' ? 'locked' : 'waiting')) ?>">
                                    <i class="fas fa-<?= $pa['approvals']['manager']['status'] === 'approved' ? 'check' : ($pa['approvals']['manager']['status'] === 'rejected' ? 'times' : ($pa['approvals']['manager']['status'] === 'awaiting' ? 'lock' : 'clock')) ?>"></i>
                                    3. Operations
                                </div>
                            </div>

                            <!-- Action Forms -->
                            <?php foreach ($approverRoles as $role): ?>
                            <form method="POST" action="process-approval.php" style="margin-bottom: 0.5rem;">
                                <input type="hidden" name="leave_id" value="<?= $pa['id'] ?>">
                                <input type="hidden" name="approver_type" value="<?= $role ?>">
                                <?= csrfTokenField() ?>
                                <div style="font-size: 0.75rem; color: var(--gray-500); margin-bottom: 0.5rem; font-weight: 600;">
                                    Approving as: <strong style="color:var(--primary)"><?= ucfirst($role) ?></strong>
                                </div>
                                <div class="approval-actions">
                                    <textarea name="comment" placeholder="Optional comment..."></textarea>
                                    <button type="submit" name="action" value="approved" class="btn-approve"><i class="fas fa-check"></i> Approve</button>
                                    <button type="submit" name="action" value="rejected" class="btn-reject"><i class="fas fa-times"></i> Reject</button>
                                </div>
                            </form>
                            <?php endforeach; ?>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ===== All Leaves (Management) ===== -->
        <?php if (isManagementRole($staff['role'])): ?>
        <div class="page-section" id="page-all-leaves">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-list-check"></i> All Leave Requests</h3>
                    <button class="btn-export" onclick="exportCSV('all-leaves')"><i class="fas fa-download"></i> Export CSV</button>
                </div>
                <div class="card-body">
                    <?php $allLeaves = getLeaves(); usort($allLeaves, fn($a,$b) => strtotime($b['submitted_at']) - strtotime($a['submitted_at'])); ?>
                    <?php if (empty($allLeaves)): ?>
                        <div class="empty-state"><i class="fas fa-inbox"></i><p>No leave requests found.</p></div>
                    <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Staff</th>
                                    <th>Type</th>
                                    <th>From</th>
                                    <th>To</th>
                                    <th>Days</th>
                                    <th>Relief</th>
                                    <th>Supv.</th>
                                    <th>Relief</th>
                                    <th>Ops</th>
                                    <th>Overall</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($allLeaves as $leave): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($leave['staff_name']) ?></strong></td>
                                    <td><?= htmlspecialchars($leaveTypes[$leave['leave_type']]['label'] ?? $leave['leave_type']) ?></td>
                                    <td><?= date('M j', strtotime($leave['start_date'])) ?></td>
                                    <td><?= date('M j', strtotime($leave['end_date'])) ?></td>
                                    <td><?= $leave['total_days'] ?></td>
                                    <td><?= htmlspecialchars($leave['relief_staff_name']) ?></td>
                                    <td><span class="status <?= $leave['approvals']['supervisor']['status'] ?>"><?= ucfirst($leave['approvals']['supervisor']['status']) ?></span></td>
                                    <td><span class="status <?= $leave['approvals']['relief']['status'] ?>"><?= ucfirst($leave['approvals']['relief']['status']) ?></span></td>
                                    <td><span class="status <?= $leave['approvals']['manager']['status'] ?>"><?= ucfirst($leave['approvals']['manager']['status']) ?></span></td>
                                    <td><span class="status <?= $leave['status'] ?>"><?= ucfirst($leave['status']) ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- ===== EOD Report Form ===== -->
        <?php if ($showEod): ?>
        <div class="page-section" id="page-eod-report">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-file-pen" style="color:var(--accent)"></i> End of Day Report</h3>
                    <span style="font-size:0.8rem; color:var(--gray-500)"><i class="fas fa-clock"></i> <?= date('l, F j, Y') ?></span>
                </div>
                <div class="card-body">
                    <?php if ($todayEod): ?>
                    <div class="alert alert-info"><i class="fas fa-info-circle"></i> You have already submitted a report for today. Submitting again will update it.</div>
                    <?php endif; ?>

                    <form method="POST" action="submit-eod.php" id="eodForm">
                        <?= csrfTokenField() ?>
                        <!-- Section 1: Header & Targets -->
                        <div class="eod-section-box" style="background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                            <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); margin-bottom:1rem; display:flex; align-items:center; gap:8px;">
                                <i class="fas fa-bullseye"></i> Targets & KPIs
                            </h4>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Report Date</label>
                                    <input type="date" name="report_date" value="<?= $todayEod ? $todayEod['report_date'] : date('Y-m-d') ?>" required>
                                </div>
                                <div class="form-group">
                                    <label>Set Sales Target (KES)</label>
                                    <input type="number" name="sales_target" step="0.01" min="0" placeholder="e.g. 5,000,000" value="<?= $todayEod['sales_target'] ?? '' ?>">
                                </div>
                                <div class="form-group">
                                    <label>MTD Achieved (KES)</label>
                                    <input type="number" name="mtd_achieved" step="0.01" min="0" placeholder="Month-to-date achieved" value="<?= $todayEod['mtd_achieved'] ?? '' ?>">
                                </div>
                                <div class="form-group">
                                    <label>Set Valuations Target</label>
                                    <input type="number" name="valuations_target" min="0" placeholder="e.g. 30" value="<?= $todayEod['valuations_target'] ?? '' ?>">
                                </div>
                                <div class="form-group">
                                    <label>Valuations Done</label>
                                    <input type="number" name="valuations_done" min="0" placeholder="e.g. 1" value="<?= $todayEod['valuations_done'] ?? '' ?>">
                                </div>
                                <div class="form-group">
                                    <label>No. of Dropped Valuations</label>
                                    <input type="number" name="dropped_valuations" min="0" placeholder="0" value="<?= $todayEod['dropped_valuations'] ?? '' ?>">
                                </div>
                                <div class="form-group">
                                    <label>New Business</label>
                                    <input type="number" name="new_business" min="0" placeholder="0" value="<?= $todayEod['new_business'] ?? '' ?>">
                                </div>
                                <div class="form-group">
                                    <label>Repeat Business</label>
                                    <input type="number" name="repeat_business" min="0" placeholder="0" value="<?= $todayEod['repeat_business'] ?? '' ?>">
                                </div>
                            </div>
                        </div>

                        <!-- Section 2: Ongoing Pipeline -->
                        <div class="eod-section-box" style="background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem; flex-wrap:wrap; gap:0.5rem;">
                                <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); display:flex; align-items:center; gap:8px;">
                                    <i class="fas fa-chart-bar"></i> Ongoing Pipeline
                                </h4>
                                <button type="button" class="btn-add-row" onclick="addRow('pipeline')" style="background:var(--primary); color:white; border:none; padding:6px 14px; border-radius:6px; font-size:0.78rem; font-weight:600; cursor:pointer; font-family:inherit;">
                                    <i class="fas fa-plus"></i> Add Entry
                                </button>
                            </div>
                            <div class="table-wrap" style="background:var(--white); border-radius:8px; border:1px solid var(--gray-200);">
                                <table id="pipeline-table">
                                    <thead>
                                        <tr>
                                            <th>Client Name</th>
                                            <th>Amount (KES)</th>
                                            <th>Loan Type</th>
                                            <th>Security/YOM</th>
                                            <th>Remarks</th>
                                            <th>Source</th>
                                            <th style="width:40px"></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($todayEod && !empty($todayEod['pipeline'])): ?>
                                            <?php foreach ($todayEod['pipeline'] as $p): ?>
                                            <tr>
                                                <td><input type="text" name="pipeline_client[]" value="<?= htmlspecialchars($p['client_name']) ?>" placeholder="Name" class="eod-input"></td>
                                                <td><input type="number" name="pipeline_amount[]" value="<?= $p['amount'] ?>" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                                <td><select name="pipeline_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>" <?=$p['loan_type']===$k?'selected':''?>><?=$v?></option><?php endforeach; ?></select></td>
                                                <td><input type="text" name="pipeline_security[]" value="<?= htmlspecialchars($p['security_yom']) ?>" placeholder="e.g. BMW 2020" class="eod-input"></td>
                                                <td><input type="text" name="pipeline_remarks[]" value="<?= htmlspecialchars($p['remarks']) ?>" placeholder="Remarks" class="eod-input"></td>
                                                <td><select name="pipeline_source[]" class="eod-input"><?php foreach(LEAD_SOURCES as $k=>$v): ?><option value="<?=$k?>" <?=$p['source']===$k?'selected':''?>><?=$v?></option><?php endforeach; ?></select></td>
                                                <td><button type="button" onclick="this.closest('tr').remove(); calcTotals()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                        <tr>
                                            <td><input type="text" name="pipeline_client[]" placeholder="Client name" class="eod-input"></td>
                                            <td><input type="number" name="pipeline_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                            <td><select name="pipeline_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></td>
                                            <td><input type="text" name="pipeline_security[]" placeholder="e.g. BMW 2020" class="eod-input"></td>
                                            <td><input type="text" name="pipeline_remarks[]" placeholder="Remarks" class="eod-input"></td>
                                            <td><select name="pipeline_source[]" class="eod-input"><?php foreach(LEAD_SOURCES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></td>
                                            <td><button type="button" onclick="this.closest('tr').remove(); calcTotals()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                        </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Section 3: Projections -->
                        <div class="eod-section-box" style="background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem; flex-wrap:wrap; gap:0.5rem;">
                                <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); display:flex; align-items:center; gap:8px;">
                                    <i class="fas fa-arrow-trend-up"></i> Projections
                                </h4>
                                <button type="button" class="btn-add-row" onclick="addRow('proj')" style="background:var(--primary); color:white; border:none; padding:6px 14px; border-radius:6px; font-size:0.78rem; font-weight:600; cursor:pointer; font-family:inherit;">
                                    <i class="fas fa-plus"></i> Add Entry
                                </button>
                            </div>
                            <div class="table-wrap" style="background:var(--white); border-radius:8px; border:1px solid var(--gray-200);">
                                <table id="proj-table">
                                    <thead>
                                        <tr>
                                            <th>Client Name</th>
                                            <th>Loan Amount (KES)</th>
                                            <th>Loan Type</th>
                                            <th>Security/YOM</th>
                                            <th>Remarks</th>
                                            <th>Source</th>
                                            <th style="width:40px"></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($todayEod && !empty($todayEod['projections'])): ?>
                                            <?php foreach ($todayEod['projections'] as $p): ?>
                                            <tr>
                                                <td><input type="text" name="proj_client[]" value="<?= htmlspecialchars($p['client_name']) ?>" placeholder="Name" class="eod-input"></td>
                                                <td><input type="number" name="proj_amount[]" value="<?= $p['amount'] ?>" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                                <td><select name="proj_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>" <?=$p['loan_type']===$k?'selected':''?>><?=$v?></option><?php endforeach; ?></select></td>
                                                <td><input type="text" name="proj_security[]" value="<?= htmlspecialchars($p['security_yom']) ?>" placeholder="e.g. Mazda CX5" class="eod-input"></td>
                                                <td><input type="text" name="proj_remarks[]" value="<?= htmlspecialchars($p['remarks']) ?>" placeholder="Remarks" class="eod-input"></td>
                                                <td><select name="proj_source[]" class="eod-input"><?php foreach(LEAD_SOURCES as $k=>$v): ?><option value="<?=$k?>" <?=$p['source']===$k?'selected':''?>><?=$v?></option><?php endforeach; ?></select></td>
                                                <td><button type="button" onclick="this.closest('tr').remove(); calcTotals()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                        <tr>
                                            <td><input type="text" name="proj_client[]" placeholder="Client name" class="eod-input"></td>
                                            <td><input type="number" name="proj_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                            <td><select name="proj_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></td>
                                            <td><input type="text" name="proj_security[]" placeholder="e.g. Mazda CX5" class="eod-input"></td>
                                            <td><input type="text" name="proj_remarks[]" placeholder="Remarks" class="eod-input"></td>
                                            <td><select name="proj_source[]" class="eod-input"><?php foreach(LEAD_SOURCES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></td>
                                            <td><button type="button" onclick="this.closest('tr').remove(); calcTotals()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                        </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Section 4: Disbursements -->
                        <div class="eod-section-box" style="background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem; flex-wrap:wrap; gap:0.5rem;">
                                <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); display:flex; align-items:center; gap:8px;">
                                    <i class="fas fa-money-bill-transfer"></i> Disbursements for <?= date('F') ?>
                                </h4>
                                <button type="button" class="btn-add-row" onclick="addRow('disb')" style="background:var(--primary); color:white; border:none; padding:6px 14px; border-radius:6px; font-size:0.78rem; font-weight:600; cursor:pointer; font-family:inherit;">
                                    <i class="fas fa-plus"></i> Add Entry
                                </button>
                            </div>
                            <div class="table-wrap" style="background:var(--white); border-radius:8px; border:1px solid var(--gray-200);">
                                <table id="disb-table">
                                    <thead>
                                        <tr>
                                            <th>Client Name</th>
                                            <th>Amount Disbursed (KES)</th>
                                            <th>Loan Type</th>
                                            <th>Security/YOM</th>
                                            <th>Remarks</th>
                                            <th>Date</th>
                                            <th style="width:40px"></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($todayEod && !empty($todayEod['disbursements'])): ?>
                                            <?php foreach ($todayEod['disbursements'] as $d): ?>
                                            <tr>
                                                <td><input type="text" name="disb_client[]" value="<?= htmlspecialchars($d['client_name']) ?>" placeholder="Name" class="eod-input"></td>
                                                <td><input type="number" name="disb_amount[]" value="<?= $d['amount'] ?>" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                                <td><select name="disb_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>" <?=$d['loan_type']===$k?'selected':''?>><?=$v?></option><?php endforeach; ?></select></td>
                                                <td><input type="text" name="disb_security[]" value="<?= htmlspecialchars($d['security_yom']) ?>" placeholder="e.g. Toyota 2018" class="eod-input"></td>
                                                <td><input type="text" name="disb_remarks[]" value="<?= htmlspecialchars($d['remarks']) ?>" placeholder="Remarks" class="eod-input"></td>
                                                <td><input type="date" name="disb_date[]" value="<?= $d['disb_date'] ?>" class="eod-input"></td>
                                                <td><button type="button" onclick="this.closest('tr').remove(); calcTotals()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                        <tr>
                                            <td><input type="text" name="disb_client[]" placeholder="Client name" class="eod-input"></td>
                                            <td><input type="number" name="disb_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                            <td><select name="disb_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></td>
                                            <td><input type="text" name="disb_security[]" placeholder="e.g. Toyota 2018" class="eod-input"></td>
                                            <td><input type="text" name="disb_remarks[]" placeholder="Remarks" class="eod-input"></td>
                                            <td><input type="date" name="disb_date[]" class="eod-input"></td>
                                            <td><button type="button" onclick="this.closest('tr').remove(); calcTotals()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                        </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Section 5: Valuations -->
                        <div class="eod-section-box" style="background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem; flex-wrap:wrap; gap:0.5rem;">
                                <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); display:flex; align-items:center; gap:8px;">
                                    <i class="fas fa-file-invoice-dollar"></i> Valuations for <?= date('F') ?>
                                </h4>
                                <button type="button" class="btn-add-row" onclick="addRow('val')" style="background:var(--primary); color:white; border:none; padding:6px 14px; border-radius:6px; font-size:0.78rem; font-weight:600; cursor:pointer; font-family:inherit;">
                                    <i class="fas fa-plus"></i> Add Entry
                                </button>
                            </div>
                            <div class="table-wrap" style="background:var(--white); border-radius:8px; border:1px solid var(--gray-200);">
                                <table id="val-table">
                                    <thead>
                                        <tr>
                                            <th>Valuation Date</th>
                                            <th>Client Name</th>
                                            <th>Loan Type</th>
                                            <th>Security/YOM</th>
                                            <th>Amount Applied (KES)</th>
                                            <th>Remarks</th>
                                            <th style="width:40px"></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($todayEod && !empty($todayEod['valuations'])): ?>
                                            <?php foreach ($todayEod['valuations'] as $v): ?>
                                            <tr>
                                                <td><input type="date" name="val_date[]" value="<?= $v['val_date'] ?>" class="eod-input"></td>
                                                <td><input type="text" name="val_client[]" value="<?= htmlspecialchars($v['client_name']) ?>" placeholder="Name" class="eod-input"></td>
                                                <td><select name="val_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$lt): ?><option value="<?=$k?>" <?=$v['loan_type']===$k?'selected':''?>><?=$lt?></option><?php endforeach; ?></select></td>
                                                <td><input type="text" name="val_security[]" value="<?= htmlspecialchars($v['security_yom']) ?>" placeholder="e.g. Alto 2017" class="eod-input"></td>
                                                <td><input type="number" name="val_amount[]" value="<?= $v['amount'] ?>" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                                <td><input type="text" name="val_remarks[]" value="<?= htmlspecialchars($v['remarks']) ?>" placeholder="Remarks" class="eod-input"></td>
                                                <td><button type="button" onclick="this.closest('tr').remove(); calcTotals()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                        <tr>
                                            <td><input type="date" name="val_date[]" class="eod-input"></td>
                                            <td><input type="text" name="val_client[]" placeholder="Client name" class="eod-input"></td>
                                            <td><select name="val_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$lt): ?><option value="<?=$k?>"><?=$lt?></option><?php endforeach; ?></select></td>
                                            <td><input type="text" name="val_security[]" placeholder="e.g. Alto 2017" class="eod-input"></td>
                                            <td><input type="number" name="val_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                            <td><input type="text" name="val_remarks[]" placeholder="Remarks" class="eod-input"></td>
                                            <td><button type="button" onclick="this.closest('tr').remove(); calcTotals()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                        </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Section 6: Clients That Opted Out -->
                        <div class="eod-section-box" style="background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem; flex-wrap:wrap; gap:0.5rem;">
                                <h4 style="font-size:0.9rem; font-weight:700; color:var(--danger); display:flex; align-items:center; gap:8px;">
                                    <i class="fas fa-user-xmark"></i> Clients That Opted Out
                                </h4>
                                <button type="button" class="btn-add-row" onclick="addRow('opt')" style="background:var(--danger); color:white; border:none; padding:6px 14px; border-radius:6px; font-size:0.78rem; font-weight:600; cursor:pointer; font-family:inherit;">
                                    <i class="fas fa-plus"></i> Add Entry
                                </button>
                            </div>
                            <div class="table-wrap" style="background:var(--white); border-radius:8px; border:1px solid var(--gray-200);">
                                <table id="opt-table">
                                    <thead>
                                        <tr>
                                            <th>Client Name</th>
                                            <th>Loan Type</th>
                                            <th>Amount Applied (KES)</th>
                                            <th>Security/YOM</th>
                                            <th>Reason for Opting Out</th>
                                            <th>Valuation Date</th>
                                            <th style="width:40px"></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($todayEod && !empty($todayEod['opted_out'])): ?>
                                            <?php foreach ($todayEod['opted_out'] as $o): ?>
                                            <tr>
                                                <td><input type="text" name="opt_client[]" value="<?= htmlspecialchars($o['client_name']) ?>" placeholder="Name" class="eod-input"></td>
                                                <td><select name="opt_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>" <?=$o['loan_type']===$k?'selected':''?>><?=$v?></option><?php endforeach; ?></select></td>
                                                <td><input type="number" name="opt_amount[]" value="<?= $o['amount'] ?>" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                                <td><input type="text" name="opt_security[]" value="<?= htmlspecialchars($o['security_yom']) ?>" placeholder="e.g. Honda 2019" class="eod-input"></td>
                                                <td><input type="text" name="opt_reason[]" value="<?= htmlspecialchars($o['reason']) ?>" placeholder="Reason" class="eod-input"></td>
                                                <td><input type="date" name="opt_val_date[]" value="<?= $o['val_date'] ?>" class="eod-input"></td>
                                                <td><button type="button" onclick="this.closest('tr').remove(); calcTotals()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                        <tr>
                                            <td><input type="text" name="opt_client[]" placeholder="Client name" class="eod-input"></td>
                                            <td><select name="opt_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></td>
                                            <td><input type="number" name="opt_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                            <td><input type="text" name="opt_security[]" placeholder="e.g. Honda 2019" class="eod-input"></td>
                                            <td><input type="text" name="opt_reason[]" placeholder="Reason for opting out" class="eod-input"></td>
                                            <td><input type="date" name="opt_val_date[]" class="eod-input"></td>
                                            <td><button type="button" onclick="this.closest('tr').remove(); calcTotals()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                        </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Submit -->
                        <div style="display:flex; align-items:center; gap:1rem; flex-wrap:wrap;">
                            <button type="submit" class="btn-submit">
                                <i class="fas fa-paper-plane"></i> <?= $todayEod ? 'Update Report' : 'Submit Report' ?>
                            </button>
                            <span style="font-size:0.8rem; color:var(--gray-500);">
                                <i class="fas fa-info-circle"></i> You can update today's report by resubmitting.
                            </span>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- ===== EOD History ===== -->
        <div class="page-section" id="page-eod-history">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-clock-rotate-left" style="color:var(--info)"></i> My EOD Reports</h3>
                    <div style="display:flex; align-items:center; gap:10px;">
                        <span style="font-size:0.82rem; color:var(--gray-500);"><?= count($myEodReports) ?> report(s)</span>
                        <button class="btn-export" onclick="exportCSV('my-eod')"><i class="fas fa-download"></i> Export</button>
                    </div>
                </div>
                <div class="card-body">
                    <?php if (empty($myEodReports)): ?>
                    <div class="empty-state">
                        <i class="fas fa-file-lines"></i>
                        <p>No EOD reports submitted yet.</p>
                    </div>
                    <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Sales Target</th>
                                    <th>MTD</th>
                                    <th>% Achieved</th>
                                    <th>Valuations</th>
                                    <th>Pipeline</th>
                                    <th>Disbursements</th>
                                    <th>Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($myEodReports as $rpt): ?>
                                <tr>
                                    <td><strong><?= date('M j, Y', strtotime($rpt['report_date'])) ?></strong><br><span style="font-size:0.7rem;color:var(--gray-500)"><?= date('l', strtotime($rpt['report_date'])) ?></span></td>
                                    <td>KES <?= number_format($rpt['sales_target']) ?></td>
                                    <td>KES <?= number_format($rpt['mtd_achieved']) ?></td>
                                    <td>
                                        <span style="display:inline-flex;align-items:center;gap:4px;font-weight:600;color:<?= $rpt['sales_achieved_pct'] >= 80 ? 'var(--success)' : ($rpt['sales_achieved_pct'] >= 50 ? 'var(--warning)' : 'var(--danger)') ?>">
                                            <?= $rpt['sales_achieved_pct'] ?>%
                                        </span>
                                    </td>
                                    <td><?= $rpt['valuations_done'] ?>/<?= $rpt['valuations_target'] ?></td>
                                    <td>KES <?= number_format($rpt['pipeline_total']) ?><br><span style="font-size:0.7rem;color:var(--gray-500)"><?= count($rpt['pipeline']) ?> client(s)</span></td>
                                    <td>KES <?= number_format($rpt['disbursements_total']) ?><br><span style="font-size:0.7rem;color:var(--gray-500)"><?= count($rpt['disbursements']) ?> deal(s)</span></td>
                                    <td><button type="button" class="btn-load-eod" data-report='<?= htmlspecialchars(json_encode($rpt), ENT_QUOTES) ?>' style="background:var(--primary);color:white;border:none;padding:5px 12px;border-radius:6px;font-size:0.75rem;font-weight:600;cursor:pointer;font-family:inherit;"><i class="fas fa-pen-to-square"></i> Open</button></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- ===== Team Reports (All Managers) ===== -->
        <?php if ($isManager || $isAdmin): ?>
        <div class="page-section" id="page-team-reports">
            <div class="card">
                <div class="card-header" style="flex-wrap:wrap; gap:8px;">
                    <h3><i class="fas fa-chart-line" style="color:var(--accent)"></i> Team Sales Reports</h3>
                    <button class="btn-export" onclick="exportCSV('team-eod')" style="margin-left:auto;"><i class="fas fa-download"></i> Export</button>
                    <form method="GET" action="" style="display:flex;align-items:center;gap:8px;">
                        <input type="hidden" name="page" value="team-reports">
                        <select name="eod_month" style="padding:6px 10px;border:2px solid var(--gray-200);border-radius:6px;font-size:0.82rem;font-family:inherit;">
                            <?php for ($m = 1; $m <= 12; $m++): ?>
                            <option value="<?=$m?>" <?=($eodMonth??date('n'))==$m?'selected':''?>><?= date('F', mktime(0,0,0,$m,1)) ?></option>
                            <?php endfor; ?>
                        </select>
                        <select name="eod_year" style="padding:6px 10px;border:2px solid var(--gray-200);border-radius:6px;font-size:0.82rem;font-family:inherit;">
                            <?php for ($y = date('Y'); $y >= date('Y')-2; $y--): ?>
                            <option value="<?=$y?>" <?=($eodYear??date('Y'))==$y?'selected':''?>><?=$y?></option>
                            <?php endfor; ?>
                        </select>
                        <button type="submit" style="background:var(--primary);color:white;border:none;padding:6px 14px;border-radius:6px;font-size:0.82rem;font-weight:600;cursor:pointer;font-family:inherit;"><i class="fas fa-filter"></i> Filter</button>
                    </form>
                </div>
                <div class="card-body">
                    <?php if (empty($teamEodReports)): ?>
                    <div class="empty-state">
                        <i class="fas fa-chart-bar"></i>
                        <p>No reports found for <?= date('F', mktime(0,0,0,$eodMonth??date('n'),1)) ?> <?= $eodYear ?? date('Y') ?>.</p>
                    </div>
                    <?php else: ?>
                    <!-- Summary cards -->
                    <?php
                    $teamSummary = [];
                    foreach ($teamEodReports as $tr) {
                        $sid = $tr['staff_id'];
                        if (!isset($teamSummary[$sid])) {
                            $teamSummary[$sid] = [
                                'name' => $tr['staff_name'],
                                'reports' => 0,
                                'total_pipeline' => 0,
                                'total_disbursements' => 0,
                                'latest_target' => 0,
                                'latest_mtd' => 0,
                                'total_valuations' => 0,
                                'total_new_biz' => 0,
                            ];
                        }
                        $teamSummary[$sid]['reports']++;
                        $teamSummary[$sid]['total_pipeline'] += $tr['pipeline_total'];
                        $teamSummary[$sid]['total_disbursements'] += $tr['disbursements_total'];
                        $teamSummary[$sid]['latest_target'] = $tr['sales_target'];
                        $teamSummary[$sid]['latest_mtd'] = max($teamSummary[$sid]['latest_mtd'], $tr['mtd_achieved']);
                        $teamSummary[$sid]['total_valuations'] += $tr['valuations_done'];
                        $teamSummary[$sid]['total_new_biz'] += $tr['new_business'];
                    }
                    ?>
                    <div style="display:grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap:1rem; margin-bottom:1.5rem;">
                        <?php foreach ($teamSummary as $sid => $ts): ?>
                        <div style="background:var(--gray-50); border:1px solid var(--gray-100); border-radius:12px; padding:1.25rem;">
                            <div style="display:flex;align-items:center;gap:10px;margin-bottom:0.75rem;">
                                <div style="width:40px;height:40px;border-radius:50%;background:linear-gradient(135deg,var(--primary),var(--accent));display:flex;align-items:center;justify-content:center;color:white;font-weight:700;font-size:0.85rem;">
                                    <?= strtoupper(substr($ts['name'], 0, 1)) ?>
                                </div>
                                <div>
                                    <div style="font-weight:700;font-size:0.9rem;"><?= htmlspecialchars($ts['name']) ?></div>
                                    <div style="font-size:0.72rem;color:var(--gray-500);"><?= $ts['reports'] ?> report(s) this month</div>
                                </div>
                            </div>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;">
                                <div style="font-size:0.75rem;color:var(--gray-500);">Target: <strong style="color:var(--gray-700)">KES <?= number_format($ts['latest_target']) ?></strong></div>
                                <div style="font-size:0.75rem;color:var(--gray-500);">MTD: <strong style="color:var(--gray-700)">KES <?= number_format($ts['latest_mtd']) ?></strong></div>
                                <div style="font-size:0.75rem;color:var(--gray-500);">Pipeline: <strong style="color:var(--info)">KES <?= number_format($ts['total_pipeline']) ?></strong></div>
                                <div style="font-size:0.75rem;color:var(--gray-500);">Disbursed: <strong style="color:var(--success)">KES <?= number_format($ts['total_disbursements']) ?></strong></div>
                                <div style="font-size:0.75rem;color:var(--gray-500);">Valuations: <strong style="color:var(--gray-700)"><?= $ts['total_valuations'] ?></strong></div>
                                <div style="font-size:0.75rem;color:var(--gray-500);">New Biz: <strong style="color:var(--gray-700)"><?= $ts['total_new_biz'] ?></strong></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>

                    <!-- Detailed table -->
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Sales Person</th>
                                    <th>Target</th>
                                    <th>MTD</th>
                                    <th>% Achieved</th>
                                    <th>Pipeline</th>
                                    <th>Disbursed</th>
                                    <th>Val. Done</th>
                                    <th>Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($teamEodReports as $tr): ?>
                                <tr>
                                    <td><?= date('M j', strtotime($tr['report_date'])) ?></td>
                                    <td><strong><?= htmlspecialchars($tr['staff_name']) ?></strong></td>
                                    <td>KES <?= number_format($tr['sales_target']) ?></td>
                                    <td>KES <?= number_format($tr['mtd_achieved']) ?></td>
                                    <td>
                                        <span style="font-weight:600;color:<?= $tr['sales_achieved_pct'] >= 80 ? 'var(--success)' : ($tr['sales_achieved_pct'] >= 50 ? 'var(--warning)' : 'var(--danger)') ?>">
                                            <?= $tr['sales_achieved_pct'] ?>%
                                        </span>
                                    </td>
                                    <td>KES <?= number_format($tr['pipeline_total']) ?></td>
                                    <td>KES <?= number_format($tr['disbursements_total']) ?></td>
                                    <td><?= $tr['valuations_done'] ?>/<?= $tr['valuations_target'] ?></td>
                                    <td><button type="button" class="btn-view-eod" data-report='<?= htmlspecialchars(json_encode($tr), ENT_QUOTES) ?>' style="background:var(--primary);color:white;border:none;padding:5px 12px;border-radius:6px;font-size:0.75rem;font-weight:600;cursor:pointer;font-family:inherit;"><i class="fas fa-eye"></i></button></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- ===== Marketing Sheet Form ===== -->
        <?php if ($showEod): ?>
        <div class="page-section" id="page-marketing-sheet">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-bullhorn" style="color:var(--accent)"></i> Daily Marketing Sheet</h3>
                    <span style="font-size:0.8rem; color:var(--gray-500)"><i class="fas fa-clock"></i> <?= date('l, F j, Y') ?></span>
                </div>
                <div class="card-body">
                    <?php if (isset($_SESSION['mkt_success'])): ?>
                        <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($_SESSION['mkt_success']) ?></div>
                        <?php unset($_SESSION['mkt_success']); ?>
                    <?php endif; ?>
                    <?php if (isset($_SESSION['mkt_error'])): ?>
                        <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($_SESSION['mkt_error']) ?></div>
                        <?php unset($_SESSION['mkt_error']); ?>
                    <?php endif; ?>
                    <?php if ($todaySheet): ?>
                    <div class="alert alert-info"><i class="fas fa-info-circle"></i> You already submitted a sheet for today (<?= $todaySheet['total_prospects'] ?> prospects). Submitting again will update it.</div>
                    <?php endif; ?>

                    <form method="POST" action="submit-marketing.php" id="marketingForm">
                        <?= csrfTokenField() ?>
                        <div style="display:flex; align-items:center; gap:1rem; margin-bottom:1.25rem; flex-wrap:wrap;">
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Date</label>
                                <input type="date" name="sheet_date" value="<?= $todaySheet ? $todaySheet['date'] : date('Y-m-d') ?>" required style="width:180px;">
                            </div>
                            <div style="margin-left:auto; display:flex; gap:0.5rem;">
                                <button type="button" class="btn-accent" onclick="addProspectRow()" style="font-size:0.8rem; padding:8px 14px;">
                                    <i class="fas fa-plus"></i> Add Row
                                </button>
                            </div>
                        </div>

                        <div class="table-wrap">
                            <table id="prospectTable">
                                <thead>
                                    <tr>
                                        <th style="width:35px">#</th>
                                        <th>Name <span style="color:#dc2626">*</span></th>
                                        <th>Phone</th>
                                        <th>Occupation</th>
                                        <th>Product Marketed</th>
                                        <th>Location</th>
                                        <th>Car Reg</th>
                                        <th>Comment</th>
                                        <th style="width:35px"></th>
                                    </tr>
                                </thead>
                                <tbody id="prospectBody">
                                    <?php
                                    $prefill = $todaySheet ? $todaySheet['entries'] : [];
                                    if (empty($prefill)) $prefill = [['name'=>'','phone'=>'','occupation'=>'','product'=>'','location'=>'','car_reg'=>'','comment'=>'']];
                                    foreach ($prefill as $idx => $entry):
                                    ?>
                                    <tr>
                                        <td class="row-num"><?= $idx + 1 ?></td>
                                        <td><input type="text" name="prospect_name[]" value="<?= htmlspecialchars($entry['name']) ?>" placeholder="Full name" required></td>
                                        <td><input type="text" name="prospect_phone[]" value="<?= htmlspecialchars($entry['phone']) ?>" placeholder="07..."></td>
                                        <td><input type="text" name="prospect_occupation[]" value="<?= htmlspecialchars($entry['occupation']) ?>" placeholder="e.g. Teacher"></td>
                                        <td>
                                            <select name="prospect_product[]">
                                                <option value="">-- Select --</option>
                                                <?php foreach (ONEPAY_PRODUCTS as $pk => $pl): ?>
                                                <option value="<?= $pk ?>" <?= ($entry['product'] ?? '') === $pk ? 'selected' : '' ?>><?= htmlspecialchars($pl) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td><input type="text" name="prospect_location[]" value="<?= htmlspecialchars($entry['location']) ?>" placeholder="Area/Town"></td>
                                        <td><input type="text" name="prospect_car_reg[]" value="<?= htmlspecialchars($entry['car_reg']) ?>" placeholder="KXX 000X"></td>
                                        <td><input type="text" name="prospect_comment[]" value="<?= htmlspecialchars($entry['comment']) ?>" placeholder="Notes"></td>
                                        <td><button type="button" class="btn-remove-row" onclick="removeProspectRow(this)" title="Remove"><i class="fas fa-trash-alt"></i></button></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div style="display:flex; justify-content:space-between; align-items:center; margin-top:1.25rem; flex-wrap:wrap; gap:0.75rem;">
                            <span style="font-size:0.82rem; color:var(--gray-500);"><i class="fas fa-info-circle"></i> Fill in at least one prospect. You can add up to 30 rows.</span>
                            <button type="submit" class="btn-accent" style="min-width:180px;">
                                <i class="fas fa-paper-plane"></i> <?= $todaySheet ? 'Update Sheet' : 'Submit Sheet' ?>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- ===== Marketing Sheet History ===== -->
        <div class="page-section" id="page-marketing-history">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-rectangle-list"></i> My Marketing Sheets</h3>
                </div>
                <div class="card-body">
                    <?php if (empty($myMarketingSheets)): ?>
                        <div class="empty-state"><i class="fas fa-bullhorn"></i><p>No marketing sheets submitted yet.</p></div>
                    <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Prospects</th>
                                    <th>Products</th>
                                    <th>Submitted</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($myMarketingSheets as $ms): ?>
                                <?php
                                    $products = array_unique(array_filter(array_column($ms['entries'], 'product')));
                                    $productLabels = array_map(fn($p) => ONEPAY_PRODUCTS[$p] ?? $p, $products);
                                ?>
                                <tr>
                                    <td><strong><?= date('D, M j, Y', strtotime($ms['date'])) ?></strong></td>
                                    <td><span class="badge-count" style="position:static"><?= $ms['total_prospects'] ?></span></td>
                                    <td style="font-size:0.78rem"><?= htmlspecialchars(implode(', ', $productLabels) ?: '—') ?></td>
                                    <td><?= date('M j, g:i A', strtotime($ms['submitted_at'])) ?></td>
                                    <td>
                                        <button type="button" class="btn-accent" style="font-size:0.72rem; padding:4px 10px;" onclick="viewMarketingSheet('<?= $ms['id'] ?>')">
                                            <i class="fas fa-eye"></i> View
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Detail modals rendered as hidden divs -->
                    <?php foreach ($myMarketingSheets as $ms): ?>
                    <div id="mkt-detail-<?= $ms['id'] ?>" class="mkt-detail-modal" style="display:none;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                            <h4 style="margin:0; font-size:1rem;"><i class="fas fa-bullhorn" style="color:var(--accent)"></i> <?= date('l, F j, Y', strtotime($ms['date'])) ?></h4>
                            <button type="button" onclick="this.closest('.mkt-detail-modal').style.display='none'" style="background:none; border:none; font-size:1.2rem; cursor:pointer; color:var(--gray-400);">&times;</button>
                        </div>
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr><th>#</th><th>Name</th><th>Phone</th><th>Occupation</th><th>Product</th><th>Location</th><th>Car Reg</th><th>Comment</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($ms['entries'] as $ent): ?>
                                    <tr>
                                        <td><?= $ent['no'] ?></td>
                                        <td><?= htmlspecialchars($ent['name']) ?></td>
                                        <td><?= htmlspecialchars($ent['phone']) ?></td>
                                        <td><?= htmlspecialchars($ent['occupation']) ?></td>
                                        <td><?= htmlspecialchars(ONEPAY_PRODUCTS[$ent['product']] ?? $ent['product'] ?? '—') ?></td>
                                        <td><?= htmlspecialchars($ent['location']) ?></td>
                                        <td><?= htmlspecialchars($ent['car_reg']) ?></td>
                                        <td><?= htmlspecialchars($ent['comment']) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- ===== Team Marketing Sheets (Management) ===== -->
        <?php if ($isManager || $isAdmin): ?>
        <div class="page-section" id="page-team-marketing">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-bullhorn"></i> Team Marketing Sheets</h3>
                    <form method="GET" style="display:flex; gap:0.5rem; align-items:center;">
                        <input type="hidden" name="page" value="team-marketing">
                        <select name="mkt_month" style="padding:6px 10px; border-radius:8px; border:1px solid var(--gray-200); font-size:0.82rem;">
                            <?php for ($m = 1; $m <= 12; $m++): ?>
                            <option value="<?= $m ?>" <?= $m == ($mktMonth ?? date('n')) ? 'selected' : '' ?>><?= date('F', mktime(0,0,0,$m,1)) ?></option>
                            <?php endfor; ?>
                        </select>
                        <select name="mkt_year" style="padding:6px 10px; border-radius:8px; border:1px solid var(--gray-200); font-size:0.82rem;">
                            <?php for ($y = date('Y'); $y >= date('Y')-2; $y--): ?>
                            <option value="<?= $y ?>" <?= $y == ($mktYear ?? date('Y')) ? 'selected' : '' ?>><?= $y ?></option>
                            <?php endfor; ?>
                        </select>
                        <button type="submit" style="padding:6px 12px; background:var(--primary); color:#fff; border:none; border-radius:8px; font-size:0.82rem; cursor:pointer;"><i class="fas fa-filter"></i> Filter</button>
                    </form>
                </div>
                <div class="card-body">
                    <?php if (empty($teamMarketingSheets)): ?>
                        <div class="empty-state"><i class="fas fa-bullhorn"></i><p>No marketing sheets found for this month.</p></div>
                    <?php else: ?>
                    <?php
                        // Summary by staff
                        $staffSummary = [];
                        $totalProspects = 0;
                        foreach ($teamMarketingSheets as $ts) {
                            $sid = $ts['staff_id'];
                            if (!isset($staffSummary[$sid])) {
                                $staffSummary[$sid] = ['name' => $ts['staff_name'], 'sheets' => 0, 'prospects' => 0];
                            }
                            $staffSummary[$sid]['sheets']++;
                            $staffSummary[$sid]['prospects'] += $ts['total_prospects'];
                            $totalProspects += $ts['total_prospects'];
                        }
                    ?>
                    <!-- Summary Cards -->
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(160px, 1fr)); gap:1rem; margin-bottom:1.5rem;">
                        <div style="background:var(--gray-50); border-radius:12px; padding:1rem; text-align:center;">
                            <div style="font-size:1.75rem; font-weight:800; color:var(--primary);"><?= count($teamMarketingSheets) ?></div>
                            <div style="font-size:0.78rem; color:var(--gray-500);">Total Sheets</div>
                        </div>
                        <div style="background:var(--gray-50); border-radius:12px; padding:1rem; text-align:center;">
                            <div style="font-size:1.75rem; font-weight:800; color:var(--accent);"><?= $totalProspects ?></div>
                            <div style="font-size:0.78rem; color:var(--gray-500);">Total Prospects</div>
                        </div>
                        <div style="background:var(--gray-50); border-radius:12px; padding:1rem; text-align:center;">
                            <div style="font-size:1.75rem; font-weight:800; color:#059669;"><?= count($staffSummary) ?></div>
                            <div style="font-size:0.78rem; color:var(--gray-500);">Active Staff</div>
                        </div>
                    </div>

                    <!-- Per-Staff Breakdown -->
                    <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); margin-bottom:0.75rem;"><i class="fas fa-users"></i> Staff Breakdown</h4>
                    <div class="table-wrap" style="margin-bottom:1.5rem;">
                        <table>
                            <thead><tr><th>Staff</th><th>Sheets</th><th>Total Prospects</th><th>Avg / Sheet</th></tr></thead>
                            <tbody>
                                <?php foreach ($staffSummary as $ss): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($ss['name']) ?></strong></td>
                                    <td><?= $ss['sheets'] ?></td>
                                    <td><?= $ss['prospects'] ?></td>
                                    <td><?= $ss['sheets'] > 0 ? round($ss['prospects'] / $ss['sheets'], 1) : 0 ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- All Sheets List -->
                    <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); margin-bottom:0.75rem;"><i class="fas fa-list"></i> All Sheets</h4>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr><th>Date</th><th>Staff</th><th>Prospects</th><th>Products</th><th></th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($teamMarketingSheets as $ts): ?>
                                <?php
                                    $tProducts = array_unique(array_filter(array_column($ts['entries'], 'product')));
                                    $tProductLabels = array_map(fn($p) => ONEPAY_PRODUCTS[$p] ?? $p, $tProducts);
                                ?>
                                <tr>
                                    <td><strong><?= date('M j, Y', strtotime($ts['date'])) ?></strong></td>
                                    <td><?= htmlspecialchars($ts['staff_name']) ?></td>
                                    <td><span class="badge-count" style="position:static"><?= $ts['total_prospects'] ?></span></td>
                                    <td style="font-size:0.78rem"><?= htmlspecialchars(implode(', ', $tProductLabels) ?: '—') ?></td>
                                    <td>
                                        <button type="button" class="btn-accent" style="font-size:0.72rem; padding:4px 10px;" onclick="viewTeamSheet('<?= $ts['id'] ?>')">
                                            <i class="fas fa-eye"></i> View
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Team sheet detail modals -->
                    <?php foreach ($teamMarketingSheets as $ts): ?>
                    <div id="team-mkt-<?= $ts['id'] ?>" class="mkt-detail-modal" style="display:none;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                            <h4 style="margin:0; font-size:1rem;"><i class="fas fa-bullhorn" style="color:var(--accent)"></i> <?= htmlspecialchars($ts['staff_name']) ?> — <?= date('l, F j, Y', strtotime($ts['date'])) ?></h4>
                            <button type="button" onclick="this.closest('.mkt-detail-modal').style.display='none'" style="background:none; border:none; font-size:1.2rem; cursor:pointer; color:var(--gray-400);">&times;</button>
                        </div>
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr><th>#</th><th>Name</th><th>Phone</th><th>Occupation</th><th>Product</th><th>Location</th><th>Car Reg</th><th>Comment</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($ts['entries'] as $tent): ?>
                                    <tr>
                                        <td><?= $tent['no'] ?></td>
                                        <td><?= htmlspecialchars($tent['name']) ?></td>
                                        <td><?= htmlspecialchars($tent['phone']) ?></td>
                                        <td><?= htmlspecialchars($tent['occupation']) ?></td>
                                        <td><?= htmlspecialchars(ONEPAY_PRODUCTS[$tent['product']] ?? $tent['product'] ?? '—') ?></td>
                                        <td><?= htmlspecialchars($tent['location']) ?></td>
                                        <td><?= htmlspecialchars($tent['car_reg']) ?></td>
                                        <td><?= htmlspecialchars($tent['comment']) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- ===== Manage Staff (Manager) ===== -->
        <?php if (isManagementRole($staff['role'])): ?>
        <div class="page-section" id="page-manage-staff">
            <?php if ($addMsg): ?>
                <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($addMsg) ?></div>
            <?php endif; ?>
            <?php if ($addError): ?>
                <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($addError) ?></div>
            <?php endif; ?>
            <?php if ($editMsg): ?>
                <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($editMsg) ?></div>
            <?php endif; ?>
            <?php if ($editError): ?>
                <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($editError) ?></div>
            <?php endif; ?>
            <?php if ($removeMsg): ?>
                <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= $removeMsg ?></div>
            <?php endif; ?>
            <?php if ($removeError): ?>
                <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($removeError) ?></div>
            <?php endif; ?>

            <!-- Add Staff Form -->
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-user-plus"></i> Add New Staff Member</h3>
                </div>
                <div class="card-body">
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="add_staff">
                        <?= csrfTokenField() ?>
                        <div class="form-grid">
                            <div class="form-group">
                                <label>Full Name *</label>
                                <input type="text" name="new_name" required placeholder="e.g. Jane Wanjiku">
                            </div>
                            <div class="form-group">
                                <label>Email *</label>
                                <input type="email" name="new_email" required placeholder="e.g. jane@onepayib.co.ke">
                            </div>
                            <div class="form-group">
                                <label>Phone</label>
                                <input type="tel" name="new_phone" placeholder="e.g. 0712345678">
                            </div>
                            <div class="form-group">
                                <label>Branch</label>
                                <select name="new_branch">
                                    <option value="">Select</option>
                                    <?php foreach ($branches as $br): ?>
                                    <option value="<?= htmlspecialchars($br['id']) ?>"><?= htmlspecialchars($br['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Department</label>
                                <select name="new_department">
                                    <option value="">Select</option>
                                    <option value="Management">Management</option>
                                    <option value="Operations">Operations</option>
                                    <option value="Sales">Sales</option>
                                    <option value="Compliance">Compliance</option>
                                    <option value="Collections">Collections</option>
                                    <option value="Tracking">Tracking</option>
                                    <option value="Insurance">Insurance</option>
                                    <option value="Transport">Transport</option>
                                    <option value="Security">Security</option>
                                    <option value="Finance">Finance</option>
                                    <option value="IT">IT</option>
                                    <option value="HR">HR</option>
                                    <option value="Admin">Admin</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Position</label>
                                <input type="text" name="new_position" placeholder="e.g. Insurance Agent">
                            </div>
                            <div class="form-group">
                                <label>Role *</label>
                                <select name="new_role" required>
                                    <option value="staff">Staff</option>
                                    <option value="supervisor">Supervisor</option>
                                    <option value="manager">Operations Manager</option>
                                    <option value="general_manager">General Manager</option>
                                    <option value="hr_manager">HR Manager</option>
                                    <option value="sales_manager">Sales Manager</option>
                                    <option value="branch_manager">Branch Manager</option>
                                    <option value="admin">Admin</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Immediate Supervisor</label>
                                <select name="new_supervisor">
                                    <option value="">None / Self</option>
                                    <?php foreach ($allStaff as $s): ?>
                                    <?php if ($s['role'] === 'supervisor' || isManagementRole($s['role'])): ?>
                                    <option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['full_name']) ?> (<?= htmlspecialchars($s['position'] ?? $s['role']) ?>)</option>
                                    <?php endif; ?>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Initial Password *</label>
                                <input type="text" name="new_password" required placeholder="Temporary password">
                            </div>
                        </div>
                        <button type="submit" class="btn-submit">
                            <i class="fas fa-user-plus"></i> Add Staff Member
                        </button>
                    </form>
                </div>
            </div>

            <!-- Staff List -->
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-users"></i> Staff Directory (<?= count(array_values($allStaff)) ?>)</h3>
                    <button class="btn-export" onclick="exportCSV('staff-directory')"><i class="fas fa-download"></i> Export CSV</button>
                </div>
                <div class="card-body">
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th>Email</th>
                                    <th>Gender</th>
                                    <th>Branch</th>
                                    <th>Department</th>
                                    <th>Position</th>
                                    <th>Role</th>
                                    <th>Supervisor</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($allStaff as $s): ?>
                                <?php $sup = $s['supervisor_id'] ? findStaffById($s['supervisor_id']) : null; ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($s['full_name']) ?></strong></td>
                                    <td><?= htmlspecialchars($s['email']) ?></td>
                                    <td><?php $g = $s['gender'] ?? ''; echo $g ? '<i class="fas fa-' . ($g === 'male' ? 'mars" style="color:#3b82f6' : ($g === 'female' ? 'venus" style="color:#ec4899' : 'genderless" style="color:#6366f1')) . '"></i> ' . ucfirst($g) : '<span style="color:var(--gray-400)">-</span>'; ?></td>
                                    <td><?= htmlspecialchars(getBranchName($s['branch'] ?? '')) ?></td>
                                    <td><?= htmlspecialchars($s['department'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($s['position'] ?? '-') ?></td>
                                    <td><span class="status approved"><?= ucfirst(str_replace('_', ' ', $s['role'])) ?></span></td>
                                    <td><?= $sup ? htmlspecialchars($sup['full_name']) : '-' ?></td>
                                    <td style="white-space:nowrap;">
                                        <?php if ($s['id'] !== $staff['id']): ?>
                                        <button type="button" class="btn-edit-staff" title="Edit" onclick='openEditModal(<?= json_encode($s, JSON_HEX_APOS|JSON_HEX_QUOT) ?>)' style="background:var(--primary); color:white; border:none; padding:5px 10px; border-radius:5px; cursor:pointer; font-size:0.75rem; margin-right:4px;">
                                            <i class="fas fa-pen"></i>
                                        </button>
                                        <form method="POST" action="" style="display:inline" onsubmit="return confirm('Are you sure you want to remove <?= htmlspecialchars(addslashes($s['full_name'])) ?>? This action cannot be undone.')">
                                            <input type="hidden" name="action" value="remove_staff">
                                            <?= csrfTokenField() ?>
                                            <input type="hidden" name="remove_id" value="<?= htmlspecialchars($s['id']) ?>">
                                            <button type="submit" class="btn-remove" title="Remove staff member">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </form>
                                        <?php else: ?>
                                        <span style="color:#aaa" title="Cannot remove yourself">—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Edit Staff Modal -->
        <div id="editStaffModal" style="display:none; position:fixed; inset:0; z-index:9999; background:rgba(0,0,0,0.5); align-items:center; justify-content:center;">
            <div style="background:var(--white); border-radius:16px; padding:2rem; max-width:620px; width:92%; max-height:90vh; overflow-y:auto; box-shadow:0 20px 60px rgba(0,0,0,0.3);">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.5rem;">
                    <h3 style="margin:0; font-size:1.1rem; color:var(--primary);"><i class="fas fa-user-edit"></i> Edit Staff Member</h3>
                    <button onclick="closeEditModal()" style="background:none; border:none; font-size:1.3rem; cursor:pointer; color:var(--gray-500);">&times;</button>
                </div>
                <form method="POST" action="">
                    <input type="hidden" name="action" value="edit_staff">
                    <?= csrfTokenField() ?>
                    <input type="hidden" name="edit_id" id="edit_id">
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:1rem;">
                        <div class="form-group">
                            <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase;">Full Name</label>
                            <input type="text" name="edit_name" id="edit_name" required>
                        </div>
                        <div class="form-group">
                            <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase;">Phone</label>
                            <input type="tel" name="edit_phone" id="edit_phone" placeholder="0712345678">
                        </div>
                        <div class="form-group">
                            <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase;">Gender</label>
                            <select name="edit_gender" id="edit_gender">
                                <option value="">Select</option>
                                <option value="male">Male</option>
                                <option value="female">Female</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase;">Branch</label>
                            <select name="edit_branch" id="edit_branch">
                                <option value="">Select</option>
                                <?php foreach ($branches as $br): ?>
                                <option value="<?= htmlspecialchars($br['id']) ?>"><?= htmlspecialchars($br['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase;">Department</label>
                            <select name="edit_department" id="edit_department">
                                <option value="">Select</option>
                                <option value="Management">Management</option>
                                <option value="Operations">Operations</option>
                                <option value="Sales">Sales</option>
                                <option value="Compliance">Compliance</option>
                                <option value="Collections">Collections</option>
                                <option value="Tracking">Tracking</option>
                                <option value="Insurance">Insurance</option>
                                <option value="Transport">Transport</option>
                                <option value="Security">Security</option>
                                <option value="Finance">Finance</option>
                                <option value="IT">IT</option>
                                <option value="HR">HR</option>
                                <option value="Human Resources">Human Resources</option>
                                <option value="Admin">Admin</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase;">Position</label>
                            <input type="text" name="edit_position" id="edit_position" placeholder="e.g. Insurance Agent">
                        </div>
                        <div class="form-group">
                            <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase;">Role</label>
                            <select name="edit_role" id="edit_role">
                                <option value="staff">Staff</option>
                                <option value="supervisor">Supervisor</option>
                                <option value="manager">Operations Manager</option>
                                <option value="general_manager">General Manager</option>
                                <option value="hr_manager">HR Manager</option>
                                <option value="sales_manager">Sales Manager</option>
                                <option value="branch_manager">Branch Manager</option>
                                <option value="admin">Admin</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase;">Supervisor</label>
                            <select name="edit_supervisor" id="edit_supervisor">
                                <option value="">None</option>
                                <?php foreach ($allStaff as $sup_opt): ?>
                                <?php if ($sup_opt['role'] === 'supervisor' || isManagementRole($sup_opt['role'])): ?>
                                <option value="<?= $sup_opt['id'] ?>"><?= htmlspecialchars($sup_opt['full_name']) ?> (<?= htmlspecialchars($sup_opt['position'] ?? $sup_opt['role']) ?>)</option>
                                <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group" style="grid-column: 1 / -1;">
                            <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase;">Reset Password <span style="font-weight:400; text-transform:none;">(leave blank to keep current)</span></label>
                            <input type="text" name="edit_reset_password" id="edit_reset_password" placeholder="New password (optional)">
                        </div>
                    </div>
                    <div style="display:flex; gap:0.75rem; margin-top:1.5rem;">
                        <button type="submit" class="btn-submit"><i class="fas fa-save"></i> Save Changes</button>
                        <button type="button" onclick="closeEditModal()" style="padding:10px 20px; border:1px solid var(--gray-200); background:var(--white); border-radius:8px; cursor:pointer; font-family:inherit; font-weight:600; color:var(--gray-500);">Cancel</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ===== Branch Performance Comparison ===== -->
        <?php if ($isManager || $isAdmin): ?>
        <div class="page-section" id="page-branch-comparison">
            <div style="display:grid; grid-template-columns:1fr; gap:1.5rem;">

                <!-- Summary Cards Row -->
                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(280px, 1fr)); gap:1rem;">
                    <?php foreach ($branchComparisonData as $brId => $brData): ?>
                    <div class="card" style="border-top:4px solid <?= $brId === 'branch_hq' ? 'var(--primary)' : 'var(--accent)' ?>;">
                        <div class="card-header">
                            <h3><i class="fas fa-building-flag" style="color:<?= $brId === 'branch_hq' ? 'var(--primary)' : 'var(--accent)' ?>"></i> <?= htmlspecialchars($brData['name']) ?></h3>
                        </div>
                        <div class="card-body">
                            <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
                                <div style="text-align:center; padding:0.75rem; background:var(--gray-50); border-radius:8px;">
                                    <div style="font-size:0.72rem; color:var(--gray-500); text-transform:uppercase; font-weight:600; letter-spacing:0.5px;">Staff</div>
                                    <div style="font-size:1.5rem; font-weight:800; color:var(--primary);"><?= $brData['staff_count'] ?></div>
                                </div>
                                <div style="text-align:center; padding:0.75rem; background:var(--gray-50); border-radius:8px;">
                                    <div style="font-size:0.72rem; color:var(--gray-500); text-transform:uppercase; font-weight:600; letter-spacing:0.5px;">Disbursements</div>
                                    <div style="font-size:1.1rem; font-weight:800; color:var(--accent);">KES <?= number_format($brData['total_disbursements']) ?></div>
                                </div>
                                <div style="text-align:center; padding:0.75rem; background:var(--gray-50); border-radius:8px;">
                                    <div style="font-size:0.72rem; color:var(--gray-500); text-transform:uppercase; font-weight:600; letter-spacing:0.5px;">MTD Achieved</div>
                                    <div style="font-size:1.1rem; font-weight:800; color:#16a34a;">KES <?= number_format($brData['total_mtd']) ?></div>
                                </div>
                                <div style="text-align:center; padding:0.75rem; background:var(--gray-50); border-radius:8px;">
                                    <div style="font-size:0.72rem; color:var(--gray-500); text-transform:uppercase; font-weight:600; letter-spacing:0.5px;">Pipeline</div>
                                    <div style="font-size:1.1rem; font-weight:800; color:#7c3aed;">KES <?= number_format($brData['total_pipeline']) ?></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Disbursements Comparison Bar Chart -->
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-chart-bar" style="color:var(--accent)"></i> Monthly Disbursements Comparison</h3>
                    </div>
                    <div class="card-body">
                        <div style="position:relative; height:350px;">
                            <canvas id="branchDisbursementsChart"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Monthly Growth/Decline Line Chart -->
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-chart-line" style="color:var(--primary)"></i> Monthly Sales Trend (MTD Achieved)</h3>
                    </div>
                    <div class="card-body">
                        <div style="position:relative; height:350px;">
                            <canvas id="branchTrendChart"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Pipeline Comparison Bar Chart -->
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-funnel-dollar" style="color:#7c3aed"></i> Monthly Pipeline Comparison</h3>
                    </div>
                    <div class="card-body">
                        <div style="position:relative; height:350px;">
                            <canvas id="branchPipelineChart"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Totals Comparison Table -->
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-table" style="color:var(--primary)"></i> Branch Totals Summary</h3>
                    </div>
                    <div class="card-body">
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Branch</th>
                                        <th>Staff</th>
                                        <th>Total Disbursements</th>
                                        <th>Total MTD</th>
                                        <th>Total Pipeline</th>
                                        <th>Total Projections</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php 
                                    $grandDisbursements = 0; $grandMtd = 0; $grandPipeline = 0; $grandProjections = 0; $grandStaff = 0;
                                    foreach ($branchComparisonData as $brId => $brData): 
                                    $grandDisbursements += $brData['total_disbursements'];
                                    $grandMtd += $brData['total_mtd'];
                                    $grandPipeline += $brData['total_pipeline'];
                                    $grandProjections += $brData['total_projections'];
                                    $grandStaff += $brData['staff_count'];
                                    ?>
                                    <tr>
                                        <td><strong><i class="fas fa-building-flag" style="color:<?= $brId === 'branch_hq' ? 'var(--primary)' : 'var(--accent)' ?>; margin-right:6px;"></i><?= htmlspecialchars($brData['name']) ?></strong></td>
                                        <td><?= $brData['staff_count'] ?></td>
                                        <td style="font-weight:700; color:var(--accent);">KES <?= number_format($brData['total_disbursements']) ?></td>
                                        <td style="font-weight:700; color:#16a34a;">KES <?= number_format($brData['total_mtd']) ?></td>
                                        <td style="font-weight:700; color:#7c3aed;">KES <?= number_format($brData['total_pipeline']) ?></td>
                                        <td style="font-weight:700;">KES <?= number_format($brData['total_projections']) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                    <tr style="background:var(--gray-50); font-weight:800; border-top:2px solid var(--gray-200);">
                                        <td>TOTAL</td>
                                        <td><?= $grandStaff ?></td>
                                        <td style="color:var(--accent);">KES <?= number_format($grandDisbursements) ?></td>
                                        <td style="color:#16a34a;">KES <?= number_format($grandMtd) ?></td>
                                        <td style="color:#7c3aed;">KES <?= number_format($grandPipeline) ?></td>
                                        <td>KES <?= number_format($grandProjections) ?></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- ===== Manage Branches (Admin Only) ===== -->
        <?php if ($staff['role'] === 'admin'): ?>
        <div class="page-section" id="page-manage-branches">
            <div style="display:grid; grid-template-columns:1fr; gap:1.5rem; max-width:800px;">
                <?php if ($branchMsg): ?>
                    <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($branchMsg) ?></div>
                <?php endif; ?>
                <?php if ($branchError): ?>
                    <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($branchError) ?></div>
                <?php endif; ?>

                <!-- Add Branch -->
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-plus-circle" style="color:var(--accent)"></i> Add New Branch</h3>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="" style="display:flex; gap:0.75rem; align-items:flex-end; flex-wrap:wrap;">
                            <input type="hidden" name="action" value="add_branch">
                            <?= csrfTokenField() ?>
                            <div class="form-group" style="flex:1; min-width:220px; margin-bottom:0;">
                                <label>Branch Name</label>
                                <input type="text" name="branch_name" required placeholder="e.g. Mombasa (Branch)" style="width:100%;">
                            </div>
                            <button type="submit" class="btn-submit" style="height:42px; white-space:nowrap;">
                                <i class="fas fa-plus"></i> Add Branch
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Branches List -->
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-building-flag"></i> All Branches (<?= count($branches) ?>)</h3>
                    </div>
                    <div class="card-body">
                        <?php if (empty($branches)): ?>
                        <div class="empty-state"><i class="fas fa-building-flag"></i><p>No branches configured yet.</p></div>
                        <?php else: ?>
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Branch Name</th>
                                        <th>Staff Assigned</th>
                                        <th>Created</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($branches as $br): ?>
                                    <?php
                                        $branchStaffCount = count(array_filter($allStaff, fn($s) => ($s['branch'] ?? '') === $br['id']));
                                    ?>
                                    <tr>
                                        <td><strong><i class="fas fa-building-flag" style="color:var(--primary); margin-right:6px;"></i><?= htmlspecialchars($br['name']) ?></strong></td>
                                        <td>
                                            <span class="badge-count" style="position:static; <?= $branchStaffCount > 0 ? '' : 'background:var(--gray-100); color:var(--gray-400);' ?>">
                                                <?= $branchStaffCount ?> staff
                                            </span>
                                        </td>
                                        <td style="font-size:0.82rem; color:var(--gray-500);"><?= date('M j, Y', strtotime($br['created_at'])) ?></td>
                                        <td>
                                            <form method="POST" action="" style="display:inline" onsubmit="return confirm('Are you sure you want to delete the branch &quot;<?= htmlspecialchars(addslashes($br['name'])) ?>&quot;?')">
                                                <input type="hidden" name="action" value="delete_branch">
                                                <?= csrfTokenField() ?>
                                                <input type="hidden" name="branch_id" value="<?= htmlspecialchars($br['id']) ?>">
                                                <button type="submit" class="btn-remove" title="Delete branch" style="font-size:0.78rem;">
                                                    <i class="fas fa-trash-alt"></i> Delete
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- ===== My Account / Profile ===== -->
        <div class="page-section" id="page-my-account">
            <div style="display:grid; grid-template-columns:1fr; gap:1.5rem; max-width:900px;">

                <!-- Profile Header Card -->
                <div class="card">
                    <div class="card-body" style="display:flex; align-items:center; gap:1.5rem; flex-wrap:wrap;">
                        <div style="width:72px; height:72px; border-radius:50%; background:linear-gradient(135deg, var(--primary), var(--accent)); display:flex; align-items:center; justify-content:center; font-size:1.8rem; font-weight:800; color:white; flex-shrink:0;">
                            <?= strtoupper(substr($staff['full_name'], 0, 1)) ?>
                        </div>
                        <div style="flex:1; min-width:200px;">
                            <h3 style="margin:0 0 4px 0; font-size:1.3rem; color:var(--primary);"><?= htmlspecialchars($staff['full_name']) ?></h3>
                            <p style="margin:0 0 2px 0; font-size:0.88rem; color:var(--gray-500);"><?= htmlspecialchars($staff['position'] ?? ucfirst(str_replace('_', ' ', $staff['role']))) ?></p>
                            <p style="margin:0; font-size:0.8rem; color:var(--gray-500);"><?= htmlspecialchars($staff['department'] ?? '-') ?> Department</p>
                        </div>
                        <span style="padding:6px 14px; border-radius:20px; font-size:0.75rem; font-weight:600; background:#e8f5e9; color:#2e7d32;"><i class="fas fa-circle" style="font-size:6px; margin-right:4px;"></i> Active</span>
                    </div>
                </div>

                <!-- Account Information -->
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-id-card" style="color:var(--primary)"></i> Account Information</h3>
                    </div>
                    <div class="card-body">
                        <?php if ($profileMsg): ?>
                        <div class="alert alert-success" style="margin-bottom:1rem;"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($profileMsg) ?></div>
                        <?php endif; ?>
                        <?php if ($profileError): ?>
                        <div class="alert alert-error" style="margin-bottom:1rem;"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($profileError) ?></div>
                        <?php endif; ?>
                        <form method="POST" action="">
                            <input type="hidden" name="action" value="update_profile">
                            <?= csrfTokenField() ?>
                            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:1.25rem;">
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-user" style="width:16px;"></i> Full Name</label>
                                    <input type="text" value="<?= htmlspecialchars($staff['full_name']) ?>" disabled style="background:var(--gray-50); cursor:not-allowed;">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-envelope" style="width:16px;"></i> Email</label>
                                    <input type="email" value="<?= htmlspecialchars($staff['email']) ?>" disabled style="background:var(--gray-50); cursor:not-allowed;">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-phone" style="width:16px;"></i> Phone Number</label>
                                    <input type="tel" name="profile_phone" value="<?= htmlspecialchars($staff['phone'] ?? '') ?>" placeholder="e.g. 0712345678">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-building-flag" style="width:16px;"></i> Branch</label>
                                    <input type="text" value="<?= htmlspecialchars(getBranchName($staff['branch'] ?? '')) ?>" disabled style="background:var(--gray-50); cursor:not-allowed;">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-building" style="width:16px;"></i> Department</label>
                                    <input type="text" value="<?= htmlspecialchars($staff['department'] ?? '-') ?>" disabled style="background:var(--gray-50); cursor:not-allowed;">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-briefcase" style="width:16px;"></i> Position / Title</label>
                                    <input type="text" name="profile_position" value="<?= htmlspecialchars($staff['position'] ?? '') ?>" placeholder="e.g. Insurance Agent">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-shield-halved" style="width:16px;"></i> Role</label>
                                    <input type="text" value="<?= ucfirst(str_replace('_', ' ', $staff['role'])) ?>" disabled style="background:var(--gray-50); cursor:not-allowed;">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-user-tie" style="width:16px;"></i> Reports To</label>
                                    <select name="profile_supervisor">
                                        <option value="">None</option>
                                        <?php foreach ($allStaff as $sup_option): ?>
                                        <?php if ($sup_option['id'] !== $staff['id'] && ($sup_option['role'] === 'supervisor' || isManagementRole($sup_option['role']))): ?>
                                        <option value="<?= $sup_option['id'] ?>" <?= ($staff['supervisor_id'] === $sup_option['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($sup_option['full_name']) ?> (<?= htmlspecialchars($sup_option['position'] ?? ucfirst(str_replace('_',' ',$sup_option['role']))) ?>)
                                        </option>
                                        <?php endif; ?>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-calendar" style="width:16px;"></i> Joined</label>
                                    <input type="text" value="<?= isset($staff['registered_at']) ? date('F j, Y', strtotime($staff['registered_at'])) : '-' ?>" disabled style="background:var(--gray-50); cursor:not-allowed;">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-fingerprint" style="width:16px;"></i> Staff ID</label>
                                    <input type="text" value="<?= htmlspecialchars($staff['id']) ?>" disabled style="background:var(--gray-50); cursor:not-allowed; font-family:monospace; font-size:0.8rem;">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-envelope-circle-check" style="width:16px;"></i> Email Verified</label>
                                    <input type="text" value="<?= !empty($staff['email_verified']) ? 'Yes' : 'No' ?>" disabled style="background:var(--gray-50); cursor:not-allowed;">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-venus-mars" style="width:16px;"></i> Gender</label>
                                    <select name="profile_gender">
                                        <option value="">Not set</option>
                                        <option value="male" <?= ($staff['gender'] ?? '') === 'male' ? 'selected' : '' ?>>Male</option>
                                        <option value="female" <?= ($staff['gender'] ?? '') === 'female' ? 'selected' : '' ?>>Female</option>
                                        <option value="other" <?= ($staff['gender'] ?? '') === 'other' ? 'selected' : '' ?>>Other</option>
                                    </select>
                                </div>
                            </div>
                            <div style="margin-top:1.25rem; display:flex; gap:0.75rem;">
                                <button type="submit" class="btn-submit"><i class="fas fa-save"></i> Save Changes</button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Change Password -->
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-lock" style="color:var(--accent)"></i> Change Password</h3>
                    </div>
                    <div class="card-body">
                        <?php if ($pwMsg): ?>
                        <div class="alert alert-success" style="margin-bottom:1rem;"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($pwMsg) ?></div>
                        <?php endif; ?>
                        <?php if ($pwError): ?>
                        <div class="alert alert-error" style="margin-bottom:1rem;"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($pwError) ?></div>
                        <?php endif; ?>
                        <form method="POST" action="" id="changePasswordForm">
                            <input type="hidden" name="action" value="change_password">
                            <?= csrfTokenField() ?>
                            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:1.25rem; max-width:600px;">
                                <div class="form-group" style="grid-column: 1 / -1;">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-key" style="width:16px;"></i> Current Password</label>
                                    <div style="position:relative;">
                                        <input type="password" name="current_password" id="currentPw" required placeholder="Enter current password" style="padding-right:2.5rem;">
                                        <button type="button" onclick="togglePw('currentPw')" style="position:absolute; right:10px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; color:var(--gray-500);"><i class="fas fa-eye"></i></button>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-lock" style="width:16px;"></i> New Password</label>
                                    <div style="position:relative;">
                                        <input type="password" name="new_password" id="newPw" required placeholder="Min 8 chars, 1 uppercase, 1 number" style="padding-right:2.5rem;">
                                        <button type="button" onclick="togglePw('newPw')" style="position:absolute; right:10px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; color:var(--gray-500);"><i class="fas fa-eye"></i></button>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px;"><i class="fas fa-lock" style="width:16px;"></i> Confirm New Password</label>
                                    <div style="position:relative;">
                                        <input type="password" name="confirm_new_password" id="confirmPw" required placeholder="Re-enter new password" style="padding-right:2.5rem;">
                                        <button type="button" onclick="togglePw('confirmPw')" style="position:absolute; right:10px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; color:var(--gray-500);"><i class="fas fa-eye"></i></button>
                                    </div>
                                </div>
                            </div>
                            <div style="margin-top:0.5rem; font-size:0.75rem; color:var(--gray-500);">
                                <i class="fas fa-info-circle"></i> Password must be at least 8 characters with 1 uppercase letter and 1 number.
                            </div>
                            <div style="margin-top:1.25rem;">
                                <button type="submit" class="btn-submit" style="background:var(--accent);"><i class="fas fa-shield-halved"></i> Update Password</button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Activity Log -->
                <div class="card">
                    <div class="card-header">
                        <h3><i class="fas fa-clock-rotate-left" style="color:var(--primary)"></i> Recent Activity</h3>
                    </div>
                    <div class="card-body">
                        <?php if ($lastLogin): ?>
                        <div style="padding:10px 14px; background:var(--gray-50); border-radius:8px; margin-bottom:1rem; font-size:0.82rem; color:var(--gray-600);">
                            <i class="fas fa-sign-in-alt" style="color:var(--primary); margin-right:6px;"></i>
                            Last login: <strong><?= date('M j, Y \a\t g:i A', strtotime($lastLogin)) ?></strong>
                        </div>
                        <?php endif; ?>
                        <?php if (empty($activityLog)): ?>
                        <p style="color:var(--gray-500); font-size:0.85rem; text-align:center; padding:1rem;">No recent activity to display.</p>
                        <?php else: ?>
                        <div style="max-height:300px; overflow-y:auto; padding-right:4px;">
                            <?php foreach (array_slice($activityLog, 0, 15) as $act): ?>
                            <div style="display:flex; align-items:start; gap:12px; padding:10px 0; border-bottom:1px solid var(--gray-100);">
                                <div style="width:32px; height:32px; border-radius:50%; background:<?= $act['color'] ?? 'var(--gray-100)' ?>; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                    <i class="fas fa-<?= $act['icon'] ?? 'circle' ?>" style="font-size:0.7rem; color:white;"></i>
                                </div>
                                <div style="flex:1; min-width:0;">
                                    <div style="font-size:0.82rem; font-weight:600; color:var(--gray-800);"><?= htmlspecialchars($act['title']) ?></div>
                                    <div style="font-size:0.75rem; color:var(--gray-500); margin-top:2px;"><?= htmlspecialchars($act['description'] ?? '') ?></div>
                                    <div style="font-size:0.7rem; color:var(--gray-400); margin-top:3px;"><?= date('M j, g:i A', strtotime($act['time'])) ?></div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

            </div>
        </div>

        <!-- ===== Leave Calendar ===== -->
        <div class="page-section" id="page-leave-calendar">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-calendar-alt" style="color:var(--primary)"></i> Leave Calendar &mdash; <?= date('F Y') ?></h3>
                </div>
                <div class="card-body">
                    <?php
                    $calMonth = (int)date('m');
                    $daysInMonth = cal_days_in_month(CAL_GREGORIAN, $calMonth, $calYear);
                    $firstDay = (int)date('N', mktime(0,0,0,$calMonth,1,$calYear)); // 1=Mon
                    ?>
                    <div class="cal-grid">
                        <div class="cal-header">Mon</div><div class="cal-header">Tue</div><div class="cal-header">Wed</div>
                        <div class="cal-header">Thu</div><div class="cal-header">Fri</div><div class="cal-header">Sat</div><div class="cal-header">Sun</div>
                        <?php for ($blank = 1; $blank < $firstDay; $blank++): ?>
                        <div class="cal-day empty"></div>
                        <?php endfor; ?>
                        <?php for ($d = 1; $d <= $daysInMonth; $d++):
                            $dateStr = sprintf('%04d-%02d-%02d', $calYear, $calMonth, $d);
                            $dayEvents = [];
                            foreach ($calendarLeaves as $cl) {
                                if ($dateStr >= $cl['start_date'] && $dateStr <= $cl['end_date']) {
                                    $dayEvents[] = $cl;
                                }
                            }
                            $isToday = ($dateStr === date('Y-m-d'));
                            $isHoliday = isset($holidaysByDate[$dateStr]);
                            $dayClasses = [];
                            if ($isToday) $dayClasses[] = 'today';
                            if ($isHoliday) $dayClasses[] = 'holiday-day';
                        ?>
                        <div class="cal-day <?= implode(' ', $dayClasses) ?>">
                            <span class="cal-num"><?= $d ?></span>
                            <?php if ($isHoliday): ?>
                                <?php foreach ($holidaysByDate[$dateStr] as $hName): ?>
                                <div class="cal-event holiday" title="🇰🇪 <?= htmlspecialchars($hName) ?>">
                                    🇰🇪 <?= htmlspecialchars($hName) ?>
                                </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <?php foreach (array_slice($dayEvents, 0, ($isHoliday ? 1 : 2)) as $ev): ?>
                            <div class="cal-event <?= $ev['status'] ?>" title="<?= htmlspecialchars($ev['staff_name'] . ' - ' . ($leaveTypes[$ev['leave_type']]['label'] ?? $ev['leave_type'])) ?>">
                                <?= htmlspecialchars(explode(' ', $ev['staff_name'])[0]) ?>
                            </div>
                            <?php endforeach; ?>
                            <?php $totalItems = ($isHoliday ? count($holidaysByDate[$dateStr]) : 0) + count($dayEvents); if ($totalItems > 3): ?>
                            <div style="font-size:0.6rem; color:var(--gray-500); text-align:center;">+<?= $totalItems - 3 ?> more</div>
                            <?php endif; ?>
                        </div>
                        <?php endfor; ?>
                    </div>
                    <div style="margin-top:1rem; display:flex; gap:1rem; flex-wrap:wrap; font-size:0.75rem;">
                        <span><span style="display:inline-block; width:12px; height:12px; border-radius:3px; background:#dcfce7; border:1px solid #86efac; vertical-align:middle;"></span> Approved</span>
                        <span><span style="display:inline-block; width:12px; height:12px; border-radius:3px; background:#fef3c7; border:1px solid #fcd34d; vertical-align:middle;"></span> Pending</span>
                        <span><span style="display:inline-block; width:12px; height:12px; border-radius:3px; background:#e0e7ff; border:1px solid #a5b4fc; vertical-align:middle;"></span> Awaiting</span>
                        <span><span style="display:inline-block; width:12px; height:12px; border-radius:3px; background:rgba(239,68,68,0.12); border:1px solid #fca5a5; vertical-align:middle;"></span> 🇰🇪 Public Holiday</span>
                    </div>

                    <!-- Upcoming Holidays List -->
                    <?php
                    $upcomingHolidays = array_filter($kenyanHolidays, fn($h) => $h['date'] >= date('Y-m-d'));
                    usort($upcomingHolidays, fn($a, $b) => strcmp($a['date'], $b['date']));
                    $upcomingHolidays = array_slice($upcomingHolidays, 0, 6);
                    ?>
                    <?php if (!empty($upcomingHolidays)): ?>
                    <div style="margin-top:1rem; background:#fef2f2; border-radius:10px; padding:1rem; border:1px solid #fee2e2;">
                        <h4 style="font-size:0.82rem; font-weight:700; color:#dc2626; margin-bottom:0.5rem;">🇰🇪 Upcoming Public Holidays</h4>
                        <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(200px, 1fr)); gap:8px;">
                            <?php foreach ($upcomingHolidays as $uh): ?>
                            <div style="display:flex; align-items:center; gap:8px; font-size:0.78rem;">
                                <span style="font-weight:700; color:var(--primary); min-width:70px;"><?= date('D, M j', strtotime($uh['date'])) ?></span>
                                <span><?= htmlspecialchars($uh['name']) ?></span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ===== Announcements ===== -->
        <div class="page-section" id="page-announcements">
            <?php if (isset($annMsg)): ?><div class="alert alert-success" style="margin-bottom:1rem;"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($annMsg) ?></div><?php endif; ?>
            <?php if (isset($annError)): ?><div class="alert alert-error" style="margin-bottom:1rem;"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($annError) ?></div><?php endif; ?>

            <?php if ($isManager || $isAdmin): ?>
            <div class="card" style="margin-bottom:1.5rem;">
                <div class="card-header"><h3><i class="fas fa-bullhorn" style="color:var(--accent)"></i> Post Announcement</h3></div>
                <div class="card-body">
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="add_announcement">
                        <?= csrfTokenField() ?>
                        <div class="form-group">
                            <label>Title</label>
                            <input type="text" name="ann_title" required placeholder="Announcement title" maxlength="200">
                        </div>
                        <div class="form-group">
                            <label>Message</label>
                            <textarea name="ann_body" required rows="4" placeholder="Write your announcement..." maxlength="2000" style="resize:vertical;"></textarea>
                        </div>
                        <div style="display:flex; gap:1rem; align-items:end; flex-wrap:wrap;">
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Priority</label>
                                <select name="ann_priority">
                                    <option value="normal">Normal</option>
                                    <option value="important">Important</option>
                                    <option value="urgent">Urgent</option>
                                </select>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label>Expires After (days)</label>
                                <input type="number" name="ann_expires" value="30" min="1" max="365" style="width:100px;">
                            </div>
                            <button type="submit" class="btn-submit"><i class="fas fa-paper-plane"></i> Post</button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <div class="card">
                <div class="card-header"><h3><i class="fas fa-newspaper" style="color:var(--primary)"></i> Announcements</h3></div>
                <div class="card-body">
                    <?php $visibleAnns = getVisibleAnnouncements(); ?>
                    <?php if (empty($visibleAnns)): ?>
                    <div style="text-align:center; padding:3rem 1rem; color:var(--gray-500);">
                        <i class="fas fa-newspaper" style="font-size:2.5rem; opacity:0.2; margin-bottom:1rem; display:block;"></i>
                        <p>No announcements at this time.</p>
                    </div>
                    <?php else: ?>
                    <?php foreach ($visibleAnns as $ann): ?>
                    <div class="ann-card <?= $ann['priority'] === 'urgent' ? 'urgent' : ($ann['priority'] === 'important' ? 'important' : '') ?>">
                        <div style="display:flex; justify-content:space-between; align-items:start; gap:1rem; flex-wrap:wrap;">
                            <div style="flex:1; min-width:200px;">
                                <div class="ann-title">
                                    <?php if ($ann['priority'] === 'urgent'): ?><i class="fas fa-exclamation-triangle" style="color:#ef4444;"></i> <?php endif; ?>
                                    <?php if ($ann['priority'] === 'important'): ?><i class="fas fa-star" style="color:#f59e0b;"></i> <?php endif; ?>
                                    <?= htmlspecialchars($ann['title']) ?>
                                </div>
                                <div class="ann-body"><?= nl2br(htmlspecialchars($ann['body'])) ?></div>
                                <div class="ann-meta">
                                    <span><i class="fas fa-user"></i> <?= htmlspecialchars($ann['author_name']) ?></span>
                                    <span><i class="fas fa-clock"></i> <?= date('M j, Y g:i A', strtotime($ann['created_at'])) ?></span>
                                    <?php if (!empty($ann['expires_at'])): ?>
                                    <span><i class="fas fa-hourglass-end"></i> Expires <?= date('M j', strtotime($ann['expires_at'])) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if ($isAdmin || ($ann['author_id'] ?? '') === $staff['id']): ?>
                            <form method="POST" action="" onsubmit="return confirm('Delete this announcement?');" style="flex-shrink:0;">
                                <input type="hidden" name="action" value="delete_announcement">
                                <input type="hidden" name="ann_id" value="<?= htmlspecialchars($ann['id']) ?>">
                                <?= csrfTokenField() ?>
                                <button type="submit" style="background:none; border:none; color:var(--gray-400); cursor:pointer; font-size:0.85rem;" title="Delete"><i class="fas fa-trash"></i></button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ===== My Performance Reviews ===== -->
        <div class="page-section" id="page-my-reviews">
            <div class="card" style="margin-bottom:1.5rem;">
                <div class="card-header">
                    <h3><i class="fas fa-clipboard-list" style="color:var(--primary)"></i> My Performance Reviews</h3>
                </div>
                <div class="card-body">
                    <?php if (empty($myPendingReviews)): ?>
                    <div style="text-align:center; padding:3rem 1rem; color:var(--gray-500);">
                        <i class="fas fa-clipboard-check" style="font-size:2.5rem; opacity:0.2; margin-bottom:1rem; display:block;"></i>
                        <p>No pending performance reviews at this time.</p>
                    </div>
                    <?php else: ?>
                    <?php foreach ($myPendingReviews as $rev): ?>
                    <?php
                        $cycle = findReviewCycleById($rev['cycle_id'] ?? '');
                        $reviewKpis = getReviewKpis($rev['id']);
                        $statusColors = ['pending' => '#f59e0b', 'self_review' => '#3b82f6', 'completed' => '#10b981', 'acknowledged' => '#6366f1'];
                        $statusLabels = ['pending' => 'Self-Review Pending', 'self_review' => 'Awaiting Manager Review', 'completed' => 'Completed', 'acknowledged' => 'Acknowledged'];
                    ?>
                    <div class="card" style="margin-bottom:1rem; border-left:4px solid <?= $statusColors[$rev['status']] ?? 'var(--gray-300)' ?>;">
                        <div class="card-body">
                            <div style="display:flex; justify-content:space-between; align-items:start; flex-wrap:wrap; gap:1rem; margin-bottom:1rem;">
                                <div>
                                    <h4 style="font-size:0.95rem; margin-bottom:4px;"><?= htmlspecialchars($cycle['name'] ?? 'Review') ?></h4>
                                    <div style="font-size:0.78rem; color:var(--gray-500);">
                                        <?= ucfirst(str_replace('_', ' ', $cycle['cycle_type'] ?? '')) ?> Review &bull;
                                        <?= date('M j', strtotime($cycle['start_date'] ?? 'now')) ?> - <?= date('M j, Y', strtotime($cycle['end_date'] ?? 'now')) ?>
                                    </div>
                                </div>
                                <span style="font-size:0.75rem; font-weight:600; padding:4px 12px; border-radius:12px; background:<?= $statusColors[$rev['status']] ?? 'var(--gray-300)' ?>15; color:<?= $statusColors[$rev['status']] ?? 'var(--gray-500)' ?>;">
                                    <?= $statusLabels[$rev['status']] ?? $rev['status'] ?>
                                </span>
                            </div>

                            <?php if ($rev['status'] === 'pending'): ?>
                            <!-- Self-Review Form -->
                            <form method="POST" action="">
                                <input type="hidden" name="action" value="submit_self_review">
                                <input type="hidden" name="review_id" value="<?= htmlspecialchars($rev['id']) ?>">
                                <?= csrfTokenField() ?>
                                <div style="margin-bottom:1rem;">
                                    <h5 style="font-size:0.85rem; color:var(--gray-700); margin-bottom:0.75rem;"><i class="fas fa-star"></i> Rate Your Performance (KPIs)</h5>
                                    <?php foreach ($reviewKpis as $kpi): ?>
                                    <div style="padding:12px; background:var(--gray-50); border-radius:8px; margin-bottom:8px;">
                                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                                            <div>
                                                <div style="font-weight:600; font-size:0.85rem;"><?= htmlspecialchars($kpi['kpi_name']) ?></div>
                                                <div style="font-size:0.7rem; color:var(--gray-400); margin-top:2px;">Weight: <?= $kpi['weight'] ?>%</div>
                                            </div>
                                            <div style="display:flex; align-items:center; gap:0.5rem;">
                                                <select name="kpi_score[<?= htmlspecialchars($kpi['id']) ?>]" style="width:auto; min-width:100px; font-size:0.82rem;" required>
                                                    <option value="">Rate</option>
                                                    <option value="1">1 - Unsatisfactory</option>
                                                    <option value="2">2 - Needs Improvement</option>
                                                    <option value="3">3 - Meets Expectations</option>
                                                    <option value="4">4 - Exceeds Expectations</option>
                                                    <option value="5">5 - Outstanding</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div style="margin-top:8px;">
                                            <input type="text" name="kpi_comment[<?= htmlspecialchars($kpi['id']) ?>]" placeholder="Comment (optional)" style="font-size:0.8rem;">
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.82rem; font-weight:600;">Overall Self-Assessment Comment</label>
                                    <textarea name="self_comment" rows="3" placeholder="Summarize your achievements, challenges, and areas for growth..." style="font-size:0.82rem;"></textarea>
                                </div>
                                <button type="submit" class="btn-submit"><i class="fas fa-paper-plane"></i> Submit Self-Review</button>
                            </form>

                            <?php elseif ($rev['status'] === 'completed'): ?>
                            <!-- Acknowledge Form -->
                            <?php
                                $ratingStars = ['unsatisfactory'=>1,'needs_improvement'=>2,'meets_expectations'=>3,'exceeds_expectations'=>4,'outstanding'=>5];
                                $revStars = $ratingStars[$rev['overall_rating'] ?? ''] ?? 0;
                            ?>
                            <div style="padding:1rem; background:var(--gray-50); border-radius:8px; margin-bottom:1rem;">
                                <div style="font-size:0.82rem; margin-bottom:0.5rem;"><strong>Overall Rating:</strong>
                                    <?php for ($i = 1; $i <= 5; $i++): ?>
                                    <i class="fas fa-star" style="color:<?= $i <= $revStars ? '#f59e0b' : 'var(--gray-200)' ?>; font-size:0.85rem;"></i>
                                    <?php endfor; ?>
                                    <span style="margin-left:4px; font-weight:600;">(<?= getRatingLabel($rev['overall_rating'] ?? '') ?>)</span>
                                </div>
                                <?php if (!empty($rev['reviewer_comments'])): ?>
                                <div style="font-size:0.82rem;"><strong>Manager's Comment:</strong> <?= htmlspecialchars($rev['reviewer_comments']) ?></div>
                                <?php endif; ?>
                                <?php if ($rev['overall_score']): ?>
                                <div style="font-size:0.82rem; margin-top:4px;"><strong>Final Score:</strong> <span style="color:<?= getScoreColor($rev['overall_score']) ?>; font-weight:700;"><?= number_format($rev['overall_score'], 1) ?>%</span></div>
                                <?php endif; ?>
                            </div>
                            <form method="POST" action="">
                                <input type="hidden" name="action" value="acknowledge_review">
                                <input type="hidden" name="review_id" value="<?= htmlspecialchars($rev['id']) ?>">
                                <?= csrfTokenField() ?>
                                <div class="form-group">
                                    <label style="font-size:0.82rem; font-weight:600;">Acknowledgment Comment (optional)</label>
                                    <textarea name="ack_comment" rows="2" placeholder="Any feedback or response..." style="font-size:0.82rem;"></textarea>
                                </div>
                                <button type="submit" class="btn-submit" style="background:var(--info);"><i class="fas fa-check-double"></i> Acknowledge Review</button>
                            </form>

                            <?php elseif ($rev['status'] === 'acknowledged'): ?>
                            <?php
                                $ratingStarsAck = ['unsatisfactory'=>1,'needs_improvement'=>2,'meets_expectations'=>3,'exceeds_expectations'=>4,'outstanding'=>5];
                                $ackStars = $ratingStarsAck[$rev['overall_rating'] ?? ''] ?? 0;
                            ?>
                            <div style="padding:1rem; background:var(--gray-50); border-radius:8px;">
                                <div style="font-size:0.82rem; margin-bottom:0.5rem;"><strong>Overall Rating:</strong>
                                    <?php for ($i = 1; $i <= 5; $i++): ?>
                                    <i class="fas fa-star" style="color:<?= $i <= $ackStars ? '#f59e0b' : 'var(--gray-200)' ?>; font-size:0.85rem;"></i>
                                    <?php endfor; ?>
                                    <span style="margin-left:4px; font-weight:600;">(<?= getRatingLabel($rev['overall_rating'] ?? '') ?>)</span>
                                </div>
                                <?php if ($rev['overall_score']): ?>
                                <div style="font-size:0.82rem;"><strong>Final Score:</strong> <span style="color:<?= getScoreColor($rev['overall_score']) ?>; font-weight:700;"><?= number_format($rev['overall_score'], 1) ?>%</span></div>
                                <?php endif; ?>
                                <?php if (!empty($rev['staff_comments'])): ?>
                                <div style="font-size:0.82rem; margin-top:4px;"><strong>Your Comment:</strong> <?= htmlspecialchars($rev['staff_comments']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($rev['reviewer_comments'])): ?>
                                <div style="font-size:0.82rem; margin-top:4px;"><strong>Manager's Comment:</strong> <?= htmlspecialchars($rev['reviewer_comments']) ?></div>
                                <?php endif; ?>
                                <div style="font-size:0.75rem; color:var(--gray-400); margin-top:8px;"><i class="fas fa-check-double"></i> Acknowledged on <?= date('M j, Y', strtotime($rev['acknowledged_at'] ?? 'now')) ?></div>
                            </div>
                            <?php else: ?>
                            <div style="font-size:0.82rem; color:var(--gray-500); padding:1rem; text-align:center;">
                                <i class="fas fa-hourglass-half" style="color:var(--info);"></i> Your review is being processed by your manager.
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php endif; ?>

                    <?php if (!empty($myPipPlans)): ?>
                    <div style="margin-top:1.5rem;">
                        <h4 style="font-size:0.9rem; color:var(--danger); margin-bottom:0.75rem;"><i class="fas fa-exclamation-triangle"></i> Performance Improvement Plans</h4>
                        <?php foreach ($myPipPlans as $pip): ?>
                        <div class="card" style="border-left:4px solid var(--danger); margin-bottom:0.75rem;">
                            <div class="card-body">
                                <div style="font-size:0.85rem; font-weight:600; margin-bottom:4px;">PIP: <?= htmlspecialchars($pip['reason'] ?? '') ?></div>
                                <div style="font-size:0.78rem; color:var(--gray-500);"><?= date('M j', strtotime($pip['start_date'] ?? 'now')) ?> - <?= date('M j, Y', strtotime($pip['end_date'] ?? 'now')) ?></div>
                                <?php if (!empty($pip['objectives'])): ?>
                                <?php $pipObj = json_decode($pip['objectives'], true); ?>
                                <div style="font-size:0.8rem; margin-top:8px;"><strong>Objectives:</strong><br><?= is_array($pipObj) ? nl2br(htmlspecialchars(implode("\n", $pipObj))) : nl2br(htmlspecialchars($pip['objectives'])) ?></div>
                                <?php endif; ?>
                                <div style="font-size:0.7rem; color:var(--gray-400); margin-top:8px;">Status: <strong><?= ucfirst($pip['status'] ?? 'active') ?></strong></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ===== My Goals ===== -->
        <div class="page-section" id="page-my-goals">
            <div class="card" style="margin-bottom:1.5rem;">
                <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
                    <h3><i class="fas fa-bullseye" style="color:var(--accent)"></i> My Goals</h3>
                    <button class="btn-submit" onclick="document.getElementById('goalFormCard').style.display = document.getElementById('goalFormCard').style.display === 'none' ? 'block' : 'none';" style="font-size:0.8rem; padding:6px 14px;">
                        <i class="fas fa-plus"></i> New Goal
                    </button>
                </div>
                <div class="card-body">
                    <!-- New Goal Form (hidden by default) -->
                    <div id="goalFormCard" style="display:none; margin-bottom:1.5rem; padding:1.25rem; background:var(--gray-50); border-radius:10px; border:1px dashed var(--gray-200);">
                        <h4 style="font-size:0.88rem; margin-bottom:1rem; color:var(--primary);"><i class="fas fa-plus-circle"></i> Add New Goal</h4>
                        <form method="POST" action="">
                            <input type="hidden" name="action" value="save_goal">
                            <input type="hidden" name="goal_id" value="">
                            <?= csrfTokenField() ?>
                            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(250px, 1fr)); gap:1rem;">
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600;">Goal Title *</label>
                                    <input type="text" name="goal_title" required placeholder="E.g. Complete leadership training">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600;">Category</label>
                                    <select name="goal_category">
                                        <option value="performance">Performance</option>
                                        <option value="development">Development</option>
                                        <option value="project">Project</option>
                                        <option value="personal">Personal Growth</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600;">Target Date</label>
                                    <input type="date" name="goal_target_date">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.78rem; font-weight:600;">Status</label>
                                    <select name="goal_status">
                                        <option value="not_started">Not Started</option>
                                        <option value="in_progress">In Progress</option>
                                        <option value="completed">Completed</option>
                                    </select>
                                </div>
                            </div>
                            <div class="form-group">
                                <label style="font-size:0.78rem; font-weight:600;">Description</label>
                                <textarea name="goal_description" rows="2" placeholder="Describe the goal, milestones, and how you'll measure success..."></textarea>
                            </div>
                            <div class="form-group">
                                <label style="font-size:0.78rem; font-weight:600;">Progress (%)</label>
                                <input type="range" name="goal_progress" min="0" max="100" value="0" oninput="this.nextElementSibling.textContent = this.value + '%'" style="width:200px;">
                                <span style="font-size:0.82rem; font-weight:600;">0%</span>
                            </div>
                            <div style="display:flex; gap:0.5rem;">
                                <button type="submit" class="btn-submit"><i class="fas fa-save"></i> Save Goal</button>
                                <button type="button" class="btn-submit" style="background:var(--gray-500);" onclick="document.getElementById('goalFormCard').style.display='none';"><i class="fas fa-times"></i> Cancel</button>
                            </div>
                        </form>
                    </div>

                    <?php if (empty($myGoals)): ?>
                    <div style="text-align:center; padding:3rem 1rem; color:var(--gray-500);">
                        <i class="fas fa-bullseye" style="font-size:2.5rem; opacity:0.2; margin-bottom:1rem; display:block;"></i>
                        <p>No goals set yet. Click "New Goal" to add your first goal.</p>
                    </div>
                    <?php else: ?>
                    <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(320px, 1fr)); gap:1rem;">
                        <?php
                        $goalStatusColors = ['not_started' => 'var(--gray-400)', 'in_progress' => 'var(--info)', 'completed' => 'var(--success)'];
                        $goalStatusLabels = ['not_started' => 'Not Started', 'in_progress' => 'In Progress', 'completed' => 'Completed'];
                        $goalCategoryIcons = ['performance' => 'chart-line', 'development' => 'graduation-cap', 'project' => 'briefcase', 'personal' => 'user'];
                        ?>
                        <?php foreach ($myGoals as $goal): ?>
                        <div class="card" style="border-top:3px solid <?= $goalStatusColors[$goal['status'] ?? 'not_started'] ?>;">
                            <div class="card-body" style="padding:1rem;">
                                <div style="display:flex; justify-content:space-between; align-items:start; margin-bottom:8px;">
                                    <div>
                                        <div style="font-size:0.6rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-400); font-weight:700; margin-bottom:2px;">
                                            <i class="fas fa-<?= $goalCategoryIcons[$goal['category'] ?? 'professional'] ?? 'briefcase' ?>"></i>
                                            <?= ucfirst($goal['category'] ?? 'Professional') ?>
                                        </div>
                                        <h4 style="font-size:0.9rem;"><?= htmlspecialchars($goal['title'] ?? '') ?></h4>
                                    </div>
                                    <form method="POST" action="" style="margin:0;" onsubmit="return confirm('Delete this goal?');">
                                        <input type="hidden" name="action" value="delete_goal">
                                        <input type="hidden" name="goal_id" value="<?= htmlspecialchars($goal['id']) ?>">
                                        <?= csrfTokenField() ?>
                                        <button type="submit" style="background:none; border:none; color:var(--gray-400); cursor:pointer; font-size:0.75rem;" title="Delete"><i class="fas fa-trash"></i></button>
                                    </form>
                                </div>
                                <?php if (!empty($goal['description'])): ?>
                                <p style="font-size:0.78rem; color:var(--gray-600); margin-bottom:8px; line-height:1.5;"><?= htmlspecialchars(mb_substr($goal['description'], 0, 120)) ?><?= mb_strlen($goal['description'] ?? '') > 120 ? '...' : '' ?></p>
                                <?php endif; ?>
                                <!-- Progress bar -->
                                <div style="margin-bottom:8px;">
                                    <div style="display:flex; justify-content:space-between; font-size:0.72rem; color:var(--gray-500); margin-bottom:4px;">
                                        <span>Progress</span>
                                        <span style="font-weight:700;"><?= intval($goal['progress'] ?? 0) ?>%</span>
                                    </div>
                                    <div style="height:6px; background:var(--gray-200); border-radius:3px; overflow:hidden;">
                                        <div style="width:<?= intval($goal['progress'] ?? 0) ?>%; height:100%; background:<?= $goalStatusColors[$goal['status'] ?? 'not_started'] ?>; border-radius:3px; transition:width 0.3s;"></div>
                                    </div>
                                </div>
                                <div style="display:flex; justify-content:space-between; align-items:center; font-size:0.72rem; color:var(--gray-400);">
                                    <span style="padding:2px 8px; border-radius:8px; background:<?= $goalStatusColors[$goal['status'] ?? 'not_started'] ?>15; color:<?= $goalStatusColors[$goal['status'] ?? 'not_started'] ?>; font-weight:600;">
                                        <?= $goalStatusLabels[$goal['status'] ?? 'not_started'] ?>
                                    </span>
                                    <?php if (!empty($goal['target_date'])): ?>
                                    <span><i class="fas fa-calendar"></i> <?= date('M j, Y', strtotime($goal['target_date'])) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ===== Team Performance Reviews (Managers) ===== -->
        <div class="page-section" id="page-performance-reviews">
            <?php if ($isManager || $isAdmin || $staff['role'] === 'supervisor'): ?>
            <!-- Performance Summary Cards -->
            <?php if ($performanceSummary): ?>
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:1rem; margin-bottom:1.5rem;">
                <div class="stat-card">
                    <div class="stat-number" style="color:var(--primary);"><?= $performanceSummary['total_reviews'] ?? 0 ?></div>
                    <div class="stat-label">Total Reviews</div>
                </div>
                <div class="stat-card">
                    <div class="stat-number" style="color:var(--warning);"><?= $performanceSummary['pending'] ?? 0 ?></div>
                    <div class="stat-label">Pending</div>
                </div>
                <div class="stat-card">
                    <div class="stat-number" style="color:var(--success);"><?= $performanceSummary['completed'] ?? 0 ?></div>
                    <div class="stat-label">Completed</div>
                </div>
                <div class="stat-card">
                    <div class="stat-number" style="color:var(--info);"><?= number_format($performanceSummary['avg_score'] ?? 0, 1) ?>%</div>
                    <div class="stat-label">Avg Score</div>
                </div>
            </div>
            <?php endif; ?>

            <div class="card" style="margin-bottom:1.5rem;">
                <div class="card-header">
                    <h3><i class="fas fa-user-check" style="color:var(--primary)"></i> Reviews to Complete</h3>
                </div>
                <div class="card-body">
                    <?php if (empty($reviewsToManage)): ?>
                    <div style="text-align:center; padding:2rem; color:var(--gray-500); font-size:0.85rem;">
                        <i class="fas fa-check-circle" style="font-size:2rem; opacity:0.2; display:block; margin-bottom:0.75rem;"></i>
                        No reviews to complete at this time.
                    </div>
                    <?php else: ?>
                    <?php foreach ($reviewsToManage as $mrev): ?>
                    <?php
                        $reviewedStaff = findStaffById($mrev['staff_id']);
                        $mCycle = findReviewCycleById($mrev['cycle_id'] ?? '');
                        $mKpis = getReviewKpis($mrev['id']);
                    ?>
                    <div class="card" style="margin-bottom:1rem; border-left:4px solid var(--info);">
                        <div class="card-body">
                            <div style="display:flex; justify-content:space-between; align-items:start; flex-wrap:wrap; gap:0.75rem; margin-bottom:1rem;">
                                <div>
                                    <h4 style="font-size:0.92rem;"><?= htmlspecialchars($reviewedStaff['full_name'] ?? 'Unknown Staff') ?></h4>
                                    <div style="font-size:0.75rem; color:var(--gray-500);">
                                        <?= htmlspecialchars($reviewedStaff['position'] ?? $reviewedStaff['role'] ?? '') ?> &bull;
                                        <?= htmlspecialchars($mCycle['name'] ?? 'Review') ?>
                                    </div>
                                </div>
                                <span style="font-size:0.72rem; padding:3px 10px; border-radius:10px; background:var(--info); color:white; font-weight:600;">
                                    Manager Review
                                </span>
                            </div>

                            <?php if (!empty($mrev['staff_comments'])): ?>
                            <div style="padding:10px 14px; background:var(--gray-50); border-radius:8px; margin-bottom:1rem; font-size:0.82rem;">
                                <strong><i class="fas fa-user"></i> Staff Self-Assessment:</strong><br>
                                <?= htmlspecialchars($mrev['staff_comments']) ?>
                            </div>
                            <?php endif; ?>

                            <form method="POST" action="">
                                <input type="hidden" name="action" value="submit_manager_review">
                                <input type="hidden" name="review_id" value="<?= htmlspecialchars($mrev['id']) ?>">
                                <?= csrfTokenField() ?>
                                <h5 style="font-size:0.82rem; color:var(--gray-700); margin-bottom:0.75rem;"><i class="fas fa-star"></i> KPI Ratings</h5>
                                <?php foreach ($mKpis as $mk): ?>
                                <div style="padding:10px; background:var(--gray-50); border-radius:8px; margin-bottom:8px;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                                        <div>
                                            <div style="font-weight:600; font-size:0.82rem;"><?= htmlspecialchars($mk['kpi_name']) ?> <span style="color:var(--gray-400); font-weight:400;">(<?= $mk['weight'] ?>%)</span></div>
                                            <?php if ($mk['self_score']): ?>
                                            <div style="font-size:0.72rem; color:var(--gray-400);">Staff self-score: <?= $mk['self_score'] ?>/5</div>
                                            <?php endif; ?>
                                        </div>
                                        <select name="mgr_kpi_score[<?= htmlspecialchars($mk['id']) ?>]" style="width:auto; min-width:100px; font-size:0.82rem;" required>
                                            <option value="">Rate</option>
                                            <option value="1">1 - Unsatisfactory</option>
                                            <option value="2">2 - Needs Improvement</option>
                                            <option value="3">3 - Meets Expectations</option>
                                            <option value="4">4 - Exceeds Expectations</option>
                                            <option value="5">5 - Outstanding</option>
                                        </select>
                                    </div>
                                    <input type="text" name="mgr_kpi_comment[<?= htmlspecialchars($mk['id']) ?>]" placeholder="Manager comment (optional)" style="margin-top:6px; font-size:0.8rem;">
                                </div>
                                <?php endforeach; ?>

                                <div class="form-group" style="margin-top:1rem;">
                                    <label style="font-size:0.82rem; font-weight:600;">Manager Comments</label>
                                    <textarea name="manager_comment" rows="3" placeholder="Provide constructive feedback, areas of improvement, and commendations..." style="font-size:0.82rem;"></textarea>
                                </div>
                                <button type="submit" class="btn-submit"><i class="fas fa-check-circle"></i> Submit Manager Review</button>
                            </form>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Active PIPs -->
            <?php if (!empty($activePipPlans)): ?>
            <div class="card" style="margin-bottom:1.5rem;">
                <div class="card-header">
                    <h3><i class="fas fa-exclamation-triangle" style="color:var(--danger)"></i> Active Performance Improvement Plans</h3>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr><th>Staff</th><th>Reason</th><th>Period</th><th>Status</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($activePipPlans as $pip):
                                    $pipStaff = findStaffById($pip['staff_id']);
                                ?>
                                <tr>
                                    <td style="font-weight:600;"><?= htmlspecialchars($pipStaff['full_name'] ?? 'Unknown') ?></td>
                                    <td style="font-size:0.82rem;"><?= htmlspecialchars(mb_substr($pip['reason'] ?? '', 0, 60)) ?></td>
                                    <td style="font-size:0.82rem;"><?= date('M j', strtotime($pip['start_date'] ?? 'now')) ?> - <?= date('M j', strtotime($pip['end_date'] ?? 'now')) ?></td>
                                    <td><span style="font-size:0.72rem; padding:2px 8px; border-radius:8px; background:var(--danger); color:white; font-weight:600;"><?= ucfirst($pip['status'] ?? 'active') ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Create PIP -->
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-file-medical" style="color:var(--accent)"></i> Create Performance Improvement Plan</h3>
                </div>
                <div class="card-body">
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="create_pip">
                        <?= csrfTokenField() ?>
                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(250px, 1fr)); gap:1rem;">
                            <div class="form-group">
                                <label style="font-size:0.78rem; font-weight:600;">Staff Member *</label>
                                <select name="pip_staff_id" required>
                                    <option value="">Select staff member</option>
                                    <?php foreach ($allStaff as $s): ?>
                                    <option value="<?= htmlspecialchars($s['id']) ?>"><?= htmlspecialchars($s['full_name']) ?> — <?= htmlspecialchars($s['position'] ?? $s['role']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label style="font-size:0.78rem; font-weight:600;">Reason *</label>
                                <input type="text" name="pip_reason" required placeholder="Primary reason for PIP">
                            </div>
                            <div class="form-group">
                                <label style="font-size:0.78rem; font-weight:600;">Start Date</label>
                                <input type="date" name="pip_start_date" value="<?= date('Y-m-d') ?>">
                            </div>
                            <div class="form-group">
                                <label style="font-size:0.78rem; font-weight:600;">End Date</label>
                                <input type="date" name="pip_end_date" value="<?= date('Y-m-d', strtotime('+90 days')) ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label style="font-size:0.78rem; font-weight:600;">Objectives & Success Criteria</label>
                            <textarea name="pip_objectives" rows="3" placeholder="List specific, measurable objectives the staff member needs to achieve..."></textarea>
                        </div>
                        <button type="submit" class="btn-submit" style="background:var(--accent);"><i class="fas fa-file-medical"></i> Create PIP</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- ===== Review Cycles (Management) ===== -->
        <div class="page-section" id="page-review-cycles">
            <?php if ($isManager || $isAdmin): ?>
            <div class="card" style="margin-bottom:1.5rem;">
                <div class="card-header">
                    <h3><i class="fas fa-plus-circle" style="color:var(--primary)"></i> Create Review Cycle</h3>
                </div>
                <div class="card-body">
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="create_review_cycle">
                        <?= csrfTokenField() ?>
                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:1rem;">
                            <div class="form-group">
                                <label style="font-size:0.78rem; font-weight:600;">Cycle Name *</label>
                                <input type="text" name="cycle_name" required placeholder="E.g. Q1 2026 Review">
                            </div>
                            <div class="form-group">
                                <label style="font-size:0.78rem; font-weight:600;">Type</label>
                                <select name="cycle_type">
                                    <option value="annual">Annual</option>
                                    <option value="semi_annual">Semi-Annual</option>
                                    <option value="quarterly">Quarterly</option>
                                    <option value="probation">Probation</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label style="font-size:0.78rem; font-weight:600;">Period Start *</label>
                                <input type="date" name="cycle_start" required>
                            </div>
                            <div class="form-group">
                                <label style="font-size:0.78rem; font-weight:600;">Period End *</label>
                                <input type="date" name="cycle_end" required>
                            </div>
                        </div>
                        <button type="submit" class="btn-submit"><i class="fas fa-save"></i> Create Cycle</button>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-rotate" style="color:var(--info)"></i> Review Cycles</h3>
                </div>
                <div class="card-body">
                    <?php if (empty($reviewCycles)): ?>
                    <div style="text-align:center; padding:2rem; color:var(--gray-500); font-size:0.85rem;">
                        <i class="fas fa-rotate" style="font-size:2rem; opacity:0.2; display:block; margin-bottom:0.75rem;"></i>
                        No review cycles created yet.
                    </div>
                    <?php else: ?>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr><th>Cycle</th><th>Type</th><th>Period</th><th>Status</th><th>Actions</th></tr>
                            </thead>
                            <tbody>
                                <?php
                                $cycleStatusColors = ['draft' => 'var(--gray-400)', 'active' => 'var(--success)', 'closed' => 'var(--gray-500)'];
                                foreach ($reviewCycles as $rc):
                                ?>
                                <tr>
                                    <td style="font-weight:600;"><?= htmlspecialchars($rc['name']) ?></td>
                                    <td style="font-size:0.82rem;"><?= ucfirst(str_replace('_', '-', $rc['cycle_type'] ?? '')) ?></td>
                                    <td style="font-size:0.82rem;"><?= date('M j', strtotime($rc['start_date'])) ?> - <?= date('M j, Y', strtotime($rc['end_date'])) ?></td>
                                    <td>
                                        <span style="font-size:0.72rem; padding:2px 8px; border-radius:8px; background:<?= $cycleStatusColors[$rc['status'] ?? 'draft'] ?>15; color:<?= $cycleStatusColors[$rc['status'] ?? 'draft'] ?>; font-weight:600;">
                                            <?= ucfirst($rc['status'] ?? 'draft') ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if (($rc['status'] ?? 'draft') === 'draft' || ($rc['status'] ?? 'draft') === 'active'): ?>
                                        <form method="POST" action="" style="display:inline;" onsubmit="return confirm('This will create reviews for all active staff. Continue?');">
                                            <input type="hidden" name="action" value="initiate_reviews">
                                            <input type="hidden" name="cycle_id" value="<?= htmlspecialchars($rc['id']) ?>">
                                            <?= csrfTokenField() ?>
                                            <button type="submit" class="btn-submit" style="font-size:0.75rem; padding:4px 10px; background:var(--info);"><i class="fas fa-play"></i> Initiate Reviews</button>
                                        </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- ================================================================= -->
        <!-- ===== COLLECTIONS / PORTFOLIO MANAGEMENT PAGES ===== -->
        <!-- ================================================================= -->

        <?php if ($showCollections && $isPortfolio): ?>
        <!-- ===== Monthly Collection Report ===== -->
        <div class="page-section" id="page-monthly-collection">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-money-bill-wave" style="color:var(--accent)"></i> Monthly Collection Report</h3>
                    <span style="font-size:0.8rem; color:var(--gray-500)"><i class="fas fa-calendar-alt"></i> <?= date('F Y') ?></span>
                </div>
                <div class="card-body">
                    <?php if ($thisMonthCollection): ?>
                    <div class="alert alert-info"><i class="fas fa-info-circle"></i> You have already submitted a report for <strong><?= date('F Y') ?></strong>. Submitting again will update it.</div>
                    <?php endif; ?>

                    <?php $existingEntries = $thisMonthCollection ? getCollectionEntries($thisMonthCollection['id']) : []; ?>

                    <form method="POST" action="" id="collectionForm" onsubmit="return prepareCollectionSubmit()">
                        <input type="hidden" name="action" value="submit_collection_report">
                        <input type="hidden" name="coll_total_due" id="calc_total_due" value="0">
                        <input type="hidden" name="coll_total_collected" id="calc_total_collected" value="0">
                        <input type="hidden" name="coll_total_overdue" id="calc_total_overdue" value="0">
                        <input type="hidden" name="coll_clients_contacted" id="calc_clients_contacted" value="0">
                        <input type="hidden" name="coll_clients_paid" id="calc_clients_paid" value="0">
                        <input type="hidden" name="coll_clients_promised" id="calc_clients_promised" value="0">
                        <input type="hidden" name="coll_clients_defaulted" id="calc_clients_defaulted" value="0">
                        <input type="hidden" name="coll_entry_count" id="coll_entry_count" value="0">
                        <?= csrfTokenField() ?>

                        <!-- Month Selector -->
                        <div style="background:var(--gray-50); border-radius:10px; padding:1rem 1.25rem; margin-bottom:1.25rem; border:1px solid var(--gray-100); display:flex; align-items:center; gap:1rem; flex-wrap:wrap;">
                            <label style="font-size:0.82rem; font-weight:700; color:var(--primary); white-space:nowrap;"><i class="fas fa-calendar-alt"></i> Reporting Month</label>
                            <input type="month" name="coll_report_month" id="coll_report_month"
                                value="<?= $thisMonthCollection ? $thisMonthCollection['report_month'] : date('Y-m') ?>"
                                max="<?= date('Y-m') ?>"
                                style="border:1.5px solid var(--gray-200); border-radius:8px; padding:7px 12px; font-family:inherit; font-size:0.85rem; color:var(--gray-700);">
                            <span style="font-size:0.78rem; color:var(--gray-400);"><i class="fas fa-info-circle"></i> One report per month. Resubmitting will update the existing report.</span>
                        </div>

                        <!-- Compact Performance Strip -->
                        <div style="background:linear-gradient(135deg, #0f172a, #1e3a5f); border-radius:12px; padding:14px 18px; margin-bottom:1.25rem; color:white; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px;">
                            <div style="display:flex; align-items:center; gap:18px; flex-wrap:wrap;">
                                <div style="text-align:center; min-width:75px;">
                                    <div style="font-size:0.6rem; text-transform:uppercase; letter-spacing:0.8px; opacity:0.6; margin-bottom:2px;">Arrears</div>
                                    <div id="live-total-due" style="font-size:1rem; font-weight:800;">0</div>
                                </div>
                                <div style="width:1px; height:28px; background:rgba(255,255,255,0.15);"></div>
                                <div style="text-align:center; min-width:75px;">
                                    <div style="font-size:0.6rem; text-transform:uppercase; letter-spacing:0.8px; opacity:0.6; margin-bottom:2px;">Collected</div>
                                    <div id="live-total-collected" style="font-size:1rem; font-weight:800; color:#34d399;">0</div>
                                </div>
                                <div style="width:1px; height:28px; background:rgba(255,255,255,0.15);"></div>
                                <div style="text-align:center; min-width:75px;">
                                    <div style="font-size:0.6rem; text-transform:uppercase; letter-spacing:0.8px; opacity:0.6; margin-bottom:2px;">Balance</div>
                                    <div id="live-total-overdue" style="font-size:1rem; font-weight:800; color:#fb923c;">0</div>
                                </div>
                                <div style="width:1px; height:28px; background:rgba(255,255,255,0.15);"></div>
                                <div style="text-align:center; min-width:55px;">
                                    <div style="font-size:0.6rem; text-transform:uppercase; letter-spacing:0.8px; opacity:0.6; margin-bottom:2px;">Rate</div>
                                    <div id="live-rate" style="font-size:1rem; font-weight:800;">0%</div>
                                </div>
                            </div>
                            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                                <span style="background:rgba(255,255,255,0.1); padding:4px 10px; border-radius:20px; font-size:0.72rem; display:flex; align-items:center; gap:4px;">
                                    <i class="fas fa-users" style="font-size:0.6rem;"></i> <span id="live-clients-total">0</span>
                                </span>
                                <span style="background:rgba(16,185,129,0.25); padding:4px 10px; border-radius:20px; font-size:0.72rem; display:flex; align-items:center; gap:4px;">
                                    <i class="fas fa-check" style="font-size:0.6rem;"></i> <span id="live-clients-paid">0</span>
                                </span>
                                <span style="background:rgba(251,191,36,0.25); padding:4px 10px; border-radius:20px; font-size:0.72rem; display:flex; align-items:center; gap:4px;">
                                    <i class="fas fa-handshake" style="font-size:0.6rem;"></i> <span id="live-clients-promised">0</span>
                                </span>
                                <span style="background:rgba(239,68,68,0.25); padding:4px 10px; border-radius:20px; font-size:0.72rem; display:flex; align-items:center; gap:4px;">
                                    <i class="fas fa-ban" style="font-size:0.6rem;"></i> <span id="live-clients-defaulted">0</span>
                                </span>
                            </div>
                        </div>

                        <!-- Activity Log Header -->
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:12px; flex-wrap:wrap; gap:8px;">
                            <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); display:flex; align-items:center; gap:8px; margin:0;">
                                <i class="fas fa-clipboard-list"></i> Monthly Collection Activity Log
                                <span id="client-count-badge" style="background:var(--primary); color:white; font-size:0.68rem; padding:2px 8px; border-radius:10px; font-weight:600;">0</span>
                            </h4>
                            <div style="display:flex; gap:8px; align-items:center;">
                                <input type="file" id="excelFileInput" accept=".xlsx,.xls,.csv" onchange="importExcelFile(this)" style="display:none;">
                                <button type="button" onclick="document.getElementById('excelFileInput').click()" style="background:white; color:var(--primary); border:1.5px solid var(--primary); padding:7px 14px; border-radius:8px; font-size:0.78rem; font-weight:600; cursor:pointer; font-family:inherit; display:flex; align-items:center; gap:5px; transition:all 0.2s;" onmouseover="this.style.background='var(--primary)';this.style.color='white'" onmouseout="this.style.background='white';this.style.color='var(--primary)'">
                                    <i class="fas fa-file-excel"></i> Import Excel
                                </button>
                                <button type="button" onclick="addRow()" style="background:var(--primary); color:white; border:none; padding:7px 16px; border-radius:8px; font-size:0.8rem; font-weight:600; cursor:pointer; font-family:inherit; display:flex; align-items:center; gap:5px; box-shadow:0 2px 8px rgba(10,61,140,0.2);">
                                    <i class="fas fa-plus"></i> Add Client
                                </button>
                            </div>
                        </div>

                        <!-- Scrollable Activity Table -->
                        <div id="collection-table-wrap" style="border:1px solid var(--gray-200); border-radius:10px; overflow-x:auto; margin-bottom:1.25rem; background:white;">
                            <table id="collectionTable" style="width:100%; min-width:960px; border-collapse:collapse; font-size:0.78rem;">
                                <thead>
                                    <tr style="background:#f1f5f9; border-bottom:2px solid var(--gray-200);">
                                        <th style="padding:10px 8px; text-align:left; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; width:28px;">#</th>
                                        <th style="padding:10px 8px; text-align:left; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; min-width:140px;">Client Name</th>
                                        <th style="padding:10px 8px; text-align:left; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; min-width:100px;">Loan A/C</th>
                                        <th style="padding:10px 8px; text-align:left; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; min-width:110px;">Product</th>
                                        <th style="padding:10px 8px; text-align:right; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; min-width:95px;">Arrears (KES)</th>
                                        <th style="padding:10px 8px; text-align:right; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; min-width:95px;">Collected (KES)</th>
                                        <th style="padding:10px 8px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; min-width:90px;">Pay Method</th>
                                        <th style="padding:10px 8px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; min-width:80px;">Contact</th>
                                        <th style="padding:10px 8px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; min-width:100px;">Disposition</th>
                                        <th style="padding:10px 8px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; min-width:88px;">PTP Date</th>
                                        <th style="padding:10px 8px; text-align:right; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; min-width:85px;">PTP Amt</th>
                                        <th style="padding:10px 8px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; min-width:88px;">Follow-up</th>
                                        <th style="padding:10px 8px; text-align:left; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.5px; white-space:nowrap; min-width:140px;">Remarks</th>
                                        <th style="padding:10px 4px; width:28px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="collectionBody">
                                </tbody>
                                <tfoot>
                                    <tr style="background:#f1f5f9; border-top:2px solid var(--gray-200);">
                                        <td colspan="4" style="padding:10px 8px; font-weight:800; font-size:0.8rem; color:var(--primary);">TOTALS</td>
                                        <td id="foot-arrears" style="padding:10px 8px; text-align:right; font-weight:800; font-size:0.8rem; color:var(--primary);">0</td>
                                        <td id="foot-collected" style="padding:10px 8px; text-align:right; font-weight:800; font-size:0.8rem; color:#059669;">0</td>
                                        <td colspan="8"></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>

                        <!-- Empty State (shown when no rows) -->
                        <div id="no-clients-msg" style="text-align:center; padding:2.5rem 1rem; color:var(--gray-400);">
                            <i class="fas fa-clipboard-list" style="font-size:2.5rem; margin-bottom:0.75rem; display:block; opacity:0.3;"></i>
                            <p style="font-size:0.9rem; font-weight:600; margin-bottom:0.25rem; color:var(--gray-500);">No collection activity logged</p>
                            <p style="font-size:0.8rem; margin-bottom:1rem; color:var(--gray-400);">Add all clients you worked with this month — calls, visits, walk-ins</p>
                            <button type="button" onclick="addRow()" style="background:var(--primary); color:white; border:none; padding:10px 24px; border-radius:8px; font-size:0.85rem; font-weight:600; cursor:pointer; font-family:inherit;">
                                <i class="fas fa-plus"></i> Log First Client
                            </button>
                        </div>

                        <!-- Challenges / Notes -->
                        <div style="background:var(--gray-50); border-radius:10px; padding:1rem 1.25rem; margin-bottom:1.25rem; border:1px solid var(--gray-100);">
                            <label style="display:block; font-size:0.78rem; font-weight:700; color:var(--primary); margin-bottom:6px;">
                                <i class="fas fa-comment-dots"></i> Monthly Summary / Challenges / Notes
                            </label>
                            <textarea name="coll_notes" rows="2" placeholder="Summary of the month, challenges faced, escalations needed, targets vs actual..." style="width:100%; border:1px solid var(--gray-200); border-radius:8px; padding:8px 10px; font-family:inherit; font-size:0.82rem; resize:vertical;"><?= htmlspecialchars($thisMonthCollection['notes'] ?? '') ?></textarea>
                        </div>

                        <button type="submit" id="submit-collection-btn" class="btn-submit" style="width:100%; padding:13px; font-size:0.9rem; border-radius:10px; display:flex; align-items:center; justify-content:center; gap:8px;">
                            <i class="fas fa-paper-plane"></i> <?= $thisMonthCollection ? 'Update Monthly Report' : 'Submit Monthly Report' ?>
                            <span id="submit-client-count" style="background:rgba(255,255,255,0.25); padding:2px 10px; border-radius:12px; font-size:0.75rem; margin-left:4px;">0 clients</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- ===== Collection Report History ===== -->
        <div class="page-section" id="page-collection-history">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-clock-rotate-left" style="color:var(--primary)"></i> My Collection Reports</h3>
                    <span style="font-size:0.8rem; color:var(--gray-500);"><?= count($myCollectionReports) ?> reports submitted</span>
                </div>
                <div class="card-body">
                    <?php if (empty($myCollectionReports)): ?>
                    <div class="alert alert-info"><i class="fas fa-info-circle"></i> No collection reports submitted yet.</div>
                    <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Month</th>
                                    <th>Total Due</th>
                                    <th>Collected</th>
                                    <th>Overdue</th>
                                    <th>Rate</th>
                                    <th>Contacted</th>
                                    <th>Paid</th>
                                    <th>Promised</th>
                                    <th>Defaulted</th>
                                    <th>Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($myCollectionReports as $cr): ?>
                                <tr>
                                    <td style="font-weight:600;"><?= date('F Y', strtotime($cr['report_month'] . '-01')) ?></td>
                                    <td>KES <?= number_format($cr['total_due'], 2) ?></td>
                                    <td style="color:var(--success); font-weight:600;">KES <?= number_format($cr['total_collected'], 2) ?></td>
                                    <td style="color:var(--danger);">KES <?= number_format($cr['total_overdue'], 2) ?></td>
                                    <td>
                                        <?php
                                        $rate = $cr['collection_rate'];
                                        $rateColor = $rate >= 80 ? 'var(--success)' : ($rate >= 50 ? 'var(--warning)' : 'var(--danger)');
                                        ?>
                                        <span style="font-weight:700; color:<?= $rateColor ?>;"><?= number_format($rate, 1) ?>%</span>
                                    </td>
                                    <td><?= $cr['clients_contacted'] ?></td>
                                    <td style="color:var(--success);"><?= $cr['clients_paid'] ?></td>
                                    <td style="color:var(--warning);"><?= $cr['clients_promised'] ?></td>
                                    <td style="color:var(--danger);"><?= $cr['clients_defaulted'] ?></td>
                                    <td>
                                        <button type="button" class="btn-submit" style="font-size:0.72rem; padding:4px 10px; background:var(--info);" onclick="viewCollectionReport('<?= htmlspecialchars($cr['id']) ?>')">
                                            <i class="fas fa-eye"></i> View
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ===== Payment Reminders ===== -->
        <div class="page-section" id="page-payment-reminders">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-bell" style="color:var(--warning)"></i> Payment Reminders</h3>
                    <button type="button" class="btn-submit" style="font-size:0.8rem;" onclick="document.getElementById('addReminderForm').style.display = document.getElementById('addReminderForm').style.display === 'none' ? 'block' : 'none'">
                        <i class="fas fa-plus"></i> New Reminder
                    </button>
                </div>
                <div class="card-body">
                    <!-- Add Reminder Form (hidden by default) -->
                    <div id="addReminderForm" style="display:none; background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                        <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); margin-bottom:1rem;"><i class="fas fa-plus-circle"></i> Create Payment Reminder</h4>
                        <form method="POST" action="">
                            <input type="hidden" name="action" value="create_reminder">
                            <?= csrfTokenField() ?>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Client Name *</label>
                                    <input type="text" name="rem_client_name" required placeholder="Client full name">
                                </div>
                                <div class="form-group">
                                    <label>Loan Account</label>
                                    <input type="text" name="rem_loan_account" placeholder="Account number">
                                </div>
                                <div class="form-group">
                                    <label>Phone Number</label>
                                    <input type="tel" name="rem_phone" placeholder="07XX XXX XXX">
                                </div>
                                <div class="form-group">
                                    <label>Loan Type</label>
                                    <select name="rem_loan_type">
                                        <option value="">-- Select --</option>
                                        <?php foreach (ONEPAY_PRODUCTS as $pk => $pv): ?>
                                        <option value="<?= $pk ?>"><?= $pv ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label>Amount Due (KES) *</label>
                                    <input type="number" name="rem_amount_due" step="0.01" min="0" required placeholder="0.00">
                                </div>
                                <div class="form-group">
                                    <label>Payment Due Date *</label>
                                    <input type="date" name="rem_due_date" required>
                                </div>
                                <div class="form-group">
                                    <label>Reminder Date</label>
                                    <input type="date" name="rem_reminder_date" placeholder="Auto: 3 days before due">
                                </div>
                                <div class="form-group" style="grid-column: 1 / -1;">
                                    <label>Notes</label>
                                    <textarea name="rem_notes" rows="2" placeholder="Additional notes..." style="width:100%; border:1px solid var(--gray-200); border-radius:8px; padding:8px; font-family:inherit; font-size:0.85rem;"></textarea>
                                </div>
                            </div>
                            <button type="submit" class="btn-submit" style="margin-top:0.75rem;"><i class="fas fa-save"></i> Save Reminder</button>
                        </form>
                    </div>

                    <!-- Overdue Reminders -->
                    <?php if (!empty($overdueReminders)): ?>
                    <div style="margin-bottom:1.5rem;">
                        <h4 style="font-size:0.88rem; font-weight:700; color:var(--danger); margin-bottom:0.75rem; display:flex; align-items:center; gap:6px;">
                            <i class="fas fa-exclamation-triangle"></i> Overdue (<?= count($overdueReminders) ?>)
                        </h4>
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr style="background:var(--danger);">
                                        <th style="color:white;">Client</th>
                                        <th style="color:white;">Loan A/C</th>
                                        <th style="color:white;">Phone</th>
                                        <th style="color:white;">Amount Due</th>
                                        <th style="color:white;">Due Date</th>
                                        <th style="color:white;">Days Overdue</th>
                                        <th style="color:white;">Last Contact</th>
                                        <th style="color:white;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($overdueReminders as $or):
                                        $daysOverdue = (strtotime(date('Y-m-d')) - strtotime($or['due_date'])) / 86400;
                                    ?>
                                    <tr>
                                        <td style="font-weight:600;"><?= htmlspecialchars($or['client_name']) ?></td>
                                        <td style="font-size:0.82rem;"><?= htmlspecialchars($or['loan_account']) ?></td>
                                        <td style="font-size:0.82rem;"><?= htmlspecialchars($or['phone']) ?></td>
                                        <td style="font-weight:600;">KES <?= number_format($or['amount_due'], 2) ?></td>
                                        <td style="color:var(--danger); font-weight:600;"><?= date('d M Y', strtotime($or['due_date'])) ?></td>
                                        <td style="color:var(--danger); font-weight:700;"><?= intval($daysOverdue) ?> days</td>
                                        <td style="font-size:0.78rem;">
                                            <?= $or['last_contact_date'] ? date('d M', strtotime($or['last_contact_date'])) . ' — ' . htmlspecialchars($or['last_contact_outcome'] ?? '') : '<span style="color:var(--gray-500);">Never</span>' ?>
                                        </td>
                                        <td>
                                            <button type="button" class="btn-submit" style="font-size:0.72rem; padding:4px 8px; background:var(--info);" onclick="openReminderUpdate(<?= $or['id'] ?>, '<?= htmlspecialchars(addslashes($or['client_name'])) ?>')">
                                                <i class="fas fa-pen"></i> Update
                                            </button>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Upcoming Reminders -->
                    <?php if (!empty($upcomingReminders)): ?>
                    <div style="margin-bottom:1.5rem;">
                        <h4 style="font-size:0.88rem; font-weight:700; color:var(--warning); margin-bottom:0.75rem; display:flex; align-items:center; gap:6px;">
                            <i class="fas fa-clock"></i> Upcoming (Next 7 Days) — <?= count($upcomingReminders) ?>
                        </h4>
                        <div class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Client</th>
                                        <th>Loan A/C</th>
                                        <th>Phone</th>
                                        <th>Amount Due</th>
                                        <th>Due Date</th>
                                        <th>Days Until Due</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($upcomingReminders as $ur):
                                        $daysUntil = (strtotime($ur['due_date']) - strtotime(date('Y-m-d'))) / 86400;
                                    ?>
                                    <tr>
                                        <td style="font-weight:600;"><?= htmlspecialchars($ur['client_name']) ?></td>
                                        <td style="font-size:0.82rem;"><?= htmlspecialchars($ur['loan_account']) ?></td>
                                        <td style="font-size:0.82rem;"><?= htmlspecialchars($ur['phone']) ?></td>
                                        <td style="font-weight:600;">KES <?= number_format($ur['amount_due'], 2) ?></td>
                                        <td><?= date('d M Y', strtotime($ur['due_date'])) ?></td>
                                        <td>
                                            <span style="font-weight:600; color:<?= $daysUntil <= 2 ? 'var(--danger)' : 'var(--warning)' ?>;">
                                                <?= intval($daysUntil) ?> day<?= $daysUntil != 1 ? 's' : '' ?>
                                            </span>
                                        </td>
                                        <td>
                                            <button type="button" class="btn-submit" style="font-size:0.72rem; padding:4px 8px; background:var(--info);" onclick="openReminderUpdate(<?= $ur['id'] ?>, '<?= htmlspecialchars(addslashes($ur['client_name'])) ?>')">
                                                <i class="fas fa-pen"></i> Update
                                            </button>
                                            <form method="POST" action="" style="display:inline;">
                                                <input type="hidden" name="action" value="delete_reminder">
                                                <input type="hidden" name="reminder_id" value="<?= $ur['id'] ?>">
                                                <?= csrfTokenField() ?>
                                                <button type="submit" class="btn-submit" style="font-size:0.72rem; padding:4px 8px; background:var(--danger);" onclick="return confirm('Delete this reminder?')">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- All Reminders -->
                    <h4 style="font-size:0.88rem; font-weight:700; color:var(--primary); margin-bottom:0.75rem;"><i class="fas fa-list"></i> All Reminders (<?= count($allReminders) ?>)</h4>
                    <?php if (empty($allReminders)): ?>
                    <div class="alert alert-info"><i class="fas fa-info-circle"></i> No payment reminders yet. Click "New Reminder" to get started.</div>
                    <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Client</th>
                                    <th>Loan A/C</th>
                                    <th>Phone</th>
                                    <th>Type</th>
                                    <th>Amount</th>
                                    <th>Due</th>
                                    <th>Status</th>
                                    <th>Last Contact</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($allReminders as $rem):
                                    $remStatusColors = ['upcoming' => 'var(--info)', 'sent' => 'var(--warning)', 'acknowledged' => 'var(--success)', 'overdue' => 'var(--danger)', 'cleared' => 'var(--gray-500)'];
                                    $remSc = $remStatusColors[$rem['status']] ?? 'var(--gray-500)';
                                ?>
                                <tr>
                                    <td style="font-weight:600;"><?= htmlspecialchars($rem['client_name']) ?></td>
                                    <td style="font-size:0.82rem;"><?= htmlspecialchars($rem['loan_account']) ?></td>
                                    <td style="font-size:0.82rem;"><?= htmlspecialchars($rem['phone']) ?></td>
                                    <td style="font-size:0.82rem;"><?= ONEPAY_PRODUCTS[$rem['loan_type']] ?? ucfirst($rem['loan_type'] ?? '') ?></td>
                                    <td style="font-weight:600;">KES <?= number_format($rem['amount_due'], 2) ?></td>
                                    <td><?= date('d M Y', strtotime($rem['due_date'])) ?></td>
                                    <td>
                                        <span style="font-size:0.72rem; padding:2px 8px; border-radius:8px; background:<?= $remSc ?>15; color:<?= $remSc ?>; font-weight:600;">
                                            <?= ucfirst($rem['status']) ?>
                                        </span>
                                    </td>
                                    <td style="font-size:0.78rem;">
                                        <?= $rem['last_contact_date'] ? date('d M', strtotime($rem['last_contact_date'])) : '—' ?>
                                        <br><small style="color:var(--gray-500);"><?= htmlspecialchars($rem['last_contact_outcome'] ?? '') ?></small>
                                    </td>
                                    <td style="white-space:nowrap;">
                                        <button type="button" class="btn-submit" style="font-size:0.72rem; padding:4px 8px; background:var(--info);" onclick="openReminderUpdate(<?= $rem['id'] ?>, '<?= htmlspecialchars(addslashes($rem['client_name'])) ?>')">
                                            <i class="fas fa-pen"></i>
                                        </button>
                                        <form method="POST" action="" style="display:inline;">
                                            <input type="hidden" name="action" value="delete_reminder">
                                            <input type="hidden" name="reminder_id" value="<?= $rem['id'] ?>">
                                            <?= csrfTokenField() ?>
                                            <button type="submit" class="btn-submit" style="font-size:0.72rem; padding:4px 8px; background:var(--danger);" onclick="return confirm('Delete?')">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- ===== Collection Overview (All with access) ===== -->
        <?php if ($showCollections):
            $cRate = $collectionSummary ? $collectionSummary['avg_collection_rate'] : 0;
            $cRateColor = $cRate >= 80 ? '#10b981' : ($cRate >= 50 ? '#f59e0b' : '#ef4444');
            $cRateLabel = $cRate >= 80 ? 'On Track' : ($cRate >= 50 ? 'Needs Attention' : 'Critical');
            $cGap = $collectionSummary ? ($collectionSummary['total_due'] - $collectionSummary['total_collected']) : 0;
            $cTotalContact = $collectionSummary ? $collectionSummary['total_clients_contacted'] : 0;
            $cPaid = $collectionSummary ? $collectionSummary['total_clients_paid'] : 0;
            $cPromised = $collectionSummary ? $collectionSummary['total_clients_promised'] : 0;
            $cDefaulted = $collectionSummary ? $collectionSummary['total_clients_defaulted'] : 0;
            $cPaidPct = $cTotalContact > 0 ? round($cPaid / $cTotalContact * 100) : 0;
            $cPromPct = $cTotalContact > 0 ? round($cPromised / $cTotalContact * 100) : 0;
            $cDefPct = $cTotalContact > 0 ? round($cDefaulted / $cTotalContact * 100) : 0;
        ?>
        <div class="page-section" id="page-collection-overview">
            <div class="card" style="border:none; box-shadow:none; background:transparent;">
                <div class="card-body" style="padding:0;">
                    <?php if ($collectionSummary): ?>

                    <!-- ── Hero: Rate Gauge + Financial KPIs ── -->
                    <div style="display:grid; grid-template-columns:260px 1fr; gap:1.25rem; margin-bottom:1.25rem;">
                        <!-- Left: Radial Gauge -->
                        <div style="background:linear-gradient(135deg, #0a3d8c 0%, #1a56b8 100%); border-radius:16px; padding:1.5rem; display:flex; flex-direction:column; align-items:center; justify-content:center; color:#fff; position:relative; overflow:hidden;">
                            <div style="position:absolute; top:-30px; right:-30px; width:100px; height:100px; border-radius:50%; background:rgba(255,255,255,0.06);"></div>
                            <div style="position:absolute; bottom:-20px; left:-20px; width:70px; height:70px; border-radius:50%; background:rgba(255,255,255,0.04);"></div>
                            <span style="font-size:0.7rem; text-transform:uppercase; letter-spacing:1.5px; opacity:0.7; margin-bottom:0.75rem;"><?= date('F Y') ?></span>
                            <div style="position:relative; width:130px; height:130px; margin-bottom:0.75rem;">
                                <svg viewBox="0 0 120 120" style="width:100%; height:100%; transform:rotate(-90deg);">
                                    <circle cx="60" cy="60" r="52" fill="none" stroke="rgba(255,255,255,0.12)" stroke-width="10"/>
                                    <circle cx="60" cy="60" r="52" fill="none" stroke="<?= $cRateColor ?>" stroke-width="10"
                                        stroke-dasharray="<?= round(326.7 * $cRate / 100, 1) ?> 326.7"
                                        stroke-linecap="round" style="transition:stroke-dasharray 1s ease;"/>
                                </svg>
                                <div style="position:absolute; inset:0; display:flex; flex-direction:column; align-items:center; justify-content:center;">
                                    <span style="font-size:1.9rem; font-weight:800; letter-spacing:-1px;"><?= number_format($cRate, 1) ?>%</span>
                                    <span style="font-size:0.65rem; opacity:0.7;">Recovery</span>
                                </div>
                            </div>
                            <span style="font-size:0.72rem; font-weight:600; padding:3px 12px; border-radius:20px; background:<?= $cRateColor ?>33; color:<?= $cRateColor ?>;">
                                <i class="fas fa-<?= $cRate >= 80 ? 'check-circle' : ($cRate >= 50 ? 'exclamation-triangle' : 'times-circle') ?>"></i> <?= $cRateLabel ?>
                            </span>
                        </div>
                        <!-- Right: Financial KPI Cards -->
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
                            <div style="background:#fff; border-radius:14px; padding:1.1rem 1.25rem; border:1px solid #e5e7eb; display:flex; align-items:center; gap:1rem;">
                                <div style="width:44px; height:44px; border-radius:12px; background:linear-gradient(135deg,#10b981,#059669); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                    <i class="fas fa-arrow-down" style="color:#fff; font-size:1rem;"></i>
                                </div>
                                <div>
                                    <div style="font-size:0.7rem; color:#6b7280; font-weight:500; text-transform:uppercase; letter-spacing:0.5px;">Collected</div>
                                    <div style="font-size:1.2rem; font-weight:800; color:#111827; margin-top:2px;">KES <?= number_format($collectionSummary['total_collected'] / 1e6, 2) ?>M</div>
                                </div>
                            </div>
                            <div style="background:#fff; border-radius:14px; padding:1.1rem 1.25rem; border:1px solid #e5e7eb; display:flex; align-items:center; gap:1rem;">
                                <div style="width:44px; height:44px; border-radius:12px; background:linear-gradient(135deg,#3b82f6,#2563eb); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                    <i class="fas fa-file-invoice-dollar" style="color:#fff; font-size:1rem;"></i>
                                </div>
                                <div>
                                    <div style="font-size:0.7rem; color:#6b7280; font-weight:500; text-transform:uppercase; letter-spacing:0.5px;">Total Due</div>
                                    <div style="font-size:1.2rem; font-weight:800; color:#111827; margin-top:2px;">KES <?= number_format($collectionSummary['total_due'] / 1e6, 2) ?>M</div>
                                </div>
                            </div>
                            <div style="background:#fff; border-radius:14px; padding:1.1rem 1.25rem; border:1px solid #e5e7eb; display:flex; align-items:center; gap:1rem;">
                                <div style="width:44px; height:44px; border-radius:12px; background:linear-gradient(135deg,#ef4444,#dc2626); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                    <i class="fas fa-exclamation-triangle" style="color:#fff; font-size:1rem;"></i>
                                </div>
                                <div>
                                    <div style="font-size:0.7rem; color:#6b7280; font-weight:500; text-transform:uppercase; letter-spacing:0.5px;">Overdue</div>
                                    <div style="font-size:1.2rem; font-weight:800; color:#ef4444; margin-top:2px;">KES <?= number_format($collectionSummary['total_overdue'] / 1e6, 2) ?>M</div>
                                </div>
                            </div>
                            <div style="background:#fff; border-radius:14px; padding:1.1rem 1.25rem; border:1px solid #e5e7eb; display:flex; align-items:center; gap:1rem;">
                                <div style="width:44px; height:44px; border-radius:12px; background:linear-gradient(135deg,#f59e0b,#d97706); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                    <i class="fas fa-balance-scale" style="color:#fff; font-size:1rem;"></i>
                                </div>
                                <div>
                                    <div style="font-size:0.7rem; color:#6b7280; font-weight:500; text-transform:uppercase; letter-spacing:0.5px;">Collection Gap</div>
                                    <div style="font-size:1.2rem; font-weight:800; color:#d97706; margin-top:2px;">KES <?= number_format($cGap / 1e6, 2) ?>M</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ── Client Disposition Bar ── -->
                    <div style="background:#fff; border-radius:14px; padding:1.1rem 1.5rem; border:1px solid #e5e7eb; margin-bottom:1.25rem;">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:0.75rem;">
                            <h4 style="font-size:0.8rem; font-weight:700; color:#374151; margin:0;"><i class="fas fa-users" style="color:var(--primary); margin-right:6px;"></i>Client Dispositions</h4>
                            <span style="font-size:0.72rem; color:#6b7280; font-weight:500;"><?= $cTotalContact ?> contacted</span>
                        </div>
                        <!-- Stacked progress bar -->
                        <div style="display:flex; height:28px; border-radius:8px; overflow:hidden; background:#f3f4f6; margin-bottom:0.75rem;">
                            <?php if ($cPaidPct > 0): ?>
                            <div style="width:<?= $cPaidPct ?>%; background:linear-gradient(90deg,#10b981,#34d399); display:flex; align-items:center; justify-content:center; color:#fff; font-size:0.68rem; font-weight:700; min-width:30px;"><?= $cPaidPct ?>%</div>
                            <?php endif; ?>
                            <?php if ($cPromPct > 0): ?>
                            <div style="width:<?= $cPromPct ?>%; background:linear-gradient(90deg,#f59e0b,#fbbf24); display:flex; align-items:center; justify-content:center; color:#fff; font-size:0.68rem; font-weight:700; min-width:30px;"><?= $cPromPct ?>%</div>
                            <?php endif; ?>
                            <?php if ($cDefPct > 0): ?>
                            <div style="width:<?= $cDefPct ?>%; background:linear-gradient(90deg,#ef4444,#f87171); display:flex; align-items:center; justify-content:center; color:#fff; font-size:0.68rem; font-weight:700; min-width:30px;"><?= $cDefPct ?>%</div>
                            <?php endif; ?>
                            <?php $cOtherPct = max(0, 100 - $cPaidPct - $cPromPct - $cDefPct); if ($cOtherPct > 0): ?>
                            <div style="width:<?= $cOtherPct ?>%; background:#d1d5db; display:flex; align-items:center; justify-content:center; color:#6b7280; font-size:0.68rem; font-weight:700; min-width:20px;"><?= $cOtherPct ?>%</div>
                            <?php endif; ?>
                        </div>
                        <!-- Legend row -->
                        <div style="display:flex; gap:1.5rem; flex-wrap:wrap;">
                            <div style="display:flex; align-items:center; gap:6px;">
                                <span style="width:10px; height:10px; border-radius:3px; background:#10b981;"></span>
                                <span style="font-size:0.75rem; color:#374151;">Paid <strong><?= $cPaid ?></strong></span>
                            </div>
                            <div style="display:flex; align-items:center; gap:6px;">
                                <span style="width:10px; height:10px; border-radius:3px; background:#f59e0b;"></span>
                                <span style="font-size:0.75rem; color:#374151;">Promised <strong><?= $cPromised ?></strong></span>
                            </div>
                            <div style="display:flex; align-items:center; gap:6px;">
                                <span style="width:10px; height:10px; border-radius:3px; background:#ef4444;"></span>
                                <span style="font-size:0.75rem; color:#374151;">Defaulted <strong><?= $cDefaulted ?></strong></span>
                            </div>
                            <div style="display:flex; align-items:center; gap:6px;">
                                <span style="width:10px; height:10px; border-radius:3px; background:#d1d5db;"></span>
                                <span style="font-size:0.75rem; color:#374151;">Other <strong><?= max(0, $cTotalContact - $cPaid - $cPromised - $cDefaulted) ?></strong></span>
                            </div>
                        </div>
                    </div>

                    <!-- ── Trend Chart + Daily Breakdown side-by-side ── -->
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:1.25rem; margin-bottom:1.25rem;">
                        <!-- Collection Trend Chart -->
                        <?php if ($hasCollectionData): ?>
                        <div style="background:#fff; border-radius:14px; padding:1.25rem; border:1px solid #e5e7eb;">
                            <h4 style="font-size:0.8rem; font-weight:700; color:#374151; margin-bottom:0.75rem;"><i class="fas fa-chart-line" style="color:var(--primary); margin-right:6px;"></i>6-Month Trend</h4>
                            <div style="position:relative; height:200px;">
                                <canvas id="collectionTrendChart"></canvas>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- Daily Breakdown -->
                        <?php if (!empty($collectionSummary['daily_data'])): ?>
                        <div style="background:#fff; border-radius:14px; padding:1.25rem; border:1px solid #e5e7eb;">
                            <h4 style="font-size:0.8rem; font-weight:700; color:#374151; margin-bottom:0.75rem;"><i class="fas fa-calendar-day" style="color:var(--primary); margin-right:6px;"></i>Daily Breakdown — <?= date('F Y') ?></h4>
                            <div class="table-wrap" style="max-height:200px; overflow-y:auto;">
                                <table style="font-size:0.78rem;">
                                    <thead>
                                        <tr style="position:sticky; top:0; background:#f9fafb; z-index:1;">
                                            <th style="padding:6px 10px; font-size:0.7rem; text-transform:uppercase; color:#6b7280;">Date</th>
                                            <th style="padding:6px 10px; font-size:0.7rem; text-transform:uppercase; color:#6b7280; text-align:right;">Due</th>
                                            <th style="padding:6px 10px; font-size:0.7rem; text-transform:uppercase; color:#6b7280; text-align:right;">Collected</th>
                                            <th style="padding:6px 10px; font-size:0.7rem; text-transform:uppercase; color:#6b7280; text-align:right;">Rate</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($collectionSummary['daily_data'] as $di => $dd): ?>
                                        <tr style="border-bottom:1px solid #f3f4f6; <?= $di % 2 ? 'background:#fafbfc;' : '' ?>">
                                            <td style="padding:5px 10px; font-weight:600; white-space:nowrap;"><?= date('d M (D)', strtotime($dd['date'])) ?></td>
                                            <td style="padding:5px 10px; text-align:right; color:#6b7280;"><?= number_format($dd['due']/1000) ?>K</td>
                                            <td style="padding:5px 10px; text-align:right; color:#10b981; font-weight:600;"><?= number_format($dd['collected']/1000) ?>K</td>
                                            <td style="padding:5px 10px; text-align:right;">
                                                <?php $rc = $dd['rate']; $rcC = $rc >= 80 ? '#10b981' : ($rc >= 50 ? '#f59e0b' : '#ef4444'); ?>
                                                <span style="font-weight:700; color:<?= $rcC ?>; font-size:0.75rem; padding:2px 8px; border-radius:10px; background:<?= $rcC ?>14;"><?= number_format($rc, 1) ?>%</span>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php else: ?>
                    <div class="alert alert-info"><i class="fas fa-info-circle"></i> No collection data available for the current month.</div>
                    <?php endif; ?>

                    <!-- Overdue Alert for Supervisors -->
                    <?php if ($isCollSupervisor && !empty($overdueReminders)): ?>
                    <div style="background:#fff; border-radius:14px; padding:1.25rem; border:1px solid #fecaca;">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:0.75rem;">
                            <h4 style="font-size:0.8rem; font-weight:700; color:#dc2626; margin:0;"><i class="fas fa-exclamation-triangle" style="margin-right:6px;"></i>Overdue Payments</h4>
                            <span style="font-size:0.68rem; font-weight:700; padding:3px 10px; border-radius:20px; background:#fef2f2; color:#dc2626;"><?= count($overdueReminders) ?> accounts</span>
                        </div>
                        <div class="table-wrap" style="max-height:240px; overflow-y:auto;">
                            <table style="font-size:0.78rem;">
                                <thead>
                                    <tr style="position:sticky; top:0; background:#fef2f2; z-index:1;">
                                        <th style="padding:6px 10px; font-size:0.7rem; text-transform:uppercase; color:#9ca3af;">Client</th>
                                        <th style="padding:6px 10px; font-size:0.7rem; text-transform:uppercase; color:#9ca3af; text-align:right;">Amount Due</th>
                                        <th style="padding:6px 10px; font-size:0.7rem; text-transform:uppercase; color:#9ca3af;">Due Date</th>
                                        <th style="padding:6px 10px; font-size:0.7rem; text-transform:uppercase; color:#9ca3af; text-align:center;">Days Over</th>
                                        <th style="padding:6px 10px; font-size:0.7rem; text-transform:uppercase; color:#9ca3af;">Last Contact</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($overdueReminders as $oi => $odr):
                                        $dOver = intval((strtotime(date('Y-m-d')) - strtotime($odr['due_date'])) / 86400);
                                        $dOverBg = $dOver > 14 ? '#fef2f2' : ($dOver > 7 ? '#fffbeb' : '');
                                    ?>
                                    <tr style="border-bottom:1px solid #f3f4f6; <?= $dOverBg ? "background:$dOverBg;" : '' ?>">
                                        <td style="padding:5px 10px; font-weight:600;"><?= htmlspecialchars($odr['client_name']) ?></td>
                                        <td style="padding:5px 10px; text-align:right; font-weight:600;">KES <?= number_format($odr['amount_due']) ?></td>
                                        <td style="padding:5px 10px; color:#ef4444; font-size:0.75rem;"><?= date('d M Y', strtotime($odr['due_date'])) ?></td>
                                        <td style="padding:5px 10px; text-align:center;">
                                            <span style="font-weight:700; font-size:0.72rem; padding:2px 8px; border-radius:10px; background:<?= $dOver > 14 ? '#fef2f2' : '#fffbeb' ?>; color:<?= $dOver > 14 ? '#dc2626' : '#d97706' ?>;"><?= $dOver ?>d</span>
                                        </td>
                                        <td style="padding:5px 10px; font-size:0.72rem; color:#6b7280;"><?= $odr['last_contact_date'] ? date('d M', strtotime($odr['last_contact_date'])) . ' — ' . htmlspecialchars($odr['last_contact_outcome'] ?? '') : '<span style="color:#ef4444;">Never</span>' ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ===== Team Collections Dashboard (Supervisors) ===== -->
        <?php if ($isCollSupervisor): ?>
        <div class="page-section" id="page-team-collections">

            <?php
            // Compute portfolio-level aggregates
            $portDue = 0; $portCollected = 0; $portOverdue = 0;
            $portContacted = 0; $portPaid = 0; $portPromised = 0; $portDefaulted = 0;
            $totalReports = count($teamCollectionReports);
            foreach ($teamCollectionReports as $tcr) {
                $portDue += $tcr['total_due'];
                $portCollected += $tcr['total_collected'];
                $portOverdue += $tcr['total_overdue'];
                $portContacted += $tcr['clients_contacted'];
                $portPaid += $tcr['clients_paid'];
                $portPromised += $tcr['clients_promised'];
                $portDefaulted += $tcr['clients_defaulted'];
            }
            $portRate = $portDue > 0 ? round(($portCollected / $portDue) * 100, 2) : 0;
            $portBalance = $portDue - $portCollected;
            $officerCount = count($teamAnalytics);
            $workingDays = getWorkingDaysInMonth($collYear, $collMonth);
            // Days elapsed so far
            $monthStart = mktime(0,0,0,$collMonth,1,$collYear);
            $isCurrentMonth = ($collYear == date('Y') && $collMonth == date('n'));
            $daysElapsed = $isCurrentMonth ? intval(date('j')) : intval(date('t', $monthStart));
            $workDaysElapsed = 0;
            for ($d = $monthStart; $d <= min(time(), mktime(0,0,0,$collMonth+1,0,$collYear)); $d += 86400) {
                if (date('N', $d) <= 5) $workDaysElapsed++;
            }
            $expectedSubmissions = $officerCount * $workDaysElapsed;
            $complianceRate = $expectedSubmissions > 0 ? round(($totalReports / $expectedSubmissions) * 100, 1) : 0;
            ?>

            <!-- Header with Filter -->
            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1.25rem; flex-wrap:wrap; gap:12px;">
                <div>
                    <h2 style="font-size:1.3rem; font-weight:800; color:#0f172a; margin:0;">Team Collections</h2>
                    <p style="font-size:0.8rem; color:var(--gray-500); margin:2px 0 0;"><?= date('F Y', mktime(0,0,0,$collMonth,1,$collYear)) ?> &middot; <?= $officerCount ?> officer<?= $officerCount !== 1 ? 's' : '' ?> &middot; <?= $totalReports ?> reports</p>
                </div>
                <form method="GET" style="display:flex; align-items:center; gap:6px;">
                    <select name="coll_month" style="padding:6px 10px; border:1px solid var(--gray-200); border-radius:8px; font-size:0.8rem; background:white;">
                        <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?= $m ?>" <?= $m == $collMonth ? 'selected' : '' ?>><?= date('F', mktime(0,0,0,$m,1)) ?></option>
                        <?php endfor; ?>
                    </select>
                    <select name="coll_year" style="padding:6px 10px; border:1px solid var(--gray-200); border-radius:8px; font-size:0.8rem; background:white;">
                        <?php for ($y = date('Y'); $y >= date('Y')-2; $y--): ?>
                        <option value="<?= $y ?>" <?= $y == $collYear ? 'selected' : '' ?>><?= $y ?></option>
                        <?php endfor; ?>
                    </select>
                    <button type="submit" class="btn-submit" style="font-size:0.78rem; padding:6px 14px; border-radius:8px;"><i class="fas fa-filter"></i> Filter</button>
                </form>
            </div>

            <?php if (empty($teamCollectionReports)): ?>
            <div class="card">
                <div class="card-body" style="text-align:center; padding:3rem 1rem;">
                    <i class="fas fa-chart-bar" style="font-size:3rem; color:var(--gray-300); margin-bottom:1rem; display:block;"></i>
                    <p style="font-size:1rem; font-weight:600; color:var(--gray-500); margin-bottom:0.25rem;">No collection reports for <?= date('F Y', mktime(0,0,0,$collMonth,1,$collYear)) ?></p>
                    <p style="font-size:0.82rem; color:var(--gray-400);">Reports will appear here once officers submit their daily collection activity.</p>
                </div>
            </div>
            <?php else: ?>

            <!-- ── Portfolio KPI Strip ── -->
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(155px, 1fr)); gap:12px; margin-bottom:1.25rem;">
                <!-- Total Arrears -->
                <div style="background:white; border-radius:12px; padding:14px 16px; border:1px solid var(--gray-100); box-shadow:0 1px 4px rgba(0,0,0,0.04);">
                    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:6px;">
                        <span style="font-size:0.65rem; text-transform:uppercase; letter-spacing:0.6px; color:var(--gray-500); font-weight:700;">Total Arrears</span>
                        <div style="width:28px; height:28px; border-radius:8px; background:#fee2e2; display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-file-invoice-dollar" style="font-size:0.7rem; color:#dc2626;"></i>
                        </div>
                    </div>
                    <div style="font-size:1.15rem; font-weight:800; color:#0f172a;">KES <?= number_format($portDue, 0) ?></div>
                </div>
                <!-- Total Collected -->
                <div style="background:white; border-radius:12px; padding:14px 16px; border:1px solid var(--gray-100); box-shadow:0 1px 4px rgba(0,0,0,0.04);">
                    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:6px;">
                        <span style="font-size:0.65rem; text-transform:uppercase; letter-spacing:0.6px; color:var(--gray-500); font-weight:700;">Collected</span>
                        <div style="width:28px; height:28px; border-radius:8px; background:#d1fae5; display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-wallet" style="font-size:0.7rem; color:#059669;"></i>
                        </div>
                    </div>
                    <div style="font-size:1.15rem; font-weight:800; color:#059669;">KES <?= number_format($portCollected, 0) ?></div>
                </div>
                <!-- Recovery Rate -->
                <div style="background:white; border-radius:12px; padding:14px 16px; border:1px solid var(--gray-100); box-shadow:0 1px 4px rgba(0,0,0,0.04);">
                    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:6px;">
                        <span style="font-size:0.65rem; text-transform:uppercase; letter-spacing:0.6px; color:var(--gray-500); font-weight:700;">Recovery Rate</span>
                        <?php $rColor = $portRate >= 80 ? '#059669' : ($portRate >= 50 ? '#d97706' : '#dc2626'); $rBg = $portRate >= 80 ? '#d1fae5' : ($portRate >= 50 ? '#fef3c7' : '#fee2e2'); ?>
                        <div style="width:28px; height:28px; border-radius:8px; background:<?= $rBg ?>; display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-bullseye" style="font-size:0.7rem; color:<?= $rColor ?>;"></i>
                        </div>
                    </div>
                    <div style="font-size:1.15rem; font-weight:800; color:<?= $rColor ?>;"><?= number_format($portRate, 1) ?>%</div>
                    <div style="background:#e2e8f0; border-radius:4px; height:4px; margin-top:6px; overflow:hidden;">
                        <div style="background:<?= $rColor ?>; height:100%; border-radius:4px; width:<?= min($portRate, 100) ?>%;"></div>
                    </div>
                </div>
                <!-- Outstanding Balance -->
                <div style="background:white; border-radius:12px; padding:14px 16px; border:1px solid var(--gray-100); box-shadow:0 1px 4px rgba(0,0,0,0.04);">
                    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:6px;">
                        <span style="font-size:0.65rem; text-transform:uppercase; letter-spacing:0.6px; color:var(--gray-500); font-weight:700;">Outstanding</span>
                        <div style="width:28px; height:28px; border-radius:8px; background:#fef3c7; display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-exclamation-triangle" style="font-size:0.7rem; color:#d97706;"></i>
                        </div>
                    </div>
                    <div style="font-size:1.15rem; font-weight:800; color:#d97706;">KES <?= number_format($portBalance > 0 ? $portBalance : 0, 0) ?></div>
                </div>
                <!-- Compliance -->
                <div style="background:white; border-radius:12px; padding:14px 16px; border:1px solid var(--gray-100); box-shadow:0 1px 4px rgba(0,0,0,0.04);">
                    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:6px;">
                        <span style="font-size:0.65rem; text-transform:uppercase; letter-spacing:0.6px; color:var(--gray-500); font-weight:700;">Report Compliance</span>
                        <div style="width:28px; height:28px; border-radius:8px; background:#dbeafe; display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-clipboard-check" style="font-size:0.7rem; color:#2563eb;"></i>
                        </div>
                    </div>
                    <div style="font-size:1.15rem; font-weight:800; color:#2563eb;"><?= $complianceRate ?>%</div>
                    <div style="font-size:0.68rem; color:var(--gray-400); margin-top:2px;"><?= $totalReports ?>/<?= $expectedSubmissions ?> expected</div>
                </div>
            </div>

            <!-- ── Disposition Breakdown + Clients Summary Strip ── -->
            <div style="background:linear-gradient(135deg, #0f172a, #1e3a5f); border-radius:12px; padding:16px 20px; margin-bottom:1.25rem; color:white;">
                <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:12px;">
                    <h4 style="font-size:0.82rem; font-weight:700; margin:0; color:white; display:flex; align-items:center; gap:6px;">
                        <i class="fas fa-phone-volume" style="font-size:0.75rem;"></i> Client Disposition Summary
                    </h4>
                    <span style="font-size:0.72rem; opacity:0.6;"><?= $portContacted ?> total interactions</span>
                </div>
                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(110px, 1fr)); gap:10px;">
                    <div style="background:rgba(16,185,129,0.2); border-radius:10px; padding:12px; text-align:center; border:1px solid rgba(16,185,129,0.2);">
                        <div style="font-size:0.6rem; text-transform:uppercase; letter-spacing:0.5px; opacity:0.7; margin-bottom:3px;">Paid in Full</div>
                        <div style="font-size:1.15rem; font-weight:800; color:#34d399;"><?= $portPaid ?></div>
                        <div style="font-size:0.65rem; opacity:0.5; margin-top:2px;"><?= $portContacted > 0 ? number_format(($portPaid / $portContacted) * 100, 0) : 0 ?>%</div>
                    </div>
                    <div style="background:rgba(251,191,36,0.2); border-radius:10px; padding:12px; text-align:center; border:1px solid rgba(251,191,36,0.2);">
                        <div style="font-size:0.6rem; text-transform:uppercase; letter-spacing:0.5px; opacity:0.7; margin-bottom:3px;">Promise to Pay</div>
                        <div style="font-size:1.15rem; font-weight:800; color:#fbbf24;"><?= $portPromised ?></div>
                        <div style="font-size:0.65rem; opacity:0.5; margin-top:2px;"><?= $portContacted > 0 ? number_format(($portPromised / $portContacted) * 100, 0) : 0 ?>%</div>
                    </div>
                    <div style="background:rgba(239,68,68,0.2); border-radius:10px; padding:12px; text-align:center; border:1px solid rgba(239,68,68,0.2);">
                        <div style="font-size:0.6rem; text-transform:uppercase; letter-spacing:0.5px; opacity:0.7; margin-bottom:3px;">Defaulted / RTP</div>
                        <div style="font-size:1.15rem; font-weight:800; color:#f87171;"><?= $portDefaulted ?></div>
                        <div style="font-size:0.65rem; opacity:0.5; margin-top:2px;"><?= $portContacted > 0 ? number_format(($portDefaulted / $portContacted) * 100, 0) : 0 ?>%</div>
                    </div>
                    <?php $portOther = $portContacted - $portPaid - $portPromised - $portDefaulted; ?>
                    <div style="background:rgba(148,163,184,0.15); border-radius:10px; padding:12px; text-align:center; border:1px solid rgba(148,163,184,0.15);">
                        <div style="font-size:0.6rem; text-transform:uppercase; letter-spacing:0.5px; opacity:0.7; margin-bottom:3px;">Partial / Other</div>
                        <div style="font-size:1.15rem; font-weight:800; color:#94a3b8;"><?= max(0, $portOther) ?></div>
                        <div style="font-size:0.65rem; opacity:0.5; margin-top:2px;"><?= $portContacted > 0 ? number_format((max(0, $portOther) / $portContacted) * 100, 0) : 0 ?>%</div>
                    </div>
                </div>
            </div>

            <!-- ── Officer Performance Leaderboard ── -->
            <div class="card" style="margin-bottom:1.25rem;">
                <div class="card-header">
                    <h3 style="font-size:0.95rem;"><i class="fas fa-trophy" style="color:#d97706;"></i> Officer Performance Leaderboard</h3>
                    <span style="font-size:0.75rem; color:var(--gray-500);">Ranked by recovery rate</span>
                </div>
                <div class="card-body" style="padding:0;">
                    <?php if (empty($teamAnalytics)): ?>
                    <div style="text-align:center; padding:2rem; color:var(--gray-400);"><i class="fas fa-users"></i> No officer data</div>
                    <?php else: ?>
                    <div style="overflow-x:auto;">
                    <table style="width:100%; border-collapse:collapse; font-size:0.8rem; min-width:700px;">
                        <thead>
                            <tr style="background:#f8fafc; border-bottom:2px solid var(--gray-200);">
                                <th style="padding:10px 12px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; width:36px;">Rank</th>
                                <th style="padding:10px 12px; text-align:left; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Officer</th>
                                <th style="padding:10px 12px; text-align:right; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Arrears</th>
                                <th style="padding:10px 12px; text-align:right; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Collected</th>
                                <th style="padding:10px 12px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Rate</th>
                                <th style="padding:10px 12px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Clients</th>
                                <th style="padding:10px 12px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">PIF</th>
                                <th style="padding:10px 12px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">PTP</th>
                                <th style="padding:10px 12px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">DEF</th>
                                <th style="padding:10px 12px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Reports</th>
                                <th style="padding:10px 12px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Avg/Day</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($teamAnalytics as $rank => $off): ?>
                            <?php
                                $oRate = $off['recovery_rate'];
                                $oColor = $oRate >= 80 ? '#059669' : ($oRate >= 50 ? '#d97706' : '#dc2626');
                                $oBg = $oRate >= 80 ? '#d1fae5' : ($oRate >= 50 ? '#fef3c7' : '#fee2e2');
                                $medal = '';
                                if ($rank === 0) $medal = '<span style="color:#d97706; font-size:0.9rem;">🥇</span>';
                                elseif ($rank === 1) $medal = '<span style="font-size:0.9rem;">🥈</span>';
                                elseif ($rank === 2) $medal = '<span style="font-size:0.9rem;">🥉</span>';
                            ?>
                            <tr style="border-bottom:1px solid var(--gray-100); transition:background 0.1s;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background=''">
                                <td style="padding:10px 12px; text-align:center; font-weight:700; color:var(--gray-400);">
                                    <?= $medal ?: ($rank + 1) ?>
                                </td>
                                <td style="padding:10px 12px;">
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <div style="width:32px; height:32px; border-radius:50%; background:<?= $oBg ?>; color:<?= $oColor ?>; display:flex; align-items:center; justify-content:center; font-weight:800; font-size:0.72rem; flex-shrink:0;">
                                            <?= strtoupper(substr($off['staff_name'], 0, 1)) ?>
                                        </div>
                                        <div>
                                            <div style="font-weight:700; font-size:0.82rem; color:#0f172a;"><?= htmlspecialchars($off['staff_name']) ?></div>
                                            <?php if ($off['last_report_date']): ?>
                                            <div style="font-size:0.68rem; color:var(--gray-400);">Last: <?= date('d M', strtotime($off['last_report_date'])) ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td style="padding:10px 12px; text-align:right; font-size:0.82rem; font-weight:600;">KES <?= number_format($off['total_due'], 0) ?></td>
                                <td style="padding:10px 12px; text-align:right; font-size:0.82rem; font-weight:700; color:#059669;">KES <?= number_format($off['total_collected'], 0) ?></td>
                                <td style="padding:10px 12px; text-align:center;">
                                    <span style="display:inline-block; padding:3px 10px; border-radius:20px; font-size:0.74rem; font-weight:700; background:<?= $oBg ?>; color:<?= $oColor ?>;">
                                        <?= number_format($oRate, 1) ?>%
                                    </span>
                                </td>
                                <td style="padding:10px 12px; text-align:center; font-weight:600;"><?= $off['clients_contacted'] ?></td>
                                <td style="padding:10px 12px; text-align:center; color:#059669; font-weight:600;"><?= $off['clients_paid'] ?></td>
                                <td style="padding:10px 12px; text-align:center; color:#d97706; font-weight:600;"><?= $off['clients_promised'] ?></td>
                                <td style="padding:10px 12px; text-align:center; color:#dc2626; font-weight:600;"><?= $off['clients_defaulted'] ?></td>
                                <td style="padding:10px 12px; text-align:center; font-weight:600;"><?= $off['report_count'] ?>/<?= $workDaysElapsed ?></td>
                                <td style="padding:10px 12px; text-align:center; font-weight:600; color:var(--gray-600);"><?= $off['avg_clients_per_day'] ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr style="background:#f8fafc; border-top:2px solid var(--gray-200); font-weight:800; font-size:0.82rem;">
                                <td colspan="2" style="padding:10px 12px; color:var(--primary);">TEAM TOTAL</td>
                                <td style="padding:10px 12px; text-align:right; color:var(--primary);">KES <?= number_format($portDue, 0) ?></td>
                                <td style="padding:10px 12px; text-align:right; color:#059669;">KES <?= number_format($portCollected, 0) ?></td>
                                <td style="padding:10px 12px; text-align:center;">
                                    <span style="display:inline-block; padding:3px 10px; border-radius:20px; font-size:0.74rem; font-weight:700; background:<?= $rBg ?>; color:<?= $rColor ?>;"><?= number_format($portRate, 1) ?>%</span>
                                </td>
                                <td style="padding:10px 12px; text-align:center;"><?= $portContacted ?></td>
                                <td style="padding:10px 12px; text-align:center; color:#059669;"><?= $portPaid ?></td>
                                <td style="padding:10px 12px; text-align:center; color:#d97706;"><?= $portPromised ?></td>
                                <td style="padding:10px 12px; text-align:center; color:#dc2626;"><?= $portDefaulted ?></td>
                                <td style="padding:10px 12px; text-align:center;"><?= $totalReports ?></td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ── Submission Compliance Heatmap ── -->
            <?php if (!empty($submissionGrid)): ?>
            <div class="card" style="margin-bottom:1.25rem;">
                <div class="card-header">
                    <h3 style="font-size:0.95rem;"><i class="fas fa-calendar-check" style="color:#2563eb;"></i> Daily Submission Compliance</h3>
                    <div style="display:flex; align-items:center; gap:12px; font-size:0.7rem; color:var(--gray-500);">
                        <span><span style="display:inline-block; width:10px; height:10px; border-radius:3px; background:#bbf7d0; margin-right:3px;"></span> &ge;80%</span>
                        <span><span style="display:inline-block; width:10px; height:10px; border-radius:3px; background:#fde68a; margin-right:3px;"></span> 50-79%</span>
                        <span><span style="display:inline-block; width:10px; height:10px; border-radius:3px; background:#fecaca; margin-right:3px;"></span> &lt;50%</span>
                        <span><span style="display:inline-block; width:10px; height:10px; border-radius:3px; background:var(--gray-100); border:1px solid var(--gray-200); margin-right:3px;"></span> No report</span>
                    </div>
                </div>
                <div class="card-body" style="padding:0; overflow-x:auto;">
                    <?php
                    // Build array of working days in the month
                    $monthDays = [];
                    $daysInMonth = intval(date('t', mktime(0,0,0,$collMonth,1,$collYear)));
                    for ($d = 1; $d <= $daysInMonth; $d++) {
                        $ts = mktime(0,0,0,$collMonth,$d,$collYear);
                        $dow = date('N', $ts);
                        if ($dow <= 5) { // weekdays only
                            $dateStr = date('Y-m-d', $ts);
                            // Only show days up to today for current month
                            if ($isCurrentMonth && $dateStr > date('Y-m-d')) break;
                            $monthDays[] = ['date' => $dateStr, 'label' => date('d', $ts), 'dow' => date('D', $ts)];
                        }
                    }
                    ?>
                    <table style="width:100%; border-collapse:collapse; font-size:0.72rem; min-width:<?= 140 + count($monthDays) * 34 ?>px;">
                        <thead>
                            <tr style="background:#f8fafc; border-bottom:1px solid var(--gray-200);">
                                <th style="padding:8px 10px; text-align:left; font-size:0.68rem; font-weight:700; color:var(--gray-500); position:sticky; left:0; background:#f8fafc; z-index:1; min-width:120px;">Officer</th>
                                <?php foreach ($monthDays as $day): ?>
                                <th style="padding:6px 2px; text-align:center; font-size:0.6rem; color:var(--gray-400); min-width:30px;">
                                    <div><?= $day['dow'] ?></div>
                                    <div style="font-weight:800; font-size:0.72rem; color:var(--gray-600);"><?= $day['label'] ?></div>
                                </th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($submissionGrid as $sid => $sg): ?>
                            <tr style="border-bottom:1px solid var(--gray-50);">
                                <td style="padding:6px 10px; font-weight:600; font-size:0.76rem; white-space:nowrap; position:sticky; left:0; background:white; z-index:1;">
                                    <?= htmlspecialchars($sg['name']) ?>
                                </td>
                                <?php foreach ($monthDays as $day): ?>
                                <?php
                                    $hasReport = isset($sg['dates'][$day['date']]);
                                    $dayRate = $hasReport ? $sg['dates'][$day['date']] : -1;
                                    if ($dayRate >= 80) { $cellBg = '#bbf7d0'; $cellColor = '#166534'; }
                                    elseif ($dayRate >= 50) { $cellBg = '#fde68a'; $cellColor = '#92400e'; }
                                    elseif ($dayRate >= 0) { $cellBg = '#fecaca'; $cellColor = '#991b1b'; }
                                    else { $cellBg = 'var(--gray-50)'; $cellColor = 'var(--gray-300)'; }
                                ?>
                                <td style="padding:4px 2px; text-align:center;">
                                    <div style="width:26px; height:26px; border-radius:6px; background:<?= $cellBg ?>; color:<?= $cellColor ?>; display:inline-flex; align-items:center; justify-content:center; font-weight:700; font-size:0.62rem; cursor:default;" title="<?= $day['date'] ?>: <?= $hasReport ? number_format($dayRate, 0) . '% rate' : 'No report' ?>">
                                        <?= $hasReport ? number_format($dayRate, 0) : '—' ?>
                                    </div>
                                </td>
                                <?php endforeach; ?>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>

            <!-- ── Detailed Reports Table ── -->
            <div class="card">
                <div class="card-header">
                    <h3 style="font-size:0.95rem;"><i class="fas fa-table" style="color:var(--primary);"></i> All Reports — <?= date('F Y', mktime(0,0,0,$collMonth,1,$collYear)) ?></h3>
                    <span style="font-size:0.75rem; color:var(--gray-500);"><?= $totalReports ?> reports</span>
                </div>
                <div class="card-body" style="padding:0;">
                    <div style="overflow-x:auto;">
                    <table style="width:100%; border-collapse:collapse; font-size:0.8rem; min-width:800px;">
                        <thead>
                            <tr style="background:#f8fafc; border-bottom:2px solid var(--gray-200);">
                                <th style="padding:10px 10px; text-align:left; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Date</th>
                                <th style="padding:10px 10px; text-align:left; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Officer</th>
                                <th style="padding:10px 10px; text-align:right; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Arrears</th>
                                <th style="padding:10px 10px; text-align:right; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Collected</th>
                                <th style="padding:10px 10px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Rate</th>
                                <th style="padding:10px 10px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">Clients</th>
                                <th style="padding:10px 10px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">PIF</th>
                                <th style="padding:10px 10px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">PTP</th>
                                <th style="padding:10px 10px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">DEF</th>
                                <th style="padding:10px 6px; text-align:center; font-size:0.68rem; font-weight:700; color:var(--gray-500); text-transform:uppercase;">View</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($teamCollectionReports as $tcr): ?>
                            <?php $tr = $tcr['collection_rate']; $trc = $tr >= 80 ? '#059669' : ($tr >= 50 ? '#d97706' : '#dc2626'); $trBg = $tr >= 80 ? '#d1fae5' : ($tr >= 50 ? '#fef3c7' : '#fee2e2'); ?>
                            <tr style="border-bottom:1px solid var(--gray-100); transition:background 0.1s;" onmouseover="this.style.background='#f8fafc'" onmouseout="this.style.background=''">
                                <td style="padding:10px 10px; font-weight:600;">
                                    <div style="font-size:0.82rem;"><?= date('d M Y', strtotime($tcr['report_date'])) ?></div>
                                    <div style="font-size:0.68rem; color:var(--gray-400);"><?= date('l', strtotime($tcr['report_date'])) ?></div>
                                </td>
                                <td style="padding:10px 10px;">
                                    <div style="font-size:0.82rem; font-weight:600;"><?= htmlspecialchars($tcr['staff_name']) ?></div>
                                </td>
                                <td style="padding:10px 10px; text-align:right; font-size:0.82rem;">KES <?= number_format($tcr['total_due'], 0) ?></td>
                                <td style="padding:10px 10px; text-align:right; color:#059669; font-weight:700; font-size:0.82rem;">KES <?= number_format($tcr['total_collected'], 0) ?></td>
                                <td style="padding:10px 10px; text-align:center;">
                                    <span style="display:inline-block; padding:2px 8px; border-radius:12px; font-size:0.72rem; font-weight:700; background:<?= $trBg ?>; color:<?= $trc ?>;">
                                        <?= number_format($tr, 1) ?>%
                                    </span>
                                </td>
                                <td style="padding:10px 10px; text-align:center; font-weight:600;"><?= $tcr['clients_contacted'] ?></td>
                                <td style="padding:10px 10px; text-align:center; color:#059669; font-weight:600;"><?= $tcr['clients_paid'] ?></td>
                                <td style="padding:10px 10px; text-align:center; color:#d97706; font-weight:600;"><?= $tcr['clients_promised'] ?></td>
                                <td style="padding:10px 10px; text-align:center; color:#dc2626; font-weight:600;"><?= $tcr['clients_defaulted'] ?></td>
                                <td style="padding:10px 6px; text-align:center;">
                                    <button type="button" style="background:var(--primary); color:white; border:none; padding:5px 10px; border-radius:6px; font-size:0.72rem; cursor:pointer; font-weight:600;" onclick="viewCollectionReport('<?= htmlspecialchars($tcr['id']) ?>')">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                </div>
            </div>

            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php endif; ?>

        <!-- ═══════ TRACKING / TECHNICIAN PAGES ═══════ -->
        <?php if ($showTracking): ?>

        <!-- New Installation Form -->
        <?php if ($isTechnician): ?>
        <div class="page-section" id="page-new-installation">

            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 50%,#2563eb 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.05);"></div>
                <div style="position:absolute; bottom:-50px; right:80px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,0.03);"></div>
                <div style="display:flex; align-items:center; justify-content:space-between; position:relative; z-index:1; flex-wrap:wrap; gap:16px;">
                    <div style="display:flex; align-items:center; gap:16px;">
                        <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-satellite-dish" style="font-size:1.4rem; color:white;"></i>
                        </div>
                        <div>
                            <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">New Installation</h1>
                            <p style="color:rgba(255,255,255,0.65); font-size:0.82rem; margin:4px 0 0;">Record a new tracker installation — <?= date('l, F j, Y') ?></p>
                        </div>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <div style="background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); border-radius:10px; padding:10px 18px; text-align:center;">
                            <div style="font-size:0.62rem; text-transform:uppercase; letter-spacing:0.5px; color:rgba(255,255,255,0.6); font-weight:600;">My Total</div>
                            <div style="font-size:1.3rem; font-weight:800; color:white;"><?= count($myInstallations) ?></div>
                        </div>
                        <div style="background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); border-radius:10px; padding:10px 18px; text-align:center;">
                            <div style="font-size:0.62rem; text-transform:uppercase; letter-spacing:0.5px; color:rgba(255,255,255,0.6); font-weight:600;">Technician</div>
                            <div style="font-size:0.82rem; font-weight:700; color:#60a5fa; margin-top:2px;"><?= htmlspecialchars($staff['full_name']) ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <?php if ($trackMsg): ?>
            <div style="display:flex; align-items:center; gap:12px; background:linear-gradient(135deg,#ecfdf5,#d1fae5); border:1px solid #6ee7b7; border-radius:12px; padding:14px 20px; margin-bottom:1.25rem;">
                <div style="width:36px; height:36px; border-radius:50%; background:#10b981; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                    <i class="fas fa-check" style="color:white; font-size:0.85rem;"></i>
                </div>
                <div>
                    <div style="font-weight:700; font-size:0.85rem; color:#065f46;"><?= $trackMsg ?></div>
                    <div style="font-size:0.72rem; color:#047857;">The record is now visible on All Installations.</div>
                </div>
            </div>
            <?php endif; ?>
            <?php if ($trackError): ?>
            <div style="display:flex; align-items:center; gap:12px; background:linear-gradient(135deg,#fef2f2,#fee2e2); border:1px solid #fca5a5; border-radius:12px; padding:14px 20px; margin-bottom:1.25rem;">
                <div style="width:36px; height:36px; border-radius:50%; background:#ef4444; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                    <i class="fas fa-exclamation" style="color:white; font-size:0.85rem;"></i>
                </div>
                <div style="font-weight:700; font-size:0.85rem; color:#991b1b;"><?= $trackError ?></div>
            </div>
            <?php endif; ?>

            <!-- Form Card -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                <form method="POST">
                    <input type="hidden" name="action" value="submit_installation">
                    <?= csrfTokenField() ?>

                    <!-- Vehicle Details Section -->
                    <div style="padding:1.5rem 1.75rem; border-bottom:1px solid var(--gray-100);">
                        <div style="display:flex; align-items:center; gap:10px; margin-bottom:1.25rem;">
                            <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#3b82f6,#1d4ed8); display:flex; align-items:center; justify-content:center;">
                                <i class="fas fa-car" style="color:white; font-size:0.75rem;"></i>
                            </div>
                            <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Vehicle Details</h3>
                        </div>
                        <div style="display:grid; grid-template-columns:1fr 1fr 1fr 1fr; gap:14px;">
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Reg No <span style="color:#ef4444;">*</span></label>
                                <input type="text" name="inst_reg" class="form-control" placeholder="e.g. KBY 008K" required style="text-transform:uppercase; border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px; font-weight:600;">
                            </div>
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Make</label>
                                <input type="text" name="inst_make" class="form-control" placeholder="e.g. Toyota" list="makeList" style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px;">
                                <datalist id="makeList">
                                    <option value="Toyota"><option value="Nissan"><option value="Mitsubishi"><option value="Subaru"><option value="Honda"><option value="Mazda"><option value="Mercedes-Benz"><option value="BMW"><option value="Isuzu"><option value="Suzuki"><option value="Hyundai"><option value="Kia"><option value="Land Rover"><option value="Volkswagen">
                                </datalist>
                            </div>
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Model</label>
                                <input type="text" name="inst_model" class="form-control" placeholder="e.g. Prado, Probox" style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px;">
                            </div>
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Color</label>
                                <input type="text" name="inst_color" class="form-control" placeholder="e.g. White" style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px;">
                            </div>
                        </div>
                    </div>

                    <!-- Client Details Section -->
                    <div style="padding:1.5rem 1.75rem; border-bottom:1px solid var(--gray-100);">
                        <div style="display:flex; align-items:center; gap:10px; margin-bottom:1.25rem;">
                            <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#10b981,#047857); display:flex; align-items:center; justify-content:center;">
                                <i class="fas fa-user-tie" style="color:white; font-size:0.75rem;"></i>
                            </div>
                            <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Client Details</h3>
                        </div>
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px;">
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Client Name <span style="color:#ef4444;">*</span></label>
                                <input type="text" name="inst_client" class="form-control" placeholder="Client / Owner name" required style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px;">
                            </div>
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Contact Number</label>
                                <input type="text" name="inst_contact" class="form-control" placeholder="e.g. 0720535879" style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px;">
                            </div>
                        </div>
                    </div>

                    <!-- Tracker Details Section -->
                    <div style="padding:1.5rem 1.75rem; border-bottom:1px solid var(--gray-100);">
                        <div style="display:flex; align-items:center; gap:10px; margin-bottom:1.25rem;">
                            <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#f59e0b,#b45309); display:flex; align-items:center; justify-content:center;">
                                <i class="fas fa-microchip" style="color:white; font-size:0.75rem;"></i>
                            </div>
                            <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Tracker Details</h3>
                        </div>
                        <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:14px;">
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Tracker Type <span style="color:#ef4444;">*</span></label>
                                <select name="inst_tracker_type" class="form-control" required style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px;">
                                    <option value="Wired">Wired</option>
                                    <option value="Magnetic">Magnetic</option>
                                    <option value="Advanced">Advanced</option>
                                </select>
                            </div>
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Tracker IMEI</label>
                                <input type="text" name="inst_imei" class="form-control" placeholder="e.g. 863014539230549" style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px; font-family:'Courier New',monospace; letter-spacing:0.5px;">
                            </div>
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Tracker Location</label>
                                <input type="text" name="inst_tl" class="form-control" placeholder="e.g. TL 5" list="tlList" style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px;">
                                <datalist id="tlList">
                                    <?php for ($tl = 1; $tl <= 50; $tl++): ?><option value="TL <?= $tl ?>"><?php endfor; ?>
                                </datalist>
                            </div>
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">SIM Card S/No</label>
                                <input type="text" name="inst_sim" class="form-control" placeholder="SIM serial number" style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px;">
                            </div>
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Phone Number</label>
                                <input type="text" name="inst_phone" class="form-control" placeholder="Tracker phone number" style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px;">
                            </div>
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Immobilizer</label>
                                <select name="inst_immobilizer" class="form-control" style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px;">
                                    <option value="No">No</option>
                                    <option value="Yes">Yes</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <!-- Installation Info Section -->
                    <div style="padding:1.5rem 1.75rem; border-bottom:1px solid var(--gray-100);">
                        <div style="display:flex; align-items:center; gap:10px; margin-bottom:1.25rem;">
                            <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#8b5cf6,#6d28d9); display:flex; align-items:center; justify-content:center;">
                                <i class="fas fa-map-marker-alt" style="color:white; font-size:0.75rem;"></i>
                            </div>
                            <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Installation Info</h3>
                        </div>
                        <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:14px;">
                            <div style="grid-column:1/-1;">
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Installation Site / Location</label>
                                <input type="text" name="inst_site" class="form-control" placeholder="e.g. Adlife plaza Basement, Ngong Road" style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px;">
                            </div>
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Installation Date</label>
                                <input type="date" name="inst_date" class="form-control" value="<?= date('Y-m-d') ?>" style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px; font-weight:600;">
                            </div>
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Technician</label>
                                <input type="text" name="inst_technician" class="form-control" value="<?= htmlspecialchars($staff['full_name']) ?>" style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px; font-weight:600;">
                            </div>
                            <div>
                                <label style="display:block; font-size:0.72rem; font-weight:600; color:var(--gray-500); margin-bottom:5px; text-transform:uppercase; letter-spacing:0.3px;">Notes</label>
                                <textarea name="inst_notes" class="form-control" rows="1" placeholder="Any additional notes..." style="border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px; resize:vertical;"></textarea>
                            </div>
                        </div>
                    </div>

                    <!-- Submit Footer -->
                    <div style="padding:1.25rem 1.75rem; background:var(--gray-50); display:flex; align-items:center; justify-content:space-between;">
                        <span style="font-size:0.72rem; color:var(--gray-400);"><i class="fas fa-info-circle" style="margin-right:4px;"></i> Fields marked <span style="color:#ef4444;">*</span> are required</span>
                        <button type="submit" style="background:linear-gradient(135deg,#2563eb,#1d4ed8); color:white; border:none; padding:12px 28px; border-radius:12px; font-size:0.85rem; font-weight:700; cursor:pointer; display:flex; align-items:center; gap:8px; transition:all 0.2s ease; box-shadow:0 4px 12px rgba(37,99,235,0.3);" onmouseenter="this.style.transform='translateY(-1px)';this.style.boxShadow='0 6px 16px rgba(37,99,235,0.4)'" onmouseleave="this.style.transform='translateY(0)';this.style.boxShadow='0 4px 12px rgba(37,99,235,0.3)'">
                            <i class="fas fa-save"></i> Record Installation
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Technician EOD Report -->
        <div class="page-section" id="page-tech-eod">
            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#1e3a5f 0%,#2d5a8e 50%,#3a7bc8 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.06);"></div>
                <div style="position:absolute; bottom:-40px; right:60px; width:100px; height:100px; border-radius:50%; background:rgba(255,255,255,0.04);"></div>
                <div style="display:flex; align-items:center; gap:16px; position:relative; z-index:1;">
                    <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                        <i class="fas fa-clipboard-check" style="font-size:1.5rem; color:white;"></i>
                    </div>
                    <div>
                        <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">Technician EOD Report</h1>
                        <p style="color:rgba(255,255,255,0.7); font-size:0.82rem; margin:4px 0 0;">Submit your end-of-day field report — <?= date('l, F j, Y') ?></p>
                    </div>
                </div>
            </div>

            <?php if ($trackMsg): ?><div class="alert alert-success" style="border-radius:12px; border-left:4px solid var(--success); animation: fadeIn 0.3s ease;"><?= $trackMsg ?></div><?php endif; ?>
            <?php if ($trackError): ?><div class="alert alert-danger" style="border-radius:12px; border-left:4px solid var(--danger); animation: fadeIn 0.3s ease;"><?= $trackError ?></div><?php endif; ?>

            <div>
                <?php if ($todayTechEod): ?>
                <div style="display:flex; align-items:center; gap:12px; background:linear-gradient(135deg,#ecfdf5,#d1fae5); border:1px solid #6ee7b7; border-radius:12px; padding:14px 20px; margin-bottom:1.25rem;">
                    <div style="width:36px; height:36px; border-radius:50%; background:#10b981; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                        <i class="fas fa-check" style="color:white; font-size:0.85rem;"></i>
                    </div>
                    <div>
                        <div style="font-weight:700; font-size:0.85rem; color:#065f46;">Today's report already submitted</div>
                        <div style="font-size:0.75rem; color:#047857;">Submitting again will <strong>update</strong> the existing one.</div>
                    </div>
                </div>
                <?php endif; ?>

                <form method="POST">
                    <input type="hidden" name="action" value="submit_tech_eod">
                    <?= csrfTokenField() ?>

                    <!-- Report Date -->
                    <div style="margin-bottom:1.5rem;">
                        <label style="display:block; font-size:0.78rem; font-weight:600; color:var(--gray-600); margin-bottom:6px; text-transform:uppercase; letter-spacing:0.5px;">
                            <i class="fas fa-calendar-day" style="color:var(--primary); margin-right:4px;"></i> Report Date
                        </label>
                        <input type="date" name="teod_date" class="form-control" value="<?= date('Y-m-d') ?>" style="max-width:200px; border-radius:10px; border:2px solid var(--gray-200); padding:10px 14px; font-weight:600;">
                    </div>

                    <!-- Daily Summary Section -->
                    <div style="background:white; border:1px solid var(--gray-100); border-radius:16px; padding:1.5rem; margin-bottom:1.5rem; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                        <div style="display:flex; align-items:center; gap:10px; margin-bottom:1.25rem;">
                            <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#3b82f6,#1d4ed8); display:flex; align-items:center; justify-content:center;">
                                <i class="fas fa-chart-bar" style="color:white; font-size:0.8rem;"></i>
                            </div>
                            <h3 style="font-size:0.95rem; font-weight:700; color:var(--gray-800); margin:0;">Daily Summary</h3>
                        </div>

                        <div style="display:grid; grid-template-columns:repeat(7, 1fr); gap:12px;">
                            <?php
                            $summaryFields = [
                                ['name'=>'teod_installations','label'=>'Installations','icon'=>'satellite-dish','color'=>'#3b82f6','key'=>'installations_done'],
                                ['name'=>'teod_removals','label'=>'Removals','icon'=>'screwdriver-wrench','color'=>'#f59e0b','key'=>'removals_done'],
                                ['name'=>'teod_repairs','label'=>'Repairs','icon'=>'wrench','color'=>'#ef4444','key'=>'repairs_done'],
                                ['name'=>'teod_inspections','label'=>'Inspections','icon'=>'magnifying-glass','color'=>'#8b5cf6','key'=>'inspections_done'],
                                ['name'=>'teod_immobilizers','label'=>'Immobilizers','icon'=>'lock','color'=>'#10b981','key'=>'immobilizers_installed'],
                                ['name'=>'teod_vehicles_checked','label'=>'Vehicles Checked','icon'=>'car','color'=>'#06b6d4','key'=>'vehicles_checked'],
                                ['name'=>'teod_mileage','label'=>'Mileage (km)','icon'=>'road','color'=>'#6366f1','key'=>'mileage_covered'],
                            ];
                            foreach ($summaryFields as $sf): ?>
                            <div style="background:<?= $sf['color'] ?>08; border:1.5px solid <?= $sf['color'] ?>20; border-radius:12px; padding:14px; text-align:center; transition:all 0.2s ease; display:flex; flex-direction:column; align-items:center;" onmouseenter="this.style.transform='translateY(-2px)'; this.style.boxShadow='0 4px 12px <?= $sf['color'] ?>15';" onmouseleave="this.style.transform='none'; this.style.boxShadow='none';">
                                <div style="width:30px; height:30px; border-radius:8px; background:<?= $sf['color'] ?>15; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                    <i class="fas fa-<?= $sf['icon'] ?>" style="font-size:0.75rem; color:<?= $sf['color'] ?>;"></i>
                                </div>
                                <label style="display:flex; align-items:center; justify-content:center; font-size:0.65rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin:8px 0 6px; min-height:24px; line-height:1.2;"><?= $sf['label'] ?></label>
                                <input type="number" name="<?= $sf['name'] ?>" class="form-control" min="0" <?= $sf['name']==='teod_mileage'?'step="0.1"':'' ?> value="<?= $todayTechEod[$sf['key']] ?? 0 ?>" style="text-align:center; font-size:1.1rem; font-weight:700; border:2px solid <?= $sf['color'] ?>25; border-radius:10px; padding:8px; background:white; color:var(--gray-800); width:100%; margin-top:auto;">
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Job Details Section -->
                    <div style="background:white; border:1px solid var(--gray-100); border-radius:16px; padding:1.5rem; margin-bottom:1.5rem; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem;">
                            <div style="display:flex; align-items:center; gap:10px;">
                                <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#f59e0b,#d97706); display:flex; align-items:center; justify-content:center;">
                                    <i class="fas fa-car" style="color:white; font-size:0.8rem;"></i>
                                </div>
                                <h3 style="font-size:0.95rem; font-weight:700; color:var(--gray-800); margin:0;">Job Details</h3>
                            </div>
                            <button type="button" onclick="addTechJobEntry()" style="display:inline-flex; align-items:center; gap:6px; background:linear-gradient(135deg,#f59e0b,#d97706); color:white; border:none; padding:8px 16px; border-radius:10px; font-size:0.78rem; font-weight:600; cursor:pointer; font-family:inherit; transition:all 0.2s ease; box-shadow:0 2px 8px rgba(245,158,11,0.3);" onmouseenter="this.style.transform='translateY(-1px)'; this.style.boxShadow='0 4px 12px rgba(245,158,11,0.4)';" onmouseleave="this.style.transform='none'; this.style.boxShadow='0 2px 8px rgba(245,158,11,0.3)';">
                                <i class="fas fa-plus"></i> Add Job
                            </button>
                        </div>
                        <input type="hidden" name="teod_entry_count" id="teod_entry_count" value="0">
                        <div id="tech-job-entries">
                            <div style="text-align:center; padding:2rem; color:var(--gray-400); border:2px dashed var(--gray-200); border-radius:12px;" id="tech-jobs-empty">
                                <i class="fas fa-briefcase" style="font-size:1.5rem; margin-bottom:8px; display:block; opacity:0.5;"></i>
                                <p style="font-size:0.8rem; margin:0;">Click <strong>"+ Add Job"</strong> to log field work</p>
                            </div>
                        </div>
                    </div>

                    <!-- Additional Info Section -->
                    <div style="background:white; border:1px solid var(--gray-100); border-radius:16px; padding:1.5rem; margin-bottom:1.5rem; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                        <div style="display:flex; align-items:center; gap:10px; margin-bottom:1.25rem;">
                            <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#8b5cf6,#6d28d9); display:flex; align-items:center; justify-content:center;">
                                <i class="fas fa-sticky-note" style="color:white; font-size:0.8rem;"></i>
                            </div>
                            <h3 style="font-size:0.95rem; font-weight:700; color:var(--gray-800); margin:0;">Additional Info</h3>
                        </div>

                        <?php
                        $infoFields = [
                            ['name'=>'teod_areas','label'=>'Areas Visited','icon'=>'map-marker-alt','color'=>'#3b82f6','bg'=>'#eff6ff','ph'=>'Areas/locations visited today...','key'=>'areas_visited'],
                            ['name'=>'teod_challenges','label'=>'Challenges','icon'=>'exclamation-triangle','color'=>'#ef4444','bg'=>'#fef2f2','ph'=>'Any challenges faced...','key'=>'challenges'],
                            ['name'=>'teod_pending','label'=>'Pending Tasks','icon'=>'clock','color'=>'#f59e0b','bg'=>'#fffbeb','ph'=>'Tasks still pending...','key'=>'pending_tasks'],
                            ['name'=>'teod_plan','label'=>'Next Day Plan','icon'=>'clipboard-list','color'=>'#10b981','bg'=>'#ecfdf5','ph'=>'Plan for tomorrow...','key'=>'next_day_plan'],
                        ];
                        ?>
                        <!-- 2x2 card grid -->
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px; margin-bottom:14px;">
                            <?php foreach ($infoFields as $inf): ?>
                            <div style="background:<?= $inf['bg'] ?>; border:1.5px solid <?= $inf['color'] ?>20; border-radius:14px; padding:16px; transition:all 0.2s ease;" onmouseenter="this.style.borderColor='<?= $inf['color'] ?>50'; this.style.boxShadow='0 4px 14px <?= $inf['color'] ?>12';" onmouseleave="this.style.borderColor='<?= $inf['color'] ?>20'; this.style.boxShadow='none';">
                                <div style="display:flex; align-items:center; gap:8px; margin-bottom:10px;">
                                    <div style="width:28px; height:28px; border-radius:8px; background:<?= $inf['color'] ?>; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                        <i class="fas fa-<?= $inf['icon'] ?>" style="color:white; font-size:0.65rem;"></i>
                                    </div>
                                    <span style="font-size:0.8rem; font-weight:700; color:<?= $inf['color'] ?>;"><?= $inf['label'] ?></span>
                                </div>
                                <textarea name="<?= $inf['name'] ?>" class="form-control" rows="3" placeholder="<?= $inf['ph'] ?>" style="width:100%; border-radius:10px; border:1.5px solid <?= $inf['color'] ?>25; padding:10px 14px; font-size:0.82rem; resize:vertical; background:white; transition:border-color 0.2s ease, box-shadow 0.2s ease;" onfocus="this.style.borderColor='<?= $inf['color'] ?>'; this.style.boxShadow='0 0 0 3px <?= $inf['color'] ?>15';" onblur="this.style.borderColor='<?= $inf['color'] ?>25'; this.style.boxShadow='none';"><?= htmlspecialchars($todayTechEod[$inf['key']] ?? '') ?></textarea>
                            </div>
                            <?php endforeach; ?>
                        </div>

                        <!-- General Notes — full width -->
                        <div style="background:#f5f3ff; border:1.5px solid #6366f120; border-radius:14px; padding:16px; transition:all 0.2s ease;" onmouseenter="this.style.borderColor='#6366f150'; this.style.boxShadow='0 4px 14px #6366f112';" onmouseleave="this.style.borderColor='#6366f120'; this.style.boxShadow='none';">
                            <div style="display:flex; align-items:center; gap:8px; margin-bottom:10px;">
                                <div style="width:28px; height:28px; border-radius:8px; background:#6366f1; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                    <i class="fas fa-pen-fancy" style="color:white; font-size:0.65rem;"></i>
                                </div>
                                <span style="font-size:0.8rem; font-weight:700; color:#6366f1;">General Notes</span>
                            </div>
                            <textarea name="teod_notes" class="form-control" rows="3" placeholder="Any other notes..." style="width:100%; border-radius:10px; border:1.5px solid #6366f125; padding:10px 14px; font-size:0.82rem; resize:vertical; background:white; transition:border-color 0.2s ease, box-shadow 0.2s ease;" onfocus="this.style.borderColor='#6366f1'; this.style.boxShadow='0 0 0 3px #6366f115';" onblur="this.style.borderColor='#6366f125'; this.style.boxShadow='none';"><?= htmlspecialchars($todayTechEod['notes'] ?? '') ?></textarea>
                        </div>
                    </div>

                    <!-- Submit Button -->
                    <div style="display:flex; justify-content:flex-end; gap:12px; padding:0.5rem 0;">
                        <button type="submit" style="display:inline-flex; align-items:center; gap:8px; background:linear-gradient(135deg,#1e3a5f,#2d5a8e); color:white; border:none; padding:12px 28px; border-radius:12px; font-size:0.88rem; font-weight:700; cursor:pointer; font-family:inherit; transition:all 0.2s ease; box-shadow:0 4px 14px rgba(30,58,95,0.3);" onmouseenter="this.style.transform='translateY(-2px)'; this.style.boxShadow='0 6px 20px rgba(30,58,95,0.4)';" onmouseleave="this.style.transform='none'; this.style.boxShadow='0 4px 14px rgba(30,58,95,0.3)';">
                            <i class="fas fa-paper-plane"></i> <?= $todayTechEod ? 'Update EOD Report' : 'Submit EOD Report' ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- My Installations -->
        <div class="page-section" id="page-my-installations">

            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 50%,#2563eb 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.05);"></div>
                <div style="position:absolute; bottom:-50px; right:80px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,0.03);"></div>
                <div style="display:flex; align-items:center; justify-content:space-between; position:relative; z-index:1; flex-wrap:wrap; gap:16px;">
                    <div style="display:flex; align-items:center; gap:16px;">
                        <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-list-check" style="font-size:1.4rem; color:white;"></i>
                        </div>
                        <div>
                            <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">My Installations</h1>
                            <p style="color:rgba(255,255,255,0.65); font-size:0.82rem; margin:4px 0 0;">All installations you have recorded<?php if (!empty($myInstallations)): ?> — <?= count($myInstallations) ?> total<?php endif; ?></p>
                        </div>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <?php
                        $myInstByType = ['Wired'=>0,'Magnetic'=>0,'Advanced'=>0];
                        $myImmoCount = 0;
                        foreach ($myInstallations as $mi) {
                            $myInstByType[$mi['tracker_type']] = ($myInstByType[$mi['tracker_type']] ?? 0) + 1;
                            if ($mi['immobilizer_installed'] === 'Yes') $myImmoCount++;
                        }
                        ?>
                        <div style="background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); border-radius:10px; padding:10px 18px; text-align:center;">
                            <div style="font-size:0.62rem; text-transform:uppercase; letter-spacing:0.5px; color:rgba(255,255,255,0.6); font-weight:600;">Total</div>
                            <div style="font-size:1.3rem; font-weight:800; color:white;"><?= count($myInstallations) ?></div>
                        </div>
                        <div style="background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); border-radius:10px; padding:10px 18px; text-align:center;">
                            <div style="font-size:0.62rem; text-transform:uppercase; letter-spacing:0.5px; color:rgba(255,255,255,0.6); font-weight:600;">Immobilizers</div>
                            <div style="font-size:1.3rem; font-weight:800; color:#34d399;"><?= $myImmoCount ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Summary Cards -->
            <div style="display:grid; grid-template-columns:repeat(3, 1fr); gap:12px; margin-bottom:1.5rem;">
                <div style="background:linear-gradient(135deg,#eff6ff,#dbeafe); border:1.5px solid #93c5fd; border-radius:14px; padding:18px 16px; text-align:center; position:relative; overflow:hidden;">
                    <div style="position:absolute; top:-8px; right:-8px; width:40px; height:40px; border-radius:50%; background:rgba(59,130,246,0.1);"></div>
                    <i class="fas fa-wrench" style="font-size:1.1rem; color:#3b82f6; margin-bottom:8px; display:block;"></i>
                    <div style="font-size:1.5rem; font-weight:800; color:#1d4ed8;"><?= $myInstByType['Wired'] ?></div>
                    <div style="font-size:0.68rem; font-weight:600; color:#3b82f6; text-transform:uppercase; letter-spacing:0.3px; margin-top:2px;">Wired</div>
                </div>
                <div style="background:linear-gradient(135deg,#fffbeb,#fef3c7); border:1.5px solid #fcd34d; border-radius:14px; padding:18px 16px; text-align:center; position:relative; overflow:hidden;">
                    <div style="position:absolute; top:-8px; right:-8px; width:40px; height:40px; border-radius:50%; background:rgba(245,158,11,0.1);"></div>
                    <i class="fas fa-magnet" style="font-size:1.1rem; color:#f59e0b; margin-bottom:8px; display:block;"></i>
                    <div style="font-size:1.5rem; font-weight:800; color:#b45309;"><?= $myInstByType['Magnetic'] ?></div>
                    <div style="font-size:0.68rem; font-weight:600; color:#f59e0b; text-transform:uppercase; letter-spacing:0.3px; margin-top:2px;">Magnetic</div>
                </div>
                <div style="background:linear-gradient(135deg,#f5f3ff,#ede9fe); border:1.5px solid #a78bfa; border-radius:14px; padding:18px 16px; text-align:center; position:relative; overflow:hidden;">
                    <div style="position:absolute; top:-8px; right:-8px; width:40px; height:40px; border-radius:50%; background:rgba(139,92,246,0.1);"></div>
                    <i class="fas fa-microchip" style="font-size:1.1rem; color:#8b5cf6; margin-bottom:8px; display:block;"></i>
                    <div style="font-size:1.5rem; font-weight:800; color:#6d28d9;"><?= $myInstByType['Advanced'] ?></div>
                    <div style="font-size:0.68rem; font-weight:600; color:#8b5cf6; text-transform:uppercase; letter-spacing:0.3px; margin-top:2px;">Advanced</div>
                </div>
            </div>

            <!-- Records Table -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">

                <!-- Header + Search -->
                <div style="padding:1.25rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px;">
                    <div style="display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#3b82f6,#1d4ed8); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-list-ul" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <div>
                            <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Installation Records</h3>
                            <p style="font-size:0.7rem; color:var(--gray-500); margin:0;">Your submitted installations</p>
                        </div>
                    </div>
                    <?php if (!empty($myInstallations)): ?>
                    <div style="position:relative; min-width:260px;">
                        <i class="fas fa-search" style="position:absolute; left:14px; top:50%; transform:translateY(-50%); color:var(--gray-400); font-size:0.75rem;"></i>
                        <input type="text" id="instSearchMy" class="form-control" placeholder="Search reg, client, IMEI..." style="padding-left:38px; border-radius:10px; border:2px solid var(--gray-200); font-size:0.8rem; height:38px;" onkeyup="filterTable(this, 'myInstTable')">
                    </div>
                    <?php endif; ?>
                </div>

                <?php if (empty($myInstallations)): ?>
                <!-- Empty State -->
                <div style="padding:60px 30px; text-align:center;">
                    <div style="width:72px; height:72px; border-radius:50%; background:linear-gradient(135deg,#eff6ff,#dbeafe); display:inline-flex; align-items:center; justify-content:center; margin-bottom:16px;">
                        <i class="fas fa-satellite-dish" style="font-size:1.8rem; color:#3b82f6; opacity:0.7;"></i>
                    </div>
                    <h3 style="font-size:1rem; font-weight:700; color:var(--gray-700); margin:0 0 6px;">No Installations Yet</h3>
                    <p style="font-size:0.82rem; color:var(--gray-500); margin:0; max-width:380px; display:inline-block;">
                        Submit your first installation via <strong>New Installation</strong> and it will appear here.
                    </p>
                </div>
                <?php else: ?>
                <!-- Data Table -->
                <div style="overflow-x:auto;">
                    <table class="data-table" id="myInstTable" style="width:100%; border-collapse:collapse;">
                        <thead>
                            <tr style="background:var(--gray-50);">
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Date</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Reg No</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Vehicle</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Client</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Tracker</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">IMEI</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;">TL</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Site</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Immo</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $trackerColors = ['Wired'=>['#3b82f6','#eff6ff'],'Magnetic'=>['#f59e0b','#fffbeb'],'Advanced'=>['#8b5cf6','#f5f3ff']];
                            foreach ($myInstallations as $inst):
                                $tCol = $trackerColors[$inst['tracker_type']] ?? ['#6b7280','#f3f4f6'];
                            ?>
                            <tr style="border-bottom:1px solid var(--gray-100); transition:background 0.15s ease;" onmouseenter="this.style.background='var(--gray-50)'" onmouseleave="this.style.background='transparent'">
                                <td style="padding:11px 14px; white-space:nowrap; font-size:0.8rem; color:var(--gray-600);">
                                    <div style="font-weight:600;"><?= date('d M Y', strtotime($inst['installation_date'])) ?></div>
                                    <div style="font-size:0.62rem; color:var(--gray-400); margin-top:1px;"><?= date('l', strtotime($inst['installation_date'])) ?></div>
                                </td>
                                <td style="padding:11px 14px;">
                                    <span style="display:inline-block; background:#0f172a; color:#38bdf8; padding:4px 10px; border-radius:6px; font-size:0.76rem; font-weight:700; letter-spacing:0.5px; font-family:'Courier New',monospace;"><?= htmlspecialchars($inst['veh_reg_no']) ?></span>
                                </td>
                                <td style="padding:11px 14px; font-size:0.8rem;">
                                    <div style="font-weight:600; color:var(--gray-800);"><?= htmlspecialchars(trim($inst['vehicle_make'] . ' ' . $inst['vehicle_model'])) ?></div>
                                    <?php if (!empty($inst['vehicle_color'])): ?>
                                    <div style="font-size:0.66rem; color:var(--gray-400); margin-top:1px;"><?= htmlspecialchars($inst['vehicle_color']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="padding:11px 14px; font-size:0.8rem; font-weight:500; color:var(--gray-700); max-width:150px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="<?= htmlspecialchars($inst['client_name']) ?>"><?= htmlspecialchars($inst['client_name']) ?></td>
                                <td style="padding:11px 14px;">
                                    <span style="display:inline-block; background:<?= $tCol[1] ?>; color:<?= $tCol[0] ?>; border:1px solid <?= $tCol[0] ?>30; padding:3px 10px; border-radius:20px; font-size:0.7rem; font-weight:700;"><?= htmlspecialchars($inst['tracker_type']) ?></span>
                                </td>
                                <td style="padding:11px 14px; font-size:0.72rem; font-family:'Courier New',monospace; color:var(--gray-500); letter-spacing:0.3px;"><?= htmlspecialchars($inst['tracker_imei']) ?></td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <span style="display:inline-block; background:var(--gray-100); padding:3px 8px; border-radius:6px; font-size:0.73rem; font-weight:700; color:var(--gray-700);"><?= htmlspecialchars($inst['tracker_location']) ?></span>
                                </td>
                                <td style="padding:11px 14px; font-size:0.76rem; color:var(--gray-600); max-width:140px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="<?= htmlspecialchars($inst['installation_site']) ?>"><?= htmlspecialchars($inst['installation_site']) ?></td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <?php if ($inst['immobilizer_installed'] === 'Yes'): ?>
                                    <span style="display:inline-flex; align-items:center; justify-content:center; width:26px; height:26px; border-radius:50%; background:#ecfdf5; color:#10b981;"><i class="fas fa-check" style="font-size:0.6rem;"></i></span>
                                    <?php else: ?>
                                    <span style="display:inline-flex; align-items:center; justify-content:center; width:26px; height:26px; border-radius:50%; background:var(--gray-100); color:var(--gray-400);"><i class="fas fa-minus" style="font-size:0.5rem;"></i></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Footer -->
                <div style="padding:12px 1.5rem; border-top:1px solid var(--gray-100); display:flex; align-items:center; justify-content:space-between; background:var(--gray-50);">
                    <span style="font-size:0.72rem; color:var(--gray-500); font-weight:600;">
                        <i class="fas fa-layer-group" style="margin-right:4px; color:var(--gray-400);"></i> <?= count($myInstallations) ?> installation<?= count($myInstallations) !== 1 ? 's' : '' ?>
                    </span>
                    <span style="font-size:0.68rem; color:var(--gray-400);">
                        <i class="fas fa-clock" style="margin-right:3px;"></i> Updated on each submission
                    </span>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- My Tech EOD Reports -->
        <div class="page-section" id="page-my-tech-eods">

            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 50%,#2563eb 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.05);"></div>
                <div style="position:absolute; bottom:-50px; right:80px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,0.03);"></div>
                <div style="display:flex; align-items:center; justify-content:space-between; position:relative; z-index:1; flex-wrap:wrap; gap:16px;">
                    <div style="display:flex; align-items:center; gap:16px;">
                        <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-clock-rotate-left" style="font-size:1.4rem; color:white;"></i>
                        </div>
                        <div>
                            <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">My EOD Reports</h1>
                            <p style="color:rgba(255,255,255,0.65); font-size:0.82rem; margin:4px 0 0;">Your submitted end-of-day field reports<?php if (!empty($myTechEodReports)): ?> — <?= count($myTechEodReports) ?> total<?php endif; ?></p>
                        </div>
                    </div>
                    <?php
                    $myEodTotalInstalls = 0; $myEodTotalMileage = 0;
                    foreach ($myTechEodReports as $me) {
                        $myEodTotalInstalls += $me['installations_done'];
                        $myEodTotalMileage += $me['mileage_covered'];
                    }
                    ?>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <div style="background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); border-radius:10px; padding:10px 18px; text-align:center;">
                            <div style="font-size:0.62rem; text-transform:uppercase; letter-spacing:0.5px; color:rgba(255,255,255,0.6); font-weight:600;">Reports</div>
                            <div style="font-size:1.3rem; font-weight:800; color:white;"><?= count($myTechEodReports) ?></div>
                        </div>
                        <div style="background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); border-radius:10px; padding:10px 18px; text-align:center;">
                            <div style="font-size:0.62rem; text-transform:uppercase; letter-spacing:0.5px; color:rgba(255,255,255,0.6); font-weight:600;">Installs</div>
                            <div style="font-size:1.3rem; font-weight:800; color:#60a5fa;"><?= $myEodTotalInstalls ?></div>
                        </div>
                        <div style="background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); border-radius:10px; padding:10px 18px; text-align:center;">
                            <div style="font-size:0.62rem; text-transform:uppercase; letter-spacing:0.5px; color:rgba(255,255,255,0.6); font-weight:600;">Mileage</div>
                            <div style="font-size:1.3rem; font-weight:800; color:#34d399;"><?= number_format($myEodTotalMileage) ?> km</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Records Table -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">

                <!-- Header -->
                <div style="padding:1.25rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                    <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#3b82f6,#1d4ed8); display:flex; align-items:center; justify-content:center;">
                        <i class="fas fa-clipboard-list" style="color:white; font-size:0.75rem;"></i>
                    </div>
                    <div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Report History</h3>
                        <p style="font-size:0.7rem; color:var(--gray-500); margin:0;">All your daily field reports</p>
                    </div>
                </div>

                <?php if (empty($myTechEodReports)): ?>
                <div style="padding:60px 30px; text-align:center;">
                    <div style="width:72px; height:72px; border-radius:50%; background:linear-gradient(135deg,#eff6ff,#dbeafe); display:inline-flex; align-items:center; justify-content:center; margin-bottom:16px;">
                        <i class="fas fa-clipboard" style="font-size:1.8rem; color:#3b82f6; opacity:0.7;"></i>
                    </div>
                    <h3 style="font-size:1rem; font-weight:700; color:var(--gray-700); margin:0 0 6px;">No EOD Reports Yet</h3>
                    <p style="font-size:0.82rem; color:var(--gray-500); margin:0;">Submit your first report via <strong>Technician EOD Report</strong> and it will appear here.</p>
                </div>
                <?php else: ?>
                <div style="overflow-x:auto;">
                    <table class="data-table" style="width:100%; border-collapse:collapse;">
                        <thead>
                            <tr style="background:var(--gray-50);">
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Date</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;"><i class="fas fa-wrench" style="color:#3b82f6; margin-right:3px;"></i>Installs</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;"><i class="fas fa-arrow-rotate-left" style="color:#ef4444; margin-right:3px;"></i>Removals</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;"><i class="fas fa-screwdriver-wrench" style="color:#f59e0b; margin-right:3px;"></i>Repairs</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;"><i class="fas fa-magnifying-glass" style="color:#8b5cf6; margin-right:3px;"></i>Inspections</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;"><i class="fas fa-shield-alt" style="color:#10b981; margin-right:3px;"></i>Immo</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;"><i class="fas fa-road" style="color:#06b6d4; margin-right:3px;"></i>Mileage</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;">View</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($myTechEodReports as $teod): ?>
                            <tr style="border-bottom:1px solid var(--gray-100); transition:background 0.15s ease;" onmouseenter="this.style.background='var(--gray-50)'" onmouseleave="this.style.background='transparent'">
                                <td style="padding:11px 14px; white-space:nowrap; font-size:0.8rem; color:var(--gray-600);">
                                    <div style="font-weight:600;"><?= date('d M Y', strtotime($teod['report_date'])) ?></div>
                                    <div style="font-size:0.62rem; color:var(--gray-400);"><?= date('l', strtotime($teod['report_date'])) ?></div>
                                </td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <span style="display:inline-block; background:#eff6ff; color:#1d4ed8; padding:3px 10px; border-radius:8px; font-size:0.78rem; font-weight:700; min-width:28px;"><?= $teod['installations_done'] ?></span>
                                </td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $teod['removals_done'] ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $teod['repairs_done'] ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $teod['inspections_done'] ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $teod['immobilizers_installed'] ?></td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <span style="display:inline-block; background:#ecfdf5; color:#047857; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $teod['mileage_covered'] ?> km</span>
                                </td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <button onclick="viewTechEod(<?= $teod['id'] ?>)" title="View details" style="width:32px; height:32px; border-radius:8px; border:1.5px solid var(--gray-200); background:var(--white); color:var(--gray-500); cursor:pointer; display:inline-flex; align-items:center; justify-content:center; transition:all 0.15s ease;" onmouseenter="this.style.background='#eff6ff';this.style.color='#2563eb';this.style.borderColor='#93c5fd'" onmouseleave="this.style.background='var(--white)';this.style.color='var(--gray-500)';this.style.borderColor='var(--gray-200)'">
                                        <i class="fas fa-eye" style="font-size:0.7rem;"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Footer -->
                <div style="padding:12px 1.5rem; border-top:1px solid var(--gray-100); display:flex; align-items:center; justify-content:space-between; background:var(--gray-50);">
                    <span style="font-size:0.72rem; color:var(--gray-500); font-weight:600;">
                        <i class="fas fa-layer-group" style="margin-right:4px; color:var(--gray-400);"></i> <?= count($myTechEodReports) ?> report<?= count($myTechEodReports) !== 1 ? 's' : '' ?>
                    </span>
                    <span style="font-size:0.68rem; color:var(--gray-400);">
                        <i class="fas fa-clock" style="margin-right:3px;"></i> Updated on each submission
                    </span>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Installation Overview / Stats -->
        <div class="page-section" id="page-installation-overview">

            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 50%,#2563eb 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.05);"></div>
                <div style="position:absolute; bottom:-50px; right:80px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,0.03);"></div>
                <div style="display:flex; align-items:center; justify-content:space-between; position:relative; z-index:1; flex-wrap:wrap; gap:16px;">
                    <div style="display:flex; align-items:center; gap:16px;">
                        <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-chart-pie" style="font-size:1.4rem; color:white;"></i>
                        </div>
                        <div>
                            <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">Installation Overview</h1>
                            <p style="color:rgba(255,255,255,0.65); font-size:0.82rem; margin:4px 0 0;">Tracking department performance at a glance</p>
                        </div>
                    </div>
                </div>
            </div>

            <?php if ($installationStats && $installationStats['total_installations'] > 0): ?>
            <?php
                $total = max($installationStats['total_installations'], 1);
                $types = [
                    ['Wired', $installationStats['wired_count'], '#3b82f6', 'fas fa-wrench'],
                    ['Magnetic', $installationStats['magnetic_count'], '#f59e0b', 'fas fa-magnet'],
                    ['Advanced', $installationStats['advanced_count'], '#8b5cf6', 'fas fa-microchip'],
                ];
            ?>

            <!-- Summary Stats Row -->
            <div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:12px; margin-bottom:1.5rem;">
                <div style="background:linear-gradient(135deg,#eff6ff,#dbeafe); border:1.5px solid #93c5fd; border-radius:14px; padding:18px 16px; text-align:center; position:relative; overflow:hidden;">
                    <div style="position:absolute; top:-8px; right:-8px; width:40px; height:40px; border-radius:50%; background:rgba(59,130,246,0.1);"></div>
                    <i class="fas fa-satellite-dish" style="font-size:1.1rem; color:#3b82f6; margin-bottom:8px; display:block;"></i>
                    <div style="font-size:1.5rem; font-weight:800; color:#1d4ed8;"><?= number_format($installationStats['total_installations']) ?></div>
                    <div style="font-size:0.68rem; font-weight:600; color:#3b82f6; text-transform:uppercase; letter-spacing:0.3px; margin-top:2px;">Installations</div>
                </div>
                <div style="background:linear-gradient(135deg,#ecfdf5,#d1fae5); border:1.5px solid #6ee7b7; border-radius:14px; padding:18px 16px; text-align:center; position:relative; overflow:hidden;">
                    <div style="position:absolute; top:-8px; right:-8px; width:40px; height:40px; border-radius:50%; background:rgba(16,185,129,0.1);"></div>
                    <i class="fas fa-car" style="font-size:1.1rem; color:#10b981; margin-bottom:8px; display:block;"></i>
                    <div style="font-size:1.5rem; font-weight:800; color:#047857;"><?= number_format($installationStats['unique_vehicles']) ?></div>
                    <div style="font-size:0.68rem; font-weight:600; color:#10b981; text-transform:uppercase; letter-spacing:0.3px; margin-top:2px;">Vehicles</div>
                </div>
                <div style="background:linear-gradient(135deg,#f5f3ff,#ede9fe); border:1.5px solid #a78bfa; border-radius:14px; padding:18px 16px; text-align:center; position:relative; overflow:hidden;">
                    <div style="position:absolute; top:-8px; right:-8px; width:40px; height:40px; border-radius:50%; background:rgba(139,92,246,0.1);"></div>
                    <i class="fas fa-users" style="font-size:1.1rem; color:#8b5cf6; margin-bottom:8px; display:block;"></i>
                    <div style="font-size:1.5rem; font-weight:800; color:#6d28d9;"><?= number_format($installationStats['unique_clients']) ?></div>
                    <div style="font-size:0.68rem; font-weight:600; color:#8b5cf6; text-transform:uppercase; letter-spacing:0.3px; margin-top:2px;">Clients</div>
                </div>
                <div style="background:linear-gradient(135deg,#fdf2f8,#fce7f3); border:1.5px solid #f9a8d4; border-radius:14px; padding:18px 16px; text-align:center; position:relative; overflow:hidden;">
                    <div style="position:absolute; top:-8px; right:-8px; width:40px; height:40px; border-radius:50%; background:rgba(236,72,153,0.1);"></div>
                    <i class="fas fa-shield-alt" style="font-size:1.1rem; color:#ec4899; margin-bottom:8px; display:block;"></i>
                    <div style="font-size:1.5rem; font-weight:800; color:#be185d;"><?= number_format($installationStats['immobilizer_count']) ?></div>
                    <div style="font-size:0.68rem; font-weight:600; color:#ec4899; text-transform:uppercase; letter-spacing:0.3px; margin-top:2px;">Immobilizers</div>
                </div>
            </div>

            <!-- Tracker Type Breakdown + Trend Chart -->
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px; margin-bottom:1.5rem;">
                <!-- Tracker Types Card -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                    <div style="padding:1.25rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#6366f1,#8b5cf6); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-chart-pie" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Tracker Types</h3>
                    </div>
                    <div style="padding:1.5rem;">
                        <!-- Donut Charts -->
                        <div style="display:flex; justify-content:center; gap:28px; margin-bottom:22px;">
                            <?php foreach ($types as $t):
                                $pct = round(($t[1] / $total) * 100, 1);
                            ?>
                            <div style="text-align:center;">
                                <div style="width:68px; height:68px; border-radius:50%; background:conic-gradient(<?= $t[2] ?> 0% <?= $pct ?>%, var(--gray-100) <?= $pct ?>% 100%); display:flex; align-items:center; justify-content:center; margin:0 auto 8px;">
                                    <div style="width:46px; height:46px; border-radius:50%; background:var(--white); display:flex; align-items:center; justify-content:center; font-size:0.72rem; font-weight:800; color:<?= $t[2] ?>;">
                                        <?= $pct ?>%
                                    </div>
                                </div>
                                <div style="font-size:0.72rem; font-weight:700; color:var(--gray-800);"><?= $t[0] ?></div>
                                <div style="font-size:0.65rem; color:var(--gray-500);"><?= number_format($t[1]) ?> units</div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <!-- Progress Bars -->
                        <div style="display:flex; flex-direction:column; gap:14px;">
                            <?php foreach ($types as $t):
                                $pct = round(($t[1] / $total) * 100, 1);
                            ?>
                            <div>
                                <div style="display:flex; justify-content:space-between; align-items:center; font-size:0.78rem; margin-bottom:6px;">
                                    <span style="font-weight:600; display:flex; align-items:center; gap:6px; color:var(--gray-700);">
                                        <i class="<?= $t[3] ?>" style="color:<?= $t[2] ?>; font-size:0.7rem;"></i> <?= $t[0] ?>
                                    </span>
                                    <span style="color:var(--gray-500); font-weight:500; font-size:0.75rem;"><?= number_format($t[1]) ?> <span style="opacity:0.6;">(<?= $pct ?>%)</span></span>
                                </div>
                                <div style="height:8px; background:var(--gray-100); border-radius:99px; overflow:hidden;">
                                    <div style="height:100%; width:<?= $pct ?>%; background:linear-gradient(90deg, <?= $t[2] ?>, <?= $t[2] ?>cc); border-radius:99px; transition:width 0.6s ease;"></div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <?php if ($hasInstallationData): ?>
                <!-- Trend Chart Card -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                    <div style="padding:1.25rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; justify-content:space-between;">
                        <div style="display:flex; align-items:center; gap:10px;">
                            <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#3b82f6,#06b6d4); display:flex; align-items:center; justify-content:center;">
                                <i class="fas fa-chart-line" style="color:white; font-size:0.75rem;"></i>
                            </div>
                            <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Installation Trend</h3>
                        </div>
                        <span style="font-size:0.68rem; color:var(--gray-400); font-weight:600;">Last 6 months</span>
                    </div>
                    <div style="padding:1.25rem 1.5rem;">
                        <canvas id="installTrendChart" height="210"></canvas>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <!-- Technician Leaderboard -->
            <?php if ($isTrackMgr && !empty($techLeaderboard)): ?>
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                <div style="padding:1.25rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; justify-content:space-between;">
                    <div style="display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#f59e0b,#ef4444); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-trophy" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Technician Leaderboard</h3>
                    </div>
                    <span style="font-size:0.68rem; color:var(--gray-400); font-weight:600;"><?= date('Y') ?> rankings</span>
                </div>
                <div style="overflow-x:auto;">
                    <table class="data-table" style="width:100%; border-collapse:collapse; margin:0;">
                        <thead>
                            <tr style="background:var(--gray-50);">
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); width:50px;">Rank</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200);">Technician</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);">Total</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-wrench" style="color:#3b82f6; font-size:0.65rem;" title="Wired"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-magnet" style="color:#f59e0b; font-size:0.65rem;" title="Magnetic"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-microchip" style="color:#8b5cf6; font-size:0.65rem;" title="Advanced"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-shield-alt" style="color:#ef4444; font-size:0.65rem;" title="Immobilizers"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-car" style="color:#10b981; font-size:0.65rem;" title="Vehicles"></i></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $rank = 1; foreach ($techLeaderboard as $tl):
                                $rowBg = $rank === 1 ? 'background:rgba(245,158,11,0.05);' : ($rank === 2 ? 'background:rgba(156,163,175,0.05);' : ($rank === 3 ? 'background:rgba(180,83,9,0.04);' : ''));
                            ?>
                            <tr style="border-bottom:1px solid var(--gray-100); <?= $rowBg ?> transition:background 0.15s ease;" onmouseenter="this.style.background='var(--gray-50)'" onmouseleave="this.style.background='<?= $rowBg ? str_replace(';','',$rowBg) : 'transparent' ?>'">
                                <td style="padding:11px 14px; text-align:center;">
                                    <?php if ($rank <= 3): ?>
                                    <span style="display:inline-flex; align-items:center; justify-content:center; width:28px; height:28px; border-radius:50%; font-size:0.78rem; font-weight:800; <?= $rank === 1 ? 'background:linear-gradient(135deg,#fbbf24,#f59e0b); color:#fff;' : ($rank === 2 ? 'background:linear-gradient(135deg,#d1d5db,#9ca3af); color:#fff;' : 'background:linear-gradient(135deg,#d97706,#b45309); color:#fff;') ?>">
                                        <?= $rank ?>
                                    </span>
                                    <?php else: ?>
                                    <span style="color:var(--gray-400); font-weight:600; font-size:0.82rem;"><?= $rank ?></span>
                                    <?php endif; ?>
                                </td>
                                <td style="padding:11px 14px;">
                                    <div style="display:flex; align-items:center; gap:10px;">
                                        <div style="width:30px; height:30px; border-radius:50%; background:linear-gradient(135deg,#1e3a5f,#2d5a8e); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                            <span style="color:white; font-size:0.6rem; font-weight:700;"><?= strtoupper(substr($tl['technician_name'] ?: '?', 0, 2)) ?></span>
                                        </div>
                                        <span style="font-size:0.82rem; font-weight:700; color:var(--gray-800);"><?= htmlspecialchars($tl['technician_name'] ?: 'Unknown') ?></span>
                                    </div>
                                </td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <span style="display:inline-block; background:linear-gradient(135deg,#2563eb,#1d4ed8); color:#fff; padding:3px 12px; border-radius:10px; font-size:0.75rem; font-weight:700;"><?= $tl['total'] ?></span>
                                </td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tl['wired'] ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tl['magnetic'] ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tl['advanced'] ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tl['immobilizers'] ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tl['vehicles'] ?></td>
                            </tr>
                            <?php $rank++; endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>

            <?php else: ?>
            <!-- Empty State -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                <div style="padding:60px 30px; text-align:center;">
                    <div style="width:72px; height:72px; border-radius:50%; background:linear-gradient(135deg,#eff6ff,#dbeafe); display:inline-flex; align-items:center; justify-content:center; margin-bottom:16px;">
                        <i class="fas fa-chart-bar" style="font-size:1.8rem; color:#3b82f6; opacity:0.7;"></i>
                    </div>
                    <h3 style="font-size:1rem; font-weight:700; color:var(--gray-700); margin:0 0 6px;">No Installation Data Yet</h3>
                    <p style="font-size:0.82rem; color:var(--gray-500); margin:0;">Installations will appear here once technicians start recording them.</p>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- All Installations (Manager view) -->
        <?php if ($isTrackMgr): ?>
        <?php
        // Compute summary stats for all installations
        $totalInst = count($allInstallations);
        $instByType = ['Wired'=>0, 'Magnetic'=>0, 'Advanced'=>0];
        $instByTech = [];
        $immoCount = 0;
        $thisMonthCount = 0;
        $currentMonth = date('Y-m');
        foreach ($allInstallations as $ai) {
            $instByType[$ai['tracker_type']] = ($instByType[$ai['tracker_type']] ?? 0) + 1;
            $tn = $ai['technician_name'] ?? 'Unknown';
            $instByTech[$tn] = ($instByTech[$tn] ?? 0) + 1;
            if ($ai['immobilizer_installed'] === 'Yes') $immoCount++;
            if (substr($ai['installation_date'],0,7) === $currentMonth) $thisMonthCount++;
        }
        arsort($instByTech);
        $topTech = array_slice($instByTech, 0, 3, true);
        ?>
        <div class="page-section" id="page-all-installations">

            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 50%,#2563eb 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.05);"></div>
                <div style="position:absolute; bottom:-50px; right:80px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,0.03);"></div>
                <div style="display:flex; align-items:center; justify-content:space-between; position:relative; z-index:1; flex-wrap:wrap; gap:16px;">
                    <div style="display:flex; align-items:center; gap:16px;">
                        <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-database" style="font-size:1.4rem; color:white;"></i>
                        </div>
                        <div>
                            <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">All Installations</h1>
                            <p style="color:rgba(255,255,255,0.65); font-size:0.82rem; margin:4px 0 0;">Complete installation database<?php if ($totalInst > 0): ?> — <?= number_format($totalInst) ?> records<?php endif; ?></p>
                        </div>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <div style="background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); border-radius:10px; padding:10px 18px; text-align:center;">
                            <div style="font-size:0.62rem; text-transform:uppercase; letter-spacing:0.5px; color:rgba(255,255,255,0.6); font-weight:600;">Total</div>
                            <div style="font-size:1.3rem; font-weight:800; color:white;"><?= $totalInst ?></div>
                        </div>
                        <div style="background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); border-radius:10px; padding:10px 18px; text-align:center;">
                            <div style="font-size:0.62rem; text-transform:uppercase; letter-spacing:0.5px; color:rgba(255,255,255,0.6); font-weight:600;">This Month</div>
                            <div style="font-size:1.3rem; font-weight:800; color:#60a5fa;"><?= $thisMonthCount ?></div>
                        </div>
                        <div style="background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); border-radius:10px; padding:10px 18px; text-align:center;">
                            <div style="font-size:0.62rem; text-transform:uppercase; letter-spacing:0.5px; color:rgba(255,255,255,0.6); font-weight:600;">Immobilizers</div>
                            <div style="font-size:1.3rem; font-weight:800; color:#34d399;"><?= $immoCount ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Summary Cards Row -->
            <div style="display:grid; grid-template-columns:repeat(5, 1fr); gap:12px; margin-bottom:1.5rem;">
                <!-- Wired -->
                <div style="background:linear-gradient(135deg,#eff6ff,#dbeafe); border:1.5px solid #93c5fd; border-radius:14px; padding:18px 16px; text-align:center; position:relative; overflow:hidden;">
                    <div style="position:absolute; top:-8px; right:-8px; width:40px; height:40px; border-radius:50%; background:rgba(59,130,246,0.1);"></div>
                    <i class="fas fa-wrench" style="font-size:1.1rem; color:#3b82f6; margin-bottom:8px; display:block;"></i>
                    <div style="font-size:1.5rem; font-weight:800; color:#1d4ed8;"><?= $instByType['Wired'] ?></div>
                    <div style="font-size:0.68rem; font-weight:600; color:#3b82f6; text-transform:uppercase; letter-spacing:0.3px; margin-top:2px;">Wired</div>
                </div>
                <!-- Magnetic -->
                <div style="background:linear-gradient(135deg,#fffbeb,#fef3c7); border:1.5px solid #fcd34d; border-radius:14px; padding:18px 16px; text-align:center; position:relative; overflow:hidden;">
                    <div style="position:absolute; top:-8px; right:-8px; width:40px; height:40px; border-radius:50%; background:rgba(245,158,11,0.1);"></div>
                    <i class="fas fa-magnet" style="font-size:1.1rem; color:#f59e0b; margin-bottom:8px; display:block;"></i>
                    <div style="font-size:1.5rem; font-weight:800; color:#b45309;"><?= $instByType['Magnetic'] ?></div>
                    <div style="font-size:0.68rem; font-weight:600; color:#f59e0b; text-transform:uppercase; letter-spacing:0.3px; margin-top:2px;">Magnetic</div>
                </div>
                <!-- Advanced -->
                <div style="background:linear-gradient(135deg,#f5f3ff,#ede9fe); border:1.5px solid #a78bfa; border-radius:14px; padding:18px 16px; text-align:center; position:relative; overflow:hidden;">
                    <div style="position:absolute; top:-8px; right:-8px; width:40px; height:40px; border-radius:50%; background:rgba(139,92,246,0.1);"></div>
                    <i class="fas fa-microchip" style="font-size:1.1rem; color:#8b5cf6; margin-bottom:8px; display:block;"></i>
                    <div style="font-size:1.5rem; font-weight:800; color:#6d28d9;"><?= $instByType['Advanced'] ?></div>
                    <div style="font-size:0.68rem; font-weight:600; color:#8b5cf6; text-transform:uppercase; letter-spacing:0.3px; margin-top:2px;">Advanced</div>
                </div>
                <!-- Immobilizers -->
                <div style="background:linear-gradient(135deg,#ecfdf5,#d1fae5); border:1.5px solid #6ee7b7; border-radius:14px; padding:18px 16px; text-align:center; position:relative; overflow:hidden;">
                    <div style="position:absolute; top:-8px; right:-8px; width:40px; height:40px; border-radius:50%; background:rgba(16,185,129,0.1);"></div>
                    <i class="fas fa-shield-alt" style="font-size:1.1rem; color:#10b981; margin-bottom:8px; display:block;"></i>
                    <div style="font-size:1.5rem; font-weight:800; color:#047857;"><?= $immoCount ?></div>
                    <div style="font-size:0.68rem; font-weight:600; color:#10b981; text-transform:uppercase; letter-spacing:0.3px; margin-top:2px;">Immobilizers</div>
                </div>
                <!-- Technicians -->
                <div style="background:linear-gradient(135deg,#fdf2f8,#fce7f3); border:1.5px solid #f9a8d4; border-radius:14px; padding:18px 16px; text-align:center; position:relative; overflow:hidden;">
                    <div style="position:absolute; top:-8px; right:-8px; width:40px; height:40px; border-radius:50%; background:rgba(236,72,153,0.1);"></div>
                    <i class="fas fa-users-cog" style="font-size:1.1rem; color:#ec4899; margin-bottom:8px; display:block;"></i>
                    <div style="font-size:1.5rem; font-weight:800; color:#be185d;"><?= count($instByTech) ?></div>
                    <div style="font-size:0.68rem; font-weight:600; color:#ec4899; text-transform:uppercase; letter-spacing:0.3px; margin-top:2px;">Technicians</div>
                </div>
            </div>

            <!-- Records Section -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">

                <!-- Section Header + Search -->
                <div style="padding:1.25rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:12px;">
                    <div style="display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#3b82f6,#1d4ed8); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-list-ul" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <div>
                            <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Installation Records</h3>
                            <p style="font-size:0.7rem; color:var(--gray-500); margin:0;">Submitted by technicians via New Installation form</p>
                        </div>
                    </div>
                    <?php if ($totalInst > 0): ?>
                    <div style="position:relative; min-width:260px;">
                        <i class="fas fa-search" style="position:absolute; left:14px; top:50%; transform:translateY(-50%); color:var(--gray-400); font-size:0.75rem;"></i>
                        <input type="text" id="instSearchAll" class="form-control" placeholder="Search reg, client, technician..." style="padding-left:38px; border-radius:10px; border:2px solid var(--gray-200); font-size:0.8rem; height:38px;" onkeyup="filterTable(this, 'allInstTable')">
                    </div>
                    <?php endif; ?>
                </div>

                <?php if ($totalInst === 0): ?>
                <!-- Empty State -->
                <div style="padding:60px 30px; text-align:center;">
                    <div style="width:72px; height:72px; border-radius:50%; background:linear-gradient(135deg,#eff6ff,#dbeafe); display:inline-flex; align-items:center; justify-content:center; margin-bottom:16px;">
                        <i class="fas fa-satellite-dish" style="font-size:1.8rem; color:#3b82f6; opacity:0.7;"></i>
                    </div>
                    <h3 style="font-size:1rem; font-weight:700; color:var(--gray-700); margin:0 0 6px;">No Installations Yet</h3>
                    <p style="font-size:0.82rem; color:var(--gray-500); margin:0; max-width:380px; display:inline-block;">
                        Records will appear here as technicians submit installations via the <strong>New Installation</strong> form.
                    </p>
                    <div style="margin-top:20px; display:flex; align-items:center; justify-content:center; gap:20px;">
                        <div style="display:flex; align-items:center; gap:6px; color:var(--gray-400); font-size:0.72rem;">
                            <i class="fas fa-arrow-right" style="font-size:0.55rem;"></i> Vehicle details
                        </div>
                        <div style="display:flex; align-items:center; gap:6px; color:var(--gray-400); font-size:0.72rem;">
                            <i class="fas fa-arrow-right" style="font-size:0.55rem;"></i> Tracker & IMEI
                        </div>
                        <div style="display:flex; align-items:center; gap:6px; color:var(--gray-400); font-size:0.72rem;">
                            <i class="fas fa-arrow-right" style="font-size:0.55rem;"></i> Client info
                        </div>
                    </div>
                </div>
                <?php else: ?>
                <!-- Data Table -->
                <div style="overflow-x:auto;">
                    <table class="data-table" id="allInstTable" style="width:100%; border-collapse:collapse;">
                        <thead>
                            <tr style="background:var(--gray-50);">
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Date</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Reg No</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Vehicle</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Client</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Tracker</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">IMEI</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Immo</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Technician</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $trackerColors = ['Wired'=>['#3b82f6','#eff6ff'],'Magnetic'=>['#f59e0b','#fffbeb'],'Advanced'=>['#8b5cf6','#f5f3ff']];
                            foreach ($allInstallations as $inst):
                                $tCol = $trackerColors[$inst['tracker_type']] ?? ['#6b7280','#f3f4f6'];
                            ?>
                            <tr style="border-bottom:1px solid var(--gray-100); transition:background 0.15s ease;" onmouseenter="this.style.background='var(--gray-50)'" onmouseleave="this.style.background='transparent'">
                                <td style="padding:11px 14px; white-space:nowrap; font-size:0.8rem; color:var(--gray-600);">
                                    <div style="font-weight:600;"><?= date('d M Y', strtotime($inst['installation_date'])) ?></div>
                                    <div style="font-size:0.62rem; color:var(--gray-400); margin-top:1px;"><?= date('l', strtotime($inst['installation_date'])) ?></div>
                                </td>
                                <td style="padding:11px 14px;">
                                    <span style="display:inline-block; background:#0f172a; color:#38bdf8; padding:4px 10px; border-radius:6px; font-size:0.76rem; font-weight:700; letter-spacing:0.5px; font-family:'Courier New',monospace;"><?= htmlspecialchars($inst['veh_reg_no']) ?></span>
                                </td>
                                <td style="padding:11px 14px; font-size:0.8rem;">
                                    <div style="font-weight:600; color:var(--gray-800);"><?= htmlspecialchars(trim($inst['vehicle_make'] . ' ' . $inst['vehicle_model'])) ?></div>
                                    <?php if (!empty($inst['vehicle_color'])): ?>
                                    <div style="font-size:0.66rem; color:var(--gray-400); margin-top:1px;"><?= htmlspecialchars($inst['vehicle_color']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="padding:11px 14px; font-size:0.8rem; font-weight:500; color:var(--gray-700); max-width:150px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="<?= htmlspecialchars($inst['client_name']) ?>"><?= htmlspecialchars($inst['client_name']) ?></td>
                                <td style="padding:11px 14px;">
                                    <span style="display:inline-block; background:<?= $tCol[1] ?>; color:<?= $tCol[0] ?>; border:1px solid <?= $tCol[0] ?>30; padding:3px 10px; border-radius:20px; font-size:0.7rem; font-weight:700;"><?= htmlspecialchars($inst['tracker_type']) ?></span>
                                </td>
                                <td style="padding:11px 14px; font-size:0.72rem; font-family:'Courier New',monospace; color:var(--gray-500); letter-spacing:0.3px;"><?= htmlspecialchars($inst['tracker_imei']) ?></td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <?php if ($inst['immobilizer_installed'] === 'Yes'): ?>
                                    <span style="display:inline-flex; align-items:center; justify-content:center; width:26px; height:26px; border-radius:50%; background:#ecfdf5; color:#10b981;"><i class="fas fa-check" style="font-size:0.6rem;"></i></span>
                                    <?php else: ?>
                                    <span style="display:inline-flex; align-items:center; justify-content:center; width:26px; height:26px; border-radius:50%; background:var(--gray-100); color:var(--gray-400);"><i class="fas fa-minus" style="font-size:0.5rem;"></i></span>
                                    <?php endif; ?>
                                </td>
                                <td style="padding:11px 14px;">
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <div style="width:26px; height:26px; border-radius:50%; background:linear-gradient(135deg,#1e3a5f,#2d5a8e); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                            <span style="color:white; font-size:0.58rem; font-weight:700;"><?= strtoupper(substr($inst['technician_name'],0,1)) ?></span>
                                        </div>
                                        <span style="font-size:0.8rem; font-weight:600; color:var(--gray-700);"><?= htmlspecialchars($inst['technician_name']) ?></span>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Footer -->
                <div style="padding:12px 1.5rem; border-top:1px solid var(--gray-100); display:flex; align-items:center; justify-content:space-between; background:var(--gray-50);">
                    <span style="font-size:0.72rem; color:var(--gray-500); font-weight:600;">
                        <i class="fas fa-layer-group" style="margin-right:4px; color:var(--gray-400);"></i> Showing <?= number_format($totalInst) ?> record<?= $totalInst !== 1 ? 's' : '' ?>
                    </span>
                    <span style="font-size:0.68rem; color:var(--gray-400);">
                        <i class="fas fa-clock" style="margin-right:3px;"></i> Updated in real-time
                    </span>
                </div>
                <?php endif; ?>
            </div>

        </div>

        <!-- Team Tech EODs (Manager view) -->
        <div class="page-section" id="page-team-tech-eods">

            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 50%,#2563eb 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.05);"></div>
                <div style="position:absolute; bottom:-50px; right:80px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,0.03);"></div>
                <div style="display:flex; align-items:center; justify-content:space-between; position:relative; z-index:1; flex-wrap:wrap; gap:16px;">
                    <div style="display:flex; align-items:center; gap:16px;">
                        <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-users-gear" style="font-size:1.4rem; color:white;"></i>
                        </div>
                        <div>
                            <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">Team EOD Reports</h1>
                            <p style="color:rgba(255,255,255,0.65); font-size:0.82rem; margin:4px 0 0;">Technician end-of-day field reports</p>
                        </div>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <div style="background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); border-radius:10px; padding:10px 18px; text-align:center;">
                            <div style="font-size:0.62rem; text-transform:uppercase; letter-spacing:0.5px; color:rgba(255,255,255,0.6); font-weight:600;">Reports</div>
                            <div style="font-size:1.3rem; font-weight:800; color:white;"><?= count($teamTechEodReports ?? []) ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Filter Bar -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:14px; padding:1rem 1.5rem; margin-bottom:1.5rem; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                <form method="GET" style="display:flex; gap:12px; align-items:end; flex-wrap:wrap;">
                    <div>
                        <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); margin-bottom:4px; text-transform:uppercase; letter-spacing:0.3px;">Month</label>
                        <select name="trk_month" class="form-control" style="min-width:140px; border-radius:10px; border:2px solid var(--gray-200); padding:9px 14px; font-size:0.82rem; font-weight:600;">
                            <?php for ($m = 1; $m <= 12; $m++): ?>
                            <option value="<?= $m ?>" <?= $m == ($trkMonth ?? date('n')) ? 'selected' : '' ?>><?= date('F', mktime(0,0,0,$m)) ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div>
                        <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); margin-bottom:4px; text-transform:uppercase; letter-spacing:0.3px;">Year</label>
                        <select name="trk_year" class="form-control" style="min-width:100px; border-radius:10px; border:2px solid var(--gray-200); padding:9px 14px; font-size:0.82rem; font-weight:600;">
                            <?php for ($y = 2024; $y <= intval(date('Y')); $y++): ?>
                            <option value="<?= $y ?>" <?= $y == ($trkYear ?? date('Y')) ? 'selected' : '' ?>><?= $y ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <button type="submit" style="background:linear-gradient(135deg,#2563eb,#1d4ed8); color:white; border:none; padding:10px 22px; border-radius:10px; font-size:0.82rem; font-weight:700; cursor:pointer; display:flex; align-items:center; gap:6px; height:40px; box-shadow:0 2px 8px rgba(37,99,235,0.25);">
                        <i class="fas fa-filter" style="font-size:0.7rem;"></i> Filter
                    </button>
                </form>
            </div>

            <!-- Records Table -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">

                <!-- Header -->
                <div style="padding:1.25rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                    <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#3b82f6,#1d4ed8); display:flex; align-items:center; justify-content:center;">
                        <i class="fas fa-clipboard-list" style="color:white; font-size:0.75rem;"></i>
                    </div>
                    <div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">
                            <?= date('F Y', mktime(0,0,0, $trkMonth ?? date('n'), 1, $trkYear ?? date('Y'))) ?> Reports
                        </h3>
                        <p style="font-size:0.7rem; color:var(--gray-500); margin:0;">Team technician field activity</p>
                    </div>
                </div>

                <?php if (empty($teamTechEodReports)): ?>
                <div style="padding:60px 30px; text-align:center;">
                    <div style="width:72px; height:72px; border-radius:50%; background:linear-gradient(135deg,#eff6ff,#dbeafe); display:inline-flex; align-items:center; justify-content:center; margin-bottom:16px;">
                        <i class="fas fa-clipboard" style="font-size:1.8rem; color:#3b82f6; opacity:0.7;"></i>
                    </div>
                    <h3 style="font-size:1rem; font-weight:700; color:var(--gray-700); margin:0 0 6px;">No Reports Found</h3>
                    <p style="font-size:0.82rem; color:var(--gray-500); margin:0;">No team EOD reports for this period. Try a different month.</p>
                </div>
                <?php else: ?>
                <div style="overflow-x:auto;">
                    <table class="data-table" id="teamTechEodTable" style="width:100%; border-collapse:collapse;">
                        <thead>
                            <tr style="background:var(--gray-50);">
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Date</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200); white-space:nowrap;">Technician</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;"><i class="fas fa-wrench" style="color:#3b82f6; margin-right:3px;"></i>Installs</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;"><i class="fas fa-arrow-rotate-left" style="color:#ef4444; margin-right:3px;"></i>Removals</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;"><i class="fas fa-screwdriver-wrench" style="color:#f59e0b; margin-right:3px;"></i>Repairs</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;"><i class="fas fa-magnifying-glass" style="color:#8b5cf6; margin-right:3px;"></i>Insp</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;"><i class="fas fa-road" style="color:#10b981; margin-right:3px;"></i>Mileage</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200); white-space:nowrap;">View</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($teamTechEodReports as $teod): ?>
                            <tr style="border-bottom:1px solid var(--gray-100); transition:background 0.15s ease;" onmouseenter="this.style.background='var(--gray-50)'" onmouseleave="this.style.background='transparent'">
                                <td style="padding:11px 14px; white-space:nowrap; font-size:0.8rem; color:var(--gray-600);">
                                    <div style="font-weight:600;"><?= date('d M', strtotime($teod['report_date'])) ?></div>
                                    <div style="font-size:0.62rem; color:var(--gray-400);"><?= date('l', strtotime($teod['report_date'])) ?></div>
                                </td>
                                <td style="padding:11px 14px;">
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <div style="width:28px; height:28px; border-radius:50%; background:linear-gradient(135deg,#1e3a5f,#2d5a8e); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                            <span style="color:white; font-size:0.58rem; font-weight:700;"><?= strtoupper(substr($teod['full_name'] ?? $teod['staff_name'] ?? '?', 0, 1)) ?></span>
                                        </div>
                                        <span style="font-size:0.82rem; font-weight:700; color:var(--gray-800);"><?= htmlspecialchars($teod['full_name'] ?? $teod['staff_name']) ?></span>
                                    </div>
                                </td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <span style="display:inline-block; background:#eff6ff; color:#1d4ed8; padding:3px 10px; border-radius:8px; font-size:0.78rem; font-weight:700; min-width:28px;"><?= $teod['installations_done'] ?></span>
                                </td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <span style="font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $teod['removals_done'] ?></span>
                                </td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <span style="font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $teod['repairs_done'] ?></span>
                                </td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <span style="font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $teod['inspections_done'] ?></span>
                                </td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <span style="display:inline-block; background:#ecfdf5; color:#047857; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $teod['mileage_covered'] ?> km</span>
                                </td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <button onclick="viewTechEod(<?= $teod['id'] ?>)" title="View details" style="width:32px; height:32px; border-radius:8px; border:1.5px solid var(--gray-200); background:var(--white); color:var(--gray-500); cursor:pointer; display:inline-flex; align-items:center; justify-content:center; transition:all 0.15s ease;" onmouseenter="this.style.background='#eff6ff';this.style.color='#2563eb';this.style.borderColor='#93c5fd'" onmouseleave="this.style.background='var(--white)';this.style.color='var(--gray-500)';this.style.borderColor='var(--gray-200)'">
                                        <i class="fas fa-eye" style="font-size:0.7rem;"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Footer -->
                <div style="padding:12px 1.5rem; border-top:1px solid var(--gray-100); display:flex; align-items:center; justify-content:space-between; background:var(--gray-50);">
                    <span style="font-size:0.72rem; color:var(--gray-500); font-weight:600;">
                        <i class="fas fa-layer-group" style="margin-right:4px; color:var(--gray-400);"></i> <?= count($teamTechEodReports) ?> report<?= count($teamTechEodReports) !== 1 ? 's' : '' ?>
                    </span>
                    <span style="font-size:0.68rem; color:var(--gray-400);">
                        <i class="fas fa-calendar" style="margin-right:3px;"></i> <?= date('F Y', mktime(0,0,0, $trkMonth ?? date('n'), 1, $trkYear ?? date('Y'))) ?>
                    </span>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>

        <!-- ===== TRACKING SALES EOD PAGES ===== -->
        <?php if ($canViewTrkSales && $isTrackSales): ?>
        <!-- Tracking Sales EOD Form -->
        <div class="page-section" id="page-tracking-sales-eod">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-file-pen" style="color:var(--accent)"></i> Tracking Sales — End of Day Report</h3>
                    <span style="font-size:0.8rem; color:var(--gray-500)"><i class="fas fa-clock"></i> <?= date('l, F j, Y') ?></span>
                </div>
                <div class="card-body">
                    <?php if ($todayTsEod): ?>
                    <div class="alert alert-info"><i class="fas fa-info-circle"></i> You have already submitted a tracking sales report for today. Submitting again will update it.</div>
                    <?php endif; ?>
                    <?php if (!empty($tsEodErrors)): ?>
                    <div class="alert alert-danger"><?php foreach ($tsEodErrors as $e): ?><p><?= htmlspecialchars($e) ?></p><?php endforeach; ?></div>
                    <?php endif; ?>

                    <form method="POST" action="submit-tracking-sales-eod.php" id="tsEodForm">
                        <?= csrfTokenField() ?>

                        <!-- Targets & KPIs -->
                        <div class="eod-section-box" style="background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                            <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); margin-bottom:1rem; display:flex; align-items:center; gap:8px;">
                                <i class="fas fa-bullseye"></i> Targets & KPIs
                            </h4>
                            <div class="form-grid">
                                <div class="form-group"><label>Report Date</label><input type="date" name="report_date" value="<?= $todayTsEod ? $todayTsEod['report_date'] : date('Y-m-d') ?>" required></div>
                                <div class="form-group"><label>Set Sales Target (KES)</label><input type="number" name="sales_target" step="0.01" min="0" placeholder="e.g. 5,000,000" value="<?= $todayTsEod['sales_target'] ?? '' ?>"></div>
                                <div class="form-group"><label>MTD Achieved (KES)</label><input type="number" name="mtd_achieved" step="0.01" min="0" placeholder="Month-to-date achieved" value="<?= $todayTsEod['mtd_achieved'] ?? '' ?>"></div>
                                <div class="form-group"><label>Set Valuations Target</label><input type="number" name="valuations_target" min="0" placeholder="e.g. 30" value="<?= $todayTsEod['valuations_target'] ?? '' ?>"></div>
                                <div class="form-group"><label>Valuations Done</label><input type="number" name="valuations_done" min="0" placeholder="e.g. 1" value="<?= $todayTsEod['valuations_done'] ?? '' ?>"></div>
                                <div class="form-group"><label>No. of Dropped Valuations</label><input type="number" name="dropped_valuations" min="0" placeholder="0" value="<?= $todayTsEod['dropped_valuations'] ?? '' ?>"></div>
                                <div class="form-group"><label>New Business</label><input type="number" name="new_business" min="0" placeholder="0" value="<?= $todayTsEod['new_business'] ?? '' ?>"></div>
                                <div class="form-group"><label>Repeat Business</label><input type="number" name="repeat_business" min="0" placeholder="0" value="<?= $todayTsEod['repeat_business'] ?? '' ?>"></div>
                            </div>
                        </div>

                        <!-- Ongoing Pipeline -->
                        <div class="eod-section-box" style="background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem; flex-wrap:wrap; gap:0.5rem;">
                                <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); display:flex; align-items:center; gap:8px;"><i class="fas fa-chart-bar"></i> Ongoing Pipeline</h4>
                                <button type="button" onclick="addTsRow('pipeline')" style="background:var(--primary); color:white; border:none; padding:6px 14px; border-radius:6px; font-size:0.78rem; font-weight:600; cursor:pointer; font-family:inherit;"><i class="fas fa-plus"></i> Add Entry</button>
                            </div>
                            <div class="table-wrap" style="background:var(--white); border-radius:8px; border:1px solid var(--gray-200);">
                                <table id="ts-pipeline-table">
                                    <thead><tr><th>Client Name</th><th>Amount (KES)</th><th>Loan Type</th><th>Security/YOM</th><th>Remarks</th><th>Source</th><th style="width:40px"></th></tr></thead>
                                    <tbody>
                                        <?php if ($todayTsEod && !empty($todayTsEod['pipeline'])): ?>
                                            <?php foreach ($todayTsEod['pipeline'] as $p): ?>
                                            <tr>
                                                <td><input type="text" name="pipeline_client[]" value="<?= htmlspecialchars($p['client_name']) ?>" class="eod-input"></td>
                                                <td><input type="number" name="pipeline_amount[]" value="<?= $p['amount'] ?>" step="0.01" min="0" class="eod-input"></td>
                                                <td><select name="pipeline_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>" <?=$p['loan_type']===$k?'selected':''?>><?=$v?></option><?php endforeach; ?></select></td>
                                                <td><input type="text" name="pipeline_security[]" value="<?= htmlspecialchars($p['security_yom']) ?>" class="eod-input"></td>
                                                <td><input type="text" name="pipeline_remarks[]" value="<?= htmlspecialchars($p['remarks']) ?>" class="eod-input"></td>
                                                <td><select name="pipeline_source[]" class="eod-input"><?php foreach(LEAD_SOURCES as $k=>$v): ?><option value="<?=$k?>" <?=($p['source']??'')===$k?'selected':''?>><?=$v?></option><?php endforeach; ?></select></td>
                                                <td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                        <tr>
                                            <td><input type="text" name="pipeline_client[]" placeholder="Client name" class="eod-input"></td>
                                            <td><input type="number" name="pipeline_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                            <td><select name="pipeline_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></td>
                                            <td><input type="text" name="pipeline_security[]" placeholder="e.g. BMW 2020" class="eod-input"></td>
                                            <td><input type="text" name="pipeline_remarks[]" placeholder="Remarks" class="eod-input"></td>
                                            <td><select name="pipeline_source[]" class="eod-input"><?php foreach(LEAD_SOURCES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></td>
                                            <td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                        </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Projections -->
                        <div class="eod-section-box" style="background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem; flex-wrap:wrap; gap:0.5rem;">
                                <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); display:flex; align-items:center; gap:8px;"><i class="fas fa-arrow-trend-up"></i> Projections</h4>
                                <button type="button" onclick="addTsRow('proj')" style="background:var(--primary); color:white; border:none; padding:6px 14px; border-radius:6px; font-size:0.78rem; font-weight:600; cursor:pointer; font-family:inherit;"><i class="fas fa-plus"></i> Add Entry</button>
                            </div>
                            <div class="table-wrap" style="background:var(--white); border-radius:8px; border:1px solid var(--gray-200);">
                                <table id="ts-proj-table">
                                    <thead><tr><th>Client Name</th><th>Loan Amount (KES)</th><th>Loan Type</th><th>Security/YOM</th><th>Remarks</th><th>Source</th><th style="width:40px"></th></tr></thead>
                                    <tbody>
                                        <?php if ($todayTsEod && !empty($todayTsEod['projections'])): ?>
                                            <?php foreach ($todayTsEod['projections'] as $p): ?>
                                            <tr>
                                                <td><input type="text" name="proj_client[]" value="<?= htmlspecialchars($p['client_name']) ?>" class="eod-input"></td>
                                                <td><input type="number" name="proj_amount[]" value="<?= $p['amount'] ?>" step="0.01" min="0" class="eod-input"></td>
                                                <td><select name="proj_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>" <?=$p['loan_type']===$k?'selected':''?>><?=$v?></option><?php endforeach; ?></select></td>
                                                <td><input type="text" name="proj_security[]" value="<?= htmlspecialchars($p['security_yom']) ?>" class="eod-input"></td>
                                                <td><input type="text" name="proj_remarks[]" value="<?= htmlspecialchars($p['remarks']) ?>" class="eod-input"></td>
                                                <td><select name="proj_source[]" class="eod-input"><?php foreach(LEAD_SOURCES as $k=>$v): ?><option value="<?=$k?>" <?=($p['source']??'')===$k?'selected':''?>><?=$v?></option><?php endforeach; ?></select></td>
                                                <td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                        <tr>
                                            <td><input type="text" name="proj_client[]" placeholder="Client name" class="eod-input"></td>
                                            <td><input type="number" name="proj_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                            <td><select name="proj_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></td>
                                            <td><input type="text" name="proj_security[]" placeholder="e.g. Mazda CX5" class="eod-input"></td>
                                            <td><input type="text" name="proj_remarks[]" placeholder="Remarks" class="eod-input"></td>
                                            <td><select name="proj_source[]" class="eod-input"><?php foreach(LEAD_SOURCES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></td>
                                            <td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                        </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Disbursements -->
                        <div class="eod-section-box" style="background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem; flex-wrap:wrap; gap:0.5rem;">
                                <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); display:flex; align-items:center; gap:8px;"><i class="fas fa-money-bill-transfer"></i> Disbursements for <?= date('F') ?></h4>
                                <button type="button" onclick="addTsRow('disb')" style="background:var(--primary); color:white; border:none; padding:6px 14px; border-radius:6px; font-size:0.78rem; font-weight:600; cursor:pointer; font-family:inherit;"><i class="fas fa-plus"></i> Add Entry</button>
                            </div>
                            <div class="table-wrap" style="background:var(--white); border-radius:8px; border:1px solid var(--gray-200);">
                                <table id="ts-disb-table">
                                    <thead><tr><th>Client Name</th><th>Amount Disbursed (KES)</th><th>Loan Type</th><th>Security/YOM</th><th>Remarks</th><th>Date</th><th style="width:40px"></th></tr></thead>
                                    <tbody>
                                        <?php if ($todayTsEod && !empty($todayTsEod['disbursements'])): ?>
                                            <?php foreach ($todayTsEod['disbursements'] as $d): ?>
                                            <tr>
                                                <td><input type="text" name="disb_client[]" value="<?= htmlspecialchars($d['client_name']) ?>" class="eod-input"></td>
                                                <td><input type="number" name="disb_amount[]" value="<?= $d['amount'] ?>" step="0.01" min="0" class="eod-input"></td>
                                                <td><select name="disb_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>" <?=$d['loan_type']===$k?'selected':''?>><?=$v?></option><?php endforeach; ?></select></td>
                                                <td><input type="text" name="disb_security[]" value="<?= htmlspecialchars($d['security_yom']) ?>" class="eod-input"></td>
                                                <td><input type="text" name="disb_remarks[]" value="<?= htmlspecialchars($d['remarks']) ?>" class="eod-input"></td>
                                                <td><input type="date" name="disb_date[]" value="<?= $d['entry_date'] ?>" class="eod-input"></td>
                                                <td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                        <tr>
                                            <td><input type="text" name="disb_client[]" placeholder="Client name" class="eod-input"></td>
                                            <td><input type="number" name="disb_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                            <td><select name="disb_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></td>
                                            <td><input type="text" name="disb_security[]" placeholder="e.g. Toyota 2018" class="eod-input"></td>
                                            <td><input type="text" name="disb_remarks[]" placeholder="Remarks" class="eod-input"></td>
                                            <td><input type="date" name="disb_date[]" class="eod-input"></td>
                                            <td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                        </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Valuations -->
                        <div class="eod-section-box" style="background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem; flex-wrap:wrap; gap:0.5rem;">
                                <h4 style="font-size:0.9rem; font-weight:700; color:var(--primary); display:flex; align-items:center; gap:8px;"><i class="fas fa-file-invoice-dollar"></i> Valuations for <?= date('F') ?></h4>
                                <button type="button" onclick="addTsRow('val')" style="background:var(--primary); color:white; border:none; padding:6px 14px; border-radius:6px; font-size:0.78rem; font-weight:600; cursor:pointer; font-family:inherit;"><i class="fas fa-plus"></i> Add Entry</button>
                            </div>
                            <div class="table-wrap" style="background:var(--white); border-radius:8px; border:1px solid var(--gray-200);">
                                <table id="ts-val-table">
                                    <thead><tr><th>Valuation Date</th><th>Client Name</th><th>Loan Type</th><th>Security/YOM</th><th>Amount Applied (KES)</th><th>Remarks</th><th style="width:40px"></th></tr></thead>
                                    <tbody>
                                        <?php if ($todayTsEod && !empty($todayTsEod['valuations'])): ?>
                                            <?php foreach ($todayTsEod['valuations'] as $v): ?>
                                            <tr>
                                                <td><input type="date" name="val_date[]" value="<?= $v['entry_date'] ?>" class="eod-input"></td>
                                                <td><input type="text" name="val_client[]" value="<?= htmlspecialchars($v['client_name']) ?>" class="eod-input"></td>
                                                <td><select name="val_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$lt): ?><option value="<?=$k?>" <?=$v['loan_type']===$k?'selected':''?>><?=$lt?></option><?php endforeach; ?></select></td>
                                                <td><input type="text" name="val_security[]" value="<?= htmlspecialchars($v['security_yom']) ?>" class="eod-input"></td>
                                                <td><input type="number" name="val_amount[]" value="<?= $v['amount'] ?>" step="0.01" min="0" class="eod-input"></td>
                                                <td><input type="text" name="val_remarks[]" value="<?= htmlspecialchars($v['remarks']) ?>" class="eod-input"></td>
                                                <td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                        <tr>
                                            <td><input type="date" name="val_date[]" class="eod-input"></td>
                                            <td><input type="text" name="val_client[]" placeholder="Client name" class="eod-input"></td>
                                            <td><select name="val_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$lt): ?><option value="<?=$k?>"><?=$lt?></option><?php endforeach; ?></select></td>
                                            <td><input type="text" name="val_security[]" placeholder="e.g. Alto 2017" class="eod-input"></td>
                                            <td><input type="number" name="val_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                            <td><input type="text" name="val_remarks[]" placeholder="Remarks" class="eod-input"></td>
                                            <td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                        </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Clients That Opted Out -->
                        <div class="eod-section-box" style="background:var(--gray-50); border-radius:12px; padding:1.25rem; margin-bottom:1.5rem; border:1px solid var(--gray-100);">
                            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem; flex-wrap:wrap; gap:0.5rem;">
                                <h4 style="font-size:0.9rem; font-weight:700; color:var(--danger); display:flex; align-items:center; gap:8px;"><i class="fas fa-user-xmark"></i> Clients That Opted Out</h4>
                                <button type="button" onclick="addTsRow('opt')" style="background:var(--danger); color:white; border:none; padding:6px 14px; border-radius:6px; font-size:0.78rem; font-weight:600; cursor:pointer; font-family:inherit;"><i class="fas fa-plus"></i> Add Entry</button>
                            </div>
                            <div class="table-wrap" style="background:var(--white); border-radius:8px; border:1px solid var(--gray-200);">
                                <table id="ts-opt-table">
                                    <thead><tr><th>Client Name</th><th>Loan Type</th><th>Amount Applied (KES)</th><th>Security/YOM</th><th>Reason for Opting Out</th><th>Valuation Date</th><th style="width:40px"></th></tr></thead>
                                    <tbody>
                                        <?php if ($todayTsEod && !empty($todayTsEod['opted_out'])): ?>
                                            <?php foreach ($todayTsEod['opted_out'] as $o): ?>
                                            <tr>
                                                <td><input type="text" name="opt_client[]" value="<?= htmlspecialchars($o['client_name']) ?>" class="eod-input"></td>
                                                <td><select name="opt_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>" <?=$o['loan_type']===$k?'selected':''?>><?=$v?></option><?php endforeach; ?></select></td>
                                                <td><input type="number" name="opt_amount[]" value="<?= $o['amount'] ?>" step="0.01" min="0" class="eod-input"></td>
                                                <td><input type="text" name="opt_security[]" value="<?= htmlspecialchars($o['security_yom']) ?>" class="eod-input"></td>
                                                <td><input type="text" name="opt_reason[]" value="<?= htmlspecialchars($o['reason']) ?>" class="eod-input"></td>
                                                <td><input type="date" name="opt_val_date[]" value="<?= $o['entry_date'] ?>" class="eod-input"></td>
                                                <td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                        <tr>
                                            <td><input type="text" name="opt_client[]" placeholder="Client name" class="eod-input"></td>
                                            <td><select name="opt_loan_type[]" class="eod-input"><?php foreach(LOAN_TYPES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach; ?></select></td>
                                            <td><input type="number" name="opt_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                                            <td><input type="text" name="opt_security[]" placeholder="e.g. Honda 2019" class="eod-input"></td>
                                            <td><input type="text" name="opt_reason[]" placeholder="Reason for opting out" class="eod-input"></td>
                                            <td><input type="date" name="opt_val_date[]" class="eod-input"></td>
                                            <td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>
                                        </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Submit -->
                        <div style="display:flex; align-items:center; gap:1rem; flex-wrap:wrap;">
                            <button type="submit" class="btn-submit"><i class="fas fa-paper-plane"></i> <?= $todayTsEod ? 'Update Report' : 'Submit Report' ?></button>
                            <span style="font-size:0.8rem; color:var(--gray-500);"><i class="fas fa-info-circle"></i> You can update today's report by resubmitting.</span>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Tracking Sales History -->
        <div class="page-section" id="page-tracking-sales-history">
            <div class="card">
                <div class="card-header">
                    <h3><i class="fas fa-clock-rotate-left" style="color:var(--accent)"></i> My Tracking Sales Reports</h3>
                </div>
                <div class="card-body">
                    <?php if ($tsEodSuccess): ?>
                    <div class="alert alert-success"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($tsEodSuccess) ?></div>
                    <?php endif; ?>
                    <?php if (empty($myTsEodReports)): ?>
                    <div class="empty-state"><i class="fas fa-chart-bar"></i><p>No tracking sales reports submitted yet.</p></div>
                    <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Date</th><th>Sales Target</th><th>MTD</th><th>% Achieved</th>
                                    <th>Valuations</th><th>Pipeline</th><th>Disbursements</th><th>Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($myTsEodReports as $rpt): ?>
                                <tr>
                                    <td>
                                        <div><?= date('M j, Y', strtotime($rpt['report_date'])) ?></div>
                                        <div style="font-size:0.7rem; color:var(--gray-500);"><?= date('l', strtotime($rpt['report_date'])) ?></div>
                                    </td>
                                    <td>KES <?= number_format($rpt['sales_target']) ?></td>
                                    <td>KES <?= number_format($rpt['mtd_achieved']) ?></td>
                                    <td><span style="font-weight:600; color:<?= $rpt['sales_achieved_pct'] >= 80 ? 'var(--success)' : ($rpt['sales_achieved_pct'] >= 50 ? 'var(--warning)' : 'var(--danger)') ?>"><?= $rpt['sales_achieved_pct'] ?>%</span></td>
                                    <td><?= $rpt['valuations_done'] ?>/<?= $rpt['valuations_target'] ?></td>
                                    <td>KES <?= number_format($rpt['pipeline_total']) ?> <span style="font-size:0.7rem; color:var(--gray-500);">(<?= count($rpt['pipeline']) ?>)</span></td>
                                    <td>KES <?= number_format($rpt['disbursements_total']) ?> <span style="font-size:0.7rem; color:var(--gray-500);">(<?= count($rpt['disbursements']) ?>)</span></td>
                                    <td>
                                        <button type="button" class="btn-load-ts-eod" data-report='<?= htmlspecialchars(json_encode($rpt), ENT_QUOTES) ?>' style="background:var(--primary);color:white;border:none;padding:5px 12px;border-radius:6px;font-size:0.75rem;font-weight:600;cursor:pointer;font-family:inherit;"><i class="fas fa-pen"></i> Open</button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Team Tracking Sales Reports (Manager View) -->
        <?php if ($canViewTrkSales && $isTrackMgr): ?>
        <div class="page-section" id="page-team-tracking-sales">
            <div class="card">
                <div class="card-header" style="flex-wrap:wrap; gap:8px;">
                    <h3><i class="fas fa-chart-line" style="color:var(--accent)"></i> Team Tracking Sales Reports</h3>
                    <form method="GET" action="" style="display:flex;align-items:center;gap:8px;margin-left:auto;">
                        <input type="hidden" name="page" value="team-tracking-sales">
                        <select name="ts_month" style="padding:6px 10px;border:2px solid var(--gray-200);border-radius:6px;font-size:0.82rem;font-family:inherit;">
                            <?php for ($m = 1; $m <= 12; $m++): ?>
                            <option value="<?=$m?>" <?=($tsMonth??date('n'))==$m?'selected':''?>><?= date('F', mktime(0,0,0,$m,1)) ?></option>
                            <?php endfor; ?>
                        </select>
                        <select name="ts_year" style="padding:6px 10px;border:2px solid var(--gray-200);border-radius:6px;font-size:0.82rem;font-family:inherit;">
                            <?php for ($y = date('Y'); $y >= date('Y')-2; $y--): ?>
                            <option value="<?=$y?>" <?=($tsYear??date('Y'))==$y?'selected':''?>><?=$y?></option>
                            <?php endfor; ?>
                        </select>
                        <button type="submit" style="background:var(--primary);color:white;border:none;padding:6px 14px;border-radius:6px;font-size:0.82rem;font-weight:600;cursor:pointer;font-family:inherit;"><i class="fas fa-filter"></i> Filter</button>
                    </form>
                </div>
                <div class="card-body">
                    <?php if (empty($teamTsReports)): ?>
                    <div class="empty-state">
                        <i class="fas fa-chart-bar"></i>
                        <p>No tracking sales reports found for <?= date('F', mktime(0,0,0,$tsMonth??date('n'),1)) ?> <?= $tsYear ?? date('Y') ?>.</p>
                    </div>
                    <?php else: ?>
                    <!-- Summary cards -->
                    <?php
                    $tsSummary = [];
                    foreach ($teamTsReports as $tr) {
                        $sid = $tr['staff_id'];
                        if (!isset($tsSummary[$sid])) {
                            $tsSummary[$sid] = [
                                'name' => $tr['staff_name'],
                                'reports' => 0,
                                'total_pipeline' => 0,
                                'total_disbursements' => 0,
                                'latest_target' => 0,
                                'latest_mtd' => 0,
                                'total_valuations' => 0,
                                'total_new_biz' => 0,
                            ];
                        }
                        $tsSummary[$sid]['reports']++;
                        $tsSummary[$sid]['total_pipeline'] += $tr['pipeline_total'];
                        $tsSummary[$sid]['total_disbursements'] += $tr['disbursements_total'];
                        $tsSummary[$sid]['latest_target'] = $tr['sales_target'];
                        $tsSummary[$sid]['latest_mtd'] = max($tsSummary[$sid]['latest_mtd'], $tr['mtd_achieved']);
                        $tsSummary[$sid]['total_valuations'] += $tr['valuations_done'];
                        $tsSummary[$sid]['total_new_biz'] += $tr['new_business'];
                    }
                    ?>
                    <div style="display:grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap:1rem; margin-bottom:1.5rem;">
                        <?php foreach ($tsSummary as $sid => $ts): ?>
                        <div style="background:var(--gray-50); border:1px solid var(--gray-100); border-radius:12px; padding:1.25rem;">
                            <div style="display:flex;align-items:center;gap:10px;margin-bottom:0.75rem;">
                                <div style="width:40px;height:40px;border-radius:50%;background:linear-gradient(135deg,#1e3a5f,#2d5a8e);display:flex;align-items:center;justify-content:center;color:white;font-weight:700;font-size:0.85rem;">
                                    <?= strtoupper(substr($ts['name'], 0, 1)) ?>
                                </div>
                                <div>
                                    <div style="font-weight:700;font-size:0.9rem;"><?= htmlspecialchars($ts['name']) ?></div>
                                    <div style="font-size:0.72rem;color:var(--gray-500);"><?= $ts['reports'] ?> report(s) this month</div>
                                </div>
                            </div>
                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;">
                                <div style="font-size:0.75rem;color:var(--gray-500);">Target: <strong style="color:var(--gray-700)">KES <?= number_format($ts['latest_target']) ?></strong></div>
                                <div style="font-size:0.75rem;color:var(--gray-500);">MTD: <strong style="color:var(--gray-700)">KES <?= number_format($ts['latest_mtd']) ?></strong></div>
                                <div style="font-size:0.75rem;color:var(--gray-500);">Pipeline: <strong style="color:var(--info)">KES <?= number_format($ts['total_pipeline']) ?></strong></div>
                                <div style="font-size:0.75rem;color:var(--gray-500);">Disbursed: <strong style="color:var(--success)">KES <?= number_format($ts['total_disbursements']) ?></strong></div>
                                <div style="font-size:0.75rem;color:var(--gray-500);">Valuations: <strong style="color:var(--gray-700)"><?= $ts['total_valuations'] ?></strong></div>
                                <div style="font-size:0.75rem;color:var(--gray-500);">New Biz: <strong style="color:var(--gray-700)"><?= $ts['total_new_biz'] ?></strong></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>

                    <!-- Detailed table -->
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Date</th><th>Sales Person</th><th>Target</th><th>MTD</th>
                                    <th>% Achieved</th><th>Pipeline</th><th>Disbursed</th><th>Val. Done</th><th>Details</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($teamTsReports as $tr): ?>
                                <tr>
                                    <td><?= date('M j', strtotime($tr['report_date'])) ?></td>
                                    <td><strong><?= htmlspecialchars($tr['staff_name']) ?></strong></td>
                                    <td>KES <?= number_format($tr['sales_target']) ?></td>
                                    <td>KES <?= number_format($tr['mtd_achieved']) ?></td>
                                    <td><span style="font-weight:600;color:<?= $tr['sales_achieved_pct'] >= 80 ? 'var(--success)' : ($tr['sales_achieved_pct'] >= 50 ? 'var(--warning)' : 'var(--danger)') ?>"><?= $tr['sales_achieved_pct'] ?>%</span></td>
                                    <td>KES <?= number_format($tr['pipeline_total']) ?></td>
                                    <td>KES <?= number_format($tr['disbursements_total']) ?></td>
                                    <td><?= $tr['valuations_done'] ?>/<?= $tr['valuations_target'] ?></td>
                                    <td><button type="button" class="btn-view-ts-eod" data-report='<?= htmlspecialchars(json_encode($tr), ENT_QUOTES) ?>' style="background:var(--primary);color:white;border:none;padding:5px 12px;border-radius:6px;font-size:0.75rem;font-weight:600;cursor:pointer;font-family:inherit;"><i class="fas fa-eye"></i></button></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- ===== MONITORING EOD PAGES ===== -->

        <!-- Submit Monitoring EOD -->
        <?php if ($showTracking && $isMonitor): ?>
        <div class="page-section" id="page-monitoring-eod">
            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 50%,#2563eb 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.05);"></div>
                <div style="position:absolute; bottom:-50px; right:80px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,0.03);"></div>
                <div style="display:flex; align-items:center; justify-content:space-between; position:relative; z-index:1; flex-wrap:wrap; gap:16px;">
                    <div style="display:flex; align-items:center; gap:16px;">
                        <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-tower-broadcast" style="font-size:1.4rem; color:white;"></i>
                        </div>
                        <div>
                            <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">Monitoring EOD Report</h1>
                            <p style="color:rgba(255,255,255,0.65); font-size:0.82rem; margin:4px 0 0;">Submit your daily fleet monitoring report — <?= date('l, F j, Y') ?></p>
                        </div>
                    </div>
                    <?php if ($todayMonEod): ?>
                    <div style="background:rgba(16,185,129,0.2); border:1px solid rgba(16,185,129,0.4); border-radius:10px; padding:8px 16px; display:flex; align-items:center; gap:8px;">
                        <i class="fas fa-check-circle" style="color:#34d399;"></i>
                        <span style="color:#d1fae5; font-size:0.78rem; font-weight:600;">Today's EOD submitted</span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($monMsg): ?><div class="alert alert-success" style="border-radius:12px; border-left:4px solid var(--success); animation:fadeIn 0.3s ease;"><?= $monMsg ?></div><?php endif; ?>
            <?php if ($monError): ?><div class="alert alert-danger" style="border-radius:12px; border-left:4px solid var(--danger); animation:fadeIn 0.3s ease;"><?= $monError ?></div><?php endif; ?>

            <form method="POST" action="dashboard.php?page=monitoring-eod">
                <input type="hidden" name="action" value="submit_monitoring_eod">

                <!-- Date + Status Row -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04); margin-bottom:14px;">
                    <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#6366f1,#8b5cf6); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-calendar-day" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Report Date</h3>
                    </div>
                    <div style="padding:1.25rem 1.5rem;">
                        <input type="date" name="meod_date" value="<?= $todayMonEod['report_date'] ?? date('Y-m-d') ?>" required
                            style="width:240px; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600; transition:border 0.2s;"
                            onfocus="this.style.borderColor='#2563eb'" onblur="this.style.borderColor='var(--gray-200)'">
                    </div>
                </div>

                <!-- Fleet Status Section -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04); margin-bottom:14px;">
                    <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#10b981,#059669); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-car" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Fleet Status</h3>
                    </div>
                    <div style="padding:1.25rem 1.5rem;">
                        <div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:12px;">
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-wifi" style="color:#10b981; margin-right:4px;"></i> Online Vehicles</label>
                                <input type="number" name="meod_online" value="<?= $todayMonEod['online_vehicles'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600; background:rgba(16,185,129,0.03);"
                                    onfocus="this.style.borderColor='#10b981'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-wifi" style="color:#ef4444; margin-right:4px; opacity:0.5;"></i> Offline Vehicles</label>
                                <input type="number" name="meod_offline" value="<?= $todayMonEod['offline_vehicles'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600; background:rgba(239,68,68,0.03);"
                                    onfocus="this.style.borderColor='#ef4444'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-terminal" style="color:#6366f1; margin-right:4px;"></i> CMD Sent (Offline)</label>
                                <input type="number" name="meod_cmd_sent" value="<?= $todayMonEod['cmd_sent_offline'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600; background:rgba(99,102,241,0.03);"
                                    onfocus="this.style.borderColor='#6366f1'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-gas-pump" style="color:#f59e0b; margin-right:4px;"></i> Fuel Drains</label>
                                <input type="number" name="meod_fuel_drains" value="<?= $todayMonEod['fuel_drains'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600; background:rgba(245,158,11,0.03);"
                                    onfocus="this.style.borderColor='#f59e0b'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Alerts & Actions Section -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04); margin-bottom:14px;">
                    <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#f59e0b,#ef4444); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-bell" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Alerts & Actions</h3>
                    </div>
                    <div style="padding:1.25rem 1.5rem;">
                        <div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:12px;">
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-map-marker-alt" style="color:#8b5cf6; margin-right:4px;"></i> Geofence Alerts</label>
                                <input type="number" name="meod_geofence" value="<?= $todayMonEod['geofence_alerts'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#8b5cf6'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-exclamation-triangle" style="color:#ef4444; margin-right:4px;"></i> SOS Alerts</label>
                                <input type="number" name="meod_sos" value="<?= $todayMonEod['sos_alerts'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#ef4444'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-tachometer-alt" style="color:#f97316; margin-right:4px;"></i> Overspeed Alerts</label>
                                <input type="number" name="meod_overspeed" value="<?= $todayMonEod['overspeed_alerts'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#f97316'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-lock" style="color:#dc2626; margin-right:4px;"></i> Immobilizer Activations</label>
                                <input type="number" name="meod_immobilizer" value="<?= $todayMonEod['immobilizer_activations'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#dc2626'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Subscriptions & Client Section -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04); margin-bottom:14px;">
                    <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#3b82f6,#06b6d4); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-headset" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Subscriptions & Client Engagement</h3>
                    </div>
                    <div style="padding:1.25rem 1.5rem;">
                        <div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:12px;">
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-plus-circle" style="color:#10b981; margin-right:4px;"></i> New Activations</label>
                                <input type="number" name="meod_new_activations" value="<?= $todayMonEod['new_activations'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#10b981'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-calendar-xmark" style="color:#ef4444; margin-right:4px;"></i> Expired Subscriptions</label>
                                <input type="number" name="meod_expired_subs" value="<?= $todayMonEod['expired_subscriptions'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#ef4444'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-phone" style="color:#3b82f6; margin-right:4px;"></i> Client Calls</label>
                                <input type="number" name="meod_client_calls" value="<?= $todayMonEod['client_calls'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#3b82f6'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-arrow-up-right-dots" style="color:#f59e0b; margin-right:4px;"></i> Escalations</label>
                                <input type="number" name="meod_escalations" value="<?= $todayMonEod['escalations'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#f59e0b'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Notes & Planning Section -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04); margin-bottom:14px;">
                    <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#8b5cf6,#a855f7); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-pen-to-square" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Notes & Planning</h3>
                    </div>
                    <div style="padding:1.25rem 1.5rem;">
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px; margin-bottom:14px;">
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;">Areas Monitored</label>
                                <textarea name="meod_areas" rows="3" placeholder="List areas/regions monitored today..."
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.82rem; resize:vertical;"
                                    onfocus="this.style.borderColor='#8b5cf6'" onblur="this.style.borderColor='var(--gray-200)'"><?= htmlspecialchars($todayMonEod['areas_monitored'] ?? '') ?></textarea>
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;">Challenges</label>
                                <textarea name="meod_challenges" rows="3" placeholder="Any challenges faced..."
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.82rem; resize:vertical;"
                                    onfocus="this.style.borderColor='#8b5cf6'" onblur="this.style.borderColor='var(--gray-200)'"><?= htmlspecialchars($todayMonEod['challenges'] ?? '') ?></textarea>
                            </div>
                        </div>
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px; margin-bottom:14px;">
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;">Pending Tasks</label>
                                <textarea name="meod_pending" rows="3" placeholder="Tasks pending completion..."
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.82rem; resize:vertical;"
                                    onfocus="this.style.borderColor='#8b5cf6'" onblur="this.style.borderColor='var(--gray-200)'"><?= htmlspecialchars($todayMonEod['pending_tasks'] ?? '') ?></textarea>
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;">Next Day Plan</label>
                                <textarea name="meod_plan" rows="3" placeholder="Plan for tomorrow..."
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.82rem; resize:vertical;"
                                    onfocus="this.style.borderColor='#8b5cf6'" onblur="this.style.borderColor='var(--gray-200)'"><?= htmlspecialchars($todayMonEod['next_day_plan'] ?? '') ?></textarea>
                            </div>
                        </div>
                        <div>
                            <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;">Additional Notes</label>
                            <textarea name="meod_notes" rows="2" placeholder="Any other observations..."
                                style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.82rem; resize:vertical;"
                                onfocus="this.style.borderColor='#8b5cf6'" onblur="this.style.borderColor='var(--gray-200)'"><?= htmlspecialchars($todayMonEod['notes'] ?? '') ?></textarea>
                        </div>
                    </div>
                </div>

                <!-- Submit Footer -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; padding:1.25rem 1.5rem; display:flex; align-items:center; justify-content:space-between; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                    <span style="font-size:0.78rem; color:var(--gray-400);"><i class="fas fa-info-circle" style="margin-right:4px;"></i> All fields are optional — fill in what applies to your shift.</span>
                    <button type="submit" style="background:linear-gradient(135deg,#2563eb,#1d4ed8); color:white; border:none; padding:12px 32px; border-radius:10px; font-weight:700; font-size:0.88rem; cursor:pointer; font-family:inherit; display:flex; align-items:center; gap:8px; transition:transform 0.15s, box-shadow 0.15s; box-shadow:0 2px 8px rgba(37,99,235,0.3);"
                        onmouseenter="this.style.transform='translateY(-1px)';this.style.boxShadow='0 4px 12px rgba(37,99,235,0.4)'"
                        onmouseleave="this.style.transform='none';this.style.boxShadow='0 2px 8px rgba(37,99,235,0.3)'">
                        <i class="fas fa-paper-plane"></i> <?= $todayMonEod ? 'Update EOD' : 'Submit EOD' ?>
                    </button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <!-- My Monitoring EOD Reports -->
        <?php if ($showTracking && $isMonitor): ?>
        <div class="page-section" id="page-my-monitoring-eods">
            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 50%,#2563eb 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.05);"></div>
                <div style="position:absolute; bottom:-50px; right:80px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,0.03);"></div>
                <div style="display:flex; align-items:center; justify-content:space-between; position:relative; z-index:1; flex-wrap:wrap; gap:16px;">
                    <div style="display:flex; align-items:center; gap:16px;">
                        <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-clock-rotate-left" style="font-size:1.4rem; color:white;"></i>
                        </div>
                        <div>
                            <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">My Monitoring EOD Reports</h1>
                            <p style="color:rgba(255,255,255,0.65); font-size:0.82rem; margin:4px 0 0;">Your submitted fleet monitoring reports</p>
                        </div>
                    </div>
                    <div style="display:flex; gap:8px;">
                        <?php
                            $monTotalReports = count($myMonEodReports);
                            $monTotalFuel = array_sum(array_column($myMonEodReports, 'fuel_drains'));
                            $monTotalCmd = array_sum(array_column($myMonEodReports, 'cmd_sent_offline'));
                        ?>
                        <div style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.15); border-radius:10px; padding:6px 14px; text-align:center;">
                            <div style="font-size:1rem; font-weight:800; color:white;"><?= $monTotalReports ?></div>
                            <div style="font-size:0.62rem; color:rgba(255,255,255,0.6); text-transform:uppercase; letter-spacing:0.3px;">Reports</div>
                        </div>
                        <div style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.15); border-radius:10px; padding:6px 14px; text-align:center;">
                            <div style="font-size:1rem; font-weight:800; color:#fbbf24;"><?= $monTotalFuel ?></div>
                            <div style="font-size:0.62rem; color:rgba(255,255,255,0.6); text-transform:uppercase; letter-spacing:0.3px;">Fuel Drains</div>
                        </div>
                        <div style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.15); border-radius:10px; padding:6px 14px; text-align:center;">
                            <div style="font-size:1rem; font-weight:800; color:#818cf8;"><?= $monTotalCmd ?></div>
                            <div style="font-size:0.62rem; color:rgba(255,255,255,0.6); text-transform:uppercase; letter-spacing:0.3px;">CMD Sent</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Reports Table -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                    <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#3b82f6,#06b6d4); display:flex; align-items:center; justify-content:center;">
                        <i class="fas fa-table" style="color:white; font-size:0.75rem;"></i>
                    </div>
                    <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Report History</h3>
                </div>
                <?php if (!empty($myMonEodReports)): ?>
                <div style="overflow-x:auto;">
                    <table style="width:100%; border-collapse:collapse;">
                        <thead>
                            <tr style="background:var(--gray-50);">
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200);"><i class="fas fa-calendar" style="color:#6366f1; margin-right:4px;"></i>Date</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-wifi" style="color:#10b981; margin-right:4px;"></i>Online</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-wifi" style="color:#ef4444; opacity:0.5; margin-right:4px;"></i>Offline</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-terminal" style="color:#6366f1; margin-right:4px;"></i>CMD</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-gas-pump" style="color:#f59e0b; margin-right:4px;"></i>Fuel</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-bell" style="color:#ef4444; margin-right:4px;"></i>Alerts</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-phone" style="color:#3b82f6; margin-right:4px;"></i>Calls</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);">View</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($myMonEodReports as $mr): ?>
                            <tr style="border-bottom:1px solid var(--gray-100); transition:background 0.15s;" onmouseenter="this.style.background='var(--gray-50)'" onmouseleave="this.style.background='transparent'">
                                <td style="padding:11px 14px; font-size:0.82rem; font-weight:600; color:var(--gray-700);"><?= date('D, M j Y', strtotime($mr['report_date'])) ?></td>
                                <td style="padding:11px 14px; text-align:center;"><span style="background:rgba(16,185,129,0.1); color:#059669; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $mr['online_vehicles'] ?></span></td>
                                <td style="padding:11px 14px; text-align:center;"><span style="background:rgba(239,68,68,0.1); color:#dc2626; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $mr['offline_vehicles'] ?></span></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $mr['cmd_sent_offline'] ?></td>
                                <td style="padding:11px 14px; text-align:center;"><span style="background:rgba(245,158,11,0.1); color:#d97706; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $mr['fuel_drains'] ?></span></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $mr['geofence_alerts'] + $mr['sos_alerts'] + $mr['overspeed_alerts'] ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $mr['client_calls'] ?></td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <button type="button" class="btn-view-mon-eod" data-report='<?= htmlspecialchars(json_encode($mr), ENT_QUOTES) ?>'
                                        style="background:var(--primary); color:white; border:none; padding:5px 12px; border-radius:6px; font-size:0.72rem; font-weight:600; cursor:pointer; font-family:inherit; transition:opacity 0.15s;" onmouseenter="this.style.opacity='0.85'" onmouseleave="this.style.opacity='1'">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div style="padding:12px 1.5rem; border-top:1px solid var(--gray-100); text-align:right;">
                    <span style="font-size:0.72rem; color:var(--gray-400);"><?= count($myMonEodReports) ?> report(s)</span>
                </div>
                <?php else: ?>
                <div style="padding:50px 30px; text-align:center;">
                    <div style="width:60px; height:60px; border-radius:50%; background:linear-gradient(135deg,#eff6ff,#dbeafe); display:inline-flex; align-items:center; justify-content:center; margin-bottom:12px;">
                        <i class="fas fa-tower-broadcast" style="font-size:1.3rem; color:#3b82f6; opacity:0.6;"></i>
                    </div>
                    <h3 style="font-size:0.95rem; font-weight:700; color:var(--gray-600); margin:0 0 4px;">No Reports Yet</h3>
                    <p style="font-size:0.78rem; color:var(--gray-400); margin:0;">Submit your first monitoring EOD to see it here.</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Team Monitoring EOD Reports (Manager View) -->
        <?php if ($showTracking && $isMonitorMgr): ?>
        <div class="page-section" id="page-team-monitoring-eods">
            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#0f172a 0%,#1e3a5f 50%,#2563eb 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.05);"></div>
                <div style="position:absolute; bottom:-50px; right:80px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,0.03);"></div>
                <div style="display:flex; align-items:center; justify-content:space-between; position:relative; z-index:1; flex-wrap:wrap; gap:16px;">
                    <div style="display:flex; align-items:center; gap:16px;">
                        <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-users-viewfinder" style="font-size:1.4rem; color:white;"></i>
                        </div>
                        <div>
                            <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">Team Monitoring EODs</h1>
                            <p style="color:rgba(255,255,255,0.65); font-size:0.82rem; margin:4px 0 0;">Monitoring team end-of-day reports</p>
                        </div>
                    </div>
                    <div style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.15); border-radius:10px; padding:6px 14px; text-align:center;">
                        <div style="font-size:1rem; font-weight:800; color:white;"><?= count($teamMonEodReports) ?></div>
                        <div style="font-size:0.62rem; color:rgba(255,255,255,0.6); text-transform:uppercase; letter-spacing:0.3px;">Reports</div>
                    </div>
                </div>
            </div>

            <!-- Filter Bar -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:14px; padding:14px 20px; margin-bottom:14px; display:flex; align-items:center; gap:12px; flex-wrap:wrap; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                <i class="fas fa-filter" style="color:var(--gray-400); font-size:0.82rem;"></i>
                <select id="monFilterMonth" style="padding:8px 14px; border:1.5px solid var(--gray-200); border-radius:8px; font-family:inherit; font-size:0.82rem; font-weight:600; cursor:pointer;">
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                    <option value="<?= $m ?>" <?= $m == ($monMonth ?? date('n')) ? 'selected' : '' ?>><?= date('F', mktime(0,0,0,$m,1)) ?></option>
                    <?php endfor; ?>
                </select>
                <select id="monFilterYear" style="padding:8px 14px; border:1.5px solid var(--gray-200); border-radius:8px; font-family:inherit; font-size:0.82rem; font-weight:600; cursor:pointer;">
                    <?php for ($y = intval(date('Y')); $y >= 2024; $y--): ?>
                    <option value="<?= $y ?>" <?= $y == ($monYear ?? date('Y')) ? 'selected' : '' ?>><?= $y ?></option>
                    <?php endfor; ?>
                </select>
                <button type="button" onclick="window.location.href='dashboard.php?page=team-monitoring-eods&mon_month='+document.getElementById('monFilterMonth').value+'&mon_year='+document.getElementById('monFilterYear').value"
                    style="background:linear-gradient(135deg,#2563eb,#1d4ed8); color:white; border:none; padding:8px 18px; border-radius:8px; font-weight:700; font-size:0.8rem; cursor:pointer; font-family:inherit; display:flex; align-items:center; gap:6px;">
                    <i class="fas fa-search"></i> Filter
                </button>
            </div>

            <!-- Team Reports Table -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                    <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#6366f1,#8b5cf6); display:flex; align-items:center; justify-content:center;">
                        <i class="fas fa-table-list" style="color:white; font-size:0.75rem;"></i>
                    </div>
                    <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Team Reports</h3>
                </div>
                <?php if (!empty($teamMonEodReports)): ?>
                <div style="overflow-x:auto;">
                    <table style="width:100%; border-collapse:collapse;">
                        <thead>
                            <tr style="background:var(--gray-50);">
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200);">Date</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200);">Staff</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-wifi" style="color:#10b981;" title="Online"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-wifi" style="color:#ef4444; opacity:0.5;" title="Offline"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-terminal" style="color:#6366f1;" title="CMD Sent"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-gas-pump" style="color:#f59e0b;" title="Fuel Drains"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-map-marker-alt" style="color:#8b5cf6;" title="Geofence"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-exclamation-triangle" style="color:#ef4444;" title="SOS"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-tachometer-alt" style="color:#f97316;" title="Overspeed"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-phone" style="color:#3b82f6;" title="Calls"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);">View</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($teamMonEodReports as $tmr): ?>
                            <tr style="border-bottom:1px solid var(--gray-100); transition:background 0.15s;" onmouseenter="this.style.background='var(--gray-50)'" onmouseleave="this.style.background='transparent'">
                                <td style="padding:11px 14px; font-size:0.82rem; font-weight:600; color:var(--gray-700);"><?= date('M j', strtotime($tmr['report_date'])) ?></td>
                                <td style="padding:11px 14px;">
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <div style="width:28px; height:28px; border-radius:50%; background:linear-gradient(135deg,#1e3a5f,#2d5a8e); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                            <span style="color:white; font-size:0.55rem; font-weight:700;"><?= strtoupper(substr($tmr['staff_name'] ?? $tmr['full_name'] ?? '?', 0, 2)) ?></span>
                                        </div>
                                        <span style="font-size:0.82rem; font-weight:700; color:var(--gray-800);"><?= htmlspecialchars($tmr['staff_name'] ?? $tmr['full_name'] ?? 'Unknown') ?></span>
                                    </div>
                                </td>
                                <td style="padding:11px 14px; text-align:center;"><span style="background:rgba(16,185,129,0.1); color:#059669; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $tmr['online_vehicles'] ?></span></td>
                                <td style="padding:11px 14px; text-align:center;"><span style="background:rgba(239,68,68,0.1); color:#dc2626; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $tmr['offline_vehicles'] ?></span></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tmr['cmd_sent_offline'] ?></td>
                                <td style="padding:11px 14px; text-align:center;"><span style="background:rgba(245,158,11,0.1); color:#d97706; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $tmr['fuel_drains'] ?></span></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tmr['geofence_alerts'] ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tmr['sos_alerts'] ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tmr['overspeed_alerts'] ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tmr['client_calls'] ?></td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <button type="button" class="btn-view-mon-eod" data-report='<?= htmlspecialchars(json_encode($tmr), ENT_QUOTES) ?>'
                                        style="background:var(--primary); color:white; border:none; padding:5px 12px; border-radius:6px; font-size:0.72rem; font-weight:600; cursor:pointer; font-family:inherit;">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div style="padding:12px 1.5rem; border-top:1px solid var(--gray-100); text-align:right;">
                    <span style="font-size:0.72rem; color:var(--gray-400);"><?= count($teamMonEodReports) ?> report(s)</span>
                </div>
                <?php else: ?>
                <div style="padding:50px 30px; text-align:center;">
                    <div style="width:60px; height:60px; border-radius:50%; background:linear-gradient(135deg,#eff6ff,#dbeafe); display:inline-flex; align-items:center; justify-content:center; margin-bottom:12px;">
                        <i class="fas fa-users-viewfinder" style="font-size:1.3rem; color:#3b82f6; opacity:0.6;"></i>
                    </div>
                    <h3 style="font-size:0.95rem; font-weight:700; color:var(--gray-600); margin:0 0 4px;">No Reports for This Period</h3>
                    <p style="font-size:0.78rem; color:var(--gray-400); margin:0;">Try adjusting the month/year filter above.</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- ═══════════════════════════════════════════ -->
        <!-- INSURANCE EOD MODULE                        -->
        <!-- ═══════════════════════════════════════════ -->

        <!-- Insurance EOD Form -->
        <?php if ($showInsurance && $isInsStaff): ?>
        <div class="page-section" id="page-insurance-eod">
            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#0c4a6e 0%,#0369a1 50%,#0ea5e9 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.05);"></div>
                <div style="position:absolute; bottom:-50px; right:80px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,0.03);"></div>
                <div style="display:flex; align-items:center; justify-content:space-between; position:relative; z-index:1; flex-wrap:wrap; gap:16px;">
                    <div style="display:flex; align-items:center; gap:16px;">
                        <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-shield-halved" style="font-size:1.4rem; color:white;"></i>
                        </div>
                        <div>
                            <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">Insurance EOD Report</h1>
                            <p style="color:rgba(255,255,255,0.65); font-size:0.82rem; margin:4px 0 0;">Submit your daily insurance activity report — <?= date('l, F j, Y') ?></p>
                        </div>
                    </div>
                    <?php if ($todayInsEod): ?>
                    <div style="background:rgba(16,185,129,0.2); border:1px solid rgba(16,185,129,0.4); border-radius:10px; padding:8px 16px; display:flex; align-items:center; gap:8px;">
                        <i class="fas fa-check-circle" style="color:#34d399;"></i>
                        <span style="color:#d1fae5; font-size:0.78rem; font-weight:600;">Today's EOD submitted</span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($insMsg): ?><div class="alert alert-success" style="border-radius:12px; border-left:4px solid var(--success); animation:fadeIn 0.3s ease;"><?= $insMsg ?></div><?php endif; ?>
            <?php if ($insError): ?><div class="alert alert-danger" style="border-radius:12px; border-left:4px solid var(--danger); animation:fadeIn 0.3s ease;"><?= $insError ?></div><?php endif; ?>

            <form method="POST" action="dashboard.php?page=insurance-eod">
                <input type="hidden" name="action" value="submit_insurance_eod">

                <!-- Date -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04); margin-bottom:14px;">
                    <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#6366f1,#8b5cf6); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-calendar-day" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Report Date</h3>
                    </div>
                    <div style="padding:1.25rem 1.5rem;">
                        <input type="date" name="ieod_date" value="<?= $todayInsEod['report_date'] ?? date('Y-m-d') ?>" required
                            style="width:240px; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600; transition:border 0.2s;"
                            onfocus="this.style.borderColor='#0ea5e9'" onblur="this.style.borderColor='var(--gray-200)'">
                    </div>
                </div>

                <!-- Policy Activity Section -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04); margin-bottom:14px;">
                    <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#10b981,#059669); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-file-contract" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Policy Activity</h3>
                    </div>
                    <div style="padding:1.25rem 1.5rem;">
                        <div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:12px;">
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-plus-circle" style="color:#10b981; margin-right:4px;"></i> New Policies</label>
                                <input type="number" name="ieod_new_policies" value="<?= $todayInsEod['new_policies'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600; background:rgba(16,185,129,0.03);"
                                    onfocus="this.style.borderColor='#10b981'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-rotate" style="color:#3b82f6; margin-right:4px;"></i> Renewals</label>
                                <input type="number" name="ieod_renewals" value="<?= $todayInsEod['renewals'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600; background:rgba(59,130,246,0.03);"
                                    onfocus="this.style.borderColor='#3b82f6'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-file-lines" style="color:#8b5cf6; margin-right:4px;"></i> Quotations Sent</label>
                                <input type="number" name="ieod_quotations" value="<?= $todayInsEod['quotations_sent'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600; background:rgba(139,92,246,0.03);"
                                    onfocus="this.style.borderColor='#8b5cf6'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-ban" style="color:#ef4444; margin-right:4px;"></i> Cancellations</label>
                                <input type="number" name="ieod_cancellations" value="<?= $todayInsEod['cancellations'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600; background:rgba(239,68,68,0.03);"
                                    onfocus="this.style.borderColor='#ef4444'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Client Engagement Section -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04); margin-bottom:14px;">
                    <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#f59e0b,#d97706); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-users" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Client Engagement</h3>
                    </div>
                    <div style="padding:1.25rem 1.5rem;">
                        <div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:12px;">
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-phone" style="color:#0ea5e9; margin-right:4px;"></i> Follow-ups</label>
                                <input type="number" name="ieod_follow_ups" value="<?= $todayInsEod['follow_ups'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#0ea5e9'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-handshake" style="color:#f59e0b; margin-right:4px;"></i> Client Meetings</label>
                                <input type="number" name="ieod_meetings" value="<?= $todayInsEod['client_meetings'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#f59e0b'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-credit-card" style="color:#6366f1; margin-right:4px;"></i> IPF Applications</label>
                                <input type="number" name="ieod_ipf" value="<?= $todayInsEod['ipf_applications'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#6366f1'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-arrow-rotate-left" style="color:#06b6d4; margin-right:4px;"></i> Lapsed Recovered</label>
                                <input type="number" name="ieod_lapsed" value="<?= $todayInsEod['lapsed_recovered'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#06b6d4'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Claims & Financial Section -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04); margin-bottom:14px;">
                    <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#3b82f6,#06b6d4); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-coins" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Claims & Financial</h3>
                    </div>
                    <div style="padding:1.25rem 1.5rem;">
                        <div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:12px;">
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-file-medical" style="color:#f59e0b; margin-right:4px;"></i> Claims Reported</label>
                                <input type="number" name="ieod_claims_reported" value="<?= $todayInsEod['claims_reported'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#f59e0b'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-check-double" style="color:#10b981; margin-right:4px;"></i> Claims Settled</label>
                                <input type="number" name="ieod_claims_settled" value="<?= $todayInsEod['claims_settled'] ?? '' ?>" min="0" placeholder="0"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600;"
                                    onfocus="this.style.borderColor='#10b981'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-money-bill-trend-up" style="color:#059669; margin-right:4px;"></i> Premium Collected (KES)</label>
                                <input type="number" name="ieod_premium" value="<?= $todayInsEod['premium_collected'] ?? '' ?>" min="0" step="0.01" placeholder="0.00"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600; background:rgba(5,150,105,0.03);"
                                    onfocus="this.style.borderColor='#059669'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;"><i class="fas fa-percent" style="color:#8b5cf6; margin-right:4px;"></i> Commission Earned (KES)</label>
                                <input type="number" name="ieod_commission" value="<?= $todayInsEod['commission_earned'] ?? '' ?>" min="0" step="0.01" placeholder="0.00"
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.85rem; font-weight:600; background:rgba(139,92,246,0.03);"
                                    onfocus="this.style.borderColor='#8b5cf6'" onblur="this.style.borderColor='var(--gray-200)'">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Notes & Planning Section -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04); margin-bottom:14px;">
                    <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                        <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#8b5cf6,#a855f7); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-pen-to-square" style="color:white; font-size:0.75rem;"></i>
                        </div>
                        <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Notes & Planning</h3>
                    </div>
                    <div style="padding:1.25rem 1.5rem;">
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px; margin-bottom:14px;">
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;">Policy Types Sold</label>
                                <textarea name="ieod_policy_types" rows="2" placeholder="e.g. Motor Commercial x2, Medical x1, WIBA x1..."
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.82rem; resize:vertical;"
                                    onfocus="this.style.borderColor='#0ea5e9'" onblur="this.style.borderColor='var(--gray-200)'"><?= htmlspecialchars($todayInsEod['policy_types_sold'] ?? '') ?></textarea>
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;">Areas / Clients Visited</label>
                                <textarea name="ieod_areas" rows="2" placeholder="List areas or clients visited today..."
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.82rem; resize:vertical;"
                                    onfocus="this.style.borderColor='#0ea5e9'" onblur="this.style.borderColor='var(--gray-200)'"><?= htmlspecialchars($todayInsEod['areas_visited'] ?? '') ?></textarea>
                            </div>
                        </div>
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px; margin-bottom:14px;">
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;">Challenges</label>
                                <textarea name="ieod_challenges" rows="3" placeholder="Any challenges faced..."
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.82rem; resize:vertical;"
                                    onfocus="this.style.borderColor='#8b5cf6'" onblur="this.style.borderColor='var(--gray-200)'"><?= htmlspecialchars($todayInsEod['challenges'] ?? '') ?></textarea>
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;">Pending Tasks</label>
                                <textarea name="ieod_pending" rows="3" placeholder="Tasks pending completion..."
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.82rem; resize:vertical;"
                                    onfocus="this.style.borderColor='#8b5cf6'" onblur="this.style.borderColor='var(--gray-200)'"><?= htmlspecialchars($todayInsEod['pending_tasks'] ?? '') ?></textarea>
                            </div>
                        </div>
                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px;">
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;">Next Day Plan</label>
                                <textarea name="ieod_plan" rows="3" placeholder="Plan for tomorrow..."
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.82rem; resize:vertical;"
                                    onfocus="this.style.borderColor='#8b5cf6'" onblur="this.style.borderColor='var(--gray-200)'"><?= htmlspecialchars($todayInsEod['next_day_plan'] ?? '') ?></textarea>
                            </div>
                            <div>
                                <label style="font-size:0.72rem; font-weight:700; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; display:block; margin-bottom:6px;">Additional Notes</label>
                                <textarea name="ieod_notes" rows="3" placeholder="Any other observations..."
                                    style="width:100%; padding:10px 14px; border:1.5px solid var(--gray-200); border-radius:10px; font-family:inherit; font-size:0.82rem; resize:vertical;"
                                    onfocus="this.style.borderColor='#8b5cf6'" onblur="this.style.borderColor='var(--gray-200)'"><?= htmlspecialchars($todayInsEod['notes'] ?? '') ?></textarea>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Submit Footer -->
                <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; padding:1.25rem 1.5rem; display:flex; align-items:center; justify-content:space-between; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                    <span style="font-size:0.78rem; color:var(--gray-400);"><i class="fas fa-info-circle" style="margin-right:4px;"></i> All fields are optional — fill in what applies to your day.</span>
                    <button type="submit" style="background:linear-gradient(135deg,#0369a1,#0c4a6e); color:white; border:none; padding:12px 32px; border-radius:10px; font-weight:700; font-size:0.88rem; cursor:pointer; font-family:inherit; display:flex; align-items:center; gap:8px; transition:transform 0.15s, box-shadow 0.15s; box-shadow:0 2px 8px rgba(3,105,161,0.3);"
                        onmouseenter="this.style.transform='translateY(-1px)';this.style.boxShadow='0 4px 12px rgba(3,105,161,0.4)'"
                        onmouseleave="this.style.transform='none';this.style.boxShadow='0 2px 8px rgba(3,105,161,0.3)'">
                        <i class="fas fa-paper-plane"></i> <?= $todayInsEod ? 'Update EOD' : 'Submit EOD' ?>
                    </button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <!-- My Insurance EOD Reports -->
        <?php if ($showInsurance && $isInsStaff): ?>
        <div class="page-section" id="page-my-insurance-eods">
            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#0c4a6e 0%,#0369a1 50%,#0ea5e9 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.05);"></div>
                <div style="position:absolute; bottom:-50px; right:80px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,0.03);"></div>
                <div style="display:flex; align-items:center; justify-content:space-between; position:relative; z-index:1; flex-wrap:wrap; gap:16px;">
                    <div style="display:flex; align-items:center; gap:16px;">
                        <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-clock-rotate-left" style="font-size:1.4rem; color:white;"></i>
                        </div>
                        <div>
                            <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">My Insurance EOD Reports</h1>
                            <p style="color:rgba(255,255,255,0.65); font-size:0.82rem; margin:4px 0 0;">Your submitted insurance activity reports</p>
                        </div>
                    </div>
                    <div style="display:flex; gap:8px;">
                        <?php
                            $insTotalReports = count($myInsEodReports);
                            $insTotalPolicies = array_sum(array_column($myInsEodReports, 'new_policies'));
                            $insTotalPremium = array_sum(array_column($myInsEodReports, 'premium_collected'));
                            $insTotalRenewals = array_sum(array_column($myInsEodReports, 'renewals'));
                        ?>
                        <div style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.15); border-radius:10px; padding:6px 14px; text-align:center;">
                            <div style="font-size:1rem; font-weight:800; color:white;"><?= $insTotalReports ?></div>
                            <div style="font-size:0.62rem; color:rgba(255,255,255,0.6); text-transform:uppercase; letter-spacing:0.3px;">Reports</div>
                        </div>
                        <div style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.15); border-radius:10px; padding:6px 14px; text-align:center;">
                            <div style="font-size:1rem; font-weight:800; color:#34d399;"><?= $insTotalPolicies ?></div>
                            <div style="font-size:0.62rem; color:rgba(255,255,255,0.6); text-transform:uppercase; letter-spacing:0.3px;">Policies</div>
                        </div>
                        <div style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.15); border-radius:10px; padding:6px 14px; text-align:center;">
                            <div style="font-size:1rem; font-weight:800; color:#818cf8;"><?= $insTotalRenewals ?></div>
                            <div style="font-size:0.62rem; color:rgba(255,255,255,0.6); text-transform:uppercase; letter-spacing:0.3px;">Renewals</div>
                        </div>
                        <div style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.15); border-radius:10px; padding:6px 14px; text-align:center;">
                            <div style="font-size:1rem; font-weight:800; color:#fbbf24;">KES <?= number_format($insTotalPremium) ?></div>
                            <div style="font-size:0.62rem; color:rgba(255,255,255,0.6); text-transform:uppercase; letter-spacing:0.3px;">Premium</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Reports Table -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                    <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#3b82f6,#06b6d4); display:flex; align-items:center; justify-content:center;">
                        <i class="fas fa-table" style="color:white; font-size:0.75rem;"></i>
                    </div>
                    <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Report History</h3>
                </div>
                <?php if (!empty($myInsEodReports)): ?>
                <div style="overflow-x:auto;">
                    <table style="width:100%; border-collapse:collapse;">
                        <thead>
                            <tr style="background:var(--gray-50);">
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200);"><i class="fas fa-calendar" style="color:#0ea5e9; margin-right:4px;"></i>Date</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-plus-circle" style="color:#10b981; margin-right:4px;"></i>New</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-rotate" style="color:#3b82f6; margin-right:4px;"></i>Renewals</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-file-lines" style="color:#8b5cf6; margin-right:4px;"></i>Quotes</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-file-medical" style="color:#f59e0b; margin-right:4px;"></i>Claims</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-money-bill-trend-up" style="color:#059669; margin-right:4px;"></i>Premium</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-phone" style="color:#0ea5e9; margin-right:4px;"></i>Follow-ups</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);">View</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($myInsEodReports as $ir): ?>
                            <tr style="border-bottom:1px solid var(--gray-100); transition:background 0.15s;" onmouseenter="this.style.background='var(--gray-50)'" onmouseleave="this.style.background='transparent'">
                                <td style="padding:11px 14px; font-size:0.82rem; font-weight:600; color:var(--gray-700);"><?= date('D, M j Y', strtotime($ir['report_date'])) ?></td>
                                <td style="padding:11px 14px; text-align:center;"><span style="background:rgba(16,185,129,0.1); color:#059669; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $ir['new_policies'] ?></span></td>
                                <td style="padding:11px 14px; text-align:center;"><span style="background:rgba(59,130,246,0.1); color:#2563eb; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $ir['renewals'] ?></span></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $ir['quotations_sent'] ?></td>
                                <td style="padding:11px 14px; text-align:center;"><span style="background:rgba(245,158,11,0.1); color:#d97706; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $ir['claims_reported'] + $ir['claims_settled'] ?></span></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:700; color:#059669;">KES <?= number_format($ir['premium_collected']) ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $ir['follow_ups'] ?></td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <button type="button" class="btn-view-ins-eod" data-report='<?= htmlspecialchars(json_encode($ir), ENT_QUOTES) ?>'
                                        style="background:var(--primary); color:white; border:none; padding:5px 12px; border-radius:6px; font-size:0.72rem; font-weight:600; cursor:pointer; font-family:inherit; transition:opacity 0.15s;" onmouseenter="this.style.opacity='0.85'" onmouseleave="this.style.opacity='1'">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div style="padding:12px 1.5rem; border-top:1px solid var(--gray-100); text-align:right;">
                    <span style="font-size:0.72rem; color:var(--gray-400);"><?= count($myInsEodReports) ?> report(s)</span>
                </div>
                <?php else: ?>
                <div style="padding:50px 30px; text-align:center;">
                    <div style="width:60px; height:60px; border-radius:50%; background:linear-gradient(135deg,#ecfeff,#cffafe); display:inline-flex; align-items:center; justify-content:center; margin-bottom:12px;">
                        <i class="fas fa-shield-halved" style="font-size:1.3rem; color:#0ea5e9; opacity:0.6;"></i>
                    </div>
                    <h3 style="font-size:0.95rem; font-weight:700; color:var(--gray-600); margin:0 0 4px;">No Reports Yet</h3>
                    <p style="font-size:0.78rem; color:var(--gray-400); margin:0;">Submit your first insurance EOD to see it here.</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Team Insurance EOD Reports (Manager View) -->
        <?php if ($showInsurance && $isInsMgr): ?>
        <div class="page-section" id="page-team-insurance-eods">
            <!-- Hero Banner -->
            <div style="background:linear-gradient(135deg,#0c4a6e 0%,#0369a1 50%,#0ea5e9 100%); border-radius:16px; padding:2rem 2.5rem; margin-bottom:1.5rem; position:relative; overflow:hidden;">
                <div style="position:absolute; top:-30px; right:-20px; width:160px; height:160px; border-radius:50%; background:rgba(255,255,255,0.05);"></div>
                <div style="position:absolute; bottom:-50px; right:80px; width:120px; height:120px; border-radius:50%; background:rgba(255,255,255,0.03);"></div>
                <div style="display:flex; align-items:center; justify-content:space-between; position:relative; z-index:1; flex-wrap:wrap; gap:16px;">
                    <div style="display:flex; align-items:center; gap:16px;">
                        <div style="width:56px; height:56px; border-radius:14px; background:rgba(255,255,255,0.15); backdrop-filter:blur(10px); display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-users-viewfinder" style="font-size:1.4rem; color:white;"></i>
                        </div>
                        <div>
                            <h1 style="font-size:1.5rem; font-weight:800; color:white; margin:0;">Team Insurance EODs</h1>
                            <p style="color:rgba(255,255,255,0.65); font-size:0.82rem; margin:4px 0 0;">Insurance team end-of-day reports</p>
                        </div>
                    </div>
                    <div style="display:flex; gap:8px;">
                        <?php
                            $teamInsPolicies = array_sum(array_column($teamInsEodReports, 'new_policies'));
                            $teamInsPremium = array_sum(array_column($teamInsEodReports, 'premium_collected'));
                        ?>
                        <div style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.15); border-radius:10px; padding:6px 14px; text-align:center;">
                            <div style="font-size:1rem; font-weight:800; color:white;"><?= count($teamInsEodReports) ?></div>
                            <div style="font-size:0.62rem; color:rgba(255,255,255,0.6); text-transform:uppercase; letter-spacing:0.3px;">Reports</div>
                        </div>
                        <div style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.15); border-radius:10px; padding:6px 14px; text-align:center;">
                            <div style="font-size:1rem; font-weight:800; color:#34d399;"><?= $teamInsPolicies ?></div>
                            <div style="font-size:0.62rem; color:rgba(255,255,255,0.6); text-transform:uppercase; letter-spacing:0.3px;">Policies</div>
                        </div>
                        <div style="background:rgba(255,255,255,0.1); border:1px solid rgba(255,255,255,0.15); border-radius:10px; padding:6px 14px; text-align:center;">
                            <div style="font-size:1rem; font-weight:800; color:#fbbf24;">KES <?= number_format($teamInsPremium) ?></div>
                            <div style="font-size:0.62rem; color:rgba(255,255,255,0.6); text-transform:uppercase; letter-spacing:0.3px;">Premium</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Filter Bar -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:14px; padding:14px 20px; margin-bottom:14px; display:flex; align-items:center; gap:12px; flex-wrap:wrap; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                <i class="fas fa-filter" style="color:var(--gray-400); font-size:0.82rem;"></i>
                <select id="insFilterMonth" style="padding:8px 14px; border:1.5px solid var(--gray-200); border-radius:8px; font-family:inherit; font-size:0.82rem; font-weight:600; cursor:pointer;">
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                    <option value="<?= $m ?>" <?= $m == ($insMonth ?? date('n')) ? 'selected' : '' ?>><?= date('F', mktime(0,0,0,$m,1)) ?></option>
                    <?php endfor; ?>
                </select>
                <select id="insFilterYear" style="padding:8px 14px; border:1.5px solid var(--gray-200); border-radius:8px; font-family:inherit; font-size:0.82rem; font-weight:600; cursor:pointer;">
                    <?php for ($y = intval(date('Y')); $y >= 2024; $y--): ?>
                    <option value="<?= $y ?>" <?= $y == ($insYear ?? date('Y')) ? 'selected' : '' ?>><?= $y ?></option>
                    <?php endfor; ?>
                </select>
                <button type="button" onclick="window.location.href='dashboard.php?page=team-insurance-eods&ins_month='+document.getElementById('insFilterMonth').value+'&ins_year='+document.getElementById('insFilterYear').value"
                    style="background:linear-gradient(135deg,#0369a1,#0c4a6e); color:white; border:none; padding:8px 18px; border-radius:8px; font-weight:700; font-size:0.8rem; cursor:pointer; font-family:inherit; display:flex; align-items:center; gap:6px;">
                    <i class="fas fa-search"></i> Filter
                </button>
            </div>

            <!-- Team Reports Table -->
            <div style="background:var(--white); border:1px solid var(--gray-100); border-radius:16px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                <div style="padding:1rem 1.5rem; border-bottom:1px solid var(--gray-100); display:flex; align-items:center; gap:10px;">
                    <div style="width:32px; height:32px; border-radius:8px; background:linear-gradient(135deg,#0369a1,#0ea5e9); display:flex; align-items:center; justify-content:center;">
                        <i class="fas fa-table-list" style="color:white; font-size:0.75rem;"></i>
                    </div>
                    <h3 style="font-size:0.9rem; font-weight:700; color:var(--gray-800); margin:0;">Team Reports</h3>
                </div>
                <?php if (!empty($teamInsEodReports)): ?>
                <div style="overflow-x:auto;">
                    <table style="width:100%; border-collapse:collapse;">
                        <thead>
                            <tr style="background:var(--gray-50);">
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200);">Date</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:left; border-bottom:2px solid var(--gray-200);">Staff</th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-plus-circle" style="color:#10b981;" title="New Policies"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-rotate" style="color:#3b82f6;" title="Renewals"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-file-lines" style="color:#8b5cf6;" title="Quotations"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-file-medical" style="color:#f59e0b;" title="Claims"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-money-bill-trend-up" style="color:#059669;" title="Premium"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-handshake" style="color:#f59e0b;" title="Meetings"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);"><i class="fas fa-phone" style="color:#0ea5e9;" title="Follow-ups"></i></th>
                                <th style="padding:12px 14px; font-size:0.68rem; text-transform:uppercase; letter-spacing:0.5px; color:var(--gray-500); font-weight:700; text-align:center; border-bottom:2px solid var(--gray-200);">View</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($teamInsEodReports as $tir): ?>
                            <tr style="border-bottom:1px solid var(--gray-100); transition:background 0.15s;" onmouseenter="this.style.background='var(--gray-50)'" onmouseleave="this.style.background='transparent'">
                                <td style="padding:11px 14px; font-size:0.82rem; font-weight:600; color:var(--gray-700);"><?= date('M j', strtotime($tir['report_date'])) ?></td>
                                <td style="padding:11px 14px;">
                                    <div style="display:flex; align-items:center; gap:8px;">
                                        <div style="width:28px; height:28px; border-radius:50%; background:linear-gradient(135deg,#0c4a6e,#0369a1); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                            <span style="color:white; font-size:0.55rem; font-weight:700;"><?= strtoupper(substr($tir['staff_name'] ?? $tir['full_name'] ?? '?', 0, 2)) ?></span>
                                        </div>
                                        <span style="font-size:0.82rem; font-weight:700; color:var(--gray-800);"><?= htmlspecialchars($tir['staff_name'] ?? $tir['full_name'] ?? 'Unknown') ?></span>
                                    </div>
                                </td>
                                <td style="padding:11px 14px; text-align:center;"><span style="background:rgba(16,185,129,0.1); color:#059669; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $tir['new_policies'] ?></span></td>
                                <td style="padding:11px 14px; text-align:center;"><span style="background:rgba(59,130,246,0.1); color:#2563eb; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $tir['renewals'] ?></span></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tir['quotations_sent'] ?></td>
                                <td style="padding:11px 14px; text-align:center;"><span style="background:rgba(245,158,11,0.1); color:#d97706; padding:3px 10px; border-radius:8px; font-size:0.75rem; font-weight:700;"><?= $tir['claims_reported'] + $tir['claims_settled'] ?></span></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:700; color:#059669;">KES <?= number_format($tir['premium_collected']) ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tir['client_meetings'] ?></td>
                                <td style="padding:11px 14px; text-align:center; font-size:0.82rem; font-weight:600; color:var(--gray-600);"><?= $tir['follow_ups'] ?></td>
                                <td style="padding:11px 14px; text-align:center;">
                                    <button type="button" class="btn-view-ins-eod" data-report='<?= htmlspecialchars(json_encode($tir), ENT_QUOTES) ?>'
                                        style="background:var(--primary); color:white; border:none; padding:5px 12px; border-radius:6px; font-size:0.72rem; font-weight:600; cursor:pointer; font-family:inherit;">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div style="padding:12px 1.5rem; border-top:1px solid var(--gray-100); text-align:right;">
                    <span style="font-size:0.72rem; color:var(--gray-400);"><?= count($teamInsEodReports) ?> report(s)</span>
                </div>
                <?php else: ?>
                <div style="padding:50px 30px; text-align:center;">
                    <div style="width:60px; height:60px; border-radius:50%; background:linear-gradient(135deg,#ecfeff,#cffafe); display:inline-flex; align-items:center; justify-content:center; margin-bottom:12px;">
                        <i class="fas fa-users-viewfinder" style="font-size:1.3rem; color:#0ea5e9; opacity:0.6;"></i>
                    </div>
                    <h3 style="font-size:0.95rem; font-weight:700; color:var(--gray-600); margin:0 0 4px;">No Reports for This Period</h3>
                    <p style="font-size:0.78rem; color:var(--gray-400); margin:0;">Try adjusting the month/year filter above.</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

    </main>

    <script>
        // ===== Session Timeout Warning =====
        (function() {
            const TIMEOUT = <?= SESSION_TIMEOUT ?> * 1000; // ms
            const WARNING_BEFORE = 2 * 60 * 1000; // warn 2 min before
            let lastActivity = Date.now();
            let warningShown = false;

            function resetTimer() { lastActivity = Date.now(); warningShown = false; }
            ['click','keypress','mousemove','scroll','touchstart'].forEach(e => document.addEventListener(e, resetTimer, {passive:true}));

            setInterval(function() {
                const elapsed = Date.now() - lastActivity;
                const remaining = TIMEOUT - elapsed;
                if (remaining <= 0) {
                    window.location.href = 'logout.php';
                } else if (remaining <= WARNING_BEFORE && !warningShown) {
                    warningShown = true;
                    const mins = Math.ceil(remaining / 60000);
                    if (confirm('Your session will expire in ' + mins + ' minute(s) due to inactivity. Click OK to stay logged in.')) {
                        // Ping server to refresh session
                        fetch('dashboard.php?keepalive=1', {method:'HEAD'}).catch(()=>{});
                        resetTimer();
                    }
                }
            }, 15000);
        })();

        // Page navigation
        function switchPage(page) {
            document.querySelectorAll('.page-section').forEach(s => s.classList.remove('active'));
            document.querySelectorAll('.sidebar-nav a').forEach(a => a.classList.remove('active'));

            const section = document.getElementById('page-' + page);
            if (section) section.classList.add('active');

            const link = document.querySelector('[data-page="' + page + '"]');
            if (link) link.classList.add('active');

            const titles = {
                'overview': 'Dashboard',
                'request-leave': 'Request Leave',
                'my-leaves': 'My Leaves',
                'approvals': 'Pending Approvals',
                'all-leaves': 'All Leave Requests',
                'manage-staff': 'Manage Staff',
                'manage-branches': 'Manage Branches',
                'branch-comparison': 'Branch Performance',
                'eod-report': 'End of Day Report',
                'eod-history': 'My EOD Reports',
                'team-reports': 'Team Sales Reports',
                'marketing-sheet': 'Marketing Sheet',
                'marketing-history': 'My Marketing Sheets',
                'team-marketing': 'Team Marketing',
                'my-account': 'My Account',
                'leave-calendar': 'Leave Calendar',
                'announcements': 'Announcements',
                'my-reviews': 'My Performance Reviews',
                'my-goals': 'My Goals',
                'performance-reviews': 'Team Performance Reviews',
                'review-cycles': 'Review Cycles',
                'monthly-collection': 'Monthly Collection Report',
                'collection-history': 'My Collection Reports',
                'payment-reminders': 'Payment Reminders',
                'collection-overview': 'Collection Overview',
                'team-collections': 'Team Collections',
                'new-installation': 'New Installation',
                'tech-eod': 'Technician EOD Report',
                'my-installations': 'My Installations',
                'my-tech-eods': 'My EOD Reports',
                'installation-overview': 'Installation Overview',
                'all-installations': 'All Installations',
                'team-tech-eods': 'Team Tech EODs',
                'tracking-sales-eod': 'Tracking Sales EOD',
                'tracking-sales-history': 'My Sales Reports',
                'team-tracking-sales': 'Team Tracking Sales',
                'monitoring-eod': 'Monitoring EOD Report',
                'my-monitoring-eods': 'My Monitoring EODs',
                'team-monitoring-eods': 'Team Monitoring EODs',
                'insurance-eod': 'Insurance EOD Report',
                'my-insurance-eods': 'My Insurance EODs',
                'team-insurance-eods': 'Team Insurance EODs',
            };
            document.getElementById('pageTitle').textContent = titles[page] || 'Dashboard';

            // Close mobile sidebar
            document.getElementById('sidebar').classList.remove('open');
            document.getElementById('sidebarOverlay').classList.remove('active');
        }

        // Nav clicks
        document.querySelectorAll('.sidebar-nav a[data-page]').forEach(a => {
            a.addEventListener('click', function(e) {
                e.preventDefault();
                switchPage(this.dataset.page);
            });
        });

        // Mobile sidebar toggle
        document.getElementById('menuToggle').addEventListener('click', function() {
            document.getElementById('sidebar').classList.toggle('open');
            document.getElementById('sidebarOverlay').classList.toggle('active');
        });
        document.getElementById('sidebarOverlay').addEventListener('click', function() {
            document.getElementById('sidebar').classList.remove('open');
            this.classList.remove('active');
        });

        // Toggle password visibility
        function togglePw(id) {
            const inp = document.getElementById(id);
            const icon = inp.parentElement.querySelector('i');
            if (inp.type === 'password') {
                inp.type = 'text';
                icon.classList.replace('fa-eye', 'fa-eye-slash');
            } else {
                inp.type = 'password';
                icon.classList.replace('fa-eye-slash', 'fa-eye');
            }
        }

        // Edit Staff Modal
        function openEditModal(staffData) {
            document.getElementById('edit_id').value = staffData.id;
            document.getElementById('edit_name').value = staffData.full_name || '';
            document.getElementById('edit_phone').value = staffData.phone || '';
            document.getElementById('edit_gender').value = staffData.gender || '';
            document.getElementById('edit_position').value = staffData.position || '';
            document.getElementById('edit_reset_password').value = '';

            // Set branch
            const branchSel = document.getElementById('edit_branch');
            branchSel.value = staffData.branch || '';

            // Set select values
            const deptSel = document.getElementById('edit_department');
            deptSel.value = staffData.department || '';
            if (!deptSel.value && staffData.department) {
                // Add option if not in list
                const opt = document.createElement('option');
                opt.value = staffData.department;
                opt.textContent = staffData.department;
                deptSel.appendChild(opt);
                deptSel.value = staffData.department;
            }

            document.getElementById('edit_role').value = staffData.role || 'staff';
            document.getElementById('edit_supervisor').value = staffData.supervisor_id || '';

            const modal = document.getElementById('editStaffModal');
            modal.style.display = 'flex';
        }

        function closeEditModal() {
            document.getElementById('editStaffModal').style.display = 'none';
        }

        // Close modal on background click
        document.getElementById('editStaffModal').addEventListener('click', function(e) {
            if (e.target === this) closeEditModal();
        });

        // After password change or profile update, navigate to account page
        <?php if ($pwMsg || $pwError || $profileMsg || $profileError): ?>
        switchPage('my-account');
        <?php endif; ?>

        // After staff edit, navigate to manage-staff page
        <?php if ($editMsg || $editError): ?>
        switchPage('manage-staff');
        <?php endif; ?>

        // After branch action, navigate to manage-branches page
        <?php if ($branchMsg || $branchError): ?>
        switchPage('manage-branches');
        <?php endif; ?>

        // Show success/error from URL params
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.get('leave_submitted') === '1') {
            switchPage('my-leaves');
        }
        if (urlParams.get('approval_done') === '1') {
            switchPage('approvals');
        }
        if (urlParams.get('page')) {
            switchPage(urlParams.get('page'));
        }

        // ===== EOD Report Functions =====
        const loanTypes = <?= json_encode(LOAN_TYPES) ?>;
        const leadSources = <?= json_encode(LEAD_SOURCES) ?>;

        function makeOptions(obj, selected) {
            return Object.entries(obj).map(([k,v]) => `<option value="${k}" ${k===selected?'selected':''}>${v}</option>`).join('');
        }

        function addRow(type) {
            const tbody = document.querySelector(`#${type}-table tbody`);
            const tr = document.createElement('tr');
            const delBtn = `<td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>`;

            if (type === 'pipeline') {
                tr.innerHTML = `
                    <td><input type="text" name="pipeline_client[]" placeholder="Client name" class="eod-input"></td>
                    <td><input type="number" name="pipeline_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><select name="pipeline_loan_type[]" class="eod-input">${makeOptions(loanTypes,'')}</select></td>
                    <td><input type="text" name="pipeline_security[]" placeholder="e.g. BMW 2020" class="eod-input"></td>
                    <td><input type="text" name="pipeline_remarks[]" placeholder="Remarks" class="eod-input"></td>
                    <td><select name="pipeline_source[]" class="eod-input">${makeOptions(leadSources,'')}</select></td>
                    ${delBtn}`;
            } else if (type === 'proj') {
                tr.innerHTML = `
                    <td><input type="text" name="proj_client[]" placeholder="Client name" class="eod-input"></td>
                    <td><input type="number" name="proj_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><select name="proj_loan_type[]" class="eod-input">${makeOptions(loanTypes,'')}</select></td>
                    <td><input type="text" name="proj_security[]" placeholder="e.g. Mazda CX5" class="eod-input"></td>
                    <td><input type="text" name="proj_remarks[]" placeholder="Remarks" class="eod-input"></td>
                    <td><select name="proj_source[]" class="eod-input">${makeOptions(leadSources,'')}</select></td>
                    ${delBtn}`;
            } else if (type === 'disb') {
                tr.innerHTML = `
                    <td><input type="text" name="disb_client[]" placeholder="Client name" class="eod-input"></td>
                    <td><input type="number" name="disb_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><select name="disb_loan_type[]" class="eod-input">${makeOptions(loanTypes,'')}</select></td>
                    <td><input type="text" name="disb_security[]" placeholder="e.g. Toyota 2018" class="eod-input"></td>
                    <td><input type="text" name="disb_remarks[]" placeholder="Remarks" class="eod-input"></td>
                    <td><input type="date" name="disb_date[]" class="eod-input"></td>
                    ${delBtn}`;
            } else if (type === 'val') {
                tr.innerHTML = `
                    <td><input type="date" name="val_date[]" class="eod-input"></td>
                    <td><input type="text" name="val_client[]" placeholder="Client name" class="eod-input"></td>
                    <td><select name="val_loan_type[]" class="eod-input">${makeOptions(loanTypes,'')}</select></td>
                    <td><input type="text" name="val_security[]" placeholder="e.g. Alto 2017" class="eod-input"></td>
                    <td><input type="number" name="val_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><input type="text" name="val_remarks[]" placeholder="Remarks" class="eod-input"></td>
                    ${delBtn}`;
            } else if (type === 'opt') {
                tr.innerHTML = `
                    <td><input type="text" name="opt_client[]" placeholder="Client name" class="eod-input"></td>
                    <td><select name="opt_loan_type[]" class="eod-input">${makeOptions(loanTypes,'')}</select></td>
                    <td><input type="number" name="opt_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><input type="text" name="opt_security[]" placeholder="e.g. Honda 2019" class="eod-input"></td>
                    <td><input type="text" name="opt_reason[]" placeholder="Reason" class="eod-input"></td>
                    <td><input type="date" name="opt_val_date[]" class="eod-input"></td>
                    ${delBtn}`;
            }
            tbody.appendChild(tr);
            tr.querySelector('input')?.focus();
        }

        // ===== Tracking Sales EOD — addTsRow (mirrors addRow for ts- tables) =====
        function addTsRow(type) {
            const tbody = document.querySelector(`#ts-${type}-table tbody`);
            if (!tbody) return;
            const tr = document.createElement('tr');
            const delBtn = `<td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>`;

            if (type === 'pipeline') {
                tr.innerHTML = `
                    <td><input type="text" name="pipeline_client[]" placeholder="Client name" class="eod-input"></td>
                    <td><input type="number" name="pipeline_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><select name="pipeline_loan_type[]" class="eod-input">${makeOptions(loanTypes,'')}</select></td>
                    <td><input type="text" name="pipeline_security[]" placeholder="e.g. BMW 2020" class="eod-input"></td>
                    <td><input type="text" name="pipeline_remarks[]" placeholder="Remarks" class="eod-input"></td>
                    <td><select name="pipeline_source[]" class="eod-input">${makeOptions(leadSources,'')}</select></td>
                    ${delBtn}`;
            } else if (type === 'proj') {
                tr.innerHTML = `
                    <td><input type="text" name="proj_client[]" placeholder="Client name" class="eod-input"></td>
                    <td><input type="number" name="proj_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><select name="proj_loan_type[]" class="eod-input">${makeOptions(loanTypes,'')}</select></td>
                    <td><input type="text" name="proj_security[]" placeholder="e.g. Mazda CX5" class="eod-input"></td>
                    <td><input type="text" name="proj_remarks[]" placeholder="Remarks" class="eod-input"></td>
                    <td><select name="proj_source[]" class="eod-input">${makeOptions(leadSources,'')}</select></td>
                    ${delBtn}`;
            } else if (type === 'disb') {
                tr.innerHTML = `
                    <td><input type="text" name="disb_client[]" placeholder="Client name" class="eod-input"></td>
                    <td><input type="number" name="disb_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><select name="disb_loan_type[]" class="eod-input">${makeOptions(loanTypes,'')}</select></td>
                    <td><input type="text" name="disb_security[]" placeholder="e.g. Toyota 2018" class="eod-input"></td>
                    <td><input type="text" name="disb_remarks[]" placeholder="Remarks" class="eod-input"></td>
                    <td><input type="date" name="disb_date[]" class="eod-input"></td>
                    ${delBtn}`;
            } else if (type === 'val') {
                tr.innerHTML = `
                    <td><input type="date" name="val_date[]" class="eod-input"></td>
                    <td><input type="text" name="val_client[]" placeholder="Client name" class="eod-input"></td>
                    <td><select name="val_loan_type[]" class="eod-input">${makeOptions(loanTypes,'')}</select></td>
                    <td><input type="text" name="val_security[]" placeholder="e.g. Alto 2017" class="eod-input"></td>
                    <td><input type="number" name="val_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><input type="text" name="val_remarks[]" placeholder="Remarks" class="eod-input"></td>
                    ${delBtn}`;
            } else if (type === 'opt') {
                tr.innerHTML = `
                    <td><input type="text" name="opt_client[]" placeholder="Client name" class="eod-input"></td>
                    <td><select name="opt_loan_type[]" class="eod-input">${makeOptions(loanTypes,'')}</select></td>
                    <td><input type="number" name="opt_amount[]" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><input type="text" name="opt_security[]" placeholder="e.g. Honda 2019" class="eod-input"></td>
                    <td><input type="text" name="opt_reason[]" placeholder="Reason" class="eod-input"></td>
                    <td><input type="date" name="opt_val_date[]" class="eod-input"></td>
                    ${delBtn}`;
            }
            tbody.appendChild(tr);
            tr.querySelector('input')?.focus();
        }

        // ===== EOD View Modal =====
        function viewEodReport(report) {
            const r = typeof report === 'string' ? JSON.parse(report) : report;
            const fmt = n => 'KES ' + Number(n||0).toLocaleString();
            const pct = n => Number(n||0).toFixed(1) + '%';
            const lt = loanTypes;
            const ls = leadSources;

            let html = `
            <div class="eod-modal-section">
                <h4><i class="fas fa-bullseye"></i> Targets & KPIs</h4>
                <div class="kpi-grid">
                    <div class="kpi-item"><div class="kpi-label">Sales Target</div><div class="kpi-value">${fmt(r.sales_target)}</div></div>
                    <div class="kpi-item"><div class="kpi-label">MTD Achieved</div><div class="kpi-value">${fmt(r.mtd_achieved)}</div></div>
                    <div class="kpi-item"><div class="kpi-label">% Achieved</div><div class="kpi-value" style="color:${r.sales_achieved_pct>=80?'var(--success)':r.sales_achieved_pct>=50?'var(--warning)':'var(--danger)'}">${pct(r.sales_achieved_pct)}</div></div>
                    <div class="kpi-item"><div class="kpi-label">Val. Target</div><div class="kpi-value">${r.valuations_target||0}</div></div>
                    <div class="kpi-item"><div class="kpi-label">Val. Done</div><div class="kpi-value">${r.valuations_done||0}</div></div>
                    <div class="kpi-item"><div class="kpi-label">Val. % Done</div><div class="kpi-value">${pct(r.valuations_achieved_pct)}</div></div>
                    <div class="kpi-item"><div class="kpi-label">Dropped Val.</div><div class="kpi-value">${r.dropped_valuations||0}</div></div>
                    <div class="kpi-item"><div class="kpi-label">New Business</div><div class="kpi-value">${r.new_business||0}</div></div>
                    <div class="kpi-item"><div class="kpi-label">Repeat Business</div><div class="kpi-value">${r.repeat_business||0}</div></div>
                </div>
            </div>`;

            // Helper for table sections
            function makeTable(title, icon, items, cols) {
                if (!items || items.length === 0) return `<div class="eod-modal-section"><h4><i class="fas fa-${icon}"></i> ${title}</h4><p style="color:var(--gray-500);font-size:0.82rem;">No entries.</p></div>`;
                let h = `<div class="eod-modal-section"><h4><i class="fas fa-${icon}"></i> ${title}</h4><div class="table-wrap"><table><thead><tr>`;
                cols.forEach(c => h += `<th>${c.label}</th>`);
                h += '</tr></thead><tbody>';
                items.forEach(item => {
                    h += '<tr>';
                    cols.forEach(c => {
                        let v = item[c.key] || '';
                        if (c.format === 'money') v = fmt(v);
                        if (c.format === 'loan') v = lt[v] || v;
                        if (c.format === 'source') v = ls[v] || v;
                        if (c.format === 'date' && v) { try { v = new Date(v).toLocaleDateString('en-GB', {day:'numeric',month:'short',year:'numeric'}); } catch(e){} }
                        h += `<td>${v}</td>`;
                    });
                    h += '</tr>';
                });
                h += '</tbody></table></div></div>';
                return h;
            }

            html += makeTable('Ongoing Pipeline (' + fmt(r.pipeline_total) + ')', 'chart-bar', r.pipeline, [
                {label:'Client',key:'client_name'},{label:'Amount',key:'amount',format:'money'},{label:'Loan Type',key:'loan_type',format:'loan'},
                {label:'Security/YOM',key:'security_yom'},{label:'Remarks',key:'remarks'},{label:'Source',key:'source',format:'source'}
            ]);
            html += makeTable('Projections (' + fmt(r.projections_total) + ')', 'arrow-trend-up', r.projections, [
                {label:'Client',key:'client_name'},{label:'Amount',key:'amount',format:'money'},{label:'Loan Type',key:'loan_type',format:'loan'},
                {label:'Security/YOM',key:'security_yom'},{label:'Remarks',key:'remarks'},{label:'Source',key:'source',format:'source'}
            ]);
            html += makeTable('Disbursements (' + fmt(r.disbursements_total) + ')', 'money-bill-transfer', r.disbursements, [
                {label:'Client',key:'client_name'},{label:'Amount',key:'amount',format:'money'},{label:'Loan Type',key:'loan_type',format:'loan'},
                {label:'Security/YOM',key:'security_yom'},{label:'Remarks',key:'remarks'},{label:'Date',key:'disb_date',format:'date'}
            ]);
            html += makeTable('Valuations', 'file-invoice-dollar', r.valuations, [
                {label:'Date',key:'val_date',format:'date'},{label:'Client',key:'client_name'},{label:'Loan Type',key:'loan_type',format:'loan'},
                {label:'Security/YOM',key:'security_yom'},{label:'Amount',key:'amount',format:'money'},{label:'Remarks',key:'remarks'}
            ]);
            html += makeTable('Clients That Opted Out', 'user-xmark', r.opted_out, [
                {label:'Client',key:'client_name'},{label:'Loan Type',key:'loan_type',format:'loan'},{label:'Amount',key:'amount',format:'money'},
                {label:'Security/YOM',key:'security_yom'},{label:'Reason',key:'reason'},{label:'Val. Date',key:'val_date',format:'date'}
            ]);

            const reportDate = new Date(r.report_date).toLocaleDateString('en-GB', {weekday:'long',day:'numeric',month:'long',year:'numeric'});
            document.getElementById('eodModalTitle').innerHTML = `<i class="fas fa-file-lines" style="color:var(--accent)"></i> ${r.staff_name} — ${reportDate}`;
            document.getElementById('eodModalBody').innerHTML = html;
            document.getElementById('eodModalOverlay').classList.add('active');
        }

        function closeEodModal() {
            document.getElementById('eodModalOverlay').classList.remove('active');
        }

        // Attach click to view buttons (team reports modal)
        document.querySelectorAll('.btn-view-eod').forEach(btn => {
            btn.addEventListener('click', () => viewEodReport(btn.dataset.report));
        });

        // Attach click to load buttons (My Reports -> open filled form)
        document.querySelectorAll('.btn-load-eod').forEach(btn => {
            btn.addEventListener('click', () => loadReportIntoForm(btn.dataset.report));
        });

        // ===== Tracking Sales EOD — view & load buttons =====
        // View uses the same modal as credit sales (identical data format)
        document.querySelectorAll('.btn-view-ts-eod').forEach(btn => {
            btn.addEventListener('click', () => viewEodReport(btn.dataset.report));
        });

        // Load tracking sales report into the tracking sales EOD form
        document.querySelectorAll('.btn-load-ts-eod').forEach(btn => {
            btn.addEventListener('click', () => loadTsReportIntoForm(btn.dataset.report));
        });

        function loadTsReportIntoForm(reportData) {
            const r = typeof reportData === 'string' ? JSON.parse(reportData) : reportData;
            const form = document.getElementById('tsEodForm');
            if (!form) return;

            switchPage('tracking-sales-eod');

            // Fill header fields
            form.querySelector('[name="report_date"]').value = r.report_date || '';
            form.querySelector('[name="sales_target"]').value = r.sales_target || '';
            form.querySelector('[name="mtd_achieved"]').value = r.mtd_achieved || '';
            form.querySelector('[name="valuations_target"]').value = r.valuations_target || '';
            form.querySelector('[name="valuations_done"]').value = r.valuations_done || '';
            form.querySelector('[name="dropped_valuations"]').value = r.dropped_valuations || '';
            form.querySelector('[name="new_business"]').value = r.new_business || '';
            form.querySelector('[name="repeat_business"]').value = r.repeat_business || '';

            function populateTsTable(tableId, items, buildRow) {
                const tbody = document.querySelector('#' + tableId + ' tbody');
                if (!tbody) return;
                tbody.innerHTML = '';
                if (!items || items.length === 0) {
                    const tr = document.createElement('tr');
                    tr.innerHTML = buildRow({});
                    tbody.appendChild(tr);
                } else {
                    items.forEach(item => {
                        const tr = document.createElement('tr');
                        tr.innerHTML = buildRow(item);
                        tbody.appendChild(tr);
                    });
                }
            }

            const delBtn = `<td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>`;

            populateTsTable('ts-pipeline-table', r.pipeline, function(p) {
                return `<td><input type="text" name="pipeline_client[]" value="${p.client_name||''}" placeholder="Client name" class="eod-input"></td>
                    <td><input type="number" name="pipeline_amount[]" value="${p.amount||''}" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><select name="pipeline_loan_type[]" class="eod-input">${makeOptions(loanTypes, p.loan_type||'')}</select></td>
                    <td><input type="text" name="pipeline_security[]" value="${p.security_yom||''}" placeholder="e.g. BMW 2020" class="eod-input"></td>
                    <td><input type="text" name="pipeline_remarks[]" value="${p.remarks||''}" placeholder="Remarks" class="eod-input"></td>
                    <td><select name="pipeline_source[]" class="eod-input">${makeOptions(leadSources, p.source||'')}</select></td>
                    ${delBtn}`;
            });

            populateTsTable('ts-proj-table', r.projections, function(p) {
                return `<td><input type="text" name="proj_client[]" value="${p.client_name||''}" placeholder="Client name" class="eod-input"></td>
                    <td><input type="number" name="proj_amount[]" value="${p.amount||''}" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><select name="proj_loan_type[]" class="eod-input">${makeOptions(loanTypes, p.loan_type||'')}</select></td>
                    <td><input type="text" name="proj_security[]" value="${p.security_yom||''}" placeholder="e.g. Mazda CX5" class="eod-input"></td>
                    <td><input type="text" name="proj_remarks[]" value="${p.remarks||''}" placeholder="Remarks" class="eod-input"></td>
                    <td><select name="proj_source[]" class="eod-input">${makeOptions(leadSources, p.source||'')}</select></td>
                    ${delBtn}`;
            });

            populateTsTable('ts-disb-table', r.disbursements, function(d) {
                return `<td><input type="text" name="disb_client[]" value="${d.client_name||''}" placeholder="Client name" class="eod-input"></td>
                    <td><input type="number" name="disb_amount[]" value="${d.amount||''}" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><select name="disb_loan_type[]" class="eod-input">${makeOptions(loanTypes, d.loan_type||'')}</select></td>
                    <td><input type="text" name="disb_security[]" value="${d.security_yom||''}" placeholder="e.g. Toyota 2018" class="eod-input"></td>
                    <td><input type="text" name="disb_remarks[]" value="${d.remarks||''}" placeholder="Remarks" class="eod-input"></td>
                    <td><input type="date" name="disb_date[]" value="${d.disb_date||''}" class="eod-input"></td>
                    ${delBtn}`;
            });

            populateTsTable('ts-val-table', r.valuations, function(v) {
                return `<td><input type="date" name="val_date[]" value="${v.val_date||''}" class="eod-input"></td>
                    <td><input type="text" name="val_client[]" value="${v.client_name||''}" placeholder="Client name" class="eod-input"></td>
                    <td><select name="val_loan_type[]" class="eod-input">${makeOptions(loanTypes, v.loan_type||'')}</select></td>
                    <td><input type="text" name="val_security[]" value="${v.security_yom||''}" placeholder="e.g. Alto 2017" class="eod-input"></td>
                    <td><input type="number" name="val_amount[]" value="${v.amount||''}" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><input type="text" name="val_remarks[]" value="${v.remarks||''}" placeholder="Remarks" class="eod-input"></td>
                    ${delBtn}`;
            });

            populateTsTable('ts-opt-table', r.opted_out, function(o) {
                return `<td><input type="text" name="opt_client[]" value="${o.client_name||''}" placeholder="Client name" class="eod-input"></td>
                    <td><select name="opt_loan_type[]" class="eod-input">${makeOptions(loanTypes, o.loan_type||'')}</select></td>
                    <td><input type="number" name="opt_amount[]" value="${o.amount||''}" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><input type="text" name="opt_security[]" value="${o.security_yom||''}" placeholder="e.g. Honda 2019" class="eod-input"></td>
                    <td><input type="text" name="opt_reason[]" value="${o.reason||''}" placeholder="Reason" class="eod-input"></td>
                    <td><input type="date" name="opt_val_date[]" value="${o.val_date||''}" class="eod-input"></td>
                    ${delBtn}`;
            });

            window.scrollTo({top: 0, behavior: 'smooth'});
        }

        // Load a saved report into the EOD form
        function loadReportIntoForm(reportData) {
            const r = typeof reportData === 'string' ? JSON.parse(reportData) : reportData;
            const form = document.getElementById('eodForm');
            if (!form) return;

            // Switch to EOD Report page
            switchPage('eod-report');

            // Fill in the header fields
            form.querySelector('[name="report_date"]').value = r.report_date || '';
            form.querySelector('[name="sales_target"]').value = r.sales_target || '';
            form.querySelector('[name="mtd_achieved"]').value = r.mtd_achieved || '';
            form.querySelector('[name="valuations_target"]').value = r.valuations_target || '';
            form.querySelector('[name="valuations_done"]').value = r.valuations_done || '';
            form.querySelector('[name="dropped_valuations"]').value = r.dropped_valuations || '';
            form.querySelector('[name="new_business"]').value = r.new_business || '';
            form.querySelector('[name="repeat_business"]').value = r.repeat_business || '';

            // Helper: clear existing rows and populate table from data
            function populateTable(tableId, items, buildRow) {
                const tbody = document.querySelector('#' + tableId + ' tbody');
                if (!tbody) return;
                tbody.innerHTML = '';
                if (!items || items.length === 0) {
                    // Add one empty row
                    const tr = document.createElement('tr');
                    tr.innerHTML = buildRow({});
                    tbody.appendChild(tr);
                } else {
                    items.forEach(item => {
                        const tr = document.createElement('tr');
                        tr.innerHTML = buildRow(item);
                        tbody.appendChild(tr);
                    });
                }
            }

            const delBtn = `<td><button type="button" onclick="this.closest('tr').remove(); calcTotals()" style="background:none;border:none;color:var(--danger);cursor:pointer;font-size:1rem;"><i class="fas fa-trash-can"></i></button></td>`;

            // Pipeline
            populateTable('pipeline-table', r.pipeline, function(p) {
                return `<td><input type="text" name="pipeline_client[]" value="${p.client_name||''}" placeholder="Client name" class="eod-input"></td>
                    <td><input type="number" name="pipeline_amount[]" value="${p.amount||''}" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><select name="pipeline_loan_type[]" class="eod-input">${makeOptions(loanTypes, p.loan_type||'')}</select></td>
                    <td><input type="text" name="pipeline_security[]" value="${p.security_yom||''}" placeholder="e.g. BMW 2020" class="eod-input"></td>
                    <td><input type="text" name="pipeline_remarks[]" value="${p.remarks||''}" placeholder="Remarks" class="eod-input"></td>
                    <td><select name="pipeline_source[]" class="eod-input">${makeOptions(leadSources, p.source||'')}</select></td>
                    ${delBtn}`;
            });

            // Projections
            populateTable('proj-table', r.projections, function(p) {
                return `<td><input type="text" name="proj_client[]" value="${p.client_name||''}" placeholder="Client name" class="eod-input"></td>
                    <td><input type="number" name="proj_amount[]" value="${p.amount||''}" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><select name="proj_loan_type[]" class="eod-input">${makeOptions(loanTypes, p.loan_type||'')}</select></td>
                    <td><input type="text" name="proj_security[]" value="${p.security_yom||''}" placeholder="e.g. Mazda CX5" class="eod-input"></td>
                    <td><input type="text" name="proj_remarks[]" value="${p.remarks||''}" placeholder="Remarks" class="eod-input"></td>
                    <td><select name="proj_source[]" class="eod-input">${makeOptions(leadSources, p.source||'')}</select></td>
                    ${delBtn}`;
            });

            // Disbursements
            populateTable('disb-table', r.disbursements, function(d) {
                return `<td><input type="text" name="disb_client[]" value="${d.client_name||''}" placeholder="Client name" class="eod-input"></td>
                    <td><input type="number" name="disb_amount[]" value="${d.amount||''}" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><select name="disb_loan_type[]" class="eod-input">${makeOptions(loanTypes, d.loan_type||'')}</select></td>
                    <td><input type="text" name="disb_security[]" value="${d.security_yom||''}" placeholder="e.g. Toyota 2018" class="eod-input"></td>
                    <td><input type="text" name="disb_remarks[]" value="${d.remarks||''}" placeholder="Remarks" class="eod-input"></td>
                    <td><input type="date" name="disb_date[]" value="${d.disb_date||''}" class="eod-input"></td>
                    ${delBtn}`;
            });

            // Valuations
            populateTable('val-table', r.valuations, function(v) {
                return `<td><input type="date" name="val_date[]" value="${v.val_date||''}" class="eod-input"></td>
                    <td><input type="text" name="val_client[]" value="${v.client_name||''}" placeholder="Client name" class="eod-input"></td>
                    <td><select name="val_loan_type[]" class="eod-input">${makeOptions(loanTypes, v.loan_type||'')}</select></td>
                    <td><input type="text" name="val_security[]" value="${v.security_yom||''}" placeholder="e.g. Alto 2017" class="eod-input"></td>
                    <td><input type="number" name="val_amount[]" value="${v.amount||''}" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><input type="text" name="val_remarks[]" value="${v.remarks||''}" placeholder="Remarks" class="eod-input"></td>
                    ${delBtn}`;
            });

            // Opted Out
            populateTable('opt-table', r.opted_out, function(o) {
                return `<td><input type="text" name="opt_client[]" value="${o.client_name||''}" placeholder="Client name" class="eod-input"></td>
                    <td><select name="opt_loan_type[]" class="eod-input">${makeOptions(loanTypes, o.loan_type||'')}</select></td>
                    <td><input type="number" name="opt_amount[]" value="${o.amount||''}" step="0.01" min="0" placeholder="0" class="eod-input"></td>
                    <td><input type="text" name="opt_security[]" value="${o.security_yom||''}" placeholder="e.g. Honda 2019" class="eod-input"></td>
                    <td><input type="text" name="opt_reason[]" value="${o.reason||''}" placeholder="Reason" class="eod-input"></td>
                    <td><input type="date" name="opt_val_date[]" value="${o.val_date||''}" class="eod-input"></td>
                    ${delBtn}`;
            });

            // Scroll to top
            window.scrollTo({top: 0, behavior: 'smooth'});
        }

        // ===== Marketing Sheet Functions =====
        const productOptions = <?= json_encode(ONEPAY_PRODUCTS) ?>;

        function addProspectRow() {
            const tbody = document.getElementById('prospectBody');
            if (!tbody) return;
            if (tbody.rows.length >= 30) { alert('Maximum 30 rows.'); return; }
            const num = tbody.rows.length + 1;
            let optionsHtml = '<option value="">-- Select --</option>';
            for (const [k, v] of Object.entries(productOptions)) {
                optionsHtml += `<option value="${k}">${v}</option>`;
            }
            const row = tbody.insertRow();
            row.innerHTML = `
                <td class="row-num">${num}</td>
                <td><input type="text" name="prospect_name[]" placeholder="Full name" required></td>
                <td><input type="text" name="prospect_phone[]" placeholder="07..."></td>
                <td><input type="text" name="prospect_occupation[]" placeholder="e.g. Teacher"></td>
                <td><select name="prospect_product[]">${optionsHtml}</select></td>
                <td><input type="text" name="prospect_location[]" placeholder="Area/Town"></td>
                <td><input type="text" name="prospect_car_reg[]" placeholder="KXX 000X"></td>
                <td><input type="text" name="prospect_comment[]" placeholder="Notes"></td>
                <td><button type="button" class="btn-remove-row" onclick="removeProspectRow(this)" title="Remove"><i class="fas fa-trash-alt"></i></button></td>
            `;
            row.querySelector('input').focus();
        }

        function removeProspectRow(btn) {
            const tbody = document.getElementById('prospectBody');
            if (tbody.rows.length <= 1) return;
            btn.closest('tr').remove();
            // Re-number
            Array.from(tbody.rows).forEach((r, i) => { r.querySelector('.row-num').textContent = i + 1; });
        }

        function viewMarketingSheet(id) {
            document.querySelectorAll('.mkt-detail-modal').forEach(d => d.style.display = 'none');
            const el = document.getElementById('mkt-detail-' + id);
            if (el) { el.style.display = 'block'; el.scrollIntoView({behavior: 'smooth', block: 'start'}); }
        }

        function viewTeamSheet(id) {
            document.querySelectorAll('.mkt-detail-modal').forEach(d => d.style.display = 'none');
            const el = document.getElementById('team-mkt-' + id);
            if (el) { el.style.display = 'block'; el.scrollIntoView({behavior: 'smooth', block: 'start'}); }
        }

        // ===== Branch Comparison Charts =====
        <?php if ($isManager || $isAdmin): ?>
        (function() {
            const branchData = <?= json_encode($branchComparisonData) ?>;
            const monthLabels = <?= json_encode(array_values($branchMonthLabels ?? [])) ?>;
            const monthKeys = <?= json_encode(array_keys($branchMonthLabels ?? [])) ?>;
            const branchIds = Object.keys(branchData);
            const colors = ['#0a3d8c', '#d95b26', '#16a34a', '#7c3aed', '#e11d48', '#0891b2'];
            const bgColors = ['rgba(10,61,140,0.7)', 'rgba(217,91,38,0.7)', 'rgba(22,163,74,0.7)', 'rgba(124,58,237,0.7)'];

            function buildMonthlyValues(brId, field) {
                return monthKeys.map(k => {
                    const m = branchData[brId]?.monthly?.[k];
                    return m ? m[field] : 0;
                });
            }

            // Disbursements Bar Chart
            const disbCtx = document.getElementById('branchDisbursementsChart');
            if (disbCtx) {
                new Chart(disbCtx, {
                    type: 'bar',
                    data: {
                        labels: monthLabels,
                        datasets: branchIds.map((brId, i) => ({
                            label: branchData[brId].name,
                            data: buildMonthlyValues(brId, 'disbursements'),
                            backgroundColor: bgColors[i % bgColors.length],
                            borderColor: colors[i % colors.length],
                            borderWidth: 2,
                            borderRadius: 6,
                        }))
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { position: 'top' },
                            tooltip: {
                                callbacks: {
                                    label: ctx => ctx.dataset.label + ': KES ' + ctx.parsed.y.toLocaleString()
                                }
                            }
                        },
                        scales: {
                            y: {
                                beginAtZero: true,
                                ticks: {
                                    callback: v => 'KES ' + (v >= 1000000 ? (v/1000000).toFixed(1) + 'M' : v >= 1000 ? (v/1000).toFixed(0) + 'K' : v)
                                },
                                title: { display: true, text: 'Disbursements (KES)' }
                            }
                        }
                    }
                });
            }

            // MTD Trend Line Chart
            const trendCtx = document.getElementById('branchTrendChart');
            if (trendCtx) {
                new Chart(trendCtx, {
                    type: 'line',
                    data: {
                        labels: monthLabels,
                        datasets: branchIds.map((brId, i) => ({
                            label: branchData[brId].name,
                            data: buildMonthlyValues(brId, 'mtd'),
                            borderColor: colors[i % colors.length],
                            backgroundColor: bgColors[i % bgColors.length],
                            borderWidth: 3,
                            fill: false,
                            tension: 0.3,
                            pointRadius: 5,
                            pointHoverRadius: 8,
                            pointBackgroundColor: colors[i % colors.length],
                        }))
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { position: 'top' },
                            tooltip: {
                                callbacks: {
                                    label: ctx => ctx.dataset.label + ': KES ' + ctx.parsed.y.toLocaleString()
                                }
                            }
                        },
                        scales: {
                            y: {
                                beginAtZero: true,
                                ticks: {
                                    callback: v => 'KES ' + (v >= 1000000 ? (v/1000000).toFixed(1) + 'M' : v >= 1000 ? (v/1000).toFixed(0) + 'K' : v)
                                },
                                title: { display: true, text: 'MTD Achieved (KES)' }
                            }
                        }
                    }
                });
            }

            // Pipeline Bar Chart
            const pipeCtx = document.getElementById('branchPipelineChart');
            if (pipeCtx) {
                new Chart(pipeCtx, {
                    type: 'bar',
                    data: {
                        labels: monthLabels,
                        datasets: branchIds.map((brId, i) => ({
                            label: branchData[brId].name,
                            data: buildMonthlyValues(brId, 'pipeline'),
                            backgroundColor: bgColors[i % bgColors.length],
                            borderColor: colors[i % colors.length],
                            borderWidth: 2,
                            borderRadius: 6,
                        }))
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { position: 'top' },
                            tooltip: {
                                callbacks: {
                                    label: ctx => ctx.dataset.label + ': KES ' + ctx.parsed.y.toLocaleString()
                                }
                            }
                        },
                        scales: {
                            y: {
                                beginAtZero: true,
                                ticks: {
                                    callback: v => 'KES ' + (v >= 1000000 ? (v/1000000).toFixed(1) + 'M' : v >= 1000 ? (v/1000).toFixed(0) + 'K' : v)
                                },
                                title: { display: true, text: 'Pipeline (KES)' }
                            }
                        }
                    }
                });
            }
        })();
        <?php endif; ?>

        // ===== Gender Demographics Doughnut Chart =====
        <?php if ($genderStats && $genderStats['total'] > 0): ?>
        (function() {
            const ctx = document.getElementById('genderChart');
            if (ctx) {
                new Chart(ctx, {
                    type: 'doughnut',
                    data: {
                        labels: ['Male', 'Female'<?= $genderStats['other'] > 0 ? ", 'Other'" : '' ?>],
                        datasets: [{
                            data: [<?= $genderStats['male'] ?>, <?= $genderStats['female'] ?><?= $genderStats['other'] > 0 ? ', ' . $genderStats['other'] : '' ?>],
                            backgroundColor: ['#3b82f6', '#ec4899'<?= $genderStats['other'] > 0 ? ", '#6366f1'" : '' ?>],
                            borderWidth: 2,
                            borderColor: '#fff',
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: true,
                        cutout: '60%',
                        plugins: {
                            legend: { display: false },
                            tooltip: {
                                callbacks: {
                                    label: function(ctx) {
                                        const total = ctx.dataset.data.reduce((a, b) => a + b, 0);
                                        const pct = total > 0 ? Math.round(ctx.parsed / total * 100) : 0;
                                        return ctx.label + ': ' + ctx.parsed + ' (' + pct + '%)';
                                    }
                                }
                            }
                        }
                    }
                });
            }
        })();
        <?php endif; ?>

        // ===== Dark Mode Toggle =====
        function toggleDarkMode() {
            document.body.classList.toggle('dark-mode');
            const isDark = document.body.classList.contains('dark-mode');
            localStorage.setItem('darkMode', isDark ? '1' : '0');
            const icon = document.getElementById('darkModeIcon');
            if (icon) {
                icon.className = isDark ? 'fas fa-sun' : 'fas fa-moon';
            }
        }
        // Restore dark mode on load
        (function() {
            if (localStorage.getItem('darkMode') === '1') {
                document.body.classList.add('dark-mode');
                const icon = document.getElementById('darkModeIcon');
                if (icon) icon.className = 'fas fa-sun';
            }
        })();

        // ===== Notification Dropdown =====
        function toggleNotifDropdown() {
            const dd = document.getElementById('notifDropdown');
            dd.classList.toggle('show');
        }
        // Close dropdown on outside click
        document.addEventListener('click', function(e) {
            const wrapper = document.querySelector('.notif-wrapper');
            const dd = document.getElementById('notifDropdown');
            if (wrapper && dd && !wrapper.contains(e.target)) {
                dd.classList.remove('show');
            }
        });

        // ===== CSV Export =====
        function exportCSV(type) {
            const params = new URLSearchParams({ type: type });
            // Get month/year from team reports if applicable
            if (type === 'team-eod') {
                const monthSel = document.querySelector('[name="eod_month"]');
                const yearSel = document.querySelector('[name="eod_year"]');
                if (monthSel) params.append('month', monthSel.value);
                if (yearSel) params.append('year', yearSel.value);
            }
            window.location.href = 'export-csv.php?' + params.toString();
        }

        // ===== Search / Filter for tables =====
        function initTableSearch() {
            document.querySelectorAll('.table-wrap').forEach(wrap => {
                const table = wrap.querySelector('table');
                if (!table) return;
                const rows = table.querySelectorAll('tbody tr');
                if (rows.length < 5) return; // Don't add search for small tables
                
                // Check if search already added
                if (wrap.previousElementSibling && wrap.previousElementSibling.classList.contains('search-wrap')) return;
                
                const searchDiv = document.createElement('div');
                searchDiv.className = 'search-wrap';
                searchDiv.innerHTML = '<i class="fas fa-search" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--gray-400);font-size:0.8rem;"></i><input type="text" class="search-input" placeholder="Search table..." style="padding-left:32px;">';
                wrap.parentNode.insertBefore(searchDiv, wrap);
                
                const input = searchDiv.querySelector('input');
                input.addEventListener('input', function() {
                    const q = this.value.toLowerCase().trim();
                    rows.forEach(row => {
                        const text = row.textContent.toLowerCase();
                        row.style.display = q === '' || text.includes(q) ? '' : 'none';
                    });
                });
            });
        }
        // Init table search on page switch
        const origSwitchPage = switchPage;
        switchPage = function(page) {
            origSwitchPage(page);
            setTimeout(initTableSearch, 100);
        };
        // Init on load
        setTimeout(initTableSearch, 300);

        // ===== Announcement auto-navigate =====
        <?php if (isset($annMsg) || isset($annError)): ?>
        setTimeout(function() { switchPage('announcements'); }, 100);
        <?php endif; ?>

        // ===== Performance auto-navigate =====
        <?php if ($perfMsg || $perfError): ?>
        setTimeout(function() {
            <?php if (($_POST['action'] ?? '') === 'save_goal' || ($_POST['action'] ?? '') === 'delete_goal'): ?>
            switchPage('my-goals');
            <?php elseif (($_POST['action'] ?? '') === 'create_review_cycle' || ($_POST['action'] ?? '') === 'initiate_reviews'): ?>
            switchPage('review-cycles');
            <?php elseif (($_POST['action'] ?? '') === 'submit_manager_review' || ($_POST['action'] ?? '') === 'create_pip'): ?>
            switchPage('performance-reviews');
            <?php else: ?>
            switchPage('my-reviews');
            <?php endif; ?>
        }, 100);
        <?php endif; ?>

        // ===== Collections auto-navigate =====
        <?php if ($collMsg || $collError): ?>
        setTimeout(function() {
            <?php if (($_POST['action'] ?? '') === 'submit_collection_report'): ?>
            switchPage('collection-history');
            <?php elseif (($_POST['action'] ?? '') === 'create_reminder' || ($_POST['action'] ?? '') === 'update_reminder' || ($_POST['action'] ?? '') === 'delete_reminder'): ?>
            switchPage('payment-reminders');
            <?php else: ?>
            switchPage('monthly-collection');
            <?php endif; ?>
        }, 100);
        <?php endif; ?>

        // ===== Collections Activity Log (Industry-Standard) =====
        let rowIdx = 0;
        const collProducts = <?= json_encode(ONEPAY_PRODUCTS) ?>;

        const dispositions = [
            { val: 'paid',       label: 'PIF - Paid in Full',  icon: '✓', color: '#059669' },
            { val: 'partial',    label: 'PP - Partial Pay',    icon: '◐', color: '#2563eb' },
            { val: 'promised',   label: 'PTP - Promise to Pay',icon: '⏳', color: '#d97706' },
            { val: 'broken_ptp', label: 'BPT - Broken Promise',icon: '⚠', color: '#ea580c' },
            { val: 'rtp',        label: 'RTP - Refuse to Pay', icon: '✕', color: '#dc2626' },
            { val: 'na',         label: 'N/A - Not Available', icon: '?', color: '#6b7280' },
            { val: 'skip',       label: 'Skip - Absconded',   icon: '⊘', color: '#991b1b' },
            { val: 'defaulted',  label: 'DEF - Defaulted',    icon: '✕', color: '#dc2626' },
            { val: 'dispute',    label: 'DSP - Dispute',      icon: '⚖', color: '#7c3aed' },
        ];

        const payMethods = ['M-Pesa', 'Cash', 'Bank Transfer', 'Cheque', 'Standing Order', 'N/A'];
        const contactMethods = ['Phone', 'Field Visit', 'SMS', 'WhatsApp', 'Walk-in', 'Email'];

        // Mapping disposition -> backend status for compatibility
        const dispToStatus = {
            paid: 'paid', partial: 'partial', promised: 'promised',
            broken_ptp: 'defaulted', rtp: 'defaulted', na: 'pending',
            skip: 'defaulted', defaulted: 'defaulted', dispute: 'pending'
        };

        function addRow(prefill = null) {
            const tbody = document.getElementById('collectionBody');
            const noMsg = document.getElementById('no-clients-msg');
            const tableWrap = document.getElementById('collection-table-wrap');
            if (noMsg) noMsg.style.display = 'none';
            if (tableWrap) tableWrap.style.display = 'block';

            const ri = rowIdx++;
            let prodOpts = '<option value="">--</option>';
            for (const [k, v] of Object.entries(collProducts)) {
                const sel = prefill?.loanType === k ? ' selected' : '';
                prodOpts += `<option value="${k}"${sel}>${v}</option>`;
            }

            let dispOpts = '<option value="">--</option>';
            dispositions.forEach(d => {
                const sel = prefill?.disposition === d.val ? ' selected' : '';
                dispOpts += `<option value="${d.val}"${sel} style="color:${d.color}">${d.icon} ${d.label}</option>`;
            });

            let payOpts = '<option value="">--</option>';
            payMethods.forEach(m => {
                const sel = prefill?.payMethod === m ? ' selected' : '';
                payOpts += `<option value="${m}"${sel}>${m}</option>`;
            });

            let contactOpts = '<option value="">--</option>';
            contactMethods.forEach(m => {
                const sel = prefill?.contactMethod === m ? ' selected' : '';
                contactOpts += `<option value="${m}"${sel}>${m}</option>`;
            });

            const tr = document.createElement('tr');
            tr.className = 'coll-row';
            tr.setAttribute('data-ri', ri);
            tr.style.cssText = 'border-bottom:1px solid var(--gray-100); transition:background 0.15s;';
            tr.onmouseover = function() { this.style.background='#f8fafc'; };
            tr.onmouseout = function() { this.style.background=''; };

            const inputStyle = 'width:100%; padding:5px 6px; border:1px solid transparent; border-radius:5px; font-size:0.78rem; background:transparent; outline:none; transition:border-color 0.15s; font-family:inherit;';
            const inputFocus = "this.style.borderColor='var(--primary)'";
            const inputBlur = "this.style.borderColor='transparent'";
            const selectStyle = 'width:100%; padding:4px 4px; border:1px solid transparent; border-radius:5px; font-size:0.75rem; background:transparent; cursor:pointer; outline:none; font-family:inherit;';

            tr.innerHTML = `
                <td style="padding:6px 8px; color:var(--gray-400); font-weight:700; font-size:0.72rem; text-align:center; vertical-align:middle;">${ri + 1}</td>
                <td style="padding:4px 4px;">
                    <input type="text" class="r-name" value="${prefill?.name || ''}" placeholder="Client name *" style="${inputStyle} font-weight:600;" onfocus="${inputFocus}" onblur="${inputBlur}">
                </td>
                <td style="padding:4px 4px;">
                    <input type="text" class="r-account" value="${prefill?.account || ''}" placeholder="A/C No." style="${inputStyle} font-family:monospace; font-size:0.74rem;" onfocus="${inputFocus}" onblur="${inputBlur}">
                </td>
                <td style="padding:4px 4px;">
                    <select class="r-product" style="${selectStyle}">${prodOpts}</select>
                </td>
                <td style="padding:4px 4px;">
                    <input type="number" class="r-arrears" step="0.01" min="0" value="${prefill?.arrears ?? ''}" placeholder="0" oninput="recalc()" style="${inputStyle} text-align:right; font-weight:600;" onfocus="${inputFocus}" onblur="${inputBlur}">
                </td>
                <td style="padding:4px 4px;">
                    <input type="number" class="r-collected" step="0.01" min="0" value="${prefill?.collected ?? ''}" placeholder="0" oninput="recalc()" style="${inputStyle} text-align:right; font-weight:600; color:#059669;" onfocus="${inputFocus}" onblur="${inputBlur}">
                </td>
                <td style="padding:4px 4px;">
                    <select class="r-paymethod" style="${selectStyle}" onchange="recalc()">${payOpts}</select>
                </td>
                <td style="padding:4px 4px;">
                    <select class="r-contact" style="${selectStyle}">${contactOpts}</select>
                </td>
                <td style="padding:4px 4px;">
                    <select class="r-disposition" style="${selectStyle} font-weight:600;" onchange="onDispositionChange(this); recalc();">${dispOpts}</select>
                </td>
                <td style="padding:4px 4px;">
                    <input type="date" class="r-ptpdate" value="${prefill?.ptpDate || ''}" style="${inputStyle} font-size:0.72rem;" onfocus="${inputFocus}" onblur="${inputBlur}">
                </td>
                <td style="padding:4px 4px;">
                    <input type="number" class="r-ptpamt" step="0.01" min="0" value="${prefill?.ptpAmt ?? ''}" placeholder="0" style="${inputStyle} text-align:right; font-size:0.76rem;" onfocus="${inputFocus}" onblur="${inputBlur}">
                </td>
                <td style="padding:4px 4px;">
                    <input type="date" class="r-followup" value="${prefill?.followUp || ''}" style="${inputStyle} font-size:0.72rem;" onfocus="${inputFocus}" onblur="${inputBlur}">
                </td>
                <td style="padding:4px 4px;">
                    <input type="text" class="r-remarks" value="${prefill?.remarks || ''}" placeholder="Notes..." style="${inputStyle} font-size:0.74rem;" onfocus="${inputFocus}" onblur="${inputBlur}">
                </td>
                <td style="padding:4px 4px; text-align:center; vertical-align:middle;">
                    <button type="button" onclick="removeRow(this)" style="background:none; border:none; color:var(--gray-300); cursor:pointer; font-size:0.8rem; padding:2px;" onmouseover="this.style.color='#ef4444'" onmouseout="this.style.color='var(--gray-300)'" title="Remove">
                        <i class="fas fa-times"></i>
                    </button>
                </td>
            `;
            tbody.appendChild(tr);
            applyDispositionColor(tr.querySelector('.r-disposition'));
            recalc();

            if (!prefill) {
                tr.querySelector('.r-name').focus();
            }
        }

        function removeRow(btn) {
            const tr = btn.closest('tr');
            tr.style.opacity = '0';
            tr.style.transform = 'translateX(10px)';
            setTimeout(() => {
                tr.remove();
                reindexRows();
                recalc();
                if (document.querySelectorAll('.coll-row').length === 0) {
                    const noMsg = document.getElementById('no-clients-msg');
                    if (noMsg) noMsg.style.display = 'block';
                    const tableWrap = document.getElementById('collection-table-wrap');
                    if (tableWrap) tableWrap.style.display = 'none';
                }
            }, 150);
        }

        function reindexRows() {
            document.querySelectorAll('.coll-row').forEach((tr, i) => {
                tr.setAttribute('data-ri', i);
                tr.querySelector('td').textContent = i + 1;
            });
            rowIdx = document.querySelectorAll('.coll-row').length;
        }

        function onDispositionChange(sel) {
            const tr = sel.closest('tr');
            const val = sel.value;
            // Show/hide PTP fields based on disposition
            const ptpDate = tr.querySelector('.r-ptpdate');
            const ptpAmt = tr.querySelector('.r-ptpamt');
            if (val === 'promised') {
                ptpDate.style.background = '#fffbeb';
                ptpAmt.style.background = '#fffbeb';
                ptpDate.focus();
            } else {
                ptpDate.style.background = 'transparent';
                ptpAmt.style.background = 'transparent';
            }
            applyDispositionColor(sel);
        }

        function applyDispositionColor(sel) {
            const d = dispositions.find(x => x.val === sel.value);
            sel.style.color = d ? d.color : '';
        }

        function recalc() {
            const rows = document.querySelectorAll('.coll-row');
            let totalDue = 0, totalCollected = 0;
            let paid = 0, promised = 0, defaulted = 0;

            rows.forEach(tr => {
                const arrears = parseFloat(tr.querySelector('.r-arrears')?.value || 0);
                const collected = parseFloat(tr.querySelector('.r-collected')?.value || 0);
                const disp = tr.querySelector('.r-disposition')?.value || '';
                totalDue += arrears;
                totalCollected += collected;

                const st = dispToStatus[disp] || 'pending';
                if (st === 'paid') paid++;
                else if (st === 'promised' || disp === 'promised') promised++;
                else if (st === 'defaulted') defaulted++;
            });

            const balance = totalDue - totalCollected;
            const rate = totalDue > 0 ? ((totalCollected / totalDue) * 100) : 0;
            const fmt = n => n.toLocaleString('en-KE', { maximumFractionDigits: 0 });

            const el = id => document.getElementById(id);
            if (el('live-total-due')) el('live-total-due').textContent = fmt(totalDue);
            if (el('live-total-collected')) el('live-total-collected').textContent = fmt(totalCollected);
            if (el('live-total-overdue')) el('live-total-overdue').textContent = fmt(balance > 0 ? balance : 0);
            if (el('live-rate')) {
                el('live-rate').textContent = rate.toFixed(1) + '%';
                el('live-rate').style.color = rate >= 80 ? '#34d399' : (rate >= 50 ? '#fbbf24' : '#fb923c');
            }
            if (el('live-clients-total')) el('live-clients-total').textContent = rows.length;
            if (el('live-clients-paid')) el('live-clients-paid').textContent = paid;
            if (el('live-clients-promised')) el('live-clients-promised').textContent = promised;
            if (el('live-clients-defaulted')) el('live-clients-defaulted').textContent = defaulted;

            if (el('foot-arrears')) el('foot-arrears').textContent = fmt(totalDue);
            if (el('foot-collected')) el('foot-collected').textContent = fmt(totalCollected);

            // Hidden fields for form submit
            if (el('calc_total_due')) el('calc_total_due').value = totalDue;
            if (el('calc_total_collected')) el('calc_total_collected').value = totalCollected;
            if (el('calc_total_overdue')) el('calc_total_overdue').value = (balance > 0 ? balance : 0);
            if (el('calc_clients_contacted')) el('calc_clients_contacted').value = rows.length;
            if (el('calc_clients_paid')) el('calc_clients_paid').value = paid;
            if (el('calc_clients_promised')) el('calc_clients_promised').value = promised;
            if (el('calc_clients_defaulted')) el('calc_clients_defaulted').value = defaulted;

            if (el('client-count-badge')) el('client-count-badge').textContent = rows.length;
            if (el('submit-client-count')) el('submit-client-count').textContent = rows.length + ' client' + (rows.length !== 1 ? 's' : '');
        }

        function prepareCollectionSubmit() {
            const rows = document.querySelectorAll('.coll-row');
            if (rows.length === 0) {
                alert('Please log at least one client interaction before submitting.');
                return false;
            }
            let valid = true;
            rows.forEach(tr => {
                const nameInp = tr.querySelector('.r-name');
                if (!nameInp.value.trim()) {
                    nameInp.style.borderColor = '#ef4444';
                    nameInp.focus();
                    valid = false;
                }
            });
            if (!valid) { alert('Please fill in all client names.'); return false; }

            // Build hidden fields for backend
            const form = document.getElementById('collectionForm');
            form.querySelectorAll('.dynamic-entry').forEach(e => e.remove());

            let idx = 0;
            rows.forEach(tr => {
                const addH = (name, val) => {
                    const inp = document.createElement('input');
                    inp.type = 'hidden'; inp.name = name; inp.value = val;
                    inp.className = 'dynamic-entry';
                    form.appendChild(inp);
                };
                const name = tr.querySelector('.r-name').value.trim();
                const account = tr.querySelector('.r-account').value.trim();
                const product = tr.querySelector('.r-product').value;
                const arrears = tr.querySelector('.r-arrears').value || '0';
                const collected = tr.querySelector('.r-collected').value || '0';
                const payMethod = tr.querySelector('.r-paymethod').value;
                const contact = tr.querySelector('.r-contact').value;
                const disp = tr.querySelector('.r-disposition').value;
                const ptpDate = tr.querySelector('.r-ptpdate').value;
                const ptpAmt = tr.querySelector('.r-ptpamt').value || '';
                const followUp = tr.querySelector('.r-followup').value;
                const remarks = tr.querySelector('.r-remarks').value.trim();
                const status = dispToStatus[disp] || 'pending';

                // Build combined remarks with metadata
                let fullRemarks = '';
                if (contact) fullRemarks += '[' + contact + '] ';
                if (payMethod && payMethod !== 'N/A') fullRemarks += 'via ' + payMethod + '. ';
                const dispLabel = dispositions.find(d => d.val === disp)?.label || disp;
                if (disp) fullRemarks += dispLabel + '. ';
                if (disp === 'promised' && ptpDate) fullRemarks += 'PTP: ' + ptpDate + (ptpAmt ? ' KES ' + parseFloat(ptpAmt).toLocaleString() : '') + '. ';
                if (remarks) fullRemarks += remarks;

                addH('entry_client_' + idx, name);
                addH('entry_account_' + idx, account);
                addH('entry_loan_type_' + idx, product);
                addH('entry_amount_due_' + idx, arrears);
                addH('entry_amount_collected_' + idx, collected);
                addH('entry_due_date_' + idx, ptpDate || '');
                addH('entry_follow_up_' + idx, followUp);
                addH('entry_status_' + idx, status);
                addH('entry_remarks_' + idx, fullRemarks.trim());
                idx++;
            });
            document.getElementById('coll_entry_count').value = idx;
            recalc();
            return true;
        }

        function importExcelFile(input) {
            const file = input.files[0];
            if (!file) return;

            const reader = new FileReader();
            reader.onload = function(e) {
                try {
                    const data = new Uint8Array(e.target.result);
                    const workbook = XLSX.read(data, { type: 'array' });
                    const sheet = workbook.Sheets[workbook.SheetNames[0]];
                    const rows = XLSX.utils.sheet_to_json(sheet, { defval: '' });

                    if (rows.length === 0) {
                        alert('The file appears to be empty. Please check and try again.');
                        return;
                    }

                    // Clear existing rows
                    document.getElementById('collectionBody').innerHTML = '';
                    rowIdx = 0;

                    // Column mapping: flexible header matching
                    const findCol = (row, patterns) => {
                        for (const key of Object.keys(row)) {
                            const k = key.toLowerCase().replace(/[^a-z0-9]/g, '');
                            for (const p of patterns) {
                                if (k.includes(p)) return row[key];
                            }
                        }
                        return '';
                    };

                    // Product name -> key mapping
                    const prodMap = {};
                    for (const [k, v] of Object.entries(collProducts)) {
                        prodMap[v.toLowerCase().replace(/[^a-z0-9]/g, '')] = k;
                        prodMap[k] = k;
                    }
                    const matchProduct = val => {
                        if (!val) return '';
                        const clean = String(val).toLowerCase().replace(/[^a-z0-9]/g, '');
                        for (const [k, v] of Object.entries(prodMap)) {
                            if (clean.includes(k) || k.includes(clean)) return v;
                        }
                        return '';
                    };

                    // Disposition matching
                    const matchDisp = val => {
                        if (!val) return '';
                        const v = String(val).toLowerCase();
                        if (v.includes('paid') && v.includes('full') || v === 'pif') return 'paid';
                        if (v.includes('partial') || v === 'pp') return 'partial';
                        if (v.includes('promise') || v === 'ptp') return 'promised';
                        if (v.includes('broken') || v === 'bpt') return 'broken_ptp';
                        if (v.includes('refuse') || v === 'rtp') return 'rtp';
                        if (v.includes('not') && v.includes('avail') || v === 'na') return 'na';
                        if (v.includes('skip') || v.includes('abscond')) return 'skip';
                        if (v.includes('default') || v === 'def') return 'defaulted';
                        if (v.includes('disput') || v === 'dsp') return 'dispute';
                        return '';
                    };

                    let imported = 0;
                    rows.forEach(row => {
                        const name = String(findCol(row, ['clientname', 'client', 'name', 'borrower', 'customer']) || '').trim();
                        if (!name) return; // skip blank rows

                        const account = String(findCol(row, ['account', 'loanac', 'acno', 'accno', 'loannumber', 'loanno']) || '').trim();
                        const productRaw = String(findCol(row, ['product', 'loantype', 'type', 'facility']) || '').trim();
                        const arrears = parseFloat(String(findCol(row, ['arrears', 'amountdue', 'due', 'outstanding', 'balance', 'totaldue', 'amount'])).replace(/[^0-9.-]/g, '')) || 0;
                        const collected = parseFloat(String(findCol(row, ['collected', 'paid', 'payment', 'amountpaid', 'receipt', 'received'])).replace(/[^0-9.-]/g, '')) || 0;
                        const dispRaw = String(findCol(row, ['disposition', 'status', 'outcome', 'result']) || '').trim();
                        const payMethod = String(findCol(row, ['paymethod', 'paymentmethod', 'modeofpay', 'mode', 'channel']) || '').trim();
                        const contact = String(findCol(row, ['contact', 'contactmethod', 'reachmethod', 'howcontacted', 'medium']) || '').trim();
                        const ptpDate = String(findCol(row, ['ptpdate', 'promisedate', 'promiseddate']) || '').trim();
                        const ptpAmt = parseFloat(String(findCol(row, ['ptpamount', 'ptpamt', 'promiseamount', 'promisedamt'])).replace(/[^0-9.-]/g, '')) || '';
                        const followUp = String(findCol(row, ['followup', 'followupdate', 'nextaction', 'nextdate']) || '').trim();
                        const remarks = String(findCol(row, ['remarks', 'notes', 'comment', 'action', 'actiontaken']) || '').trim();

                        addRow({
                            name, account,
                            loanType: matchProduct(productRaw),
                            arrears: arrears || '',
                            collected: collected || '',
                            disposition: matchDisp(dispRaw),
                            payMethod: payMethods.includes(payMethod) ? payMethod : '',
                            contactMethod: contactMethods.includes(contact) ? contact : '',
                            ptpDate, ptpAmt, followUp, remarks
                        });
                        imported++;
                    });

                    if (imported === 0) {
                        alert('No valid client rows found. Make sure your file has a "Client Name" or "Name" column.');
                        document.getElementById('collection-table-wrap').style.display = 'none';
                        document.getElementById('no-clients-msg').style.display = 'block';
                    } else {
                        alert(imported + ' client' + (imported !== 1 ? 's' : '') + ' imported successfully.');
                    }
                } catch (err) {
                    console.error('Import error:', err);
                    alert('Failed to read file. Supported formats: .xlsx, .xls, .csv');
                }
            };
            reader.readAsArrayBuffer(file);
            input.value = ''; // reset so same file can be re-imported
        }

        // Initialize on load
        document.addEventListener('DOMContentLoaded', function() {
            <?php if (!empty($existingEntries)): ?>
            const existing = <?= json_encode(array_values(array_map(function($e) {
                return [
                    'name' => $e['client_name'],
                    'account' => $e['loan_account'] ?? '',
                    'loanType' => $e['loan_type'] ?? '',
                    'status' => $e['status'] ?? 'pending',
                    'followUp' => $e['follow_up_date'] ?? '',
                    'remarks' => $e['remarks'] ?? '',
                    'arrears' => floatval($e['amount_due'] ?? 0),
                    'collected' => floatval($e['amount_collected'] ?? 0),
                ];
            }, $existingEntries))) ?>;
            // Map backend status to disposition
            const statusToDisp = { paid:'paid', partial:'partial', promised:'promised', defaulted:'defaulted', pending:'' };
            existing.forEach(e => {
                addRow({
                    name: e.name, account: e.account, loanType: e.loanType,
                    arrears: e.arrears, collected: e.collected,
                    disposition: statusToDisp[e.status] || '',
                    followUp: e.followUp, remarks: e.remarks
                });
            });
            <?php else: ?>
            // Show empty state, hide table
            document.getElementById('collection-table-wrap').style.display = 'none';
            <?php endif; ?>
            recalc();
        });

        // View collection report detail in modal
        function viewCollectionReport(reportId) {
            // Use the EOD modal for collection report details
            const overlay = document.getElementById('eodModalOverlay');
            const title = document.getElementById('eodModalTitle');
            const body = document.getElementById('eodModalBody');
            if (!overlay || !title || !body) return;

            title.textContent = 'Loading...';
            body.innerHTML = '<div style="text-align:center; padding:2rem;"><i class="fas fa-spinner fa-spin fa-2x" style="color:var(--primary);"></i></div>';
            overlay.style.display = 'flex';

            // Fetch report details via AJAX
            fetch('dashboard.php?view_collection=' + encodeURIComponent(reportId), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(r => r.json())
            .then(data => {
                if (data.error) {
                    title.textContent = 'Error';
                    body.innerHTML = '<p style="color:var(--danger);">' + data.error + '</p>';
                    return;
                }
                const r = data.report;
                const entries = data.entries || [];
                const fmt = n => 'KES ' + parseFloat(n || 0).toLocaleString('en-KE', {minimumFractionDigits: 2});
                const rate = parseFloat(r.collection_rate || 0);
                const rateColor = rate >= 80 ? 'var(--success)' : (rate >= 50 ? 'var(--warning)' : 'var(--danger)');

                title.textContent = '💰 Collection Report — ' + new Date(r.report_date).toLocaleDateString('en-GB', {day:'numeric',month:'short',year:'numeric'});

                let html = `
                <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(140px,1fr)); gap:12px; margin-bottom:1.5rem;">
                    <div style="background:var(--gray-50); padding:12px; border-radius:8px; text-align:center;">
                        <div style="font-size:0.72rem; color:var(--gray-500); margin-bottom:4px;">Total Due</div>
                        <div style="font-weight:700; font-size:0.95rem;">${fmt(r.total_due)}</div>
                    </div>
                    <div style="background:var(--gray-50); padding:12px; border-radius:8px; text-align:center;">
                        <div style="font-size:0.72rem; color:var(--gray-500); margin-bottom:4px;">Collected</div>
                        <div style="font-weight:700; font-size:0.95rem; color:var(--success);">${fmt(r.total_collected)}</div>
                    </div>
                    <div style="background:var(--gray-50); padding:12px; border-radius:8px; text-align:center;">
                        <div style="font-size:0.72rem; color:var(--gray-500); margin-bottom:4px;">Overdue</div>
                        <div style="font-weight:700; font-size:0.95rem; color:var(--danger);">${fmt(r.total_overdue)}</div>
                    </div>
                    <div style="background:var(--gray-50); padding:12px; border-radius:8px; text-align:center;">
                        <div style="font-size:0.72rem; color:var(--gray-500); margin-bottom:4px;">Rate</div>
                        <div style="font-weight:700; font-size:0.95rem; color:${rateColor};">${rate.toFixed(1)}%</div>
                    </div>
                </div>
                <div style="display:grid; grid-template-columns:repeat(4,1fr); gap:8px; margin-bottom:1.5rem; text-align:center;">
                    <div><span style="font-size:0.72rem; color:var(--gray-500);">Contacted</span><br><strong>${r.clients_contacted || 0}</strong></div>
                    <div><span style="font-size:0.72rem; color:var(--gray-500);">Paid</span><br><strong style="color:var(--success);">${r.clients_paid || 0}</strong></div>
                    <div><span style="font-size:0.72rem; color:var(--gray-500);">Promised</span><br><strong style="color:var(--warning);">${r.clients_promised || 0}</strong></div>
                    <div><span style="font-size:0.72rem; color:var(--gray-500);">Defaulted</span><br><strong style="color:var(--danger);">${r.clients_defaulted || 0}</strong></div>
                </div>`;

                if (entries.length > 0) {
                    const statusColors = {paid:'var(--success)',partial:'var(--info)',promised:'var(--warning)',defaulted:'var(--danger)',pending:'var(--gray-500)'};
                    html += '<h4 style="font-size:0.85rem; font-weight:700; color:var(--primary); margin-bottom:0.5rem;">Client Details</h4>';
                    html += '<div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;font-size:0.78rem;">';
                    html += '<thead><tr style="background:var(--primary); color:white;"><th style="padding:6px 8px;">Client</th><th>Loan A/C</th><th>Due</th><th>Collected</th><th>Status</th><th>Remarks</th></tr></thead><tbody>';
                    entries.forEach(e => {
                        const sc = statusColors[e.status] || 'var(--gray-500)';
                        html += `<tr>
                            <td style="padding:5px 8px; border-bottom:1px solid var(--gray-100); font-weight:600;">${e.client_name || ''}</td>
                            <td style="padding:5px 8px; border-bottom:1px solid var(--gray-100);">${e.loan_account || ''}</td>
                            <td style="padding:5px 8px; border-bottom:1px solid var(--gray-100);">${fmt(e.amount_due)}</td>
                            <td style="padding:5px 8px; border-bottom:1px solid var(--gray-100); color:var(--success); font-weight:600;">${fmt(e.amount_collected)}</td>
                            <td style="padding:5px 8px; border-bottom:1px solid var(--gray-100);"><span style="color:${sc}; font-weight:600;">${(e.status||'').toUpperCase()}</span></td>
                            <td style="padding:5px 8px; border-bottom:1px solid var(--gray-100); font-size:0.72rem;">${e.remarks || ''}</td>
                        </tr>`;
                    });
                    html += '</tbody></table></div>';
                }

                if (r.notes) {
                    html += `<div style="margin-top:1rem; background:var(--gray-50); padding:10px; border-radius:8px; font-size:0.82rem;"><strong>Notes:</strong> ${r.notes}</div>`;
                }

                body.innerHTML = html;
            })
            .catch(err => {
                title.textContent = 'Error';
                body.innerHTML = '<p style="color:var(--danger);">Failed to load report details.</p>';
            });
        }

        // Reminder update modal
        function openReminderUpdate(remId, clientName) {
            const html = `
            <div style="position:fixed; top:0; left:0; right:0; bottom:0; background:rgba(0,0,0,0.5); display:flex; align-items:center; justify-content:center; z-index:9999;" id="reminderModal" onclick="if(event.target===this) this.remove();">
                <div style="background:white; border-radius:12px; padding:24px; width:95%; max-width:450px; box-shadow:0 20px 60px rgba(0,0,0,0.3);">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                        <h3 style="font-size:1rem; color:var(--primary);">Update — ${clientName}</h3>
                        <button onclick="document.getElementById('reminderModal').remove()" style="background:none; border:none; font-size:1.2rem; cursor:pointer; color:var(--gray-500);">&times;</button>
                    </div>
                    <form method="POST" action="">
                        <input type="hidden" name="action" value="update_reminder">
                        <input type="hidden" name="reminder_id" value="${remId}">
                        ${document.querySelector('input[name="csrf_token"]') ? '<input type="hidden" name="csrf_token" value="' + document.querySelector('input[name="csrf_token"]').value + '">' : ''}
                        <div style="margin-bottom:12px;">
                            <label style="display:block; font-size:0.82rem; font-weight:600; margin-bottom:4px;">Status</label>
                            <select name="rem_status" style="width:100%; padding:8px; border:1px solid var(--gray-200); border-radius:8px;">
                                <option value="upcoming">Upcoming</option>
                                <option value="sent">Reminder Sent</option>
                                <option value="acknowledged">Acknowledged</option>
                                <option value="overdue">Overdue</option>
                                <option value="cleared">Cleared / Paid</option>
                            </select>
                        </div>
                        <div style="margin-bottom:12px;">
                            <label style="display:block; font-size:0.82rem; font-weight:600; margin-bottom:4px;">Contact Date</label>
                            <input type="date" name="rem_contact_date" value="${new Date().toISOString().split('T')[0]}" style="width:100%; padding:8px; border:1px solid var(--gray-200); border-radius:8px;">
                        </div>
                        <div style="margin-bottom:12px;">
                            <label style="display:block; font-size:0.82rem; font-weight:600; margin-bottom:4px;">Outcome</label>
                            <select name="rem_contact_outcome" style="width:100%; padding:8px; border:1px solid var(--gray-200); border-radius:8px;">
                                <option value="Called - Promised to pay">Called - Promised to pay</option>
                                <option value="Called - No answer">Called - No answer</option>
                                <option value="Called - Payment confirmed">Called - Payment confirmed</option>
                                <option value="Called - Requested extension">Called - Requested extension</option>
                                <option value="SMS sent">SMS sent</option>
                                <option value="Visited office">Visited office</option>
                                <option value="Unreachable">Unreachable</option>
                            </select>
                        </div>
                        <div style="margin-bottom:12px;">
                            <label style="display:block; font-size:0.82rem; font-weight:600; margin-bottom:4px;">Notes</label>
                            <textarea name="rem_update_notes" rows="2" style="width:100%; padding:8px; border:1px solid var(--gray-200); border-radius:8px; font-family:inherit;" placeholder="Additional notes..."></textarea>
                        </div>
                        <button type="submit" class="btn-submit" style="width:100%;"><i class="fas fa-save"></i> Update Reminder</button>
                    </form>
                </div>
            </div>`;
            document.body.insertAdjacentHTML('beforeend', html);
        }

        // Collection Trend Chart
        <?php if ($showCollections && $hasCollectionData): ?>
        (function() {
            const ctx = document.getElementById('collectionTrendChart');
            if (!ctx) return;
            const trend = <?= json_encode($collectionTrend) ?>;
            new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: trend.map(t => t.label),
                    datasets: [
                        {
                            label: 'Collected (KES)',
                            data: trend.map(t => t.collected),
                            backgroundColor: 'rgba(16, 185, 129, 0.7)',
                            borderColor: '#10b981',
                            borderWidth: 1,
                            borderRadius: 4,
                            order: 2,
                        },
                        {
                            label: 'Due (KES)',
                            data: trend.map(t => t.due),
                            backgroundColor: 'rgba(59, 130, 246, 0.2)',
                            borderColor: '#3b82f6',
                            borderWidth: 1,
                            borderRadius: 4,
                            order: 3,
                        },
                        {
                            label: 'Collection Rate (%)',
                            data: trend.map(t => t.rate),
                            type: 'line',
                            borderColor: '#d95b26',
                            backgroundColor: 'rgba(217, 91, 38, 0.1)',
                            pointBackgroundColor: '#d95b26',
                            pointRadius: 3,
                            borderWidth: 2,
                            yAxisID: 'y1',
                            order: 1,
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: { position: 'top', labels: { usePointStyle: true, padding: 8, boxWidth: 8, font: { size: 10 } } },
                        tooltip: {
                            callbacks: {
                                label: function(ctx) {
                                    if (ctx.dataset.yAxisID === 'y1') return ctx.dataset.label + ': ' + ctx.parsed.y.toFixed(1) + '%';
                                    return ctx.dataset.label + ': KES ' + ctx.parsed.y.toLocaleString();
                                }
                            }
                        }
                    },
                    scales: {
                        y: { beginAtZero: true, ticks: { font: { size: 10 }, callback: v => 'KES ' + (v >= 1e6 ? (v/1e6).toFixed(1) + 'M' : (v >= 1e3 ? (v/1e3).toFixed(0) + 'K' : v)) }, grid: { color: 'rgba(0,0,0,0.05)' } },
                        y1: { position: 'right', beginAtZero: true, max: 100, ticks: { font: { size: 10 }, callback: v => v + '%' }, grid: { display: false } },
                        x: { grid: { display: false }, ticks: { font: { size: 10 } } }
                    }
                }
            });
        })();
        <?php endif; ?>

        // ===== Real-time notification polling =====
        (function() {
            let lastCount = <?= $notifCount ?>;
            setInterval(function() {
                fetch('dashboard.php?poll_notifications=1', {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                })
                .then(r => r.json())
                .then(data => {
                    if (data.count !== undefined && data.count !== lastCount) {
                        const badge = document.querySelector('.notif-badge');
                        if (data.count > 0) {
                            if (badge) {
                                badge.textContent = data.count > 9 ? '9+' : data.count;
                            } else {
                                const btn = document.querySelector('.notif-btn');
                                if (btn) {
                                    const b = document.createElement('span');
                                    b.className = 'notif-badge';
                                    b.textContent = data.count > 9 ? '9+' : data.count;
                                    btn.appendChild(b);
                                }
                            }
                        } else if (badge) {
                            badge.remove();
                        }
                        lastCount = data.count;
                    }
                })
                .catch(() => {});
            }, 60000); // Poll every 60 seconds
        })();

        // ===== Tracking / Technician JS =====
        <?php if ($showTracking): ?>

        // Auto-navigate for technicians
        <?php if ($isTechnician): ?>
        (function() {
            const urlParams = new URLSearchParams(window.location.search);
            if (!urlParams.has('page')) {
                // Don't override if a page is specified
                const links = document.querySelectorAll('.sidebar-nav a[data-page]');
                let hasTrackingPage = false;
                links.forEach(l => {
                    if (['new-installation','tech-eod','my-installations','my-tech-eods','installation-overview'].includes(l.dataset.page)) {
                        hasTrackingPage = true;
                    }
                });
            }
        })();
        <?php endif; ?>

        // Add tech job entry to EOD form
        let techJobCount = 0;
        function addTechJobEntry() {
            // Hide the empty state placeholder
            const emptyEl = document.getElementById('tech-jobs-empty');
            if (emptyEl) emptyEl.style.display = 'none';

            const i = techJobCount;
            const html = `
            <div class="tech-job-entry" id="tech_job_${i}" style="border:1.5px solid var(--gray-200); border-radius:14px; padding:0; margin-bottom:14px; background:white; overflow:hidden; box-shadow:0 1px 4px rgba(0,0,0,0.04); transition:box-shadow 0.2s ease;" onmouseenter="this.style.boxShadow='0 4px 16px rgba(0,0,0,0.08)'" onmouseleave="this.style.boxShadow='0 1px 4px rgba(0,0,0,0.04)'">
                <div style="display:flex; justify-content:space-between; align-items:center; padding:12px 18px; background:linear-gradient(135deg,#fef3c7,#fde68a); border-bottom:1px solid #fcd34d;">
                    <div style="display:flex; align-items:center; gap:8px;">
                        <div style="width:28px; height:28px; border-radius:7px; background:#f59e0b; display:flex; align-items:center; justify-content:center;">
                            <i class="fas fa-car" style="color:white; font-size:0.7rem;"></i>
                        </div>
                        <strong style="font-size:0.85rem; color:#92400e;">Job #${i + 1}</strong>
                    </div>
                    <button type="button" onclick="document.getElementById('tech_job_${i}').remove(); updateTechJobCount(); if(!document.querySelector('.tech-job-entry') && document.getElementById('tech-jobs-empty')) document.getElementById('tech-jobs-empty').style.display='';" style="display:inline-flex; align-items:center; gap:5px; background:#fef2f2; border:1px solid #fecaca; color:#dc2626; padding:5px 12px; border-radius:8px; cursor:pointer; font-size:0.72rem; font-weight:600; font-family:inherit; transition:all 0.15s ease;" onmouseenter="this.style.background='#fee2e2'" onmouseleave="this.style.background='#fef2f2'">
                        <i class="fas fa-trash-can"></i> Remove
                    </button>
                </div>
                <div style="padding:16px 18px;">
                    <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:12px;">
                        <div>
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-tag" style="color:#f59e0b; margin-right:3px;"></i> Job Type
                            </label>
                            <select name="job_type_${i}" class="form-control" style="border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem;">
                                <option value="installation">Installation</option>
                                <option value="removal">Removal</option>
                                <option value="repair">Repair</option>
                                <option value="inspection">Inspection</option>
                            </select>
                        </div>
                        <div>
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-hashtag" style="color:#3b82f6; margin-right:3px;"></i> Veh. Reg No
                            </label>
                            <input type="text" name="job_reg_${i}" class="form-control" style="text-transform:uppercase; border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem; font-weight:600;" placeholder="KBY 008K">
                        </div>
                        <div>
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-car-side" style="color:#06b6d4; margin-right:3px;"></i> Vehicle Make
                            </label>
                            <input type="text" name="job_make_${i}" class="form-control" style="border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem;" placeholder="Toyota" list="makeList">
                        </div>
                        <div>
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-car" style="color:#06b6d4; margin-right:3px;"></i> Vehicle Model
                            </label>
                            <input type="text" name="job_model_${i}" class="form-control" style="border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem;" placeholder="Prado">
                        </div>
                        <div>
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-user" style="color:#8b5cf6; margin-right:3px;"></i> Client Name
                            </label>
                            <input type="text" name="job_client_${i}" class="form-control" style="border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem;" placeholder="Client name">
                        </div>
                        <div>
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-phone" style="color:#10b981; margin-right:3px;"></i> Contact
                            </label>
                            <input type="text" name="job_contact_${i}" class="form-control" style="border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem;" placeholder="Phone">
                        </div>
                        <div>
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-satellite-dish" style="color:#ef4444; margin-right:3px;"></i> Tracker Type
                            </label>
                            <select name="job_tracker_type_${i}" class="form-control" style="border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem;">
                                <option value="Wired">Wired</option>
                                <option value="Magnetic">Magnetic</option>
                                <option value="Advanced">Advanced</option>
                            </select>
                        </div>
                        <div>
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-barcode" style="color:#6366f1; margin-right:3px;"></i> IMEI
                            </label>
                            <input type="text" name="job_imei_${i}" class="form-control" style="border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem;" placeholder="Tracker IMEI">
                        </div>
                        <div>
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-map-pin" style="color:#ec4899; margin-right:3px;"></i> Tracker Location
                            </label>
                            <input type="text" name="job_tl_${i}" class="form-control" style="border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem;" placeholder="TL 5" list="tlList">
                        </div>
                        <div>
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-lock" style="color:#10b981; margin-right:3px;"></i> Immobilizer
                            </label>
                            <select name="job_immobilizer_${i}" class="form-control" style="border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem;">
                                <option value="No">No</option>
                                <option value="Yes">Yes</option>
                            </select>
                        </div>
                        <div>
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-location-dot" style="color:#3b82f6; margin-right:3px;"></i> Location / Site
                            </label>
                            <input type="text" name="job_site_${i}" class="form-control" style="border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem;" placeholder="Adlife plaza">
                        </div>
                        <div>
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-circle-check" style="color:#10b981; margin-right:3px;"></i> Status
                            </label>
                            <select name="job_status_${i}" class="form-control" style="border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem;">
                                <option value="completed">Completed</option>
                                <option value="pending">Pending</option>
                                <option value="cancelled">Cancelled</option>
                            </select>
                        </div>
                        <div style="grid-column:1/-1;">
                            <label style="display:block; font-size:0.68rem; font-weight:600; color:var(--gray-500); text-transform:uppercase; letter-spacing:0.3px; margin-bottom:4px;">
                                <i class="fas fa-pen-fancy" style="color:#6366f1; margin-right:3px;"></i> Remarks
                            </label>
                            <input type="text" name="job_remarks_${i}" class="form-control" style="border-radius:8px; border:1.5px solid var(--gray-200); padding:8px 10px; font-size:0.8rem;" placeholder="Any remarks...">
                        </div>
                    </div>
                </div>
            </div>`;
            document.getElementById('tech-job-entries').insertAdjacentHTML('beforeend', html);
            techJobCount++;
            updateTechJobCount();
        }

        function updateTechJobCount() {
            const entries = document.querySelectorAll('.tech-job-entry');
            document.getElementById('teod_entry_count').value = entries.length;
            // Renumber
            entries.forEach((el, idx) => {
                el.querySelector('strong').textContent = 'Job #' + (idx + 1);
            });
        }

        // View tech EOD report detail (AJAX modal)
        function viewTechEod(reportId) {
            const overlay = document.getElementById('eodModalOverlay');
            const title = document.getElementById('eodModalTitle');
            const body = document.getElementById('eodModalBody');
            title.textContent = '🔧 Tech EOD Report';
            body.innerHTML = '<div style="text-align:center;padding:30px;"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
            overlay.style.display = 'flex';

            fetch('dashboard.php?ajax=view_tech_eod&id=' + reportId)
                .then(r => r.json())
                .then(data => {
                    if (data.error) { body.innerHTML = '<p style="color:var(--danger);">' + data.error + '</p>'; return; }
                    const r = data.report;
                    const entries = data.entries || [];
                    let h = '<div style="font-size:0.85rem;">';
                    h += '<div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:16px;">';
                    h += '<div><strong>Date:</strong> ' + r.report_date + '</div>';
                    h += '<div><strong>Technician:</strong> ' + (r.staff_name || '') + '</div>';
                    h += '</div>';
                    h += '<h4 style="font-size:0.85rem; border-bottom:2px solid var(--primary); padding-bottom:4px;">📊 Summary</h4>';
                    h += '<div style="display:grid; grid-template-columns:repeat(auto-fill,minmax(130px,1fr)); gap:8px; margin:10px 0 16px;">';
                    const stats = [
                        ['Installations', r.installations_done, '#3b82f6'],
                        ['Removals', r.removals_done, '#ef4444'],
                        ['Repairs', r.repairs_done, '#f59e0b'],
                        ['Inspections', r.inspections_done, '#8b5cf6'],
                        ['Immobilizers', r.immobilizers_installed, '#10b981'],
                        ['Vehicles Checked', r.vehicles_checked, '#6366f1'],
                        ['Mileage', r.mileage_covered + ' km', '#0ea5e9'],
                    ];
                    stats.forEach(s => {
                        if (s[1] && s[1] != '0' && s[1] != '0 km') {
                            h += '<div style="padding:8px; border-radius:6px; background:' + s[2] + '10; text-align:center;"><div style="font-size:1.1rem; font-weight:700; color:' + s[2] + ';">' + s[1] + '</div><div style="font-size:0.68rem; color:var(--gray-600);">' + s[0] + '</div></div>';
                        }
                    });
                    h += '</div>';
                    if (entries.length > 0) {
                        h += '<h4 style="font-size:0.85rem; border-bottom:2px solid var(--primary); padding-bottom:4px;">🚗 Jobs</h4>';
                        h += '<table style="width:100%; font-size:0.75rem; border-collapse:collapse; margin-top:8px;">';
                        h += '<thead><tr style="background:var(--gray-50);"><th style="padding:5px; border:1px solid var(--gray-200);">Type</th><th style="padding:5px; border:1px solid var(--gray-200);">Vehicle</th><th style="padding:5px; border:1px solid var(--gray-200);">Client</th><th style="padding:5px; border:1px solid var(--gray-200);">Tracker</th><th style="padding:5px; border:1px solid var(--gray-200);">Status</th></tr></thead><tbody>';
                        entries.forEach(e => {
                            h += '<tr><td style="padding:4px; border:1px solid var(--gray-200); text-transform:capitalize;">' + e.entry_type + '</td>';
                            h += '<td style="padding:4px; border:1px solid var(--gray-200);">' + (e.veh_reg_no || '') + '</td>';
                            h += '<td style="padding:4px; border:1px solid var(--gray-200);">' + (e.client_name || '') + '</td>';
                            h += '<td style="padding:4px; border:1px solid var(--gray-200);">' + (e.tracker_type || '') + '</td>';
                            h += '<td style="padding:4px; border:1px solid var(--gray-200); text-transform:capitalize;">' + (e.status || '') + '</td></tr>';
                        });
                        h += '</tbody></table>';
                    }
                    ['areas_visited','challenges','pending_tasks','next_day_plan','notes'].forEach(field => {
                        if (r[field]) {
                            const labels = {areas_visited:'📍 Areas Visited', challenges:'⚠️ Challenges', pending_tasks:'⏳ Pending', next_day_plan:'📋 Next Day', notes:'📝 Notes'};
                            h += '<p style="margin-top:10px;"><strong>' + labels[field] + ':</strong> ' + r[field].replace(/\n/g, '<br>') + '</p>';
                        }
                    });
                    h += '</div>';
                    body.innerHTML = h;
                })
                .catch(() => { body.innerHTML = '<p style="color:var(--danger);">Failed to load report</p>'; });
        }

        // Table filter function
        function filterTable(input, tableId) {
            const term = input.value.toLowerCase();
            const rows = document.querySelectorAll('#' + tableId + ' tbody tr');
            rows.forEach(row => {
                row.style.display = row.textContent.toLowerCase().includes(term) ? '' : 'none';
            });
        }

        // View Monitoring EOD report
        document.querySelectorAll('.btn-view-mon-eod').forEach(btn => {
            btn.addEventListener('click', function() {
                const r = JSON.parse(this.dataset.report);
                const overlay = document.getElementById('eodModalOverlay');
                const title = document.getElementById('eodModalTitle');
                const body = document.getElementById('eodModalBody');
                title.textContent = '📡 Monitoring EOD Report';

                let h = '<div style="font-size:0.85rem;">';
                h += '<div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:16px;">';
                h += '<div><strong>Date:</strong> ' + r.report_date + '</div>';
                h += '<div><strong>Officer:</strong> ' + (r.staff_name || r.full_name || '') + '</div>';
                h += '</div>';

                h += '<h4 style="font-size:0.85rem; border-bottom:2px solid #10b981; padding-bottom:4px;">🚗 Fleet Status</h4>';
                h += '<div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; margin:10px 0 16px;">';
                const fleet = [
                    ['Online', r.online_vehicles, '#10b981'],
                    ['Offline', r.offline_vehicles, '#ef4444'],
                    ['CMD Sent', r.cmd_sent_offline, '#6366f1'],
                    ['Fuel Drains', r.fuel_drains, '#f59e0b'],
                ];
                fleet.forEach(s => {
                    h += '<div style="padding:10px 8px; border-radius:8px; background:' + s[2] + '10; text-align:center;"><div style="font-size:1.2rem; font-weight:800; color:' + s[2] + ';">' + (s[1] || 0) + '</div><div style="font-size:0.65rem; color:var(--gray-600);">' + s[0] + '</div></div>';
                });
                h += '</div>';

                h += '<h4 style="font-size:0.85rem; border-bottom:2px solid #f59e0b; padding-bottom:4px;">⚠️ Alerts & Actions</h4>';
                h += '<div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; margin:10px 0 16px;">';
                const alerts = [
                    ['Geofence', r.geofence_alerts, '#8b5cf6'],
                    ['SOS', r.sos_alerts, '#ef4444'],
                    ['Overspeed', r.overspeed_alerts, '#f97316'],
                    ['Immobilizer', r.immobilizer_activations, '#dc2626'],
                ];
                alerts.forEach(s => {
                    h += '<div style="padding:10px 8px; border-radius:8px; background:' + s[2] + '10; text-align:center;"><div style="font-size:1.2rem; font-weight:800; color:' + s[2] + ';">' + (s[1] || 0) + '</div><div style="font-size:0.65rem; color:var(--gray-600);">' + s[0] + '</div></div>';
                });
                h += '</div>';

                h += '<h4 style="font-size:0.85rem; border-bottom:2px solid #3b82f6; padding-bottom:4px;">📞 Subscriptions & Client</h4>';
                h += '<div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; margin:10px 0 16px;">';
                const subs = [
                    ['New Activations', r.new_activations, '#10b981'],
                    ['Expired Subs', r.expired_subscriptions, '#ef4444'],
                    ['Client Calls', r.client_calls, '#3b82f6'],
                    ['Escalations', r.escalations, '#f59e0b'],
                ];
                subs.forEach(s => {
                    h += '<div style="padding:10px 8px; border-radius:8px; background:' + s[2] + '10; text-align:center;"><div style="font-size:1.2rem; font-weight:800; color:' + s[2] + ';">' + (s[1] || 0) + '</div><div style="font-size:0.65rem; color:var(--gray-600);">' + s[0] + '</div></div>';
                });
                h += '</div>';

                const textFields = {areas_monitored:'📍 Areas Monitored', challenges:'⚠️ Challenges', pending_tasks:'⏳ Pending Tasks', next_day_plan:'📋 Next Day Plan', notes:'📝 Notes'};
                Object.keys(textFields).forEach(field => {
                    if (r[field]) {
                        h += '<p style="margin-top:10px;"><strong>' + textFields[field] + ':</strong> ' + r[field].replace(/\n/g, '<br>') + '</p>';
                    }
                });
                h += '</div>';
                body.innerHTML = h;
                overlay.style.display = 'flex';
            });
        });

        // View Insurance EOD report
        document.querySelectorAll('.btn-view-ins-eod').forEach(btn => {
            btn.addEventListener('click', function() {
                const r = JSON.parse(this.dataset.report);
                const overlay = document.getElementById('eodModalOverlay');
                const title = document.getElementById('eodModalTitle');
                const body = document.getElementById('eodModalBody');
                title.textContent = '🛡️ Insurance EOD Report';

                let h = '<div style="font-size:0.85rem;">';
                h += '<div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:16px;">';
                h += '<div><strong>Date:</strong> ' + r.report_date + '</div>';
                h += '<div><strong>Officer:</strong> ' + (r.staff_name || r.full_name || '') + '</div>';
                h += '</div>';

                h += '<h4 style="font-size:0.85rem; border-bottom:2px solid #10b981; padding-bottom:4px;">📋 Policy Activity</h4>';
                h += '<div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; margin:10px 0 16px;">';
                const policy = [
                    ['New Policies', r.new_policies, '#10b981'],
                    ['Renewals', r.renewals, '#3b82f6'],
                    ['Quotations', r.quotations_sent, '#8b5cf6'],
                    ['Cancellations', r.cancellations, '#ef4444'],
                ];
                policy.forEach(s => {
                    h += '<div style="padding:10px 8px; border-radius:8px; background:' + s[2] + '10; text-align:center;"><div style="font-size:1.2rem; font-weight:800; color:' + s[2] + ';">' + (s[1] || 0) + '</div><div style="font-size:0.65rem; color:var(--gray-600);">' + s[0] + '</div></div>';
                });
                h += '</div>';

                h += '<h4 style="font-size:0.85rem; border-bottom:2px solid #f59e0b; padding-bottom:4px;">🤝 Client Engagement</h4>';
                h += '<div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; margin:10px 0 16px;">';
                const engage = [
                    ['Follow-ups', r.follow_ups, '#0ea5e9'],
                    ['Meetings', r.client_meetings, '#f59e0b'],
                    ['IPF Apps', r.ipf_applications, '#6366f1'],
                    ['Lapsed Recovered', r.lapsed_recovered, '#06b6d4'],
                ];
                engage.forEach(s => {
                    h += '<div style="padding:10px 8px; border-radius:8px; background:' + s[2] + '10; text-align:center;"><div style="font-size:1.2rem; font-weight:800; color:' + s[2] + ';">' + (s[1] || 0) + '</div><div style="font-size:0.65rem; color:var(--gray-600);">' + s[0] + '</div></div>';
                });
                h += '</div>';

                h += '<h4 style="font-size:0.85rem; border-bottom:2px solid #059669; padding-bottom:4px;">💰 Claims & Financial</h4>';
                h += '<div style="display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; margin:10px 0 16px;">';
                const financial = [
                    ['Claims Filed', r.claims_reported, '#f59e0b'],
                    ['Claims Settled', r.claims_settled, '#10b981'],
                    ['Premium', 'KES ' + Number(r.premium_collected || 0).toLocaleString(), '#059669'],
                    ['Commission', 'KES ' + Number(r.commission_earned || 0).toLocaleString(), '#8b5cf6'],
                ];
                financial.forEach(s => {
                    h += '<div style="padding:10px 8px; border-radius:8px; background:' + s[2] + '10; text-align:center;"><div style="font-size:' + (typeof s[1]==='string' && s[1].includes('KES') ? '0.85' : '1.2') + 'rem; font-weight:800; color:' + s[2] + ';">' + (s[1] || 0) + '</div><div style="font-size:0.65rem; color:var(--gray-600);">' + s[0] + '</div></div>';
                });
                h += '</div>';

                const textFields = {policy_types_sold:'📑 Policy Types Sold', areas_visited:'📍 Areas Visited', challenges:'⚠️ Challenges', pending_tasks:'⏳ Pending Tasks', next_day_plan:'📋 Next Day Plan', notes:'📝 Notes'};
                Object.keys(textFields).forEach(field => {
                    if (r[field]) {
                        h += '<p style="margin-top:10px;"><strong>' + textFields[field] + ':</strong> ' + r[field].replace(/\n/g, '<br>') + '</p>';
                    }
                });
                h += '</div>';
                body.innerHTML = h;
                overlay.style.display = 'flex';
            });
        });

        // Installation trend chart
        <?php if ($hasInstallationData): ?>
        (function() {
            const ctx = document.getElementById('installTrendChart');
            if (ctx) {
                new Chart(ctx, {
                    type: 'bar',
                    data: {
                        labels: <?= json_encode(array_column($installationTrend, 'month')) ?>,
                        datasets: [{
                            label: 'Installations',
                            data: <?= json_encode(array_column($installationTrend, 'count')) ?>,
                            backgroundColor: 'rgba(59,130,246,0.7)',
                            borderRadius: 6,
                        }]
                    },
                    options: {
                        responsive: true,
                        plugins: { legend: { display: false } },
                        scales: {
                            y: { beginAtZero: true, ticks: { stepSize: 1 } }
                        }
                    }
                });
            }
        })();
        <?php endif; ?>

        <?php endif; ?>

    </script>

    <!-- EOD Report Detail Modal -->
    <div class="eod-modal-overlay" id="eodModalOverlay" onclick="if(event.target===this) closeEodModal()">
        <div class="eod-modal">
            <div class="eod-modal-header">
                <h3 id="eodModalTitle"></h3>
                <button class="eod-modal-close" onclick="closeEodModal()"><i class="fas fa-times"></i></button>
            </div>
            <div class="eod-modal-body" id="eodModalBody"></div>
        </div>
    </div>
</body>
</html>
