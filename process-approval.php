<?php
require_once 'config.php';
requireStaffLogin();
checkSessionTimeout();

$staff = getCurrentStaff();
if (!$staff) { header('Location: login.php'); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php?page=approvals');
    exit;
}

verifyCsrfToken();

// Rate limit: max 20 approval actions per minute per IP
if (!checkRateLimit('process_approval', 20, 60)) {
    $_SESSION['approval_error'] = 'Too many requests. Please wait a moment and try again.';
    header('Location: dashboard.php?page=approvals');
    exit;
}

$leaveId = trim($_POST['leave_id'] ?? '');
$approverType = trim($_POST['approver_type'] ?? '');
$action = trim($_POST['action'] ?? '');
$comment = trim($_POST['comment'] ?? '');

// Validate
if (empty($leaveId) || empty($approverType) || empty($action)) {
    $_SESSION['approval_error'] = 'Invalid request. Please try again.';
    header('Location: dashboard.php?page=approvals');
    exit;
}

if (!in_array($approverType, ['supervisor', 'manager', 'relief'])) {
    $_SESSION['approval_error'] = 'Invalid approver type.';
    header('Location: dashboard.php?page=approvals');
    exit;
}

if (!in_array($action, ['approved', 'rejected'])) {
    $_SESSION['approval_error'] = 'Invalid action.';
    header('Location: dashboard.php?page=approvals');
    exit;
}

// Process
$result = approveLeave($leaveId, $approverType, $staff['id'], $action, $comment);

if ($result['success']) {
    $actionLabel = $action === 'approved' ? 'approved' : 'rejected';
    auditLog('leave_' . $actionLabel, "Leave {$leaveId} {$actionLabel} as {$approverType}");
    $_SESSION['approval_success'] = "Leave request has been {$actionLabel} successfully.";
} else {
    $_SESSION['approval_error'] = $result['error'] ?? 'Failed to process approval.';
}

header('Location: dashboard.php?page=approvals&approval_done=1');
exit;
