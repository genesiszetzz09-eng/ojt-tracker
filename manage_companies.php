<?php

session_start();

include "db_connect.php";


/* =========================================================
   CHECK SUPERADMIN SESSION
========================================================= */

if (!isset($_SESSION['superadmin'])) {

    header("Location: superadminlogin.php");

    exit();

}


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
   AVAILABLE DEPARTMENTS
========================================================= */

$departments = [
    'COA',
    'CCSE',
    'CCST',
    'CAS',
    'CTED',
    'HM',
    'BA'
];


/* =========================================================
   GET FILTER VALUES
========================================================= */

$search = isset($_GET['search'])
    ? trim((string)$_GET['search'])
    : '';

$selectedDepartment = isset($_GET['department'])
    ? strtoupper(trim((string)$_GET['department']))
    : 'ALL';


/* =========================================================
   VALIDATE DEPARTMENT
========================================================= */

if (
    $selectedDepartment !== 'ALL' &&
    !in_array(
        $selectedDepartment,
        $departments,
        true
    )
) {

    $selectedDepartment = 'ALL';

}


/* =========================================================
   DELETE COMPANY
========================================================= */

if (
    isset($_GET['delete']) &&
    trim((string)$_GET['delete']) !== ''
) {

    $deleteValue =
        trim((string)$_GET['delete']);


    try {

        $companyColl =
            $conn->selectCollection(
                'company'
            );


        $companyColl->deleteOne([
            '$or' => [
                ['company_name' => $deleteValue],
                ['name' => $deleteValue]
            ]
        ]);


        echo "
        <script>
            alert('Company deleted successfully.');
            window.location.href =
                'manage_companies.php';
        </script>
        ";

        exit();


    } catch (Throwable $e) {

        error_log(
            'manage_companies.php delete error: ' .
            $e->getMessage()
        );


        echo "
        <script>
            alert('Failed to delete company.');
            window.location.href =
                'manage_companies.php';
        </script>
        ";

        exit();

    }

}


/* =========================================================
   VARIABLES
========================================================= */

$companiesList = [];


/* =========================================================
   LOAD COMPANY DATA
========================================================= */

try {

    $companyColl =
        $conn->selectCollection(
            'company'
        );


    $studentsColl =
        $conn->selectCollection(
            'students'
        );


    /* =====================================================
       BASE FILTER
    ===================================================== */

    $filter = [];


    /* =====================================================
       DEPARTMENT FILTER
    ===================================================== */

    if (
        $selectedDepartment !== 'ALL'
    ) {

        $filter['department'] =
            $selectedDepartment;

    }


    /* =====================================================
       SEARCH FILTER
    ===================================================== */

    if ($search !== '') {

        $searchRegex =
            new MongoDB\BSON\Regex(
                preg_quote(
                    $search,
                    '/'
                ),
                'i'
            );


        $searchCondition = [

            '$or' => [

                [
                    'company_name' =>
                        $searchRegex
                ],

                [
                    'name' =>
                        $searchRegex
                ],

                [
                    'department' =>
                        $searchRegex
                ]

            ]

        ];


        if (!empty($filter)) {

            $filter = [

                '$and' => [

                    $filter,

                    $searchCondition

                ]

            ];

        } else {

            $filter =
                $searchCondition;

        }

    }


    /* =====================================================
       GET COMPANIES
    ===================================================== */

    $companiesCursor = $companyColl->find(
        $filter,
        ['sort' => ['_id' => -1]]
    );
    $companiesList = iterator_to_array($companiesCursor);

    /* =====================================================
       GET STUDENTS FOR EACH COMPANY
    ===================================================== */

    foreach (
        $companiesList as &$company
    ) {

        $companyName = trim((string)(
            $company['name']
            ?? $company['company_name']
            ?? ''
        ));


        $company['assigned_students'] = [];


        if ($companyName !== '') {

            $studentsCursor =
                $studentsColl->find(
                    [
                        'company_name' =>
                            $companyName
                    ],
                    [
                        'sort' => [
                            '_id' => -1
                        ]
                    ]
                );


            $assignedStudents =
                iterator_to_array(
                    $studentsCursor
                );


            foreach (
                $assignedStudents
                as $student
            ) {

                /* =====================================
                   STUDENT ID
                ====================================== */

                $studentId = trim((string)(
                    $student['student_number']
                    ?? $student['student_id']
                    ?? $student['studentID']
                    ?? $student['studentId']
                    ?? $student['id_number']
                    ?? $student['school_id']
                    ?? $student['id']
                    ?? ''
                ));


                /* =====================================
                   STUDENT NAME
                ====================================== */

                $studentName = '';


                if (
                    isset(
                        $student['full_name']
                    )
                ) {

                    $studentName =
                        trim(
                            (string)
                            $student['full_name']
                        );

                } elseif (
                    isset(
                        $student['name']
                    )
                ) {

                    $studentName =
                        trim(
                            (string)
                            $student['name']
                        );

                } else {

                    $firstName =
                        isset(
                            $student['first_name']
                        )
                            ? trim(
                                (string)
                                $student['first_name']
                            )
                            : '';

                    $middleName =
                        isset(
                            $student['middle_name']
                        )
                            ? trim(
                                (string)
                                $student['middle_name']
                            )
                            : '';

                    $lastName =
                        isset(
                            $student['last_name']
                        )
                            ? trim(
                                (string)
                                $student['last_name']
                            )
                            : '';


                    $studentName =
                        trim(
                            $firstName .
                            ' ' .
                            $middleName .
                            ' ' .
                            $lastName
                        );

                }


                if (
                    $studentName === ''
                ) {

                    $studentName =
                        'Unnamed Student';

                }


                /* =====================================
                   STUDENT DEPARTMENT
                ====================================== */

                $studentDepartment =
                    isset(
                        $student['department']
                    )
                        ? (string)
                            $student['department']
                        : '';

                $studentProgram = trim((string)(
                    $student['program']
                    ?? $student['academic_program']
                    ?? $student['course']
                    ?? ''
                ));
                $studentSection = trim((string)($student['section'] ?? ''));

                $company[
                    'assigned_students'
                ][] = [

                    'student_id' =>
                        $studentId,

                    'name' =>
                        $studentName,

                    'department' =>
                        $studentDepartment,

                    'program' =>
                        $studentProgram,

                    'section' =>
                        $studentSection,

                    'status' =>
                        strtolower(trim((string)($student['ojt_status'] ?? ''))) === 'deployed'
                            ? 'Deployed'
                            : 'Not Deployed'

                ];

            }

        }

    }

    unset($company);

    $companyIndexes = [];
    foreach ($companiesList as $index => $company) {
        $companyName = trim((string)($company['name'] ?? $company['company_name'] ?? ''));
        if ($companyName === '') {
            continue;
        }

        $companyKey = function_exists('mb_strtolower')
            ? mb_strtolower($companyName, 'UTF-8')
            : strtolower($companyName);
        $companyIndexes[$companyKey] = $index;
    }

    $deploymentsColl = $conn->selectCollection('deployments');
    $deploymentsCursor = $deploymentsColl->find([
        'status' => new MongoDB\BSON\Regex(
            '^\\s*(pending|approved|deployed)\\s*$',
            'i'
        )
    ], [
        'sort' => ['_id' => -1]
    ]);

    $deploymentStudents = [];
    foreach ($deploymentsCursor as $deployment) {
        $deploymentCompanyName = trim((string)(
            $deployment['company_name']
            ?? $deployment['ojt_company']
            ?? $deployment['ojt_company_name']
            ?? $deployment['company']
            ?? ''
        ));

        $deploymentStudentId = '';
        foreach ([
            'student_number',
            'student_id',
            'studentId',
            'studentID',
            'id_number',
            'school_id'
        ] as $studentIdField) {
            if (isset($deployment[$studentIdField])) {
                $deploymentStudentId = trim((string)$deployment[$studentIdField]);
                if ($deploymentStudentId !== '') {
                    break;
                }
            }
        }

        if ($deploymentCompanyName === '' || $deploymentStudentId === '') {
            continue;
        }

        $companyKey = function_exists('mb_strtolower')
            ? mb_strtolower($deploymentCompanyName, 'UTF-8')
            : strtolower($deploymentCompanyName);
        if (!isset($companyIndexes[$companyKey])) {
            continue;
        }

        $studentKey = strtolower($deploymentStudentId);
        if (!isset($deploymentStudents[$companyKey][$studentKey])) {
            $deploymentStudents[$companyKey][$studentKey] = [
                'student_id' => $deploymentStudentId,
                'deployment' => $deployment,
                'status' => strtolower(trim((string)($deployment['status'] ?? ''))) === 'deployed'
                    ? 'Deployed'
                    : 'Not Deployed'
            ];
        }
    }

    foreach ($deploymentStudents as $companyKey => $studentsForCompany) {
        $companyIndex = $companyIndexes[$companyKey];
        $assignedStudents = $companiesList[$companyIndex]['assigned_students'] ?? [];
        $assignedIds = [];
        foreach ($assignedStudents as $assignedStudent) {
            $assignedId = trim((string)($assignedStudent['student_id'] ?? ''));
            if ($assignedId !== '') {
                $assignedIds[strtolower($assignedId)] = true;
            }
        }

        foreach ($studentsForCompany as $studentKey => $assignment) {
            if (isset($assignedIds[$studentKey])) {
                foreach ($assignedStudents as &$assignedStudent) {
                    if (strtolower(trim((string)($assignedStudent['student_id'] ?? ''))) === $studentKey) {
                        $assignedStudent['status'] = $assignment['status'];
                        break;
                    }
                }
                unset($assignedStudent);
                continue;
            }

            $studentId = $assignment['student_id'];
            $studentQuery = ['$or' => []];
            foreach ([
                'student_number',
                'student_id',
                'studentId',
                'studentID',
                'id_number',
                'school_id'
            ] as $studentIdField) {
                $studentQuery['$or'][] = [$studentIdField => $studentId];
            }
            $student = $studentsColl->findOne($studentQuery);

            $firstName = trim((string)($student['first_name'] ?? $student['firstname'] ?? $student['firstName'] ?? ''));
            $middleName = trim((string)($student['middle_name'] ?? $student['middlename'] ?? $student['middleName'] ?? ''));
            $lastName = trim((string)($student['last_name'] ?? $student['lastname'] ?? $student['lastName'] ?? ''));
            $studentName = trim($firstName . ' ' . $middleName . ' ' . $lastName);
            if ($studentName === '') {
                $studentName = trim((string)($student['full_name'] ?? $student['name'] ?? ''));
            }

            $assignedStudents[] = [
                'student_id' => trim((string)(
                    $student['student_number']
                    ?? $studentId
                )),
                'name' => $studentName !== '' ? $studentName : 'Unnamed Student',
                'department' => (string)($student['department'] ?? ''),
                'program' => (string)($student['program'] ?? $student['academic_program'] ?? $student['course'] ?? ''),
                'section' => (string)($student['section'] ?? ''),
                'status' => $assignment['status']
            ];
            $assignedIds[$studentKey] = true;
        }

        $companiesList[$companyIndex]['assigned_students'] = $assignedStudents;
    }


} catch (Throwable $e) {

    error_log(
        'manage_companies.php database error: ' .
        $e->getMessage()
    );


    $companiesList = [];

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

<title>
    Manage Companies | OJTRACK
</title>

<!-- =====================================================
     FONT AWESOME
===================================================== -->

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
        Arial,
        Helvetica,
        sans-serif;

}


body {

    background:
        #eef2f7;

    min-height: 100vh;

    overflow-x: hidden;

}


/* =========================================================
   MAIN
========================================================= */

.main {

    margin-left: 260px;

    width:
        calc(
            100% - 260px
        );

    min-height: 100vh;

    padding: 25px;

}


/* =========================================================
   HEADER
========================================================= */

.header {

    background:
        #ffffff;

    padding:
        22px 25px;

    border-radius:
        18px;

    display:
        flex;

    justify-content:
        space-between;

    align-items:
        center;

    gap:
        20px;

    margin-bottom:
        22px;

    box-shadow:
        0 8px 25px
        rgba(
            20,
            82,
            20,
            0.08
        );

}


.header-left {

    display:
        flex;

    align-items:
        center;

    gap:
        14px;

}


.header-icon {

    width:
        52px;

    height:
        52px;

    border-radius:
        14px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #39b54a
        );

    color:
        white;

    display:
        flex;

    align-items:
        center;

    justify-content:
        center;

    font-size:
        21px;

    box-shadow:
        0 6px 15px
        rgba(
            20,
            82,
            20,
            0.18
        );

}


.header h1 {

    color:
        #145214;

    font-size:
        28px;

    margin-bottom:
        5px;

}


.header p {

    color:
        #6b746b;

    font-size:
        13px;

}


/* =========================================================
   ADD COMPANY BUTTON
========================================================= */

.add-btn {

    display:
        inline-flex;

    align-items:
        center;

    justify-content:
        center;

    gap:
        8px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color:
        white;

    padding:
        12px 18px;

    border-radius:
        11px;

    text-decoration:
        none;

    border:
        0;

    font-size:
        13px;

    font-weight:
        bold;

    cursor:
        pointer;

    transition:
        0.25s;

    white-space:
        nowrap;

}


.add-btn:hover {

    transform:
        translateY(-2px);

    box-shadow:
        0 7px 15px
        rgba(
            20,
            82,
            20,
            0.20
        );

}


/* =========================================================
   CARD
========================================================= */

.cards {

    display:
        grid;

    grid-template-columns:
        minmax(
            230px,
            280px
        );

    margin-bottom:
        22px;

}


.card {

    position:
        relative;

    background:
        white;

    border-radius:
        17px;

    padding:
        22px;

    overflow:
        hidden;

    box-shadow:
        0 8px 25px
        rgba(
            20,
            82,
            20,
            0.08
        );

    transition:
        0.25s;

}


.card::before {

    content:
        "";

    position:
        absolute;

    left:
        0;

    top:
        0;

    width:
        100%;

    height:
        5px;

    background:
        linear-gradient(
            to right,
            #145214,
            #39b54a
        );

}


.card:hover {

    transform:
        translateY(-5px);

}


.card-content {

    display:
        flex;

    align-items:
        center;

    justify-content:
        space-between;

}


.card h3 {

    color:
        #6b756b;

    font-size:
        13px;

    margin-bottom:
        6px;

}


.card-number {

    color:
        #145214;

    font-size:
        32px;

    font-weight:
        bold;

}


.card-icon {

    width:
        46px;

    height:
        46px;

    border-radius:
        12px;

    display:
        flex;

    align-items:
        center;

    justify-content:
        center;

    background:
        #eaf6ea;

    color:
        #145214;

    font-size:
        19px;

}


/* =========================================================
   FILTER PANEL
========================================================= */

.filter-panel {

    background:
        white;

    border-radius:
        18px;

    padding:
        18px;

    margin-bottom:
        20px;

    box-shadow:
        0 8px 25px
        rgba(
            20,
            82,
            20,
            0.08
        );

}


.filter-row {

    display:
        flex;

    align-items:
        flex-start;

    justify-content:
        space-between;

    gap:
        20px;

}


/* =========================================================
   DEPARTMENT BUTTONS
========================================================= */

.department-buttons {

    display:
        flex;

    align-items:
        flex-start;

    gap:
        8px;

    flex-wrap:
        wrap;

    flex:
        1 1 auto;

}


.department-btn {

    border:
        1px solid #d6e4d6;

    background:
        #f7fbf7;

    color:
        #315531;

    padding:
        10px 14px;

    border-radius:
        10px;

    font-size:
        12px;

    font-weight:
        bold;

    cursor:
        pointer;

    transition:
        0.25s;

    white-space:
        nowrap;

}


.department-btn:hover {

    background:
        #e8f5e8;

    border-color:
        #9dc69d;

    transform:
        translateY(-2px);

}


.department-btn.active {

    color:
        white;

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    border-color:
        #145214;

    box-shadow:
        0 5px 12px
        rgba(
            20,
            82,
            20,
            0.20
        );

}


/* =========================================================
   SEARCH
========================================================= */

.search-form {

    display:
        flex;

    align-items:
        center;

    gap:
        8px;

    flex-shrink:
        1;

}


.search-wrapper {

    position:
        relative;

}


.search-wrapper i {

    position:
        absolute;

    left:
        11px;

    top:
        50%;

    transform:
        translateY(-50%);

    color:
        #788478;

    font-size:
        13px;

}


.search-input {

    width:
        245px;

    height:
        40px;

    padding:
        0 12px 0 30px;

    border:
        1px solid #d2ded2;

    border-radius:
        10px;

    background:
        #fbfdfb;

    outline:
        none;

    font-size:
        13px;

    text-align:
        left;

    transition:
        0.25s;

}


.search-input:focus {

    border-color:
        #1f7a1f;

    background:
        white;

    box-shadow:
        0 0 0 3px
        rgba(
            31,
            122,
            31,
            0.10
        );

}


.search-btn {

    height:
        40px;

    border:
        none;

    border-radius:
        10px;

    padding:
        0 17px;

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color:
        white;

    font-size:
        12px;

    font-weight:
        bold;

    cursor:
        pointer;

    transition:
        0.25s;

}


.search-btn:hover {

    transform:
        translateY(-2px);

    box-shadow:
        0 6px 13px
        rgba(
            20,
            82,
            20,
            0.18
        );

}

.icon-search-btn {
    width: 40px;
    min-width: 40px;
    padding: 0;
    flex: 0 0 40px;
}


/* =========================================================
   TABLE CONTAINER
========================================================= */

.table-container {

    background:
        white;

    padding:
        20px;

    border-radius:
        18px;

    box-shadow:
        0 8px 25px
        rgba(
            20,
            82,
            20,
            0.08
        );

    overflow-x:
        auto;

}


.table-header {

    display:
        flex;

    align-items:
        center;

    justify-content:
        space-between;

    margin-bottom:
        15px;

}


.table-header h2 {

    color:
        #145214;

    font-size:
        18px;

}


.table-header h2 i {

    margin-right:
        7px;

}


.result-count {

    color:
        #145214;

    background:
        #eaf6ea;

    padding:
        7px 12px;

    border-radius:
        20px;

    font-size:
        12px;

    font-weight:
        bold;

}


/* =========================================================
   TABLE
========================================================= */

table {

    width:
        100%;

    min-width:
        800px;

    border-collapse:
        separate;

    border-spacing:
        0;

}


thead th {

    background:
        #145214;

    color:
        white;

    padding:
        14px;

    font-size:
        12px;

    text-align:
        left;

    white-space:
        nowrap;

}


thead th:first-child {

    border-radius:
        10px 0 0 0;

}


thead th:last-child {

    border-radius:
        0 10px 0 0;

}


tbody td {

    padding:
        14px;

    border-bottom:
        1px solid #e2e9e2;

    color:
        #4f594f;

    font-size:
        13px;

    vertical-align:
        middle;

}


tbody tr.company-row {

    transition:
        0.2s;

}


tbody tr.company-row:hover {

    background:
        #f4faf4;

}


/* =========================================================
   COMPANY NAME
========================================================= */

.company-name {

    color:
        #145214;

    font-weight:
        bold;

}


.catalog-label {

    display: inline-flex;

    align-items: center;

    gap: 6px;

    padding: 7px 10px;

    border-radius: 20px;

    background: #eef4ff;

    color: #385b91;

    font-size: 11px;

    font-weight: 700;

    white-space: nowrap;

}


/* =========================================================
   DEPARTMENT BADGE
========================================================= */

.department-badge {

    display:
        inline-flex;

    align-items:
        center;

    justify-content:
        center;

    padding:
        6px 11px;

    border-radius:
        20px;

    background:
        #eaf6ea;

    color:
        #145214;

    font-size:
        11px;

    font-weight:
        bold;

}


/* =========================================================
   COORDINATES
========================================================= */

.coordinate {

    font-family:
        Consolas,
        monospace;

    color:
        #687468;

    font-size:
        12px;

}


/* =========================================================
   STUDENTS ASSIGNED BUTTON
========================================================= */

.student-count-btn {

    border:
        none;

    display:
        inline-flex;

    align-items:
        center;

    justify-content:
        center;

    gap:
        7px;

    min-width:
        48px;

    padding:
        7px 12px;

    border-radius:
        20px;

    background:
        #eaf6ea;

    color:
        #145214;

    font-size:
        12px;

    font-weight:
        bold;

    cursor:
        pointer;

    transition:
        0.25s;

}


.student-count-btn:hover {

    background:
        #d7efd7;

    transform:
        translateY(-2px);

    box-shadow:
        0 4px 10px
        rgba(
            20,
            82,
            20,
            0.12
        );

}


.student-count-btn.active {

    background:
        #145214;

    color:
        white;

}


.student-count-btn i {

    transition:
        transform
        0.25s;

}


.student-count-btn.active i {

    transform:
        rotate(180deg);

}


/* =========================================================
   STUDENT EXPAND ROW
========================================================= */

.student-details-row {

    display:
        none;

}


.student-details-row.show {

    display:
        table-row;

}


.student-details-cell {

    background:
        #f5faf5;

    padding:
        0 !important;

    border-bottom:
        1px solid #dce8dc;

}


.student-details {

    padding:
        18px 20px 20px 20px;

    animation:
        slideDown
        0.25s
        ease;

}


@keyframes slideDown {

    from {

        opacity:
            0;

        transform:
            translateY(-8px);

    }

    to {

        opacity:
            1;

        transform:
            translateY(0);

    }

}


/* =========================================================
   STUDENT DETAILS HEADER
========================================================= */

.student-details-header {

    display:
        flex;

    align-items:
        center;

    gap:
        10px;

    margin-bottom:
        12px;

    color:
        #145214;

    font-weight:
        bold;

    font-size:
        13px;

}


.student-details-header i {

    width:
        30px;

    height:
        30px;

    border-radius:
        8px;

    background:
        #dcefdc;

    color:
        #145214;

    display:
        flex;

    align-items:
        center;

    justify-content:
        center;

}


/* =========================================================
   STUDENT LIST
========================================================= */

.student-list {

    display:
        flex;

    flex-direction:
        column;

    gap:
        8px;

}


.student-item {

    background:
        white;

    border:
        1px solid #dce8dc;

    border-radius:
        11px;

    padding:
        11px 14px;

    display:
        grid;

    grid-template-columns:
        minmax(130px,1.1fr)
        minmax(160px,1.5fr)
        minmax(110px,1fr)
        minmax(110px,1fr)
        minmax(90px,.8fr)
        minmax(120px,1fr);

    align-items:
        center;

    gap:
        15px;

    transition:
        0.2s;

}

.student-item-field{
    display:flex;
    flex-direction:column;
    gap:4px;
    min-width:0;
}

.student-item-field strong{
    color:#728072;
    font-size:10px;
    font-weight:800;
    letter-spacing:.05em;
    text-transform:uppercase;
}

.student-item-field span{
    overflow-wrap:anywhere;
}


.student-item:hover {

    border-color:
        #a9c9a9;

    box-shadow:
        0 4px 12px
        rgba(
            20,
            82,
            20,
            0.06
        );

}


.student-id {

    color:
        #687468;

    font-family:
        Consolas,
        monospace;

    font-size:
        12px;

}


.student-name {

    color:
        #263526;

    font-weight:
        bold;

    font-size:
        13px;

}


.student-department {

    color:
        #145214;

    font-size:
        11px;

    font-weight:
        bold;

}

.student-item-program,
.student-item-section{
    color:#145214;
    font-size:12px;
    font-weight:700;
}

.student-status-label{
    display:inline-flex;
    align-items:center;
    width:max-content;
    padding:5px 9px;
    border-radius:999px;
    font-size:11px;
    font-weight:800;
    white-space:nowrap;
}

.student-status-label.deployed{
    background:#e4f7e6;
    color:#24752d;
}

.student-status-label.not-deployed{
    background:#fff7df;
    color:#8a5a00;
}


/* =========================================================
   NO STUDENTS
========================================================= */

.no-students {

    background:
        white;

    border:
        1px dashed #c7d8c7;

    border-radius:
        10px;

    padding:
        18px;

    text-align:
        center;

    color:
        #7a857a;

    font-size:
        12px;

}


.no-students i {

    color:
        #a4b8a4;

    margin-right:
        5px;

}


/* =========================================================
   DELETE BUTTON
========================================================= */

.delete-btn {

    border:
        none;

    background:
        #dc2626;

    color:
        white;

    padding:
        8px 12px;

    border-radius:
        8px;

    display:
        inline-flex;

    align-items:
        center;

    gap:
        6px;

    font-size:
        12px;

    font-weight:
        bold;

    cursor:
        pointer;

    transition:
        0.25s;

}


.delete-btn:hover {

    background:
        #b91c1c;

    transform:
        translateY(-2px);

}


/* =========================================================
   EMPTY STATE
========================================================= */

.empty-state {

    text-align:
        center;

    padding:
        55px 20px !important;

    color:
        #788178;

}


.empty-state i {

    display:
        block;

    font-size:
        42px;

    color:
        #a8c5a8;

    margin-bottom:
        12px;

}


.empty-state h3 {

    color:
        #536053;

    font-size:
        17px;

    margin-bottom:
        5px;

}


.empty-state p {

    font-size:
        13px;

}


/* =========================================================
   ADD COMPANY OVERLAY
========================================================= */

.company-overlay {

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


.company-overlay[hidden] {

    display: none;

}


.company-overlay-dialog {

    position: relative;

    width: min(1180px, 100%);

    height: min(900px, 94vh);

    overflow: hidden;

    border-radius: 18px;

    background: #f3f7f3;

    box-shadow: 0 24px 80px rgba(0, 0, 0, 0.35);

}


.company-overlay-close {

    position: absolute;

    top: 12px;

    right: 12px;

    z-index: 2;

    width: 38px;

    height: 38px;

    display: grid;

    place-items: center;

    border: 0;

    border-radius: 50%;

    background: #ffffff;

    color: #315331;

    font-size: 17px;

    cursor: pointer;

    box-shadow: 0 3px 12px rgba(0, 0, 0, 0.16);

    pointer-events: auto;

    transition:
        color 0.2s ease,
        background 0.2s ease,
        transform 0.2s ease;

}


.company-overlay-close:hover {

    color: #145214;

    background: #edf8ee;

    transform: scale(1.08);

}


.company-overlay-close:active {

    transform: scale(0.94);

}


.company-overlay-close:focus-visible {

    outline: 3px solid #39b54a;

    outline-offset: 3px;

}


.company-overlay-frame {

    position: relative;

    z-index: 0;

    display: block;

    width: 100%;

    height: 100%;

    border: 0;

}


@media (max-width: 600px) {

    .company-overlay {

        padding: 8px;

    }


    .company-overlay-dialog {

        height: 96vh;

        border-radius: 12px;

    }

}


/* =========================================================
   RESPONSIVE
========================================================= */

@media (max-width: 1100px) {

    .filter-row {

        flex-direction:
            column;

        align-items:
            stretch;

    }


    .department-buttons {

        width:
            100%;

    }


    .search-form {

        width:
            100%;

    }


    .search-wrapper {

        flex:
            1;

    }


    .search-input {

        width:
            100%;

    }

}


@media (max-width: 768px) {

    .main {

        margin-left:
            0;

        width:
            100%;

        padding:
            15px;

    }


    .header {

        flex-direction:
            column;

        align-items:
            flex-start;

    }


    .add-btn {

        width:
            auto;

    }


    .department-btn {

        flex:
            1;

        text-align:
            center;

    }


    .student-item {

        grid-template-columns:
            repeat(2,minmax(0,1fr));

        gap:
            7px;

    }


    .student-department {

        text-align:
            left;

    }

}


@media (max-width: 500px) {

    .main {

        padding:
            10px;

    }


    .header-left {

        align-items:
            flex-start;

    }


    .header h1 {

        font-size:
            23px;

    }


    .header p {

        line-height:
            1.5;

    }


    .search-form {

        flex-direction:
            row;

        flex-wrap:
            wrap;

    }


    .search-wrapper {

        width:
            100%;

        flex:
            1 0 100%;

    }


    .search-btn {

        flex:
            1;

        width:
            auto;

    }

    .icon-search-btn {

        flex:
            0 0 40px;

    }


    .search-form .add-btn {

        flex:
            1;

        min-height:
            40px;

        padding:
            0 12px;

    }


    .department-btn {

        flex:
            0 0 calc(
                50% - 4px
            );

    }

}

</style>

</head>

<body>

<!-- =========================================================
     EXISTING SIDEBAR
     
     DO NOT CHANGE THIS.
========================================================= -->

<?php

include __DIR__ .
    '/superadmin_sidebar.php';

?>

<!-- =========================================================
     MAIN CONTENT
========================================================= -->

<div class="main">

<!-- =====================================================
     HEADER
====================================================== -->

<div class="header">


    <div class="header-left">


        <div class="header-icon">

            <i
                class="fa-solid fa-building"
            ></i>

        </div>


        <div>

            <h1>
                Manage Companies
            </h1>


            <p>
                Manage all OJT partner companies
                and view assigned intern students.
            </p>

        </div>


    </div>


</div>


<!-- =====================================================
     FILTER PANEL
====================================================== -->

<div class="filter-panel">


    <div class="filter-row">


        <!-- =============================================
             DEPARTMENTS
        ============================================== -->

        <div
            class="department-buttons"
        >


            <button
                type="button"
                class="
                    department-btn
                    <?= $selectedDepartment === 'ALL'
                        ? 'active'
                        : '' ?>
                "
                onclick="
                    selectDepartment('ALL')
                "
            >

                <i
                    class="fa-solid fa-layer-group"
                ></i>

                All

            </button>


            <?php foreach (
                $departments
                as $department
            ): ?>


                <button
                    type="button"
                    class="
                        department-btn
                        <?= $selectedDepartment === $department
                            ? 'active'
                            : '' ?>
                    "
                    onclick="
                        selectDepartment(
                            '<?= clean(
                                $department
                            ) ?>'
                        )
                    "
                >

                    <?= clean(
                        $department
                    ) ?>

                </button>


            <?php endforeach; ?>


        </div>


        <!-- =============================================
             SEARCH
        ============================================== -->

        <form
            method="GET"
            class="search-form"
        >


            <input
                type="hidden"
                name="department"
                value="<?= clean(
                    $selectedDepartment
                ) ?>"
            >


            <div
                class="search-wrapper"
            >

                <i
                    class="
                    fa-solid
                    fa-magnifying-glass
                    "
                ></i>


                <input
                    type="text"
                    name="search"
                    class="search-input"
                    placeholder="
                        Search company
                        or department...
                    "
                    value="<?= clean(
                        $search
                    ) ?>"
                >

            </div>


            <button
                type="submit"
                class="search-btn icon-search-btn"
                aria-label="Search companies"
                title="Search"
            >

                <i
                    class="fa-solid fa-magnifying-glass"
                    aria-hidden="true"
                ></i>

            </button>

            <button
                type="button"
                id="sortCompaniesButton"
                class="search-btn sort-btn"
                aria-label="Sort companies and assigned students by name"
                aria-pressed="false"
                title="Sort company and student lists"
            >
                <i class="fa-solid fa-arrow-down-a-z" aria-hidden="true"></i>
                Sort
            </button>

            <button
                type="button"
                id="openAddCompanyOverlay"
                class="add-btn"
                aria-haspopup="dialog"
                aria-controls="addCompanyOverlay"
            >
                <i class="fa-solid fa-plus"></i>
                Add Company
            </button>


        </form>


    </div>


</div>


<!-- =====================================================
     TABLE
====================================================== -->

<div class="table-container">


    <div class="table-header">


        <h2>

            <i
                class="fa-solid fa-building"
            ></i>

            OJT Companies

        </h2>


        <div class="result-count">

            <?= number_format(
                count($companiesList)
            ) ?>

            Result<?= count(
                $companiesList
            ) === 1
                ? ''
                : 's'
            ?>

        </div>


    </div>


    <table>


        <thead>

            <tr>

                <!-- ID REMOVED -->

                <th>
                    Company Name
                </th>

                <th>
                    Department
                </th>

                <th>
                    Latitude
                </th>

                <th>
                    Longitude
                </th>

                <th>
                    Students Assigned
                </th>

                <th>
                    Action
                </th>

            </tr>

        </thead>


        <tbody>


        <?php if (!empty($companiesList)): ?>
            <?php foreach ($companiesList as $index => $row): ?>
                <?php
                $companyName = trim((string)($row['name'] ?? $row['company_name'] ?? ''));
                $companyDepartment = trim((string)($row['department'] ?? ''));
                $latitude = (string)($row['latitude'] ?? $row['company_latitude'] ?? '');
                $longitude = (string)($row['longitude'] ?? $row['company_longitude'] ?? '');
                $assignedStudents = (array)($row['assigned_students'] ?? []);
                $detailsId = 'students_' . $index;
                ?>
                <tr class="company-row">
                    <td><span class="company-name"><?= clean($companyName) ?></span></td>
                    <td>
                        <?php if ($companyDepartment !== ''): ?>
                            <span class="department-badge"><?= clean($companyDepartment) ?></span>
                        <?php else: ?>
                            <span style="color:#999;">Not specified</span>
                        <?php endif; ?>
                    </td>
                    <td><?= $latitude !== '' ? clean($latitude) : 'N/A' ?></td>
                    <td><?= $longitude !== '' ? clean($longitude) : 'N/A' ?></td>
                    <td>
                        <button
                            type="button"
                            class="student-count-btn"
                            onclick="toggleStudents('<?= clean($detailsId) ?>', this)"
                            aria-expanded="false"
                        >
                            <i class="fa-solid fa-user-graduate"></i>
                            <?= number_format(count($assignedStudents)) ?>
                            <i class="fa-solid fa-chevron-down"></i>
                        </button>
                    </td>
                    <td>
                        <?php if (!empty($row['deployment_catalog'])): ?>
                            <span class="catalog-label">
                                <i class="fa-solid fa-list-check" aria-hidden="true"></i>
                                Deployment Catalog
                            </span>
                        <?php else: ?>
                            <button
                                type="button"
                                class="delete-btn"
                                onclick="confirmDelete(<?= htmlspecialchars(
                                    json_encode($companyName, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP),
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>)"
                            >
                                <i class="fa-solid fa-trash"></i>
                                Delete
                            </button>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr id="<?= clean($detailsId) ?>" class="student-details-row">
                    <td colspan="6" class="student-details-cell">
                        <div class="student-details">
                            <div class="student-details-header">
                                <i class="fa-solid fa-users"></i>
                                Students assigned to <?= clean($companyName) ?>
                            </div>
                            <?php if ($assignedStudents !== []): ?>
                                <div class="student-list" data-company-student-list>
                                    <?php foreach ($assignedStudents as $student): ?>
                                        <?php
                                        $studentNumber = trim((string)($student['student_id'] ?? ''));
                                        $studentName = trim((string)($student['name'] ?? 'Unnamed Student'));
                                        $studentDepartment = trim((string)($student['department'] ?? ''));
                                        $studentProgram = trim((string)($student['program'] ?? ''));
                                        $studentSection = trim((string)($student['section'] ?? ''));
                                        $studentStatus = ($student['status'] ?? '') === 'Deployed'
                                            ? 'Deployed'
                                            : 'Not Deployed';
                                        ?>
                                        <div class="student-item">
                                            <div class="student-item-field student-id">
                                                <strong>Student Number</strong>
                                                <span><i class="fa-solid fa-id-card" aria-hidden="true"></i> <?= clean($studentNumber !== '' ? $studentNumber : 'N/A') ?></span>
                                            </div>
                                            <div class="student-item-field student-name">
                                                <strong>Name</strong>
                                                <span><i class="fa-solid fa-user" aria-hidden="true"></i> <?= clean($studentName !== '' ? $studentName : 'Unnamed Student') ?></span>
                                            </div>
                                            <div class="student-item-field student-department">
                                                <strong>Department</strong>
                                                <span><?= clean($studentDepartment !== '' ? $studentDepartment : 'N/A') ?></span>
                                            </div>
                                            <div class="student-item-field student-item-program">
                                                <strong>Program</strong>
                                                <span><?= clean($studentProgram !== '' ? $studentProgram : 'N/A') ?></span>
                                            </div>
                                            <div class="student-item-field student-item-section">
                                                <strong>Section</strong>
                                                <span><?= clean($studentSection !== '' ? $studentSection : 'N/A') ?></span>
                                            </div>
                                            <div class="student-item-field student-item-status">
                                                <strong>Status</strong>
                                                <span class="student-status-label <?= $studentStatus === 'Deployed' ? 'deployed' : 'not-deployed' ?>" role="status" title="Current OJT deployment status">
                                                    <?= clean($studentStatus) ?>
                                                </span>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="no-students">
                                    <i class="fa-solid fa-user-slash"></i>
                                    No students are currently assigned to this company.
                                </div>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        <?php else: ?>
            <tr>
                <td colspan="6" class="empty-state">
                    <i class="fa-solid fa-building-circle-xmark"></i>
                    <h3>No Companies Found</h3>
                    <p>No companies match your selected department or search.</p>
                </td>
            </tr>
        <?php endif; ?>


        </tbody>


    </table>


</div>

</div>

<div
    id="addCompanyOverlay"
    class="company-overlay"
    role="dialog"
    aria-modal="true"
    aria-label="Add company"
    hidden
>
    <div class="company-overlay-dialog">
        <button
            type="button"
            class="company-overlay-close"
            id="closeAddCompanyOverlayButton"
            aria-label="Close add company form"
        >
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
        <iframe
            id="addCompanyFrame"
            class="company-overlay-frame"
            title="Add company form"
            src="about:blank"
        ></iframe>
    </div>
</div>

<script>


/* =========================================================
   ADD COMPANY OVERLAY
========================================================= */

const addCompanyOverlay =
    document.getElementById(
        'addCompanyOverlay'
    );

const addCompanyFrame =
    document.getElementById(
        'addCompanyFrame'
    );

const openAddCompanyOverlayButton =
    document.getElementById(
        'openAddCompanyOverlay'
    );

const closeAddCompanyOverlayButton =
    document.getElementById(
        'closeAddCompanyOverlayButton'
    );


function openAddCompanyOverlay() {

    if (!addCompanyOverlay || !addCompanyFrame) {

        return;

    }


    addCompanyFrame.src =
        'spa_add_company.php?overlay=1';

    addCompanyOverlay.hidden = false;

    document.body.style.overflow = 'hidden';

    closeAddCompanyOverlayButton.focus();

}


function closeAddCompanyOverlay() {

    if (!addCompanyOverlay || !addCompanyFrame) {

        return;

    }


    addCompanyOverlay.hidden = true;

    addCompanyFrame.src = 'about:blank';

    document.body.style.overflow = '';

    if (openAddCompanyOverlayButton) {

        openAddCompanyOverlayButton.focus();

    }

}


if (openAddCompanyOverlayButton) {

    openAddCompanyOverlayButton.addEventListener(
        'click',
        openAddCompanyOverlay
    );

}


if (closeAddCompanyOverlayButton) {

    closeAddCompanyOverlayButton.addEventListener(
        'click',
        closeAddCompanyOverlay
    );

}


if (addCompanyOverlay) {

    addCompanyOverlay.addEventListener(
        'click',
        function (event) {

            if (event.target === addCompanyOverlay) {

                closeAddCompanyOverlay();

            }

        }
    );

}


document.addEventListener(
    'keydown',
    function (event) {

        if (
            event.key === 'Escape' &&
            addCompanyOverlay &&
            !addCompanyOverlay.hidden
        ) {

            closeAddCompanyOverlay();

        }

    }
);


/* =========================================================
   DEPARTMENT FILTER
========================================================= */

function selectDepartment(
    department
) {


    const searchInput =
        document.querySelector(
            '.search-input'
        );


    const searchValue =
        searchInput
            ? searchInput.value.trim()
            : '';


    const params =
        new URLSearchParams();


    params.set(
        'department',
        department
    );


    if (
        searchValue !== ''
    ) {

        params.set(
            'search',
            searchValue
        );

    }


    window.location.href =
        'manage_companies.php?' +
        params.toString();

}


const sortCompaniesButton = document.getElementById('sortCompaniesButton');
let sortCompaniesAscending = false;

if (sortCompaniesButton) {
    sortCompaniesButton.addEventListener('click', function () {
        const tableBody = document.querySelector('.table-container table tbody');
        if (!tableBody) return;

        const companyRows = Array.from(tableBody.querySelectorAll('tr.company-row'));
        sortCompaniesAscending = !sortCompaniesAscending;
        const companyPairs = companyRows.map(function (row) {
            const detailsRow = row.nextElementSibling;

            return {
                companyRow: row,
                detailsRow: detailsRow && detailsRow.classList.contains('student-details-row')
                    ? detailsRow
                    : null,
                name: row.querySelector('.company-name')?.textContent.trim() || ''
            };
        });

        document.querySelectorAll('[data-company-student-list]').forEach(function (list) {
            const students = Array.from(list.querySelectorAll('.student-item'));
            students.sort(function (firstStudent, secondStudent) {
                const firstName = firstStudent.querySelector('.student-name span')?.textContent.trim() || '';
                const secondName = secondStudent.querySelector('.student-name span')?.textContent.trim() || '';
                const comparison = firstName.localeCompare(secondName, undefined, {
                    sensitivity: 'base'
                });

                return sortCompaniesAscending ? comparison : -comparison;
            });
            students.forEach(function (student) {
                list.appendChild(student);
            });
        });

        companyPairs.sort(function (first, second) {
            const comparison = first.name.localeCompare(second.name, undefined, {
                sensitivity: 'base'
            });

            return sortCompaniesAscending ? comparison : -comparison;
        });

        companyPairs.forEach(function (pair) {
            tableBody.appendChild(pair.companyRow);
            if (pair.detailsRow) tableBody.appendChild(pair.detailsRow);
        });

        sortCompaniesButton.innerHTML = sortCompaniesAscending
            ? '<i class="fa-solid fa-arrow-down-a-z" aria-hidden="true"></i> Sort'
            : '<i class="fa-solid fa-arrow-down-z-a" aria-hidden="true"></i> Sort';
        sortCompaniesButton.setAttribute('aria-pressed', String(sortCompaniesAscending));
        sortCompaniesButton.title = sortCompaniesAscending
            ? 'Sorted A to Z; click to sort Z to A'
            : 'Sorted Z to A; click to sort A to Z';
    });
}


/* =========================================================
   TOGGLE STUDENT LIST
========================================================= */

function toggleStudents(
    detailsId,
    button
) {


    const detailsRow =
        document.getElementById(
            detailsId
        );


    if (!detailsRow) {

        return;

    }


    const isOpen =
        detailsRow.classList.contains(
            'show'
        );


    /* ===============================================
       CLOSE
    ================================================ */

    if (isOpen) {

        detailsRow.classList.remove(
            'show'
        );

        button.classList.remove(
            'active'
        );

        button.setAttribute(
            'aria-expanded',
            'false'
        );


        return;

    }


    /* ===============================================
       OPEN
    ================================================ */

    detailsRow.classList.add(
        'show'
    );

    button.classList.add(
        'active'
    );

    button.setAttribute(
        'aria-expanded',
        'true'
    );

}

/* =========================================================
   DELETE COMPANY
========================================================= */

function confirmDelete(
    companyName
) {


    const confirmed =
        confirm(
            'Are you sure you want to delete "' +
            companyName +
            '"?'
        );


    if (confirmed) {

        window.location.href =
            'manage_companies.php?delete=' +
            encodeURIComponent(
                companyName
            );

    }

}

</script>

</body>

</html>
