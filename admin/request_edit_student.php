
<?php
session_start();
include __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";

use MongoDB\BSON\ObjectId;

// =========================================================
// ADMIN SESSION CHECK
// =========================================================

if (!isset($_SESSION['admin'])) {
    header("Location: ../main_login.php");
    exit();
}
enforceSippCoordinatorPageAccess();

// =========================================================
// STUDENTS COLLECTION
// =========================================================

try {
    $studentsColl = $conn->selectCollection('students');
} catch (Throwable $e) {
    error_log("Students collection error: " . $e->getMessage());
    die("Unable to connect to student database.");
}

// =========================================================
// GET MONGODB DOCUMENT ID
// =========================================================

$id = $_GET['id'] ?? $_POST['id'] ?? '';

if ($id === '') {
    die("Invalid student ID.");
}

// =========================================================
// CONVERT ID TO OBJECTID
// =========================================================

try {
    $objectId = new ObjectId($id);
} catch (Throwable $e) {
    die("Invalid student ID format.");
}

// =========================================================
// MESSAGE
// =========================================================

$message = '';
$messageType = '';

// =========================================================
// UPDATE STUDENT
// =========================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Get submitted information

    $student_id = trim($_POST['student_id'] ?? '');

    $first_name = trim($_POST['first_name'] ?? '');

    $last_name = trim($_POST['last_name'] ?? '');

    $email_address = trim($_POST['email_address'] ?? '');

    $department = trim($_POST['department'] ?? '');

    $academic_program = trim($_POST['academic_program'] ?? '');


    // =====================================================
    // VALIDATION
    // =====================================================

    if (
        $student_id === '' ||
        $first_name === '' ||
        $last_name === '' ||
        $email_address === '' ||
        $department === '' ||
        $academic_program === ''
    ) {

        $message = "Please fill in all required fields.";
        $messageType = "error";

    } elseif (!filter_var($email_address, FILTER_VALIDATE_EMAIL)) {

        $message = "Please enter a valid email address.";
        $messageType = "error";

    } else {

        try {

            // =================================================
            // CHECK DUPLICATE STUDENT ID
            // =================================================

            $existingStudentId = $studentsColl->findOne([
                'student_id' => $student_id,
                '_id' => [
                    '$ne' => $objectId
                ]
            ]);

            if ($existingStudentId) {

                $message = "Student ID is already being used by another student.";
                $messageType = "error";

            } else {

                // =================================================
                // CHECK DUPLICATE EMAIL
                // =================================================

                $existingEmail = $studentsColl->findOne([
                    'email_address' => strtolower($email_address),
                    '_id' => [
                        '$ne' => $objectId
                    ]
                ]);

                if ($existingEmail) {

                    $message = "Email address is already being used by another student.";
                    $messageType = "error";

                } else {

                    // =================================================
                    // UPDATE DATA
                    // =================================================

                    $updateData = [

                        'student_id' => $student_id,

                        'first_name' => $first_name,

                        'last_name' => $last_name,

                        'email_address' => strtolower($email_address),

                        'department' => $department,

                        'academic_program' => $academic_program

                    ];


                    // =================================================
                    // UPDATE MONGODB
                    // =================================================

                    $result = $studentsColl->updateOne(

                        [
                            '_id' => $objectId
                        ],

                        [
                            '$set' => $updateData
                        ]

                    );


                    if ($result->getMatchedCount() === 0) {

                        $message = "Student record was not found.";
                        $messageType = "error";

                    } else {

                        // =================================================
                        // SUCCESS
                        // =================================================

                        header(
                            "Location: studentlistpage.php?updated=1"
                        );

                        exit();

                    }

                }

            }

        } catch (Throwable $e) {

            error_log(
                "Student update error: " .
                $e->getMessage()
            );

            $message = "Failed to update student information.";
            $messageType = "error";
        }

    }

}

// =========================================================
// GET STUDENT INFORMATION
// =========================================================

try {

    $student = $studentsColl->findOne([
        '_id' => $objectId
    ]);

    if (!$student) {
        die("Student record not found.");
    }

} catch (Throwable $e) {

    error_log(
        "Student retrieval error: " .
        $e->getMessage()
    );

    die("Unable to retrieve student information.");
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

<title>Edit Student Information</title>

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"
>

<style>

/* =========================================================
   GENERAL
========================================================= */

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: Arial, Helvetica, sans-serif;
}

body {
    background: #f4f6f9;
}


/* =========================================================
   HEADER
========================================================= */

.header {
    width: 100%;
    background: #145214;
    color: white;

    padding: 20px 30px;

    display: flex;
    justify-content: space-between;
    align-items: center;

    box-shadow: 0 4px 10px rgba(0,0,0,0.1);
}

.header h1 {
    font-size: 26px;
}


/* =========================================================
   BACK BUTTON
========================================================= */

.back-btn {
    padding: 10px 18px;

    border: none;
    border-radius: 8px;

    background: #111;
    color: white;

    cursor: pointer;
    text-decoration: none;

    transition: 0.3s;
}

.back-btn:hover {
    background: #333;
}


/* =========================================================
   CONTAINER
========================================================= */

.container {
    max-width: 850px;

    margin: 40px auto;

    padding: 20px;
}


/* =========================================================
   CARD
========================================================= */

.form-card {
    background: white;

    padding: 30px;

    border-radius: 18px;

    box-shadow:
        0 8px 20px rgba(0,0,0,0.08);
}


/* =========================================================
   TITLE
========================================================= */

.title {
    color: #145214;

    font-size: 24px;

    font-weight: bold;

    margin-bottom: 25px;
}


/* =========================================================
   FORM GRID
========================================================= */

.form-grid {
    display: grid;

    grid-template-columns:
        repeat(2, 1fr);

    gap: 20px;
}


/* =========================================================
   FORM GROUP
========================================================= */

.form-group {
    display: flex;

    flex-direction: column;
}


/* =========================================================
   FULL WIDTH
========================================================= */

.form-group.full {
    grid-column: 1 / -1;
}


/* =========================================================
   LABEL
========================================================= */

label {
    font-weight: bold;

    margin-bottom: 7px;

    color: #333;
}


/* =========================================================
   INPUT / SELECT
========================================================= */

input,
select {

    padding: 12px;

    border: 1px solid #ccc;

    border-radius: 8px;

    font-size: 15px;

    outline: none;

    background: white;
}

input:focus,
select:focus {

    border-color: #145214;
}


/* =========================================================
   SAVE BUTTON
========================================================= */

.save-btn {

    margin-top: 25px;

    padding: 13px 22px;

    background: #145214;

    color: white;

    border: none;

    border-radius: 8px;

    font-size: 16px;

    cursor: pointer;

    transition: 0.3s;
}

.save-btn:hover {

    background: #1c6d1c;
}


/* =========================================================
   CANCEL BUTTON
========================================================= */

.cancel-btn {

    margin-left: 10px;

    padding: 13px 22px;

    background: #555;

    color: white;

    border: none;

    border-radius: 8px;

    cursor: pointer;

    text-decoration: none;

    display: inline-block;
}

.cancel-btn:hover {

    background: #333;
}


/* =========================================================
   MESSAGE
========================================================= */

.message {

    padding: 12px;

    border-radius: 8px;

    margin-bottom: 20px;

    font-weight: bold;
}

.message.error {

    background: #ffdede;

    color: #b00000;
}


/* =========================================================
   RESPONSIVE
========================================================= */

@media(max-width:700px) {

    .form-grid {

        grid-template-columns: 1fr;
    }

    .form-group.full {

        grid-column: auto;
    }

}

</style>

</head>


<body>


<!-- =========================================================
     HEADER
========================================================= -->

<div class="header">

    <h1>

        <i class="fas fa-user-edit"></i>

        Edit Student Information

    </h1>


    <a
        href="studentlistpage.php"
        class="back-btn"
    >

        <i class="fas fa-arrow-left"></i>

        Back

    </a>

</div>


<!-- =========================================================
     CONTENT
========================================================= -->

<div class="container">

    <div class="form-card">


        <div class="title">

            Student Information

        </div>


        <!-- =================================================
             ERROR MESSAGE
        ================================================== -->

        <?php if ($message !== ''): ?>

            <div
                class="message <?= htmlspecialchars($messageType) ?>"
            >

                <?= htmlspecialchars($message) ?>

            </div>

        <?php endif; ?>


        <!-- =================================================
             EDIT FORM
        ================================================== -->

        <form method="POST">


            <!-- MONGODB DOCUMENT ID -->

            <input
                type="hidden"
                name="id"
                value="<?= htmlspecialchars($id) ?>"
            >


            <div class="form-grid">


                <!-- =========================================
                     STUDENT ID
                ========================================== -->

                <div class="form-group">

                    <label>
                        Student ID *
                    </label>

                    <input
                        type="text"
                        name="student_id"

                        value="<?= htmlspecialchars(
                            (string)(
                                $student['student_id'] ?? ''
                            )
                        ) ?>"

                        required
                    >

                </div>


                <!-- =========================================
                     FIRST NAME
                ========================================== -->

                <div class="form-group">

                    <label>
                        First Name *
                    </label>

                    <input
                        type="text"
                        name="first_name"

                        value="<?= htmlspecialchars(
                            (string)(
                                $student['first_name'] ?? ''
                            )
                        ) ?>"

                        required
                    >

                </div>


                <!-- =========================================
                     LAST NAME
                ========================================== -->

                <div class="form-group">

                    <label>
                        Last Name *
                    </label>

                    <input
                        type="text"
                        name="last_name"

                        value="<?= htmlspecialchars(
                            (string)(
                                $student['last_name'] ?? ''
                            )
                        ) ?>"

                        required
                    >

                </div>


                <!-- =========================================
                     EMAIL ADDRESS
                ========================================== -->

                <div class="form-group full">

                    <label>
                        Email Address *
                    </label>

                    <input
                        type="email"
                        name="email_address"

                        value="<?= htmlspecialchars(
                            (string)(
                                $student['email_address'] ?? ''
                            )
                        ) ?>"

                        required
                    >

                </div>


                <!-- =========================================
                     DEPARTMENT
                ========================================== -->

                <div class="form-group">

                    <label>
                        Department *
                    </label>

                    <select
                        name="department"
                        required
                    >

                        <option value="">
                            Select Department
                        </option>

                        <?php

                        $departments = [

                            'COA',
                            'CCSE',
                            'CCST',
                            'CAS',
                            'CTED',
                            'HM',
                            'BA'

                        ];

                        foreach ($departments as $dept):

                        ?>

                            <option
                                value="<?= htmlspecialchars($dept) ?>"

                                <?= (
                                    ($student['department'] ?? '')
                                    === $dept
                                )
                                ? 'selected'
                                : ''
                                ?>
                            >

                                <?= htmlspecialchars($dept) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <!-- =========================================
                     ACADEMIC PROGRAM
                ========================================== -->

                <div class="form-group">

                    <label>
                        Academic Program *
                    </label>

                    <input
                        type="text"
                        name="academic_program"

                        value="<?= htmlspecialchars(
                            (string)(
                                $student['academic_program'] ?? ''
                            )
                        ) ?>"

                        placeholder="e.g. BSIT"

                        required
                    >

                </div>


            </div>


            <!-- =================================================
                 BUTTONS
            ================================================== -->

            <button
                type="submit"
                class="save-btn"
            >

                <i class="fas fa-save"></i>

                Save Changes

            </button>


            <a
                href="studentlistpage.php"
                class="cancel-btn"
            >

                <i class="fas fa-times"></i>

                Cancel

            </a>


        </form>

    </div>

</div>


</body>

</html>
