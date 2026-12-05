<?php
session_start();
include "db_connect.php";

/* =========================
CHECK SUPERADMIN SESSION
========================= */

if (!isset($_SESSION['superadmin'])) {
    header("Location: superadminlogin.php");
    exit();
}

function loadReportAccounts($configuredCollection, array $alternateNames, string $role): array
{
    global $conn;

    $collectionNames = array_values(array_unique(array_merge(
        [$configuredCollection->getCollectionName()],
        $alternateNames
    )));
    $seenAccounts = [];

    foreach ($collectionNames as $collectionName) {
        try {
            $accounts = $conn->selectCollection($collectionName)->find(
                [],
                [
                    'projection' => [
                        'username' => 1,
                        'user_name' => 1,
                        'student_id' => 1,
                        'adviser_id' => 1,
                        'admin_id' => 1,
                        'email' => 1,
                        'email_address' => 1,
                        'created_at' => 1,
                        'date_created' => 1
                    ]
                ]
            );

            foreach ($accounts as $account) {
                $username = '';
                foreach (['username', 'user_name', 'student_id', 'adviser_id', 'admin_id', 'email'] as $field) {
                    $username = trim((string)($account[$field] ?? ''));
                    if ($username !== '') {
                        break;
                    }
                }
                $username = strtolower($username);
                $email = strtolower(trim((string)(
                    $account['email'] ?? $account['email_address'] ?? ''
                )));
                $accountId = isset($account['_id']) ? (string)$account['_id'] : '';
                $key = $username !== ''
                    ? 'username:' . $username
                    : ($email !== '' ? 'email:' . $email : 'id:' . $accountId);

                if ($key === 'id:' || isset($seenAccounts[$key])) {
                    continue;
                }
                $seenAccounts[$key] = $account;
            }
        } catch (Throwable $e) {
            error_log(
                'Reports could not load ' . $role . ' accounts from ' .
                $collectionName . ': ' . $e->getMessage()
            );
        }
    }

    return array_values($seenAccounts);
}

function reportAccountMonth($account): ?string
{
    foreach (['created_at', 'date_created'] as $dateField) {
        $value = $account[$dateField] ?? null;
        try {
            if ($value instanceof MongoDB\BSON\UTCDateTime) {
                return $value->toDateTime()->format('Y-m');
            }
            if ($value instanceof DateTimeInterface) {
                return $value->format('Y-m');
            }
            if (is_string($value) && trim($value) !== '') {
                return (new DateTimeImmutable($value))->format('Y-m');
            }
        } catch (Throwable $e) {
            continue;
        }
    }

    return null;
}

try {
    $studentsColl = $conn->selectCollection('students');
    $companiesColl = $conn->selectCollection('company');
    $adminsColl = getAdminsCollection();
    $advisersColl = getAdvisersCollection();
    $totalStudents = (int)$studentsColl->countDocuments();
    $totalCompanies = (int)$companiesColl->countDocuments();
    $adminAccounts = loadReportAccounts($adminsColl, ['admins', 'admin'], 'admin');
    $adviserAccounts = loadReportAccounts($advisersColl, ['advisers', 'adviser'], 'adviser');
    $totalAdmins = count($adminAccounts);
    $totalAdvisers = count($adviserAccounts);
    $deployedStudents = 0;
    $documentsComplete = 0;
    $departmentReport = [];

    foreach ($studentsColl->find([], [
        'projection' => [
            'department' => 1,
            'dept' => 1,
            'department_code' => 1,
            'ojt_status' => 1,
            'deployment_status' => 1,
            'documents_complete' => 1
        ]
    ]) as $student) {
        $department = '';
        foreach (['department', 'dept', 'department_code'] as $departmentField) {
            $department = trim((string)($student[$departmentField] ?? ''));
            if ($department !== '') {
                break;
            }
        }
        $department = $department !== '' ? $department : 'Not assigned';
        $departmentKey = strtolower($department);
        if (!isset($departmentReport[$departmentKey])) {
            $departmentReport[$departmentKey] = [
                'name' => $department,
                'students' => 0,
                'deployed' => 0,
                'documents_complete' => 0
            ];
        }
        $departmentReport[$departmentKey]['students']++;

        $status = strtolower(trim((string)(
            $student['ojt_status'] ?? $student['deployment_status'] ?? ''
        )));
        if ($status === 'deployed') {
            $deployedStudents++;
            $departmentReport[$departmentKey]['deployed']++;
        }

        $documentsValue = $student['documents_complete'] ?? false;
        $isDocumentsComplete = in_array($documentsValue, [1, '1', true], true)
            || in_array(strtolower(trim((string)$documentsValue)), ['true', 'complete', 'completed'], true);
        if ($isDocumentsComplete) {
            $documentsComplete++;
            $departmentReport[$departmentKey]['documents_complete']++;
        }
    }

    $pendingStudents = max(0, $totalStudents - $deployedStudents);
    $documentsIncomplete = max(0, $totalStudents - $documentsComplete);
    $departmentReport = array_values($departmentReport);
    usort($departmentReport, static function ($left, $right) {
        return strnatcasecmp($left['name'], $right['name']);
    });

    $accountTrendCounts = [];
    $accountTrendLabels = [];
    $currentMonth = new DateTimeImmutable('first day of this month');
    for ($monthsAgo = 11; $monthsAgo >= 0; $monthsAgo--) {
        $month = $currentMonth->modify('-' . $monthsAgo . ' months');
        $monthKey = $month->format('Y-m');
        $accountTrendCounts[$monthKey] = [
            'students' => 0,
            'admins' => 0,
            'advisers' => 0
        ];
        $accountTrendLabels[] = $month->format('M Y');
    }

    foreach ($studentsColl->find([], [
        'projection' => ['created_at' => 1, 'date_created' => 1]
    ]) as $studentAccount) {
        $monthKey = reportAccountMonth($studentAccount);
        if ($monthKey !== null && isset($accountTrendCounts[$monthKey])) {
            $accountTrendCounts[$monthKey]['students']++;
        }
    }
    foreach ($adminAccounts as $adminAccount) {
        $monthKey = reportAccountMonth($adminAccount);
        if ($monthKey !== null && isset($accountTrendCounts[$monthKey])) {
            $accountTrendCounts[$monthKey]['admins']++;
        }
    }
    foreach ($adviserAccounts as $adviserAccount) {
        $monthKey = reportAccountMonth($adviserAccount);
        if ($monthKey !== null && isset($accountTrendCounts[$monthKey])) {
            $accountTrendCounts[$monthKey]['advisers']++;
        }
    }

    $accountTrendValues = [
        'students' => array_column($accountTrendCounts, 'students'),
        'admins' => array_column($accountTrendCounts, 'admins'),
        'advisers' => array_column($accountTrendCounts, 'advisers')
    ];
} catch (Throwable $e) {
    error_log('reports.php error: ' . $e->getMessage());
    $totalStudents = 0;
    $totalCompanies = 0;
    $totalAdmins = 0;
    $totalAdvisers = 0;
    $deployedStudents = 0;
    $pendingStudents = 0;
    $documentsComplete = 0;
    $documentsIncomplete = 0;
    $departmentReport = [];
    $accountTrendLabels = [];
    $accountTrendValues = [
        'students' => [],
        'admins' => [],
        'advisers' => []
    ];
}

$deploymentRate = $totalStudents > 0
    ? (int)round(($deployedStudents / $totalStudents) * 100)
    : 0;
$documentCompletionRate = $totalStudents > 0
    ? (int)round(($documentsComplete / $totalStudents) * 100)
    : 0;
$reportGeneratedAt = date('F j, Y g:i A');
?>

<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport"
content="width=device-width, initial-scale=1.0">

<title>Reports</title>

<link rel="stylesheet"
href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<style>
:root{
    --report-green:#145214;
    --report-green-mid:#1f7a1f;
    --report-green-bright:#39b54a;
    --report-ink:#17251b;
    --report-muted:#68756b;
    --report-line:#e4ebe5;
    --report-surface:#fff;
    --report-background:#f3f7f4;
}

*{
    margin:0;
    padding:0;
    box-sizing:border-box;
    font-family:Arial, Helvetica, sans-serif;
}

body{
    display:flex;
    color:var(--report-ink);
    background:var(--report-background);
}

.main{
    width:calc(100% - 260px);
    margin-left:260px;
    padding:28px clamp(18px, 3vw, 42px) 42px;
}

.header{
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:24px;
    margin-bottom:24px;
    padding:30px clamp(22px, 3vw, 38px);
    border:1px solid rgba(255,255,255,.2);
    border-radius:22px;
    color:#fff;
    background:linear-gradient(115deg,#124d1d 0%,#1f7a35 64%,#2d9146 100%);
    box-shadow:0 16px 38px rgba(20,82,20,.17);
}

.header-copy{min-width:0}
.eyebrow{
    display:inline-flex;
    align-items:center;
    gap:7px;
    margin-bottom:9px;
    color:#d5f2d9;
    font-size:11px;
    font-weight:800;
    letter-spacing:.12em;
    text-transform:uppercase;
}
.header h1{font-size:clamp(25px,3vw,34px);line-height:1.15}
.header p{max-width:650px;margin-top:8px;color:#e3f3e5;line-height:1.5}
.header-meta{display:block;margin-top:12px;color:#c9e6cd;font-size:12px}
.header-actions{display:flex;flex-wrap:wrap;gap:10px;flex-shrink:0}
.report-button{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:9px;
    min-height:43px;
    padding:0 15px;
    border:1px solid rgba(255,255,255,.32);
    border-radius:11px;
    color:#fff;
    background:rgba(255,255,255,.12);
    font-size:13px;
    font-weight:800;
    text-decoration:none;
    cursor:pointer;
    transition:transform .18s ease,background .18s ease,box-shadow .18s ease;
}
.report-button:hover{transform:translateY(-2px);background:rgba(255,255,255,.21);box-shadow:0 8px 18px rgba(0,0,0,.12)}
.report-button:focus-visible,.report-tools input:focus-visible,.report-tools select:focus-visible{
    outline:3px solid #a7e8af;
    outline-offset:2px;
}
.report-button-light{color:var(--report-green);border-color:#dbe8dd;background:#fff}
.report-button-light:hover{background:#f2fbf3}

.section-heading{
    display:flex;
    justify-content:space-between;
    align-items:flex-end;
    gap:16px;
    margin:28px 2px 14px;
}
.section-heading h2{color:var(--report-ink);font-size:19px}
.section-heading p{margin-top:5px;color:var(--report-muted);font-size:12px;line-height:1.5}
.section-kicker{color:var(--report-green-mid);font-size:10px;font-weight:800;letter-spacing:.1em;text-transform:uppercase}

.cards{
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(205px,1fr));
    gap:14px;
}
.card{
    display:flex;
    align-items:flex-start;
    gap:14px;
    min-height:122px;
    padding:19px;
    border:1px solid var(--report-line);
    border-radius:16px;
    background:var(--report-surface);
    box-shadow:0 6px 20px rgba(22,52,29,.045);
    transition:transform .18s ease,box-shadow .18s ease,border-color .18s ease;
}
.card:hover{transform:translateY(-3px);border-color:#c5dec9;box-shadow:0 12px 26px rgba(22,52,29,.09)}
.card-link{color:inherit;text-decoration:none}
.card-link:focus-visible{outline:3px solid #43a858;outline-offset:3px}
.card-icon{
    display:grid;
    flex:0 0 42px;
    place-items:center;
    width:42px;
    height:42px;
    border-radius:12px;
    color:var(--report-green);
    background:#e9f6eb;
    font-size:17px;
}
.card-icon.amber{color:#a76308;background:#fff3dc}
.card-icon.blue{color:#2563a0;background:#e8f2fc}
.card-content{min-width:0}
.card-label{display:block;color:var(--report-muted);font-size:11px;font-weight:700;line-height:1.35}
.card-value{display:block;margin-top:5px;color:var(--report-ink);font-size:27px;font-weight:800;line-height:1.15}
.card-note{display:block;margin-top:6px;color:#7b887e;font-size:10px;line-height:1.35}

.chart-container{
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:16px;
}
.chart-box{
    min-width:0;
    padding:20px;
    border:1px solid var(--report-line);
    border-radius:17px;
    background:var(--report-surface);
    box-shadow:0 6px 20px rgba(22,52,29,.045);
}
.chart-box:hover{border-color:#c5dec9}
.chart-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:12px}
.chart-box h3{color:var(--report-ink);font-size:14px}
.chart-box .chart-description{margin-top:4px;color:var(--report-muted);font-size:11px;line-height:1.4}
.chart-box canvas{width:100%!important;height:260px!important}
.trend-period{
    max-width:142px;
    min-height:35px;
    padding:0 9px;
    border:1px solid var(--report-line);
    border-radius:9px;
    color:var(--report-ink);
    background:#fff;
    font-size:11px;
}

.report-tools{
    display:grid;
    grid-template-columns:minmax(210px,1.4fr) repeat(3,minmax(145px,1fr)) auto;
    align-items:end;
    gap:10px;
    margin-bottom:14px;
    padding:16px;
    border:1px solid var(--report-line);
    border-radius:15px;
    background:#fff;
}
.report-tool{display:grid;gap:6px;min-width:0}
.report-tool label{color:var(--report-muted);font-size:10px;font-weight:800;letter-spacing:.04em;text-transform:uppercase}
.report-tools input,.report-tools select{
    width:100%;
    min-height:39px;
    padding:0 10px;
    border:1px solid #dce5de;
    border-radius:9px;
    color:var(--report-ink);
    background:#fff;
    font-size:12px;
}
.report-tools input:focus,.report-tools select:focus{border-color:#55a760;outline:none;box-shadow:0 0 0 3px rgba(57,181,74,.12)}
.reset-button{
    min-height:39px;
    padding:0 12px;
    border:1px solid #dce5de;
    border-radius:9px;
    color:var(--report-green);
    background:#f4faf5;
    font-size:12px;
    font-weight:800;
    cursor:pointer;
}
.reset-button:hover{background:#e8f5ea}
.table-summary{
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:12px;
    margin:0 2px 10px;
    color:var(--report-muted);
    font-size:11px;
}
.table-container{
    overflow-x:auto;
    border:1px solid var(--report-line);
    border-radius:15px;
    background:#fff;
    box-shadow:0 6px 20px rgba(22,52,29,.045);
}
table{width:100%;border-collapse:collapse;min-width:720px}
table th{
    padding:13px 15px;
    color:#fff;
    background:#195b26;
    font-size:10px;
    font-weight:800;
    letter-spacing:.055em;
    text-align:left;
    text-transform:uppercase;
    white-space:nowrap;
}
table td{padding:13px 15px;border-bottom:1px solid #edf1ed;color:#35443a;font-size:12px}
table tbody tr:last-child td{border-bottom:0}
table tbody tr:hover{background:#f5fbf6}
.department-name{font-weight:800;color:#203a27}
.rate-cell{display:flex;align-items:center;gap:9px;min-width:120px}
.rate-track{height:6px;flex:1;overflow:hidden;border-radius:20px;background:#e9efea}
.rate-fill{height:100%;border-radius:inherit;background:linear-gradient(90deg,#35a34a,#77ca7d)}
.rate-value{min-width:34px;color:#506054;font-size:11px;font-weight:800;text-align:right}
.empty-row td{padding:28px;text-align:center;color:var(--report-muted)}
.print-filter-summary{display:none}

@media(max-width:1120px){
    .report-tools{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media(max-width:900px){
    .header{align-items:flex-start;flex-direction:column}
    .header-actions{width:100%}
    .chart-container{grid-template-columns:1fr}
    .chart-box canvas{height:240px!important}
}
@media(max-width:768px){
    .main{width:100%;margin-left:0;padding:20px 14px 30px}
    .header{padding:23px}
    .cards{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media(max-width:520px){
    .header-actions{display:grid;grid-template-columns:1fr}
    .report-button{width:100%}
    .cards{grid-template-columns:1fr}
    .report-tools{grid-template-columns:1fr}
    .section-heading{align-items:flex-start;flex-direction:column}
    .table-summary{align-items:flex-start;flex-direction:column}
    .chart-heading{align-items:flex-start;flex-direction:column}
    .trend-period{max-width:none;width:100%}
}

@page{size:landscape;margin:12mm}
@media print{
    body{display:block!important;background:#fff!important;color:#111}
    #superadmin-sidebar,.header-actions,.report-tools,.reset-button{display:none!important}
    .main{width:100%!important;margin:0!important;padding:0!important}
    .header{
        display:block;
        margin:0 0 12px;
        padding:0 0 12px;
        border:0;
        border-bottom:2px solid #21642b;
        border-radius:0;
        color:#111;
        background:#fff;
        box-shadow:none;
    }
    .header h1{font-size:24px;color:#145214}
    .header p,.header-meta,.eyebrow{color:#444}
    .section-heading{margin:16px 0 9px}
    .cards{grid-template-columns:repeat(4,minmax(0,1fr));gap:7px}
    .card{min-height:0;padding:10px;border-radius:8px;box-shadow:none;break-inside:avoid}
    .card-icon{width:30px;height:30px;flex-basis:30px;font-size:12px}
    .card-value{font-size:19px}
    .card-note{font-size:9px}
    .chart-container{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
    .chart-box{padding:10px;border-radius:8px;box-shadow:none;break-inside:avoid}
    .chart-box canvas{height:205px!important}
    .trend-period{display:none}
    .table-summary{margin:8px 0}
    .table-container{overflow:visible;border-radius:8px;box-shadow:none}
    table{min-width:0}
    table th,table td{padding:7px 9px;font-size:9px}
    .print-filter-summary{display:block;margin:4px 0;color:#555;font-size:9px}
    .no-print{display:none!important}
    .chart-box,.card,table tr{break-inside:avoid}
    *{-webkit-print-color-adjust:exact;print-color-adjust:exact}
}

</style>

</head>
<body>

<?php include __DIR__ . '/superadmin_sidebar.php'; ?>
<style>
@media(max-width:768px){
    body{
        display:block;
    }

    #superadmin-sidebar{
        position:relative!important;
        width:100%!important;
        height:auto!important;
        max-height:55vh;
    }

    .main{
        margin-left:0;
        width:100%;
    }
}
</style>

<!-- MAIN -->

<div class="main">

    <!-- HEADER -->

    <div class="header">
        <div class="header-copy">
            <span class="eyebrow"><i class="fa-solid fa-chart-simple" aria-hidden="true"></i> OJTRACK analytics</span>
            <h1>System Reports</h1>
            <p>Understand student placement, document progress, department performance, and OJT request trends.</p>
            <small class="header-meta">Report generated <?= htmlspecialchars($reportGeneratedAt, ENT_QUOTES, 'UTF-8') ?></small>
        </div>
        <div class="header-actions">
            <button id="printReportBtn" class="report-button" type="button">
                <i class="fa-solid fa-print" aria-hidden="true"></i>
                Print / Save PDF
            </button>
            <button id="downloadCsvBtn" class="report-button report-button-light" type="button">
                <i class="fa-solid fa-file-csv" aria-hidden="true"></i>
                Download CSV
            </button>
            <button id="exportBtn" class="report-button" type="button">
                <i class="fa-solid fa-file-export" aria-hidden="true"></i>
                Export report
            </button>
        </div>
    </div>

    <div class="section-heading">
        <div>
            <span class="section-kicker">At a glance</span>
            <h2>Key indicators</h2>
            <p>Click a chart segment or department bar to filter the department summary below.</p>
        </div>
    </div>

    <div class="cards">
        <div class="card">
            <span class="card-icon blue"><i class="fa-solid fa-user-graduate" aria-hidden="true"></i></span>
            <div class="card-content"><span class="card-label">Total students</span><strong class="card-value"><?= number_format($totalStudents) ?></strong><small class="card-note">Registered student records</small></div>
        </div>
        <div class="card">
            <span class="card-icon"><i class="fa-solid fa-building" aria-hidden="true"></i></span>
            <div class="card-content"><span class="card-label">OJT companies</span><strong class="card-value"><?= number_format($totalCompanies) ?></strong><small class="card-note">Available company records</small></div>
        </div>
        <div class="card">
            <span class="card-icon blue"><i class="fa-solid fa-user-shield" aria-hidden="true"></i></span>
            <div class="card-content"><span class="card-label">Administrators</span><strong class="card-value"><?= number_format($totalAdmins) ?></strong><small class="card-note">Admin accounts</small></div>
        </div>
        <a class="card card-link" href="manage_advisers.php" aria-label="View <?= number_format($totalAdvisers) ?> advisers in adviser management">
            <span class="card-icon"><i class="fa-solid fa-user-tie" aria-hidden="true"></i></span>
            <span class="card-content"><span class="card-label">Advisers</span><strong class="card-value"><?= number_format($totalAdvisers) ?></strong><small class="card-note">Open adviser management <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></small></span>
        </a>
        <div class="card">
            <span class="card-icon amber"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i></span>
            <div class="card-content"><span class="card-label">Not yet deployed</span><strong class="card-value"><?= number_format($pendingStudents) ?></strong><small class="card-note">Not yet marked deployed</small></div>
        </div>
        <div class="card">
            <span class="card-icon"><i class="fa-solid fa-file-circle-check" aria-hidden="true"></i></span>
            <div class="card-content"><span class="card-label">Students with complete documents</span><strong class="card-value"><?= number_format($documentsComplete) ?></strong><small class="card-note"><?= $documentCompletionRate ?>% of all students</small></div>
        </div>
        <div class="card">
            <span class="card-icon"><i class="fa-solid fa-briefcase" aria-hidden="true"></i></span>
            <div class="card-content"><span class="card-label">Deployed students</span><strong class="card-value"><?= number_format($deployedStudents) ?></strong><small class="card-note"><?= $deploymentRate ?>% of all students</small></div>
        </div>
    </div>

    <!-- CHARTS -->

    <div class="section-heading">
        <div>
            <span class="section-kicker">Visual analysis</span>
            <h2>Placement and progress</h2>
            <p>Select a chart segment to see the related departments in the report table.</p>
        </div>
    </div>

    <div class="chart-container">

        <div class="chart-box">
            <div class="chart-heading">
                <div><h3>Student placement status</h3><p class="chart-description">Students marked deployed compared with all other students.</p></div>
            </div>
            <canvas id="deploymentChart"></canvas>
        </div>

        <div class="chart-box">
            <div class="chart-heading">
                <div><h3>Document completion</h3><p class="chart-description">Students with complete versus outstanding requirements.</p></div>
            </div>
            <canvas id="documentsChart"></canvas>
        </div>

        <div class="chart-box">
            <div class="chart-heading">
                <div><h3>Students by department</h3><p class="chart-description">Select a bar to focus the department summary.</p></div>
            </div>
            <canvas id="departmentChart"></canvas>
        </div>

        <div class="chart-box">
            <div class="chart-heading">
                <div><h3>Account creation trend</h3><p class="chart-description">New student, admin, and adviser accounts; click the legend to show or hide a user type.</p></div>
                <select id="trendPeriod" class="trend-period" aria-label="Account trend period">
                    <option value="3">Last 3 months</option>
                    <option value="6">Last 6 months</option>
                    <option value="12" selected>Last 12 months</option>
                </select>
            </div>
            <canvas id="accountCreationChart"></canvas>
        </div>

    </div>

    <!-- REPORT TABLE -->

    <div class="section-heading">
        <div>
            <span class="section-kicker">Detailed report</span>
            <h2>Department summary</h2>
            <p>Compare placement and document completion rates, then search, filter, or sort the results.</p>
        </div>
    </div>

    <div class="report-tools no-print" role="group" aria-label="Filter department report">
        <div class="report-tool">
            <label for="departmentSearch">Search department</label>
            <input id="departmentSearch" type="search" placeholder="Type a department name">
        </div>
        <div class="report-tool">
            <label for="placementFilter">Placement</label>
            <select id="placementFilter">
                <option value="">All placement statuses</option>
                <option value="has-deployed">Has deployed students</option>
                <option value="has-pending">Has students not yet deployed</option>
                <option value="all-deployed">All students deployed</option>
            </select>
        </div>
        <div class="report-tool">
            <label for="documentsFilter">Documents</label>
            <select id="documentsFilter">
                <option value="">All document statuses</option>
                <option value="has-complete">Has complete documents</option>
                <option value="has-incomplete">Has outstanding documents</option>
                <option value="all-complete">All documents complete</option>
            </select>
        </div>
        <div class="report-tool">
            <label for="departmentSort">Sort results</label>
            <select id="departmentSort">
                <option value="name">Department A to Z</option>
                <option value="students">Most students</option>
                <option value="placement">Highest placement rate</option>
                <option value="documents">Highest document rate</option>
            </select>
        </div>
        <button class="reset-button" id="resetReportFilters" type="button">
            <i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Reset
        </button>
    </div>

    <p class="print-filter-summary" id="printFilterSummary"></p>
    <div class="table-summary">
        <span id="departmentResults" role="status" aria-live="polite"></span>
        <span>Rates are calculated from each department's student count.</span>
    </div>

    <div class="table-container">

        <table id="departmentReportTable">
            <thead>
                <tr>
                    <th>Department</th>
                    <th>Total Students</th>
                    <th>Deployed</th>
                    <th>Placement Rate</th>
                    <th>Documents Complete</th>
                    <th>Document Rate</th>
                </tr>
            </thead>
            <tbody id="departmentReportBody">
                <?php if ($departmentReport): ?>
                    <?php foreach ($departmentReport as $departmentRow): ?>
                        <?php
                        $placementRate = $departmentRow['students'] > 0
                            ? (int)round(($departmentRow['deployed'] / $departmentRow['students']) * 100)
                            : 0;
                        $documentRate = $departmentRow['students'] > 0
                            ? (int)round(($departmentRow['documents_complete'] / $departmentRow['students']) * 100)
                            : 0;
                        $awaitingPlacement = $departmentRow['students'] - $departmentRow['deployed'];
                        $documentsOutstanding = $departmentRow['students'] - $departmentRow['documents_complete'];
                        ?>
                        <tr
                            data-department-row
                            data-department="<?= htmlspecialchars(strtolower($departmentRow['name']), ENT_QUOTES, 'UTF-8') ?>"
                            data-students="<?= (int)$departmentRow['students'] ?>"
                            data-deployed="<?= (int)$departmentRow['deployed'] ?>"
                            data-pending="<?= (int)$awaitingPlacement ?>"
                            data-documents-complete="<?= (int)$departmentRow['documents_complete'] ?>"
                            data-documents-incomplete="<?= (int)$documentsOutstanding ?>"
                            data-placement-rate="<?= $placementRate ?>"
                            data-document-rate="<?= $documentRate ?>"
                        >
                            <td class="department-name" data-value="<?= htmlspecialchars($departmentRow['name'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($departmentRow['name'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= number_format($departmentRow['students']) ?></td>
                            <td><?= number_format($departmentRow['deployed']) ?></td>
                            <td>
                                <div class="rate-cell">
                                    <span class="rate-track"><span class="rate-fill" style="width:<?= $placementRate ?>%"></span></span>
                                    <span class="rate-value"><?= $placementRate ?>%</span>
                                </div>
                            </td>
                            <td><?= number_format($departmentRow['documents_complete']) ?></td>
                            <td>
                                <div class="rate-cell">
                                    <span class="rate-track"><span class="rate-fill" style="width:<?= $documentRate ?>%"></span></span>
                                    <span class="rate-value"><?= $documentRate ?>%</span>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6">No department data available.</td>
                    </tr>
                <?php endif; ?>
                <tr id="noDepartmentMatches" class="empty-row" hidden>
                    <td colspan="6">No departments match the selected filters.</td>
                </tr>
            </tbody>

        </table>

    </div>

</div>

<script>

/* DEPLOYMENT CHART */

const deploymentChart = new Chart(
document.getElementById('deploymentChart'),

{
    type:'pie',

    data:{
        labels:[
            'Deployed',
            'Not deployed'
        ],

        datasets:[{
            data:[
                <?= $deployedStudents ?>,
                <?= $pendingStudents ?>
            ],

            backgroundColor:[
                '#145214',
                '#f59e0b'
            ]
        }]
    },
    options:{
        responsive:true,
        maintainAspectRatio:false,
        plugins:{legend:{position:'bottom'}},
        onHover:function(event, elements){
            if (event.native && event.native.target) {
                event.native.target.style.cursor = elements.length ? 'pointer' : 'default';
            }
        },
        onClick:function(event, elements){
            if (!elements.length) return;
            document.getElementById('placementFilter').value =
                elements[0].index === 0 ? 'has-deployed' : 'has-pending';
            updateDepartmentReport();
        }
    }
});

/* DOCUMENTS CHART */

const documentsChart = new Chart(
document.getElementById('documentsChart'),

{
    type:'pie',

    data:{
        labels:[
            'Complete',
            'Incomplete'
        ],

        datasets:[{
            data:[
                <?= $documentsComplete ?>,
                <?= $documentsIncomplete ?>
            ],

            backgroundColor:[
                '#16a34a',
                '#dc2626'
            ]
        }]
    },
    options:{
        responsive:true,
        maintainAspectRatio:false,
        plugins:{legend:{position:'bottom'}},
        onHover:function(event, elements){
            if (event.native && event.native.target) {
                event.native.target.style.cursor = elements.length ? 'pointer' : 'default';
            }
        },
        onClick:function(event, elements){
            if (!elements.length) return;
            document.getElementById('documentsFilter').value =
                elements[0].index === 0 ? 'has-complete' : 'has-incomplete';
            updateDepartmentReport();
        }
    }
});

/* DEPARTMENT CHART */

const departmentChart = new Chart(
document.getElementById('departmentChart'),

{
    type:'bar',

    data:{
        labels:<?= json_encode(
            array_column($departmentReport, 'name'),
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
        ) ?>,

        datasets:[{

            label:'Students',

            data:<?= json_encode(array_column($departmentReport, 'students')) ?>,

            backgroundColor:'#1f7a1f',

            borderRadius:10
        }]
    },

    options:{
        responsive:true,
        maintainAspectRatio:false,
        plugins:{legend:{display:false}},
        onHover:function(event, elements){
            if (event.native && event.native.target) {
                event.native.target.style.cursor = elements.length ? 'pointer' : 'default';
            }
        },
        onClick:function(event, elements, chart){
            if (!elements.length) return;
            const departmentName = chart.data.labels[elements[0].index];
            document.getElementById('departmentSearch').value = departmentName;
            updateDepartmentReport();
            document.getElementById('departmentReportTable').scrollIntoView({
                behavior:'smooth',
                block:'center'
            });
        }
    }
});

/* ACCOUNT CREATION TREND */

const accountCreationChart = new Chart(
document.getElementById('accountCreationChart'),

{
    type:'line',

    data:{
        labels:<?= json_encode(
            $accountTrendLabels,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
        ) ?>,

        datasets:[
            {
                label:'Students',
                data:<?= json_encode($accountTrendValues['students']) ?>,
                borderColor:'#1f7a1f',
                backgroundColor:'#1f7a1f',
                tension:0.3,
                pointRadius:3,
                pointHoverRadius:6
            },
            {
                label:'Admins',
                data:<?= json_encode($accountTrendValues['admins']) ?>,
                borderColor:'#2563a0',
                backgroundColor:'#2563a0',
                tension:0.3,
                pointRadius:3,
                pointHoverRadius:6
            },
            {
                label:'Advisers',
                data:<?= json_encode($accountTrendValues['advisers']) ?>,
                borderColor:'#9b59b6',
                backgroundColor:'#9b59b6',
                tension:0.3,
                pointRadius:3,
                pointHoverRadius:6
            }
        ]
    },

    options:{
        responsive:true,
        maintainAspectRatio:false,
        plugins:{legend:{display:true,position:'bottom'}},
        scales:{
            y:{
                beginAtZero:true,
                ticks:{precision:0},
                grid:{color:'rgba(30,75,38,.08)'}
            }
        }
    }
});

</script>

<script>
const departmentSearch = document.getElementById('departmentSearch');
const placementFilter = document.getElementById('placementFilter');
const documentsFilter = document.getElementById('documentsFilter');
const departmentSort = document.getElementById('departmentSort');
const departmentReportBody = document.getElementById('departmentReportBody');
const departmentResults = document.getElementById('departmentResults');
const noDepartmentMatches = document.getElementById('noDepartmentMatches');
const departmentRows = Array.from(
    document.querySelectorAll('[data-department-row]')
);

function updateDepartmentReport() {
    const searchText = departmentSearch.value.trim().toLocaleLowerCase();
    const placementValue = placementFilter.value;
    const documentsValue = documentsFilter.value;
    const sortValue = departmentSort.value;
    const filteredRows = departmentRows.filter(function(row) {
        const placementPending = Number(row.dataset.pending);
        const placementDeployed = Number(row.dataset.deployed);
        const documentsComplete = Number(row.dataset.documentsComplete);
        const documentsIncomplete = Number(row.dataset.documentsIncomplete);
        const matchesSearch = !searchText ||
            (row.dataset.department || '').includes(searchText);
        const matchesPlacement =
            !placementValue ||
            (placementValue === 'has-deployed' && placementDeployed > 0) ||
            (placementValue === 'has-pending' && placementPending > 0) ||
            (placementValue === 'all-deployed' &&
                Number(row.dataset.students) > 0 && placementPending === 0);
        const matchesDocuments =
            !documentsValue ||
            (documentsValue === 'has-complete' && documentsComplete > 0) ||
            (documentsValue === 'has-incomplete' && documentsIncomplete > 0) ||
            (documentsValue === 'all-complete' &&
                Number(row.dataset.students) > 0 && documentsIncomplete === 0);
        return matchesSearch && matchesPlacement && matchesDocuments;
    });

    filteredRows.sort(function(left, right) {
        if (sortValue === 'students') {
            return Number(right.dataset.students) - Number(left.dataset.students);
        }
        if (sortValue === 'placement') {
            return Number(right.dataset.placementRate) - Number(left.dataset.placementRate);
        }
        if (sortValue === 'documents') {
            return Number(right.dataset.documentRate) - Number(left.dataset.documentRate);
        }
        return (left.dataset.department || '').localeCompare(
            right.dataset.department || '',
            undefined,
            { numeric:true, sensitivity:'base' }
        );
    });

    departmentRows.forEach(function(row) {
        row.hidden = !filteredRows.includes(row);
    });
    filteredRows.forEach(function(row) {
        departmentReportBody.appendChild(row);
    });
    departmentReportBody.appendChild(noDepartmentMatches);
    noDepartmentMatches.hidden = filteredRows.length > 0 || departmentRows.length === 0;
    departmentResults.textContent =
        'Showing ' + filteredRows.length + ' of ' + departmentRows.length + ' departments';

    const activeFilters = [];
    if (searchText) activeFilters.push('Search: ' + departmentSearch.value.trim());
    if (placementValue) activeFilters.push(placementFilter.selectedOptions[0].text);
    if (documentsValue) activeFilters.push(documentsFilter.selectedOptions[0].text);
    if (sortValue !== 'name') activeFilters.push('Sorted by ' + departmentSort.selectedOptions[0].text.toLowerCase());
    document.getElementById('printFilterSummary').textContent =
        'Department report: ' + (activeFilters.length ? activeFilters.join(' · ') : 'All departments') +
        ' | Generated ' + new Date().toLocaleString();
}

function updateMonthlyTrend() {
    const monthCount = Number(document.getElementById('trendPeriod').value) || 12;
    accountCreationChart.data.labels = accountTrendLabels.slice(-monthCount);
    accountCreationChart.data.datasets.forEach(function(dataset, index) {
        dataset.data = accountTrendSeries[index].slice(-monthCount);
    });
    accountCreationChart.update();
}

const accountTrendLabels = accountCreationChart.data.labels.slice();
const accountTrendSeries = accountCreationChart.data.datasets.map(function(dataset) {
    return dataset.data.slice();
});

departmentSearch.addEventListener('input', updateDepartmentReport);
placementFilter.addEventListener('change', updateDepartmentReport);
documentsFilter.addEventListener('change', updateDepartmentReport);
departmentSort.addEventListener('change', updateDepartmentReport);
document.getElementById('trendPeriod').addEventListener('change', updateMonthlyTrend);
document.getElementById('resetReportFilters').addEventListener('click', function() {
    departmentSearch.value = '';
    placementFilter.value = '';
    documentsFilter.value = '';
    departmentSort.value = 'name';
    document.getElementById('trendPeriod').value = '12';
    updateDepartmentReport();
    updateMonthlyTrend();
});

document.getElementById('printReportBtn').addEventListener('click', function() {
    window.print();
});

document.getElementById('downloadCsvBtn').addEventListener('click', function() {
    const visibleRows = Array.from(
        departmentReportBody.querySelectorAll('tr[data-department-row]:not([hidden])')
    );
    const headers = Array.from(
        document.querySelectorAll('#departmentReportTable thead th')
    ).map(function(header) {
        return header.textContent.trim();
    });
    const csvCell = function(value) {
        let text = String(value).replace(/\r?\n/g, ' ').trim();
        if (/^[=+\-@]/.test(text)) text = "'" + text;
        return '"' + text.replace(/"/g, '""') + '"';
    };
    const csvRows = [headers.map(csvCell).join(',')];
    visibleRows.forEach(function(row) {
        const values = Array.from(row.querySelectorAll('td')).map(function(cell) {
            return cell.textContent.trim();
        });
        csvRows.push(values.map(csvCell).join(','));
    });

    const blob = new Blob(['\uFEFF' + csvRows.join('\r\n')], {
        type:'text/csv;charset=utf-8;'
    });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    const timestamp = new Date().toISOString().replace(/[:.]/g, '-');
    link.href = url;
    link.download = 'ojtrack-department-report-' + timestamp + '.csv';
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(function() {
        URL.revokeObjectURL(url);
    }, 1000);
});

updateDepartmentReport();
updateMonthlyTrend();

window.addEventListener('beforeprint', function() {
    [deploymentChart, documentsChart, departmentChart, accountCreationChart]
        .forEach(function(chart) { chart.resize(); });
});
window.addEventListener('afterprint', function() {
    [deploymentChart, documentsChart, departmentChart, accountCreationChart]
        .forEach(function(chart) { chart.resize(); });
});
</script>

<!-- EXPORT / PRINT SCRIPT (placed after charts) -->
<script>
/**
 * Export Report:
 * - creates a printable HTML in a new window with charts as images,
 * - includes a Download CSV button and Print button.
 */

(function(){
  // helper: escape HTML
  function escapeHtml(s) {
    if (!s) return '';
    return String(s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function canvasToImgHtml(canvas, fallbackText) {
    if (!canvas) return `<div style="font-style:italic;color:#666;padding:12px">${escapeHtml(fallbackText)}</div>`;
    try {
      const dataUrl = canvas.toDataURL('image/png', 1.0);
      return `<img src="${dataUrl}" style="max-width:100%;height:auto;border:1px solid #ddd;padding:8px;background:white" alt="chart image">`;
    } catch (e) {
      return `<div style="font-style:italic;color:#666;padding:12px">Chart image unavailable</div>`;
    }
  }

  function generateCSVFromTableEl(tableEl) {
    const headers = Array.from(tableEl.querySelectorAll('thead th')).map(h => h.textContent.trim());
    const rows = Array.from(tableEl.querySelectorAll('tbody tr')).filter(tr => !tr.hidden);
    const csv = [];
    csv.push(headers.map(h => `"${h.replace(/"/g,'""')}"`).join(','));
    rows.forEach(tr => {
      const cols = Array.from(tr.querySelectorAll('td')).map(td => `"${td.innerText.replace(/"/g,'""')}"`);
      csv.push(cols.join(','));
    });
    return csv.join('\r\n');
  }

  async function exportReport() {
    const headerEl = document.querySelector('.header');
    const cardsEl = document.querySelector('.cards');
    const tableContainer = document.querySelector('.table-container');
    const deploymentCanvas = document.getElementById('deploymentChart');
    const documentsCanvas = document.getElementById('documentsChart');
    const departmentCanvas = document.getElementById('departmentChart');
    const accountCreationCanvas = document.getElementById('accountCreationChart');
    const trendPeriodLabel = document.getElementById('trendPeriod').selectedOptions[0].text;

    if (!headerEl || !cardsEl || !tableContainer) {
      alert('Report contents not available for export.');
      return;
    }

    const deploymentImgHtml = canvasToImgHtml(deploymentCanvas, 'Deployment chart not available');
    const documentsImgHtml = canvasToImgHtml(documentsCanvas, 'Documents chart not available');
    const departmentImgHtml = canvasToImgHtml(departmentCanvas, 'Department chart not available');
    const accountCreationImgHtml = canvasToImgHtml(accountCreationCanvas, 'Account creation chart not available');

    const title = headerEl.querySelector('h1') ? headerEl.querySelector('h1').textContent.trim() : 'System Reports';
    const subtitle = headerEl.querySelector('p') ? headerEl.querySelector('p').textContent.trim() : '';
    const reportSummary = document.getElementById('printFilterSummary').textContent;
    const departmentSummary = document.getElementById('departmentResults').textContent;
    const now = new Date();
    const timestamp = now.toLocaleString();

    // clone cards and table so we can remove interactive elements
    const cardsHtml = cardsEl ? cardsEl.outerHTML : '';
    const tableClone = tableContainer.cloneNode(true);
    tableClone.querySelectorAll('a.btn').forEach(a => {
      const txt = a.textContent.trim();
      const span = document.createElement('span');
      span.textContent = txt;
      span.style.color = '#145214';
      a.parentNode.replaceChild(span, a);
    });

    // CSS optimized for print
    const exportCss = `
      body{font-family:Arial, Helvetica, sans-serif;color:#0f172a;padding:24px;background:white}
      @page{size:landscape;margin:12mm}
      .report-header{text-align:center;margin-bottom:18px}
      .report-title{font-size:28px;color:#145214;margin:6px 0}
      .report-sub{color:#444;margin-bottom:6px}
      .timestamp{color:#666;font-size:13px;margin-bottom:12px}
      .cards{display:flex;flex-wrap:wrap;gap:12px;margin-bottom:18px}
      .card{display:inline-flex;align-items:flex-start;gap:8px;flex:1 1 180px;min-width:180px;background:#f9fff9;border-radius:8px;padding:12px;border:1px solid #e6f4ea}
      .card-icon{display:inline-grid;place-items:center;flex:0 0 28px;width:28px;height:28px;border-radius:7px;color:#145214;background:#e9f6eb}
      .card-content{display:inline-block;min-width:0}
      .card-label{display:block;color:#526154;font-size:10px;font-weight:700}
      .card-value{display:block;margin-top:4px;color:#17251b;font-size:19px;font-weight:800}
      .card-note{display:block;margin-top:3px;color:#68756b;font-size:9px}
      .charts{display:flex;flex-wrap:wrap;gap:16px;margin-bottom:18px}
      .chart-box{flex:1 1 300px;background:#fff;padding:12px;border-radius:8px;border:1px solid #eee;text-align:center}
      .chart-box h4{margin:8px 0;color:#145214}
      .table-box{margin-top:10px}
      .table-note{margin:5px 0 9px;color:#526154;font-size:10px}
      .table-container{overflow:visible;border:1px solid #e4ebe5;border-radius:8px}
      table{width:100%;border-collapse:collapse}
      table th, table td{border:1px solid #eee;padding:8px;text-align:left;vertical-align:top;font-size:10px}
      thead th{background:#195b26;color:#fff}
      .export-actions{margin:14px 0 8px 0;display:flex;gap:8px;justify-content:flex-end}
      .btn-primary{background:#145214;color:#fff;padding:8px 12px;border-radius:6px;text-decoration:none;border:none;cursor:pointer}
      @media print { .export-actions{display:none} }
    `;

    const printable = `
      <!doctype html>
      <html>
      <head>
        <meta charset="utf-8">
        <title>Export - ${escapeHtml(title)}</title>
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
        <style>${exportCss}</style>
      </head>
      <body>
        <div class="report-header">
          <div class="report-title">${escapeHtml(title)}</div>
          <div class="report-sub">${escapeHtml(subtitle)}</div>
          <div class="timestamp">Generated: ${escapeHtml(timestamp)}</div>
        </div>

        <div class="cards">
          ${cardsHtml}
        </div>

        <div class="charts">
          <div class="chart-box">
            <h4>Student Placement Status</h4>
            ${deploymentImgHtml}
          </div>
          <div class="chart-box">
            <h4>Document Completion</h4>
            ${documentsImgHtml}
          </div>
          <div class="chart-box">
            <h4>Students by Department</h4>
            ${departmentImgHtml}
          </div>
          <div class="chart-box">
            <h4>Account Creation Trend (${escapeHtml(trendPeriodLabel)})</h4>
            ${accountCreationImgHtml}
          </div>
        </div>

        <div class="table-box">
          <h3 style="color:#145214;margin-bottom:8px">Department Summary</h3>
          <p class="table-note">${escapeHtml(reportSummary)} · ${escapeHtml(departmentSummary)}</p>
          ${tableClone.outerHTML}
        </div>

        <div class="export-actions">
          <button class="btn-primary" id="downloadCsvBtn">Download CSV</button>
          <button class="btn-primary" id="printBtn">Print / Save as PDF</button>
        </div>

        <script>
          function generateCSVFromTable(tableEl) {
            const rows = Array.from(tableEl.querySelectorAll('tbody tr')).filter(tr => !tr.hidden);
            const headers = Array.from(tableEl.querySelectorAll('thead th')).map(h => h.textContent.trim());
            const csvCell = value => {
              let text = String(value).replace(/\r?\n/g, ' ').trim();
              if (/^[=+\-@]/.test(text)) text = "'" + text;
              return '"' + text.replace(/"/g, '""') + '"';
            };
            const csv = [];
            csv.push(headers.map(csvCell).join(','));
            rows.forEach(tr => {
              const cols = Array.from(tr.querySelectorAll('td')).map(td => td.innerText);
              csv.push(cols.map(csvCell).join(','));
            });
            return csv.join('\\r\\n');
          }

          document.getElementById('downloadCsvBtn').addEventListener('click', function(){
            const table = document.querySelector('table');
            if (!table) return alert('Table not found');
            const csv = generateCSVFromTable(table);
            const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'ojtrack_report_${Date.now()}.csv';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
          });

          document.getElementById('printBtn').addEventListener('click', function(){ window.print(); });
        <\/script>
      </body>
      </html>
    `;

    const w = window.open('', '_blank');
    if (!w) {
      alert('Pop-up blocked. Please allow pop-ups for this site to export the report.');
      return;
    }
    w.opener = null;
    w.document.open();
    w.document.write(printable);
    w.document.close();
  } // end exportReport

  // wire button
  const exportBtn = document.getElementById('exportBtn');
  if (exportBtn && !exportBtn.dataset.exportHandlerBound) {
    exportBtn.dataset.exportHandlerBound = 'true';
    exportBtn.addEventListener('click', exportReport);
  }

})();
</script>
<script>
/**
 * Export Report with pop-up fallback.
 * - Attempts to open a new window with printable content.
 * - If blocked, replaces the current page body with printable content, calls print(), then reloads the page.
 */
(function(){
  function escapeHtml(s) {
    if (!s) return '';
    return String(s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function canvasToImgHtml(canvas, fallbackText) {
    if (!canvas) return `<div style="font-style:italic;color:#666;padding:12px">${escapeHtml(fallbackText)}</div>`;
    try {
      const dataUrl = canvas.toDataURL('image/png', 1.0);
      return `<img src="${dataUrl}" style="max-width:100%;height:auto;border:1px solid #ddd;padding:8px;background:white" alt="chart image">`;
    } catch (e) {
      return `<div style="font-style:italic;color:#666;padding:12px">Chart image unavailable</div>`;
    }
  }

  function exportReport() {
    const headerEl = document.querySelector('.header');
    const cardsEl = document.querySelector('.cards');
    const tableContainer = document.querySelector('.table-container');
    const deploymentCanvas = document.getElementById('deploymentChart');
    const documentsCanvas = document.getElementById('documentsChart');
    const departmentCanvas = document.getElementById('departmentChart');
    const accountCreationCanvas = document.getElementById('accountCreationChart');

    if (!headerEl || !cardsEl || !tableContainer) {
      alert('Report contents not available for export.');
      return;
    }

    const deploymentImgHtml = canvasToImgHtml(deploymentCanvas, 'Deployment chart not available');
    const documentsImgHtml = canvasToImgHtml(documentsCanvas, 'Documents chart not available');
    const departmentImgHtml = canvasToImgHtml(departmentCanvas, 'Department chart not available');
    const accountCreationImgHtml = canvasToImgHtml(accountCreationCanvas, 'Account creation chart not available');

    const title = headerEl.querySelector('h1') ? headerEl.querySelector('h1').textContent.trim() : 'System Reports';
    const subtitle = headerEl.querySelector('p') ? headerEl.querySelector('p').textContent.trim() : '';
    const now = new Date();
    const timestamp = now.toLocaleString();

    const cardsHtml = cardsEl ? cardsEl.outerHTML : '';
    const tableClone = tableContainer.cloneNode(true);
    tableClone.querySelectorAll('a.btn').forEach(a => {
      const txt = a.textContent.trim();
      const span = document.createElement('span');
      span.textContent = txt;
      span.style.color = '#145214';
      a.parentNode.replaceChild(span, a);
    });

    const exportCss = `
      body{font-family:Arial, Helvetica, sans-serif;color:#0f172a;padding:24px;background:white}
      .report-header{text-align:center;margin-bottom:18px}
      .report-title{font-size:28px;color:#145214;margin:6px 0}
      .report-sub{color:#444;margin-bottom:6px}
      .timestamp{color:#666;font-size:13px;margin-bottom:12px}
      .cards{display:flex;flex-wrap:wrap;gap:12px;margin-bottom:18px}
      .card{flex:1 1 220px;background:#f9fff9;border-radius:8px;padding:14px;border:1px solid #e6f4ea}
      .card h3{margin:0;color:#145214}
      .card p{margin:6px 0 0 0;font-size:20px;font-weight:700}
      .charts{display:flex;flex-wrap:wrap;gap:16px;margin-bottom:18px}
      .chart-box{flex:1 1 300px;background:#fff;padding:12px;border-radius:8px;border:1px solid #eee;text-align:center}
      .chart-box h4{margin:8px 0;color:#145214}
      .table-box{margin-top:10px}
      table{width:100%;border-collapse:collapse}
      table th, table td{border:1px solid #eee;padding:10px;text-align:left;vertical-align:top}
      thead th{background:#f4fff4;color:#145214}
      .export-actions{margin:14px 0 8px 0;display:flex;gap:8px;justify-content:flex-end}
      .btn-primary{background:#145214;color:#fff;padding:8px 12px;border-radius:6px;text-decoration:none;border:none;cursor:pointer}
      @media print { .export-actions{display:none} }
    `;

    const printable = `
      <!doctype html>
      <html>
      <head>
        <meta charset="utf-8">
        <title>Export - ${escapeHtml(title)}</title>
        <style>${exportCss}</style>
      </head>
      <body>
        <div class="report-header">
          <div class="report-title">${escapeHtml(title)}</div>
          <div class="report-sub">${escapeHtml(subtitle)}</div>
          <div class="timestamp">Generated: ${escapeHtml(timestamp)}</div>
        </div>

        <div class="cards">
          ${cardsHtml}
        </div>

        <div class="charts">
          <div class="chart-box">
            <h4>Deployment Status</h4>
            ${deploymentImgHtml}
          </div>
          <div class="chart-box">
            <h4>Documents Completion</h4>
            ${documentsImgHtml}
          </div>
          <div class="chart-box">
            <h4>Department Distribution</h4>
            ${departmentImgHtml}
          </div>
          <div class="chart-box">
            <h4>Account Creation Trend</h4>
            ${accountCreationImgHtml}
          </div>
        </div>

        <div class="table-box">
          <h3 style="color:#145214;margin-bottom:8px">Department Summary</h3>
          ${tableClone.outerHTML}
        </div>

        <div class="export-actions">
          <button class="btn-primary" id="downloadCsvBtn">Download CSV</button>
          <button class="btn-primary" id="printBtn">Print / Save as PDF</button>
        </div>

        <script>
          function generateCSVFromTable(tableEl) {
            const rows = Array.from(tableEl.querySelectorAll('tbody tr'));
            const headers = Array.from(tableEl.querySelectorAll('thead th')).map(h => h.textContent.trim());
            const csv = [];
            csv.push(headers.map(h => '"' + h.replace(/"/g,'""') + '"').join(','));
            rows.forEach(tr => {
              const cols = Array.from(tr.querySelectorAll('td')).map(td => '"' + td.innerText.replace(/"/g,'""') + '"');
              csv.push(cols.join(','));
            });
            return csv.join('\\r\\n');
          }

          document.getElementById('downloadCsvBtn').addEventListener('click', function(){
            const table = document.querySelector('table');
            if (!table) return alert('Table not found');
            const csv = generateCSVFromTable(table);
            const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'ojtrack_report_${Date.now()}.csv';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
          });

          document.getElementById('printBtn').addEventListener('click', function(){ window.print(); });
        <\/script>
      </body>
      </html>
    `;

    // Try new window first
    const w = window.open('', '_blank', 'noopener,noreferrer');

    if (w) {
      // Success: write printable to new window
      w.document.open();
      w.document.write(printable);
      w.document.close();
      return;
    }

    // Fallback: replace current body, print, then reload to restore original page
    const originalBody = document.body.innerHTML;
    const originalTitle = document.title;
    document.title = `Export - ${title}`;
    document.body.innerHTML = printable;

    // wait a tick to let DOM render, then print and reload
    setTimeout(() => {
      window.print();
      // restore by reloading the page (simpler and reliable)
      window.location.reload();
    }, 250);
  } // end exportReport

  // wire button
  const exportBtn = document.getElementById('exportBtn');
  if (exportBtn && !exportBtn.dataset.exportHandlerBound) {
    exportBtn.dataset.exportHandlerBound = 'true';
    exportBtn.addEventListener('click', exportReport);
  }
})();
</script>
</body>
</html>