<?php


session_start();

$overlayMode = isset($_GET["overlay"]) && $_GET["overlay"] === "1";

require_once __DIR__ . "/db_connect.php";


/* ============================================================
   SUPERADMIN ACCESS
============================================================ */

if (!isset($_SESSION['superadmin'])) {
    header("Location: superadminlogin.php");
    exit();
}


/* ============================================================
   COLLECTION
============================================================ */

try {

    $companyColl = $conn->selectCollection("company");

} catch (Throwable $e) {

    die("Database connection error: " . htmlspecialchars($e->getMessage()));

}


/* ============================================================
   VARIABLES
============================================================ */

$success = "";
$error = "";

$companyName = "";
$department = "";
$address = "";
$latitude = "";
$longitude = "";
$contactPerson = "";
$contactNumber = "";
$email = "";
$description = "";


/* ============================================================
   ADD COMPANY
============================================================ */

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $companyName   = trim($_POST["company_name"] ?? $_POST["name"] ?? "");
    $department    = trim($_POST["department"] ?? "");
    $address       = trim($_POST["address"] ?? "");
    $latitude      = trim($_POST["latitude"] ?? "");
    $longitude     = trim($_POST["longitude"] ?? "");
    $contactPerson = trim($_POST["contact_person"] ?? $_POST["contact_name"] ?? "");
    $contactNumber = trim($_POST["contact_number"] ?? $_POST["contactNo"] ?? "");
    $email         = trim($_POST["email"] ?? "");
    $description   = trim($_POST["description"] ?? "");


    /* ========================================================
       VALIDATION
    ======================================================== */

    if ($companyName === "") {

        $error = "Company name is required.";

    } elseif ($department === "") {

        $error = "Please select a department.";

    } elseif ($address === "") {

        $error = "Company address is required.";

    } elseif ($latitude === "" || $longitude === "") {

        $error = "Company location coordinates are required.";

    } elseif (!is_numeric($latitude) || !is_numeric($longitude)) {

        $error = "Latitude and longitude must be valid numbers.";

    } elseif ((float)$latitude < -90 || (float)$latitude > 90) {

        $error = "Latitude must be between -90 and 90.";

    } elseif ((float)$longitude < -180 || (float)$longitude > 180) {

        $error = "Longitude must be between -180 and 180.";

    }


    /* ========================================================
       CHECK DUPLICATE COMPANY
    ======================================================== */

    if ($error === "") {

        try {

            $companyNamePattern = '^' . preg_quote($companyName, '/') . '$';
            $existingCompany = $companyColl->findOne([
                '$or' => [
                    ["company_name" => ['$regex' => $companyNamePattern, '$options' => 'i']],
                    ["name" => ['$regex' => $companyNamePattern, '$options' => 'i']]
                ]
            ]);

            if ($existingCompany) {

                $error = "This company already exists.";

            }

        } catch (Throwable $e) {

            $error = "Unable to check existing companies.";

            error_log(
                "OJTRACK add_company duplicate check: " .
                $e->getMessage()
            );

        }

    }


    /* ========================================================
       INSERT COMPANY
    ======================================================== */

    if ($error === "") {

        try {

            $companyDocument = [

                "name" => $companyName,

                "company_name" => $companyName,

                "department" => $department,

                "address" => $address,

                "company_latitude" => (float)$latitude,

                "company_longitude" => (float)$longitude,

                /*
                 * Keep these fallback fields because some
                 * existing OJTRACK pages may use latitude /
                 * longitude directly.
                 */
                "latitude" => (float)$latitude,

                "longitude" => (float)$longitude,

                "contact_person" => $contactPerson,

                "contact_number" => $contactNumber,

                "contact_name" => $contactPerson,

                "contactNo" => $contactNumber,

                "email" => $email,

                "description" => $description,

                "student_id" => null,

                "created_at" => new MongoDB\BSON\UTCDateTime()

            ];

            $insertResult = $companyColl->insertOne($companyDocument);
            if ($insertResult->getInsertedCount() !== 1) {
                throw new RuntimeException("Company record was not inserted.");
            }


            /* =================================================
               ACTIVITY LOG
            ================================================= */

            try {

                $createdBy =
                    $_SESSION["superadmin"] ?? "Superadmin";

                if (is_array($createdBy)) {

                    $createdBy =
                        $createdBy["username"]
                        ?? $createdBy["name"]
                        ?? $createdBy["full_name"]
                        ?? "Superadmin";

                }

                logAccountActivity(
                    "superadmin",
                    (string)$createdBy,
                    "Add",
                    "Created a new OJT company.",
                    $companyName,
                    [
                        "activity" => "Created a new OJT company.",
                        "details" => "Department: " . $department . " | Address: " . $address
                    ]
                );

            } catch (Throwable $logError) {

                error_log(
                    "OJTRACK company activity log error: " .
                    $logError->getMessage()
                );

            }


            /* =================================================
               SUCCESS
            ================================================= */

            $success =
                "Company successfully added to OJTRACK.";

            $companyName = "";
            $department = "";
            $address = "";
            $latitude = "";
            $longitude = "";
            $contactPerson = "";
            $contactNumber = "";
            $email = "";
            $description = "";


        } catch (Throwable $e) {

            $error =
                "Unable to save the company. Please try again.";

            error_log(
                "OJTRACK add_company insert error: " .
                $e->getMessage()
            );

        }

    }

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

    <title>Add Company | OJTRACK Superadmin</title>


    <!-- =====================================================
         FONT AWESOME
    ====================================================== -->

    <link
        rel="stylesheet"
        href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"
    >


    <!-- =====================================================
         FONT
    ====================================================== -->

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >


    <style>

        /* ====================================================
           GLOBAL
        ==================================================== */

        * {
            box-sizing: border-box;
        }

        html,
        body {
            margin: 0;
            padding: 0;
            min-height: 100%;
        }

        body {

            font-family:
                "Inter",
                Arial,
                sans-serif;

            background:
                #f3f7f3;

            color:
                #253025;
        }


        /* ====================================================
           MAIN CONTENT
        ==================================================== */

        .main-content {

            margin-left: 260px;

            min-height: 100vh;

            padding: 30px 34px 50px;

            transition:
                margin-left 0.25s ease;
        }


        /* ====================================================
           TOP HEADER
        ==================================================== */

        .page-header {

            display: flex;

            justify-content: space-between;

            align-items: center;

            gap: 20px;

            margin-bottom: 25px;
        }

        .page-title-area {

            display: flex;

            align-items: center;

            gap: 14px;
        }

        .page-icon {

            width: 52px;
            height: 52px;

            display: flex;

            align-items: center;

            justify-content: center;

            border-radius: 14px;

            background:
                linear-gradient(
                    135deg,
                    #145214,
                    #39b54a
                );

            color: #ffffff;

            font-size: 20px;

            box-shadow:
                0 8px 20px
                rgba(20,82,20,0.18);
        }

        .page-title h1 {

            margin: 0;

            font-size: 25px;

            font-weight: 800;

            color:
                #183018;
        }

        .page-title p {

            margin: 4px 0 0;

            color:
                #718071;

            font-size: 12px;
        }


        /* ====================================================
           BACK BUTTON
        ==================================================== */

        .back-btn {

            display: inline-flex;

            align-items: center;

            gap: 8px;

            padding: 10px 15px;

            border-radius: 10px;

            border: 1px solid #d7e3d7;

            background: #ffffff;

            color: #315331;

            text-decoration: none;

            font-size: 12px;

            font-weight: 700;

            transition:
                all 0.2s ease;
        }

        .back-btn:hover {

            border-color:
                #39b54a;

            color:
                #145214;

            transform:
                translateY(-1px);

            box-shadow:
                0 5px 15px
                rgba(20,82,20,0.08);
        }


        /* ====================================================
           ALERT
        ==================================================== */

        .alert {

            display: flex;

            align-items: flex-start;

            gap: 12px;

            padding: 14px 16px;

            margin-bottom: 20px;

            border-radius: 12px;

            font-size: 13px;

            animation:
                alertSlide 0.3s ease;
        }

        .alert i {

            margin-top: 1px;

            font-size: 16px;
        }

        .alert-success {

            background:
                #edf9ef;

            border:
                1px solid #bce5c2;

            color:
                #176624;
        }

        .alert-error {

            background:
                #fff1f1;

            border:
                1px solid #f0c4c4;

            color:
                #a52b2b;
        }

        @keyframes alertSlide {

            from {
                opacity: 0;
                transform:
                    translateY(-8px);
            }

            to {
                opacity: 1;
                transform:
                    translateY(0);
            }

        }


        /* ====================================================
           FORM LAYOUT
        ==================================================== */

        .form-layout {

            display: grid;

            grid-template-columns:
                minmax(0, 1.45fr)
                minmax(320px, 0.85fr);

            gap: 22px;

            align-items: start;
        }


        /* ====================================================
           CARD
        ==================================================== */

        .card {

            background:
                #ffffff;

            border:
                1px solid #e3ebe3;

            border-radius: 17px;

            box-shadow:
                0 8px 25px
                rgba(20,82,20,0.07);

            overflow: hidden;

            transition:
                transform 0.25s ease,
                box-shadow 0.25s ease;
        }

        .card:hover {

            box-shadow:
                0 12px 32px
                rgba(20,82,20,0.10);
        }

        .card-header {

            display: flex;

            align-items: center;

            gap: 12px;

            padding: 19px 21px;

            border-bottom:
                1px solid #edf1ed;
        }

        .card-header-icon {

            width: 37px;
            height: 37px;

            display: flex;

            align-items: center;

            justify-content: center;

            border-radius: 10px;

            background:
                #edf8ee;

            color:
                #1f7a1f;

            font-size: 14px;
        }

        .card-header h2 {

            margin: 0;

            font-size: 15px;

            font-weight: 800;

            color:
                #203520;
        }

        .card-header p {

            margin: 3px 0 0;

            font-size: 11px;

            color:
                #7b887b;
        }

        .card-body {

            padding: 22px;
        }


        /* ====================================================
           FORM
        ==================================================== */

        .form-grid {

            display: grid;

            grid-template-columns:
                repeat(2, minmax(0, 1fr));

            gap: 17px;
        }

        .form-group {

            display: flex;

            flex-direction: column;

            gap: 7px;
        }

        .form-group.full {

            grid-column:
                1 / -1;
        }

        .form-label {

            display: flex;

            align-items: center;

            justify-content: space-between;

            font-size: 12px;

            font-weight: 700;

            color:
                #354735;
        }

        .required {

            color:
                #d64242;
        }

        .input-wrap {

            position: relative;
        }

        .input-wrap > i {

            position: absolute;

            left: 13px;

            top: 50%;

            transform:
                translateY(-50%);

            color:
                #7c8a7c;

            font-size: 13px;

            pointer-events: none;

            transition:
                color 0.2s ease;
        }

        .form-control {

            width: 100%;

            min-height: 43px;

            padding:
                10px 13px 10px 38px;

            border:
                1px solid #d8e2d8;

            border-radius: 10px;

            background:
                #fbfdfb;

            outline: none;

            color:
                #273427;

            font-family:
                inherit;

            font-size: 12px;

            transition:
                border-color 0.2s ease,
                box-shadow 0.2s ease,
                background 0.2s ease;
        }

        textarea.form-control {

            min-height: 105px;

            resize:
                vertical;

            line-height:
                1.55;

        }

        select.form-control {

            cursor:
                pointer;

        }

        .form-control:focus {

            background:
                #ffffff;

            border-color:
                #39b54a;

            box-shadow:
                0 0 0 3px
                rgba(57,181,74,0.10);
        }

        .input-wrap:focus-within > i {

            color:
                #1f7a1f;
        }

        .form-help {

            font-size:
                10px;

            color:
                #899489;

            line-height:
                1.4;
        }


        /* ====================================================
           LOCATION CARD
        ==================================================== */

        .location-box {

            padding:
                16px;

            border:
                1px solid #dce9dc;

            background:
                linear-gradient(
                    145deg,
                    #f7fcf7,
                    #eef8ef
                );

            border-radius:
                13px;

            margin-bottom:
                17px;
        }

        .location-heading {

            display: flex;

            align-items: center;

            gap: 10px;

            margin-bottom:
                14px;
        }

        .location-heading-icon {

            width: 34px;
            height: 34px;

            display: flex;

            align-items: center;

            justify-content: center;

            border-radius: 9px;

            background:
                #dff3e1;

            color:
                #176b24;
        }

        .location-heading strong {

            display: block;

            font-size: 12px;

            color:
                #274527;
        }

        .location-heading span {

            display: block;

            margin-top: 2px;

            font-size: 10px;

            color:
                #7c897c;
        }


        /* ====================================================
           COORDINATE GRID
        ==================================================== */

        .coordinate-grid {

            display: grid;

            grid-template-columns:
                1fr 1fr;

            gap: 12px;
        }


        /* ====================================================
           MAP PREVIEW
        ==================================================== */

        .map-preview {

            position: relative;

            min-height: 185px;

            border-radius: 14px;

            overflow: hidden;

            background:
                linear-gradient(
                    135deg,
                    #dfeee0,
                    #f5f8f5
                );

            border:
                1px solid #dce6dc;

            margin-bottom:
                14px;
        }

        .map-grid {

            position: absolute;

            inset: 0;

            opacity: 0.45;

            background-image:
                linear-gradient(
                    rgba(20,82,20,0.08) 1px,
                    transparent 1px
                ),
                linear-gradient(
                    90deg,
                    rgba(20,82,20,0.08) 1px,
                    transparent 1px
                );

            background-size:
                30px 30px;
        }

        .map-center {

            position: absolute;

            left: 50%;

            top: 50%;

            transform:
                translate(-50%, -50%);
        }

        .map-pulse {

            position: absolute;

            left: 50%;

            top: 50%;

            width: 75px;

            height: 75px;

            transform:
                translate(-50%, -50%);

            border-radius: 50%;

            background:
                rgba(57,181,74,0.14);

            animation:
                pulseLocation 2s infinite;
        }

        .map-pin {

            position: relative;

            width: 42px;

            height: 42px;

            display: flex;

            align-items: center;

            justify-content: center;

            border-radius: 50% 50% 50% 0;

            transform:
                rotate(-45deg);

            background:
                linear-gradient(
                    135deg,
                    #145214,
                    #39b54a
                );

            color:
                #ffffff;

            box-shadow:
                0 8px 20px
                rgba(20,82,20,0.25);
        }

        .map-pin i {

            transform:
                rotate(45deg);
        }

        @keyframes pulseLocation {

            0% {
                transform:
                    translate(-50%, -50%)
                    scale(0.7);

                opacity:
                    0.75;
            }

            70% {
                transform:
                    translate(-50%, -50%)
                    scale(1.25);

                opacity:
                    0;
            }

            100% {
                transform:
                    translate(-50%, -50%)
                    scale(1.25);

                opacity:
                    0;
            }

        }

        .map-message {

            position: absolute;

            left: 15px;

            right: 15px;

            bottom: 13px;

            padding: 8px 10px;

            border-radius: 8px;

            background:
                rgba(255,255,255,0.90);

            backdrop-filter:
                blur(5px);

            text-align:
                center;

            font-size:
                10px;

            color:
                #657265;
        }


        /* ====================================================
           LOCATION BUTTON
        ==================================================== */

        .location-button {

            width: 100%;

            min-height: 42px;

            border: 0;

            border-radius: 10px;

            background:
                #edf7ee;

            color:
                #196a25;

            font-family:
                inherit;

            font-size:
                12px;

            font-weight:
                700;

            cursor:
                pointer;

            transition:
                all 0.2s ease;
        }

        .location-button:hover {

            background:
                #dff1e1;

            transform:
                translateY(-1px);
        }

        .location-button i {

            margin-right:
                7px;
        }


        /* ====================================================
           SIDE INFO
        ==================================================== */

        .info-list {

            display:
                flex;

            flex-direction:
                column;

            gap:
                10px;
        }

        .info-item {

            display:
                flex;

            align-items:
                flex-start;

            gap:
                10px;

            padding:
                11px;

            border:
                1px solid #edf1ed;

            border-radius:
                10px;

            background:
                #fbfdfb;
        }

        .info-item i {

            width:
                28px;

            height:
                28px;

            display:
                flex;

            align-items:
                center;

            justify-content:
                center;

            border-radius:
                8px;

            background:
                #edf7ee;

            color:
                #247b2b;

            font-size:
                11px;

            flex-shrink:
                0;
        }

        .info-item strong {

            display:
                block;

            font-size:
                11px;

            color:
                #344334;
        }

        .info-item span {

            display:
                block;

            margin-top:
                3px;

            font-size:
                10px;

            line-height:
                1.4;

            color:
                #7b867b;
        }


        /* ====================================================
           FORM ACTIONS
        ==================================================== */

        .form-actions {

            display:
                flex;

            justify-content:
                flex-end;

            align-items:
                center;

            gap:
                10px;

            margin-top:
                21px;

            padding-top:
                18px;

            border-top:
                1px solid #edf1ed;
        }

        .btn {

            min-height:
                42px;

            padding:
                0 18px;

            display:
                inline-flex;

            align-items:
                center;

            justify-content:
                center;

            gap:
                8px;

            border-radius:
                10px;

            font-family:
                inherit;

            font-size:
                12px;

            font-weight:
                700;

            text-decoration:
                none;

            cursor:
                pointer;

            transition:
                all 0.2s ease;
        }

        .btn-cancel {

            background:
                #f4f6f4;

            border:
                1px solid #dce2dc;

            color:
                #657065;
        }

        .btn-cancel:hover {

            background:
                #eaf0ea;

            color:
                #3d4c3d;
        }

        .btn-primary {

            border:
                0;

            color:
                #ffffff;

            background:
                linear-gradient(
                    135deg,
                    #145214,
                    #2b922f
                );

            box-shadow:
                0 7px 16px
                rgba(20,82,20,0.20);
        }

        .btn-primary:hover {

            transform:
                translateY(-2px);

            box-shadow:
                0 10px 22px
                rgba(20,82,20,0.26);
        }

        .btn-primary:active {

            transform:
                translateY(0);
        }


        /* ====================================================
           LOADING
        ==================================================== */

        .btn-primary.loading {

            pointer-events:
                none;

            opacity:
                0.8;
        }

        .spinner {

            width:
                13px;

            height:
                13px;

            border:
                2px solid
                rgba(255,255,255,0.4);

            border-top-color:
                #ffffff;

            border-radius:
                50%;

            animation:
                spin 0.7s linear infinite;
        }

        @keyframes spin {

            to {
                transform:
                    rotate(360deg);
            }

        }


        /* ====================================================
           RESPONSIVE
        ==================================================== */

        @media (max-width: 1100px) {

            .main-content {

                margin-left:
                    240px;

                padding:
                    25px;
            }

            .form-layout {

                grid-template-columns:
                    1fr;
            }

        }


        @media (max-width: 750px) {

            .main-content {

                margin-left:
                    0;

                padding:
                    20px 15px 35px;
            }

            .page-header {

                align-items:
                    flex-start;

                flex-direction:
                    column;
            }

            .page-title h1 {

                font-size:
                    21px;
            }

            .form-grid {

                grid-template-columns:
                    1fr;
            }

            .form-group.full {

                grid-column:
                    auto;
            }

            .coordinate-grid {

                grid-template-columns:
                    1fr;
            }

            .form-actions {

                flex-direction:
                    column-reverse;

                align-items:
                    stretch;
            }

            .btn {

                width:
                    100%;
            }

        }

    
        /* ====================================================
           OVERLAY MODE
        ==================================================== */
        body.overlay-mode {
            min-height: 100vh;
            background: #f3f7f3;
        }

        body.overlay-mode .main-content {
            margin-left: 0;
            min-height: 100vh;
            padding: 24px;
        }

        body.overlay-mode #superadmin-sidebar {
            display: none !important;
        }

        body.overlay-mode .page-header {
            margin-bottom: 18px;
        }

        body.overlay-mode .back-btn {
            display: none;
        }

        /* ====================================================
           ICON ENHANCEMENT
        ==================================================== */
        .page-icon {
            position: relative;
        }

        .plus-badge {
            position: absolute;
            right: -6px;
            bottom: -6px;
            width: 22px;
            height: 22px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            background: #39b54a;
            color: #ffffff;
            border: 3px solid #f3f7f3;
            font-size: 9px;
            box-shadow: 0 4px 10px rgba(20,82,20,0.20);
        }

        .plus-badge i {
            margin: 0;
        }

        .page-icon > i {
            line-height: 1;
        }

        @media (max-width: 750px) {
            body.overlay-mode .main-content {
                padding: 16px;
            }
        }

    </style>

</head>


<body class="<?= $overlayMode ? "overlay-mode" : "" ?>">


<?php
/*
|--------------------------------------------------------------------------
| SUPERADMIN SIDEBAR
|--------------------------------------------------------------------------
| Keep your existing sidebar.
|--------------------------------------------------------------------------
*/

include __DIR__ . "/superadmin_sidebar.php";
?>


<!-- ============================================================
     MAIN CONTENT
============================================================ -->

<main class="main-content">


    <!-- ========================================================
         HEADER
    ========================================================= -->

    <div class="page-header">

        <div class="page-title-area">

            <div class="page-icon">
                <i class="fa-solid fa-building"></i>
                <span class="plus-badge"><i class="fa-solid fa-plus"></i></span>
            </div>

            <div class="page-title">

                <h1>Add OJT Company</h1>

                <p>
                    Register a new company for student internship deployment.
                </p>

            </div>

        </div>


        <a
            href="manage_companies.php"
            class="back-btn"
        >
            <i class="fas fa-arrow-left"></i>
            Back to Companies
        </a>

    </div>


    <!-- ========================================================
         ALERTS
    ========================================================= -->

    <?php if ($success !== ""): ?>

        <div class="alert alert-success">

            <i class="fas fa-circle-check"></i>

            <div>
                <?= htmlspecialchars($success) ?>
            </div>

        </div>

    <?php endif; ?>


    <?php if ($error !== ""): ?>

        <div class="alert alert-error">

            <i class="fas fa-circle-exclamation"></i>

            <div>
                <?= htmlspecialchars($error) ?>
            </div>

        </div>

    <?php endif; ?>


    <!-- ========================================================
         FORM LAYOUT
    ========================================================= -->

    <form
        method="POST"
        id="companyForm"
        autocomplete="off"
    >

        <div class="form-layout">


            <!-- ==================================================
                 LEFT
            ================================================== -->

            <section class="card">

                <div class="card-header">

                    <div class="card-header-icon">
                        <i class="fas fa-building"></i>
                    </div>

                    <div>

                        <h2>Company Information</h2>

                        <p>
                            Enter the basic information of the OJT company.
                        </p>

                    </div>

                </div>


                <div class="card-body">

                    <div class="form-grid">


                        <!-- COMPANY NAME -->

                        <div class="form-group full">

                            <label class="form-label">

                                <span>
                                    Company Name
                                    <span class="required">*</span>
                                </span>

                            </label>

                            <div class="input-wrap">

                                <i class="fas fa-building"></i>

                                <input
                                    type="text"
                                    name="company_name"
                                    class="form-control"
                                    placeholder="Enter company or organization name"
                                    value="<?= htmlspecialchars($companyName) ?>"
                                    required
                                >

                            </div>

                        </div>


                        <!-- DEPARTMENT -->

                        <div class="form-group">

                            <label class="form-label">

                                <span>
                                    Department
                                    <span class="required">*</span>
                                </span>

                            </label>

                            <div class="input-wrap">

                                <i class="fas fa-graduation-cap"></i>

                                <select
                                    name="department"
                                    class="form-control"
                                    required
                                >

                                    <option value="">
                                        Select department
                                    </option>

                                    <?php

                                    $departments = [
                                        "COA",
                                        "CCSE",
                                        "CCST",
                                        "CAS",
                                        "CTED",
                                        "HM",
                                        "BA"
                                    ];

                                    foreach ($departments as $dep):

                                    ?>

                                        <option
                                            value="<?= htmlspecialchars($dep) ?>"
                                            <?= $department === $dep ? "selected" : "" ?>
                                        >
                                            <?= htmlspecialchars($dep) ?>
                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            </div>

                        </div>


                        <!-- CONTACT PERSON -->

                        <div class="form-group">

                            <label class="form-label">

                                <span>
                                    Contact Person
                                </span>

                            </label>

                            <div class="input-wrap">

                                <i class="fas fa-user"></i>

                                <input
                                    type="text"
                                    name="contact_person"
                                    class="form-control"
                                    placeholder="Contact person"
                                    value="<?= htmlspecialchars($contactPerson) ?>"
                                >

                            </div>

                        </div>


                        <!-- CONTACT NUMBER -->

                        <div class="form-group">

                            <label class="form-label">

                                <span>
                                    Contact Number
                                </span>

                            </label>

                            <div class="input-wrap">

                                <i class="fas fa-phone"></i>

                                <input
                                    type="text"
                                    name="contact_number"
                                    class="form-control"
                                    placeholder="09XXXXXXXXX"
                                    value="<?= htmlspecialchars($contactNumber) ?>"
                                >

                            </div>

                        </div>


                        <!-- EMAIL -->

                        <div class="form-group">

                            <label class="form-label">

                                <span>
                                    Email Address
                                </span>

                            </label>

                            <div class="input-wrap">

                                <i class="fas fa-envelope"></i>

                                <input
                                    type="email"
                                    name="email"
                                    class="form-control"
                                    placeholder="company@example.com"
                                    value="<?= htmlspecialchars($email) ?>"
                                >

                            </div>

                        </div>


                        <!-- ADDRESS -->

                        <div class="form-group full">

                            <label class="form-label">

                                <span>
                                    Company Address
                                    <span class="required">*</span>
                                </span>

                            </label>

                            <div class="input-wrap">

                                <i class="fas fa-location-dot"></i>

                                <input
                                    type="text"
                                    name="address"
                                    id="address"
                                    class="form-control"
                                    placeholder="Complete company address"
                                    value="<?= htmlspecialchars($address) ?>"
                                    required
                                >

                            </div>

                        </div>


                        <!-- LOCATION -->

                        <div class="form-group full">

                            <div class="location-box">

                                <div class="location-heading">

                                    <div class="location-heading-icon">
                                        <i class="fas fa-map-location-dot"></i>
                                    </div>

                                    <div>

                                        <strong>
                                            Company Location
                                        </strong>

                                        <span>
                                            Coordinates are used for OJTRACK geofencing and student monitoring.
                                        </span>

                                    </div>

                                </div>


                                <div class="coordinate-grid">


                                    <!-- LATITUDE -->

                                    <div class="form-group">

                                        <label class="form-label">

                                            <span>
                                                Latitude
                                                <span class="required">*</span>
                                            </span>

                                        </label>

                                        <div class="input-wrap">

                                            <i class="fas fa-arrows-up-down"></i>

                                            <input
                                                type="number"
                                                name="latitude"
                                                id="latitude"
                                                class="form-control"
                                                step="any"
                                                min="-90"
                                                max="90"
                                                placeholder="e.g. 14.5995"
                                                value="<?= htmlspecialchars($latitude) ?>"
                                                required
                                            >

                                        </div>

                                    </div>


                                    <!-- LONGITUDE -->

                                    <div class="form-group">

                                        <label class="form-label">

                                            <span>
                                                Longitude
                                                <span class="required">*</span>
                                            </span>

                                        </label>

                                        <div class="input-wrap">

                                            <i class="fas fa-arrows-left-right"></i>

                                            <input
                                                type="number"
                                                name="longitude"
                                                id="longitude"
                                                class="form-control"
                                                step="any"
                                                min="-180"
                                                max="180"
                                                placeholder="e.g. 120.9842"
                                                value="<?= htmlspecialchars($longitude) ?>"
                                                required
                                            >

                                        </div>

                                    </div>

                                </div>

                            </div>

                        </div>


                        <!-- DESCRIPTION -->

                        <div class="form-group full">

                            <label class="form-label">

                                <span>
                                    Description
                                </span>

                            </label>

                            <div class="input-wrap">

                                <i
                                    class="fas fa-align-left"
                                    style="top:18px;transform:none;"
                                ></i>

                                <textarea
                                    name="description"
                                    class="form-control"
                                    placeholder="Optional company description, internship information, or notes..."
                                ><?= htmlspecialchars($description) ?></textarea>

                            </div>

                        </div>

                    </div>


                    <!-- FORM ACTIONS -->

                    <div class="form-actions">

                        <?php if ($overlayMode): ?>
                        <a
                            href="#"
                            class="btn btn-cancel"
                            onclick="closeParentOverlay(); return false;"
                        >
                    <?php else: ?>
                        <a
                            href="manage_companies.php"
                            class="btn btn-cancel"
                        >
                    <?php endif; ?>
                            <i class="fas fa-xmark"></i>
                            Cancel
                        </a>

                        <button
                            type="submit"
                            class="btn btn-primary"
                            id="submitButton"
                        >

                            <i class="fa-solid fa-building"></i><span class="button-plus">+</span>

                            <span id="submitText">
                                Add Company
                            </span>

                        </button>

                    </div>

                </div>

            </section>


            <!-- ==================================================
                 RIGHT
            ================================================== -->

            <aside>


                <!-- LOCATION PREVIEW -->

                <div class="card" style="margin-bottom:22px;">

                    <div class="card-header">

                        <div class="card-header-icon">

                            <i class="fas fa-map"></i>

                        </div>

                        <div>

                            <h2>Location Preview</h2>

                            <p>
                                Company geolocation
                            </p>

                        </div>

                    </div>


                    <div class="card-body">

                        <div class="map-preview">

                            <div class="map-grid"></div>

                            <div class="map-center">

                                <div class="map-pulse"></div>

                                <div class="map-pin">

                                    <i class="fas fa-location-dot"></i>

                                </div>

                            </div>

                            <div class="map-message">

                                <i class="fas fa-location-crosshairs"></i>

                                Enter latitude and longitude
                            </div>

                        </div>


                        <button
                            type="button"
                            class="location-button"
                            id="useLocation"
                        >

                            <i class="fas fa-crosshairs"></i>

                            Use My Current Location

                        </button>

                    </div>

                </div>


                <!-- INFORMATION -->

                <div class="card">

                    <div class="card-header">

                        <div class="card-header-icon">

                            <i class="fas fa-circle-info"></i>

                        </div>

                        <div>

                            <h2>OJTRACK Information</h2>

                            <p>
                                Important company settings
                            </p>

                        </div>

                    </div>


                    <div class="card-body">

                        <div class="info-list">


                            <div class="info-item">

                                <i class="fas fa-location-dot"></i>

                                <div>

                                    <strong>
                                        Geolocation
                                    </strong>

                                    <span>
                                        The company coordinates will be used to determine whether deployed students are within the assigned OJT location.
                                    </span>

                                </div>

                            </div>


                            <div class="info-item">

                                <i class="fas fa-user-group"></i>

                                <div>

                                    <strong>
                                        Student Assignment
                                    </strong>

                                    <span>
                                        Students can later be associated with this company through the deployment process.
                                    </span>

                                </div>

                            </div>


                            <div class="info-item">

                                <i class="fas fa-shield-halved"></i>

                                <div>

                                    <strong>
                                        Secure Records
                                    </strong>

                                    <span>
                                        Company information is stored securely in the OJTRACK MongoDB database.
                                    </span>

                                </div>

                            </div>


                            <div class="info-item">

                                <i class="fas fa-clock"></i>

                                <div>

                                    <strong>
                                        OJT Monitoring
                                    </strong>

                                    <span>
                                        The saved location can be used by the OJT monitoring module during authorized monitoring hours.
                                    </span>

                                </div>

                            </div>


                        </div>

                    </div>

                </div>

            </aside>

        </div>

    </form>

</main>


<script>

/* ============================================================
   OJTRACK ADD COMPANY JAVASCRIPT
============================================================ */

document.addEventListener(
    "DOMContentLoaded",
    function () {


        /* ====================================================
           ELEMENTS
        ==================================================== */

        const form =
            document.getElementById("companyForm");

        const submitButton =
            document.getElementById("submitButton");

        const submitText =
            document.getElementById("submitText");

        const latitude =
            document.getElementById("latitude");

        const longitude =
            document.getElementById("longitude");

        const useLocation =
            document.getElementById("useLocation");


        /* ====================================================
           FORM SUBMIT
        ==================================================== */

        if (form) {

            form.addEventListener(
                "submit",
                function () {

                    if (!submitButton) {
                        return;
                    }

                    submitButton.classList.add(
                        "loading"
                    );

                    submitText.textContent =
                        "Saving...";

                    submitButton.innerHTML = `
                        <span class="spinner"></span>
                        <span>Saving...</span>
                    `;

                }
            );

        }


        /* ====================================================
           CURRENT LOCATION
        ==================================================== */

        if (useLocation) {

            useLocation.addEventListener(
                "click",
                function () {

                    if (!navigator.geolocation) {

                        alert(
                            "Geolocation is not supported by this browser."
                        );

                        return;
                    }


                    const original =
                        useLocation.innerHTML;

                    useLocation.innerHTML = `
                        <i class="fas fa-spinner fa-spin"></i>
                        Getting location...
                    `;

                    useLocation.disabled = true;


                    navigator.geolocation.getCurrentPosition(

                        function (position) {

                            const lat =
                                position.coords.latitude;

                            const lng =
                                position.coords.longitude;


                            if (latitude) {

                                latitude.value =
                                    lat.toFixed(7);

                            }


                            if (longitude) {

                                longitude.value =
                                    lng.toFixed(7);

                            }


                            useLocation.innerHTML = `
                                <i class="fas fa-check"></i>
                                Location Added
                            `;


                            setTimeout(
                                function () {

                                    useLocation.innerHTML =
                                        original;

                                    useLocation.disabled =
                                        false;

                                },
                                1800
                            );

                        },

                        function (error) {

                            let message =
                                "Unable to get your location.";

                            if (error.code === 1) {

                                message =
                                    "Location permission was denied.";

                            } else if (error.code === 2) {

                                message =
                                    "Your location could not be determined.";

                            } else if (error.code === 3) {

                                message =
                                    "Location request timed out.";

                            }


                            alert(message);


                            useLocation.innerHTML =
                                original;

                            useLocation.disabled =
                                false;

                        },

                        {
                            enableHighAccuracy: true,

                            timeout: 10000,

                            maximumAge: 0
                        }

                    );

                }
            );

        }


        /* ====================================================
           COORDINATE VALIDATION
        ==================================================== */

        if (latitude) {

            latitude.addEventListener(
                "input",
                function () {

                    let value =
                        parseFloat(this.value);

                    if (
                        !isNaN(value) &&
                        (
                            value < -90 ||
                            value > 90
                        )
                    ) {

                        this.setCustomValidity(
                            "Latitude must be between -90 and 90."
                        );

                    } else {

                        this.setCustomValidity("");

                    }

                }
            );

        }


        if (longitude) {

            longitude.addEventListener(
                "input",
                function () {

                    let value =
                        parseFloat(this.value);

                    if (
                        !isNaN(value) &&
                        (
                            value < -180 ||
                            value > 180
                        )
                    ) {

                        this.setCustomValidity(
                            "Longitude must be between -180 and 180."
                        );

                    } else {

                        this.setCustomValidity("");

                    }

                }
            );

        }


        /* ====================================================
           AUTO CAPITALIZE COMPANY NAME
        ==================================================== */

        const companyName =
            document.querySelector(
                'input[name="company_name"]'
            );

        if (companyName) {

            companyName.addEventListener(
                "blur",
                function () {

                    this.value =
                        this.value.trim();

                }
            );

        }


    }
);

</script>



<?php if ($overlayMode && $success !== ""): ?>
<script>
document.addEventListener("DOMContentLoaded", function () {
    setTimeout(function () {
        try {
            if (window.parent && window.parent !== window) {
                if (typeof window.parent.closeAddCompanyOverlay === "function") {
                    window.parent.closeAddCompanyOverlay();
                }
                window.parent.location.href = window.parent.location.pathname;
            }
        } catch (e) {
            window.location.href = "manage_companies.php";
        }
    }, 900);
});
</script>
<?php endif; ?>

<?php if ($overlayMode): ?>
<script>
document.addEventListener("keydown", function (event) {
    if (
        event.key === "Escape" &&
        window.parent !== window &&
        typeof window.parent.closeAddCompanyOverlay === "function"
    ) {
        window.parent.closeAddCompanyOverlay();
    }
});
</script>
<?php endif; ?>

</body>

</html>
