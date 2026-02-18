<?php
require_once 'config.php';
requireStaffLogin();
checkSessionTimeout();

$staff = getCurrentStaff();
if (!$staff) {
    $_SESSION['mkt_error'] = 'Authentication required.';
    header('Location: dashboard.php?page=marketing-sheet');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php?page=marketing-sheet');
    exit;
}

verifyCsrfToken();

// Rate limit: max 10 marketing submissions per minute per IP
if (!checkRateLimit('submit_marketing', 10, 60)) {
    $_SESSION['mkt_error'] = 'Too many requests. Please wait a moment and try again.';
    header('Location: dashboard.php?page=marketing-sheet');
    exit;
}

$sheetDate = trim($_POST['sheet_date'] ?? date('Y-m-d'));
if (!$sheetDate || !strtotime($sheetDate)) {
    $_SESSION['mkt_error'] = 'Invalid date.';
    header('Location: dashboard.php?page=marketing-sheet');
    exit;
}

// Parse prospect entries
$entries = [];
if (!empty($_POST['prospect_name'])) {
    foreach ($_POST['prospect_name'] as $i => $name) {
        $name = trim($name);
        if (!$name) continue;
        $entries[] = [
            'name' => $name,
            'phone' => trim($_POST['prospect_phone'][$i] ?? ''),
            'occupation' => trim($_POST['prospect_occupation'][$i] ?? ''),
            'product' => trim($_POST['prospect_product'][$i] ?? ''),
            'location' => trim($_POST['prospect_location'][$i] ?? ''),
            'car_reg' => trim($_POST['prospect_car_reg'][$i] ?? ''),
            'comment' => trim($_POST['prospect_comment'][$i] ?? ''),
        ];
    }
}

if (empty($entries)) {
    $_SESSION['mkt_error'] = 'Please add at least one prospect entry.';
    header('Location: dashboard.php?page=marketing-sheet');
    exit;
}

$data = [
    'date' => $sheetDate,
    'entries' => $entries,
];

$result = submitMarketingSheet($staff['id'], $data);

if ($result['success']) {
    $verb = $result['updated'] ? 'updated' : 'submitted';
    auditLog('marketing_sheet_' . $verb, "Marketing sheet for {$sheetDate} ({$verb}) with " . count($entries) . " prospects");
    $_SESSION['mkt_success'] = "Marketing sheet {$verb} successfully with " . count($entries) . " prospect(s).";
} else {
    $_SESSION['mkt_error'] = $result['error'] ?? 'Failed to submit marketing sheet.';
}

header('Location: dashboard.php?page=marketing-sheet&submitted=1');
exit;
