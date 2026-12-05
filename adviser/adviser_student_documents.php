<?php

session_start();
include __DIR__ . "/../db_connect.php";
require_once __DIR__ . '/adviser_assignment.php';
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
$overlayMode = isset($_GET['overlay']) && $_GET['overlay'] === '1';

/* =========================================================
   CHECK ADVISER SESSION
========================================================= */

if (
    !isset($_SESSION['adviser']) ||
    !isset($_SESSION['department'])
) {
    header("Location: adviserlogin.php");
    exit();
}

$department = trim(
    (string)($_SESSION['department'] ?? '')
);

$adviserName = trim(
    (string)($_SESSION['adviser'] ?? '')
);


/* =========================================================
   HELPER FUNCTION
========================================================= */

function clean($value)
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

function getStudentProfileValue(array $student, array $fields): string
{
    foreach ($fields as $field) {
        if (
            isset($student[$field]) &&
            trim((string)$student[$field]) !== ''
        ) {
            return trim((string)$student[$field]);
        }
    }

    return '';
}


/* =========================================================
   GET STUDENT ID
========================================================= */

$studentId = trim(
    (string)($_GET['student_id'] ?? '')
);

if ($studentId === '') {

    header("Location: adviser_documents.php");
    exit();
}


/* =========================================================
   VARIABLES
========================================================= */

$student = null;
$studentMongoId = null;
$documents = [];
$requiredDocuments = [];
$documentLoadError = '';
$errorMessage = '';
$adviserAssignmentAccount = null;
$assignedProgramSections = [];
try {
    $adviserAssignmentAccount = adviserFindCurrentAssignmentAccount($conn);
    if ($adviserAssignmentAccount !== null) {
        $assignedProgramSections = adviserAssignedProgramSections(
            $adviserAssignmentAccount['document']
        );
    }
} catch (Throwable $e) {
    error_log('Adviser student assignment verification failed: ' . $e->getMessage());
    $errorMessage = 'Unable to verify your program and section assignments.';
}


/* =========================================================
   GET STUDENT INFORMATION
========================================================= */

try {

    $studentsCollection = getStudentsCollection();

    /*
     * Adviser can only view students
     * belonging to their department.
     */

    $studentIdentifierFields = [
        'student_number',
        'student_id',
        'studentId',
        'studentID',
        'id_number',
        'school_id'
    ];
    $studentIdentifierQueries = [];
    foreach ($studentIdentifierFields as $field) {
        $studentIdentifierQueries[] = [$field => $studentId];
        if (ctype_digit($studentId)) {
            $studentIdentifierQueries[] = [$field => (int) $studentId];
        }
    }
    $studentDoc = null;
    if (
        $adviserAssignmentAccount !== null &&
        $assignedProgramSections !== [] &&
        $department !== ''
    ) {
        $studentQuery = [
            '$and' => [
                ['$or' => $studentIdentifierQueries],
                ['$or' => [
                    ['department' => new MongoDB\BSON\Regex(
                        '^' . preg_quote($department, '/') . '$',
                        'i'
                    )],
                    ['dept' => new MongoDB\BSON\Regex(
                        '^' . preg_quote($department, '/') . '$',
                        'i'
                    )]
                ]],
                adviserStudentProgramSectionQuery($assignedProgramSections)
            ]
        ];
        $studentDoc = $studentsCollection->findOne($studentQuery);
    }

    if ($studentDoc !== null) {
        $candidateStudent = json_decode(json_encode($studentDoc), true);
        if (
            is_array($candidateStudent) &&
            adviserStudentMatchesProgramSection($candidateStudent, $assignedProgramSections)
        ) {
            $studentMongoId = $studentDoc['_id'] ?? null;
            $student = $candidateStudent;
        }
    }

    if ($student === null && $errorMessage === '') {
        $errorMessage = $assignedProgramSections === []
            ? 'Your account does not have an approved program and section assignment.'
            : 'Student not found or the student does not belong to your assigned program and section.';
    }


} catch (Throwable $e) {

    error_log(
        "Adviser student load error: " .
        $e->getMessage()
    );

    $errorMessage =
        "Unable to load student information.";
}


/* =========================================================
   LOAD CURRENT REQUIRED DOCUMENTS AND SUBMISSIONS
========================================================= */

if ($student !== null) {

    try {

        $documentsCollection = getDocumentsCollection();
        $requirementsCollection = $conn->selectCollection('document_requirements');
        $identifierFields = [
            'student_number',
            'student_id',
            'studentId',
            'studentID',
            'id_number',
            'school_id',
            'id'
        ];
        $studentIdentifiers = [$studentId];

        foreach ($identifierFields as $field) {
            $value = trim((string)($student[$field] ?? ''));
            if ($value !== '') {
                $studentIdentifiers[] = $value;
            }
        }

        $studentIdentifiers = array_values(array_unique($studentIdentifiers));
        $documentIdentifierQueries = [];
        foreach ($identifierFields as $field) {
            foreach ($studentIdentifiers as $identifier) {
                $documentIdentifierQueries[] = [$field => $identifier];
                if (ctype_digit($identifier)) {
                    $documentIdentifierQueries[] = [$field => (int)$identifier];
                }
            }
        }

        $studentDocumentQuery = ['$or' => $documentIdentifierQueries];
        $legacyDocument = $documentsCollection->findOne([
            '$and' => [
                $studentDocumentQuery,
                ['record_type' => ['$ne' => 'requirement_submission']]
            ]
        ]);
        $documents = $legacyDocument
            ? (array)$legacyDocument
            : [];

        $legacyCustomRequirements = (array)($documents['custom_requirements'] ?? []);
        $legacyCustomUploadDates = (array)($documents['custom_requirements_uploaded_at'] ?? []);
        $submissionsByRequirement = [];

        foreach ($documentsCollection->find(
            [
                '$and' => [
                    $studentDocumentQuery,
                    ['record_type' => 'requirement_submission']
                ]
            ],
            ['sort' => ['date_uploaded' => -1]]
        ) as $submission) {
            $submission = (array)$submission;
            $requirementId = strtolower(trim((string)($submission['requirement_id'] ?? '')));
            $file = trim((string)($submission['file_path'] ?? ''));
            if ($requirementId !== '' && $file !== '' && !isset($submissionsByRequirement[$requirementId])) {
                $submissionsByRequirement[$requirementId] = [
                    'file' => $file,
                    'uploaded_at' => $submission['date_uploaded'] ?? $submission['uploaded_at'] ?? ''
                ];
            }
        }

        foreach ($requirementsCollection->find(
            [
                'status' => 'active',
                'is_required' => ['$in' => [1, true]]
            ],
            ['sort' => ['created_at' => 1, 'requirement_name' => 1]]
        ) as $requirement) {
            $requirement = (array)$requirement;
            $requirementId = trim((string)($requirement['_id'] ?? ''));
            $requirementName = trim((string)(
                $requirement['requirement_name']
                ?? $requirement['name']
                ?? $requirement['title']
                ?? ''
            ));

            if ($requirementId === '' || $requirementName === '') {
                continue;
            }

            $normalizedId = strtolower($requirementId);
            $submission = $submissionsByRequirement[$normalizedId] ?? null;
            $file = $submission['file'] ?? trim((string)($legacyCustomRequirements[$requirementId] ?? ''));
            $uploadedAt = $submission['uploaded_at'] ?? ($legacyCustomUploadDates[$requirementId] ?? '');

            if ($file === '') {
                $legacyField = match (strtolower(preg_replace('/[^a-z0-9]+/i', ' ', $requirementName) ?? '')) {
                    'registration form', 'ojt registration form', 'registration' => 'reg_form',
                    'resume', 'resume cv', 'cv', 'curriculum vitae' => 'cv',
                    'mou', 'memorandum of understanding', 'memorandum understanding' => 'mou',
                    'endorsement', 'endorsement letter' => 'endorsement',
                    default => ''
                };
                $file = $legacyField !== ''
                    ? trim((string)($documents[$legacyField] ?? ''))
                    : '';
                $uploadedAt = $file !== ''
                    ? ($documents[$legacyField . '_uploaded_at'] ?? '')
                    : '';
            }

            $requiredDocuments[] = [
                'id' => $requirementId,
                'name' => $requirementName,
                'file' => $file,
                'uploaded_at' => $uploadedAt
            ];
        }

    } catch (Throwable $e) {

        error_log(
            "Adviser student documents load error: " .
            $e->getMessage()
        );

        $documentLoadError =
            "Unable to load the latest required documents and student uploads. Please refresh the page or contact support.";
    }
}


/* =========================================================
   STUDENT INFORMATION
========================================================= */

$firstName =
    $student['first_name'] ?? '';

$lastName =
    $student['last_name'] ?? '';

$fullName =
    trim(
        (string)$firstName .
        ' ' .
        (string)$lastName
    );

$studentDepartment =
    $student['department'] ?? '';

$program = getStudentProfileValue(
    $student,
    ['program', 'academic_program', 'academicProgram', 'course']
);

$email =
    $student['email_address'] ??
    ($student['email'] ?? '');

$contactNumber =
    $student['contact_number'] ?? '';

$company = getStudentProfileValue(
    $student ?? [],
    [
        'company',
        'company_name',
        'companyName',
        'ojt_company',
        'ojt_company_name',
        'chosen_ojt_company',
        'assigned_company',
        'deployment_company'
    ]
);

if ($company === '' && $student !== null) {
    $deploymentIdentifiers = array_unique(array_filter([
        $studentId,
        trim((string)($student['student_number'] ?? '')),
        trim((string)($student['student_id'] ?? '')),
        trim((string)($student['studentId'] ?? '')),
        trim((string)($student['studentID'] ?? '')),
        trim((string)($student['id_number'] ?? '')),
        trim((string)($student['school_id'] ?? ''))
    ], static fn(string $identifier): bool => $identifier !== ''));

    $deploymentIdentifierQueries = [];
    foreach ($deploymentIdentifiers as $identifier) {
        foreach (['student_id', 'student_number', 'studentId', 'studentID', 'id_number', 'school_id'] as $field) {
            $deploymentIdentifierQueries[] = [$field => $identifier];
            if (ctype_digit($identifier)) {
                $deploymentIdentifierQueries[] = [$field => (int)$identifier];
            }
        }
    }

    if ($deploymentIdentifierQueries !== []) {
        try {
            $deployment = $conn
                ->selectCollection('deployments')
                ->findOne(
                    ['$or' => $deploymentIdentifierQueries],
                    ['sort' => ['_id' => -1]]
                );

            if ($deployment) {
                $company = getStudentProfileValue(
                    (array)$deployment,
                    [
                        'company_name',
                        'ojt_company',
                        'company',
                        'companyName',
                        'companyNameSelected'
                    ]
                );
            }
        } catch (Throwable $e) {
            error_log(
                'Adviser student deployment company lookup error: ' .
                $e->getMessage()
            );
        }
    }
}

if (
    $company === '' &&
    $studentMongoId instanceof MongoDB\BSON\ObjectId
) {
    try {
        $companyRecord = $conn
            ->selectCollection('company')
            ->findOne(['student_id' => $studentMongoId]);

        if ($companyRecord) {
            $company = getStudentProfileValue(
                (array)$companyRecord,
                ['name', 'company_name', 'companyName']
            );
        }
    } catch (Throwable $e) {
        error_log(
            'Adviser assigned company lookup error: ' .
            $e->getMessage()
        );
    }
}

$ojtStatus =
    $student['ojt_status'] ?? '';

$isDeployed =
    strtolower(
        trim(
            (string)$ojtStatus
        )
    ) === 'deployed';


/* =========================================================
   FORMAT DOCUMENT DATE
========================================================= */

function formatAdviserDocumentDate($value): string
{
    try {
        if ($value instanceof MongoDB\BSON\UTCDateTime) {
            return $value->toDateTime()
                ->setTimezone(new DateTimeZone('Asia/Manila'))
                ->format('M d, Y h:i A');
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('Asia/Manila'))
                ->format('M d, Y h:i A');
        }

        if (is_string($value) && trim($value) !== '') {
            $timestamp = strtotime($value);
            if ($timestamp !== false) {
                return (new DateTimeImmutable('@' . $timestamp))
                    ->setTimezone(new DateTimeZone('Asia/Manila'))
                    ->format('M d, Y h:i A');
            }
        }
    } catch (Throwable $e) {
        error_log('Adviser document date formatting failed: ' . $e->getMessage());
    }

    return '';
}


/* =========================================================
   NORMALIZE DOCUMENT PATH
========================================================= */

function documentUrl($file)
{
    $file = trim((string)$file);

    if ($file === '') {
        return '';
    }

    if (
        str_starts_with(strtolower($file), 'http://') ||
        str_starts_with(strtolower($file), 'https://') ||
        str_starts_with(strtolower($file), 'data:')
    ) {
        return $file;
    }

    $file = str_replace('\\', '/', $file);
    $file = preg_replace('#^\./#', '', $file) ?? $file;

    if (str_starts_with(strtolower($file), 'students_documents/')) {
        $normalized = ltrim($file, '/');
        return '../view_document.php?file=' . rawurlencode($normalized);
    }

    if (str_starts_with(strtolower($file), 'uploads/')) {
        $normalized = ltrim($file, '/');
    } else {
        $normalized = 'uploads/' . ltrim($file, '/');
    }

    return '../view_document.php?file=' . rawurlencode($normalized);
}


/* =========================================================
   DOCUMENT COUNTS
========================================================= */

$totalDocuments =
    count(
        $requiredDocuments
    );

$uploadedDocuments = 0;


foreach ($requiredDocuments as $requiredDocument) {
    if ($requiredDocument['file'] !== '') {
        $uploadedDocuments++;
    }
}


$missingDocuments =
    $totalDocuments -
    $uploadedDocuments;

?>

<!DOCTYPE html>

<html lang="en">

<head>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0"
>

<title>
    Student Documents | OJTRACK
</title>


<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"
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

body.overlay-mode {

    min-height: 100vh;
}


body.overlay-mode #adviser-sidebar,
body.overlay-mode > .sidebar {

    display: none !important;
}


body.overlay-mode .main {

    width: 100%;

    min-height: 100vh;

    margin-left: 0;

    padding: 24px;
}


body.overlay-mode .back-btn {

    display: none;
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

    width:
        calc(100% - 260px);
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
        1px solid
        rgba(20,82,20,0.06);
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
   HEADER ACTIONS
========================================================= */

.header-actions {

    display: flex;

    align-items: center;

    gap: 10px;

    flex-wrap: wrap;
}


.back-btn {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 8px;

    text-decoration: none;

    padding: 11px 17px;

    border-radius: 10px;

    font-size: 13px;

    font-weight: 700;

    transition: 0.2s;
}


.back-btn {

    background: #eef5ef;

    color: var(--green-dark);

    border:
        1px solid #d9e8da;
}


.back-btn:hover {

    background: #e2efe3;

    transform:
        translateY(-2px);
}


/* =========================================================
   STUDENT PROFILE
========================================================= */

.student-profile {

    background: white;

    padding: 25px;

    border-radius: 18px;

    box-shadow: var(--shadow);

    border:
        1px solid
        rgba(20,82,20,0.05);

    margin-bottom: 25px;
}


.profile-header {

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 20px;

    margin-bottom: 22px;
}


.profile-title {

    display: flex;

    align-items: center;

    gap: 15px;
}


.profile-icon {

    width: 55px;
    height: 55px;

    display: flex;

    align-items: center;
    justify-content: center;

    border-radius: 15px;

    background:
        linear-gradient(
            135deg,
            #e5f5e7,
            #d6efda
        );

    color: var(--green-dark);

    font-size: 23px;
}


.profile-title h2 {

    color: var(--green-dark);

    font-size: 21px;

    font-weight: 800;

    margin-bottom: 4px;
}


.profile-title p {

    color: var(--text-muted);

    font-size: 13px;
}


/* =========================================================
   STUDENT STATUS
========================================================= */

.ojt-status {

    display: inline-flex;

    align-items: center;

    gap: 7px;

    padding: 8px 14px;

    border-radius: 30px;

    font-size: 12px;

    font-weight: 800;

    white-space: nowrap;
}


.ojt-status.deployed {

    background: #e7f7ea;

    color: #176b24;
}


.ojt-status.not-deployed {

    background: #fff3df;

    color: #a35c00;
}


/* =========================================================
   STUDENT INFORMATION GRID
========================================================= */

.info-grid {

    display: grid;

    grid-template-columns:
        repeat(3, minmax(180px, 1fr));

    gap: 15px;
}


.info-box {

    background: #f8fbf8;

    border:
        1px solid #e5eee6;

    border-radius: 13px;

    padding: 15px;
}


.info-label {

    display: block;

    color: var(--text-muted);

    font-size: 10px;

    text-transform: uppercase;

    letter-spacing: 0.6px;

    font-weight: 800;

    margin-bottom: 5px;
}


.info-value {

    display: block;

    color: #1f2937;

    font-size: 13px;

    font-weight: 700;

    word-break: break-word;
}


/* =========================================================
   DOCUMENT SECTION
========================================================= */

.document-section {

    background: white;

    padding: 25px;

    border-radius: 18px;

    box-shadow: var(--shadow);

    border:
        1px solid
        rgba(20,82,20,0.05);
}


.section-header {

    display: flex;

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
   DOCUMENT SUMMARY
========================================================= */

.document-summary {

    display: flex;

    align-items: center;

    gap: 10px;

    flex-wrap: wrap;
}


.summary-badge {

    display: inline-flex;

    align-items: center;

    gap: 6px;

    padding: 7px 12px;

    border-radius: 20px;

    font-size: 11px;

    font-weight: 800;
}


.summary-badge.uploaded {

    background: #e7f7ea;

    color: #176b24;
}


.summary-badge.missing {

    background: #fff0f0;

    color: #b42318;
}


/* =========================================================
   DOCUMENT LIST
========================================================= */

.document-list {

    display: grid;

    gap: 12px;
}


.document-item {

    display: grid;

    grid-template-columns:
        minmax(250px, 1fr)
        auto
        auto;

    align-items: center;

    gap: 20px;

    padding: 17px;

    background: #f8fbf8;

    border:
        1px solid #e5eee6;

    border-radius: 13px;

    transition: 0.2s;
}


.document-item:hover {

    background: #f4faf5;

    transform:
        translateY(-1px);

    box-shadow:
        0 5px 15px
        rgba(20,82,20,0.06);
}


.document-info {

    display: flex;

    align-items: center;

    gap: 13px;

    min-width: 0;
}


.document-icon {

    width: 43px;
    height: 43px;

    flex-shrink: 0;

    display: flex;

    align-items: center;
    justify-content: center;

    background: #e6f5e8;

    color: var(--green-dark);

    border-radius: 11px;

    font-size: 17px;
}


.document-name {

    color: #1f2937;

    font-size: 14px;

    font-weight: 800;

    margin-bottom: 3px;
}


.document-file {

    color: var(--text-muted);

    font-size: 11px;

    word-break: break-all;
}


/* =========================================================
   DOCUMENT STATUS
========================================================= */

.document-status {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 6px;

    padding: 6px 11px;

    border-radius: 25px;

    font-size: 11px;

    font-weight: 800;

    white-space: nowrap;
}


.document-status.uploaded {

    background: #e7f7ea;

    color: #176b24;
}


.document-status.missing {

    background: #fff0f0;

    color: #b42318;
}

.document-load-error {

    margin-bottom: 18px;
    padding: 14px 16px;
    border: 1px solid #fecaca;
    border-radius: 12px;
    background: #fef2f2;
    color: #991b1b;
    line-height: 1.5;
}

.document-empty-state {

    padding: 24px;
    border: 1px dashed #cbd5e1;
    border-radius: 14px;
    color: #64748b;
    text-align: center;
}


/* =========================================================
   DOCUMENT ACTION
========================================================= */

.document-actions {

    display: flex;

    align-items: center;

    gap: 7px;

    flex-shrink: 0;
}


.view-document {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 6px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );

    color: white;

    text-decoration: none;

    padding: 9px 13px;

    border-radius: 8px;

    font-size: 11px;

    font-weight: 700;

    transition: 0.2s;
}


.view-document:hover {

    transform:
        translateY(-2px);

    box-shadow:
        0 6px 14px
        rgba(20,82,20,0.2);
}


.download-document {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 6px;

    background: #eef5ef;

    color: var(--green-dark);

    text-decoration: none;

    padding: 9px 13px;

    border-radius: 8px;

    font-size: 11px;

    font-weight: 700;

    border:
        1px solid #d7e7d9;

    transition: 0.2s;
}


.download-document:hover {

    background: #e1efe3;

    transform:
        translateY(-2px);
}


/* =========================================================
   ERROR MESSAGE
========================================================= */

.error-box {

    background: white;

    padding: 50px 25px;

    border-radius: 18px;

    box-shadow: var(--shadow);

    text-align: center;

    border:
        1px solid
        rgba(20,82,20,0.05);
}


.error-box i {

    font-size: 45px;

    color: #b42318;

    margin-bottom: 15px;
}


.error-box h2 {

    color: #374151;

    margin-bottom: 8px;
}


.error-box p {

    color: var(--text-muted);

    font-size: 13px;

    margin-bottom: 20px;
}


/* =========================================================
   RESPONSIVE
========================================================= */

@media (max-width: 1000px) {

    .info-grid {

        grid-template-columns:
            repeat(2, 1fr);
    }

    .document-item {

        grid-template-columns: 1fr auto;
    }

    .document-info {

        grid-column: 1 / -1;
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

    .header-actions {

        width: 100%;
    }

    .back-btn {

        flex: 1;
    }

    .profile-header {

        flex-direction: column;

        align-items: flex-start;
    }

    .info-grid {

        grid-template-columns: 1fr;
    }

    .section-header {

        flex-direction: column;

        align-items: flex-start;
    }

    .document-item {

        grid-template-columns: 1fr;
    }

    .document-actions {

        width: 100%;
    }

    .view-document,
    .download-document {

        flex: 1;
    }
}

</style>

</head>


<body class="<?= $overlayMode ? 'overlay-mode' : '' ?>">


<!-- =======================================================
     SIDEBAR
======================================================= -->

<?php include __DIR__ . '/adviser_sidebar.php'; ?>
<div class="sidebar">

    <h2>
        <?= clean($department) ?> ADVISER
    </h2>


    <a
        href="adviserpage.php"
    >

        <i class="fa-solid fa-chart-line"></i>

        <span>
            Dashboard
        </span>

    </a>


    <a
        href="adviser_documents.php"
        class="active"
    >

        <i class="fa-solid fa-file-lines"></i>

        <span>
            Student Documents
        </span>

    </a>


    <a
        href="adviser_monitoring.php"
    >

        <i class="fa-solid fa-location-crosshairs"></i>

        <span>
            OJT Monitoring
        </span>

    </a>


    <a
        href="adviser_evaluation.php"
    >

        <i class="fa-solid fa-clipboard-check"></i>

        <span>
            Student Evaluation
        </span>

    </a>


    <a
        href="adviserlogout.php"
    >

        <i class="fa-solid fa-right-from-bracket"></i>

        <span>
            Logout
        </span>

    </a>

</div>


<!-- =======================================================
     MAIN
======================================================= -->

<div class="main">


<?php if ($student === null): ?>


    <!-- ===================================================
         ERROR
    =================================================== -->

    <div class="error-box">

        <i
            class="fa-solid fa-circle-exclamation"
        ></i>


        <h2>
            Student Not Found
        </h2>


        <p>
            <?= clean($errorMessage) ?>
        </p>


        <a
            href="adviser_documents.php"
            class="back-btn"
        >

            <i
                class="fa-solid fa-arrow-left"
            ></i>

            Back to Student Documents

        </a>

    </div>


<?php else: ?>


    <!-- ===================================================
         HEADER
    =================================================== -->

    <div class="header">


        <div>

            <h1>
                Student Documents
            </h1>

            <p>
                View the documents submitted by
                <?= clean($fullName) ?>.
            </p>

        </div>


        <div class="header-actions">


            <!-- BACK -->

            <a
                href="adviser_documents.php"
                class="back-btn"
            >

                <i
                    class="fa-solid fa-arrow-left"
                ></i>

                Back

            </a>


        </div>

    </div>


    <!-- ===================================================
         STUDENT PROFILE
    =================================================== -->

    <div class="student-profile">


        <div class="profile-header">


            <div class="profile-title">


                <div class="profile-icon">

                    <i
                        class="fa-solid fa-user-graduate"
                    ></i>

                </div>


                <div>

                    <h2>
                        <?= clean($fullName) ?>
                    </h2>

                    <p>

                        Student ID:

                        <?= clean($studentId) ?>

                    </p>

                </div>

            </div>


            <?php if ($isDeployed): ?>

                <span
                    class="ojt-status deployed"
                >

                    <i
                        class="fa-solid fa-circle-check"
                    ></i>

                    Deployed

                </span>

            <?php else: ?>

                <span
                    class="ojt-status not-deployed"
                >

                    <i
                        class="fa-solid fa-clock"
                    ></i>

                    Not Deployed

                </span>

            <?php endif; ?>


        </div>


        <!-- =================================================
             STUDENT INFORMATION
        ================================================== -->

        <div class="info-grid">


            <!-- STUDENT ID -->

            <div class="info-box">

                <span class="info-label">
                    Student ID
                </span>

                <span class="info-value">
                    <?= clean($studentId) ?>
                </span>

            </div>


            <!-- NAME -->

            <div class="info-box">

                <span class="info-label">
                    Name
                </span>

                <span class="info-value">
                    <?= clean($fullName) ?>
                </span>

            </div>


            <!-- DEPARTMENT -->

            <div class="info-box">

                <span class="info-label">
                    Department
                </span>

                <span class="info-value">

                    <?= clean(
                        $studentDepartment !== ''
                            ? $studentDepartment
                            : 'Not specified'
                    ) ?>

                </span>

            </div>


            <!-- PROGRAM -->

            <div class="info-box">

                <span class="info-label">
                    Program
                </span>

                <span class="info-value">

                    <?= clean(
                        $program !== ''
                            ? $program
                            : 'Not specified'
                    ) ?>

                </span>

            </div>


            <!-- EMAIL -->

            <div class="info-box">

                <span class="info-label">
                    Email Address
                </span>

                <span class="info-value">

                    <?= clean(
                        $email !== ''
                            ? $email
                            : 'Not specified'
                    ) ?>

                </span>

            </div>


            <!-- COMPANY -->

            <div class="info-box">

                <span class="info-label">
                    Company
                </span>

                <span class="info-value">

                    <?= clean(
                        $company !== ''
                            ? $company
                            : 'Not assigned'
                    ) ?>

                </span>

            </div>


        </div>

    </div>


    <!-- ===================================================
         DOCUMENT SECTION
    =================================================== -->

    <div class="document-section">


        <div class="section-header">


            <div>

                <h2>
                    Required Documents
                </h2>

                <p>
                    Required OJT documents submitted by
                    <?= clean($fullName) ?>.
                </p>

            </div>


            <?php if ($documentLoadError === '' && $requiredDocuments !== []): ?>
                <div class="document-summary">


                    <span
                        class="summary-badge uploaded"
                    >

                        <i
                            class="fa-solid fa-circle-check"
                        ></i>

                        <?= $uploadedDocuments ?>

                        Uploaded

                    </span>


                    <span
                        class="summary-badge missing"
                    >

                        <i
                            class="fa-solid fa-circle-xmark"
                        ></i>

                        <?= $missingDocuments ?>

                        Missing

                    </span>


                </div>
            <?php endif; ?>

        </div>


        <!-- =================================================
             DOCUMENT LIST
        ================================================== -->

        <?php if ($documentLoadError !== ''): ?>
            <div class="document-load-error" role="alert">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <?= clean($documentLoadError) ?>
            </div>
        <?php elseif ($requiredDocuments === []): ?>
            <div class="document-empty-state">
                No active required documents are configured for students at this time.
            </div>
        <?php else: ?>
        <div class="document-list">


        <?php foreach ($requiredDocuments as $requiredDocument): ?>


            <?php

            $documentName = $requiredDocument['name'];
            $documentValue = $requiredDocument['file'];
            $hasDocument = $documentValue !== '';
            $fileUrl = $hasDocument ? documentUrl($documentValue) : '';
            $uploadedAt = $hasDocument
                ? formatAdviserDocumentDate($requiredDocument['uploaded_at'])
                : '';
            $displayFileName = basename(str_replace('\\', '/', $documentValue));

            ?>


            <div class="document-item">


                <!-- =================================================
                     DOCUMENT INFORMATION
                ================================================== -->

                <div class="document-info">


                    <div class="document-icon">

                        <i
                            class="fa-solid fa-file-lines"
                        ></i>

                    </div>


                    <div>

                        <div class="document-name">

                            <?= clean($documentName) ?>

                        </div>


                        <?php if ($hasDocument): ?>

                            <div class="document-file">

                                <?= clean($displayFileName) ?>

                            </div>
                            <?php if ($uploadedAt !== ''): ?>
                                <div class="document-file">
                                    Uploaded <?= clean($uploadedAt) ?>
                                </div>
                            <?php endif; ?>

                        <?php else: ?>

                            <div class="document-file">

                                No document uploaded.

                            </div>

                        <?php endif; ?>


                    </div>


                </div>


                <!-- =================================================
                     DOCUMENT STATUS
                ================================================== -->

                <div>


                    <?php if ($hasDocument): ?>

                        <span
                            class="document-status uploaded"
                        >

                            <i
                                class="fa-solid fa-circle-check"
                            ></i>

                            Uploaded

                        </span>

                    <?php else: ?>

                        <span
                            class="document-status missing"
                        >

                            <i
                                class="fa-solid fa-circle-xmark"
                            ></i>

                            Not Uploaded

                        </span>

                    <?php endif; ?>


                </div>


                <!-- =================================================
                     DOCUMENT ACTION
                ================================================== -->

                <div class="document-actions">


                    <?php if ($hasDocument): ?>


                        <!-- VIEW -->

                        <a
                            href="<?= clean($fileUrl) ?>"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="view-document"
                        >

                            <i
                                class="fa-solid fa-eye"
                            ></i>

                            View

                        </a>


                        <!-- DOWNLOAD -->

                        <a
                            href="<?= clean($fileUrl) ?>"
                            download
                            class="download-document"
                        >

                            <i
                                class="fa-solid fa-download"
                            ></i>

                            Download

                        </a>


                    <?php else: ?>


                        <span
                            class="document-status missing"
                        >

                            <i
                                class="fa-solid fa-file-circle-xmark"
                            ></i>

                            No File

                        </span>


                    <?php endif; ?>


                </div>


            </div>


        <?php endforeach; ?>


        </div>
        <?php endif; ?>

    </div>


<?php endif; ?>


</div>


</body>

</html>