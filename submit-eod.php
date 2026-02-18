<?php
require_once 'config.php';
requireStaffLogin();
checkSessionTimeout();

$staff = getCurrentStaff();
if (!$staff) {
    $_SESSION['eod_error'] = 'Authentication required.';
    header('Location: dashboard.php?page=eod-report');
    exit;
}

// Only allow POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php?page=eod-report');
    exit;
}

verifyCsrfToken();

// Rate limit: max 10 EOD submissions per minute per IP
if (!checkRateLimit('submit_eod', 10, 60)) {
    $_SESSION['eod_error'] = 'Too many requests. Please wait a moment and try again.';
    header('Location: dashboard.php?page=eod-report');
    exit;
}

$errors = [];

// Basic fields
$reportDate = trim($_POST['report_date'] ?? date('Y-m-d'));
if (!$reportDate || !strtotime($reportDate)) {
    $errors[] = 'Invalid report date.';
}

// Prepare data
$data = [
    'report_date' => $reportDate,
    'sales_target' => floatval($_POST['sales_target'] ?? 0),
    'mtd_achieved' => floatval($_POST['mtd_achieved'] ?? 0),
    'valuations_target' => intval($_POST['valuations_target'] ?? 0),
    'valuations_done' => intval($_POST['valuations_done'] ?? 0),
    'dropped_valuations' => intval($_POST['dropped_valuations'] ?? 0),
    'new_business' => intval($_POST['new_business'] ?? 0),
    'repeat_business' => intval($_POST['repeat_business'] ?? 0),
    'pipeline' => [],
    'projections' => [],
    'disbursements' => [],
    'valuations' => [],
    'opted_out' => [],
];

// Parse pipeline entries
if (!empty($_POST['pipeline_client'])) {
    foreach ($_POST['pipeline_client'] as $i => $client) {
        $client = trim($client);
        if (!$client) continue;
        $data['pipeline'][] = [
            'client_name' => $client,
            'amount' => floatval($_POST['pipeline_amount'][$i] ?? 0),
            'loan_type' => trim($_POST['pipeline_loan_type'][$i] ?? ''),
            'security_yom' => trim($_POST['pipeline_security'][$i] ?? ''),
            'remarks' => trim($_POST['pipeline_remarks'][$i] ?? ''),
            'source' => trim($_POST['pipeline_source'][$i] ?? ''),
        ];
    }
}

// Parse projections entries
if (!empty($_POST['proj_client'])) {
    foreach ($_POST['proj_client'] as $i => $client) {
        $client = trim($client);
        if (!$client) continue;
        $data['projections'][] = [
            'client_name' => $client,
            'amount' => floatval($_POST['proj_amount'][$i] ?? 0),
            'loan_type' => trim($_POST['proj_loan_type'][$i] ?? ''),
            'security_yom' => trim($_POST['proj_security'][$i] ?? ''),
            'remarks' => trim($_POST['proj_remarks'][$i] ?? ''),
            'source' => trim($_POST['proj_source'][$i] ?? ''),
        ];
    }
}

// Parse disbursements entries
if (!empty($_POST['disb_client'])) {
    foreach ($_POST['disb_client'] as $i => $client) {
        $client = trim($client);
        if (!$client) continue;
        $data['disbursements'][] = [
            'client_name' => $client,
            'amount' => floatval($_POST['disb_amount'][$i] ?? 0),
            'loan_type' => trim($_POST['disb_loan_type'][$i] ?? ''),
            'security_yom' => trim($_POST['disb_security'][$i] ?? ''),
            'remarks' => trim($_POST['disb_remarks'][$i] ?? ''),
            'disb_date' => trim($_POST['disb_date'][$i] ?? ''),
        ];
    }
}

// Parse valuations entries
if (!empty($_POST['val_client'])) {
    foreach ($_POST['val_client'] as $i => $client) {
        $client = trim($client);
        if (!$client) continue;
        $data['valuations'][] = [
            'client_name' => $client,
            'val_date' => trim($_POST['val_date'][$i] ?? ''),
            'loan_type' => trim($_POST['val_loan_type'][$i] ?? ''),
            'security_yom' => trim($_POST['val_security'][$i] ?? ''),
            'amount' => floatval($_POST['val_amount'][$i] ?? 0),
            'remarks' => trim($_POST['val_remarks'][$i] ?? ''),
        ];
    }
}

// Parse opted out entries
if (!empty($_POST['opt_client'])) {
    foreach ($_POST['opt_client'] as $i => $client) {
        $client = trim($client);
        if (!$client) continue;
        $data['opted_out'][] = [
            'client_name' => $client,
            'loan_type' => trim($_POST['opt_loan_type'][$i] ?? ''),
            'amount' => floatval($_POST['opt_amount'][$i] ?? 0),
            'security_yom' => trim($_POST['opt_security'][$i] ?? ''),
            'reason' => trim($_POST['opt_reason'][$i] ?? ''),
            'val_date' => trim($_POST['opt_val_date'][$i] ?? ''),
        ];
    }
}

if (!empty($errors)) {
    $_SESSION['eod_errors'] = $errors;
    header('Location: dashboard.php?page=eod-report');
    exit;
}

// Submit
$result = submitEodReport($staff['id'], $data);

if ($result['success']) {
    // Send the report via email to managers
    sendEodReportEmail($result['report'], $staff);

    $action = $result['updated'] ? 'updated' : 'submitted';
    auditLog('eod_' . $action, "EOD report for {$reportDate} {$action}");
    $_SESSION['eod_success'] = "End of Day report for {$reportDate} has been {$action} successfully. Email sent to management.";
    header('Location: dashboard.php?page=eod-history');
} else {
    $_SESSION['eod_errors'] = [$result['error']];
    header('Location: dashboard.php?page=eod-report');
}
exit;
