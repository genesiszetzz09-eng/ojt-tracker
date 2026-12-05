<?php

session_start();

ini_set('upload_max_filesize', '64M');
ini_set('post_max_size', '64M');
ini_set('memory_limit', '256M');

include __DIR__ . "/../db_connect.php";
require_once __DIR__ . '/document_completion.php';
require_once __DIR__ . '/../document_archive_helpers.php';

/* =========================================================
   REQUEST CHECK
========================================================= */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    $back = $_SERVER['HTTP_REFERER'] ?? 'index.php';

    header('Location: ' . $back);
    exit();
}


/* =========================================================
   GET STUDENT ID
========================================================= */

$student_id = trim((string)($_SESSION['student_id'] ?? ''));
$postedStudentId = trim((string)($_POST['student_id'] ?? ''));


/*
 * IMPORTANT:
 *
 * Do NOT get student_id from:
 *
 * $_FILES['student_id']['name']
 *
 * The signed-in student ID must come from SESSION.
 */


/* =========================================================
   DETECT RESPONSE TYPE
========================================================= */

$isXhr =
    !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
    strtolower(
        $_SERVER['HTTP_X_REQUESTED_WITH']
    ) === 'xmlhttprequest';

$acceptsJson =
    isset($_SERVER['HTTP_ACCEPT']) &&
    strpos(
        $_SERVER['HTTP_ACCEPT'],
        'application/json'
    ) !== false;

$wantJson =
    $isXhr ||
    $acceptsJson;


/* =========================================================
   RESPONSE HELPER
========================================================= */

function jsonResponse(
    array $data,
    int $status = 200
): void {

    http_response_code($status);

    header(
        'Content-Type: application/json; charset=UTF-8'
    );

    header(
        'Cache-Control: no-store, no-cache, must-revalidate, max-age=0'
    );

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    );

    exit();
}


/* =========================================================
   REDIRECT HELPER
========================================================= */

function redirectBack(
    string $status,
    array $extra = []
): void {

    $back =
        $_SERVER['HTTP_REFERER']
        ?? 'documents.php';

    $separator =
        strpos($back, '?') === false
        ? '?'
        : '&';

    $query = [
        'status' => $status
    ];

    foreach ($extra as $key => $value) {
        $query[$key] = $value;
    }

    header(
        'Location: ' .
        $back .
        $separator .
        http_build_query($query)
    );

    exit();
}


/* =========================================================
   VALIDATE STUDENT ID
========================================================= */

if ($student_id === '') {

    error_log(
        'upload_documents.php: missing student_id'
    );

    if ($wantJson) {

        jsonResponse(
            [
                'success' => false,
                'error' => 'missing_student'
            ],
            400
        );
    }

    if ($postedStudentId !== '' && !hash_equals($student_id, $postedStudentId)) {
        if ($wantJson) {
            jsonResponse(
                [
                    'success' => false,
                    'error' => 'student_mismatch'
                ],
                403
            );
        }

        redirectBack('missing_student');
    }

    redirectBack(
        'missing_student'
    );
}


/* =========================================================
   UPLOAD DIRECTORY
========================================================= */

$targetDir =
    __DIR__ .
    DIRECTORY_SEPARATOR .
    'uploads' .
    DIRECTORY_SEPARATOR;

if (!is_dir($targetDir)) {

    if (!mkdir($targetDir, 0755, true)) {

        error_log(
            'upload_documents.php: failed to create uploads directory'
        );

        if ($wantJson) {

            jsonResponse(
                [
                    'success' => false,
                    'error' =>
                        'upload_directory_error'
                ],
                500
            );
        }

        redirectBack(
            'upload_error'
        );
    }
}


/* =========================================================
   ALLOWED FILE TYPES
========================================================= */

$allowedExt = [
    'pdf',
    'doc',
    'docx',
    'jpg',
    'jpeg',
    'png'
];


/* =========================================================
   HANDLE UPLOAD
========================================================= */

function handleUpload(
    string $inputName,
    string $targetDir,
    array $allowedExt,
    string $displayName = '',
    string $relativeDirectory = 'uploads'
): array {

    /*
     * No file was selected for this field.
     *
     * This is NOT an error.
     *
     * The user may be uploading another document
     * while keeping the existing document.
     */
    if (
        !isset($_FILES[$inputName]) ||
        !is_array($_FILES[$inputName])
    ) {

        return [
            'path' => '',
            'error' => '',
            'selected' => false
        ];
    }


    $file =
        $_FILES[$inputName];


    if (
        !array_key_exists(
            'error',
            $file
        ) ||
        is_array($file['error'])
    ) {

        return [
            'path' => '',
            'error' =>
                'invalid_file_data',
            'selected' => true
        ];
    }


    /*
     * User did not select a file.
     */
    if (
        $file['error'] ===
            UPLOAD_ERR_NO_FILE ||
        trim(
            (string)(
                $file['name'] ?? ''
            )
        ) === ''
    ) {

        return [
            'path' => '',
            'error' => '',
            'selected' => false
        ];
    }


    /*
     * PHP upload error.
     */
    if (
        $file['error'] !==
        UPLOAD_ERR_OK
    ) {

        $code =
            (int)$file['error'];

        $uploadErrorMap = [

            UPLOAD_ERR_INI_SIZE =>
                'upload_too_large',

            UPLOAD_ERR_FORM_SIZE =>
                'upload_too_large',

            UPLOAD_ERR_PARTIAL =>
                'upload_partial',

            UPLOAD_ERR_NO_TMP_DIR =>
                'no_tmp_dir',

            UPLOAD_ERR_CANT_WRITE =>
                'cant_write',

            UPLOAD_ERR_EXTENSION =>
                'upload_blocked'
        ];

        return [
            'path' => '',
            'error' =>
                $uploadErrorMap[$code]
                ??
                'upload_error_' .
                $code,
            'selected' => true
        ];
    }


    /* =====================================================
       TEMP FILE
    ===================================================== */

    $tmpName =
        $file['tmp_name'] ?? '';

    if (
        !is_string($tmpName) ||
        $tmpName === '' ||
        !is_file($tmpName)
    ) {

        return [
            'path' => '',
            'error' =>
                'not_uploaded',
            'selected' => true
        ];
    }


    /* =====================================================
       FILE EXTENSION
    ===================================================== */

    $originalName =
        (string)(
            $file['name'] ?? ''
        );

    $ext =
        strtolower(
            pathinfo(
                $originalName,
                PATHINFO_EXTENSION
            )
        );


    if ($ext === '') {

        return [
            'path' => '',
            'error' =>
                'missing_extension',
            'selected' => true
        ];
    }


    if (
        !in_array(
            $ext,
            $allowedExt,
            true
        )
    ) {

        return [
            'path' => '',
            'error' =>
                'invalid_extension',
            'selected' => true
        ];
    }


    /* =====================================================
       UNIQUE FILE NAME
    ===================================================== */

    try {

        $unique =
            time() .
            '_' .
            bin2hex(
                random_bytes(6)
            );

    } catch (Throwable $e) {

        if (
            function_exists(
                'openssl_random_pseudo_bytes'
            )
        ) {

            $random =
                openssl_random_pseudo_bytes(
                    6
                );

            $unique =
                time() .
                '_' .
                bin2hex(
                    $random
                );

        } else {

            $unique =
                time() .
                '_' .
                uniqid();
        }
    }


    /* =====================================================
       SAFE FILE NAME
    ===================================================== */

    $safeBase =
        preg_replace(
            '/[^A-Za-z0-9_\-]/',
            '_',
            pathinfo(
                $originalName,
                PATHINFO_FILENAME
            )
        );

    $safeBase =
        trim(
            (string)$safeBase,
            '_'
        );

    if ($safeBase === '') {
        $safeBase = 'document';
    }


    if ($displayName !== '') {
        $safeDisplayName = preg_replace(
            '/[^\pL\pN ()_-]/u',
            '',
            trim($displayName)
        );
        $safeDisplayName = trim((string)$safeDisplayName);
        $newName = ($safeDisplayName !== '' ? $safeDisplayName : $safeBase) . '_' . $unique . '.' . $ext;
    } else {
        $newName =
            $unique .
            '_' .
            $safeBase .
            '.' .
            $ext;
    }

    if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
        return [
            'path' => '',
            'error' => 'upload_directory_error',
            'selected' => true
        ];
    }


    $destinationFull =
        rtrim(
            $targetDir,
            DIRECTORY_SEPARATOR
        ) .
        DIRECTORY_SEPARATOR .
        $newName;


    /* =====================================================
       MOVE FILE
    ===================================================== */

    if (
        move_uploaded_file(
            $tmpName,
            $destinationFull
        )
    ) {

        return [
            'path' =>
                trim(str_replace('\\', '/', $relativeDirectory), '/') . '/' .
                $newName,
            'error' => '',
            'selected' => true
        ];
    }


    return [
        'path' => '',
        'error' =>
            'move_failed',
        'selected' => true
    ];
}


/* =========================================================
   DELETE OLD FILE
========================================================= */

function deleteStoredFileIfExists(
    string $relativePath,
    $documentArchivesColl
): void {

    if ($relativePath === '') {
        return;
    }


    $safePath =
        str_replace(
            ['\\', '/'],
            DIRECTORY_SEPARATOR,
            $relativePath
        );

    $safePath =
        ltrim(
            $safePath,
            DIRECTORY_SEPARATOR
        );


    $isLegacyUpload = str_starts_with(
        strtolower($safePath),
        strtolower('uploads' . DIRECTORY_SEPARATOR)
    );
    $isDepartmentUpload = str_starts_with(
        strtolower($safePath),
        strtolower('students_documents' . DIRECTORY_SEPARATOR)
    );

    if (!$isLegacyUpload && !$isDepartmentUpload) {
        return;
    }

    $archivePath = trim(str_replace('\\', '/', $relativePath), '/');
    if ($documentArchivesColl->findOne(
        ['file_path' => $archivePath],
        ['projection' => ['_id' => 1]]
    ) !== null) {
        return;
    }

    $fullPath = $isLegacyUpload
        ? __DIR__ . DIRECTORY_SEPARATOR . $safePath
        : dirname(__DIR__) . DIRECTORY_SEPARATOR . $safePath;


    if (is_file($fullPath)) {
        @unlink($fullPath);
    }
}


/* =========================================================
   CONNECT TO MONGODB
========================================================= */

try {

    $documentsColl = getDocumentsCollection();
    $documentArchivesColl = getDocumentArchivesCollection($conn);

    $studentsColl = getStudentsCollection();

    $studentIdentifierQuery = [];
    $studentIdentifierFields = [
        'student_id',
        'student_number',
        'studentId',
        'studentID',
        'id',
        'id_number',
        'school_id'
    ];
    foreach ($studentIdentifierFields as $identifierField) {
        $studentIdentifierQuery[] = [$identifierField => $student_id];
    }
    $studentRecord = $studentsColl->findOne([
        '$or' => $studentIdentifierQuery
    ]);
    if (!$studentRecord && ctype_digit($student_id)) {
        $numericIdentifierQuery = [];
        foreach ($studentIdentifierFields as $identifierField) {
            $numericIdentifierQuery[] = [$identifierField => (int)$student_id];
        }
        $studentRecord = $studentsColl->findOne([
            '$or' => $numericIdentifierQuery
        ]);
    }

    if (!$studentRecord) {
        throw new RuntimeException('Student account not found for document upload.');
    }

    $submissionStudentClauses = [];
    if (isset($studentRecord['_id'])) {
        $submissionStudentClauses[] = ['student_mongo_id' => $studentRecord['_id']];
    }
    $submissionIdentifiers = [$student_id];
    foreach ($studentIdentifierFields as $identifierField) {
        $identifier = trim((string)($studentRecord[$identifierField] ?? ''));
        if ($identifier !== '') {
            $submissionIdentifiers[] = $identifier;
        }
    }
    foreach (array_unique($submissionIdentifiers) as $identifier) {
        foreach ($studentIdentifierFields as $identifierField) {
            $submissionStudentClauses[] = [$identifierField => $identifier];
            if (ctype_digit($identifier)) {
                $submissionStudentClauses[] = [$identifierField => (int)$identifier];
            }
        }
    }
    $submissionStudentQuery = ['$or' => $submissionStudentClauses];

    $reuploadMode = ($_POST['reupload_mode'] ?? '0') === '1';
    $previousApprovalStatus = strtolower(trim(
        (string)($studentRecord['documents_approval_status'] ?? '')
    ));
    if ($previousApprovalStatus === 'approved' && !$reuploadMode) {
        if ($wantJson) {
            jsonResponse([
                'success' => false,
                'error' => 'documents_already_approved',
                'message' => 'These documents are approved. Click Re-upload Documents before replacing them.'
            ], 403);
        }

        redirectBack('documents_approved');
    }

    $disapprovedRequirementId = trim((string)(
        $studentRecord['documents_disapproved_requirement_id'] ?? ''
    ));
    if ($previousApprovalStatus === 'rejected' && preg_match('/^[a-f0-9]{24}$/i', $disapprovedRequirementId)) {
        $requiredReupload = $_FILES['requirement_' . $disapprovedRequirementId] ?? null;
        $hasRequiredReupload = is_array($requiredReupload) &&
            ($requiredReupload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE &&
            trim((string)($requiredReupload['name'] ?? '')) !== '';
        if (!$hasRequiredReupload) {
            $documentTitle = trim((string)(
                $studentRecord['documents_disapproved_document'] ?? 'the disapproved document'
            ));
            $message = 'Please re-upload ' . $documentTitle . ' before submitting your documents.';
            if ($wantJson) {
                jsonResponse([
                    'success' => false,
                    'error' => 'rejected_document_required',
                    'message' => $message
                ], 422);
            }

            redirectBack('rejected_document_required');
        }
    }

    $firstName = trim((string)(
        $studentRecord['first_name']
        ?? $studentRecord['firstname']
        ?? $studentRecord['firstName']
        ?? ''
    ));
    $lastName = trim((string)(
        $studentRecord['last_name']
        ?? $studentRecord['lastname']
        ?? $studentRecord['lastName']
        ?? ''
    ));
    $studentNameForFile = preg_replace('/[^\pL\pN_-]/u', '', $lastName . $firstName);
    if (trim((string)$studentNameForFile) === '') {
        $studentNameForFile = preg_replace('/[^A-Za-z0-9_-]/', '', $student_id);
    }

    $department = strtoupper(trim((string)(
        $studentRecord['department']
        ?? $studentRecord['course']
        ?? $studentRecord['program']
        ?? ''
    )));
    $department = preg_replace('/[^A-Z0-9_-]/', '', $department);
    if ($department === '') {
        throw new RuntimeException('Student department is missing; cannot determine document folder.');
    }

    $departmentDocumentDir =
        dirname(__DIR__) .
        DIRECTORY_SEPARATOR .
        'students_documents' .
        DIRECTORY_SEPARATOR .
        $department;
    $departmentDocumentRelativeDir = 'students_documents/' . $department;

    /*
     * document_requirements is optional.
     */
    $requirementsColl = null;

    try {

        $requirementsColl =
            $conn->selectCollection(
                'document_requirements'
            );

    } catch (Throwable $e) {

        error_log(
            'upload_documents.php: document_requirements unavailable: ' .
            $e->getMessage()
        );
    }


    /* =====================================================
       GET EXISTING DOCUMENT RECORD
    ===================================================== */

    $existing =
        $documentsColl->findOne(
            [
                'student_id' =>
                    $student_id,
                'record_type' =>
                    ['$ne' => 'requirement_submission']
            ]
        );


    /* =====================================================
       PROCESS STANDARD DOCUMENTS
    ===================================================== */

    $uploads = [

        'reg_form' =>
            handleUpload(
                'reg_form',
                $targetDir,
                $allowedExt
            ),

        'cv' =>
            handleUpload(
                'cv',
                $targetDir,
                $allowedExt
            ),

        'mou' =>
            handleUpload(
                'mou',
                $targetDir,
                $allowedExt
            ),

        'endorsement' =>
            handleUpload(
                'endorsement',
                $targetDir,
                $allowedExt
            )
    ];


    /* =====================================================
       PROCESS CUSTOM REQUIREMENTS
    ===================================================== */

    $customUploads = [];


    foreach (
        array_keys($_FILES)
        as $inputName
    ) {

        if (
            !str_starts_with(
                $inputName,
                'requirement_'
            )
        ) {
            continue;
        }


        $requirementId =
            substr(
                $inputName,
                strlen(
                    'requirement_'
                )
            );


        if (
            !preg_match(
                '/^[a-f0-9]{24}$/i',
                $requirementId
            )
        ) {
            continue;
        }

        $customRequirement = $requirementsColl
            ? $requirementsColl->findOne([
                '_id' => new MongoDB\BSON\ObjectId($requirementId)
            ])
            : null;

        if (!$customRequirement) {
            $customUploads[$requirementId] = [
                'path' => '',
                'error' => 'requirement_not_found',
                'selected' => true
            ];
            continue;
        }

        $requirementFileLabel = trim(
            (string)preg_replace(
                '/[^A-Za-z0-9_-]+/',
                '_',
                (string)($customRequirement['requirement_name'] ?? 'Requirement')
            ),
            '_-'
        );
        if ($requirementFileLabel === '') {
            $requirementFileLabel = 'Requirement';
        }

        $customUploads[
            $requirementId
        ] =
            handleUpload(
                $inputName,
                $departmentDocumentDir,
                $allowedExt,
                $studentNameForFile . '(' . $requirementFileLabel . ')',
                $departmentDocumentRelativeDir
            );
    }


    /* =====================================================
       BUILD UPDATE FIELDS
    ===================================================== */

    $uploadErrors = [];

    $updateFields = [];

    $customUpdateFields = [];


    foreach (
        $uploads
        as $field => $result
    ) {

        if (
            !empty(
                $result['error']
            )
        ) {

            $uploadErrors[
                $field
            ] =
                $result['error'];

        } elseif (
            !empty(
                $result['path']
            )
        ) {

            $updateFields[
                $field
            ] =
                $result['path'];
        }
    }


    foreach (
        $customUploads
        as $requirementId => $result
    ) {

        if (
            !empty(
                $result['error']
            )
        ) {

            $uploadErrors[
                'requirement_' .
                $requirementId
            ] =
                $result['error'];

        } elseif (
            !empty(
                $result['path']
            )
        ) {

            $customUpdateFields[
                $requirementId
            ] =
                $result['path'];
        }
    }


    /* =====================================================
       UPLOAD ERROR
    ===================================================== */

    if (!empty($uploadErrors)) {

        error_log(
            'upload_documents.php: upload failed for student_id=' .
            $student_id .
            ' errors=' .
            json_encode(
                $uploadErrors
            )
        );


        if ($wantJson) {

            jsonResponse(
                [
                    'success' => false,
                    'error' =>
                        'upload_failed',
                    'errors' =>
                        $uploadErrors
                ],
                400
            );
        }


        redirectBack(
            'error',
            [
                'reason' =>
                    json_encode(
                        $uploadErrors
                    )
            ]
        );
    }

    foreach ($customUpdateFields as $requirementId => $newPath) {
        $currentSubmission = $documentsColl->findOne([
            '$and' => [
                $submissionStudentQuery,
                ['record_type' => 'requirement_submission'],
                ['requirement_id' => $requirementId],
                ['file_path' => ['$exists' => true, '$ne' => '']]
            ]
        ], ['sort' => ['date_uploaded' => -1, '_id' => -1]]);
        if (
            $currentSubmission &&
            in_array(
                strtolower(trim((string)($currentSubmission['approval_status'] ?? ''))),
                ['disapproved', 'rejected'],
                true
            )
        ) {
            archiveDisapprovedDocumentVersion(
                $documentArchivesColl,
                (array)$studentRecord,
                $student_id,
                (string)($currentSubmission['requirement_name'] ?? $currentSubmission['requirement'] ?? 'Document Requirement'),
                (string)$currentSubmission['file_path'],
                $currentSubmission['date_uploaded'] ?? null,
                (string)$currentSubmission['_id'],
                $requirementId,
                (string)($currentSubmission['reviewed_by'] ?? 'Admin'),
                new MongoDB\BSON\UTCDateTime()
            );
        }

        $legacyPath = trim((string)(
            $existing['custom_requirements'][$requirementId] ?? ''
        ));
        $legacyReviewStatus = strtolower(trim((string)(
            $existing['custom_requirement_review_status'][$requirementId] ?? ''
        )));
        if (
            $legacyPath !== '' &&
            in_array($legacyReviewStatus, ['disapproved', 'rejected'], true)
        ) {
            archiveDisapprovedDocumentVersion(
                $documentArchivesColl,
                (array)$studentRecord,
                $student_id,
                (string)($existing['custom_requirements_names'][$requirementId] ?? 'Document Requirement'),
                $legacyPath,
                $existing['custom_requirements_uploaded_at'][$requirementId] ?? null,
                (string)$existing['_id'] . ':legacy_requirement:' . $requirementId,
                $requirementId,
                'Admin',
                new MongoDB\BSON\UTCDateTime()
            );
        }
    }


    /* =====================================================
       GET EXISTING CUSTOM REQUIREMENTS
    ===================================================== */

    $customRequirements = [];
    $customRequirementUploadedAt = [];

    if (
        $existing &&
        isset(
            $existing[
                'custom_requirements'
            ]
        )
    ) {

        $customRequirements =
            (array)$existing[
                'custom_requirements'
            ];
    }

    if (
        $existing &&
        isset(
            $existing[
                'custom_requirements_uploaded_at'
            ]
        )
    ) {
        $customRequirementUploadedAt =
            (array)$existing[
                'custom_requirements_uploaded_at'
            ];
    }


    /* =====================================================
       UPDATE CUSTOM REQUIREMENTS
    ===================================================== */

    foreach (
        $customUpdateFields
        as $requirementId => $path
    ) {

        $customRequirements[
            $requirementId
        ] =
            $path;

        $customRequirementUploadedAt[
            $requirementId
        ] =
            new MongoDB\BSON\UTCDateTime();
    }


    /* =====================================================
       IMPORTANT FIX:
       NO NEW FILES SELECTED
    ===================================================== */

    if (
        empty($updateFields) &&
        empty($customUpdateFields)
    ) {

        /* =================================================
           CHECK REQUIRED ADMIN DOCUMENTS
        ================================================= */

        $requiredDocumentsComplete =
            true;


        $storedCustomRequirements = [];

        if (
            $existing &&
            isset(
                $existing[
                    'custom_requirements'
                ]
            )
        ) {

            $storedCustomRequirements =
                (array)$existing[
                    'custom_requirements'
                ];
        }


        if (
            $requirementsColl !== null
        ) {

            try {

                $submittedRequirementIds = [];
                foreach ($documentsColl->find([
                    'student_id' => $student_id,
                    'record_type' => 'requirement_submission'
                ]) as $submission) {
                    $submissionId = (string)($submission['requirement_id'] ?? '');
                    if (
                        $submissionId !== '' &&
                        trim((string)($submission['file_path'] ?? '')) !== ''
                    ) {
                        $submittedRequirementIds[$submissionId] = true;
                    }
                }

                $requiredRequirements =
                    $requirementsColl->find(
                        [
                            'status' =>
                                'active',

                            'is_required' =>
                                [
                                    '$in' =>
                                        [
                                            1,
                                            true
                                        ]
                                ]
                        ],
                        [
                            'projection' =>
                                [
                                    '_id' => 1,
                                    'requirement_name' => 1
                                ]
                        ]
                    );


                foreach (
                    $requiredRequirements
                    as $requirement
                ) {

                    $requirementId =
                        (string)(
                            $requirement[
                                '_id'
                            ] ?? ''
                        );

                    if (
                        $requirementId === '' ||
                        (
                            empty($submittedRequirementIds[$requirementId]) &&
                            empty($storedCustomRequirements[$requirementId])
                        )
                    ) {

                        $requiredDocumentsComplete =
                            false;

                        break;
                    }
                }

            } catch (Throwable $e) {

                error_log(
                    'upload_documents.php: custom requirement check warning: ' .
                    $e->getMessage()
                );
            }
        }


        /* =================================================
           FINAL EXISTING COMPLETION
        ================================================= */

        $isComplete = $requiredDocumentsComplete;


        /* =================================================
           FIX:
           ALREADY COMPLETE = SUCCESS
        ================================================= */

        $wasRejected = strtolower(trim((string)($studentRecord['documents_approval_status'] ?? ''))) === 'rejected';

        if ($isComplete && !$wasRejected && !$reuploadMode) {

            /*
             * Keep MongoDB completion flag synchronized.
             */
            $studentsColl->updateOne(
                ['_id' => $studentRecord['_id']],
                [
                    '$set' =>
                        [
                            'documents_complete' =>
                                1
                        ]
                ]
            );


            $_SESSION[
                'student_id'
            ] =
                $student_id;


            if ($wantJson) {

                jsonResponse(
                    [
                        'success' => true,

                        'message' =>
                            'Documents are already uploaded and complete.',

                        'uploaded' => [],

                        'documents_complete' =>
                            true,

                        'already_complete' =>
                            true
                    ]
                );
            }


            redirectBack(
                'already_complete'
            );
        }


        /* =================================================
           INCOMPLETE + NO FILE SELECTED
        ================================================= */

        error_log(
            'upload_documents.php: no files selected for incomplete student_id=' .
            $student_id
        );


        if ($wantJson) {

            jsonResponse(
                [
                    'success' => false,

                    'error' =>
                        'no_files_selected',

                    'errors' =>
                        [
                            'upload' =>
                                'Please select at least one document to upload.'
                        ],

                    'documents_complete' =>
                        false
                ],
                400
            );
        }


        redirectBack(
            'error',
            [
                'reason' =>
                    json_encode(
                        [
                            'upload' =>
                                'no_files_selected'
                        ]
                    )
            ]
        );
    }


    /* =====================================================
       PREPARE DATABASE UPDATE
    ===================================================== */

    $setFields =
        $updateFields;


    if (
        !empty(
            $customUpdateFields
        )
    ) {

        $setFields[
            'custom_requirements'
        ] =
            $customRequirements;

        $setFields[
            'custom_requirements_uploaded_at'
        ] =
            $customRequirementUploadedAt;
    }


    $setFields[
        'updated_at'
    ] =
        new MongoDB\BSON\UTCDateTime();


    /* =====================================================
       SAVE DOCUMENTS
    ===================================================== */

    if ($existing) {

        /*
         * IMPORTANT:
         *
         * Only selected documents are updated.
         *
         * Existing documents remain unchanged.
         */
        $reviewStatusUnsetFields = [];
        $standardReviewFields = [
            'reg_form' => 'reg_form',
            'registration_form' => 'reg_form',
            'cv' => 'cv',
            'resume' => 'cv',
            'mou' => 'mou',
            'memorandum_of_understanding' => 'mou',
            'endorsement' => 'endorsement',
            'endorsement_letter' => 'endorsement',
            'other' => 'other',
            'other_document' => 'other'
        ];
        foreach (array_keys($updateFields) as $uploadedField) {
            if (isset($standardReviewFields[$uploadedField])) {
                $reviewStatusUnsetFields[
                    'document_review_status.' . $standardReviewFields[$uploadedField]
                ] = '';
            }
        }
        foreach (array_keys($customUpdateFields) as $requirementId) {
            $reviewStatusUnsetFields[
                'custom_requirement_review_status.' . $requirementId
            ] = '';
        }

        $documentUpdate = ['$set' => $setFields];
        if ($reviewStatusUnsetFields !== []) {
            $documentUpdate['$unset'] = $reviewStatusUnsetFields;
        }
        $documentsColl->updateOne(
            [
                '_id' =>
                    $existing['_id']
            ],
            $documentUpdate
        );

    } else {

        /*
         * Create a new document record.
         */
        $newDocument = [

            'student_id' =>
                $student_id,

            'reg_form' =>
                $updateFields[
                    'reg_form'
                ] ?? '',

            'cv' =>
                $updateFields[
                    'cv'
                ] ?? '',

            'mou' =>
                $updateFields[
                    'mou'
                ] ?? '',

            'endorsement' =>
                $updateFields[
                    'endorsement'
                ] ?? '',

            'custom_requirements' =>
                $customRequirements,

            'custom_requirements_uploaded_at' =>
                $customRequirementUploadedAt,

            'created_at' =>
                new MongoDB\BSON\UTCDateTime(),

            'updated_at' =>
                $setFields[
                    'updated_at'
                ]
        ];


        $documentsColl->insertOne(
            $newDocument
        );
    }

    foreach ($customUpdateFields as $requirementId => $path) {
        $requirement = $requirementsColl
            ? $requirementsColl->findOne([
                '_id' => new MongoDB\BSON\ObjectId($requirementId)
            ])
            : null;

        if (!$requirement) {
            throw new RuntimeException(
                'Document requirement not found for uploaded file: ' . $requirementId
            );
        }

        $requirementName = trim((string)($requirement['requirement_name'] ?? 'Requirement'));
        $uploadedAt = new MongoDB\BSON\UTCDateTime();

        $submissionLookup = [
            '$and' => [
                $submissionStudentQuery,
                ['record_type' => 'requirement_submission'],
                ['requirement_id' => $requirementId]
            ]
        ];
        $existingSubmission = $documentsColl->findOne(
            $submissionLookup,
            ['sort' => ['date_uploaded' => -1, '_id' => -1]]
        );
        $submissionFilter = $existingSubmission
            ? ['_id' => $existingSubmission['_id']]
            : [
                'record_type' => 'requirement_submission',
                'student_id' => $student_id,
                'requirement_id' => $requirementId
            ];
        $submissionOptions = $existingSubmission ? [] : ['upsert' => true];

        $documentsColl->updateOne(
            $submissionFilter,
            [
                '$set' => [
                    'student_id' => $student_id,
                    'student_mongo_id' => $studentRecord['_id'],
                    'record_type' => 'requirement_submission',
                    'requirement_id' => $requirementId,
                    'requirement_key' => 'requirement_' . $requirementId,
                    'requirement' => $requirementName,
                    'requirements' => $requirementName,
                    'requirement_name' => $requirementName,
                    'deadline' => (string)($requirement['deadline'] ?? ''),
                    'date_uploaded' => $uploadedAt,
                    'description' => (string)($requirement['description'] ?? ''),
                    'approval_status' => null,
                    'file_path' => $path,
                    'updated_at' => $uploadedAt
                ],
                '$setOnInsert' => [
                    'created_at' => $uploadedAt
                ]
            ],
            $submissionOptions
        );
    }

    /* =====================================================
       DELETE OLD FILES
       ONLY AFTER DATABASE UPDATE
    ===================================================== */

    if ($existing) {

        foreach (
            $updateFields
            as $field => $newPath
        ) {

            $oldPath =
                isset(
                    $existing[$field]
                )
                ? trim(
                    (string)$existing[
                        $field
                    ]
                )
                : '';


            if (
                $oldPath !== '' &&
                $oldPath !== $newPath
            ) {

                deleteStoredFileIfExists(
                    $oldPath,
                    $documentArchivesColl
                );
            }
        }


        foreach (
            $customUpdateFields
            as $requirementId => $newPath
        ) {

            $oldPath = '';


            if (
                isset(
                    $existing[
                        'custom_requirements'
                    ]
                )
            ) {

                $oldCustom =
                    (array)$existing[
                        'custom_requirements'
                    ];


                if (
                    isset(
                        $oldCustom[
                            $requirementId
                        ]
                    )
                ) {

                    $oldPath =
                        trim(
                            (string)$oldCustom[
                                $requirementId
                            ]
                        );
                }
            }


            if (
                $oldPath !== '' &&
                $oldPath !== $newPath
            ) {

                deleteStoredFileIfExists(
                    $oldPath,
                    $documentArchivesColl
                );
            }
        }
    }


    /* =====================================================
       RECHECK DOCUMENTS
    ===================================================== */

    $docRecord =
        $documentsColl->findOne(
            [
                'student_id' =>
                    $student_id,
                'record_type' =>
                    ['$ne' => 'requirement_submission']
            ]
        );


    /* =====================================================
       CHECK STANDARD DOCUMENTS
    ===================================================== */

    /* =====================================================
       CHECK REQUIRED ADMIN REQUIREMENTS
    ===================================================== */

    $requiredDocumentsComplete =
        true;


    $storedCustomRequirements =
        (
            $docRecord &&
            isset(
                $docRecord[
                    'custom_requirements'
                ]
            )
        )
        ? (array)$docRecord[
            'custom_requirements'
        ]
        : [];


    if (
        $requirementsColl !== null
    ) {

        try {

            $requiredRequirements =
                $requirementsColl->find(
                    [
                        'status' =>
                            'active',

                        'is_required' =>
                            [
                                '$in' =>
                                    [
                                        1,
                                        true
                                    ]
                            ]
                    ],
                    [
                        'projection' =>
                            [
                                '_id' => 1,
                                'requirement_name' => 1
                            ]
                    ]
                );


            foreach (
                $requiredRequirements
                as $requirement
            ) {

                $requirementId =
                    (string)(
                        $requirement[
                            '_id'
                        ] ?? ''
                    );

                if (
                    $requirementId === '' ||
                    empty(
                        $storedCustomRequirements[
                            $requirementId
                        ]
                    )
                ) {

                    $requiredDocumentsComplete =
                        false;

                    break;
                }
            }

        } catch (Throwable $e) {

            error_log(
                'upload_documents.php: final requirement check warning: ' .
                $e->getMessage()
            );
        }
    }


    /* =====================================================
       FINAL COMPLETION
    ===================================================== */

    $isComplete = $requiredDocumentsComplete;


    /* =====================================================
       UPDATE STUDENT FLAG
    ===================================================== */

    $keepApproval = $previousApprovalStatus === 'approved' && !$reuploadMode;
    $approvalStatus = $keepApproval
        ? 'approved'
        : ($isComplete ? 'pending' : 'incomplete');
    $studentUpdate = [
        '$set' => [
            'documents_complete' => $isComplete ? 1 : 0,
            'documents_approval_status' => $approvalStatus,
            'documents_uploaded_at' => new MongoDB\BSON\UTCDateTime()
        ]
    ];

    if (!$keepApproval) {
        $studentUpdate['$set']['documents_review_note'] = '';
        $studentUpdate['$unset'] = [
            'documents_reviewed_at' => '',
            'documents_reviewed_by' => '',
            'documents_disapproved_document' => '',
            'documents_disapproved_requirement_id' => ''
        ];
    }

    $studentsColl->updateOne(
        ['_id' => $studentRecord['_id']],
        $studentUpdate
    );


    $_SESSION[
        'student_id'
    ] =
        $student_id;


    /* =====================================================
       BUILD UPLOADED RESPONSE
    ===================================================== */

    $uploaded = [];


    foreach (
        $updateFields
        as $field => $path
    ) {

        if (
            $path !== ''
        ) {

            $uploaded[
                $field
            ] =
                $path;
        }
    }


    foreach (
        $customUpdateFields
        as $requirementId => $path
    ) {

        $uploaded[
            'requirement_' .
            $requirementId
        ] =
            $path;
    }


    /* =====================================================
       JSON RESPONSE
    ===================================================== */

    if ($wantJson) {

        jsonResponse(
            [
                'success' => true,

                'message' =>
                    'Documents uploaded successfully.',

                'uploaded' =>
                    $uploaded,

                'documents_complete' =>
                    $isComplete,

                'already_complete' =>
                    false
            ]
        );
    }


    /* =====================================================
       NORMAL FORM RESPONSE
    ===================================================== */

    redirectBack(
        'ok',
        [
            'documents_complete' =>
                $isComplete
                ? '1'
                : '0'
        ]
    );

} catch (Throwable $e) {

    /* =====================================================
       SERVER ERROR
    ===================================================== */

    error_log(
        'upload_documents.php error: ' .
        $e->getMessage()
    );


    if ($wantJson) {

        jsonResponse(
            [
                'success' => false,

                'error' =>
                    'server',

                'message' =>
                    'A server error occurred while processing the documents.'
            ],
            500
        );
    }


    redirectBack(
        'error',
        [
            'reason' =>
                json_encode(
                    [
                        'server' =>
                            'exception'
                    ]
                )
        ]
    );
}

?>