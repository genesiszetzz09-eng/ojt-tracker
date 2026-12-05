<?php

session_start();
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../admin_access.php';

if (!isset($_SESSION['admin'])) {
    header("Location: ../main_login.php");
    exit();
}
enforceSippCoordinatorPageAccess();

use MongoDB\BSON\ObjectId;

$id = $_POST['id'] ?? '';

if (empty($id)) {
    die("Invalid deployment ID.");
}

try {
    $objectId = new ObjectId($id);

    $deploymentsColl = $conn->selectCollection('deployments');
    $studentsColl = $conn->selectCollection('students');
    $companiesColl = $conn->selectCollection('company');

    $deployment = $deploymentsColl->findOne([
        '_id' => $objectId
    ]);

    if (!$deployment) {
        die("Deployment not found.");
    }

    if (strtolower(trim((string)($deployment['status'] ?? ''))) !== 'pending') {
        die("Only a pending deployment request can be approved.");
    }

    $studentId = isset($deployment['student_id'])
        ? (string)$deployment['student_id']
        : '';

    $companyName = isset($deployment['company_name'])
        ? (string)$deployment['company_name']
        : '';

    if ($studentId === '' || trim($companyName) === '') {
        die("The deployment request is missing the student number or company.");
    }

    $student = $studentsColl->findOne([
        '$or' => [
            ['student_id' => $studentId],
            ['student_number' => $studentId],
            ['studentId' => $studentId],
            ['studentID' => $studentId]
        ]
    ]);

    if (!$student) {
        die("Student not found.");
    }

    $documentsCompleteValue = $student['documents_complete'] ?? null;
    $documentsComplete = $documentsCompleteValue === true ||
        in_array(
            strtolower(trim((string)$documentsCompleteValue)),
            ['1', 'complete', 'completed'],
            true
        );
    if (
        strtolower(trim((string)($student['documents_approval_status'] ?? ''))) !== 'approved' ||
        !$documentsComplete
    ) {
        die("Approve the student's complete required documents before approving an OJT company.");
    }

    $companyNamePattern = '^' . preg_quote($companyName, '/') . '$';
    $companyFilter = [
        '$or' => [
            ['name' => ['$regex' => $companyNamePattern, '$options' => 'i']],
            ['company_name' => ['$regex' => $companyNamePattern, '$options' => 'i']]
        ]
    ];
    $companyExists = $companiesColl->findOne($companyFilter);
    if ($companyExists === null && ($deployment['company_submission_source'] ?? '') === 'student') {
        $companyAddress = trim((string)($deployment['company_address'] ?? ''));
        $companyContact = trim((string)($deployment['company_contact'] ?? ''));
        $contactPerson = trim((string)($deployment['contact_person'] ?? ''));
        $latitude = $deployment['latitude'] ?? null;
        $longitude = $deployment['longitude'] ?? null;
        if (
            $companyAddress === '' ||
            $companyContact === '' ||
            $contactPerson === '' ||
            !is_numeric($latitude) ||
            !is_numeric($longitude) ||
            (float)$latitude < -90 ||
            (float)$latitude > 90 ||
            (float)$longitude < -180 ||
            (float)$longitude > 180
        ) {
            die("The submitted company details or confirmed map location are incomplete.");
        }

        $companyDescription = trim((string)($deployment['company_description'] ?? ''));
        $companiesColl->insertOne([
            'name' => $companyName,
            'company_name' => $companyName,
            'department' => trim((string)($student['department'] ?? '')),
            'company_address' => $companyAddress,
            'address' => $companyAddress,
            'description' => $companyDescription,
            'company_description' => $companyDescription,
            'company_contact' => $companyContact,
            'contact_number' => $companyContact,
            'contact_person' => $contactPerson,
            'latitude' => (float)$latitude,
            'longitude' => (float)$longitude,
            'student_id' => $student['_id'],
            'created_at' => new MongoDB\BSON\UTCDateTime()
        ]);
    }

    $deploymentsColl->updateOne(
        ['_id' => $objectId],
        [
            '$set' => [
                'status' => 'Approved',
                'approval_status' => 'Approved',
                'approved_at' => new MongoDB\BSON\UTCDateTime()
            ]
        ]
    );

    $studentsColl->updateOne(
        ['_id' => $student['_id']],
        [
            '$set' => [
                'ojt_status' => 'Deployed',
                'ojt_company' => $companyName,
                'deployment_date' => new MongoDB\BSON\UTCDateTime()
            ]
        ]
    );

    if ($companyName !== '' && $companyExists !== null) {
        $companiesColl->updateOne(
            $companyFilter,
            ['$set' => ['student_id' => $student['_id']]]
        );
    }

    $adminSession = $_SESSION['admin'];
    $adminName = is_array($adminSession)
        ? (string)($adminSession['fullname'] ?? $adminSession['full_name'] ?? $adminSession['name'] ?? $adminSession['username'] ?? '')
        : (string)$adminSession;
    $studentName = trim(
        (string)($student['first_name'] ?? $student['firstname'] ?? $student['firstName'] ?? '') .
        ' ' .
        (string)($student['last_name'] ?? $student['lastname'] ?? $student['lastName'] ?? '')
    );
    if ($studentName === '') {
        $studentName = 'Unknown Student';
    }
    $studentNumber = trim((string)(
        $student['student_number']
        ?? $student['student_id']
        ?? $student['studentId']
        ?? $studentId
    ));
    $affectedStudent = $studentName;
    if ($studentNumber !== '' && $studentNumber !== $studentName) {
        $affectedStudent .= ' (Student No. ' . $studentNumber . ')';
    }
    logAccountActivity(
        'admin',
        $adminName,
        'Set Company',
        'Approved the OJT company request and set company to ' . $companyName . '.',
        $affectedStudent
    );

} catch (Throwable $e) {
    error_log("Approve OJT Error: " . $e->getMessage());
    die("Database Error: " . htmlspecialchars($e->getMessage()));
}

header("Location: admin_deployments.php");
exit();

?>