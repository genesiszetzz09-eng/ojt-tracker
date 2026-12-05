<?php
/* ============================================================
   OJTRACK
   ADVISER STUDENT EVALUATION

   FILE:
   adviser_student_evaluation.php

   FEATURES:
   - Adviser-only access
   - Department-restricted students
   - Total Students
   - Evaluated Students
   - Pending Evaluation
   - Student list
   - Click student to open evaluation form
   - Evaluation history
   - MongoDB compatible
============================================================ */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . "/../db_connect.php";


/* ============================================================
   SESSION SECURITY
============================================================ */

if (
    !isset($_SESSION['adviser']) ||
    !isset($_SESSION['department'])
) {
    header("Location: adviserlogin.php");
    exit();
}


$adviserName =
    trim((string)(
        $_SESSION['adviser'] ?? 'Adviser'
    ));


$department =
    trim((string)(
        $_SESSION['department'] ?? ''
    ));


/* ============================================================
   DATABASE
============================================================ */

$studentsCollection =
    $conn->selectCollection('students');

$evaluationsCollection =
    $conn->selectCollection('student_evaluations');

$deploymentsCollection =
    $conn->selectCollection('deployments');

$companiesCollection =
    $conn->selectCollection('ojt_companies');


/* ============================================================
   HELPERS
============================================================ */

function clean($value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}


function getValue(
    $data,
    array $keys,
    $default = ''
) {
    foreach ($keys as $key) {

        if (
            is_array($data) &&
            isset($data[$key]) &&
            $data[$key] !== ''
        ) {
            return $data[$key];
        }

        if (
            $data instanceof ArrayAccess &&
            isset($data[$key]) &&
            $data[$key] !== ''
        ) {
            return $data[$key];
        }
    }

    return $default;
}


function fullName($student): string
{
    $first =
        getValue(
            $student,
            [
                'first_name',
                'firstname',
                'firstName'
            ]
        );

    $middle =
        getValue(
            $student,
            [
                'middle_name',
                'middlename',
                'middleName'
            ]
        );

    $last =
        getValue(
            $student,
            [
                'last_name',
                'lastname',
                'lastName'
            ]
        );

    $name =
        trim(
            $first .
            ' ' .
            $middle .
            ' ' .
            $last
        );

    if ($name !== '') {
        return $name;
    }

    return getValue(
        $student,
        [
            'full_name',
            'fullname',
            'name'
        ],
        'Unknown Student'
    );
}


function formatDate($value): string
{
    if (
        $value instanceof
        MongoDB\BSON\UTCDateTime
    ) {
        return $value
            ->toDateTime()
            ->format('M d, Y h:i A');
    }

    if (!empty($value)) {

        $timestamp =
            strtotime((string)$value);

        if ($timestamp !== false) {

            return date(
                'M d, Y h:i A',
                $timestamp
            );
        }
    }

    return 'N/A';
}


/* ============================================================
   SAVE EVALUATION
============================================================ */

$successMessage = '';
$errorMessage = '';

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['submit_evaluation'])
) {

    $studentId =
        trim(
            (string)(
                $_POST['student_id'] ?? ''
            )
        );


    /*
       Make sure the student actually belongs
       to this adviser's department.
    */

    $student =
        $studentsCollection->findOne([
            'student_id' =>
                $studentId,

            'department' =>
                $department
        ]);


    if (!$student) {

        $errorMessage =
            'Student not found or student does not belong to your department.';

    } else {

        try {

            $studentName =
                fullName(
                    json_decode(
                        json_encode($student),
                        true
                    )
                );


            /* ================================================
               EVALUATION DATA
            ================================================ */

            $evaluationData = [

                'student_id' =>
                    $studentId,

                'student_name' =>
                    $studentName,

                'department' =>
                    $department,

                'academic_program' =>
                    getValue(
                        $student,
                        [
                            'academic_program',
                            'program',
                            'course'
                        ],
                        ''
                    ),

                'adviser' =>
                    $adviserName,


                /* Overall evaluation */

                'attendance' =>
                    (int)(
                        $_POST['attendance'] ?? 0
                    ),

                'work_quality' =>
                    (int)(
                        $_POST['work_quality'] ?? 0
                    ),

                'punctuality' =>
                    (int)(
                        $_POST['punctuality'] ?? 0
                    ),

                'communication' =>
                    (int)(
                        $_POST['communication'] ?? 0
                    ),

                'teamwork' =>
                    (int)(
                        $_POST['teamwork'] ?? 0
                    ),

                'responsibility' =>
                    (int)(
                        $_POST['responsibility'] ?? 0
                    ),

                'technical_skills' =>
                    (int)(
                        $_POST['technical_skills'] ?? 0
                    ),

                'professionalism' =>
                    (int)(
                        $_POST['professionalism'] ?? 0
                    ),

                'overall_rating' =>
                    (int)(
                        $_POST['overall_rating'] ?? 0
                    ),

                'comments' =>
                    trim(
                        (string)(
                            $_POST['comments'] ?? ''
                        )
                    ),

                'recommendation' =>
                    trim(
                        (string)(
                            $_POST['recommendation'] ?? ''
                        )
                    ),

                'evaluation_status' =>
                    'Completed',

                'evaluated_at' =>
                    new MongoDB\BSON\UTCDateTime(),

                'updated_at' =>
                    new MongoDB\BSON\UTCDateTime()

            ];


            /* ================================================
               CHECK EXISTING EVALUATION
            ================================================ */

            $existing =
                $evaluationsCollection->findOne([
                    'student_id' =>
                        $studentId,

                    'department' =>
                        $department
                ]);


            if ($existing) {

                /*
                   Update existing evaluation.
                */

                $evaluationsCollection->updateOne(
                    [
                        'student_id' =>
                            $studentId,

                        'department' =>
                            $department
                    ],
                    [
                        '$set' =>
                            $evaluationData
                    ]
                );

                $successMessage =
                    'Evaluation successfully updated.';

            } else {

                /*
                   Create new evaluation.
                */

                $evaluationData['created_at'] =
                    new MongoDB\BSON\UTCDateTime();


                $evaluationsCollection->insertOne(
                    $evaluationData
                );


                $successMessage =
                    'Student evaluation successfully submitted.';
            }


            /*
               Also update the student record
               for easier dashboard checking.
            */

            $studentsCollection->updateOne(
                [
                    'student_id' =>
                        $studentId,

                    'department' =>
                        $department
                ],
                [
                    '$set' => [

                        'evaluation_status' =>
                            'Completed',

                        'evaluation_date' =>
                            new MongoDB\BSON\UTCDateTime(),

                        'evaluated_by' =>
                            $adviserName

                    ]
                ]
            );


        } catch (Throwable $e) {

            error_log(
                'Evaluation Error: ' .
                $e->getMessage()
            );

            $errorMessage =
                'Unable to save evaluation. Please try again.';
        }
    }
}


/* ============================================================
   GET STUDENTS
============================================================ */

$students = [];

try {

    $cursor =
        $studentsCollection->find(
            [
                'department' =>
                    $department
            ],
            [
                'sort' => [
                    'last_name' => 1,
                    'first_name' => 1
                ]
            ]
        );


    foreach ($cursor as $student) {

        $studentArray =
            json_decode(
                json_encode(
                    $student,
                    JSON_INVALID_UTF8_SUBSTITUTE
                ),
                true
            );


        if (is_array($studentArray)) {

            $students[] =
                $studentArray;
        }
    }

} catch (Throwable $e) {

    error_log(
        'Student Query Error: ' .
        $e->getMessage()
    );
}


/* ============================================================
   GET EVALUATIONS
============================================================ */

$evaluations = [];

try {

    $evaluationCursor =
        $evaluationsCollection->find(
            [
                'department' =>
                    $department
            ],
            [
                'sort' => [
                    'evaluated_at' => -1,
                    '_id' => -1
                ]
            ]
        );


    foreach ($evaluationCursor as $evaluation) {

        $evaluationArray =
            json_decode(
                json_encode(
                    $evaluation,
                    JSON_INVALID_UTF8_SUBSTITUTE
                ),
                true
            );


        if (is_array($evaluationArray)) {

            $evaluations[] =
                $evaluationArray;
        }
    }

} catch (Throwable $e) {

    error_log(
        'Evaluation Query Error: ' .
        $e->getMessage()
    );
}


/* ============================================================
   EVALUATED STUDENT IDS
============================================================ */

$evaluatedIds = [];

foreach ($evaluations as $evaluation) {

    $id =
        (string)getValue(
            $evaluation,
            [
                'student_id'
            ],
            ''
        );

    if ($id !== '') {

        $evaluatedIds[$id] = true;
    }
}


/* ============================================================
   COUNTS
============================================================ */

$totalStudents =
    count($students);

$evaluatedStudents =
    count($evaluatedIds);

$pendingStudents =
    max(
        0,
        $totalStudents -
        $evaluatedStudents
    );


/* ============================================================
   STUDENT JAVASCRIPT DATA
============================================================ */

$studentData = [];


foreach ($students as $student) {

    $studentId =
        (string)getValue(
            $student,
            [
                'student_id',
                'studentId',
                'id'
            ],
            ''
        );


    if ($studentId === '') {
        continue;
    }


    $existingEvaluation =
        $evaluationsCollection->findOne(
            [
                'student_id' =>
                    $studentId,

                'department' =>
                    $department
            ]
        );


    $evaluationArray = null;


    if ($existingEvaluation) {

        $evaluationArray =
            json_decode(
                json_encode(
                    $existingEvaluation,
                    JSON_INVALID_UTF8_SUBSTITUTE
                ),
                true
            );
    }


    $studentData[] = [

        'student_id' =>
            $studentId,

        'name' =>
            fullName($student),

        'email' =>
            getValue(
                $student,
                [
                    'email_address',
                    'email'
                ],
                'N/A'
            ),

        'contact' =>
            getValue(
                $student,
                [
                    'contact_number',
                    'phone',
                    'phone_number'
                ],
                'N/A'
            ),

        'program' =>
            getValue(
                $student,
                [
                    'academic_program',
                    'program',
                    'course'
                ],
                'N/A'
            ),

        'department' =>
            $department,

        'ojt_status' =>
            getValue(
                $student,
                [
                    'ojt_status',
                    'status'
                ],
                'N/A'
            ),

        'evaluation' =>
            $evaluationArray

    ];
}


$studentJSON =
    json_encode(
        $studentData,
        JSON_HEX_TAG |
        JSON_HEX_APOS |
        JSON_HEX_QUOT |
        JSON_HEX_AMP
    );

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
    Student Evaluation | OJTRACK
</title>


<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"
>


<style>

/* ============================================================
   GLOBAL
============================================================ */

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

    --green-pale: #edf8ef;

    --background: #f4f8f5;

    --white: #ffffff;

    --text-dark: #1f2937;

    --text-muted: #6b7280;

    --border: #e5e7eb;

    --danger: #c62828;

    --warning: #c58b00;

    --shadow:
        0 8px 25px
        rgba(20,82,20,0.08);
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

    color:
        var(--text-dark);
}


/* ============================================================
   SIDEBAR
============================================================ */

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
        5px 0 20px
        rgba(0,0,0,0.08);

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

    transition: .25s;

    font-weight: 700;

    font-size: 14px;
}


.sidebar a:hover,
.sidebar a.active {

    background:
        rgba(255,255,255,.12);

    transform:
        translateX(5px);

    border-left:
        3px solid #d9fdd9;
}


.sidebar i {

    width: 20px;

    text-align: center;
}


/* ============================================================
   MAIN
============================================================ */

.main {

    margin-left: 260px;

    min-height: 100vh;

    padding: 35px 40px;

    width:
        calc(100% - 260px);
}


/* ============================================================
   HEADER
============================================================ */

.header {

    background: white;

    padding: 22px 25px;

    border-radius: 18px;

    display: flex;

    justify-content: space-between;

    align-items: center;

    margin-bottom: 25px;

    box-shadow:
        var(--shadow);
}


.header h1 {

    color:
        var(--green-dark);

    font-size:
        26px;

    font-weight:
        800;

    margin-bottom:
        5px;
}


.header p {

    color:
        var(--text-muted);

    font-size:
        13px;
}


.adviser-badge {

    display:
        flex;

    align-items:
        center;

    gap:
        10px;

    background:
        var(--green-pale);

    color:
        var(--green-dark);

    padding:
        10px 15px;

    border-radius:
        12px;

    font-size:
        13px;

    font-weight:
        700;
}


.adviser-badge i {

    width:
        34px;

    height:
        34px;

    display:
        flex;

    align-items:
        center;

    justify-content:
        center;

    background:
        white;

    border-radius:
        50%;
}


/* ============================================================
   DASHBOARD CARDS
============================================================ */

.cards {

    display:
        grid;

    grid-template-columns:
        repeat(3, 1fr);

    gap:
        20px;

    margin-bottom:
        25px;
}


.card {

    background:
        white;

    padding:
        22px;

    border-radius:
        18px;

    box-shadow:
        var(--shadow);

    transition:
        .2s;

    position:
        relative;

    overflow:
        hidden;
}


.card:hover {

    transform:
        translateY(-3px);
}


.card h3 {

    color:
        var(--text-muted);

    font-size:
        13px;

    margin-bottom:
        8px;
}


.card p {

    color:
        var(--green-dark);

    font-size:
        30px;

    font-weight:
        800;
}


.card i {

    position:
        absolute;

    right:
        22px;

    top:
        25px;

    font-size:
        30px;

    opacity:
        .12;

    color:
        var(--green);
}


.card-total {

    border-left:
        4px solid
        var(--green);
}


.card-evaluated {

    border-left:
        4px solid
        var(--green-light);
}


.card-pending {

    border-left:
        4px solid
        #c58b00;
}


/* ============================================================
   SECTION
============================================================ */

.section {

    background:
        white;

    padding:
        25px;

    border-radius:
        18px;

    box-shadow:
        var(--shadow);

    margin-bottom:
        25px;
}


.section-header {

    display:
        flex;

    align-items:
        center;

    justify-content:
        space-between;

    gap:
        15px;

    margin-bottom:
        20px;
}


.section-header h2 {

    color:
        var(--green-dark);

    font-size:
        20px;

    font-weight:
        800;
}


.section-header p {

    color:
        var(--text-muted);

    font-size:
        13px;

    margin-top:
        4px;
}


/* ============================================================
   SEARCH
============================================================ */

.search-box {

    position:
        relative;

    width:
        300px;
}


.search-box i {

    position:
        absolute;

    left:
        13px;

    top:
        50%;

    transform:
        translateY(-50%);

    color:
        #9ca3af;
}


.search-box input {

    width:
        100%;

    padding:
        11px 14px 11px 38px;

    border:
        1px solid #dfe7df;

    border-radius:
        10px;

    outline:
        none;

    font-size:
        13px;
}


.search-box input:focus {

    border-color:
        var(--green-light);

    box-shadow:
        0 0 0 3px
        rgba(57,181,74,.1);
}


/* ============================================================
   TABLE
============================================================ */

.table-wrapper {

    overflow-x:
        auto;

    border:
        1px solid #e7eee8;

    border-radius:
        14px;
}


table {

    width:
        100%;

    border-collapse:
        collapse;

    min-width:
        850px;
}


thead th {

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color:
        white;

    padding:
        15px 14px;

    font-size:
        12px;

    text-transform:
        uppercase;

    letter-spacing:
        .5px;

    text-align:
        left;
}


tbody td {

    padding:
        15px 14px;

    border-bottom:
        1px solid #edf1ed;

    font-size:
        13px;
}


.student-row {

    cursor:
        pointer;

    transition:
        .2s;
}


.student-row:hover {

    background:
        #f7fbf7;
}


.student-row.selected {

    background:
        #edf8ef;

    box-shadow:
        inset 4px 0 0
        var(--green);
}


.student-id {

    font-weight:
        700;

    color:
        var(--green-dark);
}


.student-name {

    font-weight:
        700;
}


/* ============================================================
   BADGES
============================================================ */

.badge {

    display:
        inline-flex;

    align-items:
        center;

    gap:
        5px;

    padding:
        6px 10px;

    border-radius:
        20px;

    font-size:
        11px;

    font-weight:
        700;
}


.badge-completed {

    color:
        #166534;

    background:
        #dcfce7;
}


.badge-pending {

    color:
        #92400e;

    background:
        #fef3c7;
}


/* ============================================================
   EVALUATION FORM
============================================================ */

.evaluation-panel {

    display:
        none;

    animation:
        slideDown .25s ease;
}


.evaluation-panel.show {

    display:
        block;
}


@keyframes slideDown {

    from {

        opacity:
            0;

        transform:
            translateY(10px);
    }

    to {

        opacity:
            1;

        transform:
            translateY(0);
    }
}


.evaluation-header {

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color:
        white;

    padding:
        20px;

    border-radius:
        14px 14px 0 0;

    display:
        flex;

    justify-content:
        space-between;

    align-items:
        center;
}


.evaluation-header h2 {

    font-size:
        20px;

    margin-bottom:
        4px;
}


.evaluation-header p {

    font-size:
        12px;

    opacity:
        .85;
}


.close-form {

    border:
        none;

    background:
        rgba(255,255,255,.15);

    color:
        white;

    width:
        38px;

    height:
        38px;

    border-radius:
        9px;

    cursor:
        pointer;

    font-size:
        16px;
}


.form-content {

    padding:
        25px;

    border:
        1px solid #e4ebe4;

    border-top:
        none;

    border-radius:
        0 0 14px 14px;
}


.student-summary {

    display:
        grid;

    grid-template-columns:
        repeat(4, 1fr);

    gap:
        12px;

    margin-bottom:
        25px;
}


.summary-box {

    background:
        #f7fbf7;

    border:
        1px solid #e1ebe1;

    border-radius:
        10px;

    padding:
        12px;
}


.summary-box small {

    display:
        block;

    font-size:
        9px;

    color:
        #7b857b;

    text-transform:
        uppercase;

    margin-bottom:
        5px;
}


.summary-box strong {

    font-size:
        12px;

    color:
        #263526;
}


/* ============================================================
   RATING GRID
============================================================ */

.rating-title {

    color:
        var(--green-dark);

    font-size:
        16px;

    font-weight:
        800;

    margin-bottom:
        12px;
}


.rating-table {

    width:
        100%;

    border-collapse:
        collapse;

    margin-bottom:
        25px;

    min-width:
        650px;
}


.rating-table th {

    background:
        #edf8ef;

    color:
        var(--green-dark);

    padding:
        12px;

    text-align:
        left;

    font-size:
        11px;
}


.rating-table td {

    padding:
        12px;

    border-bottom:
        1px solid #edf1ed;

    font-size:
        12px;
}


.rating-options {

    display:
        flex;

    gap:
        8px;

    flex-wrap:
        wrap;
}


.rating-options label {

    cursor:
        pointer;
}


.rating-options input {

    display:
        none;
}


.rating-options span {

    display:
        inline-flex;

    align-items:
        center;

    justify-content:
        center;

    width:
        34px;

    height:
        34px;

    border:
        1px solid #d8e2d8;

    border-radius:
        8px;

    font-weight:
        700;

    color:
        #5c675c;

    transition:
        .2s;
}


.rating-options input:checked + span {

    background:
        var(--green);

    color:
        white;

    border-color:
        var(--green);
}


/* ============================================================
   FORM FIELDS
============================================================ */

.form-grid {

    display:
        grid;

    grid-template-columns:
        repeat(2, 1fr);

    gap:
        18px;

    margin-bottom:
        20px;
}


.form-group {

    display:
        flex;

    flex-direction:
        column;

    gap:
        7px;
}


.form-group.full {

    grid-column:
        1 / -1;
}


.form-group label {

    font-size:
        12px;

    font-weight:
        700;

    color:
        #374151;
}


.form-group select,
.form-group textarea {

    width:
        100%;

    border:
        1px solid #dce6dc;

    border-radius:
        10px;

    padding:
        11px 12px;

    outline:
        none;

    font-size:
        13px;

    background:
        white;
}


.form-group textarea {

    min-height:
        110px;

    resize:
        vertical;
}


.form-group select:focus,
.form-group textarea:focus {

    border-color:
        var(--green-light);

    box-shadow:
        0 0 0 3px
        rgba(57,181,74,.1);
}


/* ============================================================
   BUTTON
============================================================ */

.submit-area {

    display:
        flex;

    justify-content:
        flex-end;

    gap:
        10px;

    margin-top:
        20px;
}


.btn {

    border:
        none;

    padding:
        12px 20px;

    border-radius:
        10px;

    cursor:
        pointer;

    font-size:
        13px;

    font-weight:
        800;

    transition:
        .2s;
}


.btn-submit {

    color:
        white;

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );
}


.btn-submit:hover {

    transform:
        translateY(-2px);

    box-shadow:
        0 5px 15px
        rgba(31,122,31,.2);
}


/* ============================================================
   HISTORY
============================================================ */

.history-card {

    background:
        white;

    border:
        1px solid #e3ebe3;

    border-radius:
        14px;

    overflow:
        hidden;
}


.history-item {

    display:
        flex;

    align-items:
        center;

    justify-content:
        space-between;

    gap:
        15px;

    padding:
        16px;

    border-bottom:
        1px solid #edf1ed;

    transition:
        .2s;
}


.history-item:last-child {

    border-bottom:
        none;
}


.history-item:hover {

    background:
        #f8fbf8;
}


.history-left {

    display:
        flex;

    align-items:
        center;

    gap:
        13px;
}


.history-icon {

    width:
        42px;

    height:
        42px;

    display:
        flex;

    align-items:
        center;

    justify-content:
        center;

    border-radius:
        11px;

    background:
        #eaf7ea;

    color:
        var(--green-dark);
}


.history-info strong {

    display:
        block;

    font-size:
        13px;

    margin-bottom:
        3px;
}


.history-info span {

    display:
        block;

    font-size:
        11px;

    color:
        var(--text-muted);
}


.history-right {

    text-align:
        right;
}


.history-right strong {

    display:
        block;

    color:
        var(--green-dark);

    font-size:
        13px;
}


.history-right span {

    color:
        var(--text-muted);

    font-size:
        10px;
}


.empty-history {

    text-align:
        center;

    padding:
        45px 20px;

    color:
        var(--text-muted);
}


.empty-history i {

    font-size:
        40px;

    margin-bottom:
        12px;

    color:
        #b9cdbb;
}


/* ============================================================
   ALERT
============================================================ */

.alert {

    padding:
        13px 16px;

    border-radius:
        10px;

    margin-bottom:
        20px;

    font-size:
        13px;

    font-weight:
        600;
}


.alert-success {

    background:
        #eaf7ea;

    color:
        #145214;

    border:
        1px solid #cde6ce;
}


.alert-error {

    background:
        #fff1f1;

    color:
        #9b1c1c;

    border:
        1px solid #f0caca;
}


/* ============================================================
   RESPONSIVE
============================================================ */

@media(max-width:1000px) {

    .cards {

        grid-template-columns:
            1fr 1fr;
    }


    .student-summary {

        grid-template-columns:
            1fr 1fr;
    }

}


@media(max-width:800px) {

    .sidebar {

        position:
            relative;

        width:
            100%;

        height:
            auto;
    }


    .main {

        margin-left:
            0;

        width:
            100%;

        padding:
            20px;
    }


    .header {

        flex-direction:
            column;

        align-items:
            flex-start;
    }


    .section-header {

        flex-direction:
            column;

        align-items:
            flex-start;
    }


    .search-box {

        width:
            100%;
    }


    .form-grid {

        grid-template-columns:
            1fr;
    }

}


@media(max-width:600px) {

    .cards {

        grid-template-columns:
            1fr;
    }


    .student-summary {

        grid-template-columns:
            1fr;
    }


    .history-item {

        align-items:
            flex-start;

        flex-direction:
            column;
    }


    .history-right {

        text-align:
            left;
    }

}

</style>

</head>


<body>


<!-- ============================================================
     SIDEBAR
============================================================ -->

<?php include __DIR__ . '/adviser_sidebar.php'; ?>
<div class="sidebar">

    <h2>
        <?= clean($department) ?> ADVISER
    </h2>


    <a href="adviserpage.php">

        <i class="fa-solid fa-chart-line"></i>

        Dashboard

    </a>


    <a href="adviser_documents.php">

        <i class="fa-solid fa-file-lines"></i>

        Student Documents

    </a>


    <a href="adviser_intern_monitoring.php">

        <i class="fa-solid fa-location-crosshairs"></i>

        OJT Monitoring

    </a>


    <a
        href="adviser_student_evaluation.php"
        class="active"
    >

        <i class="fa-solid fa-clipboard-check"></i>

        Student Evaluation

    </a>


    <a href="adviserlogout.php">

        <i class="fa-solid fa-right-from-bracket"></i>

        Logout

    </a>

</div>



<!-- ============================================================
     MAIN
============================================================ -->

<div class="main">


    <!-- HEADER -->

    <div class="header">

        <div>

            <h1>
                Student Evaluation
            </h1>

            <p>
                Evaluate and monitor the OJT performance
                of students under your department.
            </p>

        </div>


        <div class="adviser-badge">

            <i class="fa-solid fa-user-tie"></i>

            <?= clean($adviserName) ?>

        </div>

    </div>



    <!-- ALERTS -->

    <?php if ($successMessage): ?>

        <div class="alert alert-success">

            <i class="fa-solid fa-circle-check"></i>

            <?= clean($successMessage) ?>

        </div>

    <?php endif; ?>


    <?php if ($errorMessage): ?>

        <div class="alert alert-error">

            <i class="fa-solid fa-circle-exclamation"></i>

            <?= clean($errorMessage) ?>

        </div>

    <?php endif; ?>



    <!-- ========================================================
         DASHBOARD CARDS
    ========================================================= -->

    <div class="cards">


        <div class="card card-total">

            <i class="fa-solid fa-users"></i>

            <h3>
                Total Students
            </h3>

            <p>
                <?= $totalStudents ?>
            </p>

        </div>


        <div class="card card-evaluated">

            <i class="fa-solid fa-circle-check"></i>

            <h3>
                Evaluated Students
            </h3>

            <p>
                <?= $evaluatedStudents ?>
            </p>

        </div>


        <div class="card card-pending">

            <i class="fa-solid fa-clock"></i>

            <h3>
                Pending Evaluation
            </h3>

            <p>
                <?= $pendingStudents ?>
            </p>

        </div>


    </div>



    <!-- ========================================================
         STUDENT LIST
    ========================================================= -->

    <div class="section">

        <div class="section-header">

            <div>

                <h2>
                    Students
                </h2>

                <p>
                    Click a student to open the evaluation form.
                </p>

            </div>


            <div class="search-box">

                <i class="fa-solid fa-search"></i>

                <input
                    type="text"
                    id="studentSearch"
                    placeholder="Search student..."
                >

            </div>

        </div>



        <?php if (!empty($students)): ?>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>
                                Student ID
                            </th>

                            <th>
                                Student Name
                            </th>

                            <th>
                                Program
                            </th>

                            <th>
                                OJT Status
                            </th>

                            <th>
                                Evaluation
                            </th>

                        </tr>

                    </thead>


                    <tbody id="studentTableBody">

                    <?php foreach (
                        $students as $index => $student
                    ): ?>

                        <?php

                        $studentId =
                            (string)getValue(
                                $student,
                                [
                                    'student_id',
                                    'studentId',
                                    'id'
                                ],
                                ''
                            );


                        $studentName =
                            fullName(
                                $student
                            );


                        $program =
                            getValue(
                                $student,
                                [
                                    'academic_program',
                                    'program',
                                    'course'
                                ],
                                'N/A'
                            );


                        $ojtStatus =
                            getValue(
                                $student,
                                [
                                    'ojt_status',
                                    'status'
                                ],
                                'N/A'
                            );


                        $isEvaluated =
                            isset(
                                $evaluatedIds[
                                    $studentId
                                ]
                            );

                        ?>

                        <tr
                            class="student-row"
                            data-index="<?= $index ?>"
                        >

                            <td>

                                <span class="student-id">

                                    <?= clean($studentId) ?>

                                </span>

                            </td>


                            <td>

                                <span class="student-name">

                                    <?= clean($studentName) ?>

                                </span>

                            </td>


                            <td>

                                <?= clean($program) ?>

                            </td>


                            <td>

                                <?= clean($ojtStatus) ?>

                            </td>


                            <td>

                                <?php if ($isEvaluated): ?>

                                    <span class="badge badge-completed">

                                        <i class="fa-solid fa-check"></i>

                                        Completed

                                    </span>

                                <?php else: ?>

                                    <span class="badge badge-pending">

                                        <i class="fa-solid fa-clock"></i>

                                        Pending

                                    </span>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        <?php else: ?>

            <div class="empty-history">

                <i class="fa-solid fa-users"></i>

                <h3>
                    No students found
                </h3>

                <p>
                    There are no students under
                    <?= clean($department) ?>.
                </p>

            </div>

        <?php endif; ?>

    </div>



    <!-- ========================================================
         EVALUATION FORM
    ========================================================= -->

    <div
        class="section evaluation-panel"
        id="evaluationPanel"
    >

        <div class="evaluation-header">

            <div>

                <h2 id="evaluationStudentName">
                    Student Evaluation
                </h2>

                <p id="evaluationStudentId">
                    Select a student
                </p>

            </div>


            <button
                type="button"
                class="close-form"
                onclick="closeEvaluation()"
            >

                <i class="fa-solid fa-xmark"></i>

            </button>

        </div>



        <div class="form-content">


            <!-- STUDENT SUMMARY -->

            <div class="student-summary">

                <div class="summary-box">

                    <small>
                        Student ID
                    </small>

                    <strong id="summaryId">
                        N/A
                    </strong>

                </div>


                <div class="summary-box">

                    <small>
                        Program
                    </small>

                    <strong id="summaryProgram">
                        N/A
                    </strong>

                </div>


                <div class="summary-box">

                    <small>
                        Department
                    </small>

                    <strong id="summaryDepartment">
                        N/A
                    </strong>

                </div>


                <div class="summary-box">

                    <small>
                        OJT Status
                    </small>

                    <strong id="summaryStatus">
                        N/A
                    </strong>

                </div>

            </div>



            <!-- FORM -->

            <form
                method="POST"
                id="evaluationForm"
            >

                <input
                    type="hidden"
                    name="student_id"
                    id="formStudentId"
                >


                <h3 class="rating-title">
                    Performance Evaluation
                </h3>


                <div
                    style="
                        overflow-x:auto;
                        margin-bottom:25px;
                    "
                >

                    <table class="rating-table">

                        <thead>

                            <tr>

                                <th>
                                    Evaluation Criteria
                                </th>

                                <th>
                                    1
                                </th>

                                <th>
                                    2
                                </th>

                                <th>
                                    3
                                </th>

                                <th>
                                    4
                                </th>

                                <th>
                                    5
                                </th>

                            </tr>

                        </thead>


                        <tbody>


                        <?php

                        $criteria = [

                            'attendance' =>
                                'Attendance',

                            'work_quality' =>
                                'Quality of Work',

                            'punctuality' =>
                                'Punctuality',

                            'communication' =>
                                'Communication Skills',

                            'teamwork' =>
                                'Teamwork',

                            'responsibility' =>
                                'Responsibility',

                            'technical_skills' =>
                                'Technical Skills',

                            'professionalism' =>
                                'Professionalism'

                        ];

                        ?>


                        <?php foreach (
                            $criteria as $field => $label
                        ): ?>

                            <tr>

                                <td>
                                    <strong>
                                        <?= clean($label) ?>
                                    </strong>
                                </td>


                                <?php for (
                                    $rating = 1;
                                    $rating <= 5;
                                    $rating++
                                ): ?>

                                    <td>

                                        <div class="rating-options">

                                            <label>

                                                <input
                                                    type="radio"
                                                    name="<?= clean($field) ?>"
                                                    value="<?= $rating ?>"
                                                    required
                                                >

                                                <span>
                                                    <?= $rating ?>
                                                </span>

                                            </label>

                                        </div>

                                    </td>

                                <?php endfor; ?>

                            </tr>

                        <?php endforeach; ?>


                        </tbody>

                    </table>

                </div>



                <!-- OVERALL -->

                <div class="form-grid">


                    <div class="form-group">

                        <label>
                            Overall Rating
                        </label>

                        <select
                            name="overall_rating"
                            id="overallRating"
                            required
                        >

                            <option value="">
                                Select rating
                            </option>

                            <option value="5">
                                5 - Excellent
                            </option>

                            <option value="4">
                                4 - Very Good
                            </option>

                            <option value="3">
                                3 - Good
                            </option>

                            <option value="2">
                                2 - Needs Improvement
                            </option>

                            <option value="1">
                                1 - Poor
                            </option>

                        </select>

                    </div>



                    <div class="form-group">

                        <label>
                            Recommendation
                        </label>

                        <select
                            name="recommendation"
                            id="recommendation"
                            required
                        >

                            <option value="">
                                Select recommendation
                            </option>

                            <option value="Highly Recommended">
                                Highly Recommended
                            </option>

                            <option value="Recommended">
                                Recommended
                            </option>

                            <option value="Recommended with Improvement">
                                Recommended with Improvement
                            </option>

                            <option value="Not Recommended">
                                Not Recommended
                            </option>

                        </select>

                    </div>



                    <div class="form-group full">

                        <label>
                            Adviser Comments / Remarks
                        </label>

                        <textarea
                            name="comments"
                            id="comments"
                            placeholder="Enter your evaluation comments and remarks..."
                            required
                        ></textarea>

                    </div>


                </div>



                <!-- SUBMIT -->

                <div class="submit-area">

                    <button
                        type="button"
                        class="btn"
                        onclick="closeEvaluation()"
                    >

                        Cancel

                    </button>


                    <button
                        type="submit"
                        name="submit_evaluation"
                        class="btn btn-submit"
                    >

                        <i class="fa-solid fa-check"></i>

                        Submit Evaluation

                    </button>

                </div>


            </form>

        </div>

    </div>



    <!-- ========================================================
         EVALUATION HISTORY
    ========================================================= -->

    <div class="section">

        <div class="section-header">

            <div>

                <h2>
                    Evaluation History
                </h2>

                <p>
                    Students whose OJT evaluation has already
                    been completed.
                </p>

            </div>

        </div>



        <div class="history-card">

            <?php if (!empty($evaluations)): ?>


                <?php foreach (
                    $evaluations as $evaluation
                ): ?>

                    <?php

                    $historyName =
                        getValue(
                            $evaluation,
                            [
                                'student_name'
                            ],
                            'Unknown Student'
                        );


                    $historyId =
                        getValue(
                            $evaluation,
                            [
                                'student_id'
                            ],
                            'N/A'
                        );


                    $historyProgram =
                        getValue(
                            $evaluation,
                            [
                                'academic_program'
                            ],
                            'N/A'
                        );


                    $historyRating =
                        getValue(
                            $evaluation,
                            [
                                'overall_rating'
                            ],
                            'N/A'
                        );


                    $historyDate =
                        formatDate(
                            getValue(
                                $evaluation,
                                [
                                    'evaluated_at',
                                    'updated_at',
                                    'created_at'
                                ],
                                ''
                            )
                        );

                    ?>


                    <div class="history-item">


                        <div class="history-left">

                            <div class="history-icon">

                                <i class="fa-solid fa-user-check"></i>

                            </div>


                            <div class="history-info">

                                <strong>

                                    <?= clean($historyName) ?>

                                </strong>

                                <span>

                                    ID:
                                    <?= clean($historyId) ?>

                                    &nbsp; • &nbsp;

                                    <?= clean($historyProgram) ?>

                                </span>

                                <span>

                                    Evaluated by:
                                    <?= clean(
                                        getValue(
                                            $evaluation,
                                            ['adviser'],
                                            $adviserName
                                        )
                                    ) ?>

                                </span>

                            </div>

                        </div>



                        <div class="history-right">

                            <strong>

                                <?= clean(
                                    $historyRating
                                ) ?>/5

                            </strong>

                            <span>

                                <?= clean(
                                    $historyDate
                                ) ?>

                            </span>

                        </div>


                    </div>

                <?php endforeach; ?>


            <?php else: ?>


                <div class="empty-history">

                    <i class="fa-solid fa-clipboard-check"></i>

                    <h3>
                        No Evaluation History
                    </h3>

                    <p>
                        No student has completed an evaluation yet.
                    </p>

                </div>


            <?php endif; ?>

        </div>

    </div>


</div>



<script>

/* ============================================================
   STUDENT DATA
============================================================ */

const students =
    <?= $studentJSON ?: '[]' ?>;


/* ============================================================
   SEARCH
============================================================ */

const search =
    document.getElementById(
        'studentSearch'
    );


if (search) {

    search.addEventListener(
        'input',
        function()
        {

            const keyword =
                this.value
                    .toLowerCase()
                    .trim();


            document
                .querySelectorAll(
                    '.student-row'
                )
                .forEach(
                    function(row)
                    {

                        const text =
                            row.innerText
                                .toLowerCase();


                        row.style.display =
                            text.includes(keyword)
                                ? ''
                                : 'none';

                    }
                );

        }
    );

}


/* ============================================================
   CLICK STUDENT
============================================================ */

document
    .querySelectorAll(
        '.student-row'
    )
    .forEach(
        function(row)
        {

            row.addEventListener(
                'click',
                function()
                {

                    const index =
                        parseInt(
                            this.dataset.index
                        );


                    openEvaluation(
                        index
                    );

                }
            );

        }
    );


/* ============================================================
   OPEN EVALUATION
============================================================ */

function openEvaluation(index)
{
    const student =
        students[index];


    if (!student) {
        return;
    }


    document
        .querySelectorAll(
            '.student-row'
        )
        .forEach(
            function(row)
            {
                row.classList.remove(
                    'selected'
                );
            }
        );


    const row =
        document.querySelector(
            '.student-row[data-index="' +
            index +
            '"]'
        );


    if (row) {

        row.classList.add(
            'selected'
        );
    }


    const panel =
        document.getElementById(
            'evaluationPanel'
        );


    panel.classList.add(
        'show'
    );


    document
        .getElementById(
            'evaluationStudentName'
        )
        .textContent =
            student.name;


    document
        .getElementById(
            'evaluationStudentId'
        )
        .textContent =
            'Student ID: ' +
            student.student_id;


    document
        .getElementById(
            'summaryId'
        )
        .textContent =
            student.student_id;


    document
        .getElementById(
            'summaryProgram'
        )
        .textContent =
            student.program;


    document
        .getElementById(
            'summaryDepartment'
        )
        .textContent =
            student.department;


    document
        .getElementById(
            'summaryStatus'
        )
        .textContent =
            student.ojt_status;


    document
        .getElementById(
            'formStudentId'
        )
        .value =
            student.student_id;


    /*
       If the student already has an evaluation,
       load the existing values for editing.
    */

    if (student.evaluation) {

        loadExistingEvaluation(
            student.evaluation
        );

    } else {

        clearEvaluationForm();

    }


    panel.scrollIntoView({
        behavior:
            'smooth',

        block:
            'start'
    });
}


/* ============================================================
   LOAD EXISTING EVALUATION
============================================================ */

function loadExistingEvaluation(
    evaluation
)
{

    const fields = [

        'attendance',
        'work_quality',
        'punctuality',
        'communication',
        'teamwork',
        'responsibility',
        'technical_skills',
        'professionalism'

    ];


    fields.forEach(
        function(field)
        {

            const value =
                evaluation[field];


            if (!value) {
                return;
            }


            const radio =
                document.querySelector(
                    'input[name="' +
                    field +
                    '"][value="' +
                    value +
                    '"]'
                );


            if (radio) {

                radio.checked =
                    true;
            }

        }
    );


    document
        .getElementById(
            'overallRating'
        )
        .value =
            evaluation.overall_rating ||
            '';


    document
        .getElementById(
            'recommendation'
        )
        .value =
            evaluation.recommendation ||
            '';


    document
        .getElementById(
            'comments'
        )
        .value =
            evaluation.comments ||
            '';
}


/* ============================================================
   CLEAR FORM
============================================================ */

function clearEvaluationForm()
{
    document
        .querySelectorAll(
            '#evaluationForm input[type="radio"]'
        )
        .forEach(
            function(input)
            {
                input.checked =
                    false;
            }
        );


    document
        .getElementById(
            'overallRating'
        )
        .value =
            '';


    document
        .getElementById(
            'recommendation'
        )
        .value =
            '';


    document
        .getElementById(
            'comments'
        )
        .value =
            '';
}


/* ============================================================
   CLOSE FORM
============================================================ */

function closeEvaluation()
{
    document
        .getElementById(
            'evaluationPanel'
        )
        .classList.remove(
            'show'
        );


    document
        .querySelectorAll(
            '.student-row'
        )
        .forEach(
            function(row)
            {
                row.classList.remove(
                    'selected'
                );
            }
        );
}


/* ============================================================
   AUTO HIDE ALERT
============================================================ */

setTimeout(
    function()
    {

        document
            .querySelectorAll(
                '.alert'
            )
            .forEach(
                function(alert)
                {

                    alert.style.transition =
                        'opacity .4s';

                    alert.style.opacity =
                        '0';

                }
            );

    },
    5000
);

</script>


</body>

</html>