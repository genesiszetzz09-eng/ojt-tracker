<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../db_connect.php';

if (!isset($_SESSION['adviser'], $_SESSION['department'])) {
    header('Location: adviserlogin.php');
    exit();
}

$department = trim((string)$_SESSION['department']);
$companies = [];
$allowedCompanyKeys = [];
$companyNamesByStudentMongoId = [];
$companyNewestOrder = 0;
$loadError = '';
$companyStudentLimit = 5;

function companyMonitoringClean($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function companyMonitoringValue(array $data, array $fields): string
{
    foreach ($fields as $field) {
        if (isset($data[$field]) && trim((string)$data[$field]) !== '') {
            return trim((string)$data[$field]);
        }
    }

    return '';
}

function companyMonitoringKey(string $companyName): string
{
    $companyName = trim($companyName);

    return function_exists('mb_strtolower')
        ? mb_strtolower($companyName, 'UTF-8')
        : strtolower($companyName);
}

try {
    $studentsCollection = getStudentsCollection();
    $deploymentsCollection = $conn->selectCollection('deployments');
    $companiesCollection = $conn->selectCollection('company');

    $companyFilter = [];
    if ($department !== '') {
        $companyFilter['department'] = new MongoDB\BSON\Regex(
            '^' . preg_quote($department, '/') . '$',
            'i'
        );
    }

    $companyCursor = $companiesCollection->find(
        $companyFilter,
        ['sort' => ['_id' => -1]]
    );

    $globalCompanyStudentIds = [];
    foreach ($companyCursor as $companyDoc) {
        $companyRecord = (array)$companyDoc;
        $companyName = companyMonitoringValue($companyRecord, [
            'name',
            'company_name'
        ]);

        if ($companyName === '') {
            continue;
        }

        $companyKey = companyMonitoringKey($companyName);
        $allowedCompanyKeys[$companyKey] = true;
        $companies[$companyKey] = [
            'name' => $companyName,
            'students' => [],
            'capacity_count' => 0,
            'newest_order' => $companyNewestOrder++
        ];

        $assignedStudentMongoId = $companyRecord['student_id'] ?? null;
        if ($assignedStudentMongoId instanceof MongoDB\BSON\ObjectId) {
            $assignedStudentMongoId = (string)$assignedStudentMongoId;
            $companyNamesByStudentMongoId[$assignedStudentMongoId] = $companyName;
        }
    }

    $studentFilter = [];
    if ($department !== '') {
        $studentFilter['department'] = new MongoDB\BSON\Regex(
            '^' . preg_quote($department, '/') . '$',
            'i'
        );
    }

    $students = [];
    $studentCursor = $studentsCollection->find($studentFilter, [
        'sort' => [
            'last_name' => 1,
            'first_name' => 1
        ]
    ]);

    foreach ($studentCursor as $studentDoc) {
        $student = json_decode(
            json_encode($studentDoc, JSON_INVALID_UTF8_SUBSTITUTE),
            true
        );

        if (is_array($student)) {
            $studentMongoId = isset($studentDoc['_id'])
                ? (string)$studentDoc['_id']
                : '';
            if ($studentMongoId !== '') {
                $student['_mongo_id'] = $studentMongoId;
            }
            $students[] = $student;
        }
    }

    $deploymentByStudent = [];
    $deploymentCursor = $deploymentsCollection->find([], [
        'sort' => ['_id' => -1]
    ]);

    foreach ($deploymentCursor as $deploymentDoc) {
        $deployment = json_decode(
            json_encode($deploymentDoc, JSON_INVALID_UTF8_SUBSTITUTE),
            true
        );

        if (!is_array($deployment)) {
            continue;
        }

        $deploymentCompanyName = companyMonitoringValue($deployment, [
            'company_name',
            'ojt_company',
            'ojt_company_name',
            'company'
        ]);

        $deploymentStudentId = companyMonitoringValue($deployment, [
            'student_number',
            'student_id',
            'studentId',
            'studentID',
            'id_number',
            'school_id'
        ]);

        $studentKey = strtolower($deploymentStudentId);
        if ($studentKey !== '' && !isset($deploymentByStudent[$studentKey])) {
            $deploymentByStudent[$studentKey] = $deployment;
        }

    }

    foreach ($deploymentByStudent as $studentKey => $deployment) {
        $status = strtolower(trim(companyMonitoringValue($deployment, ['status'])));
        if (!in_array($status, ['', 'pending', 'approved', 'deployed'], true)) {
            continue;
        }

        $deploymentCompanyName = companyMonitoringValue($deployment, [
            'company_name',
            'ojt_company',
            'ojt_company_name',
            'company'
        ]);

        if ($deploymentCompanyName !== '') {
            $companyKey = companyMonitoringKey($deploymentCompanyName);
            if (!isset($allowedCompanyKeys[$companyKey])) {
                continue;
            }

            $globalCompanyStudentIds[$companyKey][$studentKey] = true;
        }
    }

    foreach ($students as $student) {
        $studentId = companyMonitoringValue($student, [
            'student_number',
            'student_id',
            'studentId',
            'studentID',
            'id_number',
            'school_id',
            'id'
        ]);

        $studentKey = strtolower($studentId);
        $deployment = $studentKey !== ''
            ? ($deploymentByStudent[$studentKey] ?? [])
            : [];

        $deploymentStatus = strtolower(trim(companyMonitoringValue($deployment, ['status'])));
        $deploymentIsActive = $deployment === [] ||
            in_array($deploymentStatus, ['', 'pending', 'approved', 'deployed'], true);

        $companyName = $deploymentIsActive ? companyMonitoringValue($deployment, [
            'company_name',
            'ojt_company',
            'ojt_company_name',
            'company'
        ]) : '';

        if ($companyName === '' && $deploymentIsActive) {
            $companyName = companyMonitoringValue($student, [
                'ojt_company',
                'ojt_company_name',
                'company_name',
                'company'
            ]);
        }

        if ($companyName === '' && $deploymentIsActive) {
            $studentMongoId = companyMonitoringValue($student, ['_mongo_id']);
            $companyName = $companyNamesByStudentMongoId[$studentMongoId] ?? '';
        }

        if ($companyName === '') {
            continue;
        }

        $companyKey = companyMonitoringKey($companyName);

        if (!isset($allowedCompanyKeys[$companyKey])) {
            continue;
        }

        $firstName = companyMonitoringValue($student, ['first_name', 'firstname', 'firstName']);
        $middleName = companyMonitoringValue($student, ['middle_name', 'middlename', 'middleName']);
        $lastName = companyMonitoringValue($student, ['last_name', 'lastname', 'lastName']);
        $fullName = trim($firstName . ' ' . $middleName . ' ' . $lastName);
        if ($fullName === '') {
            $fullName = companyMonitoringValue($student, ['full_name', 'fullname', 'name']);
        }

        $companies[$companyKey]['students'][] = [
            'id' => $studentId,
            'name' => $fullName !== '' ? $fullName : 'Name not provided',
            'department' => companyMonitoringValue($student, ['department']),
            'program' => companyMonitoringValue($student, ['academic_program', 'program', 'course']),
            'section' => companyMonitoringValue($student, ['section']),
            'status' => $deploymentStatus === 'deployed' ||
                strtolower(companyMonitoringValue($student, ['ojt_status'])) === 'deployed'
                    ? 'Deployed'
                    : 'Not Deployed'
        ];
    }

    foreach ($companies as $companyKey => &$company) {
        $deploymentCount = count($globalCompanyStudentIds[$companyKey] ?? []);
        $company['capacity_count'] = max($deploymentCount, count($company['students']));
    }
    unset($company);

    uasort($companies, static function (array $a, array $b): int {
        return strcasecmp($a['name'], $b['name']);
    });
} catch (Throwable $e) {
    error_log('Adviser company monitoring load error: ' . $e->getMessage());
    $loadError = 'Company monitoring information could not be loaded. Please refresh the page or try again later.';
    $companies = [];
}

$totalCompanyStudents = 0;
$fullCompanyCount = 0;
foreach ($companies as $company) {
    $totalCompanyStudents += (int)$company['capacity_count'];
    if ((int)$company['capacity_count'] >= $companyStudentLimit) {
        $fullCompanyCount++;
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Company Monitoring | OJTRACK Adviser</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: Inter, system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
        }

        :root {
            --green-dark: #145214;
            --green: #1f7a1f;
            --background: #f4f8f5;
            --text-dark: #1f2937;
            --text-muted: #6b7280;
            --border: #e5e7eb;
            --shadow: 0 8px 25px rgba(20,82,20,.08);
        }

        body {
            min-height: 100vh;
            background: linear-gradient(135deg, #edf8ef 0%, #f7fbf8 50%, #eef7f0 100%);
            color: var(--text-dark);
        }

        .main {
            width: calc(100% - 260px);
            min-height: 100vh;
            margin-left: 260px;
            padding: 35px 40px;
        }

        .page-header,
        .summary-card,
        .company-list {
            background: #fff;
            border: 1px solid rgba(20,82,20,.06);
            border-radius: 18px;
            box-shadow: var(--shadow);
        }

        .page-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 22px;
            padding: 24px 26px;
        }

        .page-header h1 {
            margin-bottom: 6px;
            color: var(--green-dark);
            font-size: 26px;
            font-weight: 800;
        }

        .page-header p,
        .section-heading p {
            color: var(--text-muted);
            font-size: 14px;
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
            margin-bottom: 22px;
        }

        .summary-card {
            display: flex;
            align-items: center;
            gap: 16px;
            min-height: 112px;
            padding: 20px 24px;
        }

        .summary-icon {
            display: grid;
            width: 50px;
            height: 50px;
            place-items: center;
            flex-shrink: 0;
            border-radius: 15px;
            background: #eaf7ec;
            color: var(--green);
            font-size: 20px;
        }

        .summary-card span {
            display: block;
            margin-bottom: 4px;
            color: var(--text-muted);
            font-size: 13px;
            font-weight: 700;
        }

        .summary-card strong {
            color: var(--green-dark);
            font-size: 27px;
            line-height: 1;
        }

        .summary-card.capacity-summary .summary-icon {
            background: #fff0f0;
            color: #b42323;
        }

        .summary-card.capacity-summary strong {
            color: #b42323;
        }

        .company-list {
            overflow: hidden;
        }

        .section-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 18px;
            padding: 23px 25px;
            border-bottom: 1px solid var(--border);
        }

        .section-heading h2 {
            margin-bottom: 5px;
            color: var(--green-dark);
            font-size: 19px;
        }

        .search-box {
            display: flex;
            align-items: center;
            gap: 10px;
            flex: 1;
            min-width: 0;
            min-height: 44px;
            padding: 0 14px;
            border: 1px solid var(--border);
            border-radius: 11px;
            color: var(--text-muted);
            background: #fbfdfb;
        }

        .search-box:focus-within {
            border-color: #69ad72;
            box-shadow: 0 0 0 3px rgba(31,122,31,.1);
        }

        .search-box input {
            width: 100%;
            border: 0;
            outline: 0;
            background: transparent;
            color: var(--text-dark);
            font-size: 14px;
        }

        .list-controls {
            display: flex;
            align-items: center;
            gap: 10px;
            width: min(100%, 450px);
            flex-shrink: 0;
        }

        .sort-dropdown {
            position: relative;
            width: 130px;
            flex-shrink: 0;
        }

        .sort-trigger {
            display: flex;
            width: 100%;
            min-height: 44px;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding: 0 14px;
            border: 1px solid #cfe8cf;
            border-radius: 10px;
            background: #eaf6ea;
            color: #145214;
            font-size: 13px;
            font-weight: 800;
            cursor: pointer;
            transition: .2s ease;
        }

        .sort-trigger:hover,
        .sort-trigger:focus-visible {
            border-color: #69ad72;
            background: #dff1df;
            box-shadow: 0 0 0 3px rgba(31,122,31,.1);
            outline: none;
        }

        .sort-trigger[aria-expanded="true"] {
            border-radius: 10px 10px 0 0;
        }

        .sort-options {
            position: absolute;
            z-index: 10;
            top: calc(100% - 1px);
            right: 0;
            left: 0;
            padding: 5px;
            border: 1px solid #cfe8cf;
            border-top: 0;
            border-radius: 0 0 10px 10px;
            background: #fff;
            box-shadow: 0 10px 24px rgba(16,24,40,.14);
        }

        .sort-options[hidden] {
            display: none;
        }

        .sort-option {
            width: 100%;
            padding: 10px 9px;
            border: 0;
            border-radius: 7px;
            background: transparent;
            color: #145214;
            text-align: left;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }

        .sort-option:hover,
        .sort-option:focus-visible {
            background: #eaf6ea;
            outline: none;
        }

        .company-rows {
            padding: 14px;
        }

        .company-item {
            overflow: hidden;
            margin-bottom: 10px;
            border: 1px solid #e7eee8;
            border-radius: 13px;
            background: #fff;
            transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease;
        }

        .company-item:last-child {
            margin-bottom: 0;
        }

        .company-item:hover,
        .company-item.is-open {
            border-color: #b8d9bc;
            box-shadow: 0 6px 18px rgba(20,82,20,.07);
        }

        .company-toggle {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto auto;
            align-items: center;
            gap: 18px;
            width: 100%;
            min-height: 76px;
            padding: 15px 19px;
            border: 0;
            background: #fff;
            color: inherit;
            text-align: left;
            cursor: pointer;
            transition: background .2s ease;
        }

        .company-toggle:hover,
        .company-toggle:focus-visible {
            background: #f8fcf8;
        }

        .company-toggle:focus-visible {
            outline: 3px solid rgba(31,122,31,.24);
            outline-offset: -3px;
        }

        .company-name {
            display: flex;
            align-items: center;
            gap: 13px;
            min-width: 0;
            color: var(--green-dark);
            font-size: 15px;
            font-weight: 800;
        }

        .company-icon {
            display: grid;
            width: 42px;
            height: 42px;
            place-items: center;
            flex-shrink: 0;
            border-radius: 12px;
            background: #edf8ef;
            color: var(--green);
        }

        .company-name-text {
            overflow-wrap: anywhere;
        }

        .student-count {
            min-width: 104px;
            padding: 8px 12px;
            border-radius: 999px;
            background: #edf8ef;
            color: var(--green-dark);
            font-size: 12px;
            font-weight: 800;
            text-align: center;
            white-space: nowrap;
        }

        .company-item.at-capacity {
            border-color: #efb6b6;
            background: #fffafa;
        }

        .company-item.at-capacity:hover,
        .company-item.at-capacity.is-open {
            border-color: #df7777;
            box-shadow: 0 6px 18px rgba(153, 27, 27, .12);
        }

        .company-item.at-capacity .company-icon {
            background: #fff0f0;
            color: #b42323;
        }

        .company-item.at-capacity .company-name {
            color: #942222;
        }

        .student-count.at-capacity {
            background: #b42323;
            color: #fff;
        }

        .company-chevron {
            color: var(--green);
            transition: transform .22s ease;
        }

        .company-toggle[aria-expanded="true"] .company-chevron {
            transform: rotate(180deg);
        }

        .company-students {
            padding: 0 18px 18px 74px;
        }

        .student-table-wrap {
            overflow-x: auto;
            border: 1px solid #e8eee8;
            border-radius: 10px;
        }

        .student-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
            text-align: left;
        }

        .student-table th {
            padding: 12px 14px;
            background: #f3f8f3;
            color: #536653;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .04em;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .student-table td {
            padding: 13px 14px;
            border-top: 1px solid #edf1ed;
            color: #39443a;
        }

        .student-table tbody tr:hover {
            background: #fbfdfb;
        }

        .student-id {
            color: var(--green-dark);
            font-weight: 800;
            white-space: nowrap;
        }

        .status-label {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 800;
            white-space: nowrap;
        }

        .status-label.deployed {
            background: #e4f7e6;
            color: #24752d;
        }

        .status-label.not-deployed {
            background: #fff7df;
            color: #8a5a00;
        }

        .empty-state {
            padding: 48px 20px;
            color: var(--text-muted);
            text-align: center;
        }

        .empty-state i {
            margin-bottom: 12px;
            color: #9abb9d;
            font-size: 30px;
        }

        .empty-state h3 {
            margin-bottom: 7px;
            color: var(--green-dark);
            font-size: 17px;
        }

        .error-message {
            margin-bottom: 20px;
            padding: 15px 18px;
            border: 1px solid #f1c3c3;
            border-radius: 12px;
            background: #fff4f4;
            color: #922c2c;
            font-weight: 700;
        }

        @media (max-width: 900px) {
            .main {
                padding: 28px 24px;
            }
        }

        @media (max-width: 700px) {
            .main {
                width: 100%;
                margin-left: 0;
                padding: 22px 16px;
            }

            .page-header,
            .section-heading {
                align-items: flex-start;
                flex-direction: column;
            }

            .summary-grid {
                grid-template-columns: 1fr;
                gap: 12px;
            }

            .page-header h1 {
                font-size: 22px;
            }

            .search-box {
                width: 100%;
            }

            .list-controls {
                width: 100%;
            }

            .sort-dropdown {
                width: 125px;
            }

            .company-toggle {
                grid-template-columns: minmax(0, 1fr) auto;
                gap: 10px;
                padding: 14px;
            }

            .company-name {
                font-size: 14px;
            }

            .student-count {
                grid-column: 1;
                grid-row: 2;
                justify-self: start;
                margin-left: 55px;
            }

            .company-chevron {
                grid-column: 2;
                grid-row: 1 / span 2;
            }

            .company-students {
                padding: 0 12px 14px;
            }
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/adviser_sidebar.php'; ?>

    <main class="main">
        <header class="page-header">
            <div>
                <h1>Company Monitoring</h1>
                <p>View OJT companies and the students assigned to each one.</p>
            </div>
        </header>

        <?php if ($loadError !== ''): ?>
            <div class="error-message" role="alert">
                <?= companyMonitoringClean($loadError) ?>
            </div>
        <?php endif; ?>

        <section class="summary-grid" aria-label="Company monitoring totals">
            <article class="summary-card">
                <div class="summary-icon" aria-hidden="true">
                    <i class="fa-solid fa-user-group"></i>
                </div>
                <div>
                    <span>Active students assigned</span>
                    <strong><?= $totalCompanyStudents ?></strong>
                </div>
            </article>
            <article class="summary-card capacity-summary">
                <div class="summary-icon" aria-hidden="true">
                    <i class="fa-solid fa-building-circle-exclamation"></i>
                </div>
                <div>
                    <span>Companies at capacity</span>
                    <strong><?= $fullCompanyCount ?></strong>
                </div>
            </article>
        </section>

        <section class="company-list" aria-labelledby="companyListTitle">
            <div class="section-heading">
                <div>
                    <h2 id="companyListTitle">Companies and Students</h2>
                    <p>Select a company to view its assigned students.</p>
                </div>
                <div class="list-controls">
                    <label class="search-box">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" id="companySearch" placeholder="Search companies or students..." autocomplete="off">
                    </label>
                    <div class="sort-dropdown">
                        <button
                            type="button"
                            id="sortButton"
                            class="sort-trigger"
                            aria-haspopup="true"
                            aria-expanded="false"
                            aria-controls="companySortOptions"
                        >
                            Sort
                            <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                        </button>
                        <div
                            id="companySortOptions"
                            class="sort-options"
                            role="group"
                            aria-label="Sort companies"
                            hidden
                        >
                            <button type="button" class="sort-option" data-sort-mode="newest">From Newest User</button>
                            <button type="button" class="sort-option" data-sort-mode="az">A-Z</button>
                        </div>
                    </div>
                </div>
            </div>
            <div class="company-rows" id="companyRows">
                <?php if ($loadError === '' && empty($companies)): ?>
                    <div class="empty-state">
                        <i class="fa-solid fa-building-circle-exclamation" aria-hidden="true"></i>
                        <h3>No assigned companies yet</h3>
                        <p>Company assignments for students in your department will appear here.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($companies as $index => $company): ?>
                        <?php $panelId = 'company-students-' . $index; ?>
                        <?php
                        $capacityCount = (int)$company['capacity_count'];
                        $atCapacity = $capacityCount >= $companyStudentLimit;
                        ?>
                        <article
                            class="company-item<?= $atCapacity ? ' at-capacity' : '' ?>"
                            data-newest-order="<?= (int)$company['newest_order'] ?>"
                        >
                            <button
                                type="button"
                                class="company-toggle"
                                aria-expanded="false"
                                aria-controls="<?= companyMonitoringClean($panelId) ?>"
                                aria-label="<?= companyMonitoringClean($company['name']) ?>, <?= $capacityCount ?> of <?= $companyStudentLimit ?> student places used<?= $atCapacity ? ', limit reached' : '' ?>. Expand student list."
                            >
                                <span class="company-name">
                                    <span class="company-icon" aria-hidden="true"><i class="fa-solid fa-building"></i></span>
                                    <span class="company-name-text"><?= companyMonitoringClean($company['name']) ?></span>
                                </span>
                                <span class="student-count<?= $atCapacity ? ' at-capacity' : '' ?>">
                                    <?= $capacityCount ?> / <?= $companyStudentLimit ?>
                                    <?= $atCapacity ? ' • LIMIT REACHED' : ' students' ?>
                                </span>
                                <i class="fa-solid fa-chevron-down company-chevron" aria-hidden="true"></i>
                            </button>

                            <div class="company-students" id="<?= companyMonitoringClean($panelId) ?>" hidden>
                                <div class="student-table-wrap">
                                    <table class="student-table">
                                        <thead>
                                            <tr>
                                                <th scope="col">Student Number</th>
                                                <th scope="col">Name</th>
                                                <th scope="col">Department</th>
                                                <th scope="col">Program</th>
                                                <th scope="col">Section</th>
                                                <th scope="col">Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($company['students'] as $assignedStudent): ?>
                                                <?php
                                                $isDeployed = $assignedStudent['status'] === 'Deployed';
                                                ?>
                                                <tr>
                                                    <td class="student-id"><?= companyMonitoringClean($assignedStudent['id'] ?: 'N/A') ?></td>
                                                    <td><?= companyMonitoringClean($assignedStudent['name']) ?></td>
                                                    <td><?= companyMonitoringClean($assignedStudent['department'] ?: 'Not provided') ?></td>
                                                    <td><?= companyMonitoringClean($assignedStudent['program'] ?: 'Not provided') ?></td>
                                                    <td><?= companyMonitoringClean($assignedStudent['section'] ?: 'Not provided') ?></td>
                                                    <td>
                                                        <span class="status-label <?= $isDeployed ? 'deployed' : 'not-deployed' ?>" aria-label="OJT status: <?= companyMonitoringClean($assignedStudent['status']) ?>">
                                                            <?= companyMonitoringClean($assignedStudent['status']) ?>
                                                        </span>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <script>
        (function () {
            const companyRows = document.getElementById('companyRows');
            const searchInput = document.getElementById('companySearch');
            const sortButton = document.getElementById('sortButton');
            const sortOptions = document.getElementById('companySortOptions');
            if (!companyRows || !searchInput || !sortButton || !sortOptions) return;

            companyRows.addEventListener('click', function (event) {
                const toggle = event.target.closest('.company-toggle');
                if (!toggle) return;

                const panel = document.getElementById(toggle.getAttribute('aria-controls'));
                if (!panel) return;

                const isExpanded = toggle.getAttribute('aria-expanded') === 'true';
                toggle.setAttribute('aria-expanded', isExpanded ? 'false' : 'true');
                panel.hidden = isExpanded;
                toggle.closest('.company-item').classList.toggle('is-open', !isExpanded);
            });

            searchInput.addEventListener('input', function () {
                const query = searchInput.value.trim().toLocaleLowerCase();
                companyRows.querySelectorAll('.company-item').forEach(function (item) {
                    item.hidden = query !== '' && !item.textContent.toLocaleLowerCase().includes(query);
                });
            });

            function closeSortOptions() {
                    sortOptions.hidden = true;
                    sortButton.setAttribute('aria-expanded', 'false');
            }

            sortButton.addEventListener('click', function () {
                    const isOpen = sortButton.getAttribute('aria-expanded') === 'true';
                    sortButton.setAttribute('aria-expanded', String(!isOpen));
                    sortOptions.hidden = isOpen;
            });

            sortOptions.querySelectorAll('[data-sort-mode]').forEach(function (option) {
                    option.addEventListener('click', function () {
                        const items = Array.from(companyRows.querySelectorAll('.company-item'));
                        const sortMode = option.dataset.sortMode;

                        items.sort(function (firstItem, secondItem) {
                            if (sortMode === 'az') {
                                const firstName = firstItem.querySelector('.company-name-text').textContent.trim();
                                const secondName = secondItem.querySelector('.company-name-text').textContent.trim();
                                return firstName.localeCompare(secondName, undefined, { sensitivity: 'base' });
                            }

                            return Number(firstItem.dataset.newestOrder) - Number(secondItem.dataset.newestOrder);
                        });

                        items.forEach(function (item) {
                            companyRows.appendChild(item);
                        });

                        closeSortOptions();
                        sortButton.focus();
                    });
            });

            document.addEventListener('click', function (event) {
                    if (!event.target.closest('.sort-dropdown') && !sortOptions.hidden) {
                        closeSortOptions();
                    }
            });

            sortButton.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape' && !sortOptions.hidden) {
                        closeSortOptions();
                    }
            });
        })();
    </script>
</body>
</html>
