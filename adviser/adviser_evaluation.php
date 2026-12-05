
<?php
session_start();
include __DIR__ . "/../db_connect.php";

/* =========================================================
   CHECK ADVISER SESSION
========================================================= */

if (!isset($_SESSION['adviser'])) {
    header("Location: adviserlogin.php");
    exit();
}

$department = (string)($_SESSION['department'] ?? '');
$adviserName = (string)($_SESSION['adviser'] ?? '');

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

/* =========================================================
   VARIABLES
========================================================= */

$students = [];
$evaluations = [];

$message = '';
$messageType = '';

/* =========================================================
   MONGODB COLLECTIONS
========================================================= */

$studentsCollection = null;
$evaluationsCollection = null;

try {

    /*
     * db_connect.php should create:
     *
     * $conn = new MongoDB\Client(...)->selectDatabase(...);
     *
     * Example:
     * $studentsCollection = $conn->selectCollection('students');
     */

    $studentsCollection =
        $conn->selectCollection('students');

    $evaluationsCollection =
        $conn->selectCollection('evaluations');

} catch (Throwable $e) {

    error_log(
        "MongoDB collection error: " .
        $e->getMessage()
    );

    $message =
        "Database connection error.";

    $messageType =
        "error";
}

/* =========================================================
   GET STUDENTS FROM ADVISER'S DEPARTMENT
========================================================= */

if ($studentsCollection !== null) {

    try {

        $studentQuery = [];

        /*
         * If the adviser has a department,
         * only get students from that department.
         */

        if ($department !== '') {

            $studentQuery['department'] =
                $department;
        }

        $studentCursor =
            $studentsCollection->find(
                $studentQuery,
                [
                    'sort' => [
                        'last_name' => 1,
                        'first_name' => 1
                    ]
                ]
            );

        foreach ($studentCursor as $studentDoc) {

            $student =
                json_decode(
                    json_encode($studentDoc),
                    true
                );

            if (is_array($student)) {

                $students[] =
                    $student;
            }
        }

    } catch (Throwable $e) {

        error_log(
            "Student retrieval error: " .
            $e->getMessage()
        );

        $students = [];
    }
}

/* =========================================================
   EVALUATION CRITERIA
========================================================= */

$criteria = [

    'attendance' =>
        'Attendance & Punctuality',

    'quality_work' =>
        'Quality of Work',

    'technical_skills' =>
        'Technical Skills',

    'communication' =>
        'Communication Skills',

    'teamwork' =>
        'Teamwork',

    'initiative' =>
        'Initiative',

    'professionalism' =>
        'Professionalism',

    'responsibility' =>
        'Responsibility',

    'adaptability' =>
        'Adaptability',

    'overall_performance' =>
        'Overall Performance'
];

/* =========================================================
   SUBMIT EVALUATION
========================================================= */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['submit_evaluation'])
) {

    if ($evaluationsCollection === null) {

        $message =
            "Database connection is not available.";

        $messageType =
            "error";

    } else {

        $studentId =
            trim(
                (string)(
                    $_POST['student_id'] ?? ''
                )
            );

        $remarks =
            trim(
                (string)(
                    $_POST['remarks'] ?? ''
                )
            );

        $ratings = [];

        $valid = true;

        /* =================================================
           CHECK STUDENT
        ================================================= */

        if ($studentId === '') {

            $message =
                "Please select a student.";

            $messageType =
                "error";

            $valid = false;
        }

        /* =================================================
           VERIFY STUDENT
        ================================================= */

        $selectedStudent = null;

        if (
            $valid &&
            $studentsCollection !== null
        ) {

            try {

                $selectedStudent =
                    $studentsCollection->findOne(
                        [
                            'student_id' =>
                                $studentId,

                            'department' =>
                                $department
                        ]
                    );

                if ($selectedStudent === null) {

                    $message =
                        "Invalid student or student does not belong to your department.";

                    $messageType =
                        "error";

                    $valid = false;
                }

            } catch (Throwable $e) {

                error_log(
                    "Student verification error: " .
                    $e->getMessage()
                );

                $message =
                    "Unable to verify the selected student.";

                $messageType =
                    "error";

                $valid = false;
            }
        }

        /* =================================================
           GET AND VALIDATE RATINGS
        ================================================= */

        if ($valid) {

            foreach (
                $criteria
                as $field => $label
            ) {

                $rating =
                    isset($_POST[$field])
                    ? (int)$_POST[$field]
                    : 0;

                if (
                    $rating < 1 ||
                    $rating > 5
                ) {

                    $message =
                        "Please provide a rating for all evaluation criteria.";

                    $messageType =
                        "error";

                    $valid = false;

                    break;
                }

                $ratings[$field] =
                    $rating;
            }
        }

        /* =================================================
           CHECK DUPLICATE EVALUATION
        ================================================= */

        if ($valid) {

            try {

                $existingEvaluation =
                    $evaluationsCollection->findOne(
                        [
                            'student_id' =>
                                $studentId,

                            'department' =>
                                $department
                        ]
                    );

                if (
                    $existingEvaluation !== null
                ) {

                    $message =
                        "This student has already been evaluated.";

                    $messageType =
                        "error";

                    $valid = false;
                }

            } catch (Throwable $e) {

                error_log(
                    "Duplicate evaluation check error: " .
                    $e->getMessage()
                );

                $message =
                    "Unable to check existing evaluation.";

                $messageType =
                    "error";

                $valid = false;
            }
        }

        /* =================================================
           SAVE EVALUATION
        ================================================= */

        if ($valid) {

            try {

                $ratingValues =
                    array_values($ratings);

                $totalScore =
                    array_sum($ratingValues);

                $averageScore =
                    $totalScore /
                    count($ratingValues);

                $studentArray =
                    json_decode(
                        json_encode($selectedStudent),
                        true
                    );

                $firstName =
                    (string)(
                        $studentArray['first_name']
                        ?? ''
                    );

                $lastName =
                    (string)(
                        $studentArray['last_name']
                        ?? ''
                    );

                $studentDepartment =
                    (string)(
                        $studentArray['department']
                        ?? ''
                    );

                $company =
                    (string)(
                        $studentArray['ojt_company']
                        ?? ''
                    );

                /*
                 * Some student databases may use
                 * company_name instead of ojt_company.
                 */

                if ($company === '') {

                    $company =
                        (string)(
                            $studentArray['company_name']
                            ?? ''
                        );
                }

                $evaluationData = [

                    'student_id' =>
                        $studentId,

                    'student_name' =>
                        trim(
                            $firstName .
                            ' ' .
                            $lastName
                        ),

                    'department' =>
                        $studentDepartment,

                    'ojt_company' =>
                        $company,

                    'adviser' =>
                        $adviserName,

                    'adviser_department' =>
                        $department,

                    'ratings' =>
                        $ratings,

                    'total_score' =>
                        $totalScore,

                    'average_score' =>
                        round(
                            $averageScore,
                            2
                        ),

                    'remarks' =>
                        $remarks,

                    'status' =>
                        'Submitted',

                    'created_at' =>
                        new MongoDB\BSON\UTCDateTime(),

                    'updated_at' =>
                        new MongoDB\BSON\UTCDateTime()
                ];

                $insertResult =
                    $evaluationsCollection
                    ->insertOne(
                        $evaluationData
                    );

                if (
                    $insertResult
                    ->getInsertedCount() === 1
                ) {

                    $message =
                        "Student evaluation submitted successfully.";

                    $messageType =
                        "success";

                } else {

                    $message =
                        "Evaluation could not be saved.";

                    $messageType =
                        "error";
                }

            } catch (Throwable $e) {

                error_log(
                    "Evaluation submission error: " .
                    $e->getMessage()
                );

                $message =
                    "An error occurred while saving the evaluation.";

                $messageType =
                    "error";
            }
        }
    }
}

/* =========================================================
   GET SUBMITTED EVALUATIONS
========================================================= */

if ($evaluationsCollection !== null) {

    try {

        $evaluationCursor =
            $evaluationsCollection->find(
                [
                    'department' =>
                        $department
                ],
                [
                    'sort' => [
                        'created_at' => -1
                    ]
                ]
            );

        foreach (
            $evaluationCursor
            as $evaluationDoc
        ) {

            $evaluation =
                json_decode(
                    json_encode($evaluationDoc),
                    true
                );

            if (is_array($evaluation)) {

                $evaluations[] =
                    $evaluation;
            }
        }

    } catch (Throwable $e) {

        error_log(
            "Evaluation retrieval error: " .
            $e->getMessage()
        );

        $evaluations = [];
    }
}

/* =========================================================
   EVALUATION COUNT
========================================================= */

$totalEvaluations =
    count($evaluations);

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

    color:
        var(--text-dark);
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

    box-shadow:
        var(--shadow);

    border:
        1px solid rgba(20,82,20,0.06);
}

.header h1 {

    color:
        var(--green-dark);

    font-size: 26px;

    font-weight: 800;

    margin-bottom: 5px;
}

.header p {

    color:
        var(--text-muted);

    font-size: 13px;
}


/* =========================================================
   CARDS
========================================================= */

.cards {

    display: grid;

    grid-template-columns:
        repeat(
            3,
            minmax(200px, 1fr)
        );

    gap: 20px;

    margin-bottom: 25px;
}

.card {

    background: white;

    padding: 22px;

    border-radius: 18px;

    box-shadow:
        var(--shadow);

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

    color:
        var(--text-muted);

    font-size: 13px;

    margin-bottom: 8px;
}

.card p {

    color:
        var(--green-dark);

    font-size: 30px;

    font-weight: 800;
}


/* =========================================================
   MESSAGE
========================================================= */

.message {

    padding: 14px 18px;

    border-radius: 12px;

    margin-bottom: 20px;

    font-size: 13px;

    font-weight: 700;

    display: flex;

    align-items: center;

    gap: 10px;
}

.message.success {

    background: #e7f7ea;

    color: #176b24;

    border:
        1px solid #c8e9cd;
}

.message.error {

    background: #ffeaea;

    color: #b42318;

    border:
        1px solid #f5c2c0;
}


/* =========================================================
   EVALUATION SECTION
========================================================= */

.evaluation-section {

    background: white;

    padding: 25px;

    border-radius: 18px;

    box-shadow:
        var(--shadow);

    border:
        1px solid rgba(20,82,20,0.05);

    margin-bottom: 25px;
}

.section-title {

    margin-bottom: 22px;
}

.section-title h2 {

    color:
        var(--green-dark);

    font-size: 20px;

    font-weight: 800;

    margin-bottom: 5px;
}

.section-title p {

    color:
        var(--text-muted);

    font-size: 13px;
}


/* =========================================================
   FORM
========================================================= */

.form-group {

    margin-bottom: 20px;
}

.form-group label {

    display: block;

    color: #374151;

    font-size: 13px;

    font-weight: 700;

    margin-bottom: 8px;
}

.form-control {

    width: 100%;

    padding: 12px 14px;

    border:
        1px solid #dfe7df;

    border-radius: 10px;

    outline: none;

    background: white;

    color: #374151;

    font-size: 13px;

    transition: 0.2s;
}

.form-control:focus {

    border-color:
        var(--green-light);

    box-shadow:
        0 0 0 3px
        rgba(57,181,74,0.1);
}


/* =========================================================
   STUDENT INFO
========================================================= */

.student-info {

    display: none;

    background:
        #f7fbf7;

    border:
        1px solid #e0eee1;

    border-radius: 12px;

    padding: 16px;

    margin-bottom: 22px;

    grid-template-columns:
        repeat(3, 1fr);

    gap: 15px;
}

.student-info.show {

    display: grid;
}

.info-item span {

    display: block;

    color:
        var(--text-muted);

    font-size: 11px;

    margin-bottom: 4px;
}

.info-item strong {

    color:
        var(--green-dark);

    font-size: 13px;
}


/* =========================================================
   RATING TABLE
========================================================= */

.rating-wrapper {

    overflow-x: auto;

    border:
        1px solid #e7eee8;

    border-radius: 14px;

    margin-top: 10px;

    margin-bottom: 22px;
}

.rating-table {

    width: 100%;

    border-collapse: collapse;

    min-width: 750px;
}

.rating-table thead th {

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color: white;

    padding: 13px 12px;

    font-size: 12px;

    text-align: center;
}

.rating-table thead th:first-child {

    text-align: left;

    width: 45%;
}

.rating-table tbody td {

    padding: 13px 12px;

    border-bottom:
        1px solid #edf1ed;

    font-size: 13px;

    text-align: center;
}

.rating-table tbody td:first-child {

    text-align: left;

    font-weight: 700;

    color: #374151;
}

.rating-table tbody tr:hover {

    background:
        #f7fbf7;
}

.rating-table tbody tr:last-child td {

    border-bottom: none;
}


/* =========================================================
   RATING RADIO
========================================================= */

.rating-option {

    display: inline-flex;

    align-items: center;

    justify-content: center;
}

.rating-option input {

    display: none;
}

.rating-option label {

    width: 34px;
    height: 34px;

    display: flex;

    align-items: center;

    justify-content: center;

    border-radius: 50%;

    border:
        1px solid #d7e3d8;

    color: #64748b;

    font-weight: 800;

    font-size: 12px;

    cursor: pointer;

    transition: 0.2s;

    margin: 0;
}

.rating-option label:hover {

    background:
        #eaf7ec;

    border-color:
        var(--green-light);

    color:
        var(--green-dark);
}

.rating-option input:checked + label {

    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );

    color: white;

    border-color:
        #145214;

    box-shadow:
        0 4px 10px
        rgba(20,82,20,0.2);
}


/* =========================================================
   RATING GUIDE
========================================================= */

.rating-guide {

    background:
        #f7fbf7;

    border:
        1px solid #e2eee3;

    padding: 14px 16px;

    border-radius: 12px;

    margin-bottom: 22px;

    font-size: 12px;

    color: #5b6470;
}

.rating-guide strong {

    color:
        var(--green-dark);
}


/* =========================================================
   REMARKS
========================================================= */

textarea.form-control {

    min-height: 120px;

    resize: vertical;
}


/* =========================================================
   SUBMIT BUTTON
========================================================= */

.submit-btn {

    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );

    color: white;

    border: none;

    padding: 12px 20px;

    border-radius: 10px;

    cursor: pointer;

    font-weight: 800;

    font-size: 13px;

    display: inline-flex;

    align-items: center;

    gap: 8px;

    transition: 0.2s;
}

.submit-btn:hover {

    transform:
        translateY(-2px);

    box-shadow:
        0 8px 18px
        rgba(20,82,20,0.2);
}


/* =========================================================
   EVALUATION TABLE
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

    padding: 14px;

    font-size: 12px;

    text-transform: uppercase;

    letter-spacing: 0.5px;

    text-align: left;

    white-space: nowrap;
}

tbody td {

    padding: 14px;

    border-bottom:
        1px solid #edf1ed;

    font-size: 13px;

    color: #374151;

    vertical-align: middle;
}

tbody tr:hover {

    background:
        #f7fbf7;
}

tbody tr:last-child td {

    border-bottom: none;
}


/* =========================================================
   SCORE
========================================================= */

.score {

    display: inline-flex;

    align-items: center;

    gap: 5px;

    background:
        #e7f7ea;

    color:
        #176b24;

    padding: 6px 10px;

    border-radius: 20px;

    font-weight: 800;

    font-size: 12px;
}

.submitted {

    display: inline-flex;

    align-items: center;

    gap: 5px;

    background:
        #e7f7ea;

    color:
        #176b24;

    padding: 6px 11px;

    border-radius: 20px;

    font-weight: 800;

    font-size: 11px;
}


/* =========================================================
   EMPTY STATE
========================================================= */

.empty-state {

    text-align: center;

    padding: 45px 20px;

    color:
        var(--text-muted);
}

.empty-state i {

    font-size: 38px;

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

@media (max-width: 1000px) {

    .cards {

        grid-template-columns:
            repeat(2, 1fr);
    }

    .student-info {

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

    .student-info {

        grid-template-columns: 1fr;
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

        <span>
            Dashboard
        </span>

    </a>

    <a href="adviser_documents.php">

        <i class="fa-solid fa-file-lines"></i>

        <span>
            Student Documents
        </span>

    </a>

    <a href="adviser_monitoring.php">

        <i class="fa-solid fa-location-crosshairs"></i>

        <span>
            OJT Monitoring
        </span>

    </a>

    <a
        href="adviser_evaluation.php"
        class="active"
    >

        <i class="fa-solid fa-clipboard-check"></i>

        <span>
            Student Evaluation
        </span>

    </a>

    <a href="adviserlogout.php">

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


    <!-- HEADER -->

    <div class="header">

        <div>

            <h1>
                Student Evaluation
            </h1>

            <p>
                Evaluate OJT student performance
                for the <?= clean($department) ?> department.
            </p>

        </div>

    </div>


    <!-- ===================================================
         CARDS
    =================================================== -->

    <div class="cards">

        <div class="card">

            <h3>
                Total Students
            </h3>

            <p>
                <?= count($students) ?>
            </p>

        </div>


        <div class="card">

            <h3>
                Evaluated Students
            </h3>

            <p>
                <?= $totalEvaluations ?>
            </p>

        </div>


        <div class="card">

            <h3>
                Pending Evaluation
            </h3>

            <p>
                <?= max(
                    0,
                    count($students) -
                    $totalEvaluations
                ) ?>
            </p>

        </div>

    </div>


    <!-- ===================================================
         MESSAGE
    =================================================== -->

    <?php if ($message !== ''): ?>

        <div class="message <?= clean($messageType) ?>">

            <?php if ($messageType === 'success'): ?>

                <i class="fa-solid fa-circle-check"></i>

            <?php else: ?>

                <i class="fa-solid fa-circle-exclamation"></i>

            <?php endif; ?>

            <?= clean($message) ?>

        </div>

    <?php endif; ?>


    <!-- ===================================================
         EVALUATION FORM
    =================================================== -->

    <div class="evaluation-section">

        <div class="section-title">

            <h2>

                <i
                    class="fa-solid fa-clipboard-check"
                ></i>

                OJT Student Performance Evaluation

            </h2>

            <p>
                Select a student and provide a rating
                from 1 to 5 for each criterion.
            </p>

        </div>


        <form
            method="POST"
            action=""
            id="evaluationForm"
        >


            <!-- STUDENT -->

            <div class="form-group">

                <label for="student_id">

                    Select Student

                </label>

                <select
                    name="student_id"
                    id="student_id"
                    class="form-control"
                    required
                >

                    <option value="">
                        -- Select Student --
                    </option>


                    <?php foreach ($students as $student): ?>

                        <?php

                        $sid =
                            (string)(
                                $student['student_id']
                                ?? ''
                            );

                        $fname =
                            (string)(
                                $student['first_name']
                                ?? ''
                            );

                        $lname =
                            (string)(
                                $student['last_name']
                                ?? ''
                            );

                        $company =
                            (string)(
                                $student['ojt_company']
                                ?? ''
                            );

                        if ($company === '') {

                            $company =
                                (string)(
                                    $student['company_name']
                                    ?? ''
                                );
                        }

                        $studentDept =
                            (string)(
                                $student['department']
                                ?? ''
                            );

                        ?>

                        <?php if ($sid !== ''): ?>

                            <option
                                value="<?= clean($sid) ?>"
                                data-name="<?= clean(
                                    trim(
                                        $fname .
                                        ' ' .
                                        $lname
                                    )
                                ) ?>"
                                data-department="<?= clean(
                                    $studentDept
                                ) ?>"
                                data-company="<?= clean(
                                    $company
                                ) ?>"
                            >

                                <?= clean($sid) ?>

                                -

                                <?= clean(
                                    trim(
                                        $fname .
                                        ' ' .
                                        $lname
                                    )
                                ) ?>

                            </option>

                        <?php endif; ?>

                    <?php endforeach; ?>

                </select>

            </div>


            <!-- STUDENT INFORMATION -->

            <div
                class="student-info"
                id="studentInfo"
            >

                <div class="info-item">

                    <span>
                        Student Name
                    </span>

                    <strong id="infoName">
                        -
                    </strong>

                </div>


                <div class="info-item">

                    <span>
                        Department
                    </span>

                    <strong id="infoDepartment">
                        -
                    </strong>

                </div>


                <div class="info-item">

                    <span>
                        OJT Company
                    </span>

                    <strong id="infoCompany">
                        -
                    </strong>

                </div>

            </div>


            <!-- RATING GUIDE -->

            <div class="rating-guide">

                <strong>
                    Rating Guide:
                </strong>

                &nbsp;

                1 = Poor &nbsp; | &nbsp;
                2 = Needs Improvement &nbsp; | &nbsp;
                3 = Satisfactory &nbsp; | &nbsp;
                4 = Very Good &nbsp; | &nbsp;
                5 = Excellent

            </div>


            <!-- RATING TABLE -->

            <div class="rating-wrapper">

                <table class="rating-table">

                    <thead>

                        <tr>

                            <th>
                                Performance Criteria
                            </th>

                            <th>1</th>

                            <th>2</th>

                            <th>3</th>

                            <th>4</th>

                            <th>5</th>

                        </tr>

                    </thead>


                    <tbody>

                    <?php foreach (
                        $criteria
                        as $field => $label
                    ): ?>

                        <tr>

                            <td>
                                <?= clean($label) ?>
                            </td>


                            <?php
                            for (
                                $rating = 1;
                                $rating <= 5;
                                $rating++
                            ):
                            ?>

                                <td>

                                    <div
                                        class="rating-option"
                                    >

                                        <input
                                            type="radio"
                                            id="<?= clean(
                                                $field
                                            ) ?>_<?= $rating ?>"
                                            name="<?= clean(
                                                $field
                                            ) ?>"
                                            value="<?= $rating ?>"
                                            required
                                        >

                                        <label
                                            for="<?= clean(
                                                $field
                                            ) ?>_<?= $rating ?>"
                                        >

                                            <?= $rating ?>

                                        </label>

                                    </div>

                                </td>

                            <?php endfor; ?>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>


            <!-- REMARKS -->

            <div class="form-group">

                <label for="remarks">

                    Adviser Remarks

                </label>

                <textarea
                    name="remarks"
                    id="remarks"
                    class="form-control"
                    placeholder="Enter comments, observations, strengths, or recommendations about the student's performance..."
                ></textarea>

            </div>


            <!-- SUBMIT -->

            <button
                type="submit"
                name="submit_evaluation"
                class="submit-btn"
            >

                <i
                    class="fa-solid fa-paper-plane"
                ></i>

                Submit Evaluation

            </button>

        </form>

    </div>


    <!-- ===================================================
         SUBMITTED EVALUATIONS
    =================================================== -->

    <div class="evaluation-section">

        <div class="section-title">

            <h2>

                <i
                    class="fa-solid fa-list-check"
                ></i>

                Submitted Evaluations

            </h2>

            <p>

                Evaluations submitted by you
                for the <?= clean($department) ?> department.

            </p>

        </div>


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
                            OJT Company
                        </th>

                        <th>
                            Average Score
                        </th>

                        <th>
                            Status
                        </th>

                        <th>
                            Remarks
                        </th>

                    </tr>

                </thead>


                <tbody>

                <?php if (empty($evaluations)): ?>

                    <tr>

                        <td
                            colspan="6"
                            class="empty-state"
                        >

                            <i
                                class="fa-solid fa-clipboard-list"
                            ></i>

                            <h3>
                                No Evaluations Yet
                            </h3>

                            <p>
                                Submitted student evaluations
                                will appear here.
                            </p>

                        </td>

                    </tr>

                <?php else: ?>


                    <?php foreach (
                        $evaluations
                        as $evaluation
                    ): ?>

                        <?php

                        $evalStudentId =
                            (string)(
                                $evaluation['student_id']
                                ?? ''
                            );

                        $evalStudentName =
                            (string)(
                                $evaluation['student_name']
                                ?? ''
                            );

                        $evalCompany =
                            (string)(
                                $evaluation['ojt_company']
                                ?? ''
                            );

                        $average =
                            (float)(
                                $evaluation['average_score']
                                ?? 0
                            );

                        $evalStatus =
                            (string)(
                                $evaluation['status']
                                ?? 'Submitted'
                            );

                        $evalRemarks =
                            (string)(
                                $evaluation['remarks']
                                ?? ''
                            );

                        ?>

                        <tr>

                            <td>

                                <strong
                                    style="color:#145214;"
                                >

                                    <?= clean(
                                        $evalStudentId
                                    ) ?>

                                </strong>

                            </td>


                            <td>

                                <strong>

                                    <?= clean(
                                        $evalStudentName
                                    ) ?>

                                </strong>

                            </td>


                            <td>

                                <?= clean(
                                    $evalCompany !== ''
                                        ? $evalCompany
                                        : 'Not assigned'
                                ) ?>

                            </td>


                            <td>

                                <span class="score">

                                    <i
                                        class="fa-solid fa-star"
                                    ></i>

                                    <?= number_format(
                                        $average,
                                        2
                                    ) ?>

                                    / 5

                                </span>

                            </td>


                            <td>

                                <span class="submitted">

                                    <i
                                        class="fa-solid fa-circle-check"
                                    ></i>

                                    <?= clean(
                                        $evalStatus
                                    ) ?>

                                </span>

                            </td>


                            <td>

                                <?= clean(
                                    $evalRemarks !== ''
                                        ? $evalRemarks
                                        : 'No remarks'
                                ) ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>


                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>


<!-- =======================================================
     JAVASCRIPT
======================================================= -->

<script>

/* =========================================================
   STUDENT INFORMATION
========================================================= */

const studentSelect =
    document.getElementById(
        "student_id"
    );

const studentInfo =
    document.getElementById(
        "studentInfo"
    );

const infoName =
    document.getElementById(
        "infoName"
    );

const infoDepartment =
    document.getElementById(
        "infoDepartment"
    );

const infoCompany =
    document.getElementById(
        "infoCompany"
    );


studentSelect.addEventListener(
    "change",
    function () {

        const selectedOption =
            this.options[
                this.selectedIndex
            ];

        if (!this.value) {

            studentInfo.classList.remove(
                "show"
            );

            infoName.textContent =
                "-";

            infoDepartment.textContent =
                "-";

            infoCompany.textContent =
                "-";

            return;
        }

        infoName.textContent =
            selectedOption.dataset.name ||
            "-";

        infoDepartment.textContent =
            selectedOption.dataset.department ||
            "-";

        infoCompany.textContent =
            selectedOption.dataset.company ||
            "Not assigned";

        studentInfo.classList.add(
            "show"
        );
    }
);


/* =========================================================
   CONFIRM SUBMISSION
========================================================= */

const evaluationForm =
    document.getElementById(
        "evaluationForm"
    );

evaluationForm.addEventListener(
    "submit",
    function (event) {

        const confirmed =
            confirm(
                "Are you sure you want to submit this student evaluation?"
            );

        if (!confirmed) {

            event.preventDefault();
        }
    }
);

</script>

</body>

</html>

