<?php
session_start();
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../admin_access.php';

if (!isset($_SESSION['admin'])) {
    header('Location: ../main_login.php');
    exit();
}
enforceSippCoordinatorPageAccess();

$reportDefinitions = [
    'students' => [
        'title' => 'Student Masterlist',
        'description' => 'Student roster for SIPP coordination and placement follow-up.'
    ],
    'companies' => [
        'title' => 'OJT Company Deployment Report',
        'description' => 'Company contacts and students currently deployed at each OJT host.'
    ],
    'documents' => [
        'title' => 'Document Compliance Report',
        'description' => 'Student document completion and review status.'
    ]
];

$reportType = (string)($_GET['type'] ?? 'students');
if (!isset($reportDefinitions[$reportType])) {
    $reportType = 'students';
}

$selectedProgram = trim((string)($_GET['program'] ?? ''));
$selectedStatus = trim((string)($_GET['status'] ?? ''));
$searchQuery = trim((string)($_GET['q'] ?? ''));
$programOptions = [];
$statusOptions = [];
$reportRows = [];
$companyStudentRecords = [];
$companyChartData = [
    'months' => ['labels' => [], 'counts' => []],
    'companies' => ['labels' => [], 'counts' => []],
    'undated' => 0
];
$companyCount = 0;
$deployedStudentCount = 0;
$pageError = '';

function reportEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function reportIsComplete($value): bool
{
    return in_array($value, [1, '1', true, 'true', 'yes'], true);
}

function reportText($document, array $fields, string $default = ''): string
{
    foreach ($fields as $field) {
        if (isset($document[$field]) && trim((string)$document[$field]) !== '') {
            return trim((string)$document[$field]);
        }
    }
    return $default;
}

function reportMonthKey($value): string
{
    if ($value instanceof MongoDB\BSON\UTCDateTime) {
        return $value->toDateTime()->format('Y-m');
    }
    if ($value instanceof DateTimeInterface) {
        return $value->format('Y-m');
    }
    if (is_string($value) && trim($value) !== '') {
        $timestamp = strtotime($value);
        return $timestamp === false ? '' : date('Y-m', $timestamp);
    }
    return '';
}

try {
    $studentsCollection = getStudentsCollection();
    $programCatalog = $conn->selectCollection('programs');
    foreach ($programCatalog->find(
        ['owner_id' => currentAdminCatalogOwnerId()],
        ['projection' => ['name' => 1, 'program_name' => 1]]
    ) as $programRecord) {
        $programName = reportText($programRecord, ['name', 'program_name']);
        if ($programName !== '') {
            $programOptions[$programName] = true;
        }
    }

    $cursor = $studentsCollection->find(
        combineAdminStudentFilter([]),
        ['sort' => ['last_name' => 1, 'first_name' => 1]]
    );

    foreach ($cursor as $student) {
        $studentId = reportText($student, ['student_number', 'student_id', 'studentId', 'studentID', 'id'], 'N/A');
        $firstName = reportText($student, ['first_name', 'firstname', 'firstName']);
        $lastName = reportText($student, ['last_name', 'lastname', 'lastName']);
        $studentName = trim($firstName . ' ' . $lastName);
        if ($studentName === '') {
            $studentName = reportText($student, ['full_name', 'fullname', 'name'], 'Unnamed Student');
        }

        $department = reportText($student, ['department', 'dept'], 'Not assigned');
        $program = reportText($student, ['academic_program', 'program', 'course'], 'Not recorded');
        $major = reportText($student, ['major', 'specialization', 'concentration'], 'Not recorded');
        $section = reportText($student, ['section'], 'Not recorded');
        $company = reportText($student, ['company_name', 'ojt_company', 'company', 'deployment_company'], 'Not assigned');
        $accountStatus = reportText($student, ['status', 'account_status'], 'Active');
        $approvalStatus = strtolower(reportText($student, ['documents_approval_status'], 'pending'));
        $documentsComplete = reportIsComplete($student['documents_complete'] ?? false);

        if ($documentsComplete && $approvalStatus === 'approved') {
            $documentStatus = 'Complete';
        } elseif (in_array($approvalStatus, ['rejected', 'revision', 'needs revision'], true)) {
            $documentStatus = 'Needs revision';
        } elseif ($documentsComplete) {
            $documentStatus = 'Awaiting review';
        } else {
            $documentStatus = 'Incomplete';
        }

        $programOptions[$program] = true;
        $statusValue = $reportType === 'companies'
            ? 'Deployed'
            : ($reportType === 'documents' ? $documentStatus : $accountStatus);
        $statusValue = (string)$statusValue;
        $statusOptions[$statusValue] = true;

        if ($reportType === 'companies') {
            $identifiers = [];
            foreach (['student_id', 'student_number', 'studentId', 'studentID', 'id_number', 'school_id', 'id'] as $identifierField) {
                $identifier = reportText($student, [$identifierField]);
                if ($identifier !== '') {
                    $identifiers[$identifier] = true;
                }
            }
            $mongoStudentId = $student['_id'] ?? null;
            if ($mongoStudentId !== null) {
                $identifiers[(string)$mongoStudentId] = true;
            }
            $primaryIdentifier = $studentId;
            foreach ($identifiers as $identifier => $_present) {
                $primaryIdentifier = $identifier;
                break;
            }
            $studentDeploymentStatuses = [
                strtolower(reportText($student, ['ojt_status'])),
                strtolower(reportText($student, ['deployment_status'])),
                strtolower(reportText($student, ['status']))
            ];
            $companyStudentRecords[] = [
                'identifiers' => array_keys($identifiers),
                'mongo_id' => $mongoStudentId,
                'student_id' => $studentId,
                'key' => strtolower((string)$primaryIdentifier),
                'name' => $studentName,
                'department' => $department,
                'program' => $program,
                'is_deployed' => in_array('deployed', $studentDeploymentStatuses, true),
                'company_name' => reportText($student, ['company_name', 'ojt_company', 'company', 'deployment_company']),
                'company_address' => reportText($student, ['company_address', 'address_company']),
                'company_contact' => reportText($student, ['company_contact', 'company_phone']),
                'contact_person' => reportText($student, ['contact_person', 'company_contact_person']),
                'deployed_at' => $student['deployed_at'] ?? $student['ojt_approval_date'] ?? null
            ];
        }

        if ($selectedProgram !== '' && $program !== $selectedProgram) {
            continue;
        }
        if ($selectedStatus !== '' && $statusValue !== $selectedStatus) {
            continue;
        }
        if ($searchQuery !== '' && $reportType !== 'companies') {
            $searchable = strtolower(implode(' ', [$studentId, $studentName, $department, $program, $major, $section, $company]));
            if (strpos($searchable, strtolower($searchQuery)) === false) {
                continue;
            }
        }

        if ($reportType === 'documents') {
            $reportRows[] = [$studentId, $studentName, $department, $program, $documentStatus, ucfirst($approvalStatus)];
        } elseif ($reportType === 'students') {
            $reportRows[] = [$studentId, $studentName, $department, $program, $major, $section, $accountStatus];
        }
    }

    if ($reportType === 'companies') {
        $reportRows = [];
        $studentByDeploymentId = [];
        $deploymentQueryIds = [];
        foreach ($companyStudentRecords as $studentRecord) {
            foreach ($studentRecord['identifiers'] as $identifier) {
                $studentByDeploymentId[$identifier] = $studentRecord;
                $studentByDeploymentId[strtolower($identifier)] = $studentRecord;
                $deploymentQueryIds[$identifier] = $identifier;
                if (ctype_digit((string)$identifier)) {
                    $deploymentQueryIds['numeric:' . $identifier] = (int)$identifier;
                }
            }
            if ($studentRecord['mongo_id'] instanceof MongoDB\BSON\ObjectId) {
                $mongoIdKey = 'objectid:' . (string)$studentRecord['mongo_id'];
                $deploymentQueryIds[$mongoIdKey] = $studentRecord['mongo_id'];
            }
        }

        $deployedAssignments = [];
        if ($deploymentQueryIds !== []) {
            $identifierClauses = [];
            foreach (['student_id', 'student_mongo_id', 'student_number', 'studentId', 'studentID'] as $field) {
                $identifierClauses[] = [$field => ['$in' => array_values($deploymentQueryIds)]];
            }
            $deploymentCursor = $conn->selectCollection('deployments')->find(
                ['$or' => $identifierClauses],
                ['sort' => ['approved_at' => -1, 'deployed_at' => -1, 'updated_at' => -1, '_id' => -1]]
            );

            foreach ($deploymentCursor as $deployment) {
                $deploymentStudentId = reportText($deployment, ['student_id', 'student_mongo_id', 'student_number', 'studentId', 'studentID']);
                $studentRecord = $studentByDeploymentId[$deploymentStudentId]
                    ?? $studentByDeploymentId[strtolower($deploymentStudentId)]
                    ?? null;
                $companyName = reportText($deployment, ['company_name', 'ojt_company', 'company', 'company_name_selected']);
                $deploymentIsDeployed = false;
                $deploymentIsPending = false;
                foreach (['status', 'approval_status', 'deployment_status'] as $statusField) {
                    $deploymentStatus = strtolower(reportText($deployment, [$statusField]));
                    if ($deploymentStatus === 'deployed') {
                        $deploymentIsDeployed = true;
                    } elseif ($deploymentStatus === 'pending') {
                        $deploymentIsPending = true;
                    }
                }
                if (
                    $studentRecord === null ||
                    $companyName === '' ||
                    (!$deploymentIsDeployed && (!$studentRecord['is_deployed'] || $deploymentIsPending))
                ) {
                    continue;
                }
                $deployedAssignments[] = [
                    'deployment' => $deployment,
                    'student' => $studentRecord,
                    'company_name' => $companyName
                ];
            }
        }

        $matchedDeployedStudentKeys = [];
        foreach ($deployedAssignments as $assignment) {
            $matchedDeployedStudentKeys[$assignment['student']['key']] = true;
        }
        foreach ($companyStudentRecords as $studentRecord) {
            if (
                !$studentRecord['is_deployed'] ||
                $studentRecord['company_name'] === '' ||
                isset($matchedDeployedStudentKeys[$studentRecord['key']])
            ) {
                continue;
            }

            $fallbackStudentId = $studentRecord['identifiers'][0] ?? $studentRecord['student_id'];
            $fallbackDeployment = [
                'student_id' => $fallbackStudentId,
                'company_name' => $studentRecord['company_name'],
                'company_address' => $studentRecord['company_address'],
                'company_contact' => $studentRecord['company_contact'],
                'contact_person' => $studentRecord['contact_person']
            ];
            if ($studentRecord['deployed_at'] !== null) {
                $fallbackDeployment['approved_at'] = $studentRecord['deployed_at'];
            }
            $deployedAssignments[] = [
                'deployment' => $fallbackDeployment,
                'student' => $studentRecord,
                'company_name' => $studentRecord['company_name']
            ];
            $matchedDeployedStudentKeys[$studentRecord['key']] = true;
        }

        $companyNamePatterns = [];
        $seenCompanyNames = [];
        foreach ($deployedAssignments as $assignment) {
            $companyName = $assignment['company_name'];
            $companyKey = strtolower(trim($companyName));
            if (!isset($seenCompanyNames[$companyKey])) {
                $seenCompanyNames[$companyKey] = true;
                $companyNamePatterns[] = new MongoDB\BSON\Regex(
                    '^' . preg_quote($companyName, '/') . '$',
                    'i'
                );
            }
        }

        $companyMetadataByName = [];
        if ($companyNamePatterns !== []) {
            $companyMetadataCursor = $conn->selectCollection('company')->find([
                '$or' => [
                    ['name' => ['$in' => $companyNamePatterns]],
                    ['company_name' => ['$in' => $companyNamePatterns]]
                ]
            ]);
            foreach ($companyMetadataCursor as $companyDocument) {
                $companyDocumentName = reportText($companyDocument, ['company_name', 'name']);
                $companyKey = strtolower(trim($companyDocumentName));
                if ($companyKey === '') {
                    continue;
                }
                if (!isset($companyMetadataByName[$companyKey])) {
                    $companyMetadataByName[$companyKey] = [
                        'address' => '',
                        'contact' => '',
                        'contact_person' => ''
                    ];
                }
                foreach ([
                    'address' => ['company_address', 'address', 'location'],
                    'contact' => ['company_contact', 'contact_number', 'contactNo', 'phone', 'phone_number'],
                    'contact_person' => ['contact_person', 'contact_name', 'person_in_charge']
                ] as $metadataField => $documentFields) {
                    if ($companyMetadataByName[$companyKey][$metadataField] === '') {
                        $companyMetadataByName[$companyKey][$metadataField] = reportText($companyDocument, $documentFields);
                    }
                }
            }
        }

        $companyGroups = [];
        $seenStudentAssignments = [];
        $companyProgramOptions = $programOptions;
        foreach ($deployedAssignments as $assignment) {
            $studentRecord = $assignment['student'];
            $deployment = $assignment['deployment'];
            $department = $studentRecord['department'];
            $program = $studentRecord['program'];
            if ($department === 'Not assigned') {
                $department = reportText($deployment, ['department', 'dept'], $department);
            }
            if ($program === 'Not recorded') {
                $program = reportText($deployment, ['program', 'academic_program', 'course'], $program);
            }
            $companyProgramOptions[$program] = true;

            if ($selectedProgram !== '' && $program !== $selectedProgram) {
                continue;
            }
            if ($selectedStatus !== '' && strcasecmp($selectedStatus, 'Deployed') !== 0) {
                continue;
            }

            $companyName = $assignment['company_name'];
            $companyKey = strtolower(trim($companyName));
            $studentKey = $studentRecord['key'] !== ''
                ? $studentRecord['key']
                : strtolower(reportText($deployment, ['student_id', 'student_number', 'studentId', 'studentID'], $studentRecord['student_id']));
            if ($studentKey === '' || isset($seenStudentAssignments[$studentKey])) {
                continue;
            }

            if (!isset($companyGroups[$companyKey])) {
                $companyGroups[$companyKey] = [
                    'name' => $companyName,
                    'address' => '',
                    'contact' => '',
                    'contact_person' => '',
                    'students' => []
                ];
            }

            $companyMetadata = $companyMetadataByName[$companyKey] ?? [
                'address' => '',
                'contact' => '',
                'contact_person' => ''
            ];
            foreach ([
                'address' => ['company_address', 'address', 'location'],
                'contact' => ['company_contact', 'contact_number', 'contactNo', 'phone', 'phone_number'],
                'contact_person' => ['contact_person', 'contact_name', 'person_in_charge']
            ] as $metadataField => $deploymentFields) {
                if ($companyGroups[$companyKey][$metadataField] === '') {
                    $companyGroups[$companyKey][$metadataField] = reportText(
                        $deployment,
                        $deploymentFields,
                        $companyMetadata[$metadataField]
                    );
                }
            }

            $deploymentMonth = '';
            foreach (['approved_at', 'deployed_at', 'updated_at', 'created_at'] as $dateField) {
                if (isset($deployment[$dateField])) {
                    $deploymentMonth = reportMonthKey($deployment[$dateField]);
                    if ($deploymentMonth !== '') {
                        break;
                    }
                }
            }
            $companyGroups[$companyKey]['students'][] = [
                'id' => $studentKey,
                'name' => $studentRecord['name'],
                'department' => $department,
                'program' => $program,
                'month' => $deploymentMonth
            ];
            $seenStudentAssignments[$studentKey] = true;
        }

        $programOptions = array_keys($companyProgramOptions);
        $statusOptions = ['Deployed'];

        if ($searchQuery !== '') {
            $normalizedSearch = strtolower($searchQuery);
            foreach ($companyGroups as $companyKey => $companyGroup) {
                $companySearchable = strtolower(implode(' ', [
                    $companyGroup['name'],
                    $companyGroup['address'],
                    $companyGroup['contact'],
                    $companyGroup['contact_person']
                ]));
                if (strpos($companySearchable, $normalizedSearch) !== false) {
                    continue;
                }

                $companyGroups[$companyKey]['students'] = array_values(array_filter(
                    $companyGroup['students'],
                    function ($student) use ($normalizedSearch) {
                        $studentSearchable = strtolower(implode(' ', [
                            $student['id'],
                            $student['name'],
                            $student['department'],
                            $student['program']
                        ]));
                        return strpos($studentSearchable, $normalizedSearch) !== false;
                    }
                ));
                if ($companyGroups[$companyKey]['students'] === []) {
                    unset($companyGroups[$companyKey]);
                }
            }
        }

        uasort($companyGroups, function ($left, $right) {
            return strcasecmp($left['name'], $right['name']);
        });
        $monthlyDeploymentCounts = [];
        foreach ($companyGroups as $companyGroup) {
            $studentNames = [];
            foreach ($companyGroup['students'] as $student) {
                $studentNames[] = $student['name'];
                if ($student['month'] === '') {
                    $companyChartData['undated']++;
                } else {
                    $monthlyDeploymentCounts[$student['month']] =
                        ($monthlyDeploymentCounts[$student['month']] ?? 0) + 1;
                }
            }

            $companyCount++;
            $deployedStudentCount += count($companyGroup['students']);
            $reportRows[] = [
                $companyGroup['name'],
                $companyGroup['address'] !== '' ? $companyGroup['address'] : 'Not recorded',
                $companyGroup['contact'] !== '' ? $companyGroup['contact'] : 'Not recorded',
                $companyGroup['contact_person'] !== '' ? $companyGroup['contact_person'] : 'Not recorded',
                $studentNames
            ];
        }

        ksort($monthlyDeploymentCounts);
        foreach ($monthlyDeploymentCounts as $month => $count) {
            $monthDate = DateTimeImmutable::createFromFormat('!Y-m', $month);
            $companyChartData['months']['labels'][] = $monthDate ? $monthDate->format('M Y') : $month;
            $companyChartData['months']['counts'][] = $count;
        }

        $companyCounts = [];
        foreach ($companyGroups as $companyGroup) {
            $companyCounts[$companyGroup['name']] = count($companyGroup['students']);
        }
        arsort($companyCounts);
        $topCompanyCounts = array_slice($companyCounts, 0, 7, true);
        foreach ($topCompanyCounts as $companyName => $count) {
            $companyChartData['companies']['labels'][] = $companyName;
            $companyChartData['companies']['counts'][] = $count;
        }
        $otherCompanyCount = array_sum(array_slice($companyCounts, 7, null, true));
        if ($otherCompanyCount > 0) {
            $companyChartData['companies']['labels'][] = 'Other companies';
            $companyChartData['companies']['counts'][] = $otherCompanyCount;
        }
    }
} catch (Throwable $e) {
    error_log('Admin SIPP report load error: ' . $e->getMessage());
    $pageError = 'Report data could not be loaded. Please try again later.';
}

$programOptions = array_keys($programOptions);
$statusOptions = array_keys($statusOptions);
natcasesort($programOptions);
natcasesort($statusOptions);

$reportHeaders = $reportType === 'companies'
    ? ['OJT Company', 'Company Address', 'Contact', 'Contact Person', 'Students Deployed']
    : ($reportType === 'documents'
        ? ['Student ID', 'Student Name', 'Department', 'Program', 'Document Status', 'Review Status']
        : ['Student ID', 'Student Name', 'Department', 'Program', 'Major', 'Section', 'Account Status']);
$reportTitle = $reportDefinitions[$reportType]['title'];
$generatedAt = date('F j, Y g:i A');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= reportEscape($reportTitle) ?> | OJTRACK</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#f3f7f3;color:#193219;font-family:Inter,system-ui,-apple-system,"Segoe UI",sans-serif}
        .main{width:calc(100% - 260px);margin-left:260px;padding:26px}
        .report-header,.report-controls,.summary-strip,.table-wrap{background:#fff;border:1px solid #e3eee3;border-radius:12px;box-shadow:0 6px 20px rgba(20,82,20,.06)}
        .report-header{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;padding:22px;margin-bottom:16px}
        .report-header h1{margin:0 0 6px;color:#145214;font-size:23px}
        .report-header p{margin:0;color:#64748b;font-size:13px;line-height:1.55}
        .report-meta{margin-top:10px;color:#64748b;font-size:11px}
        .report-actions{display:flex;gap:8px;flex:0 0 auto}
        .action-button{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:40px;padding:0 13px;border:1px solid #d5e4d5;border-radius:8px;color:#145214;background:#fff;font:inherit;font-size:12px;font-weight:800;cursor:pointer;transition:background .2s ease,transform .2s ease}
        .action-button:hover{background:#eff8ef;transform:translateY(-1px)}
        .action-button.primary{border-color:#145214;color:#fff;background:#145214}
        .action-button.primary:hover{background:#0d3b0d}
        .report-controls{display:grid;grid-template-columns:repeat(3,minmax(130px,1fr)) auto;align-items:end;gap:10px;padding:16px;margin-bottom:14px}
        .field{display:grid;gap:6px;min-width:0}
        .field label{color:#64748b;font-size:10px;font-weight:800;text-transform:uppercase}
        .field input,.field select{width:100%;height:40px;padding:0 10px;border:1px solid #cbd9cb;border-radius:7px;color:#193219;background:#fff;font:inherit;font-size:12px}
        .field input:focus,.field select:focus{outline:2px solid rgba(31,122,31,.3);border-color:#1f7a1f}
        .summary-strip{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:13px 16px;margin-bottom:12px;color:#526652;font-size:12px}
        .summary-strip strong{color:#145214}
        .charts-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin-bottom:14px}
        .chart-card{min-width:0;padding:16px;background:#fff;border:1px solid #e3eee3;border-radius:12px;box-shadow:0 6px 20px rgba(20,82,20,.06)}
        .chart-card h2{margin:0 0 12px;color:#145214;font-size:14px}
        .chart-surface{position:relative;height:260px}
        .chart-note{margin:10px 0 0;color:#64748b;font-size:11px}
        .chart-error{padding:10px 12px;margin-bottom:12px;border-radius:8px;color:#8f2525;background:#fff0f0;font-size:12px}
        .table-wrap{overflow-x:auto}
        table{width:100%;border-collapse:collapse;min-width:740px}
        th,td{padding:11px 12px;border-bottom:1px solid #e8eee8;text-align:left;font-size:12px;vertical-align:top}
        th{position:sticky;top:0;color:#fff;background:#145214;font-size:11px;letter-spacing:.02em}
        tbody tr:hover{background:#f5faf5}
        .status{display:inline-block;padding:4px 8px;border-radius:20px;color:#215b25;background:#e8f6e8;font-size:10px;font-weight:800;white-space:nowrap}
        .status.pending,.status.incomplete,.status.needs-revision{color:#805b09;background:#fff5d8}
        .status.rejected{color:#9e2929;background:#fff0f0}
        .student-name-cell{min-width:190px}
        .student-count{display:inline-block;margin-bottom:7px;color:#145214;font-size:10px;font-weight:800}
        .student-name-list{display:flex;flex-direction:column;gap:4px}
        .student-name-chip{width:max-content;max-width:100%;padding:4px 7px;border-radius:6px;color:#365236;background:#eff8ef;font-size:11px;overflow-wrap:anywhere}
        .empty-row{text-align:center;color:#64748b;padding:28px}
        .error-banner{padding:12px 14px;margin-bottom:12px;border-radius:8px;color:#8f2525;background:#fff0f0;font-size:13px}
        @media(max-width:1100px){.report-controls{grid-template-columns:repeat(2,minmax(0,1fr))}}
        @media(max-width:760px){.main{width:100%;margin-left:0;padding:16px}.report-header{flex-direction:column}.report-actions{width:100%}.action-button{flex:1}.report-controls{grid-template-columns:1fr 1fr}.charts-grid{grid-template-columns:1fr}}
        @media(max-width:480px){.report-controls{grid-template-columns:1fr}.summary-strip{align-items:flex-start;flex-direction:column}}
        @page{size:A4 landscape;margin:12mm}
        @media print{
            body{background:#fff;color:#111;font-family:Arial,sans-serif}
            .sidebar,.report-header,.report-controls,.report-actions,.summary-strip,.error-banner,.chart-error{display:none!important}
            .main{width:100%;margin:0;padding:0}
            .table-wrap,.chart-card{border:0;border-radius:0;box-shadow:none;padding:0;margin:0 0 12px}
            .charts-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;break-inside:avoid}
            .chart-card h2{color:#111}
            .chart-note{display:none!important}
            .table-wrap{overflow:visible}
            table{min-width:0}
            th,td{padding:6px;border:1px solid #bbb;font-size:9px}
            th{position:static;color:#111;background:#e8eee8!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}
            tbody tr[hidden]{display:none!important}
            a{color:inherit;text-decoration:none}
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/admin_sidebar.php'; ?>
    <main class="main">
        <header class="report-header">
            <div>
                <h1><i class="fa-solid fa-chart-column" aria-hidden="true"></i> SIPP Coordinator Reports</h1>
                <p><?= reportEscape($reportDefinitions[$reportType]['description']) ?></p>
                <div class="report-meta">Generated <?= reportEscape($generatedAt) ?> · Student Internship Program</div>
            </div>
            <div class="report-actions">
                <button class="action-button" id="exportCsv" type="button"><i class="fa-solid fa-file-csv" aria-hidden="true"></i> Export CSV</button>
                <button class="action-button primary" id="printReport" type="button"><i class="fa-solid fa-print" aria-hidden="true"></i> Print Report</button>
            </div>
        </header>

        <form class="report-controls" method="get" action="admin_reports.php">
            <input type="hidden" name="type" value="<?= reportEscape($reportType) ?>">
            <div class="field">
                <label for="programFilter">Program</label>
                <select id="programFilter" name="program">
                    <option value="">All programs</option>
                    <?php foreach ($programOptions as $program): ?>
                        <option value="<?= reportEscape($program) ?>" <?= $selectedProgram === $program ? 'selected' : '' ?>><?= reportEscape($program) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="statusFilter"><?= $reportType === 'companies' ? 'Deployment Status' : 'Status' ?></label>
                <select id="statusFilter" name="status">
                    <option value="">All statuses</option>
                    <?php foreach ($statusOptions as $status): ?>
                        <option value="<?= reportEscape($status) ?>" <?= $selectedStatus === $status ? 'selected' : '' ?>><?= reportEscape($status) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="reportSearch">Search</label>
                <input
                    id="reportSearch"
                    name="q"
                    type="search"
                    value="<?= reportEscape($searchQuery) ?>"
                    placeholder="<?= $reportType === 'companies' ? 'Company, address, contact, student' : 'Name, ID, company' ?>"
                >
            </div>
            <button class="action-button primary" type="submit"><i class="fa-solid fa-filter" aria-hidden="true"></i> Apply</button>
        </form>

        <?php if ($pageError !== ''): ?>
            <div class="error-banner" role="alert"><?= reportEscape($pageError) ?></div>
        <?php endif; ?>

        <div class="summary-strip">
            <?php if ($reportType === 'companies'): ?>
                <span><strong><?= $companyCount ?></strong> OJT companies · <strong><?= $deployedStudentCount ?></strong> deployed students</span>
            <?php else: ?>
                <span><strong><?= count($reportRows) ?></strong> matching records</span>
            <?php endif; ?>
            <span>SIPP Coordinator · <?= reportEscape($reportTitle) ?></span>
        </div>

        <?php if ($reportType === 'companies'): ?>
            <div class="charts-grid">
                <section class="chart-card" aria-labelledby="deploymentTrendTitle">
                    <h2 id="deploymentTrendTitle">Monthly Deployed Student Trend</h2>
                    <div class="chart-surface">
                        <canvas id="companyTrendChart" role="img" aria-label="Line chart showing deployed student counts by month"></canvas>
                    </div>
                    <p class="chart-note"><?= (int)$companyChartData['undated'] ?> deployment(s) do not have a recorded approval or deployment date.</p>
                </section>
                <section class="chart-card" aria-labelledby="companyShareTitle">
                    <h2 id="companyShareTitle">Students by OJT Company</h2>
                    <div class="chart-surface">
                        <canvas id="companyDistributionChart" role="img" aria-label="Pie chart showing deployed student distribution by OJT company"></canvas>
                    </div>
                    <p class="chart-note">Select a named company slice to filter the table to that company.</p>
                </section>
            </div>
            <div class="chart-error" id="chartError" role="alert" hidden>The charts could not load. Check the connection and reload this report.</div>
        <?php endif; ?>

        <div class="table-wrap">
            <table id="reportTable">
                <thead>
                    <tr><?php foreach ($reportHeaders as $header): ?><th><?= reportEscape($header) ?></th><?php endforeach; ?></tr>
                </thead>
                <tbody>
                    <?php if ($reportRows === []): ?>
                        <tr><td class="empty-row" colspan="<?= count($reportHeaders) ?>">No records match the selected filters.</td></tr>
                    <?php else: ?>
                        <?php foreach ($reportRows as $row): ?>
                            <tr>
                                <?php foreach ($row as $columnIndex => $value): ?>
                                    <?php
                                    $statusColumn = $reportType !== 'companies' &&
                                        ($reportType === 'students'
                                            ? $columnIndex === 6
                                            : $columnIndex >= 4);
                                    $statusClass = $statusColumn ? strtolower(str_replace(' ', '-', (string)$value)) : '';
                                    $studentListColumn = $reportType === 'companies' && $columnIndex === 4;
                                    ?>
                                    <td class="<?= $studentListColumn ? 'student-name-cell' : '' ?>">
                                        <?php if ($studentListColumn): ?>
                                            <span class="student-count"><?= count($value) ?> deployed</span>
                                            <div class="student-name-list">
                                                <?php foreach ($value as $studentName): ?>
                                                    <span class="student-name-chip"><?= reportEscape($studentName) ?></span>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php elseif ($statusColumn): ?>
                                            <span class="status <?= reportEscape($statusClass) ?>"><?= reportEscape($value) ?></span>
                                        <?php else: ?>
                                            <?= reportEscape($value) ?>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>

    <?php if ($reportType === 'companies'): ?>
        <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <?php endif; ?>
    <script>
    const reportTable = document.getElementById('reportTable');
    const reportSearch = document.getElementById('reportSearch');

    reportSearch.addEventListener('input', function () {
        const query = this.value.trim().toLowerCase();
        reportTable.querySelectorAll('tbody tr').forEach(function (row) {
            if (!row.querySelector('td.empty-row')) {
                row.hidden = !row.innerText.toLowerCase().includes(query);
            }
        });
    });

    document.getElementById('printReport').addEventListener('click', function () {
        window.print();
    });

    document.getElementById('exportCsv').addEventListener('click', function () {
        const headers = Array.from(reportTable.querySelectorAll('thead th')).map(cell => cell.innerText.trim());
        const rows = Array.from(reportTable.querySelectorAll('tbody tr:not([hidden])'))
            .filter(row => !row.querySelector('td.empty-row'))
            .map(row => Array.from(row.querySelectorAll('td')).map(cell => cell.innerText.trim()));
        const quote = value => '"' + String(value).replace(/"/g, '""') + '"';
        const csv = [headers, ...rows].map(row => row.map(quote).join(',')).join('\r\n');
        const url = URL.createObjectURL(new Blob(['\ufeff' + csv], {type: 'text/csv;charset=utf-8'}));
        const link = document.createElement('a');
        link.href = url;
        link.download = 'ojtrack_sipp_<?= reportEscape($reportType) ?>_<?= date('Ymd') ?>.csv';
        link.click();
        URL.revokeObjectURL(url);
    });

    <?php if ($reportType === 'companies'): ?>
    const companyChartData = <?= json_encode($companyChartData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const chartError = document.getElementById('chartError');
    if (typeof Chart === 'undefined') {
        chartError.hidden = false;
    } else {
        new Chart(document.getElementById('companyTrendChart'), {
            type: 'line',
            data: {
                labels: companyChartData.months.labels,
                datasets: [{
                    label: 'Deployed students',
                    data: companyChartData.months.counts,
                    borderColor: '#1f7a1f',
                    backgroundColor: 'rgba(31, 122, 31, 0.14)',
                    pointBackgroundColor: '#145214',
                    pointRadius: 4,
                    fill: true,
                    tension: 0.3
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: { beginAtZero: true, ticks: { precision: 0 } },
                    x: { grid: { display: false } }
                },
                plugins: { legend: { display: false } }
            }
        });

        const companyColors = [
            '#145214', '#2f8f46', '#75b85a', '#b6d98a',
            '#4b8fa8', '#e3aa42', '#8869a8', '#9ca3af'
        ];
        new Chart(document.getElementById('companyDistributionChart'), {
            type: 'pie',
            data: {
                labels: companyChartData.companies.labels,
                datasets: [{
                    data: companyChartData.companies.counts,
                    backgroundColor: companyColors,
                    borderColor: '#fff',
                    borderWidth: 2
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'bottom' }
                },
                onClick: function (event, elements) {
                    if (elements.length === 0) {
                        return;
                    }
                    const selectedCompany = companyChartData.companies.labels[elements[0].index];
                    if (selectedCompany === 'Other companies') {
                        return;
                    }
                    reportSearch.value = selectedCompany;
                    reportSearch.dispatchEvent(new Event('input', { bubbles: true }));
                    document.getElementById('reportTable').scrollIntoView({
                        behavior: 'smooth',
                        block: 'start'
                    });
                }
            }
        });
    }
    <?php endif; ?>
    </script>
</body>
</html>
