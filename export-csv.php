<?php
require_once 'config.php';
requireStaffLogin();

$staff = getCurrentStaff();
if (!$staff) { header('Location: login.php'); exit; }

$type = $_GET['type'] ?? '';
$isManager = isManagementRole($staff['role']);
$isAdmin = ($staff['role'] === 'admin' || $staff['role'] === 'general_manager');

function outputCSV($filename, $headers, $rows) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    $out = fopen('php://output', 'w');
    // BOM for Excel UTF-8
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, $headers);
    foreach ($rows as $row) {
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

switch ($type) {
    case 'my-leaves':
        $leaves = getStaffLeaves($staff['id']);
        $leaveTypes = LEAVE_TYPES;
        $rows = [];
        foreach ($leaves as $l) {
            $rows[] = [
                $leaveTypes[$l['leave_type']]['label'] ?? $l['leave_type'],
                $l['start_date'],
                $l['end_date'],
                $l['total_days'],
                $l['relief_staff_name'],
                ucfirst($l['status']),
                $l['reason'],
                $l['submitted_at'],
            ];
        }
        outputCSV('my-leaves-' . date('Y-m-d') . '.csv',
            ['Leave Type', 'Start Date', 'End Date', 'Days', 'Relief Person', 'Status', 'Reason', 'Submitted'],
            $rows);
        break;

    case 'my-eod':
        if (!canViewEodReports($staff)) die('Access denied');
        $reports = getStaffEodReports($staff['id']);
        $rows = [];
        foreach ($reports as $r) {
            $rows[] = [
                $r['report_date'],
                'KES ' . number_format($r['sales_target']),
                'KES ' . number_format($r['mtd_achieved']),
                $r['sales_achieved_pct'] . '%',
                'KES ' . number_format($r['pipeline_total']),
                'KES ' . number_format($r['projections_total']),
                'KES ' . number_format($r['disbursements_total']),
                $r['new_business'],
                $r['repeat_business'],
                $r['submitted_at'],
            ];
        }
        outputCSV('my-eod-reports-' . date('Y-m-d') . '.csv',
            ['Date', 'Sales Target', 'MTD Achieved', '% Achieved', 'Pipeline', 'Projections', 'Disbursements', 'New Business', 'Repeat Business', 'Submitted'],
            $rows);
        break;

    case 'team-eod':
        if (!$isManager && !$isAdmin) die('Access denied');
        $month = intval($_GET['month'] ?? date('n'));
        $year = intval($_GET['year'] ?? date('Y'));
        $reports = getEodReportsByMonth($year, $month);
        $rows = [];
        foreach ($reports as $r) {
            $s = findStaffById($r['staff_id']);
            $rows[] = [
                $r['staff_name'],
                $s ? getBranchName($s['branch'] ?? '') : '',
                $r['report_date'],
                'KES ' . number_format($r['sales_target']),
                'KES ' . number_format($r['mtd_achieved']),
                $r['sales_achieved_pct'] . '%',
                'KES ' . number_format($r['pipeline_total']),
                'KES ' . number_format($r['disbursements_total']),
                $r['new_business'],
                $r['repeat_business'],
            ];
        }
        $monthName = date('F Y', mktime(0, 0, 0, $month, 1, $year));
        outputCSV('team-eod-' . $monthName . '.csv',
            ['Staff', 'Branch', 'Date', 'Sales Target', 'MTD Achieved', '% Achieved', 'Pipeline', 'Disbursements', 'New Business', 'Repeat Business'],
            $rows);
        break;

    case 'staff-directory':
        if (!$isManager && !$isAdmin) die('Access denied');
        $allStaff = getActiveStaff();
        $rows = [];
        foreach ($allStaff as $s) {
            $rows[] = [
                $s['full_name'],
                $s['email'],
                $s['phone'] ?? '',
                $s['department'] ?? '',
                $s['position'] ?? '',
                $s['role'],
                getBranchName($s['branch'] ?? ''),
                $s['registered_at'] ?? '',
            ];
        }
        outputCSV('staff-directory-' . date('Y-m-d') . '.csv',
            ['Name', 'Email', 'Phone', 'Department', 'Position', 'Role', 'Branch', 'Registered'],
            $rows);
        break;

    case 'all-leaves':
        if (!$isManager && !$isAdmin) die('Access denied');
        $leaves = getLeaves();
        $leaveTypes = LEAVE_TYPES;
        usort($leaves, fn($a, $b) => strtotime($b['submitted_at']) - strtotime($a['submitted_at']));
        $rows = [];
        foreach ($leaves as $l) {
            $rows[] = [
                $l['staff_name'],
                $leaveTypes[$l['leave_type']]['label'] ?? $l['leave_type'],
                $l['start_date'],
                $l['end_date'],
                $l['total_days'],
                $l['relief_staff_name'],
                ucfirst($l['status']),
                $l['reason'],
                $l['submitted_at'],
            ];
        }
        outputCSV('all-leaves-' . date('Y-m-d') . '.csv',
            ['Staff', 'Leave Type', 'Start Date', 'End Date', 'Days', 'Relief', 'Status', 'Reason', 'Submitted'],
            $rows);
        break;

    default:
        http_response_code(400);
        die('Invalid export type.');
}
