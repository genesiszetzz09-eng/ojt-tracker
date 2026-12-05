<?php
session_start();

include __DIR__ . "/../db_connect.php";
require_once __DIR__ . "/../admin_access.php";

/*
=========================================================
    OJTRACK - DOCUMENT REQUIREMENT MANAGEMENT
    FILE: document.php

    DATABASE:
    MongoDB Atlas

    COLLECTIONS:
    - document_requirements
    - students
    - documents
    - student_documents

    FEATURES:
    - Add document requirement
    - Edit document requirement
    - Set requirement deadlines
    - Delete document requirement
    - Enable / Disable requirement
    - Required / Optional
    - Upload template/sample
    - Dynamic requirements
    - Student submission upload dates
    - Student document completion monitoring
=========================================================
*/


/* =========================================================
   ADMIN SESSION CHECK
========================================================= */

if (!isset($_SESSION['admin']) && !isset($_SESSION['superadmin'])) {
    header("Location: ../main_login.php");
    exit();
}
if (!isset($_SESSION['superadmin'])) {
    enforceSippCoordinatorPageAccess();
}


/* =========================================================
   MONGODB COLLECTIONS
========================================================= */

try {

    $requirementsColl = $conn->selectCollection('document_requirements');
    $studentsColl     = $conn->selectCollection('students');
    $documentsColl    = $conn->selectCollection('documents');
    $studentDocsColl  = $conn->selectCollection('student_documents');

} catch (Throwable $e) {

    error_log("document.php MongoDB error: " . $e->getMessage());

    die("Unable to connect to the document database.");
}


/* =========================================================
   UPLOAD DIRECTORY
========================================================= */

$uploadDir = __DIR__ . "/uploads/document_templates/";

if (!is_dir($uploadDir)) {
    @mkdir($uploadDir, 0777, true);
}


/* =========================================================
   HELPER FUNCTIONS
========================================================= */

function cleanString($value)
{
    return trim((string)$value);
}

function isValidDeadline(string $deadline): bool
{
    if ($deadline === '') {
        return true;
    }

    foreach (['!Y-m-d\TH:i' => 'Y-m-d\TH:i', '!Y-m-d' => 'Y-m-d'] as $format => $outputFormat) {
        $date = DateTimeImmutable::createFromFormat($format, $deadline);
        $errors = DateTimeImmutable::getLastErrors();

        if (
            $date !== false &&
            $date->format($outputFormat) === $deadline &&
            ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        ) {
            return true;
        }
    }

    return false;
}

function formatRequirementDeadline(string $deadline): string
{
    if ($deadline === '') {
        return 'No deadline';
    }

    if (!str_contains($deadline, 'T')) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $deadline);
        return $date ? $date->format('M d, Y') : $deadline;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $deadline);

    return $date ? $date->format('M d, Y h:i A') : $deadline;
}


function safeFileName($filename)
{
    $filename = basename($filename);

    // Remove dangerous characters
    $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);

    return $filename;
}


function getAdminName()
{
    $admin = $_SESSION['admin'] ?? $_SESSION['superadmin'] ?? 'Admin';

    if (is_array($admin)) {
        return (string)(
            $admin['username']
            ?? $admin['name']
            ?? $admin['full_name']
            ?? 'Admin'
        );
    }

    return is_scalar($admin) ? (string)$admin : 'Admin';
}

function logDocumentRequirementActivity(
    string $action,
    string $details,
    string $recordAffected,
    MongoDB\Driver\Session $session
): void {
    $actorRole = isset($_SESSION['superadmin']) ? 'superadmin' : 'admin';
    if (!logAccountActivity(
        $actorRole,
        getAdminName(),
        $action,
        $details,
        $recordAffected,
        ['session' => $session]
    )) {
        throw new RuntimeException('The requirement change could not be written to the activity log.');
    }
}


function redirectWithMessage($type, $message)
{
    header(
        "Location: admin_documents.php?" .
        http_build_query([
            'message_type' => $type,
            'message' => $message
        ])
    );

    exit();
}


/* =========================================================
   MESSAGE
========================================================= */

$messageType = $_GET['message_type'] ?? '';
$message     = $_GET['message'] ?? '';


/* =========================================================
   CREATE REQUIREMENT
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'add_requirement') {

    try {

        $requirementName = cleanString($_POST['requirement_name'] ?? '');
        $description     = cleanString($_POST['description'] ?? '');
        $deadline        = trim($_POST['deadline'] ?? '');

        $isRequired = isset($_POST['is_required']) ? 1 : 0;

        if ($requirementName === '') {
            redirectWithMessage(
                'error',
                'Please enter a document requirement name.'
            );
        }

        if (!isValidDeadline($deadline)) {
            redirectWithMessage('error', 'Please enter a valid deadline.');
        }


        /* ---------------------------------------------
           CHECK DUPLICATE
        --------------------------------------------- */

        $existingRequirement = $requirementsColl->findOne([
            'requirement_name' => $requirementName
        ]);

        if ($existingRequirement) {

            redirectWithMessage(
                'error',
                'A document requirement with this name already exists.'
            );
        }


        /* ---------------------------------------------
           TEMPLATE UPLOAD
        --------------------------------------------- */

        $templateFile = '';

        if (
            isset($_FILES['template_file']) &&
            $_FILES['template_file']['error'] !== UPLOAD_ERR_NO_FILE
        ) {

            if ($_FILES['template_file']['error'] !== UPLOAD_ERR_OK) {

                redirectWithMessage(
                    'error',
                    'The template file could not be uploaded.'
                );
            }


            $originalName = safeFileName(
                $_FILES['template_file']['name']
            );

            $extension = strtolower(
                pathinfo($originalName, PATHINFO_EXTENSION)
            );


            $allowedExtensions = [
                'pdf',
                'doc',
                'docx',
                'jpg',
                'jpeg',
                'png'
            ];


            if (!in_array($extension, $allowedExtensions, true)) {

                redirectWithMessage(
                    'error',
                    'Invalid template file type.'
                );
            }


            /*
            Generate unique filename
            */

            $newFileName =
                'template_' .
                time() .
                '_' .
                bin2hex(random_bytes(4)) .
                '.' .
                $extension;


            $destination = $uploadDir . $newFileName;


            if (!move_uploaded_file(
                $_FILES['template_file']['tmp_name'],
                $destination
            )) {

                redirectWithMessage(
                    'error',
                    'Failed to save the template file.'
                );
            }


            $templateFile =
                'uploads/document_templates/' .
                $newFileName;
        }


        /* ---------------------------------------------
           INSERT
        --------------------------------------------- */

        $session = $client->startSession();
        $session->startTransaction();
        try {
            $requirementsColl->insertOne([
                'requirement_name' => $requirementName,
                'description'      => $description,
                'deadline'         => $deadline,
                'template_file'    => $templateFile,
                'is_required'      => $isRequired,
                'status'           => 'active',
                'created_at'       => new MongoDB\BSON\UTCDateTime(),
                'updated_at'       => new MongoDB\BSON\UTCDateTime(),
                'created_by'       => getAdminName()
            ], ['session' => $session]);

            logDocumentRequirementActivity(
                'Add',
                'Added document requirement: ' . $requirementName . '.',
                $requirementName,
                $session
            );
            $session->commitTransaction();
        } catch (Throwable $writeError) {
            $session->abortTransaction();
            throw $writeError;
        }


        redirectWithMessage(
            'success',
            'Document requirement added successfully.'
        );


    } catch (Throwable $e) {

        error_log(
            "Add requirement error: " .
            $e->getMessage()
        );

        redirectWithMessage(
            'error',
            'Unable to add the document requirement.'
        );
    }
}


/* =========================================================
   UPDATE REQUIREMENT
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'update_requirement') {

    try {

        $requirementId = $_POST['requirement_id'] ?? '';

        $requirementName =
            cleanString($_POST['requirement_name'] ?? '');

        $description =
            cleanString($_POST['description'] ?? '');

        $deadline =
            trim($_POST['deadline'] ?? '');

        $isRequired =
            isset($_POST['is_required']) ? 1 : 0;


        if ($requirementId === '') {
            redirectWithMessage(
                'error',
                'Invalid requirement.'
            );
        }


        if ($requirementName === '') {
            redirectWithMessage(
                'error',
                'Please enter a requirement name.'
            );
        }

        if (!isValidDeadline($deadline)) {
            redirectWithMessage('error', 'Please enter a valid deadline.');
        }


        try {

            $objectId =
                new MongoDB\BSON\ObjectId($requirementId);

        } catch (Throwable $e) {

            redirectWithMessage(
                'error',
                'Invalid requirement ID.'
            );
        }


        $requirement =
            $requirementsColl->findOne([
                '_id' => $objectId
            ]);


        if (!$requirement) {

            redirectWithMessage(
                'error',
                'Requirement not found.'
            );
        }


        /* ---------------------------------------------
           DUPLICATE NAME CHECK
        --------------------------------------------- */

        $duplicate =
            $requirementsColl->findOne([
                'requirement_name' => $requirementName,
                '_id' => ['$ne' => $objectId]
            ]);


        if ($duplicate) {

            redirectWithMessage(
                'error',
                'Another requirement already uses this name.'
            );
        }


        $updateData = [
            'requirement_name' => $requirementName,
            'description'      => $description,
            'deadline'         => $deadline,
            'is_required'      => $isRequired,
            'updated_at'       => new MongoDB\BSON\UTCDateTime()
        ];


        /* ---------------------------------------------
           NEW TEMPLATE
        --------------------------------------------- */

        if (
            isset($_FILES['template_file']) &&
            $_FILES['template_file']['error'] !== UPLOAD_ERR_NO_FILE
        ) {

            if ($_FILES['template_file']['error'] !== UPLOAD_ERR_OK) {

                redirectWithMessage(
                    'error',
                    'The new template file could not be uploaded.'
                );
            }


            $originalName =
                safeFileName($_FILES['template_file']['name']);

            $extension =
                strtolower(
                    pathinfo(
                        $originalName,
                        PATHINFO_EXTENSION
                    )
                );


            $allowedExtensions = [
                'pdf',
                'doc',
                'docx',
                'jpg',
                'jpeg',
                'png'
            ];


            if (!in_array(
                $extension,
                $allowedExtensions,
                true
            )) {

                redirectWithMessage(
                    'error',
                    'Invalid template file type.'
                );
            }


            $newFileName =
                'template_' .
                time() .
                '_' .
                bin2hex(random_bytes(4)) .
                '.' .
                $extension;


            $destination =
                $uploadDir . $newFileName;


            if (!move_uploaded_file(
                $_FILES['template_file']['tmp_name'],
                $destination
            )) {

                redirectWithMessage(
                    'error',
                    'Failed to save the new template.'
                );
            }


            /*
            Delete old template if it exists
            */

            $oldTemplate =
                (string)($requirement['template_file'] ?? '');


            if ($oldTemplate !== '') {

                $oldPath =
                    __DIR__ . '/' . ltrim(
                        $oldTemplate,
                        '/'
                    );

                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }


            $updateData['template_file'] =
                'uploads/document_templates/' .
                $newFileName;
        }


        $session = $client->startSession();
        $session->startTransaction();
        try {
            $updateResult = $requirementsColl->updateOne(
                ['_id' => $objectId],
                ['$set' => $updateData],
                ['session' => $session]
            );
            if ($updateResult->getMatchedCount() !== 1) {
                throw new RuntimeException('The document requirement was not found during update.');
            }

            logDocumentRequirementActivity(
                'Edit',
                'Updated document requirement: ' . $requirementName . '.',
                $requirementName,
                $session
            );
            $session->commitTransaction();
        } catch (Throwable $writeError) {
            $session->abortTransaction();
            throw $writeError;
        }


        redirectWithMessage(
            'success',
            'Document requirement updated successfully.'
        );


    } catch (Throwable $e) {

        error_log(
            "Update requirement error: " .
            $e->getMessage()
        );

        redirectWithMessage(
            'error',
            'Unable to update the document requirement.'
        );
    }
}


/* =========================================================
   TOGGLE STATUS
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'toggle_requirement') {

    try {

        $requirementId =
            $_POST['requirement_id'] ?? '';


        if ($requirementId === '') {
            redirectWithMessage(
                'error',
                'Invalid requirement.'
            );
        }


        $objectId =
            new MongoDB\BSON\ObjectId($requirementId);


        $requirement =
            $requirementsColl->findOne([
                '_id' => $objectId
            ]);


        if (!$requirement) {

            redirectWithMessage(
                'error',
                'Requirement not found.'
            );
        }


        $currentStatus =
            strtolower(
                (string)(
                    $requirement['status']
                    ?? 'active'
                )
            );


        $newStatus =
            $currentStatus === 'active'
                ? 'inactive'
                : 'active';


        $session = $client->startSession();
        $session->startTransaction();
        try {
            $updateResult = $requirementsColl->updateOne(
                ['_id' => $objectId],
                [
                    '$set' => [
                        'status' => $newStatus,
                        'updated_at' =>
                            new MongoDB\BSON\UTCDateTime()
                    ]
                ],
                ['session' => $session]
            );
            if ($updateResult->getMatchedCount() !== 1) {
                throw new RuntimeException('The document requirement was not found during status update.');
            }

            logDocumentRequirementActivity(
                'Edit',
                'Changed document requirement status to ' . $newStatus . ': ' . (string)($requirement['requirement_name'] ?? 'Requirement') . '.',
                (string)($requirement['requirement_name'] ?? 'Requirement'),
                $session
            );
            $session->commitTransaction();
        } catch (Throwable $writeError) {
            $session->abortTransaction();
            throw $writeError;
        }


        redirectWithMessage(
            'success',
            'Requirement status updated.'
        );


    } catch (Throwable $e) {

        error_log(
            "Toggle requirement error: " .
            $e->getMessage()
        );

        redirectWithMessage(
            'error',
            'Unable to change requirement status.'
        );
    }
}


/* =========================================================
   DELETE REQUIREMENT
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'delete_requirement') {

    try {

        $requirementId =
            $_POST['requirement_id'] ?? '';


        if ($requirementId === '') {

            redirectWithMessage(
                'error',
                'Invalid requirement.'
            );
        }


        $objectId =
            new MongoDB\BSON\ObjectId($requirementId);


        $requirement =
            $requirementsColl->findOne([
                '_id' => $objectId
            ]);


        if (!$requirement) {

            redirectWithMessage(
                'error',
                'Requirement not found.'
            );
        }


        $template =
            (string)($requirement['template_file'] ?? '');

        $requirementName = (string)($requirement['requirement_name'] ?? 'Requirement');
        $session = $client->startSession();
        $session->startTransaction();
        try {
            $deleteResult = $requirementsColl->deleteOne(
                ['_id' => $objectId],
                ['session' => $session]
            );
            if ($deleteResult->getDeletedCount() !== 1) {
                throw new RuntimeException('The document requirement was not found during deletion.');
            }

            logDocumentRequirementActivity(
                'Delete',
                'Deleted document requirement: ' . $requirementName . '.',
                $requirementName,
                $session
            );
            $session->commitTransaction();
        } catch (Throwable $writeError) {
            $session->abortTransaction();
            throw $writeError;
        }

        if ($template !== '') {
            $templatePath = __DIR__ . '/' . ltrim($template, '/');
            if (is_file($templatePath)) {
                @unlink($templatePath);
            }
        }


        /*
        NOTE:
        Student submissions are NOT deleted.
        This prevents accidental loss of
        previously uploaded documents.
        */


        redirectWithMessage(
            'success',
            'Document requirement deleted successfully.'
        );


    } catch (Throwable $e) {

        error_log(
            "Delete requirement error: " .
            $e->getMessage()
        );

        redirectWithMessage(
            'error',
            'Unable to delete the document requirement.'
        );
    }
}


/* =========================================================
   LOAD REQUIREMENTS
========================================================= */

try {

    $requirementsCursor =
        $requirementsColl->find(
            [],
            [
                'sort' => [
                    'created_at' => -1
                ]
            ]
        );

    $requirements = [];

    foreach ($requirementsCursor as $requirement) {
        $requirements[] = $requirement;
    }

} catch (Throwable $e) {

    error_log(
        "Load requirements error: " .
        $e->getMessage()
    );

    $requirements = [];
}


/* =========================================================
   ACTIVE REQUIRED REQUIREMENTS
========================================================= */

$activeRequiredRequirements = [];

foreach ($requirements as $requirement) {

    $status =
        strtolower(
            (string)(
                $requirement['status']
                ?? 'active'
            )
        );

    $required =
        (int)(
            $requirement['is_required']
            ?? 0
        );


    if (
        $status === 'active' &&
        $required === 1
    ) {

        $activeRequiredRequirements[] =
            $requirement;
    }
}


/* =========================================================
   STUDENT DOCUMENT COMPLETION
========================================================= */

try {

    $studentsCursor =
        $studentsColl->find(
            [],
            [
                'projection' => [
                    'student_id' => 1,
                    'documents_complete' => 1
                ]
            ]
        );


    foreach ($studentsCursor as $student) {

        $studentId =
            (string)(
                $student['student_id']
                ?? ''
            );


        if ($studentId === '') {
            continue;
        }


        /*
        -----------------------------------------------------
        NEW DYNAMIC DOCUMENT SYSTEM
        -----------------------------------------------------
        */

        if (count($activeRequiredRequirements) > 0) {

            $completedCount = 0;

            foreach ($activeRequiredRequirements as $requirement) {

                $requirementId =
                    (string)$requirement['_id'];


                $uploaded =
                    $studentDocsColl->findOne([
                        'student_id' =>
                            $studentId,

                        'requirement_id' =>
                            $requirementId
                    ]);

                if (
                    !$uploaded ||
                    empty($uploaded['file_path'] ?? '')
                ) {
                    $uploaded = $documentsColl->findOne([
                        'student_id' => $studentId,
                        'record_type' => 'requirement_submission',
                        'requirement_id' => $requirementId
                    ]);
                }


                if (
                    $uploaded &&
                    !empty(
                        $uploaded['file_path']
                        ?? ''
                    )
                ) {

                    $completedCount++;
                }
            }


            $isComplete =
                $completedCount ===
                count($activeRequiredRequirements);

        } else {

            /*
            -------------------------------------------------
            FALLBACK TO OLD FOUR DOCUMENT SYSTEM
            -------------------------------------------------
            */

            $doc =
                $documentsColl->findOne([
                    'student_id' => $studentId,
                    'record_type' => ['$ne' => 'requirement_submission']
                ]);


            $isComplete = false;


            if ($doc) {

                $reg =
                    trim(
                        (string)(
                            $doc['reg_form']
                            ?? ''
                        )
                    );

                $cv =
                    trim(
                        (string)(
                            $doc['cv']
                            ?? ''
                        )
                    );

                $mou =
                    trim(
                        (string)(
                            $doc['mou']
                            ?? ''
                        )
                    );

                $endorsement =
                    trim(
                        (string)(
                            $doc['endorsement']
                            ?? ''
                        )
                    );


                $isComplete =
                    (
                        $reg !== '' &&
                        $cv !== '' &&
                        $mou !== '' &&
                        $endorsement !== ''
                    );
            }
        }


        $newValue =
            $isComplete ? 1 : 0;


        $oldValue =
            $student['documents_complete']
            ?? null;


        if ($oldValue !== $newValue) {

            $studentsColl->updateOne(
                [
                    'student_id' =>
                        $studentId
                ],
                [
                    '$set' => [
                        'documents_complete' =>
                            $newValue,

                        'documents_checked_at' =>
                            new MongoDB\BSON\UTCDateTime()
                    ]
                ]
            );
        }
    }

} catch (Throwable $e) {

    error_log(
        "Document completion update error: " .
        $e->getMessage()
    );
}


/* =========================================================
   STATISTICS
========================================================= */

try {
    $activeRequirements =
        (int)$requirementsColl->countDocuments([
            'status' => 'active'
        ]);


    $requiredRequirements =
        (int)$requirementsColl->countDocuments([
            'status' => 'active',
            'is_required' => 1
        ]);


} catch (Throwable $e) {
    $activeRequirements = 0;
    $requiredRequirements = 0;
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

<title>OJTRACK - Assigned Documents</title>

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

    --green-soft: #eaf7ed;

    --text: #0f172a;
    --muted: #6b7280;

    --white: #ffffff;

    --danger: #dc2626;
    --danger-soft: #fee2e2;

    --warning: #d97706;
    --warning-soft: #fff7ed;

    --border: #e5e7eb;

    --page:
        linear-gradient(
            180deg,
            #ecf8f0,
            #f7fbfb
        );
}

body {

    background: var(--page);

    min-height: 100vh;

    color: var(--text);
}


/* =========================================================
   MAIN
========================================================= */

.main {

    margin-left: 260px;

    width:
        calc(100% - 260px);

    padding: 24px 24px 110px;
}


/* =========================================================
   HEADER
========================================================= */

.header {

    background: var(--white);

    border-radius: 16px;

    padding: 20px 22px;

    margin-bottom: 20px;

    display: flex;

    justify-content:
        space-between;

    align-items:
        center;

    gap: 20px;

    box-shadow:
        0 8px 25px
        rgba(20,82,20,0.08);
}

.header-left h1 {

    color: var(--green-dark);

    font-size: 23px;

    font-weight: 800;
}

.header-left p {

    margin-top: 5px;

    color: var(--muted);

    font-size: 14px;
}


/* =========================================================
   ADD BUTTON
========================================================= */

.add-btn {

    border: none;

    background:
        linear-gradient(
            135deg,
            var(--green-dark),
            var(--green-light)
        );

    color: white;

    padding:
        12px 18px;

    border-radius: 11px;

    cursor: pointer;

    font-size: 14px;

    font-weight: 800;

    display: inline-flex;

    align-items: center;

    gap: 9px;

    box-shadow:
        0 8px 18px
        rgba(20,82,20,0.18);

    transition: 0.25s;
}

.add-btn:hover {

    transform:
        translateY(-2px);

    box-shadow:
        0 12px 24px
        rgba(20,82,20,0.25);
}

.add-btn:focus-visible {

    outline: 3px solid rgba(57,181,74,0.45);

    outline-offset: 3px;
}


/* =========================================================
   STAT CARDS
========================================================= */

.stats {

    display: grid;

    grid-template-columns:
        repeat(
            2,
            minmax(180px,1fr)
        );

    gap: 18px;

    margin-bottom: 20px;
}

.stat-card {

    position: relative;

    overflow: hidden;

    background: white;

    border-radius: 15px;

    padding: 20px;

    box-shadow:
        0 8px 25px
        rgba(20,82,20,0.07);
}

.stat-card::before {

    content: "";

    position: absolute;

    left: 0;

    top: 0;

    width: 100%;

    height: 5px;

    background:
        linear-gradient(
            90deg,
            var(--green-dark),
            var(--green-light)
        );
}

.stat-icon {

    width: 42px;

    height: 42px;

    border-radius: 11px;

    display: flex;

    align-items: center;

    justify-content: center;

    background: var(--green-soft);

    color: var(--green-dark);

    margin-bottom: 12px;

    font-size: 18px;
}

.stat-card h3 {

    color: var(--muted);

    font-size: 13px;

    margin-bottom: 5px;
}

.stat-card strong {

    font-size: 28px;

    color: var(--text);

    font-weight: 850;
}


/* =========================================================
   REQUIREMENTS CARD
========================================================= */

.panel {

    background: white;

    border-radius: 16px;

    box-shadow:
        0 8px 25px
        rgba(20,82,20,0.07);

    overflow: visible;
}

.panel-header {

    padding: 18px 20px;

    border-bottom:
        1px solid var(--border);

    display: flex;

    justify-content:
        space-between;

    align-items: center;

    gap: 15px;
}

.panel-header h2 {

    color: var(--green-dark);

    font-size: 17px;
}

.panel-header p {

    color: var(--muted);

    font-size: 13px;

    margin-top: 3px;
}

.requirement-sticky-action {
    position: static;
    display: flex;
    justify-content: flex-end;
    padding: 12px 20px 0;
    pointer-events: none;
}

.requirement-sticky-action .add-btn {
    position: fixed;
    right: 24px;
    bottom: 24px;
    z-index: 100;
    pointer-events: auto;
}

.requirement-toolbar {
    display: grid;
    grid-template-columns: minmax(220px, 1.6fr) repeat(3, minmax(140px, 1fr));
    align-items: end;
    gap: 10px;
    padding: 16px 20px;
}

.requirement-toolbar-field {
    display: grid;
    gap: 6px;
    min-width: 0;
}

.requirement-toolbar-field label {
    color: var(--muted);
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
}

.requirement-toolbar-field input,
.requirement-toolbar-field select {
    width: 100%;
    min-height: 40px;
    padding: 0 10px;
    border: 1px solid #cbd9cb;
    border-radius: 8px;
    color: var(--text);
    background: #fff;
    font: inherit;
    font-size: 12px;
}

.requirement-toolbar-field input:focus,
.requirement-toolbar-field select:focus {
    outline: 2px solid rgba(31,122,31,.3);
    border-color: var(--green);
}

.requirement-results {
    padding: 0 20px 10px;
    color: var(--muted);
    font-size: 12px;
}

.requirement-no-matches {
    padding: 30px 15px;
    color: var(--muted);
    text-align: center;
}


/* =========================================================
   TABLE
========================================================= */

.table-wrapper {

    overflow-x: auto;
}

table {

    width: 100%;

    border-collapse:
        collapse;

    min-width: 950px;
}

thead th {

    background:
        linear-gradient(
            135deg,
            var(--green-dark),
            var(--green)
        );

    color: white;

    padding: 13px 15px;

    text-align: left;

    font-size: 13px;

    font-weight: 800;
}

tbody td {

    padding: 15px;

    border-bottom:
        1px solid #eef2f3;

    font-size: 14px;

    vertical-align: middle;
}

tbody tr {

    transition: 0.2s;
}

tbody tr:hover {

    background:
        #f5fff6;
}


/* =========================================================
   REQUIREMENT NAME
========================================================= */

.req-name {

    font-weight: 800;

    color: var(--text);

    margin-bottom: 4px;
}

.req-description {

    color: var(--muted);

    font-size: 12px;

    max-width: 300px;

    line-height: 1.4;
}


/* =========================================================
   BADGES
========================================================= */

.badge {

    display: inline-flex;

    align-items: center;

    gap: 6px;

    padding:
        6px 10px;

    border-radius: 999px;

    font-size: 12px;

    font-weight: 800;
}

.badge-required {

    background:
        #ecfdf5;

    color:
        #047857;
}

.badge-optional {

    background:
        #f3f4f6;

    color:
        #4b5563;
}

.badge-active {

    background:
        #dcfce7;

    color:
        #166534;
}

.badge-inactive {

    background:
        #fee2e2;

    color:
        #991b1b;
}


/* =========================================================
   TEMPLATE
========================================================= */

.template-link {

    display: inline-flex;

    align-items: center;

    gap: 7px;

    text-decoration: none;

    color: var(--green-dark);

    font-weight: 750;

    font-size: 13px;
}

.template-link:hover {

    text-decoration:
        underline;
}

.no-template {

    color: #9ca3af;

    font-size: 13px;
}


/* =========================================================
   ACTION BUTTONS
========================================================= */

.actions {

    display: flex;

    align-items: center;

    gap: 7px;

    flex-wrap: wrap;
}

.action-btn {

    border: none;

    border-radius: 9px;

    width: 38px;
    height: 38px;
    padding: 0;

    cursor: pointer;

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 5px;

    font-size: 12px;

    font-weight: 800;

    transition: 0.2s;
}

.edit-btn {

    background:
        #eaf7ed;

    color:
        var(--green-dark);
}

.edit-btn:hover {

    background:
        #d8f0dc;
}

.toggle-btn {

    background:
        #fff7ed;

    color:
        #b45309;
}

.delete-btn {

    background:
        var(--danger-soft);

    color:
        var(--danger);
}

.action-btn:hover {

    transform:
        translateY(-1px);
}

.action-btn:focus-visible {
    outline: 3px solid rgba(57,181,74,0.45);
    outline-offset: 2px;
}

.action-btn i {
    font-size: 14px;
}

/* =========================================================
   EMPTY
========================================================= */

.empty {

    text-align: center;

    padding: 55px 20px;

    color: var(--muted);
}

.empty i {

    font-size: 42px;

    color:
        #a7d9ae;

    margin-bottom: 13px;
}

.empty h3 {

    color:
        var(--green-dark);

    margin-bottom: 6px;
}


/* =========================================================
   MODAL
========================================================= */

.modal {

    display: none;

    position: fixed;

    inset: 0;

    z-index: 9999;

    background:
        rgba(15,23,42,0.55);

    padding: 25px;

    align-items: center;

    justify-content: center;

    backdrop-filter:
        blur(3px);
}

.modal.show {

    display: flex;
}

.modal-box {

    width: 100%;

    max-width: 620px;

    max-height:
        90vh;

    overflow-y: auto;

    overscroll-behavior: contain;

    scroll-behavior: smooth;

    scrollbar-gutter: stable;

    scrollbar-width: thin;

    scrollbar-color: #1f7a1f #e8f1e8;

    background: white;

    border-radius: 17px;

    box-shadow:
        0 25px 60px
        rgba(0,0,0,0.2);

    animation:
        modalIn 0.2s ease;
}

.modal-box::-webkit-scrollbar {

    width: 12px;

}

.modal-box::-webkit-scrollbar-track {

    margin: 9px 0;

    border-radius: 999px;

    background: #e8f1e8;

}

.modal-box::-webkit-scrollbar-thumb {

    min-height: 42px;

    border: 3px solid #e8f1e8;

    border-radius: 999px;

    background: linear-gradient(180deg, #39a84a, #145214);

    transition: background .2s ease, border-color .2s ease;

}

.modal-box::-webkit-scrollbar-thumb:hover {

    border-color: #d8ead8;

    background: linear-gradient(180deg, #4bc65c, #1f7a1f);

}

.modal-box::-webkit-scrollbar-thumb:active {

    background: #104510;

}

@keyframes modalIn {

    from {

        opacity: 0;

        transform:
            translateY(15px)
            scale(0.98);
    }

    to {

        opacity: 1;

        transform:
            translateY(0)
            scale(1);
    }
}

.modal-header {

    position: sticky;

    top: 0;

    z-index: 2;

    padding:
        18px 20px;

    display: flex;

    align-items: center;

    justify-content:
        space-between;

    border-bottom:
        1px solid var(--border);
}

.modal-header h2 {

    color:
        var(--green-dark);

    font-size: 18px;
}

.close-btn {

    width: 36px;

    height: 36px;

    border: none;

    border-radius: 9px;

    background:
        #f3f4f6;

    color:
        #374151;

    cursor: pointer;

    font-size: 17px;
}

.close-btn:hover {

    background:
        #e5e7eb;
}

.modal-body {

    padding: 20px;
}


/* =========================================================
   FORM
========================================================= */

.form-group {

    margin-bottom: 17px;
}

.form-group label {

    display: block;

    font-size: 13px;

    font-weight: 800;

    color:
        #374151;

    margin-bottom: 7px;
}

.form-group label span {

    color:
        #dc2626;
}

.form-control {

    width: 100%;

    border:
        1px solid #d1d5db;

    border-radius: 10px;

    padding:
        11px 12px;

    font-size: 14px;

    outline: none;

    background: white;

    transition: 0.2s;
}

.form-control:focus {

    border-color:
        var(--green);

    box-shadow:
        0 0 0 3px
        rgba(31,122,31,0.10);
}

textarea.form-control {

    min-height: 100px;

    resize: vertical;
}


/* =========================================================
   CHECKBOX
========================================================= */

.checkbox-row {

    display: flex;

    align-items: center;

    gap: 9px;

    padding:
        11px 13px;

    border-radius: 10px;

    background:
        #f7faf7;

    border:
        1px solid #e5eee6;

    cursor: pointer;
}

.checkbox-row input {

    width: 17px;

    height: 17px;

    accent-color:
        var(--green);
}

.checkbox-row span {

    font-size: 13px;

    font-weight: 700;

    color:
        #374151;
}


/* =========================================================
   FILE INPUT
========================================================= */

.file-help {

    margin-top: 6px;

    font-size: 11px;

    color:
        var(--muted);

    line-height: 1.5;
}


/* =========================================================
   FORM BUTTONS
========================================================= */

.modal-footer {

    position: sticky;

    bottom: 0;

    z-index: 2;

    background: white;

    padding:
        15px 20px;

    border-top:
        1px solid var(--border);

    box-shadow: 0 -6px 16px rgba(15, 23, 42, 0.04);

    display: flex;

    justify-content:
        flex-end;

    gap: 10px;
}

.cancel-btn,
.save-btn {

    border: none;

    border-radius: 10px;

    padding:
        10px 16px;

    cursor: pointer;

    font-weight: 800;

    font-size: 13px;
}

.cancel-btn {

    background:
        #f3f4f6;

    color:
        #374151;
}

.save-btn {

    background:
        linear-gradient(
            135deg,
            var(--green-dark),
            var(--green-light)
        );

    color: white;
}


/* =========================================================
   ALERT
========================================================= */

.alert {

    position: fixed;

    right: 25px;

    top: 25px;

    z-index: 10000;

    max-width: 380px;

    padding:
        14px 17px;

    border-radius: 12px;

    display: flex;

    align-items: center;

    gap: 10px;

    box-shadow:
        0 12px 30px
        rgba(0,0,0,0.12);

    font-size: 13px;

    font-weight: 750;

    animation:
        alertIn 0.25s ease;
}

.alert-success {

    background:
        #ecfdf5;

    color:
        #047857;

    border:
        1px solid #a7f3d0;
}

.alert-error {

    background:
        #fef2f2;

    color:
        #b91c1c;

    border:
        1px solid #fecaca;
}

@keyframes alertIn {

    from {

        opacity: 0;

        transform:
            translateX(20px);
    }

    to {

        opacity: 1;

        transform:
            translateX(0);
    }
}


/* =========================================================
   RESPONSIVE
========================================================= */

@media (max-width: 1100px) {

    .stats {

        grid-template-columns:
            repeat(2, 1fr);
    }
}


@media (max-width: 850px) {

    .main {

        margin-left: 0;

        width: 100%;

        padding: 15px 15px 110px;
    }

    .header {

        flex-direction:
            column;

        align-items:
            flex-start;
    }

    .add-btn {

        width: 100%;

        justify-content:
            center;

    }

    .requirement-sticky-action .add-btn {
        width: auto;
        max-width: calc(100vw - 30px);
        right: 15px;
        bottom: 15px;
    }

    .panel-header {

        flex-direction: column;

        align-items: stretch;

    }

    .requirement-toolbar {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

}


@media (max-width: 550px) {

    .stats {

        grid-template-columns:
            1fr;
    }

    .requirement-toolbar {
        grid-template-columns: 1fr;
        padding: 14px;
    }

    .modal {

        padding: 12px;
    }

    .modal-box {

        max-height:
            95vh;
    }
}

</style>

</head>


<body>


<?php
/*
=========================================================
    SIDEBAR
=========================================================
*/

if (isset($_SESSION['superadmin'])) {
    include __DIR__ . "/../superadmin_sidebar.php";
} else {
    include __DIR__ . "/admin_sidebar.php";
}
?>


<div class="main">


    <!-- =====================================================
         HEADER
    ====================================================== -->

    <div class="header">

        <div class="header-left">

            <h1>
                <i class="fa-solid fa-file-circle-check"></i>
                Assigned Documents
            </h1>

            <p>
                Manage the OJT documents that students are
                required to upload.
            </p>

        </div>


    </div>



    <!-- =====================================================
         ALERT
    ====================================================== -->

    <?php if ($message !== ''): ?>

        <div
            class="alert
            <?= $messageType === 'success'
                ? 'alert-success'
                : 'alert-error'
            ?>"
            id="pageAlert"
        >

            <i class="fa-solid
                <?= $messageType === 'success'
                    ? 'fa-circle-check'
                    : 'fa-circle-exclamation'
                ?>">
            </i>

            <?= htmlspecialchars($message) ?>

        </div>

    <?php endif; ?>



    <!-- =====================================================
         STATISTICS
    ====================================================== -->

    <div class="stats">


        <div class="stat-card">

            <div class="stat-icon">

                <i class="fa-solid fa-file-lines"></i>

            </div>

            <h3>
                Active Requirements
            </h3>

            <strong>
                <?= number_format($activeRequirements) ?>
            </strong>

        </div>



        <div class="stat-card">

            <div class="stat-icon">

                <i class="fa-solid fa-asterisk"></i>

            </div>

            <h3>
                Required Documents
            </h3>

            <strong>
                <?= number_format($requiredRequirements) ?>
            </strong>

        </div>


    </div>



    <!-- =====================================================
         REQUIREMENTS
    ====================================================== -->

    <div class="panel">


        <div class="panel-header">

            <div>

                <h2>
                    <i class="fa-solid fa-folder-open"></i>
                    Available OJT Requirements
                </h2>

                <p>
                    These requirements can be changed without
                    modifying the source code.
                </p>

            </div>

        </div>

        <div class="requirement-sticky-action">
            <button
                type="button"
                class="add-btn"
                onclick="openAddModal()"
            >
                <i class="fa-solid fa-plus" aria-hidden="true"></i>
                Add Document Requirement
            </button>
        </div>

        <div class="requirement-toolbar" role="group" aria-label="Filter document requirements">
            <div class="requirement-toolbar-field">
                <label for="requirementSearch">Search requirements</label>
                <input id="requirementSearch" type="search" placeholder="Name or description">
            </div>
            <div class="requirement-toolbar-field">
                <label for="requirementStatusFilter">Status</label>
                <select id="requirementStatusFilter">
                    <option value="">All statuses</option>
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                </select>
            </div>
            <div class="requirement-toolbar-field">
                <label for="requirementTypeFilter">Type</label>
                <select id="requirementTypeFilter">
                    <option value="">All types</option>
                    <option value="required">Required</option>
                    <option value="optional">Optional</option>
                </select>
            </div>
            <div class="requirement-toolbar-field">
                <label for="requirementSort">Sort by</label>
                <select id="requirementSort">
                    <option value="name">Name A to Z</option>
                    <option value="deadline">Deadline soonest</option>
                    <option value="type">Required first</option>
                </select>
            </div>
        </div>
        <p class="requirement-results" id="requirementResults" role="status" aria-live="polite">
            Showing <?= count($requirements) ?> of <?= count($requirements) ?> requirements
        </p>

        <div class="table-wrapper">

            <?php if (count($requirements) > 0): ?>

                <table id="requirementsTable">

                    <thead>

                        <tr>

                            <th>
                                Document Requirement
                            </th>

                            <th>
                                Type
                            </th>

                            <th>
                                Deadline
                            </th>

                            <th>
                                Status
                            </th>

                            <th>
                                Created
                            </th>

                            <th>
                                Actions
                            </th>

                        </tr>

                    </thead>


                    <tbody id="requirementsTableBody">

                    <?php foreach ($requirements as $requirement): ?>


                        <?php

                        $requirementId =
                            (string)$requirement['_id'];

                        $requirementName =
                            (string)(
                                $requirement['requirement_name']
                                ?? ''
                            );

                        $description =
                            (string)(
                                $requirement['description']
                                ?? ''
                            );

                        $status =
                            strtolower(
                                (string)(
                                    $requirement['status']
                                    ?? 'active'
                                )
                            );

                        $isRequired =
                            (int)(
                                $requirement['is_required']
                                ?? 0
                            );

                        $createdAt =
                            $requirement['created_at']
                            ?? null;

                        $createdText = '—';

                        if ($createdAt instanceof MongoDB\BSON\UTCDateTime) {

                            $createdText =
                                $createdAt
                                    ->toDateTime()
                                    ->format(
                                        'M d, Y'
                                    );
                        }

                        $deadline =
                            trim((string)($requirement['deadline'] ?? ''));
                        $deadlineText = formatRequirementDeadline($deadline);

                        ?>


                        <tr
                            data-requirement-row
                            data-requirement-search="<?= htmlspecialchars($requirementName . ' ' . $description, ENT_QUOTES, 'UTF-8') ?>"
                            data-requirement-name="<?= htmlspecialchars($requirementName, ENT_QUOTES, 'UTF-8') ?>"
                            data-requirement-status="<?= $status === 'active' ? 'active' : 'inactive' ?>"
                            data-requirement-type="<?= $isRequired ? 'required' : 'optional' ?>"
                            data-requirement-deadline="<?= htmlspecialchars($deadline, ENT_QUOTES, 'UTF-8') ?>"
                        >


                            <!-- REQUIREMENT -->

                            <td>

                                <div class="req-name">

                                    <?= htmlspecialchars(
                                        $requirementName
                                    ) ?>

                                </div>


                                <?php if ($description !== ''): ?>

                                    <div class="req-description">

                                        <?= htmlspecialchars(
                                            $description
                                        ) ?>

                                    </div>

                                <?php else: ?>

                                    <div class="req-description">
                                        No description provided.
                                    </div>

                                <?php endif; ?>

                            </td>



                            <!-- TYPE -->

                            <td>

                                <?php if ($isRequired): ?>

                                    <span
                                        class="badge badge-required"
                                    >

                                        <i class="fa-solid fa-star"></i>

                                        Required

                                    </span>

                                <?php else: ?>

                                    <span
                                        class="badge badge-optional"
                                    >

                                        <i class="fa-regular fa-star"></i>

                                        Optional

                                    </span>

                                <?php endif; ?>

                            </td>



                            <!-- DEADLINE -->

                            <td>

                                <span class="small-muted">
                                    <?= htmlspecialchars($deadlineText) ?>
                                </span>

                            </td>



                            <!-- STATUS -->

                            <td>

                                <?php if ($status === 'active'): ?>

                                    <span
                                        class="badge badge-active"
                                    >

                                        <i class="fa-solid fa-circle"></i>

                                        Active

                                    </span>

                                <?php else: ?>

                                    <span
                                        class="badge badge-inactive"
                                    >

                                        <i class="fa-solid fa-circle"></i>

                                        Inactive

                                    </span>

                                <?php endif; ?>

                            </td>



                            <!-- CREATED -->

                            <td>

                                <span
                                    class="small-muted"
                                >

                                    <?= htmlspecialchars(
                                        $createdText
                                    ) ?>

                                </span>

                            </td>



                            <!-- ACTIONS -->

                            <td>

                                <div class="actions">


                                    <!-- EDIT -->

                                    <button
                                        type="button"
                                        class="action-btn edit-btn"
                                        aria-label="Edit <?= htmlspecialchars($requirementName, ENT_QUOTES, 'UTF-8') ?>"
                                        title="Edit requirement"
                                        onclick='openEditModal(
                                            <?= json_encode(
                                                $requirementId
                                            ) ?>,
                                            <?= json_encode(
                                                $requirementName
                                            ) ?>,
                                            <?= json_encode(
                                                $description
                                            ) ?>,
                                            <?= json_encode(
                                                $isRequired
                                            ) ?>,
                                            <?= json_encode(
                                                $deadline
                                            ) ?>
                                        )'
                                    >

                                        <i class="fa-solid fa-pen"></i>
                                    </button>



                                    <!-- TOGGLE -->

                                    <form
                                        method="POST"
                                        style="display:inline;"
                                        onsubmit="
                                            return confirm(
                                                'Are you sure you want to change this requirement status?'
                                            );
                                        "
                                    >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="toggle_requirement"
                                        >

                                        <input
                                            type="hidden"
                                            name="requirement_id"
                                            value="<?= htmlspecialchars(
                                                $requirementId
                                            ) ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="action-btn toggle-btn"
                                            aria-label="<?= $status === 'active' ? 'Disable' : 'Enable' ?> <?= htmlspecialchars($requirementName, ENT_QUOTES, 'UTF-8') ?>"
                                            title="<?= $status === 'active' ? 'Disable' : 'Enable' ?> requirement"
                                        >

                                            <i class="fa-solid
                                                <?= $status === 'active'
                                                    ? 'fa-toggle-on'
                                                    : 'fa-toggle-off'
                                                ?>">
                                            </i>

                                        </button>

                                    </form>



                                    <!-- DELETE -->

                                    <form
                                        method="POST"
                                        style="display:inline;"
                                        onsubmit="
                                            return confirm(
                                                'Delete this requirement? Previously uploaded student files will NOT be deleted.'
                                            );
                                        "
                                    >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="delete_requirement"
                                        >

                                        <input
                                            type="hidden"
                                            name="requirement_id"
                                            value="<?= htmlspecialchars(
                                                $requirementId
                                            ) ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="action-btn delete-btn"
                                            aria-label="Delete <?= htmlspecialchars($requirementName, ENT_QUOTES, 'UTF-8') ?>"
                                            title="Delete requirement"
                                        >

                                            <i class="fa-solid fa-trash"></i>
                                        </button>

                                    </form>


                                </div>

                            </td>


                        </tr>


                    <?php endforeach; ?>

                    <tr id="requirementsNoMatches" hidden>
                        <td class="requirement-no-matches" colspan="6">No requirements match these filters.</td>
                    </tr>

                    </tbody>

                </table>

            <?php else: ?>


                <div class="empty">

                    <i class="fa-solid fa-folder-plus"></i>

                    <h3>
                        No Assigned Documents Yet
                    </h3>

                    <p>
                        Click "Add Document Requirement"
                        to create your first OJT requirement.
                    </p>

                </div>


            <?php endif; ?>

        </div>

    </div>


</div>



<!-- =========================================================
     ADD MODAL
========================================================= -->

<div
    class="modal"
    id="addModal"
    onclick="closeModalOutside(event, 'addModal')"
>

    <div class="modal-box">


        <div class="modal-header">

            <h2>

                <i class="fa-solid fa-file-circle-plus"></i>

                Add Document Requirement

            </h2>


            <button
                type="button"
                class="close-btn"
                onclick="closeModal('addModal')"
            >

                <i class="fa-solid fa-xmark"></i>

            </button>

        </div>



        <form
            method="POST"
            enctype="multipart/form-data"
        >

            <input
                type="hidden"
                name="action"
                value="add_requirement"
            >


            <div class="modal-body">


                <!-- NAME -->

                <div class="form-group">

                    <label>

                        Requirement Name
                        <span>*</span>

                    </label>

                    <input
                        type="text"
                        name="requirement_name"
                        class="form-control"
                        placeholder="Example: Medical Certificate"
                        required
                    >

                </div>



                <!-- DESCRIPTION -->

                <div class="form-group">

                    <label>
                        Description
                    </label>

                    <textarea
                        name="description"
                        class="form-control"
                        placeholder="Describe what students need to submit..."
                    ></textarea>

                </div>



                <div class="form-group">
                    <label>Deadline</label>
                    <input
                        type="datetime-local"
                        name="deadline"
                        class="form-control"
                    >
                    <div class="file-help">Leave blank if this requirement has no deadline.</div>
                </div>



                <!-- REQUIRED -->

                <div class="form-group">

                    <label class="checkbox-row">

                        <input
                            type="checkbox"
                            name="is_required"
                            value="1"
                            checked
                        >

                        <span>
                            This document is required before the
                            student can complete their OJT requirements.
                        </span>

                    </label>

                </div>



                <!-- TEMPLATE -->

                <div class="form-group">

                    <label>
                        Template / Sample File
                    </label>

                    <input
                        type="file"
                        name="template_file"
                        class="form-control"
                        accept=".pdf,.doc,.docx,.jpg,.jpeg,.png"
                    >

                    <div class="file-help">

                        Allowed:
                        PDF, DOC, DOCX, JPG, JPEG, PNG.

                        Students can use this as a reference/template.

                    </div>

                </div>


            </div>



            <div class="modal-footer">

                <button
                    type="button"
                    class="cancel-btn"
                    onclick="closeModal('addModal')"
                >

                    Cancel

                </button>


                <button
                    type="submit"
                    class="save-btn"
                >

                    <i class="fa-solid fa-floppy-disk"></i>

                    Save Requirement

                </button>

            </div>

        </form>

    </div>

</div>



<!-- =========================================================
     EDIT MODAL
========================================================= -->

<div
    class="modal"
    id="editModal"
    onclick="closeModalOutside(event, 'editModal')"
>

    <div class="modal-box">


        <div class="modal-header">

            <h2>

                <i class="fa-solid fa-pen-to-square"></i>

                Edit Document Requirement

            </h2>


            <button
                type="button"
                class="close-btn"
                onclick="closeModal('editModal')"
            >

                <i class="fa-solid fa-xmark"></i>

            </button>

        </div>



        <form
            method="POST"
            enctype="multipart/form-data"
        >

            <input
                type="hidden"
                name="action"
                value="update_requirement"
            >


            <input
                type="hidden"
                name="requirement_id"
                id="editRequirementId"
            >


            <div class="modal-body">


                <!-- NAME -->

                <div class="form-group">

                    <label>

                        Requirement Name
                        <span>*</span>

                    </label>

                    <input
                        type="text"
                        name="requirement_name"
                        id="editRequirementName"
                        class="form-control"
                        required
                    >

                </div>



                <!-- DESCRIPTION -->

                <div class="form-group">

                    <label>
                        Description
                    </label>

                    <textarea
                        name="description"
                        id="editDescription"
                        class="form-control"
                    ></textarea>

                </div>



                <div class="form-group">
                    <label>Deadline</label>
                    <input
                        type="datetime-local"
                        name="deadline"
                        id="editDeadline"
                        class="form-control"
                    >
                    <div class="file-help">Leave blank if this requirement has no deadline.</div>
                </div>



                <!-- REQUIRED -->

                <div class="form-group">

                    <label class="checkbox-row">

                        <input
                            type="checkbox"
                            name="is_required"
                            value="1"
                            id="editIsRequired"
                        >

                        <span>
                            This document is required.
                        </span>

                    </label>

                </div>



                <!-- TEMPLATE -->

                <div class="form-group">

                    <label>
                        Replace Template / Sample
                    </label>

                    <input
                        type="file"
                        name="template_file"
                        class="form-control"
                        accept=".pdf,.doc,.docx,.jpg,.jpeg,.png"
                    >

                    <div class="file-help">

                        Leave this empty if you want to keep
                        the existing template.

                    </div>

                </div>


            </div>



            <div class="modal-footer">

                <button
                    type="button"
                    class="cancel-btn"
                    onclick="closeModal('editModal')"
                >

                    Cancel

                </button>


                <button
                    type="submit"
                    class="save-btn"
                >

                    <i class="fa-solid fa-floppy-disk"></i>

                    Save Changes

                </button>

            </div>

        </form>

    </div>

</div>



<script>

/* =========================================================
   ADD MODAL
========================================================= */

function openAddModal() {

    const modal =
        document.getElementById('addModal');

    if (!modal) return;

    modal.classList.add('show');

    document.body.style.overflow = 'hidden';
}


/* =========================================================
   EDIT MODAL
========================================================= */

function openEditModal(
    id,
    name,
    description,
    required,
    deadline
) {

    document.getElementById(
        'editRequirementId'
    ).value = id;


    document.getElementById(
        'editRequirementName'
    ).value = name;


    document.getElementById(
        'editDescription'
    ).value = description;

    document.getElementById(
        'editDeadline'
    ).value = deadline.includes('T')
        ? deadline
        : (deadline ? `${deadline}T00:00` : '');


    document.getElementById(
        'editIsRequired'
    ).checked =
        Number(required) === 1;


    document.getElementById(
        'editModal'
    ).classList.add('show');


    document.body.style.overflow =
        'hidden';
}


/* =========================================================
   CLOSE MODAL
========================================================= */

function closeModal(id) {

    const modal =
        document.getElementById(id);

    if (!modal) return;

    modal.classList.remove('show');

    document.body.style.overflow = '';
}


/* =========================================================
   CLOSE WHEN CLICKING BACKDROP
========================================================= */

function closeModalOutside(
    event,
    id
) {

    if (
        event.target &&
        event.target.id === id
    ) {

        closeModal(id);
    }
}


/* =========================================================
   ESC KEY
========================================================= */

document.addEventListener(
    'keydown',
    function(event) {

        if (event.key === 'Escape') {

            closeModal('addModal');

            closeModal('editModal');
        }

    }
);


/* =========================================================
   AUTO HIDE ALERT
========================================================= */

setTimeout(
    function() {

        const alert =
            document.getElementById(
                'pageAlert'
            );

        if (alert) {

            alert.style.opacity = '0';

            alert.style.transform =
                'translateX(20px)';

            alert.style.transition =
                '0.3s';

            setTimeout(
                function() {

                    alert.remove();

                },
                300
            );
        }

    },
    4500
);

const requirementSearch = document.getElementById('requirementSearch');
const requirementStatusFilter = document.getElementById('requirementStatusFilter');
const requirementTypeFilter = document.getElementById('requirementTypeFilter');
const requirementSort = document.getElementById('requirementSort');
const requirementResults = document.getElementById('requirementResults');
const requirementsTableBody = document.getElementById('requirementsTableBody');
const requirementRows = Array.from(
    document.querySelectorAll('[data-requirement-row]')
);
const requirementsNoMatches = document.getElementById('requirementsNoMatches');

function updateRequirementsTable() {
    if (!requirementsTableBody || !requirementsNoMatches) {
        requirementResults.textContent =
            'Showing 0 of ' + requirementRows.length + ' requirements';
        return;
    }

    const query = requirementSearch.value.trim().toLocaleLowerCase();
    const selectedStatus = requirementStatusFilter.value;
    const selectedType = requirementTypeFilter.value;
    const sortKey = requirementSort.value;
    const sortedRows = requirementRows.slice().sort(function (left, right) {
        if (sortKey === 'deadline') {
            const leftDeadline = left.dataset.requirementDeadline || '9999-12-31';
            const rightDeadline = right.dataset.requirementDeadline || '9999-12-31';
            return leftDeadline.localeCompare(rightDeadline);
        }
        if (sortKey === 'type') {
            return (left.dataset.requirementType === 'required' ? 0 : 1)
                - (right.dataset.requirementType === 'required' ? 0 : 1);
        }
        return (left.dataset.requirementName || '').localeCompare(
            right.dataset.requirementName || '',
            undefined,
            { numeric: true, sensitivity: 'base' }
        );
    });

    let visibleCount = 0;
    sortedRows.forEach(function (row) {
        const matchesSearch = !query ||
            (row.dataset.requirementSearch || '').toLocaleLowerCase().includes(query);
        const matchesStatus = !selectedStatus ||
            row.dataset.requirementStatus === selectedStatus;
        const matchesType = !selectedType ||
            row.dataset.requirementType === selectedType;
        row.hidden = !(matchesSearch && matchesStatus && matchesType);
        if (!row.hidden) visibleCount++;
        requirementsTableBody.appendChild(row);
    });
    requirementsTableBody.appendChild(requirementsNoMatches);

    requirementsNoMatches.hidden = visibleCount > 0 || requirementRows.length === 0;
    requirementResults.textContent =
        'Showing ' + visibleCount + ' of ' + requirementRows.length + ' requirements';
}

requirementSearch.addEventListener('input', updateRequirementsTable);
requirementStatusFilter.addEventListener('change', updateRequirementsTable);
requirementTypeFilter.addEventListener('change', updateRequirementsTable);
requirementSort.addEventListener('change', updateRequirementsTable);
updateRequirementsTable();

</script>


</body>

</html>
```
