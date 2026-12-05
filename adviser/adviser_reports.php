<?php
session_start();
require_once __DIR__ . '/../db_connect.php';

if (!isset($_SESSION['adviser'], $_SESSION['department'])) {
    header('Location: adviserlogin.php');
    exit();
}

$department = trim((string)$_SESSION['department']);
$adviserName = trim((string)$_SESSION['adviser']);
$reportRows = [];
$reportError = '';
$placementCounts = [
    'Deployed' => 0,
    'Approved' => 0,
    'Pending' => 0,
    'Rejected' => 0,
    'Assigned' => 0,
    'Not started' => 0
];
$documentReviewCounts = [
    'Approved' => 0,
    'Awaiting review' => 0,
    'Needs revision' => 0,
    'Incomplete' => 0
];
$companyCounts = [];
$programCounts = [];
$pendingCompanyRequests = 0;
$approvedDocumentCount = 0;
$documentFollowUpCount = 0;

function adviserReportEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function adviserReportValue(array $data, array $fields, string $default = ''): string
{
    foreach ($fields as $field) {
        if (isset($data[$field]) && is_scalar($data[$field])) {
            $value = trim((string)$data[$field]);
            if ($value !== '') {
                return $value;
            }
        }
    }

    return $default;
}

function adviserReportIsComplete($value): bool
{
    return in_array($value, [1, '1', true], true)
        || in_array(strtolower(trim((string)$value)), ['true', 'yes', 'complete', 'completed'], true);
}

function adviserReportNormalizeStatus(string $status, string $default): string
{
    $status = strtolower(trim($status));
    if ($status === '') {
        return $default;
    }

    $knownStatuses = [
        'deployed' => 'Deployed',
        'approved' => 'Approved',
        'pending' => 'Pending',
        'rejected' => 'Rejected',
        'not started' => 'Not started',
        'not deployed' => 'Not deployed',
        'revision' => 'Needs revision',
        'needs revision' => 'Needs revision'
    ];

    return $knownStatuses[$status] ?? ucfirst($status);
}

if ($department === '') {
    $reportError = 'Your adviser account has no assigned department. Ask an administrator to update your account.';
} else {
    try {
        $studentQuery = [
            'department' => new MongoDB\BSON\Regex(
                '^' . preg_quote($department, '/') . '$',
                'i'
            )
        ];
        $studentsCollection = getStudentsCollection();
        $students = [];
        $studentIdentifierFields = [
            'student_number',
            'student_id',
            'studentId',
            'studentID',
            'id_number',
            'school_id',
            'id'
        ];

        foreach ($studentsCollection->find(
            $studentQuery,
            ['sort' => ['last_name' => 1, 'first_name' => 1]]
        ) as $studentDocument) {
            $student = json_decode(
                json_encode($studentDocument, JSON_INVALID_UTF8_SUBSTITUTE),
                true
            );
            if (is_array($student)) {
                $students[] = $student;
            }
        }

        $deploymentsByStudent = [];
        $deploymentsCollection = $conn->selectCollection('deployments');
        foreach ($deploymentsCollection->find([], ['sort' => ['_id' => -1]]) as $deploymentDocument) {
            $deployment = json_decode(
                json_encode($deploymentDocument, JSON_INVALID_UTF8_SUBSTITUTE),
                true
            );
            if (!is_array($deployment)) {
                continue;
            }

            foreach ($studentIdentifierFields as $field) {
                $identifier = strtolower(trim((string)($deployment[$field] ?? '')));
                if ($identifier !== '' && !isset($deploymentsByStudent[$identifier])) {
                    $deploymentsByStudent[$identifier] = $deployment;
                }
            }
        }

        foreach ($students as $student) {
            $identifiers = [];
            foreach ($studentIdentifierFields as $field) {
                $identifier = trim((string)($student[$field] ?? ''));
                if ($identifier !== '') {
                    $identifiers[] = $identifier;
                }
            }

            $deployment = [];
            foreach ($identifiers as $identifier) {
                $key = strtolower($identifier);
                if (isset($deploymentsByStudent[$key])) {
                    $deployment = $deploymentsByStudent[$key];
                    break;
                }
            }

            $studentId = $identifiers[0] ?? 'Not provided';
            $studentName = trim(
                adviserReportValue($student, ['first_name', 'firstname', 'firstName']) . ' ' .
                adviserReportValue($student, ['last_name', 'lastname', 'lastName'])
            );
            if ($studentName === '') {
                $studentName = adviserReportValue(
                    $student,
                    ['full_name', 'fullname', 'name'],
                    'Name not provided'
                );
            }

            $program = adviserReportValue(
                $student,
                ['academic_program', 'program', 'course'],
                'Not recorded'
            );
            $requestStatus = adviserReportNormalizeStatus(
                adviserReportValue($deployment, ['status']),
                'No request'
            );
            $companyName = adviserReportValue(
                $deployment,
                ['company_name', 'company', 'ojt_company', 'ojt_company_name']
            );
            if ($companyName === '') {
                $companyName = adviserReportValue(
                    $student,
                    ['ojt_company', 'ojt_company_name', 'company_name', 'company'],
                    'Not assigned'
                );
            }

            $placementRaw = adviserReportValue(
                $student,
                ['ojt_status', 'deployment_status']
            );
            if ($placementRaw === '') {
                $placementRaw = adviserReportValue($deployment, ['status']);
            }
            if ($placementRaw === '') {
                $placementRaw = $companyName !== 'Not assigned' ? 'Assigned' : 'Not started';
            }
            $placementStatus = adviserReportNormalizeStatus($placementRaw, 'Not started');

            $documentsComplete = adviserReportIsComplete(
                $student['documents_complete'] ?? $student['documentsComplete'] ?? false
            );
            $approvalStatus = strtolower(adviserReportValue(
                $student,
                ['documents_approval_status', 'document_approval_status']
            ));

            if (in_array($approvalStatus, ['rejected', 'revision', 'needs revision'], true)) {
                $documentReviewStatus = 'Needs revision';
            } elseif ($documentsComplete && $approvalStatus === 'approved') {
                $documentReviewStatus = 'Approved';
            } elseif ($documentsComplete) {
                $documentReviewStatus = 'Awaiting review';
            } else {
                $documentReviewStatus = 'Incomplete';
            }

            if ($placementStatus === 'Deployed') {
                $placementCounts['Deployed']++;
            } elseif (isset($placementCounts[$placementStatus])) {
                $placementCounts[$placementStatus]++;
            } else {
                $placementCounts[$placementStatus] = 1;
            }
            $documentReviewCounts[$documentReviewStatus]++;

            if ($requestStatus === 'Pending') {
                $pendingCompanyRequests++;
            }
            if ($documentReviewStatus === 'Approved') {
                $approvedDocumentCount++;
            } else {
                $documentFollowUpCount++;
            }

            if ($companyName !== 'Not assigned' && $requestStatus !== 'Rejected') {
                $companyCounts[$companyName] = ($companyCounts[$companyName] ?? 0) + 1;
            }
            $programCounts[$program] = ($programCounts[$program] ?? 0) + 1;

            $searchText = strtolower(implode(' ', [
                $studentId,
                $studentName,
                $program,
                $companyName,
                $placementStatus,
                $requestStatus,
                $documentsComplete ? 'complete' : 'incomplete',
                $documentReviewStatus
            ]));

            $reportRows[] = [
                'student_id' => $studentId,
                'student_name' => $studentName,
                'program' => $program,
                'company' => $companyName,
                'placement_status' => $placementStatus,
                'request_status' => $requestStatus,
                'document_status' => $documentsComplete ? 'Complete' : 'Incomplete',
                'review_status' => $documentReviewStatus,
                'search' => $searchText
            ];
        }

        arsort($companyCounts);
        arsort($programCounts);
    } catch (Throwable $e) {
        error_log('Adviser report load error: ' . $e->getMessage());
        $reportRows = [];
        $placementCounts = [
            'Deployed' => 0,
            'Approved' => 0,
            'Pending' => 0,
            'Rejected' => 0,
            'Assigned' => 0,
            'Not started' => 0
        ];
        $documentReviewCounts = [
            'Approved' => 0,
            'Awaiting review' => 0,
            'Needs revision' => 0,
            'Incomplete' => 0
        ];
        $companyCounts = [];
        $programCounts = [];
        $pendingCompanyRequests = 0;
        $approvedDocumentCount = 0;
        $documentFollowUpCount = 0;
        $reportError = 'Report data could not be loaded. Please refresh the page or try again later.';
    }
}

$totalStudents = count($reportRows);
$deployedStudents = $placementCounts['Deployed'] ?? 0;
$notDeployedStudents = max(0, $totalStudents - $deployedStudents);
$companyChartRows = array_slice($companyCounts, 0, 8, true);
$programChartRows = array_slice($programCounts, 0, 8, true);
$placementOptions = array_keys($placementCounts);
$documentOptions = array_keys($documentReviewCounts);
$requestOptions = array_values(array_unique(array_column($reportRows, 'request_status')));
$programOptions = array_values(array_unique(array_column($reportRows, 'program')));
natcasesort($requestOptions);
natcasesort($programOptions);
$generatedAt = date('F j, Y g:i A');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Adviser Reports | OJTRACK</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        :root{
            --green-dark:#145214;
            --green:#1f7a1f;
            --green-light:#39b54a;
            --ink:#1d2c20;
            --muted:#6b786d;
            --line:#e1e9e2;
            --surface:#fff;
            --background:#f3f7f4;
        }
        *{box-sizing:border-box}
        body{display:flex;margin:0;color:var(--ink);background:var(--background);font-family:Inter,system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif}
        .main{width:calc(100% - 260px);margin-left:260px;padding:28px clamp(16px,3vw,40px) 40px}
        .report-header{display:flex;justify-content:space-between;align-items:center;gap:22px;margin-bottom:22px;padding:28px clamp(20px,3vw,36px);border-radius:20px;color:#fff;background:linear-gradient(115deg,#124d1d,#1f7a35 70%,#2d9146);box-shadow:0 16px 38px rgba(20,82,20,.16)}
        .header-copy{min-width:0}
        .eyebrow{display:inline-flex;align-items:center;gap:7px;margin-bottom:8px;color:#d5f2d9;font-size:10px;font-weight:800;letter-spacing:.12em;text-transform:uppercase}
        .report-header h1{margin:0;font-size:clamp(24px,3vw,33px);line-height:1.2}
        .report-header p{margin:8px 0 0;color:#e3f3e5;font-size:13px;line-height:1.5}
        .report-meta{display:block;margin-top:12px;color:#c9e6cd;font-size:11px}
        .report-actions{display:flex;flex-wrap:wrap;gap:9px;flex-shrink:0}
        .action-button{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:42px;padding:0 14px;border:1px solid rgba(255,255,255,.35);border-radius:10px;color:#fff;background:rgba(255,255,255,.12);font:inherit;font-size:12px;font-weight:800;cursor:pointer;transition:transform .18s ease,background .18s ease}
        .action-button:hover{transform:translateY(-2px);background:rgba(255,255,255,.22)}
        .action-button:focus-visible,.filters input:focus-visible,.filters select:focus-visible{outline:3px solid #a7e8af;outline-offset:2px}
        .section-heading{display:flex;justify-content:space-between;align-items:flex-end;gap:14px;margin:26px 2px 13px}
        .section-heading h2{margin:4px 0 0;font-size:18px}
        .section-heading p{margin:5px 0 0;color:var(--muted);font-size:11px;line-height:1.5}
        .section-kicker{color:var(--green);font-size:10px;font-weight:800;letter-spacing:.1em;text-transform:uppercase}
        .summary-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:13px}
        .summary-card{display:flex;align-items:flex-start;gap:13px;min-height:110px;padding:17px;border:1px solid var(--line);border-radius:15px;background:#fff;box-shadow:0 6px 20px rgba(22,52,29,.045);transition:transform .18s ease,box-shadow .18s ease}
        .summary-card:hover{transform:translateY(-3px);box-shadow:0 12px 26px rgba(22,52,29,.09)}
        .summary-icon{display:grid;place-items:center;flex:0 0 40px;width:40px;height:40px;border-radius:12px;color:var(--green);background:#e9f6eb}
        .summary-icon.amber{color:#a76308;background:#fff3dc}
        .summary-icon.blue{color:#2563a0;background:#e8f2fc}
        .summary-copy{min-width:0}
        .summary-label{display:block;color:var(--muted);font-size:10px;font-weight:800;line-height:1.4}
        .summary-value{display:block;margin-top:5px;font-size:26px;font-weight:850;line-height:1.1}
        .summary-note{display:block;margin-top:5px;color:#7a887c;font-size:10px;line-height:1.35}
        .chart-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px}
        .chart-card{min-width:0;padding:19px;border:1px solid var(--line);border-radius:16px;background:#fff;box-shadow:0 6px 20px rgba(22,52,29,.045)}
        .chart-card h3{margin:0;color:var(--ink);font-size:13px}
        .chart-description{margin:5px 0 12px;color:var(--muted);font-size:10px;line-height:1.45}
        .chart-card canvas{width:100%!important;height:245px!important}
        .filters{display:grid;grid-template-columns:repeat(4,minmax(140px,1fr)) auto;align-items:end;gap:10px;margin-bottom:13px;padding:15px;border:1px solid var(--line);border-radius:14px;background:#fff}
        .filter-field{display:grid;gap:6px;min-width:0}
        .filter-field label{color:var(--muted);font-size:9px;font-weight:800;letter-spacing:.04em;text-transform:uppercase}
        .filters input,.filters select{width:100%;min-height:38px;padding:0 9px;border:1px solid #dce5de;border-radius:8px;color:var(--ink);background:#fff;font:inherit;font-size:11px}
        .filters input:focus,.filters select:focus{border-color:#55a760;outline:none;box-shadow:0 0 0 3px rgba(57,181,74,.12)}
        .reset-button{min-height:38px;padding:0 11px;border:1px solid #dce5de;border-radius:8px;color:var(--green-dark);background:#f4faf5;font:inherit;font-size:11px;font-weight:800;cursor:pointer}
        .reset-button:hover{background:#e8f5ea}
        .error-banner{margin-bottom:14px;padding:12px 14px;border:1px solid #f4c7c7;border-radius:10px;color:#912525;background:#fff1f1;font-size:12px;line-height:1.5}
        .report-summary{display:flex;justify-content:space-between;gap:12px;margin:0 2px 9px;color:var(--muted);font-size:10px}
        .print-filter-summary{display:none}
        .table-wrap{overflow-x:auto;border:1px solid var(--line);border-radius:14px;background:#fff;box-shadow:0 6px 20px rgba(22,52,29,.045)}
        table{width:100%;min-width:850px;border-collapse:collapse}
        th{padding:12px 13px;color:#fff;background:#195b26;font-size:9px;font-weight:800;letter-spacing:.045em;text-align:left;text-transform:uppercase;white-space:nowrap}
        td{padding:12px 13px;border-bottom:1px solid #edf1ed;color:#35443a;font-size:11px;vertical-align:top}
        tbody tr:last-child td{border-bottom:0}
        tbody tr[data-report-row]:hover{background:#f5fbf6}
        .student-name{color:#203a27;font-weight:800}
        .student-id{display:block;margin-top:3px;color:#78857a;font-size:9px}
        .status-pill{display:inline-block;padding:4px 8px;border-radius:20px;color:#215b25;background:#e8f6e8;font-size:9px;font-weight:800;white-space:nowrap}
        .status-pill.pending,.status-pill.awaiting-review,.status-pill.no-request,.status-pill.not-started,.status-pill.incomplete{color:#805b09;background:#fff5d8}
        .status-pill.rejected,.status-pill.needs-revision{color:#9e2929;background:#fff0f0}
        .status-pill.not-deployed{color:#475569;background:#eef2f6}
        .empty-row td{padding:26px;text-align:center;color:var(--muted)}
        th[hidden],td[hidden]{display:none!important}
        @media(max-width:1120px){.filters{grid-template-columns:repeat(3,minmax(0,1fr))}}
        @media(max-width:900px){.report-header{align-items:flex-start;flex-direction:column}.report-actions{width:100%}.action-button{flex:1}.chart-grid{grid-template-columns:1fr}}
        @media(max-width:760px){.main{width:100%;margin:0;padding:18px 13px 28px}.summary-cards{grid-template-columns:repeat(2,minmax(0,1fr))}.filters{grid-template-columns:repeat(2,minmax(0,1fr))}}
        @media(max-width:500px){.summary-cards{grid-template-columns:1fr}.filters{grid-template-columns:1fr}.report-summary{flex-direction:column}.report-actions{display:grid;grid-template-columns:1fr}}
        @page{size:A4 landscape;margin:12mm}
        @media print{
            body{display:block!important;background:#fff;color:#111}
            #adviser-sidebar,.report-actions,.filters,.reset-button{display:none!important}
            .main{width:100%!important;margin:0!important;padding:0!important}
            .report-header{display:block;margin:0 0 10px;padding:0 0 10px;border-bottom:2px solid #21642b;border-radius:0;color:#111;background:#fff;box-shadow:none}
            .report-header h1{font-size:20px;color:#145214}
            .report-header p,.report-meta,.eyebrow{color:#444}
            .section-heading{margin:13px 0 7px}
            .summary-cards{grid-template-columns:repeat(4,minmax(0,1fr));gap:6px}
            .summary-card{min-height:0;padding:9px;border-radius:7px;box-shadow:none;break-inside:avoid}
            .summary-icon{width:27px;height:27px;flex-basis:27px;font-size:10px}
            .summary-value{font-size:18px}
            .summary-note{font-size:8px}
            .chart-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px}
            .chart-card{padding:9px;border-radius:7px;box-shadow:none;break-inside:avoid}
            .chart-card canvas{height:190px!important}
            .report-summary{margin:6px 0}
            .print-filter-summary{display:block;margin:0 0 7px;color:#555;font-size:9px}
            .table-wrap{overflow:visible;border-radius:7px;box-shadow:none}
            table{min-width:0}
            th,td{padding:6px 7px;border:1px solid #bbb;font-size:8px}
            th{position:static;color:#111;background:#e8eee8!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}
            tbody tr[hidden]{display:none!important}
            *{-webkit-print-color-adjust:exact;print-color-adjust:exact}
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/adviser_sidebar.php'; ?>
    <style>
        @media(max-width:760px){
            body{display:block}
            #adviser-sidebar{position:relative!important;width:100%!important;height:auto!important;max-height:55vh}
        }
    </style>

    <main class="main">
        <header class="report-header">
            <div class="header-copy">
                <span class="eyebrow"><i class="fa-solid fa-chart-line" aria-hidden="true"></i> Department reports</span>
                <h1>Adviser Reports</h1>
                <p>Review placement, company requests, and document progress for students in <?= adviserReportEscape($department !== '' ? $department : 'your department') ?>.</p>
                <small class="report-meta">Prepared by <?= adviserReportEscape($adviserName !== '' ? $adviserName : 'Adviser') ?> · Generated <?= adviserReportEscape($generatedAt) ?></small>
            </div>
            <div class="report-actions">
                <button class="action-button" id="exportCsvButton" type="button"><i class="fa-solid fa-file-csv" aria-hidden="true"></i> Export CSV</button>
                <button class="action-button" id="printReportButton" type="button"><i class="fa-solid fa-print" aria-hidden="true"></i> Print / Save PDF</button>
            </div>
        </header>

        <?php if ($reportError !== ''): ?>
            <div class="error-banner" role="alert"><?= adviserReportEscape($reportError) ?></div>
        <?php endif; ?>

        <section class="summary-cards" aria-label="Department summary">
            <article class="summary-card">
                <span class="summary-icon blue"><i class="fa-solid fa-user-graduate" aria-hidden="true"></i></span>
                <div class="summary-copy"><span class="summary-label">Department students</span><strong class="summary-value"><?= number_format($totalStudents) ?></strong><small class="summary-note">Students assigned to <?= adviserReportEscape($department !== '' ? $department : 'this department') ?></small></div>
            </article>
            <article class="summary-card">
                <span class="summary-icon"><i class="fa-solid fa-briefcase" aria-hidden="true"></i></span>
                <div class="summary-copy"><span class="summary-label">Deployed</span><strong class="summary-value"><?= number_format($deployedStudents) ?></strong><small class="summary-note"><?= $totalStudents > 0 ? (int)round($deployedStudents / $totalStudents * 100) : 0 ?>% of department students</small></div>
            </article>
            <article class="summary-card">
                <span class="summary-icon amber"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i></span>
                <div class="summary-copy"><span class="summary-label">Not yet deployed</span><strong class="summary-value"><?= number_format($notDeployedStudents) ?></strong><small class="summary-note">Placement follow-up may be needed</small></div>
            </article>
            <article class="summary-card">
                <span class="summary-icon"><i class="fa-solid fa-building-circle-check" aria-hidden="true"></i></span>
                <div class="summary-copy"><span class="summary-label">Pending company requests</span><strong class="summary-value"><?= number_format($pendingCompanyRequests) ?></strong><small class="summary-note">Waiting for adviser review</small></div>
            </article>
            <article class="summary-card">
                <span class="summary-icon"><i class="fa-solid fa-file-circle-check" aria-hidden="true"></i></span>
                <div class="summary-copy"><span class="summary-label">Documents approved</span><strong class="summary-value"><?= number_format($approvedDocumentCount) ?></strong><small class="summary-note">Complete and approved</small></div>
            </article>
            <article class="summary-card">
                <span class="summary-icon amber"><i class="fa-solid fa-file-circle-exclamation" aria-hidden="true"></i></span>
                <div class="summary-copy"><span class="summary-label">Document follow-up</span><strong class="summary-value"><?= number_format($documentFollowUpCount) ?></strong><small class="summary-note">Incomplete, awaiting review, or needs revision</small></div>
            </article>
        </section>

        <div class="section-heading">
            <div>
                <span class="section-kicker">Visual overview</span>
                <h2>Placement and student progress</h2>
                <p>Click a chart segment or bar to filter the report below.</p>
            </div>
        </div>

        <section class="chart-grid" aria-label="Department report charts">
            <article class="chart-card">
                <h3>Placement status</h3>
                <p class="chart-description">Click a segment to filter students by placement status.</p>
                <canvas id="placementChart" role="img" aria-label="Pie chart showing placement status counts"></canvas>
            </article>
            <article class="chart-card">
                <h3>Document review status</h3>
                <p class="chart-description">Approved, awaiting review, needs revision, or incomplete.</p>
                <canvas id="documentChart" role="img" aria-label="Pie chart showing document review status counts"></canvas>
            </article>
            <article class="chart-card">
                <h3>Students by host company</h3>
                <p class="chart-description">Top assigned/requested companies in your department. Select a bar to search.</p>
                <canvas id="companyChart" role="img" aria-label="Bar chart showing students by company"></canvas>
            </article>
            <article class="chart-card">
                <h3>Students by program</h3>
                <p class="chart-description">Top programs in your department. Select a bar to filter the table.</p>
                <canvas id="programChart" role="img" aria-label="Bar chart showing students by program"></canvas>
            </article>
        </section>

        <div class="section-heading">
            <div>
                <span class="section-kicker">Export-ready details</span>
                <h2>Student report</h2>
                <p>Choose a report view, filter the department roster, then export the visible results or print them.</p>
            </div>
        </div>

        <section class="filters no-print" role="group" aria-label="Filter adviser report">
            <div class="filter-field">
                <label for="reportView">Report view</label>
                <select id="reportView">
                    <option value="all">Full student report</option>
                    <option value="deployment">Placement report</option>
                    <option value="documents">Document report</option>
                    <option value="requests">Company request report</option>
                </select>
            </div>
            <div class="filter-field">
                <label for="reportSearch">Search</label>
                <input id="reportSearch" type="search" placeholder="Student, ID, program, company">
            </div>
            <div class="filter-field">
                <label for="programFilter">Program</label>
                <select id="programFilter">
                    <option value="">All programs</option>
                    <?php foreach ($programOptions as $program): ?>
                        <option value="<?= adviserReportEscape(strtolower($program)) ?>"><?= adviserReportEscape($program) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-field">
                <label for="placementFilter">Placement</label>
                <select id="placementFilter">
                    <option value="">All placement statuses</option>
                    <?php foreach ($placementOptions as $status): ?>
                        <option value="<?= adviserReportEscape(strtolower($status)) ?>"><?= adviserReportEscape($status) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-field">
                <label for="documentFilter">Document review</label>
                <select id="documentFilter">
                    <option value="">All document statuses</option>
                    <?php foreach ($documentOptions as $status): ?>
                        <option value="<?= adviserReportEscape(strtolower($status)) ?>"><?= adviserReportEscape($status) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-field">
                <label for="requestFilter">Company request</label>
                <select id="requestFilter">
                    <option value="">All request statuses</option>
                    <?php foreach ($requestOptions as $status): ?>
                        <option value="<?= adviserReportEscape(strtolower($status)) ?>"><?= adviserReportEscape($status) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-field">
                <label for="reportSort">Sort results</label>
                <select id="reportSort">
                    <option value="name">Student name A to Z</option>
                    <option value="program">Program A to Z</option>
                    <option value="company">Company A to Z</option>
                    <option value="placement">Placement status</option>
                    <option value="documents">Document status</option>
                </select>
            </div>
            <button type="button" class="reset-button" id="resetReportFilters"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Reset</button>
        </section>

        <p class="print-filter-summary" id="printFilterSummary"></p>
        <div class="report-summary">
            <span id="reportResultCount" role="status" aria-live="polite"></span>
            <span>Report scope: <?= adviserReportEscape($department !== '' ? $department : 'Unassigned') ?> department</span>
        </div>

        <div class="table-wrap">
            <table id="adviserReportTable">
                <thead>
                    <tr>
                        <th data-column="student_id">Student ID</th>
                        <th data-column="student_name">Student</th>
                        <th data-column="program">Program</th>
                        <th data-column="company">Company / HTE</th>
                        <th data-column="placement">Placement</th>
                        <th data-column="request">Company request</th>
                        <th data-column="document">Documents</th>
                        <th data-column="review">Review status</th>
                    </tr>
                </thead>
                <tbody id="adviserReportBody">
                    <?php foreach ($reportRows as $row): ?>
                        <tr
                            data-report-row
                            data-search="<?= adviserReportEscape($row['search']) ?>"
                            data-student-name="<?= adviserReportEscape(strtolower($row['student_name'])) ?>"
                            data-student-id="<?= adviserReportEscape(strtolower($row['student_id'])) ?>"
                            data-program="<?= adviserReportEscape(strtolower($row['program'])) ?>"
                            data-company="<?= adviserReportEscape(strtolower($row['company'])) ?>"
                            data-placement="<?= adviserReportEscape(strtolower($row['placement_status'])) ?>"
                            data-request="<?= adviserReportEscape(strtolower($row['request_status'])) ?>"
                            data-review="<?= adviserReportEscape(strtolower($row['review_status'])) ?>"
                        >
                            <td data-column="student_id"><?= adviserReportEscape($row['student_id']) ?></td>
                            <td data-column="student_name"><span class="student-name"><?= adviserReportEscape($row['student_name']) ?></span></td>
                            <td data-column="program"><?= adviserReportEscape($row['program']) ?></td>
                            <td data-column="company"><?= adviserReportEscape($row['company']) ?></td>
                            <td data-column="placement"><span class="status-pill <?= adviserReportEscape(strtolower(str_replace(' ', '-', $row['placement_status']))) ?>"><?= adviserReportEscape($row['placement_status']) ?></span></td>
                            <td data-column="request"><span class="status-pill <?= adviserReportEscape(strtolower(str_replace(' ', '-', $row['request_status']))) ?>"><?= adviserReportEscape($row['request_status']) ?></span></td>
                            <td data-column="document"><span class="status-pill <?= $row['document_status'] === 'Complete' ? '' : 'incomplete' ?>"><?= adviserReportEscape($row['document_status']) ?></span></td>
                            <td data-column="review"><span class="status-pill <?= adviserReportEscape(strtolower(str_replace(' ', '-', $row['review_status']))) ?>"><?= adviserReportEscape($row['review_status']) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr id="reportNoMatches" class="empty-row" hidden>
                        <td colspan="8"><?= $reportError !== '' ? 'Report data is unavailable.' : 'No students match the selected filters.' ?></td>
                    </tr>
                    <?php if ($reportRows === []): ?>
                        <tr id="reportEmpty">
                            <td colspan="8" class="empty-row"><?= $reportError !== '' ? 'Report data is unavailable.' : 'No students are registered in this department.' ?></td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>

    <script>
    const reportRows = Array.from(document.querySelectorAll('[data-report-row]'));
    const reportBody = document.getElementById('adviserReportBody');
    const reportNoMatches = document.getElementById('reportNoMatches');
    const reportSearch = document.getElementById('reportSearch');
    const reportView = document.getElementById('reportView');
    const programFilter = document.getElementById('programFilter');
    const placementFilter = document.getElementById('placementFilter');
    const documentFilter = document.getElementById('documentFilter');
    const requestFilter = document.getElementById('requestFilter');
    const reportSort = document.getElementById('reportSort');
    const reportTable = document.getElementById('adviserReportTable');
    const reportViews = {
        all:['student_id','student_name','program','company','placement','request','document','review'],
        deployment:['student_id','student_name','program','company','placement','request'],
        documents:['student_id','student_name','program','document','review'],
        requests:['student_id','student_name','company','request','review']
    };

    function applyReportView() {
        const visibleColumns = reportViews[reportView.value] || reportViews.all;
        reportTable.querySelectorAll('[data-column]').forEach(function(cell) {
            cell.hidden = !visibleColumns.includes(cell.dataset.column);
        });
    }

    function updateAdviserReport() {
        const query = reportSearch.value.trim().toLocaleLowerCase();
        const selectedProgram = programFilter.value;
        const selectedPlacement = placementFilter.value;
        const selectedDocument = documentFilter.value;
        const selectedRequest = requestFilter.value;
        const reportType = reportView.value;
        const sortKey = reportSort.value;
        const matchingRows = reportRows.filter(function(row) {
            const matchesView = reportType !== 'requests' || row.dataset.request !== 'no request';
            return matchesView
                && (!query || row.dataset.search.includes(query))
                && (!selectedProgram || row.dataset.program === selectedProgram)
                && (!selectedPlacement || row.dataset.placement === selectedPlacement)
                && (!selectedDocument || row.dataset.review === selectedDocument)
                && (!selectedRequest || row.dataset.request === selectedRequest);
        });

        matchingRows.sort(function(left, right) {
            const sortField = sortKey === 'name'
                ? 'studentName'
                : (sortKey === 'documents' ? 'review' : sortKey);
            const leftValue = left.dataset[sortField];
            const rightValue = right.dataset[sortField];
            return (leftValue || '').localeCompare(rightValue || '', undefined, {
                numeric:true,
                sensitivity:'base'
            });
        });

        reportRows.forEach(function(row) {
            row.hidden = !matchingRows.includes(row);
        });
        matchingRows.forEach(function(row) {
            reportBody.appendChild(row);
        });
        reportBody.appendChild(reportNoMatches);
        reportNoMatches.hidden = matchingRows.length > 0 || reportRows.length === 0;
        const emptyRow = document.getElementById('reportEmpty');
        if (emptyRow) emptyRow.hidden = reportRows.length > 0;

        document.getElementById('reportResultCount').textContent =
            'Showing ' + matchingRows.length + ' of ' + reportRows.length + ' students';
        const activeFilters = [];
        if (reportType !== 'all') activeFilters.push(reportView.selectedOptions[0].text);
        if (query) activeFilters.push('Search: ' + reportSearch.value.trim());
        if (selectedProgram) activeFilters.push(programFilter.selectedOptions[0].text);
        if (selectedPlacement) activeFilters.push(placementFilter.selectedOptions[0].text);
        if (selectedDocument) activeFilters.push(documentFilter.selectedOptions[0].text);
        if (selectedRequest) activeFilters.push(requestFilter.selectedOptions[0].text);
        if (sortKey !== 'name') activeFilters.push('Sorted by ' + reportSort.selectedOptions[0].text);
        document.getElementById('printFilterSummary').textContent =
            'Department report: ' + (activeFilters.length ? activeFilters.join(' · ') : 'All students') +
            ' | Generated ' + new Date().toLocaleString();
    }

    function updateReportView() {
        applyReportView();
        updateAdviserReport();
    }

    document.querySelectorAll('#reportView,#programFilter,#placementFilter,#documentFilter,#requestFilter,#reportSort')
        .forEach(function(control) {
            control.addEventListener('change', updateReportView);
        });
    reportSearch.addEventListener('input', updateAdviserReport);
    document.getElementById('resetReportFilters').addEventListener('click', function() {
        reportView.value = 'all';
        reportSearch.value = '';
        programFilter.value = '';
        placementFilter.value = '';
        documentFilter.value = '';
        requestFilter.value = '';
        reportSort.value = 'name';
        updateReportView();
    });

    function chartOptions(legendPosition) {
        return {
            responsive:true,
            maintainAspectRatio:false,
            plugins:{legend:{position:legendPosition}},
            onHover:function(event, elements) {
                if (event.native && event.native.target) {
                    event.native.target.style.cursor = elements.length ? 'pointer' : 'default';
                }
            }
        };
    }

    const placementChart = new Chart(document.getElementById('placementChart'), {
        type:'pie',
        data:{
            labels:<?= json_encode(array_keys($placementCounts), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
            datasets:[{
                data:<?= json_encode(array_values($placementCounts)) ?>,
                backgroundColor:['#1f7a1f','#2563a0','#f59e0b','#dc2626','#7c3aed','#94a3b8','#0f766e','#e11d48']
            }]
        },
        options:{
            ...chartOptions('bottom'),
            onClick:function(event, elements, chart) {
                if (!elements.length) return;
                const status = chart.data.labels[elements[0].index];
                placementFilter.value = status.toLowerCase();
                updateAdviserReport();
            }
        }
    });

    const documentChart = new Chart(document.getElementById('documentChart'), {
        type:'pie',
        data:{
            labels:<?= json_encode(array_keys($documentReviewCounts), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
            datasets:[{
                data:<?= json_encode(array_values($documentReviewCounts)) ?>,
                backgroundColor:['#16a34a','#f59e0b','#dc2626','#94a3b8']
            }]
        },
        options:{
            ...chartOptions('bottom'),
            onClick:function(event, elements, chart) {
                if (!elements.length) return;
                documentFilter.value = chart.data.labels[elements[0].index].toLowerCase();
                updateAdviserReport();
            }
        }
    });

    const companyChartLabels = <?= json_encode(array_keys($companyChartRows), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const companyChartValues = <?= json_encode(array_values($companyChartRows)) ?>;
    const companyChart = new Chart(document.getElementById('companyChart'), {
        type:'bar',
        data:{
            labels:companyChartLabels,
            datasets:[{label:'Students',data:companyChartValues,backgroundColor:'#1f7a1f',borderRadius:7}]
        },
        options:{
            ...chartOptions('bottom'),
            plugins:{legend:{display:false}},
            scales:{y:{beginAtZero:true,ticks:{precision:0}}},
            onClick:function(event, elements, chart) {
                if (!elements.length) return;
                reportSearch.value = chart.data.labels[elements[0].index];
                updateAdviserReport();
            }
        }
    });

    const programChartLabels = <?= json_encode(array_keys($programChartRows), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const programChartValues = <?= json_encode(array_values($programChartRows)) ?>;
    const programChart = new Chart(document.getElementById('programChart'), {
        type:'bar',
        data:{
            labels:programChartLabels,
            datasets:[{label:'Students',data:programChartValues,backgroundColor:'#2563a0',borderRadius:7}]
        },
        options:{
            ...chartOptions('bottom'),
            plugins:{legend:{display:false}},
            scales:{y:{beginAtZero:true,ticks:{precision:0}}},
            onClick:function(event, elements, chart) {
                if (!elements.length) return;
                const selectedProgram = chart.data.labels[elements[0].index];
                const matchingOption = Array.from(programFilter.options).find(function(option) {
                    return option.text === selectedProgram;
                });
                if (matchingOption) {
                    programFilter.value = matchingOption.value;
                    updateAdviserReport();
                }
            }
        }
    });

    document.getElementById('printReportButton').addEventListener('click', function() {
        window.print();
    });

    document.getElementById('exportCsvButton').addEventListener('click', function() {
        const headers = Array.from(reportTable.querySelectorAll('thead th:not([hidden])'))
            .map(function(cell) { return cell.textContent.trim(); });
        const visibleRows = Array.from(reportTable.querySelectorAll('tbody tr[data-report-row]:not([hidden])'));
        const csvCell = function(value) {
            let text = String(value).replace(/\r?\n/g, ' ').trim();
            if (/^[=+\-@]/.test(text)) text = "'" + text;
            return '"' + text.replace(/"/g, '""') + '"';
        };
        const csvRows = [headers.map(csvCell).join(',')];
        visibleRows.forEach(function(row) {
            const values = Array.from(row.querySelectorAll('td:not([hidden])'))
                .map(function(cell) { return cell.textContent.trim(); });
            csvRows.push(values.map(csvCell).join(','));
        });
        const blob = new Blob(['\uFEFF' + csvRows.join('\r\n')], {
            type:'text/csv;charset=utf-8;'
        });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'ojtrack-adviser-report-<?= date('Ymd') ?>.csv';
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(function() { URL.revokeObjectURL(url); }, 1000);
    });

    applyReportView();
    updateAdviserReport();
    window.addEventListener('beforeprint', function() {
        [placementChart, documentChart, companyChart, programChart]
            .forEach(function(chart) { chart.resize(); });
    });
    window.addEventListener('afterprint', function() {
        [placementChart, documentChart, companyChart, programChart]
            .forEach(function(chart) { chart.resize(); });
    });
    </script>
</body>
</html>
