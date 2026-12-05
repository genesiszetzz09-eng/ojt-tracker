<?php

session_start();
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/document_completion.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Use POST to submit an OJT request.');
}

if (empty($_SESSION['student_id'])) {
    http_response_code(401);
    exit('No student session. Please sign in again.');
}

$studentId = trim((string)$_SESSION['student_id']);
$isCompanyRequest = ($_POST['request_type'] ?? '') === 'company_request';
$sessionToken = (string)($_SESSION['deployment_request_csrf_token'] ?? '');
$submittedToken = (string)($_POST['csrf_token'] ?? '');
if (
    $isCompanyRequest &&
    ($sessionToken === '' || $submittedToken === '' || !hash_equals($sessionToken, $submittedToken))
) {
    http_response_code(403);
    exit('The request could not be verified. Refresh the page and try again.');
}

try {
    $studentsCollection = getStudentsCollection();
    $identifierFields = [
        'student_id',
        'student_number',
        'studentId',
        'studentID',
        'id_number',
        'school_id'
    ];
    $studentIdentifierClauses = [];
    foreach ($identifierFields as $field) {
        $studentIdentifierClauses[] = [$field => $studentId];
        if (ctype_digit($studentId)) {
            $studentIdentifierClauses[] = [$field => (int)$studentId];
        }
    }

    $student = $studentsCollection->findOne(['$or' => $studentIdentifierClauses]);
    if ($student === null) {
        http_response_code(404);
        exit('Student account was not found.');
    }

    if (
        strtolower(trim((string)($student['documents_approval_status'] ?? ''))) !== 'approved' ||
        !in_array(
            strtolower(trim((string)($student['documents_complete'] ?? ''))),
            ['1', 'true', 'complete', 'completed'],
            true
        ) ||
        !hasCompletedRequiredDocuments(
            $studentId,
            getDocumentsCollection(),
            $conn->selectCollection('document_requirements')
        )
    ) {
        http_response_code(403);
        exit('Your required documents must be complete and approved before requesting an OJT company.');
    }

    $deploymentsCollection = $conn->selectCollection('deployments');
    $companiesCollection = $conn->selectCollection('company');

    $pendingRequest = $deploymentsCollection->findOne([
        'student_id' => $studentId,
        'status' => new MongoDB\BSON\Regex('^\\s*pending\\s*$', 'i')
    ]);
    if ($pendingRequest !== null) {
        http_response_code(409);
        exit('You already have a pending OJT request.');
    }

    $approvedRequest = $deploymentsCollection->findOne([
        'student_id' => $studentId,
        'status' => new MongoDB\BSON\Regex('^\\s*(approved|deployed)\\s*$', 'i')
    ]);
    if ($approvedRequest !== null) {
        http_response_code(409);
        exit('Your OJT deployment is already approved.');
    }

    $profileProgram = trim((string)(
        $student['program']
        ?? $student['academic_program']
        ?? $student['course']
        ?? ''
    ));
    $profileSection = trim((string)(
        $student['section']
        ?? $student['section_name']
        ?? $student['class_section']
        ?? $student['year_section']
        ?? ''
    ));

    if ($isCompanyRequest) {
        $studentName = trim((string)($_POST['student_name'] ?? ''));
        $program = trim((string)($_POST['program'] ?? ''));
        $section = trim((string)($_POST['section'] ?? ''));
        $companyName = trim((string)($_POST['company_name'] ?? ''));
        $companyAddress = trim((string)($_POST['company_address'] ?? ''));
        $companyDescription = trim((string)($_POST['company_description'] ?? ''));
        $companyContact = trim((string)($_POST['company_contact'] ?? ''));
        $contactPerson = trim((string)($_POST['contact_person'] ?? ''));
        $latitude = $_POST['latitude'] ?? null;
        $longitude = $_POST['longitude'] ?? null;
        $department = trim((string)($student['department'] ?? ''));

        $requiredFields = [
            'Student name' => [$studentName, 160],
            'Program' => [$program, 150],
            'Section' => [$section, 100],
            'Company name' => [$companyName, 150],
            'Company address' => [$companyAddress, 300],
            'Company contact' => [$companyContact, 150],
            'Contact person' => [$contactPerson, 150]
        ];
        foreach ($requiredFields as $fieldName => [$value, $maxLength]) {
            if ($value === '' || strlen($value) > $maxLength) {
                http_response_code(422);
                exit($fieldName . ' is required and must be no more than ' . $maxLength . ' characters.');
            }
        }
        if (strlen($companyDescription) > 500) {
            http_response_code(422);
            exit('Company description must be no more than 500 characters.');
        }

        if (
            ($_POST['location_confirmed'] ?? '') !== '1' ||
            !is_numeric($latitude) ||
            !is_numeric($longitude) ||
            (float)$latitude < -90 ||
            (float)$latitude > 90 ||
            (float)$longitude < -180 ||
            (float)$longitude > 180
        ) {
            http_response_code(422);
            exit('Confirm a valid company location on the map before submitting.');
        }
        if ($department === '') {
            http_response_code(422);
            exit('Your student profile is missing a department. Contact your administrator.');
        }

        $existingCompany = $companiesCollection->findOne([
            '$or' => [
                ['name' => new MongoDB\BSON\Regex('^' . preg_quote($companyName, '/') . '$', 'i')],
                ['company_name' => new MongoDB\BSON\Regex('^' . preg_quote($companyName, '/') . '$', 'i')]
            ]
        ]);
        if ($existingCompany !== null) {
            http_response_code(409);
            exit('This company is already listed. Please choose it from the existing company list.');
        }

        $request = [
            'student_id' => $studentId,
            'student_mongo_id' => $student['_id'] ?? null,
            'student_name' => $studentName,
            'department' => $department,
            'program' => $program,
            'section' => $section,
            'company_name' => $companyName,
            'company_address' => $companyAddress,
            'company_description' => $companyDescription,
            'company_contact' => $companyContact,
            'contact_person' => $contactPerson,
            'latitude' => (float)$latitude,
            'longitude' => (float)$longitude,
            'location_confirmed' => true,
            'location_confirmed_at' => new MongoDB\BSON\UTCDateTime(),
            'company_submission_source' => 'student',
            'status' => 'Pending',
            'created_at' => new MongoDB\BSON\UTCDateTime()
        ];
    } else {
        $companyNameInput = trim((string)($_POST['company_name'] ?? ''));
        if ($companyNameInput === '') {
            http_response_code(400);
            exit('Please select a company.');
        }

        $companyPattern = '^' . preg_quote($companyNameInput, '/') . '$';
        $company = $companiesCollection->findOne([
            '$or' => [
                ['name' => ['$regex' => $companyPattern, '$options' => 'i']],
                ['company_name' => ['$regex' => $companyPattern, '$options' => 'i']]
            ]
        ]);
        if ($company === null) {
            http_response_code(404);
            exit('The selected company is no longer available. Please refresh the page.');
        }

        $companyName = trim((string)($company['name'] ?? $company['company_name'] ?? ''));
        $department = trim((string)($company['department'] ?? ''));
        $latitude = $company['latitude'] ?? $company['company_latitude'] ?? null;
        $longitude = $company['longitude'] ?? $company['company_longitude'] ?? null;
        if (
            $companyName === '' ||
            $department === '' ||
            !is_numeric($latitude) ||
            !is_numeric($longitude) ||
            (float)$latitude < -90 ||
            (float)$latitude > 90 ||
            (float)$longitude < -180 ||
            (float)$longitude > 180
        ) {
            http_response_code(422);
            exit('The selected company is missing its department or valid location coordinates.');
        }

        $activeCompanyDeployments = $deploymentsCollection->find([
            'company_name' => new MongoDB\BSON\Regex('^' . preg_quote($companyName, '/') . '$', 'i'),
            'status' => new MongoDB\BSON\Regex('^\\s*(pending|approved|deployed)\\s*$', 'i')
        ]);
        $activeStudentIds = [];
        foreach ($activeCompanyDeployments as $activeDeployment) {
            $activeStudentId = trim((string)(
                $activeDeployment['student_id']
                ?? $activeDeployment['student_number']
                ?? $activeDeployment['studentId']
                ?? $activeDeployment['studentID']
                ?? ''
            ));
            if ($activeStudentId !== '') {
                $activeStudentIds[strtolower($activeStudentId)] = true;
            }
        }
        if (count($activeStudentIds) >= 5) {
            http_response_code(409);
            exit('This company has reached its limit of 5 students. Please choose another company.');
        }

        $request = [
            'student_id' => $studentId,
            'company_name' => $companyName,
            'department' => $department,
            'company_address' => trim((string)(
                $company['company_address']
                ?? $company['address']
                ?? $company['location']
                ?? ''
            )),
            'company_contact' => trim((string)(
                $company['company_contact']
                ?? $company['contact_number']
                ?? $company['phone']
                ?? ''
            )),
            'contact_person' => trim((string)($company['contact_person'] ?? '')),
            'program' => $profileProgram,
            'section' => $profileSection,
            'latitude' => (float)$latitude,
            'longitude' => (float)$longitude,
            'status' => 'Pending',
            'created_at' => new MongoDB\BSON\UTCDateTime()
        ];
    }

    $result = $deploymentsCollection->insertOne($request);
    if ($result->getInsertedCount() !== 1) {
        throw new RuntimeException('The OJT request was not saved.');
    }

    echo 'success';
} catch (Throwable $e) {
    error_log('Save Deployment Error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to save the OJT request. Please try again.');
}
