<?php

session_start();
include __DIR__ . "/../db_connect.php";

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

$adviserDepartment = trim(
    (string)($_SESSION['department'] ?? '')
);

/* =========================================================
   CHECK STUDENT ID
========================================================= */

if (
    !isset($_GET['student_id']) ||
    trim((string)$_GET['student_id']) === ''
) {
    die("Student ID is required.");
}

$studentId = trim(
    (string)$_GET['student_id']
);

/* =========================================================
   HELPER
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
   GET STUDENT
========================================================= */

$student = null;

try {

    $studentsCollection =
        $conn->selectCollection('students');

    /*
     * The adviser can only access students
     * belonging to the adviser's department.
     */

    $student = $studentsCollection->findOne([
        'student_id' => $studentId,
        'department' => $adviserDepartment
    ]);

} catch (Throwable $e) {

    error_log(
        "Adviser edit student load error: " .
        $e->getMessage()
    );

    die(
        "Unable to load student information."
    );
}

/* =========================================================
   STUDENT NOT FOUND
========================================================= */

if (!$student) {

    die(
        "Student not found or the student does not belong to your department."
    );
}

/* =========================================================
   CONVERT MONGODB DOCUMENT
========================================================= */

$student = json_decode(
    json_encode($student),
    true
);

/* =========================================================
   CURRENT STUDENT INFORMATION
========================================================= */

$currentStudentId = (string)(
    $student['student_id'] ?? ''
);

$firstName = (string)(
    $student['first_name'] ?? ''
);

$lastName = (string)(
    $student['last_name'] ?? ''
);

$emailAddress = (string)(
    $student['email_address'] ?? ''
);

$department = (string)(
    $student['department'] ?? ''
);

$error = '';

/* =========================================================
   UPDATE STUDENT
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /* =====================================================
       GET EDITABLE FIELDS
       
       ONLY:
       - Student ID
       - First Name
       - Last Name
       - Email Address
       - Department
    ===================================================== */

    $newStudentId = trim(
        (string)($_POST['student_id'] ?? '')
    );

    $newFirstName = trim(
        (string)($_POST['first_name'] ?? '')
    );

    $newLastName = trim(
        (string)($_POST['last_name'] ?? '')
    );

    $newEmailAddress = trim(
        (string)($_POST['email_address'] ?? '')
    );

    $newDepartment = trim(
        (string)($_POST['department'] ?? '')
    );

    /* =====================================================
       VALIDATION
    ===================================================== */

    if ($newStudentId === '') {

        $error =
            "Student ID is required.";

    } elseif ($newFirstName === '') {

        $error =
            "First name is required.";

    } elseif ($newLastName === '') {

        $error =
            "Last name is required.";

    } elseif ($newEmailAddress === '') {

        $error =
            "Email address is required.";

    } elseif (
        !filter_var(
            $newEmailAddress,
            FILTER_VALIDATE_EMAIL
        )
    ) {

        $error =
            "Please enter a valid email address.";

    } elseif ($newDepartment === '') {

        $error =
            "Department is required.";
    }

    /* =====================================================
       CHECK DUPLICATE STUDENT ID
    ===================================================== */

    if ($error === '') {

        try {

            /*
             * Check if another student already uses
             * the new Student ID.
             */

            if ($newStudentId !== $currentStudentId) {

                $existingStudent =
                    $studentsCollection->findOne([
                        'student_id' => $newStudentId
                    ]);

                if ($existingStudent) {

                    $error =
                        "The Student ID is already registered to another student.";
                }
            }

        } catch (Throwable $e) {

            error_log(
                "Student ID duplicate check error: " .
                $e->getMessage()
            );

            $error =
                "Unable to validate the Student ID.";
        }
    }

    /* =====================================================
       UPDATE DATABASE
    ===================================================== */

    if ($error === '') {

        try {

            /*
             * IMPORTANT:
             *
             * ONLY THESE FIELDS ARE UPDATED:
             *
             * student_id
             * first_name
             * last_name
             * email_address
             * department
             *
             * Academic Program
             * OJT Company
             * OJT Status
             * Documents
             * Tracking information
             *
             * ARE NOT TOUCHED.
             */

            $result =
                $studentsCollection->updateOne(

                    [
                        'student_id' =>
                            $currentStudentId,

                        'department' =>
                            $adviserDepartment
                    ],

                    [
                        '$set' => [

                            'student_id' =>
                                $newStudentId,

                            'first_name' =>
                                $newFirstName,

                            'last_name' =>
                                $newLastName,

                            'email_address' =>
                                $newEmailAddress,

                            'department' =>
                                $newDepartment
                        ]
                    ]
                );

            if (
                $result->getMatchedCount() > 0
            ) {

                /*
                 * Successfully updated.
                 */

                header(
                    "Location: adviserpage.php?updated=1"
                );

                exit();

            } else {

                $error =
                    "Student record could not be updated.";
            }

        } catch (Throwable $e) {

            error_log(
                "Adviser student update error: " .
                $e->getMessage()
            );

            $error =
                "Unable to update student information.";
        }
    }

    /* =====================================================
       KEEP FORM VALUES IF ERROR
    ===================================================== */

    $currentStudentId =
        $newStudentId;

    $firstName =
        $newFirstName;

    $lastName =
        $newLastName;

    $emailAddress =
        $newEmailAddress;

    $department =
        $newDepartment;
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

<title>Edit Student | OJTRACK</title>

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

    --white: #ffffff;

    --text-dark: #1f2937;
    --text-muted: #6b7280;

    --border: #e1e8e2;
}

body {

    min-height: 100vh;

    background:
        linear-gradient(
            135deg,
            #edf8ef,
            #f7fbf8,
            #eef7f0
        );

    color: var(--text-dark);
}


/* =========================================================
   SIDEBAR
========================================================= */

.sidebar {

    width: 260px;
    height: 100vh;

    position: fixed;

    left: 0;
    top: 0;

    padding: 20px;

    background:
        linear-gradient(
            180deg,
            #145214,
            #1f7a1f
        );

    color: white;

    box-shadow:
        5px 0 20px rgba(0,0,0,0.08);

    z-index: 1000;
}

.sidebar h2 {

    text-align: center;

    margin-bottom: 28px;

    font-size: 20px;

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

    font-size: 14px;

    font-weight: 700;

    transition: 0.25s;
}

.sidebar a:hover {

    background:
        rgba(255,255,255,0.12);

    transform:
        translateX(5px);
}

.sidebar a.active {

    background:
        rgba(255,255,255,0.12);

    border-left:
        3px solid #d9fdd9;
}


/* =========================================================
   MAIN
========================================================= */

.main {

    margin-left: 260px;

    min-height: 100vh;

    padding: 35px 40px;
}


/* =========================================================
   PAGE HEADER
========================================================= */

.page-header {

    margin-bottom: 25px;
}

.page-header h1 {

    color: var(--green-dark);

    font-size: 27px;

    font-weight: 800;

    margin-bottom: 5px;
}

.page-header p {

    color: var(--text-muted);

    font-size: 13px;
}


/* =========================================================
   FORM CARD
========================================================= */

.form-card {

    max-width: 900px;

    margin: 0 auto;

    background: white;

    border-radius: 20px;

    overflow: hidden;

    box-shadow:
        0 10px 30px
        rgba(20,82,20,0.08);

    border:
        1px solid
        rgba(20,82,20,0.06);
}


/* =========================================================
   FORM HEADER
========================================================= */

.form-header {

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f,
            #39b54a
        );

    color: white;

    padding: 25px 30px;
}

.form-header h2 {

    font-size: 21px;

    margin-bottom: 5px;
}

.form-header p {

    font-size: 13px;

    opacity: 0.9;
}


/* =========================================================
   FORM BODY
========================================================= */

.form-body {

    padding: 30px;
}


/* =========================================================
   ALERT
========================================================= */

.alert {

    padding: 13px 16px;

    border-radius: 10px;

    margin-bottom: 20px;

    font-size: 13px;

    font-weight: 600;

    display: flex;

    align-items: center;

    gap: 10px;
}

.alert-error {

    background: #fff0f0;

    color: #b42318;

    border:
        1px solid #ffd5d5;
}


/* =========================================================
   SECTION TITLE
========================================================= */

.section-title {

    margin-top: 5px;

    margin-bottom: 18px;

    padding-bottom: 10px;

    border-bottom:
        1px solid #edf1ed;

    color: var(--green-dark);

    font-size: 15px;

    font-weight: 800;
}

.section-title i {

    margin-right: 7px;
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

.form-group {

    display: flex;

    flex-direction: column;
}

.form-group.full {

    grid-column:
        1 / -1;
}

.form-group label {

    font-size: 12px;

    font-weight: 800;

    color: #374151;

    margin-bottom: 7px;
}

.form-group input,
.form-group select {

    width: 100%;

    padding: 12px 14px;

    border:
        1px solid var(--border);

    border-radius: 10px;

    outline: none;

    background: white;

    color: #1f2937;

    font-size: 13px;

    transition: 0.2s;
}

.form-group input:focus,
.form-group select:focus {

    border-color:
        var(--green-light);

    box-shadow:
        0 0 0 3px
        rgba(57,181,74,0.1);
}


/* =========================================================
   HELP TEXT
========================================================= */

.help-text {

    margin-top: 6px;

    color: var(--text-muted);

    font-size: 11px;
}


/* =========================================================
   BUTTONS
========================================================= */

.form-actions {

    display: flex;

    justify-content: flex-end;

    gap: 12px;

    margin-top: 30px;

    padding-top: 20px;

    border-top:
        1px solid #edf1ed;
}

.btn {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 8px;

    padding: 11px 20px;

    border-radius: 10px;

    text-decoration: none;

    border: none;

    cursor: pointer;

    font-size: 13px;

    font-weight: 700;

    transition: 0.2s;
}

.cancel-btn {

    background: #eef1ef;

    color: #4b5563;
}

.cancel-btn:hover {

    background: #e1e6e2;
}

.save-btn {

    color: white;

    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );

    box-shadow:
        0 7px 18px
        rgba(20,82,20,0.15);
}

.save-btn:hover {

    transform:
        translateY(-2px);

    box-shadow:
        0 10px 22px
        rgba(20,82,20,0.22);
}


/* =========================================================
   RESPONSIVE
========================================================= */

@media (max-width: 750px) {

    .sidebar {

        position: relative;

        width: 100%;

        height: auto;
    }

    .main {

        margin-left: 0;

        padding: 25px 18px;
    }

    .form-grid {

        grid-template-columns: 1fr;
    }

    .form-group.full {

        grid-column: auto;
    }

    .form-actions {

        flex-direction: column;
    }

    .btn {

        width: 100%;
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
        <?= clean($adviserDepartment) ?> ADVISER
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


    <a href="adviser_evaluation.php">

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


    <div class="page-header">

        <h1>
            Edit Student
        </h1>

        <p>
            Update the student's basic account information.
        </p>

    </div>


    <div class="form-card">


        <!-- =================================================
             FORM HEADER
        ================================================== -->

        <div class="form-header">

            <h2>

                <i class="fa-solid fa-user-pen"></i>

                Student Information

            </h2>

            <p>
                The adviser can edit the Student ID, Name,
                Email Address, and Department.
            </p>

        </div>


        <!-- =================================================
             FORM BODY
        ================================================== -->

        <div class="form-body">


            <!-- ERROR -->

            <?php if ($error !== ''): ?>

                <div class="alert alert-error">

                    <i
                        class="fa-solid fa-circle-exclamation"
                    ></i>

                    <?= clean($error) ?>

                </div>

            <?php endif; ?>


            <!-- =================================================
                 EDITABLE INFORMATION
            ================================================== -->

            <div class="section-title">

                <i class="fa-solid fa-pen-to-square"></i>

                Editable Student Information

            </div>


            <form
                method="POST"
                action="adviser_edit_student.php?student_id=<?= urlencode($currentStudentId) ?>"
            >


                <div class="form-grid">


                    <!-- =================================================
                         STUDENT ID
                    ================================================== -->

                    <div class="form-group">

                        <label for="student_id">

                            Student ID

                        </label>

                        <input
                            type="text"
                            id="student_id"
                            name="student_id"
                            value="<?= clean($currentStudentId) ?>"
                            maxlength="50"
                            required
                        >

                        <div class="help-text">

                            The student's official Student ID.

                        </div>

                    </div>


                    <!-- =================================================
                         EMAIL ADDRESS
                    ================================================== -->

                    <div class="form-group">

                        <label for="email_address">

                            Email Address

                        </label>

                        <input
                            type="email"
                            id="email_address"
                            name="email_address"
                            value="<?= clean($emailAddress) ?>"
                            maxlength="150"
                            required
                        >

                        <div class="help-text">

                            Make sure the email address is valid.

                        </div>

                    </div>


                    <!-- =================================================
                         FIRST NAME
                    ================================================== -->

                    <div class="form-group">

                        <label for="first_name">

                            First Name

                        </label>

                        <input
                            type="text"
                            id="first_name"
                            name="first_name"
                            value="<?= clean($firstName) ?>"
                            maxlength="100"
                            required
                        >

                    </div>


                    <!-- =================================================
                         LAST NAME
                    ================================================== -->

                    <div class="form-group">

                        <label for="last_name">

                            Last Name

                        </label>

                        <input
                            type="text"
                            id="last_name"
                            name="last_name"
                            value="<?= clean($lastName) ?>"
                            maxlength="100"
                            required
                        >

                    </div>


                    <!-- =================================================
                         DEPARTMENT
                    ================================================== -->

                    <div class="form-group full">

                        <label for="department">

                            Department

                        </label>

                        <select
                            id="department"
                            name="department"
                            required
                        >

                            <option
                                value=""
                                disabled
                            >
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
                                    value="<?= clean($dept) ?>"
                                    <?= $department === $dept
                                        ? 'selected'
                                        : '' ?>
                                >

                                    <?= clean($dept) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                        <div class="help-text">

                            Select the department assigned to the student.

                        </div>

                    </div>


                </div>


                <!-- =================================================
                     BUTTONS
                ================================================== -->

                <div class="form-actions">


                    <a
                        href="adviserpage.php"
                        class="btn cancel-btn"
                    >

                        <i
                            class="fa-solid fa-arrow-left"
                        ></i>

                        Cancel

                    </a>


                    <button
                        type="submit"
                        class="btn save-btn"
                    >

                        <i
                            class="fa-solid fa-floppy-disk"
                        ></i>

                        Save Changes

                    </button>


                </div>


            </form>


        </div>

    </div>

</div>


</body>

</html>