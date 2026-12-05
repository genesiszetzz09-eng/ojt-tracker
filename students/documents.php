<?php

session_start();

require_once __DIR__ . '/../db_connect.php';

/* =========================================================
   CHECK STUDENT SESSION
========================================================= */

if (!isset($_SESSION['student_id'])) {
    header('Location: ../index.php');
    exit();
}

$student_id = (string)$_SESSION['student_id'];
$requestScript = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
$servedFromStudentsDirectory = str_ends_with($requestScript, '/students/documents.php');
$uploadAction = $servedFromStudentsDirectory
    ? 'upload_documents.php'
    : 'students/upload_documents.php';
$archivePageUrl = $servedFromStudentsDirectory
    ? 'archived_documents.php'
    : 'students/archived_documents.php';

$studentDocument = null;
$studentRecord = null;
$submittedRequirementRecords = [];

try {
    $studentsCollection = getStudentsCollection();
    $studentIdentityClauses = [];
    foreach (
        ['student_id', 'student_number', 'studentId', 'studentID', 'id', 'id_number', 'school_id']
        as $identifierField
    ) {
        $studentIdentityClauses[] = [$identifierField => $student_id];
    }
    $studentRecord = $studentsCollection->findOne([
        '$or' => $studentIdentityClauses
    ]);
    if (!$studentRecord && ctype_digit($student_id)) {
        $numericIdentityClauses = [];
        foreach (
            ['student_id', 'student_number', 'studentId', 'studentID', 'id', 'id_number', 'school_id']
            as $identifierField
        ) {
            $numericIdentityClauses[] = [$identifierField => (int)$student_id];
        }
        $studentRecord = $studentsCollection->findOne([
            '$or' => $numericIdentityClauses
        ]);
    }

    $documentIdentityValues = [$student_id => true];
    foreach (
        ['student_id', 'student_number', 'studentId', 'studentID', 'id', 'id_number', 'school_id']
        as $field
    ) {
        $identifier = trim((string)($studentRecord[$field] ?? ''));
        if ($identifier !== '') {
            $documentIdentityValues[$identifier] = true;
        }
    }

    $documentIdentityClauses = [];
    foreach (array_keys($documentIdentityValues) as $identifier) {
        foreach (
            ['student_id', 'student_number', 'studentId', 'studentID', 'id', 'id_number', 'school_id']
            as $field
        ) {
            $documentIdentityClauses[] = [$field => $identifier];
            if (ctype_digit($identifier)) {
                $documentIdentityClauses[] = [$field => (int)$identifier];
            }
        }
    }
    if (
        isset($studentRecord['_id']) &&
        $studentRecord['_id'] instanceof MongoDB\BSON\ObjectId
    ) {
        $documentIdentityClauses[] = ['student_mongo_id' => $studentRecord['_id']];
    }
    $documentIdentityQuery = ['$or' => $documentIdentityClauses];

    $documentsCollection = getDocumentsCollection();
    $studentDocument = $documentsCollection->findOne([
        '$and' => [
            $documentIdentityQuery,
            ['record_type' => ['$ne' => 'requirement_submission']]
        ]
    ]);

    foreach ($documentsCollection->find([
        '$and' => [
            $documentIdentityQuery,
            ['record_type' => 'requirement_submission']
        ]
    ], ['sort' => ['date_uploaded' => -1]]) as $submission) {
        $requirementId = (string)($submission['requirement_id'] ?? '');
        if ($requirementId !== '') {
            $submittedRequirementRecords[$requirementId] = (array)$submission;
        }
    }
} catch (Throwable $e) {
    error_log(
        'students/documents.php saved uploads error: ' .
        $e->getMessage()
    );
}

$savedCustomRequirements = (array)($studentDocument['custom_requirements'] ?? []);
$savedCustomUploadedAt = (array)($studentDocument['custom_requirements_uploaded_at'] ?? []);
$documentsApprovalStatus = strtolower(trim((string)($studentRecord['documents_approval_status'] ?? 'pending')));
$documentsReviewNote = trim((string)($studentRecord['documents_review_note'] ?? ''));

function formatStudentDocumentDate($value): string
{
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
            return date('M d, Y h:i A', $timestamp);
        }
    }

    return 'Not recorded';
}

function formatStudentRequirementDeadline(string $value): string
{
    if ($value === '') {
        return 'No deadline';
    }

    if (!str_contains($value, 'T')) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date ? $date->format('M d, Y') : $value;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);

    return $date ? $date->format('M d, Y h:i A') : $value;
}

/* =========================================================
   LOAD DYNAMIC DOCUMENT REQUIREMENTS
========================================================= */

$dynamicRequirements = [];

try {

    $requirementsCursor = $conn
        ->selectCollection('document_requirements')
        ->find(
            ['status' => 'active'],
            [
                'sort' => [
                    'created_at' => 1,
                    'requirement_name' => 1
                ]
            ]
        );

    foreach ($requirementsCursor as $requirement) {

        $requirementId =
            (string)($requirement['_id'] ?? '');

        if ($requirementId === '') {
            continue;
        }

        $requirementName = trim((string)(
            $requirement['requirement_name']
            ?? 'Document Requirement'
        ));

        $dynamicRequirements[] = [
            'id' =>
                $requirementId,

            'name' => $requirementName,

            'description' =>
                trim(
                    (string)(
                        $requirement['description']
                        ?? ''
                    )
                ),

            'deadline' =>
                trim(
                    (string)(
                        $requirement['deadline']
                        ?? ''
                    )
                ),

            'required' =>
                !empty(
                    $requirement['is_required']
                )
        ];
    }

} catch (Throwable $e) {

    error_log(
        'students/documents.php requirements error: ' .
        $e->getMessage()
    );
}

$activeRequirementIds = [];
foreach ($dynamicRequirements as $requirement) {
    $activeRequirementIds[$requirement['id']] = true;
}

$removedRequirementSubmissions = [];
foreach ($submittedRequirementRecords as $requirementId => $submission) {
    if (isset($activeRequirementIds[$requirementId])) {
        continue;
    }

    $removedRequirementSubmissions[] = [
        'id' => (string)$requirementId,
        'name' => trim((string)(
            $submission['requirement_name']
            ?? $submission['requirement']
            ?? $submission['requirements']
            ?? 'Removed requirement'
        )),
        'approval_status' => strtolower(trim((string)(
            $submission['approval_status'] ?? ''
        ))),
        'date_uploaded' => $submission['date_uploaded'] ?? null
    ];
}

?>

<!DOCTYPE html>

<html lang="en">

<head>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0"
>

<title>OJTRACK - Documents</title>


<style>

/* =========================================================
   RESET
========================================================= */

*{
    margin:0;
    padding:0;
    box-sizing:border-box;
    font-family:Inter, "Segoe UI", Arial, sans-serif;
}

html{
    scroll-behavior:smooth;
}

:root{
    --primary:#145214;
    --primary-light:#1f7a1f;
    --primary-dark:#0d3b0d;
    --primary-soft:#eaf7ea;
    --dark:#102510;
    --text:#253525;
    --muted:#6d7c6d;
    --white:#ffffff;
    --bg:#f7fbf7;
    --pointer-x:50%;
    --pointer-y:40%;
}


/* =========================================================
   BODY
========================================================= */

body{

    min-height:100vh;

    background:
        radial-gradient(
            560px circle at var(--pointer-x) var(--pointer-y),
            rgba(31,122,31,.14),
            transparent 70%
        ),
        radial-gradient(
            circle at 10% 10%,
            rgba(31,122,31,.06),
            transparent 30%
        ),
        radial-gradient(
            circle at 90% 85%,
            rgba(20,82,20,.04),
            transparent 30%
        ),
        linear-gradient(
            135deg,
            var(--bg) 0%,
            var(--primary-soft) 45%,
            var(--white) 100%
        );

    background-attachment:fixed;
    color:var(--text);

    display:flex;
    justify-content:center;
    align-items:center;

    overflow-x:hidden;
}

/* =========================================================
   MAIN CONTAINER
========================================================= */

.container{

    width:100%;
    min-height:100vh;

    display:flex;
    flex-direction:column;

    position:relative;
}


/* =========================================================
   HEADER
========================================================= */

.header{

    position:relative;

    width:100%;

    height:76px;

    flex:0 0 76px;

    background:
        linear-gradient(
            135deg,
            var(--primary-dark),
            var(--primary),
            var(--primary-light)
        );

    color:white;

    padding:10px 24px;

    display:flex;
    justify-content:flex-start;
    align-items:center;

    box-shadow:
        0 8px 25px rgba(20,82,20,0.18);

    z-index:10;

    overflow:hidden;
}

.header::before{

    content:"";

    position:absolute;

    width:220px;
    height:220px;

    right:-100px;
    top:-130px;

    border-radius:50%;

    background:
        rgba(255,255,255,0.08);

    pointer-events:none;

}

.header::after{

    content:"";

    position:absolute;

    width:100px;
    height:100px;

    left:40%;
    bottom:-80px;

    border-radius:50%;

    background:
        rgba(255,255,255,0.05);

    pointer-events:none;

}

/* =========================================================
   BACK BUTTON
========================================================= */

.back-btn{

    position:relative;

    z-index:3;

    min-width:88px;
    height:42px;

    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:8px;
    padding:0 13px;

    border:
        1px solid rgba(255,255,255,0.25);

    border-radius:14px;

    background:
        linear-gradient(
            135deg,
            rgba(255,255,255,0.2),
            rgba(255,255,255,0.08)
        );

    color:white;
    font:inherit;
    font-size:13px;
    font-weight:700;

    cursor:pointer;

    box-shadow:
        0 5px 14px rgba(0,0,0,0.18),
        inset 0 1px 0 rgba(255,255,255,0.16);

    transition:
        transform 0.22s ease,
        background 0.22s ease,
        box-shadow 0.22s ease,
        border-color 0.22s ease;
}

.back-btn:hover{

    background:
        linear-gradient(
            135deg,
            #ffffff,
            #e7f7e9
        );

    transform:translateY(-2px);

    border-color:rgba(255,255,255,0.8);

    box-shadow:
        0 9px 20px rgba(0,0,0,0.24),
        0 0 0 4px rgba(255,255,255,0.12);

    color:#145214;
}

.back-btn svg{

    width:20px;
    height:20px;

    transition:
        transform 0.22s ease;
}

.back-btn:hover svg{
    transform:translateX(-3px);
}

.back-btn:focus-visible{

    outline:3px solid #ffffff;
    outline-offset:3px;
}

.back-btn:active{

    transform:
        scale(0.9);
}


/* =========================================================
   CONTENT
========================================================= */

.content{

    flex:1;

    display:flex;

    justify-content:center;

    align-items:center;

    padding:45px 20px;

    position:relative;
}

.content::before{

    content:"";

    position:absolute;

    width:300px;
    height:300px;

    left:-130px;
    top:70px;

    border-radius:50%;

    background:
        rgba(31,122,31,0.06);

    pointer-events:none;

    animation:
        floatingCircle 8s ease-in-out infinite;
}

.content::after{

    content:"";

    position:absolute;

    width:250px;
    height:250px;

    right:-110px;
    bottom:30px;

    border-radius:50%;

    background:
        rgba(20,82,20,0.04);

    pointer-events:none;

    animation:
        floatingCircle 10s ease-in-out infinite reverse;
}

@keyframes floatingCircle{

    0%,
    100%{
        transform:translateY(0);
    }

    50%{
        transform:translateY(-25px);
    }
}


/* =========================================================
   DOCUMENT CARD
========================================================= */

.box{

    position:relative;

    width:min(1040px, 100%);

    max-width:100%;

    padding:clamp(24px, 3.5vw, 36px);

    border-radius:28px;

    background:
        rgba(255,255,255,0.97);

    border:
        1px solid rgba(255,255,255,0.8);

    box-shadow:
        0 25px 60px rgba(20,82,20,0.12),
        0 5px 15px rgba(20,82,20,0.06);

    backdrop-filter:blur(10px);

    z-index:2;

    animation:
        cardAppear 0.7s ease;
}

@keyframes cardAppear{

    from{

        opacity:0;

        transform:
            translateY(30px)
            scale(0.96);
    }

    to{

        opacity:1;

        transform:
            translateY(0)
            scale(1);
    }
}

.box::before{

    content:"";

    position:absolute;

    top:0;
    left:50%;

    transform:
        translateX(-50%);

    width:85px;
    height:5px;

    background:
        linear-gradient(
            90deg,
            var(--primary),
            var(--primary-light)
        );

    border-radius:
        0 0 10px 10px;
}


/* =========================================================
   TITLE
========================================================= */

.box h2{

    display:flex;

    align-items:center;

    gap:14px;

    text-align:left;

    color:#145214;

    margin-bottom:28px;

    font-size:25px;

    font-weight:800;

    letter-spacing:0.3px;
}

.box h2::before{

    content:"📂";

    display:grid;

    place-items:center;

    flex:0 0 48px;

    width:48px;

    height:48px;

    margin:0;

    border-radius:14px;

    background:#e9f8e9;

    font-size:24px;

    animation:none;
}

#uploadForm{
    display:grid;
    grid-template-columns:1fr;
    gap:14px;
}

.requirements-grid{
    display:flex;
    flex-wrap:wrap;
    justify-content:center;
    gap:14px;
}

.requirements-grid > .doc{
    flex:0 1 calc((100% - 28px) / 3);
    min-width:0;
    margin:0;
}

.requirements-grid > .admin-requirement{
    display:flex;
    flex-direction:column;
}

.requirements-grid > .admin-requirement > .file-box{
    margin-top:auto;
}

#uploadForm > .requirements-grid,
#uploadForm > .upload-form-footer,
#uploadForm > .toast,
#uploadForm > .removed-requirements{
    grid-column:1/-1;
}

.upload-form-footer{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:20px;
    padding:18px;
    border:1px solid #dce9dc;
    border-radius:18px;
    background:
        radial-gradient(circle at 8% 0%,rgba(31,122,31,.08),transparent 42%),
        linear-gradient(135deg,#fbfffb,#f2f8f2);
}

.upload-guidance{
    display:flex;
    align-items:flex-start;
    gap:14px;
    min-width:0;
}

.upload-guidance-icon{
    display:grid;
    place-items:center;
    flex:0 0 44px;
    width:44px;
    height:44px;
    border:1px solid #cfe5cf;
    border-radius:14px;
    color:#1f7a1f;
    background:#fff;
}

.upload-guidance-icon svg{
    width:22px;
    height:22px;
}

.upload-guidance-copy strong{
    display:block;
    margin:1px 0 4px;
    color:#1f3b1f;
    font-size:14px;
}

.upload-guidance-copy p{
    margin:0;
    color:#647264;
    font-size:12px;
    line-height:1.55;
}

.upload-selection-status{
    display:inline-flex;
    align-items:center;
    gap:7px;
    margin-top:9px;
    padding:5px 9px;
    border:1px solid #d7e4d7;
    border-radius:999px;
    color:#667466;
    background:#fff;
    font-size:11px;
    font-weight:700;
}

.upload-selection-status::before{
    content:"";
    width:7px;
    height:7px;
    border-radius:50%;
    background:#a3b1a3;
}

.upload-selection-status.has-selection{
    border-color:#b9deb9;
    color:#176117;
    background:#f2fbf2;
}

.upload-selection-status.has-selection::before{
    background:#2f9630;
    box-shadow:0 0 0 3px rgba(47,150,48,.12);
}

.upload-form-footer .btn{
    flex:0 0 250px;
    width:auto;
    margin:0;
}

.document-review-notice{
    display:flex;
    align-items:flex-start;
    gap:12px;
    margin:0 0 22px;
    padding:14px 16px;
    border:1px solid;
    border-radius:14px;
    font-size:13px;
    line-height:1.5;
    animation:documentAppear .4s ease both;
}

.document-review-notice i{
    margin-top:2px;
    font-size:18px;
}

.document-review-notice strong{
    display:block;
    margin-bottom:3px;
}

.document-review-notice.rejected{
    color:#9f1239;
    background:#fff1f2;
    border-color:#fecdd3;
}

.document-review-notice.pending{
    color:#8a4b08;
    background:#fff8e8;
    border-color:#f5d78e;
}

.document-review-notice.approved{
    color:#145214;
    background:#effaef;
    border-color:#c6e8c6;
}

@keyframes iconFloat{

    0%,
    100%{
        transform:translateY(0);
    }

    50%{
        transform:translateY(-5px);
    }
}


/* =========================================================
   DOCUMENT ITEM
========================================================= */

.doc{

    position:relative;

    width:100%;

    margin-bottom:19px;

    animation:
        documentAppear 0.5s ease both;
}

.doc:target{
    scroll-margin-top:24px;
    padding:12px;
    border:2px solid #dc2626;
    border-radius:16px;
    background:#fff7f7;
}

@keyframes documentAppear{

    from{

        opacity:0;

        transform:
            translateX(-12px);
    }

    to{

        opacity:1;

        transform:
            translateX(0);
    }
}


/* =========================================================
   LEGACY REQUIREMENTS
========================================================= */

/*
   IMPORTANT:
   The four required documents are visible.
*/

.legacy-requirement{
    display:block;
}


/* =========================================================
   DYNAMIC REQUIREMENT
========================================================= */

.admin-requirement{

    position:relative;

    padding:16px;

    min-width:0;

    border:
        1px solid rgba(56,164,56,.22);

    border-radius:18px;

    background:
        linear-gradient(
            135deg,
            rgba(247,255,247,.96),
            rgba(232,250,232,.82)
        );

    box-shadow:
        0 8px 18px rgba(20,82,20,.08);

    transition:
        transform .25s ease,
        box-shadow .25s ease,
        border-color .25s ease;
}

.admin-requirement:hover{

    transform:
        translateY(-3px);

    border-color:#38a438;

    box-shadow:
        0 14px 26px rgba(20,82,20,.14);
}

.admin-requirement.has-selected-file{
    border-color:#38a438;
    background:linear-gradient(135deg,#f3fff3,#e7f8e7);
    box-shadow:0 10px 24px rgba(31,122,31,.14);
}

.removed-requirements{
    display:grid;
    gap:12px;
    margin:4px 0 8px;
}

.removed-requirements .doc{
    margin:0;
}

.removed-requirements h3{
    color:#536253;
    font-size:14px;
}

.deleted-requirement-name{
    display:block;
    margin:0 44px 8px 3px;
    color:#334155;
    font-size:14px;
}

.deleted-requirement{
    border-color:rgba(100,116,139,.28);
    background:linear-gradient(135deg,#f8fafc,#eef2f6);
}

.removed-requirement-status{
    display:inline-flex;
    margin:0 0 8px 3px;
    padding:4px 9px;
    border-radius:999px;
    color:#475569;
    background:#e2e8f0;
    font-size:11px;
    font-weight:700;
}

.requirement-description{

    display:block;

    margin:
        -2px 0 9px 3px;

    color:#5f6f61;

    font-size:12px;

    line-height:1.45;
}

.requirement-badge{

    display:inline-flex;

    margin-left:6px;

    padding:3px 8px;

    border-radius:999px;

    color:#145214;

    background:#dff6df;

    font-size:10px;

    font-weight:800;

    text-transform:uppercase;

    letter-spacing:.4px;

    vertical-align:middle;
}


/* =========================================================
   DOCUMENT LABEL
========================================================= */

.doc > label:first-of-type{

    display:block;

    margin-bottom:8px;

    padding-left:3px;

    padding-right:90px;

    color:#222;

    font-size:14px;

    font-weight:700;
}


/* =========================================================
   FILE UPLOAD BOX
========================================================= */

.file-box{

    position:relative;

    width:100%;

    min-height:112px;

    padding:16px;

    border:
        2px dashed #38a438;

    border-radius:16px;

    background:
        linear-gradient(
            145deg,
            #ffffff,
            #f5fff5
        );

    cursor:pointer;

    display:flex;

    flex-direction:column;

    align-items:center;

    justify-content:center;

    text-align:center;

    overflow:hidden;

    transition:
        border-color 0.3s ease,
        background 0.3s ease,
        transform 0.3s ease,
        box-shadow 0.3s ease;
}

.file-box::before{

    content:"";

    position:absolute;

    inset:4px;

    border:
        1px solid transparent;

    border-radius:12px;

    pointer-events:none;

    transition:
        border-color 0.3s ease;
}

.file-box::after{

    content:"";

    position:absolute;

    width:100px;
    height:100px;

    right:-60px;
    bottom:-60px;

    border-radius:50%;

    background:
        rgba(76,175,80,0.08);

    transition:
        transform 0.5s ease;
}

.file-box:hover{

    border-color:#145214;

    background:
        linear-gradient(
            145deg,
            #ffffff,
            #eaf7ea
        );

    transform:
        translateY(-3px);

    box-shadow:
        0 10px 25px rgba(31,122,31,0.16);
}

.file-box:hover::before{

    border-color:
        rgba(31,122,31,0.12);
}

.file-box:hover::after{

    transform:
        scale(2);
}

.file-box:active{

    transform:
        scale(0.98);
}

.file-box:focus-within{

    outline:none;

    border-color:#145214;

    box-shadow:
        0 0 0 4px rgba(31,122,31,0.12),
        0 8px 20px rgba(31,122,31,0.12);
}

.file-box.locked{

    cursor:not-allowed;

    opacity:0.72;

    background:#f1f5f1;

    border-color:#aab6aa;
}

.file-box.locked:hover{

    transform:none;

    box-shadow:none;
}

.file-box.locked .upload-text{

    color:#687468;
}

.file-box.is-empty{

    border-color:#dc2626;

    background:
        linear-gradient(
            145deg,
            #ffffff,
            #fff1f2
        );

}

.file-box.has-file{

    border-color:#16a34a;

    background:
        linear-gradient(
            145deg,
            #ffffff,
            #effaf1
        );

}

.file-box.is-empty::after{
    background:rgba(220,38,38,.08);
}

.file-box.has-file::after{
    background:rgba(22,163,74,.08);
}

.file-box.is-empty .upload-text{
    color:#b91c1c;
}

.file-box.has-file .upload-text{
    color:#166534;
}

.file-box.is-empty:hover,
.file-box.is-empty:focus-within{
    border-color:#b91c1c;
    box-shadow:0 0 0 4px rgba(220,38,38,.12),0 8px 20px rgba(220,38,38,.12);
}

.file-box.has-file:hover,
.file-box.has-file:focus-within{
    border-color:#15803d;
    box-shadow:0 0 0 4px rgba(22,163,74,.12),0 8px 20px rgba(22,163,74,.12);
}

.file-box.is-empty:hover .upload-text{
    color:#991b1b;
}

.file-box.has-file:hover .upload-text{
    color:#14532d;
}


/* =========================================================
   UPLOAD TEXT
========================================================= */

.upload-text{

    position:relative;

    z-index:2;

    display:block;

    width:100%;

    max-width:100%;

    margin-bottom:7px;

    color:#1f7a1f;

    font-size:14px;

    font-weight:700;

    line-height:1.4;

    text-align:center;

    overflow-wrap:anywhere;

    word-break:break-word;

    white-space:normal;

    transition:
        transform 0.3s ease,
        color 0.3s ease;
}

.file-box:hover .upload-text{

    color:#145214;

    transform:
        translateY(-2px);
}


/* =========================================================
   FILE INPUT
========================================================= */

input[type="file"]{
    display:none;
}


/* =========================================================
   FILE NAME
========================================================= */

.file-name{

    position:relative;

    z-index:2;

    display:block;

    width:100%;

    max-width:100%;

    padding:0 5px;

    margin-top:2px;

    color:#333;

    font-size:13px;

    font-weight:500;

    line-height:1.45;

    text-align:center;

    overflow-wrap:anywhere;

    word-break:break-word;

    white-space:normal;

    overflow:hidden;

    transition:
        color 0.3s ease;
}


/* =========================================================
   STATUS
========================================================= */

.status{

    position:relative;

    z-index:2;

    display:block;

    width:100%;

    max-width:100%;

    margin-top:6px;

    color:orange;

    font-size:12px;

    font-weight:700;

    line-height:1.3;

    text-align:center;

    overflow-wrap:anywhere;

    word-break:break-word;

    white-space:normal;

    overflow:hidden;
}


/* =========================================================
   VIEW BUTTON
========================================================= */

.view-document-btn{

    position:absolute;

    top:10px;

    right:10px;

    z-index:50;

    display:inline-flex;

    align-items:center;

    justify-content:center;

    width:34px;

    height:32px;

    padding:6px;

    border:
        1px solid #1f7a1f;

    border-radius:9px;

    background:#ffffff;

    color:#1f7a1f;

    cursor:pointer;

    box-shadow:
        0 4px 10px rgba(20,82,20,.10);

    transition:
        transform .2s ease,
        background .2s ease,
        color .2s ease,
        box-shadow .2s ease;
}

.view-document-btn:hover{

    background:#1f7a1f;

    color:#ffffff;

    transform:
        translateY(-2px);

    box-shadow:
        0 7px 15px rgba(20,82,20,.20);
}

.view-document-btn:active{

    transform:
        scale(.96);
}

.document-actions{

    position:absolute;

    top:10px;

    right:10px;

    z-index:50;

    display:flex;

    gap:6px;
}

.document-actions .view-document-btn,
.document-actions .download-document-btn,
.document-actions .reupload-document-btn,
.document-actions .archive-document-btn{

    position:static;

    width:34px;

    height:32px;

    min-width:34px;

    padding:6px;
}

.download-document-btn,
.reupload-document-btn{

    display:inline-flex;

    align-items:center;

    justify-content:center;

    border:1px solid #1f7a1f;

    border-radius:9px;

    background:#ffffff;

    color:#1f7a1f;

    cursor:pointer;

    box-shadow:0 4px 10px rgba(20,82,20,.10);

    transition:
        transform .2s ease,
        background .2s ease,
        color .2s ease,
        box-shadow .2s ease;
}

.download-document-btn:hover,
.reupload-document-btn:hover{

    background:#1f7a1f;

    color:#ffffff;

    transform:translateY(-2px);

    box-shadow:0 7px 15px rgba(20,82,20,.20);
}

.download-document-btn:active,
.reupload-document-btn:active{

    transform:scale(.96);
}

.download-document-btn:disabled{

    cursor:not-allowed;

    opacity:.5;
}

.archive-document-btn{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    border:1px solid #64748b;
    border-radius:9px;
    background:#ffffff;
    color:#475569;
    cursor:pointer;
    box-shadow:0 4px 10px rgba(71,85,105,.10);
    transition:transform .2s ease,background .2s ease,color .2s ease,box-shadow .2s ease;
    text-decoration:none;
}

.archive-document-btn:hover{
    border-color:#475569;
    background:#475569;
    color:#ffffff;
    transform:translateY(-2px);
    box-shadow:0 7px 15px rgba(71,85,105,.2);
}

.archive-document-btn:active{
    transform:scale(.96);
}

.document-actions svg{

    width:17px;

    height:17px;

    display:block;
}

.document-actions button:focus-visible{
    outline:2px solid #145214;
    outline-offset:2px;
}


/* =========================================================
   UPLOAD BUTTON
========================================================= */

.btn{

    position:relative;

    width:100%;

    min-height:52px;

    padding:14px 18px;

    margin-top:15px;

    border:none;

    border-radius:14px;

    background:
        linear-gradient(
            135deg,
            #1f7a1f,
            #2f9630
        );

    color:white;

    font-size:15px;

    font-weight:700;

    letter-spacing:0.2px;

    cursor:pointer;

    overflow:hidden;

    opacity:0.45;

    box-shadow:
        0 6px 15px rgba(31,122,31,0.20);

    transition:
        transform 0.25s ease,
        box-shadow 0.25s ease,
        background 0.25s ease,
        opacity 0.25s ease;
}

.btn::before{

    content:"";

    position:absolute;

    top:0;

    left:-120%;

    width:70%;

    height:100%;

    background:
        linear-gradient(
            90deg,
            transparent,
            rgba(255,255,255,0.3),
            transparent
        );

    transform:
        skewX(-20deg);

    transition:
        left 0.6s ease;
}

.btn:not(:disabled):hover::before{
    left:140%;
}

.btn.enabled{

    opacity:1;

    box-shadow:
        0 8px 22px rgba(31,122,31,0.32);
}

.btn:not(:disabled):hover{

    background:
        linear-gradient(
            135deg,
            #145214,
            #238423
        );

    transform:
        translateY(-3px);

    box-shadow:
        0 12px 25px rgba(31,122,31,0.35);
}

.btn:not(:disabled):active{

    transform:
        translateY(0)
        scale(0.98);

    box-shadow:
        0 4px 10px rgba(31,122,31,0.25);
}

.btn:disabled{

    cursor:not-allowed;

    box-shadow:none;
}


/* =========================================================
   TOAST
========================================================= */

.toast{

    display:none;

    position:fixed;

    top:25px;

    left:50%;

    transform:
        translateX(-50%);

    z-index:10000;

    width:max-content;

    max-width:90%;

    padding:
        14px 22px;

    border-radius:14px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #2f9630
        );

    color:white;

    font-size:14px;

    font-weight:700;

    text-align:center;

    box-shadow:
        0 12px 30px rgba(0,0,0,0.25);

    border:
        1px solid rgba(255,255,255,0.2);
}

.toast.error{

    background:
        linear-gradient(
            135deg,
            #b82020,
            #e04747
        );
}


/* =========================================================
   DOCUMENT PREVIEW MODAL
========================================================= */

.document-modal{

    display:none;

    position:fixed;

    inset:0;

    z-index:5000;

    background:
        rgba(0,0,0,.75);

    align-items:center;

    justify-content:center;

    padding:25px;
}

.document-modal.show{

    display:flex;
}

.document-modal-content{

    position:relative;

    width:min(1000px,96vw);

    height:min(90vh,850px);

    background:#ffffff;

    border-radius:20px;

    overflow:hidden;

    box-shadow:
        0 25px 70px rgba(0,0,0,.45);

    animation:
        modalAppear .25s ease;
}

@keyframes modalAppear{

    from{

        opacity:0;

        transform:
            scale(.94)
            translateY(15px);
    }

    to{

        opacity:1;

        transform:
            scale(1)
            translateY(0);
    }
}


/* =========================================================
   MODAL HEADER
========================================================= */

.document-modal-header{

    height:60px;

    display:flex;

    align-items:center;

    justify-content:space-between;

    padding:0 18px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color:#ffffff;
}

.document-modal-title{

    font-size:15px;

    font-weight:800;

    overflow:hidden;

    text-overflow:ellipsis;

    white-space:nowrap;

    padding-right:15px;
}

.document-modal-close{

    width:36px;

    height:36px;

    border:none;

    border-radius:10px;

    background:
        rgba(0,0,0,.25);

    color:#ffffff;

    font-size:20px;

    font-weight:bold;

    cursor:pointer;

    transition:
        background .2s ease,
        transform .2s ease;
}

.document-modal-close:hover{

    background:
        rgba(0,0,0,.45);

    transform:
        scale(1.05);
}


/* =========================================================
   PREVIEW AREA
========================================================= */

.document-preview-area{

    width:100%;

    height:
        calc(100% - 60px);

    background:#f1f1f1;

    display:flex;

    align-items:center;

    justify-content:center;

    overflow:auto;
}

.document-preview-area iframe{

    width:100%;

    height:100%;

    border:none;

    background:#ffffff;
}

.document-preview-area img{

    max-width:100%;

    max-height:100%;

    object-fit:contain;

    padding:15px;
}

.preview-message{

    text-align:center;

    padding:30px;

    color:#555;
}

.preview-message strong{

    display:block;

    margin-bottom:10px;

    color:#145214;

    font-size:18px;
}

.preview-open-btn{

    display:inline-block;

    margin-top:15px;

    padding:11px 18px;

    border-radius:10px;

    background:#1f7a1f;

    color:#ffffff;

    text-decoration:none;

    font-size:13px;

    font-weight:700;

    transition:
        background .2s ease,
        transform .2s ease;
}

.preview-open-btn:hover{

    background:#145214;

    transform:
        translateY(-2px);
}


/* =========================================================
   SCROLLBAR
========================================================= */

::-webkit-scrollbar{
    width:8px;
}

::-webkit-scrollbar-track{
    background:
        rgba(0,0,0,0.05);
}

::-webkit-scrollbar-thumb{

    background:#1f7a1f;

    border-radius:20px;
}

::-webkit-scrollbar-thumb:hover{

    background:#145214;
}


/* =========================================================
   TABLET HEADER
========================================================= */

@media(max-width:768px){

    .header{
        height:72px;
        flex-basis:72px;
        padding:8px 14px;
    }
}


/* =========================================================
   MOBILE
========================================================= */

@media(max-width:600px){

    body{
        align-items:flex-start;
    }

    .back-btn{

        min-width:82px;
        height:38px;
        border-radius:12px;
    }

    .content{

        padding:
            25px 14px;

        align-items:flex-start;
    }

    .box{

        width:100%;

        padding:
            26px 17px;

        margin-top:10px;

        border-radius:22px;
    }

    .box h2{

        font-size:21px;

        margin-bottom:23px;
    }

    .box h2::before{
        font-size:26px;
    }

    .file-box{

        min-height:105px;

        padding:
            14px 11px;

        border-radius:14px;
    }

    .upload-text{
        font-size:13px;
    }

    .file-name{

        font-size:12px;

        line-height:1.4;
    }

    .status{
        font-size:11px;
    }

    .btn{

        min-height:50px;

        font-size:14px;
    }

    .document-actions{

        top:8px;

        right:8px;

    }

    .doc > label:first-of-type{

        padding-right:90px;
    }

    .document-modal{

        padding:10px;
    }

    .document-modal-content{

        width:100%;

        height:94vh;

        border-radius:15px;
    }

    .document-modal-header{

        height:54px;
    }

    .document-modal-title{

        font-size:13px;
    }
}


/* =========================================================
   SMALL MOBILE HEADER
========================================================= */

@media(max-width:420px){

    .header{
        height:64px;
        flex-basis:64px;
        padding:8px 14px;
    }

}


/* =========================================================
   VERY SMALL MOBILE
========================================================= */

@media(max-width:380px){

    .header{

        padding:8px 14px;
    }

    .back-btn{

        padding:
            8px 11px;

        font-size:12px;
    }

    .box{

        padding:
            22px 13px;
    }

    .box h2{
        font-size:19px;
    }

    .file-box{
        min-height:100px;
    }

    .upload-text{
        font-size:12px;
    }

    .file-name{
        font-size:11px;
    }

    .status{
        font-size:10px;
    }
}


/* =========================================================
   ACCESSIBILITY
========================================================= */

button:focus-visible{

    outline:
        3px solid rgba(31,122,31,0.35);

    outline-offset:
        3px;
}


/* =========================================================
   REDUCED MOTION
========================================================= */

@media(prefers-reduced-motion:reduce){

    body{
        background:
            linear-gradient(
                135deg,
                var(--bg),
                var(--primary-soft),
                var(--white)
            );
        background-attachment:scroll;
    }

    *,
    *::before,
    *::after{

        animation-duration:
            0.01ms !important;

        animation-iteration-count:
            1 !important;

        transition-duration:
            0.01ms !important;

        scroll-behavior:
            auto !important;
    }

}

@media(max-width:760px){
    #uploadForm{
        grid-template-columns:1fr;
    }

    .requirements-grid > .doc{
        flex-basis:100%;
    }

    .upload-form-footer{
        flex-direction:column;
        align-items:stretch;
        padding:14px;
    }

    .upload-form-footer .btn{
        flex:0 0 auto;
        width:100%;
    }
}

@media(min-width:761px) and (max-width:1000px){
    .requirements-grid > .doc{
        flex-basis:calc((100% - 14px) / 2);
    }
}

</style>

</head>


<body>

<div class="container">


    <!-- =====================================================
         HEADER
    ====================================================== -->

    <div class="header">
        <button
            class="back-btn"
            type="button"
            aria-label="Back to student homepage"
            title="Back to Homepage"
            onclick="window.location.href='Homepage.php'"
        >
            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="M19 12H5m0 0 7 7m-7-7 7-7" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <span>Back</span>
        </button>
    </div>


    <!-- =====================================================
         CONTENT
    ====================================================== -->

    <div class="content">

        <div class="box">

            <h2>
                Upload Requirements
            </h2>

            <?php if ($documentsApprovalStatus === 'rejected'): ?>
                <div class="document-review-notice rejected" role="alert">
                    <i class="fa-solid fa-rotate"></i>
                    <div>
                        <strong>Documents need to be re-uploaded</strong>
                        <?= htmlspecialchars(
                            $documentsReviewNote !== ''
                                ? $documentsReviewNote
                                : 'Please replace the required documents and submit them again for review.',
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>
                    </div>
                </div>
            <?php elseif ($documentsApprovalStatus === 'approved'): ?>
                <div class="document-review-notice approved" role="status">
                    <i class="fa-solid fa-circle-check"></i>
                    <div>
                        <strong>Documents approved</strong>
                        Your OJT deployment and company selection are unlocked.
                    </div>
                </div>
            <?php elseif ($documentsApprovalStatus === 'pending'): ?>
                <div class="document-review-notice pending" role="status">
                    <i class="fa-solid fa-clock"></i>
                    <div>
                        <strong>Awaiting document review</strong>
                        Once all required documents are submitted, an administrator will review them before deployment is unlocked.
                    </div>
                </div>
            <?php endif; ?>

            <form
                id="uploadForm"
                action="<?= htmlspecialchars($uploadAction, ENT_QUOTES, 'UTF-8') ?>"
                method="POST"
                enctype="multipart/form-data"
            >

                <!-- =================================================
                     STUDENT ID
                ================================================== -->

                <input
                    type="hidden"
                    name="student_id"
                    id="studentIdField"
                    value="<?= htmlspecialchars(
                        $student_id,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                >

                <input
                    type="hidden"
                    name="reupload_mode"
                    id="reuploadModeField"
                    value="0"
                >


                <!-- =================================================
                     DYNAMIC REQUIREMENTS
                ================================================== -->

                <div class="requirements-grid">
                <?php foreach ($dynamicRequirements as $requirement): ?>

                    <?php

                    $requirementInputId =
                        'requirement_' .
                        $requirement['id'];

                    $requirementName =
                        htmlspecialchars(
                            $requirement['name'],
                            ENT_QUOTES,
                            'UTF-8'
                        );

                    $requirementDescription =
                        htmlspecialchars(
                            $requirement['description'],
                            ENT_QUOTES,
                            'UTF-8'
                        );

                    $savedFilePath = trim((string)(
                        $submittedRequirementRecords[$requirement['id']]['file_path']
                        ?? $savedCustomRequirements[$requirement['id']]
                        ?? ''
                    ));
                    $savedFileName = $savedFilePath !== ''
                        ? basename(str_replace('\\', '/', $savedFilePath))
                        : '';
                    $deadline = $requirement['deadline'];
                    $deadlineText = formatStudentRequirementDeadline($deadline);
                    $savedUploadedAt =
                        $submittedRequirementRecords[$requirement['id']]['date_uploaded']
                        ?? $savedCustomUploadedAt[$requirement['id']]
                        ?? null;
                    $dateUploaded = ($savedFilePath !== '' || $savedUploadedAt !== null)
                        ? formatStudentDocumentDate($savedUploadedAt)
                        : 'Not uploaded';
                    $savedApprovalStatus = strtolower(trim((string)(
                        $submittedRequirementRecords[$requirement['id']]['approval_status']
                        ?? ''
                    )));
                    if ($documentsApprovalStatus === 'approved') {
                        $approvalStatus = 'approved';
                    } elseif ($documentsApprovalStatus === 'rejected') {
                        $approvalStatus = $savedApprovalStatus === 'disapproved'
                            ? 'disapproved'
                            : ($savedApprovalStatus === 'approved' ? 'approved' : 'pending');
                    } else {
                        $approvalStatus = $savedApprovalStatus;
                    }
                    ?>

                    <div
                        class="doc admin-requirement"
                        id="<?= htmlspecialchars('requirement-card_' . $requirement['id'], ENT_QUOTES, 'UTF-8') ?>"
                        data-dynamic-document="<?= htmlspecialchars(
                            $requirementInputId,
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>"
                    >

                        <div class="document-actions">
                            <button
                                type="button"
                                class="reupload-document-btn"
                                data-reupload-document="<?= htmlspecialchars(
                                    $requirementInputId,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>"
                                data-document-title="<?= $requirementName ?>"
                                aria-label="Re-upload <?= $requirementName ?>"
                                title="Re-upload this requirement"
                            >
                                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                    <path d="M20 7v5h-5M4 17v-5h5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                    <path d="M5.6 9A7 7 0 0 1 18 6l2 2M4 16l2 2a7 7 0 0 0 12.4-3" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                            </button>
                            <a
                                class="archive-document-btn"
                                href="<?= htmlspecialchars($archivePageUrl, ENT_QUOTES, 'UTF-8') ?>?requirement_id=<?= rawurlencode($requirement['id']) ?>"
                                aria-label="View archived versions of <?= htmlspecialchars($requirementName, ENT_QUOTES, 'UTF-8') ?>"
                                title="View archived versions"
                            >
                                <svg class="archive-action-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                    <path d="M3 4h18v5H3zM5 9v11h14V9M9 13h6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                            </a>
                        </div>


                        <label
                            for="<?= htmlspecialchars(
                                $requirementInputId,
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>"
                        >

                            <?= $requirementName ?>

                            <?php if ($requirement['required']): ?>

                                <span class="requirement-badge">
                                    Required
                                </span>

                            <?php endif; ?>

                        </label>


                        <?php if ($requirementDescription !== ''): ?>

                            <small class="requirement-description">
                                <?= $requirementDescription ?>
                            </small>

                        <?php endif; ?>

                        <small class="requirement-description">
                            Deadline: <?= htmlspecialchars($deadlineText, ENT_QUOTES, 'UTF-8') ?>
                            <br>
                            Date uploaded: <?= htmlspecialchars($dateUploaded, ENT_QUOTES, 'UTF-8') ?>
                            <?php if ($savedFilePath !== '' || $approvalStatus !== ''): ?>
                                <br>
                                Approval status: <?= htmlspecialchars(
                                    $approvalStatus !== '' ? ucfirst($approvalStatus) : 'Awaiting review',
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>
                            <?php endif; ?>
                        </small>


                        <label class="file-box<?= $savedFilePath !== '' ? ' has-file' : ' is-empty' ?><?= $documentsApprovalStatus === 'approved' ? ' locked' : '' ?>">

                            <span class="upload-text">
                                <?= $documentsApprovalStatus === 'approved'
                                    ? '🔒 Approved — use the re-upload icon above to replace'
                                    : '📄 Click to upload' ?>
                            </span>

                            <input
                                type="file"
                                name="<?= htmlspecialchars(
                                    $requirementInputId,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>"
                                id="<?= htmlspecialchars(
                                    $requirementInputId,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>"
                                data-saved-file-name="<?= htmlspecialchars($savedFileName, ENT_QUOTES, 'UTF-8') ?>"
                                accept=".pdf,.doc,.docx,.jpg,.jpeg,.png"
                                <?= $documentsApprovalStatus === 'approved' ? 'disabled' : '' ?>
                            >

                            <div
                                class="file-name"
                                id="<?= htmlspecialchars(
                                    $requirementInputId,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>Name"
                            >
                                No file chosen
                            </div>

                            <div
                                class="status"
                                id="<?= htmlspecialchars(
                                    $requirementInputId,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>Status"
                            >
                                Pending
                            </div>

                        </label>

                    </div>

                <?php endforeach; ?>
                </div>

                <?php if ($removedRequirementSubmissions !== []): ?>
                    <section class="removed-requirements" aria-label="Requirements removed by the administrator">
                        <h3>Requirements removed by the administrator</h3>
                        <?php foreach ($removedRequirementSubmissions as $removedRequirement): ?>
                            <?php
                            $removedRequirementId = 'requirement_' . $removedRequirement['id'];
                            $removedRequirementName = trim($removedRequirement['name']) !== ''
                                ? $removedRequirement['name']
                                : 'Removed requirement';
                            $removedReviewStatus = in_array(
                                $removedRequirement['approval_status'],
                                ['rejected', 'disapproved'],
                                true
                            )
                                ? 'Rejected by administrator; requirement is no longer active.'
                                : 'This requirement is no longer active.';
                            ?>
                            <article class="doc admin-requirement deleted-requirement">
                                <div class="document-actions">
                                    <a
                                        class="archive-document-btn"
                                        href="<?= htmlspecialchars($archivePageUrl, ENT_QUOTES, 'UTF-8') ?>?requirement_id=<?= rawurlencode($removedRequirement['id']) ?>"
                                        aria-label="View archived <?= htmlspecialchars($removedRequirementName, ENT_QUOTES, 'UTF-8') ?>"
                                        title="View archived versions"
                                    >
                                        <svg class="archive-action-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                            <path d="M3 4h18v5H3zM5 9v11h14V9M9 13h6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                        </svg>
                                    </a>
                                </div>
                                <strong class="deleted-requirement-name">
                                    <?= htmlspecialchars(
                                        $removedRequirementName,
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>
                                </strong>
                                <span class="removed-requirement-status">
                                    <?= htmlspecialchars($removedReviewStatus, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <small class="requirement-description">
                                    Last submission: <?= htmlspecialchars(
                                        formatStudentDocumentDate($removedRequirement['date_uploaded']),
                                        ENT_QUOTES,
                                        'UTF-8'
                                    ) ?>
                                </small>
                            </article>
                        <?php endforeach; ?>
                    </section>
                <?php endif; ?>

                <div class="upload-form-footer">
                    <div class="upload-guidance">
                        <span class="upload-guidance-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none">
                                <path d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5M4 15v4h16v-4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </span>
                        <div class="upload-guidance-copy">
                            <strong>Ready to submit?</strong>
                            <p>Select the required files above. To replace a file, use that requirement’s re-upload icon.</p>
                            <span
                                class="upload-selection-status"
                                id="uploadSelectionStatus"
                                role="status"
                                aria-live="polite"
                            >
                                Select files above to enable upload
                            </span>
                        </div>
                    </div>

                    <button
                        type="submit"
                        class="btn"
                        id="deployBtn"
                        disabled
                    >
                        📤 Upload Documents
                    </button>
                </div>


                <!-- =================================================
                     TOAST
                ================================================== -->

                <div
                    class="toast"
                    id="toast"
                ></div>

            </form>

        </div>

    </div>

</div>


<!-- =========================================================
     DOCUMENT PREVIEW MODAL
========================================================= -->

<div
    class="document-modal"
    id="documentModal"
    aria-hidden="true"
>

    <div class="document-modal-content">

        <div class="document-modal-header">

            <div
                class="document-modal-title"
                id="documentModalTitle"
            >
                Document Preview
            </div>

            <button
                type="button"
                class="document-modal-close"
                id="documentModalClose"
                aria-label="Close"
            >
                ×
            </button>

        </div>

        <div
            class="document-preview-area"
            id="documentPreviewArea"
        >

            <div class="preview-message">

                <strong>
                    Document Preview
                </strong>

                Select a document to view.

            </div>

        </div>

    </div>

</div>


<script>

const documentsPointerGlow = window.matchMedia("(prefers-reduced-motion: reduce)");
if (!documentsPointerGlow.matches) {
    let pointerGlowFrame = 0;
    window.addEventListener("pointermove", function(event) {
        if (event.pointerType !== "mouse" || pointerGlowFrame) {
            return;
        }

        const pointerX = event.clientX;
        const pointerY = event.clientY;
        pointerGlowFrame = window.requestAnimationFrame(function() {
            document.documentElement.style.setProperty("--pointer-x", `${pointerX}px`);
            document.documentElement.style.setProperty("--pointer-y", `${pointerY}px`);
            pointerGlowFrame = 0;
        });
    }, { passive: true });
}

/* =========================================================
   DOCUMENT LIST
========================================================= */

const dynamicDocs =
    <?= json_encode(
        array_map(
            static function(array $requirement): string {

                return 'requirement_' .
                    $requirement['id'];

            },
            $dynamicRequirements
        ),
        JSON_UNESCAPED_SLASHES |
        JSON_UNESCAPED_UNICODE
    ) ?>;


const docs = [
    ...dynamicDocs

];


/* =========================================================
   ELEMENTS
========================================================= */

const uploadBtn =
    document.getElementById("deployBtn");

const uploadSelectionStatus =
    document.getElementById("uploadSelectionStatus");

const toast =
    document.getElementById("toast");

const uploadForm =
    document.getElementById("uploadForm");

const reuploadModeField =
    document.getElementById("reuploadModeField");

const documentsApproved =
    <?= json_encode($documentsApprovalStatus === 'approved') ?>;

let uploadsUnlocked =
    !documentsApproved;

const student =
    <?= json_encode($student_id) ?>;

const documentUploadBaseUrl =
    <?= json_encode(
        str_ends_with($requestScript, '/students/documents.php')
            ? '../uploads/'
            : 'students/uploads/'
    ) ?>;


/* =========================================================
   LOG
========================================================= */

function log(...args){

    console.log(
        "[OJTRACK Documents]",
        ...args
    );

}


/* =========================================================
   TOAST
========================================================= */

function showToast(
    message,
    success = true
){

    if(!toast){
        return;
    }

    toast.innerText =
        message;

    toast.className =
        success
            ? "toast"
            : "toast error";

    toast.style.display =
        "block";

    toast.style.opacity =
        "1";

    setTimeout(
        () => {

            toast.style.opacity =
                "0";

            setTimeout(
                () => {

                    toast.style.display =
                        "none";

                },
                500
            );

        },
        3500
    );

}


/* =========================================================
   BASENAME
========================================================= */

function basename(path){

    if(!path){
        return "";
    }

    const cleaned =
        String(path)
            .split("?")[0];

    const parts =
        cleaned.split("/");

    return parts[
        parts.length - 1
    ];

}


/* =========================================================
   FILE SELECTED
========================================================= */

function isFileSelected(id){

    const input =
        document.getElementById(id);

    return Boolean(
        input &&
        input.files &&
        input.files.length > 0
    );

}


/* =========================================================
   LOCAL STORAGE NAME
========================================================= */

function serverSavedName(id){
    const input = document.getElementById(id);
    return input ? String(input.dataset.savedFileName || "").trim() : "";
}

function setServerSavedName(id, filename){
    const input = document.getElementById(id);
    if(input){
        input.dataset.savedFileName = filename || "";
    }
}


/* =========================================================
   UPDATE UPLOAD BUTTON
========================================================= */

function updateUploadButton(){

    if(!uploadBtn){
        return;
    }

    const selectedCount = docs.filter(
        id => isFileSelected(id)
    ).length;
    const anySelected = selectedCount > 0;

    uploadBtn.disabled =
        !anySelected;

    if(anySelected){

        uploadBtn.classList.add(
            "enabled"
        );

    }else{

        uploadBtn.classList.remove(
            "enabled"
        );

    }

    if(uploadSelectionStatus){
        uploadSelectionStatus.textContent = anySelected
            ? `${selectedCount} file${selectedCount === 1 ? "" : "s"} selected and ready to submit`
            : "Select files above to enable upload";
        uploadSelectionStatus.classList.toggle("has-selection", anySelected);
    }

}


/* =========================================================
   SET STUDENT ID
========================================================= */

function setStudentId(){

    const field =
        document.getElementById(
            "studentIdField"
        );

    if(field && student){

        field.value =
            student;

    }

}

/* =========================================================
   UPDATE DOCUMENT UI
========================================================= */

function updateDocumentUI(
    id,
    filename,
    uploaded = false
){

    const input =
        document.getElementById(id);

    const nameEl =
        document.getElementById(
            id + "Name"
        );

    const statusEl =
        document.getElementById(
            id + "Status"
        );

    const hasFile =
        Boolean(filename && filename !== "No file chosen");

    const fileBox =
        input
            ? input.closest(".file-box")
            : null;

    if(fileBox){
        fileBox.classList.toggle("has-file", hasFile);
        fileBox.classList.toggle("is-empty", !hasFile);
    }

    if(nameEl){

        nameEl.innerText =
            filename ||
            "No file chosen";

    }

    if(statusEl){

        if(uploaded && hasFile){

            statusEl.innerText =
                "Uploaded ✔";

            statusEl.style.color =
                "#166534";

        }else if(hasFile){

            statusEl.innerText =
                "Selected";

            statusEl.style.color =
                "#166534";

        }else{

            statusEl.innerText =
                "Pending";

            statusEl.style.color =
                "#b91c1c";

        }

    }

}


/* =========================================================
   FILE INPUT EVENTS
========================================================= */

docs.forEach(
    id => {

        const input =
            document.getElementById(id);

        if(!input){
            return;
        }

        input.addEventListener(
            "change",
            function(){
                const requirementCard =
                    this.closest(".admin-requirement");

                if(
                    this.files &&
                    this.files.length > 0
                ){

                    const file =
                        this.files[0];

                    updateDocumentUI(
                        id,
                        file.name,
                        false
                    );

                }else{

                    const saved = serverSavedName(id);

                    updateDocumentUI(
                        id,
                        saved ||
                        "No file chosen",
                        Boolean(saved)
                    );

                }

                if(requirementCard){
                    requirementCard.classList.toggle(
                        "has-selected-file",
                        Boolean(this.files && this.files.length > 0)
                    );
                }

                updateUploadButton();

            }
        );

    }
);


/* =========================================================
   FETCH SERVER DOCUMENT STATE
========================================================= */

async function fetchServerState(){

    if(!student){
        return null;
    }

    try{

        const response =
            await fetch(
                "../check_documents.php?student_id=" +
                encodeURIComponent(student),
                {
                    method:"GET",

                    credentials:
                        "same-origin",

                    cache:
                        "no-store",

                    headers:{
                        "Accept":
                            "application/json"
                    }
                }
            );

        if(!response.ok){

            log(
                "check_documents HTTP error:",
                response.status
            );

            return null;
        }

        const data =
            await response.json();

        log(
            "Server document state:",
            data
        );

        return data;

    }catch(error){

        log(
            "Server document state error:",
            error
        );

        return null;
    }

}


/* =========================================================
   SYNC SERVER DOCUMENTS
========================================================= */

function syncUIFromServerMap(
    uploadedMap = {}
){

    docs.forEach(
        id => {

            const serverFile =
                uploadedMap &&
                uploadedMap[id]
                    ? uploadedMap[id]
                    : null;

            if(serverFile){

                const filename =
                    basename(
                        serverFile
                    );

                setServerSavedName(
                    id,
                    filename
                );

                updateDocumentUI(
                    id,
                    filename,
                    true
                );

            }else{
                const saved = serverSavedName(id);

                if(saved){

                    updateDocumentUI(
                        id,
                        saved,
                        true
                    );

                }else{

                    updateDocumentUI(
                        id,
                        "No file chosen",
                        false
                    );

                }

            }

        }
    );

    updateUploadButton();

}


/* =========================================================
   FORM SUBMIT
========================================================= */

if(uploadForm){

    uploadForm.addEventListener(
        "submit",
        async function(event){

            event.preventDefault();

            if(!student){

                showToast(
                    "Please login first.",
                    false
                );

                return;
            }

            if(!uploadsUnlocked){
                showToast(
                    "These documents are approved. Use a requirement's re-upload icon before replacing a file.",
                    false
                );
                return;
            }

            /*
               At least one new file must be selected.
            */

            const selectedDocs =
                docs.filter(
                    id =>
                        isFileSelected(id)
                );

            if(
                selectedDocs.length === 0
            ){

                showToast(
                    "Please select at least one document.",
                    false
                );

                return;
            }


            setStudentId();


            const formData =
                new FormData(uploadForm);


            if(uploadBtn){

                uploadBtn.disabled =
                    true;

                uploadBtn.textContent =
                    "⏳ Uploading...";

                uploadBtn.classList.add(
                    "enabled"
                );

            }


            try{

                const response =
                    await fetch(
                        uploadForm.action,
                        {
                            method:"POST",

                            body:formData,

                            credentials:
                                "same-origin",

                            headers:{
                                "X-Requested-With":
                                    "XMLHttpRequest",

                                "Accept":
                                    "application/json"
                            }
                        }
                    );


                const responseText =
                    await response.text();

                let data =
                    null;

                try{

                    data =
                        JSON.parse(responseText);

                }catch(parseError){

                    log(
                        "Upload response was not JSON:",
                        responseText
                    );

                }


                /*
                   JSON response
                */

                if(data && typeof data === "object"){

                    log(
                        "Upload response:",
                        data
                    );


                    if(data.success){

                        /*
                           Save returned server filenames.
                        */

                        if(data.uploaded){

                            Object.entries(
                                data.uploaded
                            ).forEach(
                                ([id,path]) => {

                                    const filename =
                                        basename(path);

                                    setServerSavedName(
                                        id,
                                        filename
                                    );

                                    updateDocumentUI(
                                        id,
                                        filename,
                                        true
                                    );

                                }
                            );

                        }


                        /*
                           Save selected filenames
                           even if backend doesn't
                           return every path.
                        */

                        selectedDocs.forEach(
                            id => {

                                const input =
                                    document.getElementById(
                                        id
                                    );

                                if(
                                    input &&
                                    input.files &&
                                    input.files[0]
                                ){

                                    setServerSavedName(
                                        id,
                                        input.files[0].name
                                    );

                                    updateDocumentUI(
                                        id,
                                        input.files[0].name,
                                        true
                                    );

                                }

                            }
                        );


                        /*
                           Clear file inputs.
                           The uploaded file is now stored
                           on the server.
                        */

                        selectedDocs.forEach(
                            id => {

                                const input =
                                    document.getElementById(
                                        id
                                    );

                                if(input){

                                    input.value =
                                        "";

                                }

                            }
                        );


                        showToast(
                            data.message ||
                            "Documents uploaded successfully! ✔",
                            true
                        );


                        /*
                           Re-check server state.
                        */

                        try{

                            const server =
                                await fetchServerState();

                            if(
                                server &&
                                server.success
                            ){

                                syncUIFromServerMap(
                                    server.uploaded ||
                                    {}
                                );

                            }

                        }catch(refreshError){

                            log(
                                "Upload succeeded, but document refresh failed:",
                                refreshError
                            );

                        }


                        if(uploadBtn){

                            uploadBtn.disabled =
                                false;

                            uploadBtn.textContent =
                                "📤 Upload Documents";

                            uploadBtn.classList.add(
                                "enabled"
                            );

                        }

                        return;

                    }


                    /*
                       SERVER ERROR
                    */

                    let errorMessage =
                        data.error ||
                        "Upload failed.";

                    if(
                        data.errors &&
                        typeof data.errors ===
                            "object"
                    ){

                        errorMessage =
                            Object.entries(
                                data.errors
                            )
                            .map(
                                ([field,error]) =>
                                    field +
                                    ": " +
                                    error
                            )
                            .join(" | ");

                    }


                    showToast(
                        errorMessage,
                        false
                    );


                    if(uploadBtn){

                        uploadBtn.disabled =
                            false;

                        uploadBtn.textContent =
                            "📤 Upload Documents";

                        updateUploadButton();

                    }

                    return;

                }


                /*
                   NON-JSON RESPONSE
                */

                log(
                    "Non-JSON upload response:",
                    responseText
                );


                if(response.ok){

                    selectedDocs.forEach(
                        id => {

                            const input =
                                document.getElementById(
                                    id
                                );

                            if(
                                input &&
                                input.files &&
                                input.files[0]
                            ){

                                setServerSavedName(
                                    id,
                                    input.files[0].name
                                );

                            }

                        }
                    );


                    showToast(
                        "Documents uploaded successfully! ✔",
                        true
                    );


                    setTimeout(
                        () => {

                            window.location.reload();

                        },
                        1000
                    );

                    return;

                }


                throw new Error(
                    "Server returned HTTP " +
                    response.status
                );

            }catch(error){

                console.error(
                    "[OJTRACK Documents]",
                    error
                );

                /*
                   If AJAX is unavailable, submit the same multipart form
                   normally so PHP can still save the selected documents.
                */
                if(uploadForm && typeof uploadForm.submit === "function"){
                    uploadForm.submit();
                    return;
                }

                showToast(
                    "Upload failed: " +
                    (error.message || "Unable to contact the upload server."),
                    false
                );


                if(uploadBtn){

                    uploadBtn.disabled =
                        false;

                    uploadBtn.textContent =
                        "📤 Upload Documents";

                    updateUploadButton();

                }

            }

        }
    );

}


/* =========================================================
   DOCUMENT PREVIEW MODAL
========================================================= */

const documentModal =
    document.getElementById(
        "documentModal"
    );

const documentModalTitle =
    document.getElementById(
        "documentModalTitle"
    );

const documentPreviewArea =
    document.getElementById(
        "documentPreviewArea"
    );

const documentModalClose =
    document.getElementById(
        "documentModalClose"
    );


/* =========================================================
   ESCAPE HTML
========================================================= */

function escapeHtml(value){

    return String(value || "")
        .replace(
            /&/g,
            "&amp;"
        )
        .replace(
            /</g,
            "&lt;"
        )
        .replace(
            />/g,
            "&gt;"
        )
        .replace(
            /"/g,
            "&quot;"
        )
        .replace(
            /'/g,
            "&#039;"
        );

}


/* =========================================================
   GET DOCUMENT PATH FROM SERVER
========================================================= */

async function getDocumentPath(
    documentId
){

    if(!student || !documentId){
        return null;
    }


    /*
       First check server.
    */

    try{

        const response =
            await fetch(
                "../check_documents.php?student_id=" +
                encodeURIComponent(student),
                {
                    method:"GET",

                    credentials:
                        "same-origin",

                    cache:
                        "no-store",

                    headers:{
                        "Accept":
                            "application/json"
                    }
                }
            );


        if(response.ok){

            const data =
                await response.json();

            if(
                data &&
                data.success &&
                data.uploaded &&
                data.uploaded[documentId]
            ){

                return data.uploaded[
                    documentId
                ];

            }

        }

    }catch(error){

        log(
            "Unable to get server document path:",
            error
        );

    }


    return null;

}


/* =========================================================
   CONVERT DOCUMENT PATH TO URL
========================================================= */

function documentPathToUrl(
    filePath
){

    if(!filePath){
        return null;
    }

    let path =
        String(filePath)
            .trim();


    /*
       Already a complete URL.
    */

    if(
        path.startsWith("http://") ||
        path.startsWith("https://") ||
        path.startsWith("blob:")
    ){

        return path;

    }


    /*
       Remove leading slash.
    */

    path =
        path.replace(
            /^\/+/,
            ""
        );


    if(
        path.startsWith("uploads/")
    ){

        return documentUploadBaseUrl + path.substring("uploads/".length);

    }

    if(
        path.startsWith("students_documents/")
    ){

        return "../view_document.php?file=" + encodeURIComponent(path);

    }


    /*
       If backend already gives a relative
       path such as "../uploads/file.pdf".
    */

    if(
        path.startsWith("../")
    ){

        return path;

    }


    /*
       Otherwise assume the file is inside
       the project uploads directory.
    */

    return documentUploadBaseUrl + path;

}


/* =========================================================
   OPEN DOCUMENT PREVIEW
========================================================= */

async function openDocumentPreview(
    documentId,
    title
){

    if(!documentModal){
        return;
    }


    documentModalTitle.textContent =
        title ||
        "Document Preview";


    documentPreviewArea.innerHTML = `

        <div class="preview-message">

            <strong>
                Loading document...
            </strong>

            Please wait.

        </div>

    `;


    documentModal.classList.add(
        "show"
    );

    documentModal.setAttribute(
        "aria-hidden",
        "false"
    );

    document.body.style.overflow =
        "hidden";


    const filePath =
        await getDocumentPath(
            documentId
        );


    /*
       No server file.
    */

    if(!filePath){

        documentPreviewArea.innerHTML = `

            <div class="preview-message">

                <strong>
                    📄 No document uploaded
                </strong>

                <div>
                    Please upload this document first
                    before trying to view it.
                </div>

            </div>

        `;

        return;
    }


    const fileUrl =
        documentPathToUrl(
            filePath
        );


    if(!fileUrl){

        documentPreviewArea.innerHTML = `

            <div class="preview-message">

                <strong>
                    Unable to preview document
                </strong>

                The document path is invalid.

            </div>

        `;

        return;
    }


    /*
       Detect file extension.
    */

    const extension =
        String(filePath)
            .split("?")[0]
            .split("#")[0]
            .split(".")
            .pop()
            .toLowerCase();


    /* =====================================================
       PDF
    ===================================================== */

    if(extension === "pdf"){

        documentPreviewArea.innerHTML = `

            <iframe
                src="${escapeHtml(fileUrl)}"
                title="${escapeHtml(title)}"
            ></iframe>

        `;

        return;
    }


    /* =====================================================
       IMAGE
    ===================================================== */

    if(
        extension === "jpg" ||
        extension === "jpeg" ||
        extension === "png" ||
        extension === "gif" ||
        extension === "webp"
    ){

        documentPreviewArea.innerHTML = `

            <img
                src="${escapeHtml(fileUrl)}"
                alt="${escapeHtml(title)}"
                onerror="this.style.display='none'; this.nextElementSibling.style.display='block';"
            >

            <div
                class="preview-message"
                style="display:none;"
            >

                <strong>
                    Unable to display image
                </strong>

                The uploaded file could not be loaded.

                <br>

                <a
                    href="${escapeHtml(fileUrl)}"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="preview-open-btn"
                >
                    ↗ Open File
                </a>

            </div>

        `;

        return;
    }


    /* =====================================================
       DOC / DOCX
    ===================================================== */

    if(
        extension === "doc" ||
        extension === "docx"
    ){

        documentPreviewArea.innerHTML = `

            <div class="preview-message">

                <strong>
                    📄 ${escapeHtml(title)}
                </strong>

                <div>

                    This is a Microsoft Word document.

                    <br>

                    Your browser may not support
                    direct Word document preview.

                </div>

                <a
                    href="${escapeHtml(fileUrl)}"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="preview-open-btn"
                >
                    ↗ Open Document
                </a>

            </div>

        `;

        return;
    }


    /* =====================================================
       OTHER FILE
    ===================================================== */

    documentPreviewArea.innerHTML = `

        <div class="preview-message">

            <strong>
                📄 ${escapeHtml(title)}
            </strong>

            <div>
                This file type cannot be previewed directly.
            </div>

            <a
                href="${escapeHtml(fileUrl)}"
                target="_blank"
                rel="noopener noreferrer"
                class="preview-open-btn"
            >
                ↗ Open Document
            </a>

        </div>

    `;

}


/* =========================================================
   CLOSE DOCUMENT MODAL
========================================================= */

function closeDocumentPreview(){

    if(!documentModal){
        return;
    }

    documentModal.classList.remove(
        "show"
    );

    documentModal.setAttribute(
        "aria-hidden",
        "true"
    );

    documentPreviewArea.innerHTML =
        "";

    document.body.style.overflow =
        "";

}


/* =========================================================
   CLOSE BUTTON
========================================================= */

if(documentModalClose){

    documentModalClose.addEventListener(
        "click",
        closeDocumentPreview
    );

}


/* =========================================================
   CLICK OUTSIDE MODAL
========================================================= */

if(documentModal){

    documentModal.addEventListener(
        "click",
        function(event){

            if(
                event.target ===
                documentModal
            ){

                closeDocumentPreview();

            }

        }
    );

}


/* =========================================================
   ESC KEY
========================================================= */

document.addEventListener(
    "keydown",
    function(event){

        if(
            event.key === "Escape" &&
            documentModal &&
            documentModal.classList.contains(
                "show"
            )
        ){

            closeDocumentPreview();

        }

    }
);


/* =========================================================
   VIEW BUTTONS
========================================================= */

document.addEventListener(
    "click",
    function(event){

        const button =
            event.target.closest(
                ".view-document-btn"
            );

        if(!button){
            return;
        }

        const documentId =
            button.dataset.viewDocument;

        const title =
            button.dataset.documentTitle ||
            "Document Preview";


        openDocumentPreview(
            documentId,
            title
        );

    }
);

document.addEventListener(
    "click",
    async function(event){

        const button =
            event.target.closest(
                ".download-document-btn"
            );

        if(!button){
            return;
        }

        const documentId =
            button.dataset.downloadDocument;

        const title =
            button.dataset.documentTitle ||
            "Document";

        if(!documentId){
            return;
        }

        button.disabled = true;

        try{
            const filePath = await getDocumentPath(documentId);
            if(!filePath){
                showToast("No uploaded document is available to download.", false);
                return;
            }

            const fileUrl = documentPathToUrl(filePath);
            if(!fileUrl){
                throw new Error("The saved document path is invalid.");
            }

            const downloadUrl = new URL(fileUrl, window.location.href);
            if(downloadUrl.pathname.endsWith("/view_document.php")){
                downloadUrl.searchParams.set("download", "1");
            }

            const filename = basename(filePath) || title;
            const downloadLink = document.createElement("a");
            downloadLink.href = downloadUrl.toString();
            downloadLink.download = filename;
            downloadLink.rel = "noopener";
            document.body.appendChild(downloadLink);
            downloadLink.click();
            downloadLink.remove();
        }catch(error){
            console.error("[OJTRACK Documents] Download failed:", error);
            showToast(error.message || "Unable to download this document.", false);
        }finally{
            button.disabled = false;
        }
    }
);

document.addEventListener(
    "click",
    function(event){
        const button = event.target.closest(".reupload-document-btn");
        if(!button){
            return;
        }

        const documentId = button.dataset.reuploadDocument;
        const input = documentId
            ? document.getElementById(documentId)
            : null;

        if(!input){
            showToast("This requirement is no longer available for upload.", false);
            return;
        }

        uploadsUnlocked = true;
        input.disabled = false;

        const fileBox = input.closest(".file-box");
        if(fileBox){
            fileBox.classList.remove("locked");
            const uploadText = fileBox.querySelector(".upload-text");
            if(uploadText){
                uploadText.textContent = "📄 Click to upload";
            }
        }

        if(reuploadModeField){
            reuploadModeField.value = "1";
        }

        input.click();
    }
);

/* =========================================================
   PAGE LOAD
========================================================= */

window.addEventListener(
    "load",
    async function(){

        setStudentId();


        /*
           Initially display filenames rendered from saved server records.
        */

        docs.forEach(
            id => {

                const saved = serverSavedName(id);

                if(saved){

                    updateDocumentUI(
                        id,
                        saved,
                        true
                    );

                }else{

                    updateDocumentUI(
                        id,
                        "No file chosen",
                        false
                    );

                }

            }
        );


        /*
           Verify against MongoDB/server.
        */

        const server =
            await fetchServerState();


        if(
            server &&
            server.success
        ){

            syncUIFromServerMap(
                server.uploaded ||
                {}
            );

        }


        updateUploadButton();

    }
);

</script>

</body>

</html>