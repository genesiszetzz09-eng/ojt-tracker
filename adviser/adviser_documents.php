<?php
session_start();
include __DIR__ . "/../db_connect.php";
require_once __DIR__ . '/adviser_assignment.php';

/* =========================================================
   CHECK ADVISER SESSION
========================================================= */

if (!isset($_SESSION['adviser']) || !isset($_SESSION['department'])) {
    header("Location: adviserlogin.php");
    exit();
}

$department = (string)($_SESSION['department'] ?? '');
$adviserName = (string)($_SESSION['adviser'] ?? '');
if (empty($_SESSION['adviser_company_request_csrf_token'])) {
    $_SESSION['adviser_company_request_csrf_token'] = bin2hex(random_bytes(32));
}
$adviserCompanyRequestCsrfToken = (string)$_SESSION['adviser_company_request_csrf_token'];
if (empty($_SESSION['adviser_section_request_csrf_token'])) {
    $_SESSION['adviser_section_request_csrf_token'] = bin2hex(random_bytes(32));
}
$adviserSectionRequestCsrfToken = (string)$_SESSION['adviser_section_request_csrf_token'];
$sectionRequestFlash = $_SESSION['adviser_section_request_flash'] ?? null;
unset($_SESSION['adviser_section_request_flash']);

$adviserAssignmentAccount = null;
$adviserProfile = [];
$assignedProgramSections = [];
$assignmentLoadError = '';
try {
    $adviserAssignmentAccount = adviserFindCurrentAssignmentAccount($conn);
    if ($adviserAssignmentAccount !== null) {
        $adviserProfile = $adviserAssignmentAccount['document'];
        $assignedProgramSections = adviserAssignedProgramSections($adviserProfile);
    } else {
        $assignmentLoadError = 'Your adviser assignment could not be verified. Student records are hidden until your account is available.';
    }
} catch (Throwable $e) {
    error_log('Adviser assignment load failed: ' . $e->getMessage());
    $assignmentLoadError = 'Your program and section assignments could not be loaded. Student records are hidden until they can be verified.';
}

$adviserAccountId = adviserAssignmentAccountId($adviserProfile);
$assignmentOptions = [];
foreach ($assignedProgramSections as $assignment) {
    $assignmentOptions[adviserProgramSectionKey($assignment)] = $assignment;
}
$selectedAssignmentKey = is_string($_GET['assignment'] ?? null)
    ? trim($_GET['assignment'])
    : '';
$selectedAssignment = $assignmentOptions[$selectedAssignmentKey] ?? null;
if ($selectedAssignment === null) {
    $selectedAssignmentKey = '';
}
$visibleProgramSections = $selectedAssignment === null
    ? $assignedProgramSections
    : [$selectedAssignment];
$recordsScopeDescription = $selectedAssignment !== null
    ? 'Showing ' . $selectedAssignment['section'] . ' students in ' . $selectedAssignment['program'] . '.'
    : ($assignmentOptions !== []
        ? 'Showing students from your ' . count($assignmentOptions) . ' approved program/section assignment(s).'
        : 'No program/section assignments are approved yet.');

if (
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' &&
    ($_GET['refresh_assignments'] ?? '') === '1'
) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');

    if ($assignmentLoadError !== '') {
        http_response_code(503);
        echo json_encode(['error' => $assignmentLoadError]);
        exit();
    }

    $currentAssignments = [];
    foreach ($assignmentOptions as $assignmentKey => $assignment) {
        $currentAssignments[] = [
            'key' => $assignmentKey,
            'program' => $assignment['program'],
            'section' => $assignment['section'],
            'label' => $assignment['section'] . ' — ' . $assignment['program']
        ];
    }

    echo json_encode(['assignments' => $currentAssignments]);
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'request_section') {
    $postedToken = is_string($_POST['csrf_token'] ?? null)
        ? $_POST['csrf_token']
        : '';
    $requestedProgram = is_string($_POST['program'] ?? null)
        ? trim($_POST['program'])
        : '';
    $requestedSection = is_string($_POST['section'] ?? null)
        ? trim($_POST['section'])
        : '';
    $requestError = '';

    if (!hash_equals($adviserSectionRequestCsrfToken, $postedToken)) {
        $requestError = 'Your form expired. Refresh the page and try again.';
    } elseif ($adviserAssignmentAccount === null || $adviserAccountId === '') {
        $requestError = 'Your adviser account could not be verified. Contact an administrator.';
    } elseif ($requestedProgram === '' || strlen($requestedProgram) > 120) {
        $requestError = 'Enter a program name up to 120 characters.';
    } elseif ($requestedSection === '' || strlen($requestedSection) > 120) {
        $requestError = 'Enter a section name up to 120 characters.';
    } else {
        $programKey = adviserNormalizeAssignmentValue($requestedProgram);
        $sectionKey = adviserNormalizeAssignmentValue($requestedSection);
        $alreadyAssigned = false;
        foreach ($assignedProgramSections as $assignment) {
            if (
                adviserNormalizeAssignmentValue($assignment['program']) === $programKey &&
                adviserNormalizeAssignmentValue($assignment['section']) === $sectionKey
            ) {
                $alreadyAssigned = true;
                break;
            }
        }

        if ($alreadyAssigned) {
            $requestError = 'That program and section are already assigned to your account.';
        } else {
            try {
                $sectionRequests = $conn->selectCollection('adviser_section_requests');
                $pendingRequest = $sectionRequests->findOne([
                    'adviser_id' => $adviserAccountId,
                    'program_key' => $programKey,
                    'section_key' => $sectionKey,
                    'status' => 'pending'
                ]);
                if ($pendingRequest !== null) {
                    $requestError = 'A request for that program and section is already waiting for approval.';
                } else {
                    $sectionRequests->insertOne([
                        'adviser_id' => $adviserAccountId,
                        'adviser_collection' => $adviserAssignmentAccount['collection_name'],
                        'adviser_name' => $adviserName,
                        'department' => $department,
                        'program' => $requestedProgram,
                        'section' => $requestedSection,
                        'program_key' => $programKey,
                        'section_key' => $sectionKey,
                        'status' => 'pending',
                        'created_at' => new MongoDB\BSON\UTCDateTime()
                    ]);
                    $_SESSION['adviser_section_request_flash'] = [
                        'type' => 'success',
                        'message' => 'Your section request was sent to an administrator for approval.'
                    ];
                    header('Location: adviser_documents.php');
                    exit();
                }
            } catch (Throwable $e) {
                error_log('Adviser section request failed: ' . $e->getMessage());
                $requestError = 'The section request could not be submitted. Please try again.';
            }
        }
    }

    $_SESSION['adviser_section_request_flash'] = [
        'type' => 'error',
        'message' => $requestError
    ];
    header('Location: adviser_documents.php');
    exit();
}

/* =========================================================
   HELPER FUNCTION
========================================================= */

function clean($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/* =========================================================
   GET STUDENTS FROM MONGODB
========================================================= */

$students = [];

try {

    $studentsCollection = getStudentsCollection();

    if ($assignmentLoadError === '' && $visibleProgramSections !== [] && trim($department) !== '') {
        $departmentPattern = new MongoDB\BSON\Regex(
            '^' . preg_quote(trim($department), '/') . '$',
            'i'
        );
        $studentQuery = [
            '$and' => [
                ['$or' => [
                    ['department' => $departmentPattern],
                    ['dept' => $departmentPattern]
                ]],
                adviserStudentProgramSectionQuery($visibleProgramSections)
            ]
        ];
        $studentCursor = $studentsCollection->find(
            $studentQuery,
            ['sort' => ['_id' => -1]]
        );

        foreach ($studentCursor as $studentDoc) {
            $student = json_decode(json_encode($studentDoc), true);
            if (is_array($student)) {
                $students[] = $student;
            }
        }
    }

} catch (Throwable $e) {

    error_log(
        "Adviser documents error: " .
        $e->getMessage()
    );

    $students = [];
}

/* =========================================================
   PENDING OJT COMPANY REQUESTS
========================================================= */

$ojtCompanyRequests = [];
$companyRequestLoadError = false;

try {
    $studentByIdentifier = [];
    $studentIdentifierFields = [
        'student_number',
        'student_id',
        'studentId',
        'studentID',
        'id_number',
        'school_id',
        'id'
    ];

    foreach ($students as $student) {
        foreach ($studentIdentifierFields as $field) {
            $identifier = trim((string)($student[$field] ?? ''));
            if ($identifier !== '') {
                $studentByIdentifier[strtolower($identifier)] = $student;
            }
        }
    }

    $companiesByName = [];
    $companiesColl = $conn->selectCollection('company');
    foreach ($companiesColl->find([]) as $companyDoc) {
        $companyName = trim((string)($companyDoc['name'] ?? $companyDoc['company_name'] ?? ''));
        if ($companyName !== '') {
            $companiesByName[strtolower($companyName)] = $companyDoc;
        }
    }

    $deploymentsColl = $conn->selectCollection('deployments');
    $trackingColl = $conn->selectCollection('ojt_tracking');
    $pendingRequests = $deploymentsColl->find(
        ['status' => new MongoDB\BSON\Regex('^\\s*pending\\s*$', 'i')],
        ['sort' => ['created_at' => -1, '_id' => -1]]
    );

    foreach ($pendingRequests as $request) {
        $requestStudentId = trim((string)(
            $request['student_id']
            ?? $request['student_number']
            ?? $request['studentId']
            ?? $request['studentID']
            ?? ''
        ));
        if ($requestStudentId === '') {
            continue;
        }

        $student = $studentByIdentifier[strtolower($requestStudentId)] ?? null;
        if ($student === null) {
            continue;
        }

        $companyName = trim((string)($request['company_name'] ?? ''));
        if ($companyName === '') {
            $companyName = trim((string)($request['company'] ?? $request['ojt_company'] ?? ''));
        }
        $companyRecord = $companiesByName[strtolower($companyName)] ?? [];
        $companyAddress = trim((string)($request['company_address'] ?? ''));
        if ($companyAddress === '') {
            $companyAddress = trim((string)($companyRecord['company_address'] ?? ''));
            if ($companyAddress === '') {
                $companyAddress = trim((string)($companyRecord['address'] ?? $companyRecord['location'] ?? ''));
            }
        }
        $companyDescription = trim((string)($request['company_description'] ?? ''));
        if ($companyDescription === '') {
            $companyDescription = trim((string)($companyRecord['description'] ?? ''));
        }
        if ($companyDescription === '') {
            $companyDescription = trim((string)(
                $companyRecord['company_description']
                ?? $companyRecord['details']
                ?? ''
            ));
        }

        $companyLatitude = null;
        $companyLongitude = null;
        $coordinatePairs = [
            [
                $request['latitude'] ?? $request['company_latitude'] ?? null,
                $request['longitude'] ?? $request['company_longitude'] ?? null
            ],
            [
                $companyRecord['latitude'] ?? $companyRecord['company_latitude'] ?? null,
                $companyRecord['longitude'] ?? $companyRecord['company_longitude'] ?? null
            ]
        ];
        foreach ($coordinatePairs as $coordinatePair) {
            [$candidateCompanyLatitude, $candidateCompanyLongitude] = $coordinatePair;
            if (
                is_numeric($candidateCompanyLatitude) &&
                is_numeric($candidateCompanyLongitude) &&
                (float)$candidateCompanyLatitude >= -90 &&
                (float)$candidateCompanyLatitude <= 90 &&
                (float)$candidateCompanyLongitude >= -180 &&
                (float)$candidateCompanyLongitude <= 180
            ) {
                $companyLatitude = (float)$candidateCompanyLatitude;
                $companyLongitude = (float)$candidateCompanyLongitude;
                break;
            }
        }

        $studentName = trim((string)(
            ($student['first_name'] ?? $student['firstname'] ?? $student['firstName'] ?? '') . ' ' .
            ($student['last_name'] ?? $student['lastname'] ?? $student['lastName'] ?? '')
        ));
        if ($studentName === '') {
            $studentName = trim((string)($student['full_name'] ?? $student['fullname'] ?? $student['name'] ?? 'Student'));
        }
        $studentNumber = trim((string)(
            $student['student_number']
            ?? $student['student_id']
            ?? $student['studentId']
            ?? $student['studentID']
            ?? ''
        ));
        if ($studentNumber === '') {
            $studentNumber = $requestStudentId;
        }

        $studentLatitude = null;
        $studentLongitude = null;
        $studentLocationUpdatedAt = '';
        $sharedDepartment = trim((string)($student['location_shared_department'] ?? ''));
        $locationIsShared = filter_var(
            $student['location_shared_with_adviser'] ?? false,
            FILTER_VALIDATE_BOOLEAN
        ) && $sharedDepartment !== '' && strcasecmp($sharedDepartment, $department) === 0;

        if ($locationIsShared) {
            $trackingIdentifiers = [];
            foreach ($studentIdentifierFields as $field) {
                $identifier = trim((string)($student[$field] ?? ''));
                if ($identifier !== '') {
                    $trackingIdentifiers[] = $identifier;
                }
            }
            $trackingConditions = [];
            foreach (array_unique($trackingIdentifiers) as $identifier) {
                $trackingConditions[] = ['student_id' => $identifier];
                $trackingConditions[] = ['studentId' => $identifier];
            }

            if ($trackingConditions !== []) {
                $latestLocation = $trackingColl->findOne(
                    ['$or' => $trackingConditions],
                    ['sort' => ['timestamp' => -1, 'created_at' => -1, '_id' => -1]]
                );
                if ($latestLocation !== null) {
                    $candidateLatitude = $latestLocation['latitude'] ?? $latestLocation['lat'] ?? null;
                    $candidateLongitude = $latestLocation['longitude'] ?? $latestLocation['lng'] ?? null;
                    if (
                        is_numeric($candidateLatitude) &&
                        is_numeric($candidateLongitude) &&
                        (float)$candidateLatitude >= -90 &&
                        (float)$candidateLatitude <= 90 &&
                        (float)$candidateLongitude >= -180 &&
                        (float)$candidateLongitude <= 180
                    ) {
                        $studentLatitude = (float)$candidateLatitude;
                        $studentLongitude = (float)$candidateLongitude;
                        $locationTimestamp = $latestLocation['timestamp'] ?? $latestLocation['created_at'] ?? null;
                        if ($locationTimestamp instanceof MongoDB\BSON\UTCDateTime) {
                            $studentLocationUpdatedAt = $locationTimestamp->toDateTime()->format(DateTimeInterface::ATOM);
                        } elseif ($locationTimestamp instanceof DateTimeInterface) {
                            $studentLocationUpdatedAt = $locationTimestamp->format(DateTimeInterface::ATOM);
                        }
                    }
                }
            }
        }

        $ojtCompanyRequests[] = [
            'request_id' => (string)$request['_id'],
            'student_id' => $requestStudentId,
            'student_name' => $studentName,
            'student_number' => $studentNumber,
            'submitted_student_name' => trim((string)($request['student_name'] ?? '')),
            'company_name' => $companyName,
            'company_address' => $companyAddress,
            'company_contact' => trim((string)(
                $request['company_contact']
                ?? $companyRecord['company_contact']
                ?? $companyRecord['contact_number']
                ?? $companyRecord['phone']
                ?? ''
            )),
            'contact_person' => trim((string)(
                $request['contact_person']
                ?? $companyRecord['contact_person']
                ?? ''
            )),
            'company_description' => $companyDescription,
            'student_program' => trim((string)(
                $request['program']
                ?? $student['program']
                ?? $student['academic_program']
                ?? $student['course']
                ?? ''
            )),
            'student_section' => trim((string)(
                $request['section']
                ?? $student['section']
                ?? $student['section_name']
                ?? $student['class_section']
                ?? $student['year_section']
                ?? ''
            )),
            'latitude' => $companyLatitude,
            'longitude' => $companyLongitude,
            'student_latitude' => $studentLatitude,
            'student_longitude' => $studentLongitude,
            'student_location_updated_at' => $studentLocationUpdatedAt,
            'documents_approved' => strtolower(trim((string)($student['documents_approval_status'] ?? ''))) === 'approved'
                && in_array(strtolower(trim((string)($student['documents_complete'] ?? ''))), ['1', 'true', 'complete', 'completed'], true)
        ];
    }
} catch (Throwable $e) {
    error_log('Adviser OJT company request load error: ' . $e->getMessage());
    $ojtCompanyRequests = [];
    $companyRequestLoadError = true;
}

/* =========================================================
   DOCUMENT COUNTS
========================================================= */

$totalStudents = count($students);

$completeDocuments = 0;
$deployedStudents = 0;

foreach ($students as $student) {

    $documentsComplete =
        $student['documents_complete'] ?? $student['documentsComplete'] ?? 0;

    if (
        $documentsComplete == 1 ||
        strtolower(trim((string)$documentsComplete)) === 'true'
    ) {

        $completeDocuments++;
    }

    $ojtStatus = trim((string)($student['ojt_status'] ?? ''));
    if ($ojtStatus === '') {
        $ojtStatus = trim((string)($student['deployment_status'] ?? ''));
    }
    $ojtStatus = strtolower($ojtStatus);
    if ($ojtStatus === 'deployed') {
        $deployedStudents++;
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport"
      content="width=device-width, initial-scale=1.0">

<title>Student Documents | OJTRACK</title>

<link rel="stylesheet"
href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<link
    rel="stylesheet"
    href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
    integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY="
    crossorigin=""
>

<style>

/* =========================================================
   GLOBAL
========================================================= */

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;

    font-family:
        Inter,
        system-ui,
        -apple-system,
        "Segoe UI",
        Roboto,
        Arial,
        sans-serif;
}

:root {

    --green-dark: #145214;
    --green: #1f7a1f;
    --green-light: #39b54a;

    --background: #f4f8f5;
    --white: #ffffff;

    --text-dark: #1f2937;
    --text-muted: #6b7280;

    --border: #e5e7eb;

    --shadow:
        0 8px 25px rgba(20,82,20,0.08);
}

body {

    min-height: 100vh;

    background:
        linear-gradient(
            135deg,
            #edf8ef 0%,
            #f7fbf8 50%,
            #eef7f0 100%
        );

    color: var(--text-dark);
}


/* =========================================================
   SIDEBAR
========================================================= */

.sidebar {

    width: 260px;
    height: 100vh;

    background:
        linear-gradient(
            180deg,
            #145214,
            #1f7a1f
        );

    position: fixed;

    left: 0;
    top: 0;

    padding: 20px;

    color: white;

    overflow-y: auto;

    box-shadow:
        5px 0 20px rgba(0,0,0,0.08);

    z-index: 1000;
}

.sidebar h2 {

    text-align: center;

    margin-bottom: 28px;

    font-size: 20px;

    letter-spacing: 1px;

    font-weight: 800;
}

.sidebar a {

    display: flex;

    align-items: center;

    gap: 12px;

    color: white;

    text-decoration: none;

    padding: 13px 14px;

    margin-bottom: 10px;

    border-radius: 10px;

    transition: 0.25s;

    font-weight: 700;

    font-size: 14px;
}

.sidebar a:hover,
.sidebar a.active {

    background:
        rgba(255,255,255,0.12);

    transform:
        translateX(5px);

    border-left:
        3px solid #d9fdd9;
}

.sidebar i {

    width: 20px;

    text-align: center;
}


/* =========================================================
   MAIN
========================================================= */

.main {

    margin-left: 260px;

    min-height: 100vh;

    padding: 35px 40px;

    width: calc(100% - 260px);
}


/* =========================================================
   HEADER
========================================================= */

.header {

    background: white;

    padding: 22px 25px;

    border-radius: 18px;

    display: flex;

    justify-content: space-between;

    align-items: center;

    margin-bottom: 25px;

    box-shadow: var(--shadow);

    border:
        1px solid rgba(20,82,20,0.06);
}

.header h1 {

    color: var(--green-dark);

    font-size: 26px;

    font-weight: 800;

    margin-bottom: 5px;
}

.header p {

    color: var(--text-muted);

    font-size: 13px;
}


/* =========================================================
   DOCUMENT CARDS
========================================================= */

.cards {

    display: grid;

    grid-template-columns:
        repeat(3, minmax(200px, 1fr));

    gap: 20px;

    margin-bottom: 25px;
}

.card {

    background: white;

    padding: 22px;

    border-radius: 18px;

    box-shadow: var(--shadow);

    border:
        1px solid rgba(20,82,20,0.05);

    position: relative;

    overflow: hidden;
}

.card::after {

    content: "";

    position: absolute;

    width: 80px;
    height: 80px;

    right: -25px;
    top: -25px;

    border-radius: 50%;

    background:
        rgba(57,181,74,0.08);
}

.card h3 {

    color: var(--text-muted);

    font-size: 13px;

    margin-bottom: 8px;
}

.card p {

    color: var(--green-dark);

    font-size: 30px;

    font-weight: 800;
}

.card-icon {

    width: 42px;
    height: 42px;

    display: flex;

    align-items: center;

    justify-content: center;

    background: #e8f6ea;

    color: var(--green-dark);

    border-radius: 12px;

    margin-bottom: 12px;

    font-size: 18px;
}


/* =========================================================
   STUDENT SECTION
========================================================= */

.student-section {

    background: white;

    padding: 25px;

    border-radius: 18px;

    box-shadow: var(--shadow);

    border:
        1px solid rgba(20,82,20,0.05);
}

.records-view-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    margin-bottom: 16px;
    padding: 18px 24px;
    border: 1px solid rgba(20,82,20,0.05);
    border-radius: 18px;
    background: #fff;
    box-shadow: var(--shadow);
}

.records-view-copy h2 {
    color: var(--green-dark);
    font-size: 20px;
    font-weight: 800;
}

.records-view-copy p {
    margin-top: 4px;
    color: var(--text-muted);
    font-size: 13px;
}

.adviser-view-tabs {
    display: flex;
    flex: 0 0 auto;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 10px;
}

.adviser-view-tab {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    min-height: 44px;
    padding: 10px 16px;
    border: 1px solid #cfe8cf;
    border-radius: 12px;
    background: #fff;
    color: var(--green-dark);
    font-size: 13px;
    font-weight: 800;
    cursor: pointer;
    transition: 0.2s;
}

.adviser-view-tab:hover,
.adviser-view-tab:focus-visible {
    border-color: var(--green-light);
    box-shadow: 0 7px 16px rgba(20,82,20,0.12);
    outline: none;
}

.adviser-view-tab[aria-selected="true"] {
    border-color: transparent;
    background: linear-gradient(135deg, #145214, #1f7a1f);
    color: #fff;
}

.adviser-view-tab-count {
    min-width: 22px;
    padding: 2px 6px;
    border-radius: 999px;
    background: rgba(31,122,31,0.1);
    font-size: 11px;
    text-align: center;
}

.adviser-view-tab[aria-selected="true"] .adviser-view-tab-count {
    background: rgba(255,255,255,0.2);
}

.dashboard-view-panel[hidden] {
    display: none;
}

.section-header {

    display: flex;

    flex-wrap: wrap;

    justify-content: space-between;

    align-items: center;

    margin-bottom: 20px;

    gap: 15px;
}

.section-header h2 {

    color: var(--green-dark);

    font-size: 20px;

    font-weight: 800;
}

.section-header p {

    color: var(--text-muted);

    font-size: 13px;

    margin-top: 4px;
}


/* =========================================================
   SEARCH
========================================================= */

.search-box {

    position: relative;

    min-width: 0;
    width: 100%;
}

.student-controls {
    display: grid;
    grid-template-columns:
        minmax(180px, 1.6fr)
        minmax(150px, 1.35fr)
        minmax(100px, .9fr)
        repeat(3, minmax(105px, 1fr));
    align-items: stretch;
    gap: 10px;
    width: 100%;
    max-width: none;
}

.sort-dropdown {
    position: relative;
    min-width: 0;
    width: 100%;
}

.filter-dropdown {
    min-width: 0;
}

.assigned-section-filter {
    min-width: 0;
    width: 100%;
}

.assigned-section-dropdown {
    width: 100%;
}

.assigned-section-dropdown-label {
    flex: 0 0 auto;
    color: var(--text-muted);
    font-size: 11px;
}

#assignedSectionDropdownLabel {
    flex: 1 1 auto;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.assigned-section-dropdown .sort-options {
    max-height: min(60vh, 360px);
    overflow-y: auto;
}

.section-dropdown-divider {
    height: 1px;
    margin: 5px 3px;
    background: #e3eee3;
}

.section-dropdown-empty,
.section-dropdown-status {
    margin: 0;
    padding: 9px 10px;
    color: var(--text-muted);
    font-size: 11px;
    line-height: 1.45;
}

.section-dropdown-status {
    border-top: 1px solid #edf3ed;
}

.section-dropdown-status.error {
    color: #8a2020;
}

.section-menu-add {
    width: 100%;
    justify-content: flex-start;
    border: 0;
    border-radius: 7px;
    color: var(--green-dark);
    background: #f0f8f0;
}

.section-menu-add:hover,
.section-menu-add:focus-visible {
    background: #e1f1e1;
    box-shadow: none;
    transform: none;
}

.section-request-toggle {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 42px;
    padding: 10px 13px;
    border: 1px solid #b8dcb8;
    border-radius: 10px;
    color: var(--green-dark);
    background: #fff;
    font: inherit;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    transition: background .2s ease, transform .2s ease, box-shadow .2s ease;
}

.section-request-toggle:hover,
.section-request-toggle:focus-visible {
    background: #eaf6ea;
    box-shadow: 0 6px 14px rgba(20,82,20,.12);
    transform: translateY(-1px);
    outline: none;
}

.section-request-flash {
    margin: 0 0 16px;
    padding: 11px 14px;
    border-radius: 10px;
    font-size: 13px;
    line-height: 1.5;
}

.section-request-flash.success {
    border: 1px solid #b7dfb7;
    color: #145214;
    background: #effbef;
}

.section-request-flash.error {
    border: 1px solid #f1b6b6;
    color: #8a2020;
    background: #fff2f2;
}

.section-request-overlay {
    position: fixed;
    z-index: 2000;
    inset: 0;
    display: grid;
    place-items: center;
    padding: 20px;
}

.section-request-overlay[hidden] {
    display: none;
}

.section-request-backdrop {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    border: 0;
    background: rgba(15, 32, 17, .62);
    backdrop-filter: blur(3px);
    cursor: default;
}

.section-request-panel {
    position: relative;
    z-index: 1;
    width: min(540px, 100%);
    max-height: calc(100vh - 40px);
    overflow-y: auto;
    padding: 22px;
    border: 1px solid #d5e8d5;
    border-radius: 16px;
    background: #fff;
    box-shadow: 0 24px 70px rgba(0, 0, 0, .24);
    animation: section-request-enter .18s ease-out;
}

body.section-request-modal-open {
    overflow: hidden;
}

@keyframes section-request-enter {
    from { opacity: 0; transform: translateY(8px) scale(.98); }
    to { opacity: 1; transform: translateY(0) scale(1); }
}

.section-request-panel-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 14px;
}

.section-request-panel-header h3 {
    margin: 0;
    color: var(--green-dark);
    font-size: 16px;
}

.section-request-panel-header p {
    margin: 5px 0 0;
    color: var(--text-muted);
    font-size: 12px;
    line-height: 1.5;
}

.section-request-close {
    display: grid;
    flex: 0 0 34px;
    width: 34px;
    height: 34px;
    place-items: center;
    border: 1px solid #d5e8d5;
    border-radius: 9px;
    color: #466348;
    background: #fff;
    cursor: pointer;
}

.section-request-form {
    display: grid;
    grid-template-columns: 1fr;
    gap: 12px;
}

.section-request-form label {
    display: grid;
    gap: 6px;
    color: #304630;
    font-size: 12px;
    font-weight: 800;
}

.section-request-form input {
    width: 100%;
    min-height: 42px;
    padding: 10px 11px;
    border: 1px solid #cad8ca;
    border-radius: 9px;
    color: #203b20;
    background: #fff;
    font: inherit;
    font-size: 13px;
}

.section-request-form input:focus {
    border-color: #287528;
    outline: 3px solid rgba(40,117,40,.14);
}

.section-request-submit {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    grid-column: auto;
    min-height: 42px;
    padding: 10px 14px;
    border: 0;
    border-radius: 9px;
    color: #fff;
    background: #1f7a1f;
    font: inherit;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
}

.section-request-submit:hover {
    background: #145214;
}

@media (prefers-reduced-motion: reduce) {
    .section-request-panel {
        animation: none;
    }
}

.sort-trigger {

    width: 100%;

    min-height: 44px;

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 8px;

    padding: 10px 12px;

    border: 1px solid #cfe8cf;

    border-radius: 10px;

    background: #eaf6ea;

    color: var(--green-dark);

    font-size: 12px;

    font-weight: 900;

    cursor: pointer;

    white-space: nowrap;

    transition: 0.2s;
}

.sort-trigger [data-filter-label] {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.student-controls .sort-trigger:active {
    transform: scale(.98);
}

.sort-trigger:hover,
.sort-trigger:focus-visible {

    border-color: var(--green-light);

    background: #dff1df;

    box-shadow: 0 7px 16px rgba(20,82,20,0.12);

    outline: none;
}

.sort-trigger[aria-expanded="true"] {

    border-radius: 10px 10px 0 0;
}

.sort-options {

    position: absolute;

    z-index: 30;

    top: calc(100% - 1px);

    left: 0;

    right: 0;

    padding: 5px;

    border: 1px solid #cfe8cf;

    border-top: 0;

    border-radius: 0 0 10px 10px;

    background: #fff;

    box-shadow: 0 10px 24px rgba(16,24,40,0.14);
}

.sort-options[hidden] {

    display: none;
}

.sort-option {

    width: 100%;

    padding: 10px;

    border: 0;

    border-radius: 7px;

    background: transparent;

    color: var(--green-dark);

    text-align: left;

    font-size: 12px;

    font-weight: 800;

    cursor: pointer;
}

.sort-option:hover,
.sort-option:focus-visible {

    background: #eaf6ea;

    outline: none;
}

.sort-option[aria-pressed="true"] {
    background: #eaf6ea;
    color: #145214;
}

.search-box input {

    padding-right: 44px;
}

.search-button {

    position: absolute;

    right: 6px;

    top: 50%;

    transform: translateY(-50%);

    width: 32px;

    height: 32px;

    display: grid;

    place-items: center;

    border: 0;

    border-radius: 8px;

    background: #eaf6ea;

    color: var(--green-dark);

    cursor: pointer;

    transition: 0.2s;
}

.search-button:hover,
.search-button:focus-visible {

    background: var(--green-dark);

    color: #fff;

    outline: none;
}

.search-button:active {

    transform: translateY(-50%) scale(0.96);
}

.search-box input {

    width: 100%;

    min-height: 44px;

    padding:
        11px 14px 11px 38px;

    border:
        1px solid #dfe7df;

    border-radius: 10px;

    outline: none;

    font-size: 13px;

    transition: 0.2s;
}

.search-box input:focus {

    border-color:
        var(--green-light);

    box-shadow:
        0 0 0 3px rgba(57,181,74,0.1);
}


/* =========================================================
   TABLE
========================================================= */

.table-wrapper {

    overflow-x: auto;

    border:
        1px solid #e7eee8;

    border-radius: 14px;
}

table {

    width: 100%;

    border-collapse: collapse;

    min-width: 800px;
}

thead th {

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color: white;

    padding: 15px 14px;

    font-size: 12px;

    text-transform: uppercase;

    letter-spacing: 0.5px;

    text-align: left;

    white-space: nowrap;
}

tbody td {

    padding: 15px 14px;

    border-bottom:
        1px solid #edf1ed;

    font-size: 13px;

    color: #374151;

    vertical-align: middle;
}

tbody tr {

    transition: 0.2s;
}

tbody tr:hover {

    background:
        #f7fbf7;
}

tbody tr:last-child td {

    border-bottom: none;
}


/* =========================================================
   STUDENT ID
========================================================= */

.student-id {

    font-weight: 700;

    color: var(--green-dark);
}


/* =========================================================
   STUDENT NAME
========================================================= */

.student-name {

    font-weight: 700;

    color: #1f2937;
}


/* =========================================================
   DOCUMENT STATUS
========================================================= */

.status {

    display: inline-flex;

    align-items: center;

    gap: 6px;

    padding: 6px 12px;

    border-radius: 30px;

    font-size: 11px;

    font-weight: 800;

    white-space: nowrap;
}

.status.complete {

    background:
        #e7f7ea;

    color:
        #176b24;
}

.status.incomplete {

    background:
        #fff0f0;

    color:
        #b42318;
}

.status.approved,
.status.deployed {
    background: #e7f7ea;
    color: #176b24;
}

.status.pending {
    background: #fff7e6;
    color: #9a6700;
}

.status.rejected {
    background: #fff0f0;
    color: #b42318;
}


/* =========================================================
   ACTION BUTTON
========================================================= */

.action-buttons {

    display: flex;

    align-items: center;

    gap: 7px;

    flex-wrap: wrap;
}

.view-btn {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-width: 76px;
    min-height: 36px;
    padding: 8px 11px;
    border: 1px solid rgba(20, 82, 20, .16);
    border-radius: 9px;
    background: linear-gradient(135deg, #145214, #39b54a);
    color: #fff;
    box-shadow: 0 3px 8px rgba(20, 82, 20, .15);
    text-decoration: none;
    font-size: 12px;
    font-weight: 800;
    white-space: nowrap;
    cursor: pointer;
    overflow: hidden;
    transition: transform .18s ease, box-shadow .18s ease, background .18s ease;
}

.view-btn::before {
    position: absolute;
    inset: 0;
    content: "";
    pointer-events: none;
    background: linear-gradient(110deg, transparent 20%, rgba(255,255,255,.26) 48%, transparent 76%);
    transform: translateX(-130%);
    transition: transform .45s ease;
}

.view-btn:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 16px rgba(20, 82, 20, .25);
}

.view-btn:hover::before {
    transform: translateX(130%);
}

.view-btn:hover i {
    transform: scale(1.12) rotate(-5deg);
}

.view-btn i {
    transition: transform .18s ease;
}

.view-btn:focus-visible {
    outline: 3px solid rgba(57, 181, 74, .38);
    outline-offset: 3px;
}

.view-btn:active {
    transform: translateY(0) scale(.96);
    box-shadow: 0 2px 5px rgba(20, 82, 20, .2);
}

.download-all-documents-btn {
    display: inline-flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    gap: 9px;
    min-height: 44px;
    padding: 0 17px;
    border: 0;
    border-radius: 10px;
    color: #fff;
    background: linear-gradient(135deg, #145214, #1f7a1f);
    box-shadow: 0 5px 12px rgba(20, 82, 20, .18);
    font: inherit;
    font-size: 13px;
    font-weight: 800;
    white-space: nowrap;
    cursor: pointer;
    transition: transform .2s ease, box-shadow .2s ease, opacity .2s ease;
}

.download-all-documents-btn:hover:not(:disabled) {
    transform: translateY(-2px);
    box-shadow: 0 8px 17px rgba(20, 82, 20, .25);
}

.download-all-documents-btn:focus-visible {
    outline: 3px solid rgba(57, 181, 74, .4);
    outline-offset: 3px;
}

.download-all-documents-btn:active:not(:disabled) {
    transform: translateY(0);
    box-shadow: 0 2px 5px rgba(20, 82, 20, .2);
}

.download-all-documents-btn:disabled {
    cursor: not-allowed;
    opacity: .55;
    box-shadow: none;
}

.document-download-feedback {
    margin: 10px 0 0;
    color: #166534;
    font-size: 12px;
}

.bulk-document-download {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 18px;
    padding: 16px 18px;
    margin: 14px 0;
    border: 1px solid #dceadc;
    border-radius: 14px;
    background: linear-gradient(135deg, #fff, #f3fbf3);
    box-shadow: 0 4px 13px rgba(20, 82, 20, .06);
}

.bulk-document-download-copy {
    flex: 1 1 auto;
    min-width: 0;
}

.bulk-document-download-copy strong {
    display: block;
    margin-bottom: 5px;
    color: #145214;
    font-size: 15px;
}

.bulk-document-download .document-download-feedback {
    min-height: 1.25em;
    margin: 5px 0 0;
    color: #166534;
    font-size: 12px;
}

.bulk-document-download-hint {
    margin: 0;
    color: #64748b;
    font-size: 13px;
    line-height: 1.5;
}

.document-download-feedback:empty {
    display: none;
}

.document-download-feedback.error {
    color: #b42318;
}

@media (max-width: 640px) {
    .bulk-document-download {
        align-items: stretch;
        flex-direction: column;
        gap: 12px;
        padding: 15px;
    }

    .download-all-documents-btn {
        width: 100%;
    }
}

@media (prefers-reduced-motion: reduce) {
    .view-btn,
    .view-btn::before,
    .view-btn i,
    .download-all-documents-btn {
        transition: none;
    }

    .view-btn:hover,
    .view-btn:active {
        transform: none;
    }
}

.company-request-table {
    min-width: 1080px;
}

.company-request-description {
    display: -webkit-box;
    max-width: 260px;
    overflow: hidden;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 3;
    line-height: 1.45;
}

.company-requester-name {
    display: block;
    color: #1f2937;
    font-weight: 800;
}

.company-requester-number {
    display: block;
    margin-top: 3px;
    color: var(--text-muted);
    font-size: 11px;
}

.company-request-actions {
    display: flex;
    align-items: center;
    gap: 7px;
    white-space: nowrap;
}

.request-action-button {
    display: inline-grid;
    place-items: center;
    width: 38px;
    height: 38px;
    border: 1px solid transparent;
    border-radius: 10px;
    cursor: pointer;
    font-size: 14px;
    transition: 0.2s;
}

.request-action-button:hover:not(:disabled),
.request-action-button:focus-visible:not(:disabled) {
    transform: translateY(-2px);
    outline: 3px solid rgba(57,181,74,0.2);
}

.request-action-button:disabled {
    cursor: not-allowed;
    opacity: 0.45;
}

.request-view-button {
    width: auto;
    display: inline-flex;
    gap: 7px;
    padding: 0 11px;
    border-color: #cfe8cf;
    background: #eaf6ea;
    color: var(--green-dark);
    font-size: 12px;
    font-weight: 800;
}

.request-approve-button {
    border-color: #b7e4c1;
    background: #e7f7ea;
    color: #176b24;
}

.request-reject-button {
    border-color: #ffd2d0;
    background: #fff0f0;
    color: #b42318;
}

.request-action-message {
    margin: -4px 0 14px;
    color: var(--green-dark);
    font-size: 13px;
    font-weight: 700;
}

.request-action-message.error {
    color: #b42318;
}

/* =========================================================
   STUDENT DOCUMENT OVERLAY
========================================================= */

.student-documents-overlay {

    position: fixed;

    inset: 0;

    z-index: 3000;

    display: flex;

    align-items: center;

    justify-content: center;

    padding: 24px;

    background: rgba(12, 28, 12, 0.68);

    backdrop-filter: blur(4px);
}


.student-documents-overlay[hidden] {

    display: none;
}


.student-documents-dialog {

    position: relative;

    width: min(1280px, 100%);

    height: min(920px, 94vh);

    overflow: hidden;

    border-radius: 18px;

    background: #f4f8f5;

    box-shadow: 0 24px 80px rgba(0, 0, 0, 0.35);
}


.student-documents-close {

    position: absolute;

    top: 12px;

    right: 12px;

    z-index: 2;

    width: 40px;

    height: 40px;

    display: grid;

    place-items: center;

    border: 0;

    border-radius: 50%;

    background: #ffffff;

    color: #315331;

    font-size: 18px;

    cursor: pointer;

    box-shadow: 0 3px 12px rgba(0, 0, 0, 0.16);
}


.student-documents-close:hover {

    color: #145214;

    background: #edf8ee;
}


.student-documents-close:focus-visible {

    outline: 3px solid #39b54a;

    outline-offset: 3px;
}


.student-documents-frame {

    position: relative;

    z-index: 0;

    display: block;

    width: 100%;

    height: 100%;

    border: 0;
}

.company-request-overlay {
    position: fixed;
    inset: 0;
    z-index: 3100;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
    background: rgba(12, 28, 12, 0.72);
    backdrop-filter: blur(4px);
}

.company-request-overlay[hidden] {
    display: none;
}

.company-request-dialog {
    position: relative;
    width: min(940px, 100%);
    max-height: 94vh;
    overflow-y: auto;
    padding: 28px;
    border-radius: 18px;
    background: #fff;
    box-shadow: 0 24px 80px rgba(0,0,0,0.35);
}

.company-request-dialog h2 {
    margin: 0 52px 8px 0;
    color: var(--green-dark);
    font-size: 22px;
}

.company-request-dialog-intro {
    margin-bottom: 18px;
    color: var(--text-muted);
    font-size: 13px;
    line-height: 1.5;
}

.company-request-close {
    position: absolute;
    top: 16px;
    right: 16px;
    display: grid;
    place-items: center;
    width: 40px;
    height: 40px;
    border: 0;
    border-radius: 50%;
    background: #f0f5f0;
    color: #315331;
    font-size: 18px;
    cursor: pointer;
}

.company-request-close:hover,
.company-request-close:focus-visible {
    background: #e2f1e4;
    outline: 3px solid rgba(57,181,74,0.2);
}

.company-request-details {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 18px;
}

.company-request-detail {
    min-width: 0;
    padding: 12px;
    border: 1px solid #e7eee8;
    border-radius: 12px;
    background: #f8fbf8;
}

.company-request-detail.wide {
    grid-column: 1 / -1;
}

.company-request-detail strong {
    display: block;
    margin-bottom: 5px;
    color: #587258;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.04em;
}

.company-request-detail span {
    display: block;
    overflow-wrap: anywhere;
    color: #243424;
    font-size: 13px;
    line-height: 1.5;
}

.company-request-map {
    width: 100%;
    height: 360px;
    overflow: hidden;
    border: 1px solid #dfe7df;
    border-radius: 14px;
    background: #edf4ed;
}

.company-request-map-note {
    margin: 10px 0 0;
    color: var(--text-muted);
    font-size: 12px;
    line-height: 1.5;
}

.company-request-review-form {
    display: grid;
    gap: 12px;
}

.company-request-review-form label {
    color: var(--green-dark);
    font-size: 13px;
    font-weight: 800;
}

.company-request-review-form textarea {
    min-height: 130px;
    resize: vertical;
    padding: 12px;
    border: 1px solid #d5e2d5;
    border-radius: 10px;
    color: var(--text-dark);
    font: inherit;
    font-size: 13px;
}

.company-request-review-form textarea:focus {
    border-color: var(--green-light);
    outline: 3px solid rgba(57,181,74,0.14);
}

.company-request-review-actions {
    display: flex;
    justify-content: flex-end;
    gap: 9px;
}

.company-request-review-actions button {
    min-height: 40px;
    padding: 9px 14px;
    border: 1px solid #cfe8cf;
    border-radius: 9px;
    background: #fff;
    color: var(--green-dark);
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
}

.company-request-review-actions .submit-rejection {
    border-color: #b42318;
    background: #b42318;
    color: #fff;
}

.company-request-review-actions button:disabled {
    cursor: wait;
    opacity: 0.6;
}

/* =========================================================
   EMPTY STATE
========================================================= */

.empty-state {

    text-align: center;

    padding: 50px 20px !important;

    color: var(--text-muted);
}

.empty-state i {

    font-size: 40px;

    color: #b7cdb9;

    margin-bottom: 12px;
}

.empty-state h3 {

    color: #4b5563;

    margin-bottom: 5px;
}


/* =========================================================
   RESPONSIVE
========================================================= */

@media (max-width: 1180px) {
    .student-controls {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@media (max-width: 1000px) {

    .cards {

        grid-template-columns:
            repeat(2, 1fr);
    }
}

@media (max-width: 750px) {

    .sidebar {

        position: relative;

        width: 100%;

        height: auto;
    }

    .main {

        margin-left: 0;

        width: 100%;

        padding: 20px;
    }

    .header {

        flex-direction: column;

        align-items: flex-start;

        gap: 15px;
    }

    .cards {

        grid-template-columns: 1fr;
    }

    .section-header {

        flex-direction: column;

        align-items: stretch;
    }

    .records-view-header {
        align-items: stretch;
        flex-direction: column;
        padding: 18px;
    }

    .adviser-view-tabs {
        justify-content: flex-end;
    }

    .student-controls {
        width: 100%;
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .student-controls .search-box {
        grid-column: 1 / -1;
    }

    .student-documents-overlay {

        padding: 8px;
    }

    .student-documents-dialog {

        height: 96vh;

        border-radius: 12px;
    }

    .company-request-overlay {
        padding: 8px;
    }

    .company-request-dialog {
        max-height: 96vh;
        padding: 22px 14px;
        border-radius: 12px;
    }

    .company-request-details {
        grid-template-columns: 1fr;
    }

    .company-request-detail.wide {
        grid-column: auto;
    }

    .company-request-map {
        height: 300px;
    }
}

</style>

</head>

<body>


<!-- =======================================================
     SIDEBAR
======================================================= -->

<?php include __DIR__ . '/adviser_sidebar.php'; ?>
<div class="sidebar">

    <h2>
        <?= clean($department) ?> ADVISER
    </h2>

    <a href="adviserpage.php">
        <i class="fa-solid fa-chart-line"></i>
        <span>Dashboard</span>
    </a>

    <a href="adviser_documents.php" class="active">
        <i class="fa-solid fa-file-lines"></i>
        <span>Student Documents</span>
    </a>

    <a href="adviser_monitoring.php">
        <i class="fa-solid fa-location-crosshairs"></i>
        <span>OJT Monitoring</span>
    </a>

    <a href="adviser_evaluation.php">
        <i class="fa-solid fa-clipboard-check"></i>
        <span>Student Evaluation</span>
    </a>

</div>


<!-- =======================================================
     MAIN
======================================================= -->

<div class="main">


    <!-- HEADER -->

    <div class="header">

        <div>

            <h1>
                <?= clean($department) ?> Student Documents
            </h1>

            <p>
                Welcome, <?= clean($adviserName) ?>.
                Manage and monitor student documents for your assigned program and sections.
            </p>

        </div>

    </div>


    <!-- ===================================================
         CARDS
    =================================================== -->

    <div class="cards">


        <!-- TOTAL STUDENTS -->

        <div class="card">

            <div class="card-icon">

                <i class="fa-solid fa-users"></i>

            </div>

            <h3>
                Total Students
            </h3>

            <p>
                <?= $totalStudents ?>
            </p>

        </div>


        <!-- DEPLOYED STUDENTS -->

        <div class="card">

            <div class="card-icon">

                <i class="fa-solid fa-briefcase"></i>

            </div>

            <h3>
                Deployed Students
            </h3>

            <p>
                <?= $deployedStudents ?>
            </p>

        </div>


        <!-- COMPLETE DOCUMENTS -->

        <div class="card">

            <div class="card-icon">

                <i class="fa-solid fa-circle-check"></i>

            </div>

            <h3>
                Complete Documents
            </h3>

            <p>
                <?= $completeDocuments ?>
            </p>

        </div>

    </div>


    <div class="records-view-header">
        <div class="records-view-copy">
            <h2 id="adviserRecordsHeading">Student OJT &amp; Document Records</h2>
            <p id="adviserRecordsDescription"><?= clean($recordsScopeDescription) ?></p>
        </div>
        <div class="adviser-view-tabs" role="tablist" aria-label="Adviser records">
            <button
                type="button"
                class="adviser-view-tab"
                id="studentRecordsTab"
                role="tab"
                aria-selected="true"
                aria-controls="studentRecordsPanel"
                data-adviser-view="studentRecords"
            >
                <i class="fa-solid fa-users" aria-hidden="true"></i>
                Student OJT &amp; Document Records
            </button>
            <button
                type="button"
                class="adviser-view-tab"
                id="companyRequestsTab"
                role="tab"
                aria-selected="false"
                aria-controls="companyRequestsPanel"
                data-adviser-view="companyRequests"
                tabindex="-1"
            >
                <i class="fa-solid fa-building-circle-check" aria-hidden="true"></i>
                Pre Application Form
                <span class="adviser-view-tab-count" id="companyRequestTabCount"><?= count($ojtCompanyRequests) ?></span>
            </button>
        </div>
    </div>

    <section
        class="dashboard-view-panel"
        id="studentRecordsPanel"
        role="tabpanel"
        aria-labelledby="studentRecordsTab"
    >

    <div class="student-section">


        <?php if (is_array($sectionRequestFlash)): ?>
            <?php $sectionFlashType = ($sectionRequestFlash['type'] ?? '') === 'error' ? 'error' : 'success'; ?>
            <div class="section-request-flash <?= $sectionFlashType ?>" role="<?= $sectionFlashType === 'error' ? 'alert' : 'status' ?>">
                <?= clean($sectionRequestFlash['message'] ?? '') ?>
            </div>
        <?php endif; ?>
        <?php if ($assignmentLoadError !== ''): ?>
            <div class="section-request-flash error" role="alert"><?= clean($assignmentLoadError) ?></div>
        <?php endif; ?>

        <div class="section-header">
            <div class="student-controls">

                <div class="search-box">
                    <input
                        type="text"
                        id="searchInput"
                        placeholder="Search student..."
                        aria-label="Search students"
                    >
                    <button
                        type="button"
                        class="search-button"
                        id="searchButton"
                        aria-label="Search students"
                        title="Search students"
                    >
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    </button>
                </div>

                <form class="assigned-section-filter" method="get" action="adviser_documents.php">
                    <input
                        type="hidden"
                        id="currentAssignedSectionKey"
                        value="<?= clean($selectedAssignmentKey) ?>"
                    >
                    <div class="sort-dropdown assigned-section-dropdown">
                        <button
                            type="button"
                            id="assignedSectionDropdownToggle"
                            class="sort-trigger filter-trigger"
                            aria-haspopup="true"
                            aria-expanded="false"
                            aria-controls="assignedSectionOptions"
                        >
                            <span class="assigned-section-dropdown-label">Section</span>
                            <span id="assignedSectionDropdownLabel">
                                <?= clean($selectedAssignment === null
                                    ? 'All assigned sections'
                                    : $selectedAssignment['section'] . ' — ' . $selectedAssignment['program']) ?>
                            </span>
                            <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                        </button>
                        <div
                            id="assignedSectionOptions"
                            class="sort-options"
                            role="group"
                            aria-label="Choose an assigned section"
                            hidden
                        >
                            <div id="assignedSectionOptionList">
                                <button
                                    type="submit"
                                    class="sort-option"
                                    name="assignment"
                                    value=""
                                    aria-pressed="<?= $selectedAssignmentKey === '' ? 'true' : 'false' ?>"
                                >All assigned sections</button>
                                <?php foreach ($assignmentOptions as $assignmentKey => $assignment): ?>
                                    <button
                                        type="submit"
                                        class="sort-option"
                                        name="assignment"
                                        value="<?= clean($assignmentKey) ?>"
                                        aria-pressed="<?= $selectedAssignmentKey === $assignmentKey ? 'true' : 'false' ?>"
                                    ><?= clean($assignment['section'] . ' — ' . $assignment['program']) ?></button>
                                <?php endforeach; ?>
                            </div>
                            <p
                                class="section-dropdown-empty"
                                id="sectionDropdownEmpty"
                                <?= $assignmentOptions !== [] ? 'hidden' : '' ?>
                            >No approved sections yet.</p>
                            <div class="section-dropdown-divider" aria-hidden="true"></div>
                            <button
                                class="section-request-toggle section-menu-add"
                                id="sectionRequestToggle"
                                type="button"
                                aria-haspopup="dialog"
                                aria-expanded="false"
                                aria-controls="sectionRequestPanel"
                            >
                                <i class="fa-solid fa-plus" aria-hidden="true"></i>
                                Add Section
                            </button>
                            <p
                                class="section-dropdown-status"
                                id="sectionDropdownStatus"
                                role="status"
                                aria-live="polite"
                                hidden
                            ></p>
                        </div>
                    </div>
                </form>

                <div class="sort-dropdown">
                    <button
                        type="button"
                        id="sortButton"
                        class="sort-trigger"
                        aria-haspopup="true"
                        aria-expanded="false"
                        aria-controls="studentSortOptions"
                    >
                        Sort
                        <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                    </button>
                    <div
                        id="studentSortOptions"
                        class="sort-options"
                        role="group"
                        aria-label="Sort students"
                        hidden
                    >
                        <button type="button" class="sort-option" data-sort-mode="newest">From Newest User</button>
                        <button type="button" class="sort-option" data-sort-mode="az">A-Z</button>
                    </div>
                </div>

                <div class="sort-dropdown filter-dropdown">
                    <button
                        type="button"
                        id="documentsFilterButton"
                        class="sort-trigger filter-trigger"
                        aria-haspopup="true"
                        aria-expanded="false"
                        aria-controls="documentsFilterOptions"
                        title="Filter by document completion"
                    >
                        <span data-filter-label>Documents: All</span>
                        <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                    </button>
                    <div id="documentsFilterOptions" class="sort-options" role="group" aria-label="Filter by document completion" hidden>
                        <button type="button" class="sort-option" data-filter-field="documents" data-filter-value="all" aria-pressed="true">All</button>
                        <button type="button" class="sort-option" data-filter-field="documents" data-filter-value="complete" aria-pressed="false">Complete</button>
                        <button type="button" class="sort-option" data-filter-field="documents" data-filter-value="incomplete" aria-pressed="false">Incomplete</button>
                    </div>
                </div>

                <div class="sort-dropdown filter-dropdown">
                    <button
                        type="button"
                        id="approvalFilterButton"
                        class="sort-trigger filter-trigger"
                        aria-haspopup="true"
                        aria-expanded="false"
                        aria-controls="approvalFilterOptions"
                        title="Filter by approval status"
                    >
                        <span data-filter-label>Approval: All</span>
                        <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                    </button>
                    <div id="approvalFilterOptions" class="sort-options" role="group" aria-label="Filter by approval status" hidden>
                        <button type="button" class="sort-option" data-filter-field="approval" data-filter-value="all" aria-pressed="true">All</button>
                        <button type="button" class="sort-option" data-filter-field="approval" data-filter-value="approved" aria-pressed="false">Approved</button>
                        <button type="button" class="sort-option" data-filter-field="approval" data-filter-value="pending" aria-pressed="false">Pending</button>
                        <button type="button" class="sort-option" data-filter-field="approval" data-filter-value="rejected" aria-pressed="false">Rejected</button>
                    </div>
                </div>

                <div class="sort-dropdown filter-dropdown">
                    <button
                        type="button"
                        id="deploymentFilterButton"
                        class="sort-trigger filter-trigger"
                        aria-haspopup="true"
                        aria-expanded="false"
                        aria-controls="deploymentFilterOptions"
                        title="Filter by deployment status"
                    >
                        <span data-filter-label>Deployment: All</span>
                        <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                    </button>
                    <div id="deploymentFilterOptions" class="sort-options" role="group" aria-label="Filter by deployment status" hidden>
                        <button type="button" class="sort-option" data-filter-field="deployment" data-filter-value="all" aria-pressed="true">All</button>
                        <button type="button" class="sort-option" data-filter-field="deployment" data-filter-value="deployed" aria-pressed="false">Deployed</button>
                        <button type="button" class="sort-option" data-filter-field="deployment" data-filter-value="pending" aria-pressed="false">Pending</button>
                    </div>
                </div>

            </div>

        </div>

        <div class="bulk-document-download">
            <div class="bulk-document-download-copy">
                <strong>Download all student documents</strong>
                <p class="bulk-document-download-hint">
                    Includes all students in the current assigned-section scope, regardless of table search or status filters.
                </p>
                <p class="document-download-feedback" id="studentDocumentDownloadFeedback" role="status" aria-live="polite"></p>
            </div>
            <button
                class="download-all-documents-btn"
                id="downloadAllStudentDocuments"
                type="button"
                aria-label="Download all documents for all students in this records view"
                title="Download documents for all students in the current assigned-section scope"
                <?= $students !== [] && $assignmentLoadError === '' ? '' : 'disabled' ?>
            >
                <i class="fa-solid fa-file-zipper" aria-hidden="true"></i>
                <span>Download All Documents (ZIP)</span>
            </button>
        </div>

        <div class="section-request-overlay" id="sectionRequestPanel" hidden>
            <button
                class="section-request-backdrop"
                id="sectionRequestBackdrop"
                type="button"
                aria-label="Close section request"
            ></button>
            <section
                class="section-request-panel"
                role="dialog"
                aria-modal="true"
                aria-labelledby="sectionRequestTitle"
                aria-describedby="sectionRequestDescription"
            >
                <div class="section-request-panel-header">
                    <div>
                        <h3 id="sectionRequestTitle">Request a Section</h3>
                        <p id="sectionRequestDescription">An administrator must approve the program and section before its students appear in your list.</p>
                    </div>
                    <button class="section-request-close" id="sectionRequestClose" type="button" aria-label="Close section request form">
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                    </button>
                </div>
                <form class="section-request-form" method="post">
                    <input type="hidden" name="action" value="request_section">
                    <input type="hidden" name="csrf_token" value="<?= clean($adviserSectionRequestCsrfToken) ?>">
                    <label for="requestedProgram">
                        Program
                        <input id="requestedProgram" name="program" type="text" maxlength="120" required>
                    </label>
                    <label for="requestedSection">
                        Section
                        <input id="requestedSection" name="section" type="text" maxlength="120" required>
                    </label>
                    <button class="section-request-submit" type="submit">
                        <i class="fa-solid fa-paper-plane" aria-hidden="true"></i>
                        Send for Approval
                    </button>
                </form>
            </section>
        </div>

        <!-- =================================================
             TABLE
        ================================================= -->

        <div class="table-wrapper">

            <table id="studentTable">

                <thead>

                    <tr>

                        <th>Student Number</th>

                        <th>Name</th>

                        <th>Program</th>

                        <th>Major</th>

                        <th>Section</th>

                        <th>Documents</th>

                        <th>Approval Status</th>

                        <th>Deployment</th>

                        <th>Action</th>

                    </tr>

                </thead>


                <tbody>


                <?php if (empty($students)): ?>

                    <tr>

                        <td
                            colspan="9"
                            class="empty-state">

                            <i class="fa-solid fa-folder-open"></i>

                            <h3>
                                No Students Found
                            </h3>

                            <p>
                                <?php if ($assignmentLoadError !== ''): ?>
                                    Student records are hidden until your assignment can be verified.
                                <?php elseif ($assignedProgramSections === []): ?>
                                    Request a program and section above. Students will appear after an administrator approves the assignment.
                                <?php elseif ($selectedAssignment !== null): ?>
                                    No students match this assigned section in your department.
                                <?php else: ?>
                                    No students match your approved program and section assignments.
                                <?php endif; ?>
                            </p>

                        </td>

                    </tr>

                <?php else: ?>


                    <?php foreach ($students as $studentIndex => $row): ?>

                        <?php

                        $studentId = trim((string)(
                            $row['student_number']
                            ?? $row['student_id']
                            ?? $row['studentId']
                            ?? $row['studentID']
                            ?? $row['id_number']
                            ?? $row['school_id']
                            ?? ''
                        ));

                        $firstName =
                            $row['first_name'] ?? $row['firstname'] ?? '';

                        $lastName =
                            $row['last_name'] ?? $row['lastname'] ?? '';

                        $program = trim((string)(
                            $row['program']
                            ?? $row['academic_program']
                            ?? $row['academicProgram']
                            ?? $row['course']
                            ?? ''
                        ));

                        $major = trim((string)(
                            $row['major']
                            ?? $row['academic_major']
                            ?? $row['academicMajor']
                            ?? $row['specialization']
                            ?? ''
                        ));

                        $section = trim((string)(
                            $row['section']
                            ?? $row['section_name']
                            ?? $row['class_section']
                            ?? $row['year_section']
                            ?? ''
                        ));

                        $documentsComplete =
                            $row['documents_complete'] ?? $row['documentsComplete'] ?? 0;

                        $isComplete =
                            $documentsComplete == 1 ||
                            strtolower(
                                trim(
                                    (string)$documentsComplete
                                )
                            ) === 'true';

                        $approvalStatus = strtolower(trim((string)(
                            $row['documents_approval_status'] ?? 'pending'
                        )));
                        $isApproved = $approvalStatus === 'approved';
                        $isRejected = in_array($approvalStatus, ['rejected', 'disapproved'], true);

                        $ojtStatus = trim((string)($row['ojt_status'] ?? ''));
                        if ($ojtStatus === '') {
                            $ojtStatus = trim((string)($row['deployment_status'] ?? ''));
                        }
                        $isDeployed = strtolower($ojtStatus) === 'deployed';

                        ?>


                        <tr
                            class="student-row"
                            data-newest-order="<?= (int)$studentIndex ?>"
                            data-documents-status="<?= $isComplete ? 'complete' : 'incomplete' ?>"
                            data-approval-status="<?= $isApproved ? 'approved' : ($isRejected ? 'rejected' : 'pending') ?>"
                            data-deployment-status="<?= $isDeployed ? 'deployed' : 'pending' ?>"
                        >


                            <!-- STUDENT ID -->

                            <td>

                                <span class="student-id">

                                    <?= clean($studentId) ?>

                                </span>

                            </td>


                            <!-- NAME -->

                            <td>

                                <span class="student-name">

                                    <?= clean(
                                        trim(
                                            $firstName .
                                            ' ' .
                                            $lastName
                                        )
                                    ) ?>

                                </span>

                            </td>


                            <!-- PROGRAM -->

                            <td>

                                <?= clean($program !== '' ? $program : 'Not specified') ?>

                            </td>

                            <!-- MAJOR -->

                            <td>

                                <?= clean($major !== '' ? $major : 'Not specified') ?>

                            </td>

                            <!-- SECTION -->

                            <td>

                                <?= clean($section !== '' ? $section : 'Not specified') ?>

                            </td>

                            <!-- DOCUMENT COMPLETION -->

                            <td>

                                <?php if ($isComplete): ?>

                                    <span
                                        class="status complete">

                                        <i
                                            class="fa-solid fa-circle-check">
                                        </i>

                                        Complete

                                    </span>

                                <?php else: ?>

                                    <span
                                        class="status incomplete">

                                        <i
                                            class="fa-solid fa-circle-xmark">
                                        </i>

                                        Incomplete

                                    </span>

                                <?php endif; ?>

                            </td>

                            <!-- APPROVAL STATUS -->

                            <td>

                                <?php if ($isApproved): ?>
                                    <span class="status approved">
                                        <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                                        Approved
                                    </span>
                                <?php elseif ($isRejected): ?>
                                    <span class="status rejected">
                                        <i class="fa-solid fa-circle-xmark" aria-hidden="true"></i>
                                        Rejected
                                    </span>
                                <?php else: ?>
                                    <span class="status pending">
                                        <i class="fa-solid fa-clock" aria-hidden="true"></i>
                                        Pending
                                    </span>
                                <?php endif; ?>

                            </td>

                            <!-- DEPLOYMENT STATUS -->

                            <td>

                                <?php if ($isDeployed): ?>
                                    <span class="status deployed">
                                        <i class="fa-solid fa-briefcase" aria-hidden="true"></i>
                                        Deployed
                                    </span>
                                <?php else: ?>
                                    <span class="status pending">
                                        <i class="fa-solid fa-clock" aria-hidden="true"></i>
                                        Pending
                                    </span>
                                <?php endif; ?>

                            </td>


                            <!-- ACTION -->

                            <td>

                                <div class="action-buttons">

                                    <?php if ($studentId !== ''): ?>

                                        <a
                                            class="view-btn"
                                            data-student-documents-view
                                            aria-label="View personal information, OJT company, and uploaded documents for <?= clean(trim($firstName . ' ' . $lastName)) ?>"
                                            title="View student details"
                                            href="adviser_student_documents.php?student_id=<?= urlencode($studentId) ?>">

                                            <i
                                                class="fa-solid fa-eye">
                                            </i>

                                            View

                                        </a>
                                    <?php else: ?>

                                        <span>
                                            No ID
                                        </span>

                                    <?php endif; ?>

                                </div>

                            </td>


                        </tr>


                    <?php endforeach; ?>


                <?php endif; ?>

                <tr id="studentFilterNoResults" hidden>
                    <td colspan="9" class="empty-state">
                        <i class="fa-solid fa-filter-circle-xmark" aria-hidden="true"></i>
                        <h3>No Matching Students</h3>
                        <p>Try changing or clearing the search and status filters.</p>
                    </td>
                </tr>

                </tbody>

            </table>

        </div>
    </div>

    </section>

    <section
        class="dashboard-view-panel"
        id="companyRequestsPanel"
        role="tabpanel"
        aria-labelledby="companyRequestsTab"
        hidden
    >
        <div class="student-section">
            <p class="request-action-message" id="companyRequestActionMessage" role="status" aria-live="polite" hidden></p>

            <?php if ($companyRequestLoadError): ?>
                <p class="request-action-message error" role="alert">Company requests could not be loaded. Please refresh the page or contact an administrator.</p>
            <?php else: ?>
                <div class="table-wrapper">
                    <table class="company-request-table">
                        <thead>
                            <tr>
                                <th>Company Name</th>
                                <th>Address</th>
                                <th>Description</th>
                                <th>Longitude</th>
                                <th>Latitude</th>
                                <th>Requested By</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody id="companyRequestTableBody">
                            <?php if ($ojtCompanyRequests === []): ?>
                                <tr class="company-request-empty-row">
                                    <td colspan="7" class="empty-state">
                                        <i class="fa-solid fa-inbox" aria-hidden="true"></i>
                                        <h3>No Pending Company Requests</h3>
                                        <p>New student requests for your department will appear here.</p>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($ojtCompanyRequests as $request): ?>
                                    <?php
                                    $requestId = clean($request['request_id']);
                                    $companyName = clean($request['company_name'] !== '' ? $request['company_name'] : 'Company name unavailable');
                                    $companyAddress = clean($request['company_address'] !== '' ? $request['company_address'] : 'Address not provided');
                                    $companyDescription = clean($request['company_description'] !== '' ? $request['company_description'] : 'No description provided.');
                                    $studentName = clean($request['student_name']);
                                    $studentNumber = clean($request['student_number']);
                                    $companyLatitude = $request['latitude'] === null ? '' : (string)$request['latitude'];
                                    $companyLongitude = $request['longitude'] === null ? '' : (string)$request['longitude'];
                                    $studentLatitude = $request['student_latitude'] === null ? '' : (string)$request['student_latitude'];
                                    $studentLongitude = $request['student_longitude'] === null ? '' : (string)$request['student_longitude'];
                                    ?>
                                    <tr
                                        class="company-request-row"
                                        data-request-id="<?= $requestId ?>"
                                        data-company-name="<?= clean($request['company_name']) ?>"
                                        data-company-address="<?= clean($request['company_address']) ?>"
                                        data-company-description="<?= clean($request['company_description']) ?>"
                                        data-company-contact="<?= clean($request['company_contact']) ?>"
                                        data-contact-person="<?= clean($request['contact_person']) ?>"
                                        data-company-latitude="<?= clean($companyLatitude) ?>"
                                        data-company-longitude="<?= clean($companyLongitude) ?>"
                                        data-student-name="<?= $studentName ?>"
                                        data-student-number="<?= $studentNumber ?>"
                                        data-submitted-student-name="<?= clean($request['submitted_student_name']) ?>"
                                        data-student-program="<?= clean($request['student_program']) ?>"
                                        data-student-section="<?= clean($request['student_section']) ?>"
                                        data-student-latitude="<?= clean($studentLatitude) ?>"
                                        data-student-longitude="<?= clean($studentLongitude) ?>"
                                        data-student-location-updated-at="<?= clean($request['student_location_updated_at']) ?>"
                                    >
                                        <td><span class="student-name"><?= $companyName ?></span></td>
                                        <td><?= $companyAddress ?></td>
                                        <td><span class="company-request-description"><?= $companyDescription ?></span></td>
                                        <td><?= $companyLongitude !== '' ? clean(number_format((float)$companyLongitude, 6, '.', '')) : 'Not provided' ?></td>
                                        <td><?= $companyLatitude !== '' ? clean(number_format((float)$companyLatitude, 6, '.', '')) : 'Not provided' ?></td>
                                        <td>
                                            <span class="company-requester-name"><?= $studentName ?></span>
                                            <span class="company-requester-number"><?= $studentNumber !== '' ? 'Student No. ' . $studentNumber : 'Student number unavailable' ?></span>
                                        </td>
                                        <td>
                                            <div class="company-request-actions">
                                                <button
                                                    type="button"
                                                    class="request-action-button request-view-button"
                                                    data-company-request-view
                                                    aria-label="View map and details for <?= $companyName ?>"
                                                    title="View company location and request details"
                                                >
                                                    <i class="fa-solid fa-map-location-dot" aria-hidden="true"></i>
                                                    View
                                                </button>
                                                <button
                                                    type="button"
                                                    class="request-action-button request-approve-button"
                                                    data-company-request-action="approve"
                                                    aria-label="Approve request for <?= $companyName ?>"
                                                    title="<?= $request['documents_approved'] ? 'Approve company request' : 'Approve complete student documents before approving a company' ?>"
                                                    <?= $request['documents_approved'] ? '' : 'disabled' ?>
                                                >
                                                    <i class="fa-solid fa-check" aria-hidden="true"></i>
                                                </button>
                                                <button
                                                    type="button"
                                                    class="request-action-button request-reject-button"
                                                    data-company-request-action="reject"
                                                    aria-label="Disapprove request for <?= $companyName ?>"
                                                    title="Disapprove company request and provide a reason"
                                                >
                                                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

</div>

<div
    id="studentDocumentsOverlay"
    class="student-documents-overlay"
    role="dialog"
    aria-modal="true"
    aria-label="Student documents"
    hidden
>
    <div class="student-documents-dialog">
        <button
            type="button"
            class="student-documents-close"
            id="closeStudentDocumentsOverlay"
            aria-label="Close student documents"
        >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
        <iframe
            id="studentDocumentsFrame"
            class="student-documents-frame"
            title="Student documents"
            src="about:blank"
        ></iframe>
    </div>
</div>

<div
    id="companyRequestViewOverlay"
    class="company-request-overlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="companyRequestViewTitle"
    hidden
>
    <div class="company-request-dialog">
        <button type="button" class="company-request-close" data-close-company-request-view aria-label="Close company request details">
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
        <h2 id="companyRequestViewTitle">Company Request Details</h2>
        <p class="company-request-dialog-intro">Review the submitted company information and map before deciding on this request.</p>
        <div class="company-request-details">
            <div class="company-request-detail">
                <strong>Company Name</strong>
                <span id="requestDetailCompanyName"></span>
            </div>
            <div class="company-request-detail">
                <strong>Requested By</strong>
                <span id="requestDetailRequester"></span>
            </div>
            <div class="company-request-detail">
                <strong>Name on Form</strong>
                <span id="requestDetailSubmittedName"></span>
            </div>
            <div class="company-request-detail">
                <strong>Program / Section</strong>
                <span id="requestDetailStudentProgram"></span>
            </div>
            <div class="company-request-detail wide">
                <strong>Address</strong>
                <span id="requestDetailAddress"></span>
            </div>
            <div class="company-request-detail">
                <strong>Company Contact</strong>
                <span id="requestDetailCompanyContact"></span>
            </div>
            <div class="company-request-detail">
                <strong>Contact Person</strong>
                <span id="requestDetailContactPerson"></span>
            </div>
            <div class="company-request-detail wide">
                <strong>Description</strong>
                <span id="requestDetailDescription"></span>
            </div>
            <div class="company-request-detail">
                <strong>Longitude</strong>
                <span id="requestDetailLongitude"></span>
            </div>
            <div class="company-request-detail">
                <strong>Latitude</strong>
                <span id="requestDetailLatitude"></span>
            </div>
        </div>
        <div id="companyRequestMap" class="company-request-map" aria-label="Map showing the requested company location"></div>
        <p id="companyRequestMapNote" class="company-request-map-note" role="status"></p>
    </div>
</div>

<div
    id="companyRequestRejectOverlay"
    class="company-request-overlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="companyRequestRejectTitle"
    hidden
>
    <div class="company-request-dialog">
        <button type="button" class="company-request-close" data-close-company-request-reject aria-label="Close disapproval reason">
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
        <h2 id="companyRequestRejectTitle">Disapprove Pre Application Form</h2>
        <p class="company-request-dialog-intro" id="companyRequestRejectIntro">Provide a reason so the student knows what to address when choosing another company.</p>
        <form class="company-request-review-form" id="companyRequestRejectForm">
            <label for="companyRequestRejectReason">Reason for disapproval</label>
            <textarea id="companyRequestRejectReason" name="reason" maxlength="2000" required></textarea>
            <p class="request-action-message error" id="companyRequestRejectError" role="alert" hidden></p>
            <div class="company-request-review-actions">
                <button type="button" data-close-company-request-reject>Cancel</button>
                <button type="submit" class="submit-rejection">Disapprove Request</button>
            </div>
        </form>
    </div>
</div>


<!-- =======================================================
     JAVASCRIPT
======================================================= -->

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>

const ADVISER_COMPANY_REQUEST_CSRF = <?= json_encode($adviserCompanyRequestCsrfToken) ?>;
const ADVISER_RECORDS_SCOPE_DESCRIPTION = <?= json_encode($recordsScopeDescription, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

const assignedSectionDropdownToggle = document.getElementById("assignedSectionDropdownToggle");
const assignedSectionOptionList = document.getElementById("assignedSectionOptionList");
const assignedSectionDropdownLabel = document.getElementById("assignedSectionDropdownLabel");
const currentAssignedSectionKey = document.getElementById("currentAssignedSectionKey");
const sectionDropdownEmpty = document.getElementById("sectionDropdownEmpty");
const sectionDropdownStatus = document.getElementById("sectionDropdownStatus");
const assignedSectionForm = assignedSectionOptionList
    ? assignedSectionOptionList.closest("form")
    : null;

async function refreshAssignedSectionOptions() {
    if (
        !assignedSectionOptionList ||
        !assignedSectionForm ||
        !assignedSectionDropdownLabel ||
        !currentAssignedSectionKey
    ) {
        return;
    }

    if (sectionDropdownStatus) {
        sectionDropdownStatus.hidden = true;
        sectionDropdownStatus.classList.remove("error");
        sectionDropdownStatus.textContent = "";
    }

    try {
        const response = await fetch("adviser_documents.php?refresh_assignments=1", {
            credentials: "same-origin",
            cache: "no-store",
            headers: { "Accept": "application/json" }
        });
        const payload = await response.json().catch(function () {
            return {};
        });

        if (!response.ok) {
            throw new Error(payload.error || "Your assigned sections could not be refreshed.");
        }
        if (!Array.isArray(payload.assignments)) {
            throw new Error("The server returned an invalid section list.");
        }

        const assignments = payload.assignments.filter(function (assignment) {
            return assignment &&
                typeof assignment.key === "string" &&
                typeof assignment.label === "string";
        });
        const selectedKey = currentAssignedSectionKey.value;
        const selectedAssignment = assignments.find(function (assignment) {
            return assignment.key === selectedKey;
        });
        if (selectedKey !== "" && !selectedAssignment) {
            currentAssignedSectionKey.value = "";
            assignedSectionDropdownLabel.textContent = "All assigned sections";
        } else if (selectedAssignment) {
            assignedSectionDropdownLabel.textContent = selectedAssignment.label;
        }

        const allSectionsOption = document.createElement("button");
        allSectionsOption.type = "submit";
        allSectionsOption.className = "sort-option";
        allSectionsOption.name = "assignment";
        allSectionsOption.value = "";
        allSectionsOption.setAttribute(
            "aria-pressed",
            String(currentAssignedSectionKey.value === "")
        );
        allSectionsOption.textContent = "All assigned sections";
        assignedSectionOptionList.replaceChildren(allSectionsOption);

        assignments.forEach(function (assignment) {
            const option = document.createElement("button");
            option.type = "submit";
            option.className = "sort-option";
            option.name = "assignment";
            option.value = assignment.key;
            option.setAttribute(
                "aria-pressed",
                String(assignment.key === currentAssignedSectionKey.value)
            );
            option.textContent = assignment.label;
            assignedSectionOptionList.appendChild(option);
        });

        if (sectionDropdownEmpty) {
            sectionDropdownEmpty.hidden = assignments.length > 0;
        }
        if (sectionDropdownStatus) {
            sectionDropdownStatus.textContent = assignments.length > 0
                ? "Section list refreshed."
                : "No approved sections yet. Use Add Section to request access.";
            sectionDropdownStatus.hidden = false;
        }
    } catch (error) {
        console.error("Unable to refresh adviser section assignments:", error);
        if (sectionDropdownStatus) {
            sectionDropdownStatus.textContent = error instanceof Error
                ? error.message
                : "Your assigned sections could not be refreshed.";
            sectionDropdownStatus.classList.add("error");
            sectionDropdownStatus.hidden = false;
        }
    }
}

if (assignedSectionDropdownToggle) {
    assignedSectionDropdownToggle.addEventListener("click", refreshAssignedSectionOptions);
}

const sectionRequestToggle = document.getElementById("sectionRequestToggle");
const sectionRequestPanel = document.getElementById("sectionRequestPanel");
const sectionRequestClose = document.getElementById("sectionRequestClose");
const sectionRequestBackdrop = document.getElementById("sectionRequestBackdrop");
const sectionRequestDialog = sectionRequestPanel
    ? sectionRequestPanel.querySelector(".section-request-panel")
    : null;

function openSectionRequestModal() {
    if (!sectionRequestPanel || !sectionRequestToggle) {
        return;
    }

    closeStudentControlMenus();
    sectionRequestPanel.hidden = false;
    document.body.classList.add("section-request-modal-open");
    sectionRequestToggle.setAttribute("aria-expanded", "true");
    document.getElementById("requestedProgram").focus();
}

function closeSectionRequestModal() {
    if (!sectionRequestPanel || sectionRequestPanel.hidden) {
        return;
    }

    sectionRequestPanel.hidden = true;
    document.body.classList.remove("section-request-modal-open");
    if (sectionRequestToggle) {
        sectionRequestToggle.setAttribute("aria-expanded", "false");
    }
    if (assignedSectionDropdownToggle) {
        assignedSectionDropdownToggle.focus();
    }
}

if (sectionRequestToggle) {
    sectionRequestToggle.addEventListener("click", openSectionRequestModal);
}
if (sectionRequestClose) {
    sectionRequestClose.addEventListener("click", closeSectionRequestModal);
}
if (sectionRequestBackdrop) {
    sectionRequestBackdrop.addEventListener("click", closeSectionRequestModal);
}
document.addEventListener("keydown", function (event) {
    if (!sectionRequestPanel || sectionRequestPanel.hidden) {
        return;
    }

    if (event.key === "Escape") {
        event.preventDefault();
        closeSectionRequestModal();
        return;
    }

    if (event.key === "Tab" && sectionRequestDialog) {
        const focusableElements = Array.from(
            sectionRequestDialog.querySelectorAll(
                'button:not([disabled]), input:not([disabled])'
            )
        );
        const firstElement = focusableElements[0];
        const lastElement = focusableElements[focusableElements.length - 1];
        if (!firstElement || !lastElement) {
            return;
        }

        if (event.shiftKey && document.activeElement === firstElement) {
            event.preventDefault();
            lastElement.focus();
        } else if (!event.shiftKey && document.activeElement === lastElement) {
            event.preventDefault();
            firstElement.focus();
        }
    }
});

/* =========================================================
   SWITCH BETWEEN ADVISER RECORD VIEWS
========================================================= */

const adviserViewTabs = Array.from(
    document.querySelectorAll("[data-adviser-view]")
);

function setAdviserDashboardView(viewName, moveFocus) {
    const selectedView = viewName === "companyRequests"
        ? "companyRequests"
        : "studentRecords";
    const heading = document.getElementById("adviserRecordsHeading");
    const description = document.getElementById("adviserRecordsDescription");

    if (heading) {
        heading.textContent = selectedView === "companyRequests"
            ? "Pre Application Form"
            : "Student OJT & Document Records";
    }
    if (description) {
        description.textContent = selectedView === "companyRequests"
            ? "Review company requests from students in your assigned program and section scope."
            : ADVISER_RECORDS_SCOPE_DESCRIPTION;
    }

    adviserViewTabs.forEach(function (tab) {
        const isSelected = tab.dataset.adviserView === selectedView;
        tab.setAttribute("aria-selected", String(isSelected));
        tab.tabIndex = isSelected ? 0 : -1;

        const panel = document.getElementById(tab.getAttribute("aria-controls"));
        if (panel) {
            panel.hidden = !isSelected;
        }

        if (isSelected && moveFocus) {
            tab.focus();
        }
    });

    try {
        sessionStorage.setItem("adviserDocumentsActiveView", selectedView);
    } catch (error) {
        // The view remains usable when session storage is unavailable.
    }
}

adviserViewTabs.forEach(function (tab, index) {
    tab.addEventListener("click", function () {
        setAdviserDashboardView(tab.dataset.adviserView || "studentRecords", false);
    });

    tab.addEventListener("keydown", function (event) {
        if (!["ArrowLeft", "ArrowRight", "Home", "End"].includes(event.key)) {
            return;
        }

        event.preventDefault();
        let nextIndex = index;
        if (event.key === "ArrowRight") {
            nextIndex = (index + 1) % adviserViewTabs.length;
        } else if (event.key === "ArrowLeft") {
            nextIndex = (index - 1 + adviserViewTabs.length) % adviserViewTabs.length;
        } else if (event.key === "Home") {
            nextIndex = 0;
        } else {
            nextIndex = adviserViewTabs.length - 1;
        }

        setAdviserDashboardView(
            adviserViewTabs[nextIndex].dataset.adviserView || "studentRecords",
            true
        );
    });
});

let savedAdviserView = "studentRecords";
try {
    savedAdviserView = sessionStorage.getItem("adviserDocumentsActiveView") || savedAdviserView;
} catch (error) {
    savedAdviserView = "studentRecords";
}
if (window.location.hash === "#company-requests") {
    savedAdviserView = "companyRequests";
}
setAdviserDashboardView(savedAdviserView, false);


/* =========================================================
   COMPANY REQUEST MAP OVERLAY
========================================================= */

const companyRequestViewOverlay =
    document.getElementById("companyRequestViewOverlay");
const companyRequestMapElement =
    document.getElementById("companyRequestMap");
const companyRequestMapNote =
    document.getElementById("companyRequestMapNote");
const companyRequestViewCloseButton =
    document.querySelector("[data-close-company-request-view]");
let companyRequestMap = null;
let lastCompanyRequestViewTrigger = null;

function setRequestDetail(elementId, value, fallback) {
    const element = document.getElementById(elementId);
    if (element) {
        element.textContent = value || fallback;
    }
}

function isValidCoordinate(latitude, longitude) {
    return Number.isFinite(latitude) &&
        Number.isFinite(longitude) &&
        latitude >= -90 && latitude <= 90 &&
        longitude >= -180 && longitude <= 180;
}

function straightLineDistanceMeters(firstLatitude, firstLongitude, secondLatitude, secondLongitude) {
    const earthRadiusMeters = 6371000;
    const toRadians = function (degrees) {
        return degrees * Math.PI / 180;
    };
    const latitudeDelta = toRadians(secondLatitude - firstLatitude);
    const longitudeDelta = toRadians(secondLongitude - firstLongitude);
    const value =
        Math.sin(latitudeDelta / 2) * Math.sin(latitudeDelta / 2) +
        Math.cos(toRadians(firstLatitude)) *
        Math.cos(toRadians(secondLatitude)) *
        Math.sin(longitudeDelta / 2) * Math.sin(longitudeDelta / 2);

    return 2 * earthRadiusMeters * Math.atan2(
        Math.sqrt(value),
        Math.sqrt(1 - value)
    );
}

function clearCompanyRequestMap() {
    if (companyRequestMap) {
        companyRequestMap.remove();
        companyRequestMap = null;
    }
    if (companyRequestMapElement) {
        companyRequestMapElement.replaceChildren();
    }
}

function showCompanyRequestMap(row) {
    clearCompanyRequestMap();
    const companyLatitude = Number(row.dataset.companyLatitude);
    const companyLongitude = Number(row.dataset.companyLongitude);
    const hasCompanyLocation = row.dataset.companyLatitude !== "" &&
        row.dataset.companyLongitude !== "" &&
        isValidCoordinate(companyLatitude, companyLongitude);

    if (!hasCompanyLocation) {
        companyRequestMapNote.textContent =
            "The company request does not contain valid map coordinates.";
        return;
    }

    if (typeof L === "undefined") {
        companyRequestMapNote.textContent =
            "The interactive map could not be loaded. OpenStreetMap coordinates: " +
            companyLatitude.toFixed(6) + ", " + companyLongitude.toFixed(6) + ".";
        const mapLink = document.createElement("a");
        mapLink.href = "https://www.openstreetmap.org/?mlat=" +
            encodeURIComponent(companyLatitude) + "&mlon=" +
            encodeURIComponent(companyLongitude) + "#map=15/" +
            encodeURIComponent(companyLatitude) + "/" +
            encodeURIComponent(companyLongitude);
        mapLink.target = "_blank";
        mapLink.rel = "noopener noreferrer";
        mapLink.textContent = " Open map";
        companyRequestMapNote.appendChild(mapLink);
        return;
    }

    companyRequestMap = L.map(companyRequestMapElement, {
        scrollWheelZoom: false
    }).setView([companyLatitude, companyLongitude], 14);

    L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
        maxZoom: 19,
        attribution: "&copy; OpenStreetMap contributors"
    }).addTo(companyRequestMap);

    const companyPopup = document.createElement("span");
    companyPopup.textContent = "Requested OJT company: " + (row.dataset.companyName || "Company");
    const companyMarker = L.marker([companyLatitude, companyLongitude])
        .addTo(companyRequestMap)
        .bindPopup(companyPopup);
    const mapPoints = [companyMarker];
    const studentLatitude = Number(row.dataset.studentLatitude);
    const studentLongitude = Number(row.dataset.studentLongitude);
    const hasStudentLocation = row.dataset.studentLatitude !== "" &&
        row.dataset.studentLongitude !== "" &&
        isValidCoordinate(studentLatitude, studentLongitude);

    if (hasStudentLocation) {
        const studentPopup = document.createElement("span");
        studentPopup.textContent =
            "Last adviser-shared location: " +
            (row.dataset.studentName || "Student");
        const studentMarker = L.marker([studentLatitude, studentLongitude])
            .addTo(companyRequestMap)
            .bindPopup(studentPopup);
        mapPoints.push(studentMarker);
        L.polyline(
            [
                [studentLatitude, studentLongitude],
                [companyLatitude, companyLongitude]
            ],
            { color: "#1f7a1f", weight: 4, opacity: 0.75, dashArray: "8 8" }
        ).addTo(companyRequestMap);

        const distanceMeters = straightLineDistanceMeters(
            studentLatitude,
            studentLongitude,
            companyLatitude,
            companyLongitude
        );
        const distanceLabel = distanceMeters >= 1000
            ? (distanceMeters / 1000).toFixed(2) + " km"
            : Math.round(distanceMeters) + " m";
        let locationAge = "";
        if (row.dataset.studentLocationUpdatedAt) {
            const locationDate = new Date(row.dataset.studentLocationUpdatedAt);
            if (!Number.isNaN(locationDate.getTime())) {
                locationAge = " The student location was last recorded " +
                    locationDate.toLocaleString() + ".";
            }
        }
        companyRequestMapNote.textContent =
            "Approximate straight-line distance from the last adviser-shared student location: " +
            distanceLabel + "." + locationAge;
    } else {
        companyRequestMapNote.textContent =
            "Only the company location is shown. Distance is unavailable because no location has been shared with this adviser.";
    }

    if (mapPoints.length > 1) {
        companyRequestMap.fitBounds(
            L.featureGroup(mapPoints).getBounds().pad(0.2),
            { maxZoom: 14 }
        );
    }

    window.setTimeout(function () {
        if (companyRequestMap) {
            companyRequestMap.invalidateSize();
        }
    }, 100);
}

function openCompanyRequestView(row, trigger) {
    lastCompanyRequestViewTrigger = trigger;
    setRequestDetail("requestDetailCompanyName", row.dataset.companyName, "Company name unavailable");
    setRequestDetail("requestDetailRequester", row.dataset.studentName, "Student");
    setRequestDetail("requestDetailSubmittedName", row.dataset.submittedStudentName, "Same as student profile");
    setRequestDetail(
        "requestDetailStudentProgram",
        [row.dataset.studentProgram, row.dataset.studentSection].filter(Boolean).join(" / "),
        "Not provided"
    );
    setRequestDetail("requestDetailAddress", row.dataset.companyAddress, "Address not provided");
    setRequestDetail("requestDetailCompanyContact", row.dataset.companyContact, "Not provided");
    setRequestDetail("requestDetailContactPerson", row.dataset.contactPerson, "Not provided");
    setRequestDetail("requestDetailDescription", row.dataset.companyDescription, "No description provided.");
    setRequestDetail("requestDetailLongitude", row.dataset.companyLongitude, "Not provided");
    setRequestDetail("requestDetailLatitude", row.dataset.companyLatitude, "Not provided");
    companyRequestMapNote.textContent = "";
    companyRequestViewOverlay.hidden = false;
    document.body.style.overflow = "hidden";
    companyRequestViewCloseButton.focus();
    window.requestAnimationFrame(function () {
        showCompanyRequestMap(row);
    });
}

function closeCompanyRequestView() {
    companyRequestViewOverlay.hidden = true;
    clearCompanyRequestMap();
    document.body.style.overflow = "";
    if (lastCompanyRequestViewTrigger) {
        lastCompanyRequestViewTrigger.focus();
    }
}

document.querySelectorAll("[data-company-request-view]").forEach(function (button) {
    button.addEventListener("click", function () {
        const row = button.closest(".company-request-row");
        if (row) {
            openCompanyRequestView(row, button);
        }
    });
});

if (companyRequestViewCloseButton) {
    companyRequestViewCloseButton.addEventListener("click", closeCompanyRequestView);
}
if (companyRequestViewOverlay) {
    companyRequestViewOverlay.addEventListener("click", function (event) {
        if (event.target === companyRequestViewOverlay) {
            closeCompanyRequestView();
        }
    });
}


/* =========================================================
   APPROVE / DISAPPROVE COMPANY REQUEST
========================================================= */

const companyRequestTableBody =
    document.getElementById("companyRequestTableBody");
const companyRequestRejectOverlay =
    document.getElementById("companyRequestRejectOverlay");
const companyRequestRejectForm =
    document.getElementById("companyRequestRejectForm");
const companyRequestRejectReason =
    document.getElementById("companyRequestRejectReason");
const companyRequestRejectError =
    document.getElementById("companyRequestRejectError");
const companyRequestActionMessage =
    document.getElementById("companyRequestActionMessage");
let pendingRejectionRow = null;
let lastCompanyRequestRejectTrigger = null;

function showCompanyRequestActionMessage(message, isError) {
    if (!companyRequestActionMessage) {
        return;
    }
    companyRequestActionMessage.textContent = message;
    companyRequestActionMessage.classList.toggle("error", Boolean(isError));
    companyRequestActionMessage.hidden = false;
}

function closeCompanyRequestReject() {
    companyRequestRejectOverlay.hidden = true;
    document.body.style.overflow = "";
    if (companyRequestRejectError) {
        companyRequestRejectError.hidden = true;
        companyRequestRejectError.textContent = "";
    }
    if (lastCompanyRequestRejectTrigger) {
        lastCompanyRequestRejectTrigger.focus();
    }
}

document.querySelectorAll("[data-close-company-request-reject]").forEach(function (button) {
    button.addEventListener("click", closeCompanyRequestReject);
});

if (companyRequestRejectOverlay) {
    companyRequestRejectOverlay.addEventListener("click", function (event) {
        if (event.target === companyRequestRejectOverlay) {
            closeCompanyRequestReject();
        }
    });
}

async function submitCompanyRequestDecision(row, action, reason) {
    const buttons = Array.from(row.querySelectorAll("button"));
    const previousDisabledState = buttons.map(function (button) {
        return button.disabled;
    });
    buttons.forEach(function (button) {
        button.disabled = true;
    });

    const formData = new FormData();
    formData.set("csrf_token", ADVISER_COMPANY_REQUEST_CSRF);
    formData.set("request_id", row.dataset.requestId || "");
    formData.set("action", action);
    formData.set("reason", reason || "");

    try {
        const response = await fetch("adviser_company_request_action.php", {
            method: "POST",
            body: formData,
            credentials: "same-origin"
        });
        let result;
        try {
            result = await response.json();
        } catch (parseError) {
            throw new Error("The server returned an invalid response. Please refresh and try again.");
        }
        if (!response.ok || !result.success) {
            throw new Error(result.message || "Unable to update this company request.");
        }

        try {
            sessionStorage.setItem("adviserDocumentsActiveView", "companyRequests");
        } catch (storageError) {
            // Reloading still updates the request list when storage is unavailable.
        }
        window.location.hash = "company-requests";
        window.location.reload();
    } catch (error) {
        if (action === "reject" && companyRequestRejectError) {
            companyRequestRejectError.textContent =
                error.message || "Unable to disapprove this company request.";
            companyRequestRejectError.hidden = false;
        } else {
            showCompanyRequestActionMessage(
                error.message || "Unable to approve this company request.",
                true
            );
        }
        buttons.forEach(function (button, index) {
            button.disabled = previousDisabledState[index];
        });
    }
}

if (companyRequestTableBody) {
    companyRequestTableBody.addEventListener("click", function (event) {
        const actionButton = event.target.closest("[data-company-request-action]");
        if (!actionButton) {
            return;
        }

        const row = actionButton.closest(".company-request-row");
        if (!row) {
            return;
        }

        const action = actionButton.dataset.companyRequestAction;
        if (action === "approve") {
            if (!window.confirm("Approve " + (row.dataset.companyName || "this company") + " as the student's OJT company?")) {
                return;
            }
            submitCompanyRequestDecision(row, "approve", "");
            return;
        }

        pendingRejectionRow = row;
        lastCompanyRequestRejectTrigger = actionButton;
        document.getElementById("companyRequestRejectIntro").textContent =
            "Provide a reason for disapproving " +
            (row.dataset.companyName || "this company request") +
            ". The student will see the reason in the Homepage notification and can choose another OJT company.";
        companyRequestRejectReason.value = "";
        companyRequestRejectOverlay.hidden = false;
        document.body.style.overflow = "hidden";
        companyRequestRejectReason.focus();
    });
}

if (companyRequestRejectForm) {
    companyRequestRejectForm.addEventListener("submit", function (event) {
        event.preventDefault();
        const reason = companyRequestRejectReason.value.trim();
        if (!pendingRejectionRow || reason === "") {
            companyRequestRejectError.textContent = "Enter a reason for disapproval.";
            companyRequestRejectError.hidden = false;
            companyRequestRejectReason.focus();
            return;
        }

        submitCompanyRequestDecision(pendingRejectionRow, "reject", reason);
    });
}


/* =========================================================
   STUDENT DOCUMENT OVERLAY
========================================================= */

const studentDocumentsOverlay =
    document.getElementById("studentDocumentsOverlay");

const studentDocumentsFrame =
    document.getElementById("studentDocumentsFrame");

const closeStudentDocumentsOverlayButton =
    document.getElementById("closeStudentDocumentsOverlay");

let lastStudentDocumentsTrigger = null;

function closeStudentDocumentsOverlay() {

    if (!studentDocumentsOverlay || !studentDocumentsFrame) {
        return;
    }

    studentDocumentsOverlay.hidden = true;
    studentDocumentsFrame.src = "about:blank";
    document.body.style.overflow = "";

    if (lastStudentDocumentsTrigger) {
        lastStudentDocumentsTrigger.focus();
    }
}

document.querySelectorAll("[data-student-documents-view]").forEach(
    function (viewButton) {

        viewButton.addEventListener("click", function (event) {

            if (!studentDocumentsOverlay || !studentDocumentsFrame) {
                return;
            }

            event.preventDefault();
            lastStudentDocumentsTrigger = viewButton;
            studentDocumentsFrame.src = viewButton.href + "&overlay=1";
            studentDocumentsOverlay.hidden = false;
            document.body.style.overflow = "hidden";
            closeStudentDocumentsOverlayButton.focus();
        });
    }
);

const studentDocumentDownloadFeedback =
    document.getElementById("studentDocumentDownloadFeedback");
const downloadAllStudentDocumentsButton =
    document.getElementById("downloadAllStudentDocuments");

async function downloadAllStudentDocuments() {
    const downloadButton = downloadAllStudentDocumentsButton;
    const originalContent = downloadButton.innerHTML;
    const assignmentInput = document.getElementById("currentAssignedSectionKey");
    const assignment = assignmentInput ? assignmentInput.value : "";
    const params = new URLSearchParams({ assignment });

    downloadButton.disabled = true;
    downloadButton.setAttribute("aria-busy", "true");
    downloadButton.innerHTML =
        '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Preparing...';
    studentDocumentDownloadFeedback.classList.remove("error");
    studentDocumentDownloadFeedback.textContent = "Preparing the ZIP for all students in this records view...";

    try {
        const response = await fetch(
            "download_all_student_documents.php?" + params.toString(),
            {
                credentials: "same-origin",
                cache: "no-store",
                headers: { Accept: "application/zip, application/json" }
            }
        );
        const contentType = (response.headers.get("content-type") || "").toLowerCase();
        if (!response.ok || !contentType.includes("application/zip")) {
            let message = "The student document ZIP could not be created.";
            if (contentType.includes("application/json")) {
                const result = await response.json();
                if (result && result.message) {
                    message = result.message;
                }
            }
            throw new Error(message);
        }

        const archive = await response.blob();
        if (archive.size === 0) {
            throw new Error("The downloaded archive is empty.");
        }

        const disposition = response.headers.get("content-disposition") || "";
        const encodedName = /filename\*=UTF-8''([^;]+)/i.exec(disposition);
        const plainName = /filename="([^"]+)"/i.exec(disposition);
        let downloadName = "Student_OJT_Document_Records.zip";
        if (encodedName) {
            try {
                downloadName = decodeURIComponent(encodedName[1]);
            } catch (error) {
                console.warn("Unable to decode the ZIP filename:", error);
            }
        } else if (plainName) {
            downloadName = plainName[1];
        }

        const objectUrl = URL.createObjectURL(archive);
        const downloadLink = document.createElement("a");
        downloadLink.href = objectUrl;
        downloadLink.download = downloadName;
        document.body.appendChild(downloadLink);
        downloadLink.click();
        downloadLink.remove();
        window.setTimeout(() => URL.revokeObjectURL(objectUrl), 60000);

        const documentCount = Number(response.headers.get("X-Document-Count"));
        const studentCount = Number(response.headers.get("X-Student-Count"));
        studentDocumentDownloadFeedback.textContent =
            "Downloaded " + downloadName +
            (Number.isInteger(documentCount) && documentCount > 0
                ? " with " + documentCount + " document(s)"
                : "") +
            (Number.isInteger(studentCount) && studentCount > 0
                ? " for " + studentCount + " student(s)."
                : ".");
    } catch (error) {
        console.error("Unable to download adviser student documents:", error);
        studentDocumentDownloadFeedback.classList.add("error");
        studentDocumentDownloadFeedback.textContent = error instanceof Error
            ? error.message
            : "Unable to download the student documents.";
    } finally {
        downloadButton.disabled = false;
        downloadButton.removeAttribute("aria-busy");
        downloadButton.innerHTML = originalContent;
    }
}

if (downloadAllStudentDocumentsButton) {
    downloadAllStudentDocumentsButton.addEventListener(
        "click",
        downloadAllStudentDocuments
    );
}

if (closeStudentDocumentsOverlayButton) {
    closeStudentDocumentsOverlayButton.addEventListener(
        "click",
        closeStudentDocumentsOverlay
    );
}

if (studentDocumentsOverlay) {
    studentDocumentsOverlay.addEventListener("click", function (event) {
        if (event.target === studentDocumentsOverlay) {
            closeStudentDocumentsOverlay();
        }
    });
}

document.addEventListener("keydown", function (event) {
    if (event.key !== "Escape") {
        return;
    }

    if (companyRequestRejectOverlay && !companyRequestRejectOverlay.hidden) {
        closeCompanyRequestReject();
    } else if (companyRequestViewOverlay && !companyRequestViewOverlay.hidden) {
        closeCompanyRequestView();
    } else if (studentDocumentsOverlay && !studentDocumentsOverlay.hidden) {
        closeStudentDocumentsOverlay();
    }
});


/* =========================================================
   SEARCH STUDENTS
========================================================= */

const searchInput =
    document.getElementById("searchInput");

const studentTableBody =
    document.querySelector("#studentTable tbody");

const studentFilters = {
    documents: "all",
    approval: "all",
    deployment: "all"
};

const studentFilterNoResults =
    document.getElementById("studentFilterNoResults");

function filterStudentRows() {
    const value = searchInput.value.toLowerCase().trim();
    const rows = Array.from(
        document.querySelectorAll("#studentTable tbody .student-row")
    );
    let visibleCount = 0;

    rows.forEach(function (row) {
        const matchesSearch =
            row.innerText.toLowerCase().includes(value);
        const matchesDocuments =
            studentFilters.documents === "all" ||
            row.dataset.documentsStatus === studentFilters.documents;
        const matchesApproval =
            studentFilters.approval === "all" ||
            row.dataset.approvalStatus === studentFilters.approval;
        const matchesDeployment =
            studentFilters.deployment === "all" ||
            row.dataset.deploymentStatus === studentFilters.deployment;
        const isVisible =
            matchesSearch &&
            matchesDocuments &&
            matchesApproval &&
            matchesDeployment;

        row.style.display = isVisible ? "" : "none";
        if (isVisible) {
            visibleCount++;
        }
    });

    if (studentFilterNoResults) {
        studentFilterNoResults.hidden =
            rows.length === 0 || visibleCount > 0;
    }
}

searchInput.addEventListener("input", filterStudentRows);

const searchButton =
    document.getElementById("searchButton");

searchButton.addEventListener("click", filterStudentRows);

searchInput.addEventListener("keydown", function (event) {
    if (event.key === "Enter") {
        event.preventDefault();
        filterStudentRows();
    }
});

const sortButton =
    document.getElementById("sortButton");

const studentSortOptions =
    document.getElementById("studentSortOptions");

function closeStudentControlMenus() {
    document
        .querySelectorAll(".student-controls .sort-options")
        .forEach(function (menu) {
            menu.hidden = true;
        });

    document
        .querySelectorAll(".student-controls .sort-trigger")
        .forEach(function (button) {
            button.setAttribute("aria-expanded", "false");
        });
}

function toggleStudentControlMenu(button, menu) {
    const shouldOpen = menu.hidden;
    closeStudentControlMenus();
    if (shouldOpen) {
        menu.hidden = false;
        button.setAttribute("aria-expanded", "true");
    }
}

function sortStudentRows(sortMode) {
    if (!studentTableBody) {
        return;
    }

    const rows = Array.from(
        studentTableBody.querySelectorAll(".student-row")
    );

    rows.sort(function (firstRow, secondRow) {
        if (sortMode === "az") {
            const firstName = firstRow.cells[1]?.textContent.trim() || "";
            const secondName = secondRow.cells[1]?.textContent.trim() || "";

            return firstName.localeCompare(
                secondName,
                undefined,
                { sensitivity: "base" }
            );
        }

        return (
            Number(firstRow.dataset.newestOrder) -
            Number(secondRow.dataset.newestOrder)
        );
    });

    rows.forEach(function (row) {
        studentTableBody.appendChild(row);
    });
}

if (sortButton && studentSortOptions) {
    sortButton.addEventListener("click", function () {
        toggleStudentControlMenu(sortButton, studentSortOptions);
    });

    studentSortOptions
        .querySelectorAll("[data-sort-mode]")
        .forEach(function (option) {
            option.addEventListener("click", function () {
                sortStudentRows(option.dataset.sortMode || "newest");
                closeStudentControlMenus();
                sortButton.focus();
            });
        });
}

document.querySelectorAll(".filter-trigger").forEach(function (button) {
    const menu = document.getElementById(button.getAttribute("aria-controls"));
    if (!menu) {
        return;
    }

    button.addEventListener("click", function () {
        toggleStudentControlMenu(button, menu);
    });
});

document.querySelectorAll("[data-filter-field][data-filter-value]").forEach(
    function (option) {
        option.addEventListener("click", function () {
            const field = option.dataset.filterField;
            const value = option.dataset.filterValue;
            const menu = option.closest(".sort-options");
            const button = menu
                ? document.querySelector('[aria-controls="' + menu.id + '"]')
                : null;

            if (!field || !Object.prototype.hasOwnProperty.call(studentFilters, field) || !button) {
                return;
            }

            studentFilters[field] = value;
            const filterLabel = button.querySelector("[data-filter-label]");
            if (filterLabel) {
                const fieldLabel = {
                    documents: "Documents",
                    approval: "Approval",
                    deployment: "Deployment"
                }[field];
                filterLabel.textContent = fieldLabel + ": " + option.textContent.trim();
            }

            menu.querySelectorAll("[data-filter-field]").forEach(function (filterOption) {
                filterOption.setAttribute(
                    "aria-pressed",
                    String(filterOption === option)
                );
            });

            closeStudentControlMenus();
            filterStudentRows();
            button.focus();
        });
    }
);

document.addEventListener("click", function (event) {
    if (!event.target.closest(".student-controls")) {
        closeStudentControlMenus();
    }
});

document.addEventListener("keydown", function (event) {
    if (event.key === "Escape") {
        const expandedButton = document.querySelector(
            '.student-controls .sort-trigger[aria-expanded="true"]'
        );
        closeStudentControlMenus();
        if (expandedButton) {
            expandedButton.focus();
        }
    }
});

filterStudentRows();

</script>


</body>

</html>