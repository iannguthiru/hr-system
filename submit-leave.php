<?php
require_once 'config.php';
requireStaffLogin();
checkSessionTimeout();

$staff = getCurrentStaff();
if (!$staff) { header('Location: login.php'); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php');
    exit;
}

verifyCsrfToken();

// Rate limit: max 5 leave requests per minute per IP
if (!checkRateLimit('submit_leave', 5, 60)) {
    $_SESSION['leave_error'] = 'Too many requests. Please wait a moment and try again.';
    header('Location: dashboard.php?page=request-leave');
    exit;
}

$leaveType = trim($_POST['leave_type'] ?? '');
$startDate = trim($_POST['start_date'] ?? '');
$endDate = trim($_POST['end_date'] ?? '');
$reason = trim($_POST['reason'] ?? '');
$reliefStaffId = trim($_POST['relief_staff_id'] ?? '');

// Validate
$errors = [];

$leaveTypes = LEAVE_TYPES;
if (!isset($leaveTypes[$leaveType])) {
    $errors[] = 'Invalid leave type selected.';
}

if (!$startDate || !strtotime($startDate)) {
    $errors[] = 'Please select a valid start date.';
}
if (!$endDate || !strtotime($endDate)) {
    $errors[] = 'Please select a valid end date.';
}
if ($startDate && $endDate && strtotime($endDate) < strtotime($startDate)) {
    $errors[] = 'End date cannot be before start date.';
}
if ($startDate && strtotime($startDate) < strtotime('today')) {
    $errors[] = 'Start date cannot be in the past.';
}

if (empty($reason)) {
    $errors[] = 'Please provide a reason for your leave.';
}

if (empty($reliefStaffId)) {
    $errors[] = 'Please select a relief person to cover your duties.';
} elseif ($reliefStaffId === $staff['id']) {
    $errors[] = 'You cannot select yourself as relief person.';
} else {
    $relief = findStaffById($reliefStaffId);
    if (!$relief) $errors[] = 'Selected relief person not found.';
}

// Check leave balance
if (empty($errors) && isset($leaveTypes[$leaveType])) {
    $used = getUsedLeaveDays($staff['id'], $leaveType);
    $entitled = $leaveTypes[$leaveType]['days'];

    // Calculate requested working days
    $workDays = 0;
    $current = new DateTime($startDate);
    $end = new DateTime($endDate);
    while ($current <= $end) {
        if ((int)$current->format('N') < 6) $workDays++;
        $current->modify('+1 day');
    }

    $remaining = $entitled - $used;
    if ($workDays > $remaining) {
        $errors[] = "Insufficient {$leaveTypes[$leaveType]['label']} balance. You have {$remaining} days remaining but requested {$workDays} days.";
    }
}

// Check supervisor assignment
if (empty($staff['supervisor_id'])) {
    // If no supervisor, the manager acts as supervisor too
    $manager = getOperationsManager();
    if (!$manager) {
        $errors[] = 'No supervisor or manager is assigned. Please contact HR.';
    }
}

if (!empty($errors)) {
    $_SESSION['leave_errors'] = $errors;
    header('Location: dashboard.php?page=request-leave');
    exit;
}

// Submit
$leaveData = [
    'staff_id' => $staff['id'],
    'leave_type' => $leaveType,
    'start_date' => $startDate,
    'end_date' => $endDate,
    'reason' => $reason,
    'relief_staff_id' => $reliefStaffId,
];

$leave = submitLeaveRequest($leaveData);

auditLog('leave_submitted', "Leave request: {$leaveTypes[$leaveType]['label']} from {$startDate} to {$endDate}");
$_SESSION['leave_success'] = "Your {$leaveTypes[$leaveType]['label']} request has been submitted successfully. You will be notified once it's reviewed.";
header('Location: dashboard.php?leave_submitted=1');
exit;
