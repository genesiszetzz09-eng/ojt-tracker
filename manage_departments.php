<?php

session_start();

include __DIR__ . "/db_connect.php";
require_once __DIR__ . "/admin_access.php";

/* =========================================================
   SESSION CHECK
========================================================= */

if (
    !isset($_SESSION['admin']) &&
    !isset($_SESSION['superadmin']) &&
    !isset($_SESSION['adviser'])
) {
    header("Location: adminlogin.php");
    exit();
}
enforceSippCoordinatorPageAccess();

/* =========================================================
   DATABASE COLLECTIONS
========================================================= */

try {

    $studentsColl =
        $conn->selectCollection("students");

    $documentsColl =
        $conn->selectCollection("documents");

    $deploymentsColl =
        $conn->selectCollection("deployments");

    $companiesColl =
        $conn->selectCollection("ojt_companies");

    /*
     * document_requirements is optional.
     * The page will still work if the collection
     * does not exist or cannot be read.
     */
    try {

        $requirementsColl =
            $conn->selectCollection("document_requirements");

    } catch (Throwable $e) {

        $requirementsColl = null;

    }

} catch (Throwable $e) {

    error_log(
        "Department Management DB error: " .
        $e->getMessage()
    );

    die("
        <div style='
            font-family:Arial,sans-serif;
            padding:50px;
            text-align:center;
            background:#f8fafc;
            min-height:100vh;
        '>

            <div style='
                max-width:650px;
                margin:auto;
                background:white;
                padding:40px;
                border-radius:18px;
                box-shadow:0 10px 40px rgba(0,0,0,.08);
            '>

                <div style='
                    width:65px;
                    height:65px;
                    margin:0 auto 20px;
                    border-radius:50%;
                    background:#fee2e2;
                    color:#b91c1c;
                    display:flex;
                    align-items:center;
                    justify-content:center;
                    font-size:28px;
                '>
                    !
                </div>

                <h2 style='
                    margin-bottom:10px;
                    color:#145214;
                '>
                    Database Connection Error
                </h2>

                <p style='
                    color:#64748b;
                    line-height:1.6;
                '>
                    Unable to load the department information.
                    Please check your MongoDB connection.
                </p>

            </div>

        </div>
    ");

}


/* =========================================================
   HELPER FUNCTIONS
========================================================= */

function e($value): string
{
    return htmlspecialchars(
        (string)($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}


/* ---------------------------------------------------------
   Normalize text
--------------------------------------------------------- */

function normalizeText($value): string
{
    $value = strtolower(
        trim(
            (string)($value ?? "")
        )
    );

    $value = preg_replace(
        '/[^a-z0-9]+/',
        ' ',
        $value
    );

    return trim($value);
}


/* ---------------------------------------------------------
   Get field
--------------------------------------------------------- */

function getField(
    $document,
    array $fields,
    $default = ""
) {

    if (!$document) {
        return $default;
    }

    foreach ($fields as $field) {

        if (
            isset($document[$field]) &&
            $document[$field] !== null &&
            $document[$field] !== ""
        ) {

            return $document[$field];

        }

    }

    return $default;
}


/* ---------------------------------------------------------
   Student ID
--------------------------------------------------------- */

function getStudentId($student): string
{
    return (string)getField(
        $student,
        [
            "student_number",
            "student_id",
            "studentId",
            "id_number",
            "id",
            "studentID"
        ],
        ""
    );
}


/* ---------------------------------------------------------
   Student name
--------------------------------------------------------- */

function getStudentName($student): string
{

    $fullName = getField(
        $student,
        [
            "full_name",
            "fullname",
            "name"
        ],
        ""
    );

    if ($fullName !== "") {
        return trim($fullName);
    }


    $first = getField(
        $student,
        [
            "first_name",
            "firstname",
            "firstName"
        ]
    );

    $middle = getField(
        $student,
        [
            "middle_name",
            "middlename",
            "middleName"
        ]
    );

    $last = getField(
        $student,
        [
            "last_name",
            "lastname",
            "lastName"
        ]
    );


    $name = trim(
        $first .
        " " .
        ($middle !== "" ? $middle . " " : "") .
        $last
    );


    return $name !== ""
        ? $name
        : "Unknown Student";
}


/* ---------------------------------------------------------
   Department
--------------------------------------------------------- */

function getDepartment($student): string
{
    return strtoupper(
        trim(
            (string)getField(
                $student,
                [
                    "department",
                    "dept",
                    "department_code"
                ],
                ""
            )
        )
    );
}


/* ---------------------------------------------------------
   OJT status
--------------------------------------------------------- */

function getOjtStatus($student): string
{

    $status = trim(
        (string)getField(
            $student,
            [
                "ojt_status",
                "status"
            ],
            "Pending"
        )
    );

    return $status !== ""
        ? $status
        : "Pending";
}


/* =========================================================
   DOCUMENT HELPERS
========================================================= */

/*
 * These are the legacy/single-record document fields
 * already used by your OJTRACK system.
 */

$legacyDocumentFields = [

    "reg_form" => [
        "reg_form",
        "registration_form",
        "registration",
        "registration_file"
    ],

    "cv" => [
        "cv",
        "resume",
        "curriculum_vitae"
    ],

    "mou" => [
        "mou",
        "memorandum_of_understanding",
        "mou_file"
    ],

    "endorsement" => [
        "endorsement",
        "endorsement_letter",
        "endorsement_file"
    ],

    "other" => [
        "other",
        "other_document",
        "other_file"
    ]

];


/*
 * Determines whether a value actually contains
 * a submitted file/path.
 */

function hasDocumentValue($value): bool
{

    if ($value === null) {
        return false;
    }

    if (is_string($value)) {
        return trim($value) !== "";
    }

    if (is_bool($value)) {
        return $value === true;
    }

    if (is_numeric($value)) {
        return (float)$value > 0;
    }

    if (is_array($value)) {

        foreach ($value as $item) {

            if (hasDocumentValue($item)) {
                return true;
            }

        }

    }

    return false;
}


/*
 * Normalize document status.
 */

function normalizeDocumentStatus($status): string
{

    $status = strtolower(
        trim(
            (string)($status ?? "")
        )
    );

    $status = str_replace(
        [
            "_",
            "-"
        ],
        " ",
        $status
    );

    return trim($status);
}


/*
 * Approved document?
 */

function isApprovedDocument($document): bool
{

    if (
        !is_array($document) &&
        !($document instanceof ArrayAccess)
    ) {
        return false;
    }

    /*
     * Direct status
     */

    $status = normalizeDocumentStatus(
        getField(
            $document,
            [
                "status",
                "document_status",
                "approval_status",
                "review_status"
            ],
            ""
        )
    );

    if (
        in_array(
            $status,
            [
                "approved",
                "complete",
                "completed",
                "verified"
            ],
            true
        )
    ) {

        return true;

    }


    /*
     * Boolean approval fields
     */

    $approved = getField(
        $document,
        [
            "approved",
            "is_approved",
            "verified",
            "is_verified"
        ],
        null
    );

    if (
        $approved === true ||
        $approved === 1 ||
        $approved === "1"
    ) {

        return true;

    }


    return false;
}


/*
 * Rejected document?
 */

function isRejectedDocument($document): bool
{

    $status = normalizeDocumentStatus(
        getField(
            $document,
            [
                "status",
                "document_status",
                "approval_status",
                "review_status"
            ],
            ""
        )
    );

    return in_array(
        $status,
        [
            "rejected",
            "declined",
            "denied"
        ],
        true
    );

}


/*
 * Get document file/path from a document record.
 */

function getDocumentFile($document): string
{

    if (!is_array($document)) {
        return "";
    }

    $value = getField(
        $document,
        [
            "file_path",
            "file",
            "file_url",
            "document_path",
            "document_file",
            "filename",
            "file_name",
            "uploaded_file",
            "path",
            "url"
        ],
        ""
    );

    if (is_array($value)) {

        foreach ($value as $item) {

            if (is_string($item) && trim($item) !== "") {
                return trim($item);
            }

        }

        return "";

    }

    return trim((string)$value);
}

function formatMonitoringDocumentDate($value): string
{
    try {
        if ($value instanceof MongoDB\BSON\UTCDateTime) {
            return $value->toDateTime()
                ->setTimezone(new DateTimeZone('Asia/Manila'))
                ->format('M d, Y h:i A');
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('Asia/Manila'))
                ->format('M d, Y h:i A');
        }

        if (is_string($value) && trim($value) !== '') {
            $timestamp = strtotime($value);
            if ($timestamp !== false) {
                return date('M d, Y h:i A', $timestamp);
            }
        }
    } catch (Throwable $e) {
        error_log('Document date formatting failed: ' . $e->getMessage());
    }

    return '';
}


/*
 * Get requirement name.
 */

function getRequirementName($document): string
{

    return trim(
        (string)getField(
            $document,
            [
                "requirement_name",
                "document_name",
                "document_type",
                "requirement",
                "name",
                "title"
            ],
            ""
        )
    );

}


/*
 * Get requirement ID.
 */

function getRequirementId($document): string
{

    return trim(
        (string)getField(
            $document,
            [
                "requirement_id",
                "requirementId",
                "document_requirement_id"
            ],
            ""
        )
    );

}


/*
 * Map a requirement name to a legacy document field.
 */

function mapRequirementToLegacyField(
    string $requirementName
): ?string {

    $name = normalizeText(
        $requirementName
    );

    if ($name === "") {
        return null;
    }


    $mapping = [

        "registration form" => "reg_form",
        "registration" => "reg_form",
        "ojt registration form" => "reg_form",

        "curriculum vitae" => "cv",
        "cv" => "cv",
        "resume" => "cv",
        "resume cv" => "cv",

        "memorandum of understanding" => "mou",
        "memorandum understanding" => "mou",
        "mou" => "mou",

        "endorsement" => "endorsement",
        "endorsement letter" => "endorsement",

        "other" => "other"

    ];


    if (
        isset($mapping[$name])
    ) {

        return $mapping[$name];

    }


    foreach ($mapping as $key => $field) {

        if (
            str_contains(
                $name,
                $key
            )
        ) {

            return $field;

        }

    }


    return null;
}


/*
 * Compare requirement/document names.
 */

function sameRequirementName(
    string $a,
    string $b
): bool {

    $a = normalizeText($a);
    $b = normalizeText($b);

    if (
        $a === "" ||
        $b === ""
    ) {
        return false;
    }

    if ($a === $b) {
        return true;
    }

    if (
        str_contains($a, $b) ||
        str_contains($b, $a)
    ) {
        return true;
    }

    $legacyA =
        mapRequirementToLegacyField($a);

    $legacyB =
        mapRequirementToLegacyField($b);

    return (
        $legacyA !== null &&
        $legacyA === $legacyB
    );
}


/* =========================================================
   DEPARTMENTS
========================================================= */

$allowedDepartments = [

    "COA",
    "COE",
    "CCST",
    "CAS",
    "CTED",
    "CTHM",
    "CBAM"

];

$departmentAliases = [
    "COA" => ["COA"],
    "COE" => ["COE", "CCSE"],
    "CCST" => ["CCST"],
    "CAS" => ["CAS"],
    "CTED" => ["CTED"],
    "CTHM" => ["CTHM", "HM"],
    "CBAM" => ["CBAM", "BA"]
];


/* =========================================================
   SELECTED DEPARTMENT
========================================================= */

$requestedDepartment = strtoupper(trim((string)($_GET["department"] ?? "")));
$selectedDepartment = "";
foreach ($departmentAliases as $departmentCode => $aliases) {
    if (in_array($requestedDepartment, $aliases, true)) {
        $selectedDepartment = $departmentCode;
        break;
    }
}

/* =========================================================
   LOAD REQUIRED DOCUMENT REQUIREMENTS
========================================================= */

$requiredRequirements = [];

if ($requirementsColl !== null) {

    try {

        $requirementCursor =
            $requirementsColl->find(
                [
                    "is_required" => [
                        '$in' => [
                            true,
                            1,
                            "1"
                        ]
                    ],

                    "status" => [
                        '$nin' => [
                            "Inactive",
                            "inactive",
                            "Disabled",
                            "disabled"
                        ]
                    ]
                ],
                [
                    "sort" => [
                        "_id" => 1
                    ]
                ]
            );


        foreach ($requirementCursor as $requirement) {

            $requirementName =
                trim(
                    (string)getField(
                        $requirement,
                        [
                            "requirement_name",
                            "name",
                            "title"
                        ],
                        ""
                    )
                );


            if ($requirementName === "") {
                continue;
            }


            $requiredRequirements[] = [

                "id" =>
                    (string)getField(
                        $requirement,
                        [
                            "_id",
                            "requirement_id",
                            "id"
                        ],
                        ""
                    ),

                "name" =>
                    $requirementName,

                "deadline" =>
                    (string)getField(
                        $requirement,
                        [
                            "deadline"
                        ],
                        ""
                    )

            ];

        }

    } catch (Throwable $e) {

        error_log(
            "Document requirements load error: " .
            $e->getMessage()
        );

        $requiredRequirements = [];

    }

}

$requiredRequirementsById = [];
foreach ($requiredRequirements as $requirement) {
    if ($requirement["id"] !== "") {
        $requiredRequirementsById[strtolower($requirement["id"])] = $requirement;
    }
}


/* =========================================================
   LOAD STUDENTS
========================================================= */

$students = [];


try {

    $studentConditions = [];
    if ($selectedDepartment !== "") {
        $studentConditions[] = [
            '$or' => [
                ["department" => ['$in' => $departmentAliases[$selectedDepartment]]],
                ["dept" => ['$in' => $departmentAliases[$selectedDepartment]]],
                ["department_code" => ['$in' => $departmentAliases[$selectedDepartment]]]
            ]
        ];
    }

    $studentFilter = $studentConditions === []
        ? []
        : ['$and' => $studentConditions];

    $cursor =
        $studentsColl->find(
            $studentFilter,
            [
                "sort" => [
                    "_id" => -1
                ]
            ]
        );


    foreach ($cursor as $student) {

        $studentId =
            getStudentId($student);


        if ($studentId === "") {
            continue;
        }

        $studentReviewStatus = strtolower(trim((string)getField(
            $student,
            ["documents_approval_status"],
            ""
        )));
        $studentReviewNote = trim((string)getField(
            $student,
            ["documents_review_note"],
            ""
        ));


        /* =================================================
           DEPLOYMENT
        ================================================= */

        $deployment = null;

        try {

            $deployment =
                $deploymentsColl->findOne(
                    [
                        "student_id" =>
                            $studentId
                    ]
                );


            /*
             * Fallback for alternate ID field.
             */

            if (!$deployment) {

                $deployment =
                    $deploymentsColl->findOne(
                        [
                            "studentId" =>
                                $studentId
                        ]
                    );

            }

        } catch (Throwable $e) {

            $deployment = null;

        }


        /* =================================================
           COMPANY
        ================================================= */

        $companyName =
            trim(
                (string)getField(
                    $deployment ?? [],
                    [
                        "company_name",
                        "ojt_company",
                        "company"
                    ],
                    ""
                )
            );


        if ($companyName === "") {

            $companyName =
                trim(
                    (string)getField(
                        $student,
                        [
                            "ojt_company",
                            "company_name",
                            "company"
                        ],
                        ""
                    )
                );

        }


        $company = null;


        if ($companyName !== "") {

            try {

                $company =
                    $companiesColl->findOne(
                        [
                            "company_name" =>
                                $companyName
                        ]
                    );


                /*
                 * Case-insensitive fallback.
                 */

                if (!$company) {

                    $company =
                        $companiesColl->findOne(
                            [
                                "company_name" => [
                                    '$regex' =>
                                        "^" .
                                        preg_quote(
                                            $companyName,
                                            "/"
                                        ) .
                                        "$",
                                    '$options' => "i"
                                ]
                            ]
                        );

                }

            } catch (Throwable $e) {

                $company = null;

            }

        }


        /* =================================================
           GET ALL DOCUMENT RECORDS
           
           IMPORTANT:
           We use find(), NOT findOne().
           This means every document record belonging
           to the student is examined.
        ================================================= */

        $studentDocumentsRaw = [];


        try {

            $documentFilters = [];
            $studentIdentifiers = [$studentId];
            foreach (
                [
                    "student_number",
                    "student_id",
                    "studentId",
                    "studentID",
                    "id_number",
                    "school_id",
                    "id"
                ] as $studentIdentifierField
            ) {
                $identifier = trim((string)getField($student, [$studentIdentifierField], ""));
                if ($identifier !== "") {
                    $studentIdentifiers[] = $identifier;
                }
            }
            $studentIdentifiers = array_values(array_unique($studentIdentifiers));

            foreach (
                [
                    "student_id",
                    "student_number",
                    "studentId",
                    "studentID",
                    "id_number",
                    "school_id",
                    "id"
                ] as $identifierField
            ) {
                foreach ($studentIdentifiers as $identifier) {
                    $documentFilters[] = [
                        $identifierField => $identifier
                    ];

                    if (ctype_digit($identifier)) {
                        $documentFilters[] = [
                            $identifierField => (int)$identifier
                        ];
                    }
                }
            }


            $studentDocumentsRaw =
                iterator_to_array(
                    $documentsColl->find(
                        [
                            '$or' =>
                                $documentFilters
                        ],
                        [
                            "sort" => [
                                "_id" => -1
                            ]
                        ]
                    )
                );


        } catch (Throwable $e) {

            error_log(
                "Document lookup error for " .
                $studentId .
                ": " .
                $e->getMessage()
            );

            $studentDocumentsRaw = [];

        }


        /* =================================================
           BUILD NORMALIZED DOCUMENT LIST
        ================================================= */

        $normalizedDocuments = [];


        /*
         * Track legacy fields so that they are not
         * duplicated when processing multiple records.
         */

        $legacyProcessed = [

            "reg_form" => false,
            "cv" => false,
            "mou" => false,
            "endorsement" => false,
            "other" => false

        ];


        foreach (
            $studentDocumentsRaw
            as $documentRecord
        ) {


            /* =============================================
               1. LEGACY/SINGLE RECORD FIELDS
            ============================================= */

            foreach (
                $legacyDocumentFields
                as $legacyKey => $fieldNames
            ) {

                $fileValue =
                    getField(
                        $documentRecord,
                        $fieldNames,
                        ""
                    );


                if (
                    !hasDocumentValue(
                        $fileValue
                    )
                ) {

                    continue;

                }


                /*
                 * If there is already a better
                 * record for this legacy field,
                 * don't duplicate it.
                 */

                if (
                    $legacyProcessed[
                        $legacyKey
                    ]
                ) {

                    continue;

                }


                $legacyProcessed[
                    $legacyKey
                ] = true;


                $displayName = match (
                    $legacyKey
                ) {

                    "reg_form" =>
                        "Registration Form",

                    "cv" =>
                        "Curriculum Vitae / Resume",

                    "mou" =>
                        "Memorandum of Understanding",

                    "endorsement" =>
                        "Endorsement Letter",

                    default =>
                        "Other Document"

                };


                $normalizedDocuments[] = [

                    "key" =>
                        $legacyKey,

                    "name" =>
                        $displayName,

                    "requirement_id" =>
                        "",

                    "file" =>
                        is_string($fileValue)
                            ? trim($fileValue)
                            : "",

                    "status" =>
                        isApprovedDocument(
                            $documentRecord
                        ) || $studentReviewStatus === "approved"
                            ? "Approved"
                            : (
                                isRejectedDocument(
                                    $documentRecord
                                ) || $studentReviewStatus === "rejected"
                                    ? "Rejected"
                                    : "Pending"
                            ),

                    "submitted" => true,

                    "approved" =>
                        isApprovedDocument(
                            $documentRecord
                        ) || $studentReviewStatus === "approved",

                    "rejected" =>
                        isRejectedDocument(
                            $documentRecord
                        ) || $studentReviewStatus === "rejected",

                    "review_note" =>
                        $studentReviewNote,

                    "deadline" =>
                        "",

                    "uploaded_at" =>
                        formatMonitoringDocumentDate(
                            getField($documentRecord, ["date_uploaded", "uploaded_at", "created_at"], "")
                        ),

                    "source" =>
                        "documents"

                ];

            }


            /* =============================================
               2. MULTI-RECORD/DYNAMIC DOCUMENT
            ============================================= */

            $requirementId =
                getRequirementId($documentRecord);

            $matchedRequirement =
                $requiredRequirementsById[strtolower($requirementId)] ?? null;

            $requirementName =
                getRequirementName($documentRecord);

            if ($requirementName === "" && $matchedRequirement) {
                $requirementName = $matchedRequirement["name"];
            }


            $file =
                getDocumentFile(
                    $documentRecord
                );


            /*
             * If this record has a requirement name
             * and/or a file, treat it as a dynamic
             * document record.
             */

            if (
                $requirementName !== "" &&
                (
                    $file !== "" ||
                    isset(
                        $documentRecord["status"]
                    )
                )
            ) {


                /*
                 * Prevent the same requirement from
                 * being inserted twice if it already
                 * came from a legacy field.
                 */

                $duplicate = false;


                foreach (
                    $normalizedDocuments
                    as $existing
                ) {

                    $sameRequirementId =
                        $requirementId !== "" &&
                        $existing["requirement_id"] !== "" &&
                        strtolower($existing["requirement_id"]) === strtolower($requirementId);

                    $sameRequirementName =
                        ($requirementId === "" || $existing["requirement_id"] === "") &&
                        sameRequirementName(
                            $existing["name"],
                            $requirementName
                        );

                    if (
                        $sameRequirementId ||
                        $sameRequirementName
                    ) {

                        /*
                         * If the dynamic record has
                         * an actual file, prefer it.
                         */

                        if (
                            $file !== "" &&
                            $existing["file"] === ""
                        ) {

                            $existingIndex =
                                array_search(
                                    $existing,
                                    $normalizedDocuments,
                                    true
                                );


                            if (
                                $existingIndex !== false
                            ) {

                                $normalizedDocuments[
                                    $existingIndex
                                ] = [

                                    "key" =>
                                        $existing["key"],

                                    "name" =>
                                        $requirementName,

                                    "requirement_id" =>
                                        $requirementId,

                                    "file" =>
                                        $file,

                                    "status" =>
                                        isApprovedDocument(
                                            $documentRecord
                                        ) || $studentReviewStatus === "approved"
                                            ? "Approved"
                                            : (
                                                isRejectedDocument(
                                                    $documentRecord
                                                ) || $studentReviewStatus === "rejected"
                                                    ? "Rejected"
                                                    : "Pending"
                                            ),

                                    "submitted" =>
                                        true,

                                    "approved" =>
                                        isApprovedDocument(
                                            $documentRecord
                                        ) || $studentReviewStatus === "approved",

                                    "rejected" =>
                                        isRejectedDocument(
                                            $documentRecord
                                        ) || $studentReviewStatus === "rejected",

                                    "review_note" =>
                                        $studentReviewNote,

                                    "deadline" =>
                                        (string)getField(
                                            $documentRecord,
                                            ["deadline"],
                                            $matchedRequirement["deadline"] ?? ""
                                        ),

                                    "uploaded_at" =>
                                        formatMonitoringDocumentDate(
                                            getField($documentRecord, ["date_uploaded", "uploaded_at", "created_at"], "")
                                        ),

                                    "source" =>
                                        "documents"

                                ];

                            }

                        }


                        $duplicate = true;
                        break;

                    }

                }


                if (!$duplicate) {

                    $normalizedDocuments[] = [

                        "key" =>
                            mapRequirementToLegacyField(
                                $requirementName
                            ) ??
                            normalizeText(
                                $requirementName
                            ),

                        "name" =>
                            $requirementName,

                        "requirement_id" =>
                            $requirementId,

                        "file" =>
                            $file,

                        "status" =>
                            $file !== ""
                                ? (
                                    isApprovedDocument(
                                        $documentRecord
                                    ) || $studentReviewStatus === "approved"
                                        ? "Approved"
                                        : (
                                            isRejectedDocument(
                                                $documentRecord
                                            ) || $studentReviewStatus === "rejected"
                                                ? "Rejected"
                                                : "Pending"
                                        )
                                )
                                : "Missing",

                        "submitted" =>
                            $file !== "",

                        "approved" =>
                            $file !== "" &&
                            (
                                isApprovedDocument($documentRecord) ||
                                $studentReviewStatus === "approved"
                            ),

                        "rejected" =>
                            $file !== "" &&
                            (
                                isRejectedDocument($documentRecord) ||
                                $studentReviewStatus === "rejected"
                            ),

                        "review_note" =>
                            $studentReviewNote,

                        "deadline" =>
                            (string)getField(
                                $documentRecord,
                                ["deadline"],
                                $matchedRequirement["deadline"] ?? ""
                            ),

                        "uploaded_at" =>
                            formatMonitoringDocumentDate(
                                getField($documentRecord, ["date_uploaded", "uploaded_at", "created_at"], "")
                            ),

                        "source" =>
                            "documents"

                    ];

                }

            }

        }

        foreach ($studentDocumentsRaw as $documentRecord) {
            $storedCustomRequirements = (array)getField(
                $documentRecord,
                ["custom_requirements"],
                []
            );
            $storedCustomUploadDates = (array)getField(
                $documentRecord,
                ["custom_requirements_uploaded_at"],
                []
            );

            foreach ($storedCustomRequirements as $requirementId => $storedFile) {
                $requirement = $requiredRequirementsById[strtolower((string)$requirementId)] ?? null;
                $file = getDocumentFile(["file_path" => $storedFile]);
                if (!$requirement || $file === "") {
                    continue;
                }

                $alreadyAdded = false;
                foreach ($normalizedDocuments as $existing) {
                    if (
                        $existing["requirement_id"] !== "" &&
                        strtolower($existing["requirement_id"]) === strtolower((string)$requirementId)
                    ) {
                        $alreadyAdded = true;
                        break;
                    }
                }

                if ($alreadyAdded) {
                    continue;
                }

                $isApproved = $studentReviewStatus === "approved";
                $isRejected = $studentReviewStatus === "rejected";
                $normalizedDocuments[] = [
                    "key" => normalizeText($requirement["name"]),
                    "name" => $requirement["name"],
                    "requirement_id" => $requirement["id"],
                    "file" => $file,
                    "status" => $isApproved ? "Approved" : ($isRejected ? "Rejected" : "Pending"),
                    "submitted" => true,
                    "approved" => $isApproved,
                    "rejected" => $isRejected,
                    "deadline" => $requirement["deadline"],
                    "uploaded_at" => formatMonitoringDocumentDate(
                        $storedCustomUploadDates[$requirementId] ?? ""
                    ),
                    "review_note" => $studentReviewNote,
                    "source" => "documents"
                ];
            }
        }


        /* =================================================
           REQUIRED REQUIREMENTS

           If document_requirements exists, make sure
           every required requirement is represented.
        ================================================= */

        if (
            count(
                $requiredRequirements
            ) > 0
        ) {

            foreach (
                $requiredRequirements
                as $requirement
            ) {

                $requiredName =
                    $requirement["name"];

                $found = false;


                foreach (
                    $normalizedDocuments
                    as $existing
                ) {

                    $sameRequirementId =
                        $existing["requirement_id"] !== "" &&
                        strtolower($existing["requirement_id"]) === strtolower($requirement["id"]);
                    $sameRequirementName =
                        $existing["requirement_id"] === "" &&
                        sameRequirementName($existing["name"], $requiredName);

                    if ($sameRequirementId || $sameRequirementName) {

                        $found = true;
                        break;

                    }

                }


                /*
                 * Add Missing entry only when there is
                 * no matching document in documents.
                 */

                if (!$found) {

                    $normalizedDocuments[] = [

                        "key" =>
                            mapRequirementToLegacyField(
                                $requiredName
                            ) ??
                            normalizeText(
                                $requiredName
                            ),

                        "name" =>
                            $requiredName,

                        "requirement_id" =>
                            $requirement["id"],

                        "deadline" =>
                            $requirement["deadline"],

                        "uploaded_at" =>
                            "",

                        "file" =>
                            "",

                        "status" =>
                            "Missing",

                        "submitted" =>
                            false,

                        "approved" =>
                            false,

                        "rejected" =>
                            false,

                        "source" =>
                            "required"

                    ];

                }

            }

        }


        /* =================================================
           CALCULATE DOCUMENT COUNTS
        ================================================= */

        $documentTotal = 0;
        $documentSubmitted = 0;
        $documentApproved = 0;
        $documentPending = 0;
        $documentRejected = 0;
        $documentMissing = 0;


        $documentsToCount = $normalizedDocuments;
        if ($requiredRequirements) {
            $documentsToCount = array_values(array_filter(
                $normalizedDocuments,
                function (array $document) use ($requiredRequirements): bool {
                    foreach ($requiredRequirements as $requirement) {
                        if (
                            $document["requirement_id"] !== "" &&
                            strtolower($document["requirement_id"]) === strtolower($requirement["id"])
                        ) {
                            return true;
                        }

                        if (
                            $document["requirement_id"] === "" &&
                            sameRequirementName($document["name"], $requirement["name"])
                        ) {
                            return true;
                        }
                    }

                    return false;
                }
            ));
        }

        foreach ($documentsToCount as $document) {

            $documentTotal++;


            if (
                $document["submitted"]
            ) {

                $documentSubmitted++;

            }


            if (
                $document["approved"]
            ) {

                $documentApproved++;

            } elseif (
                $document["rejected"]
            ) {

                $documentRejected++;

            } elseif (
                $document["submitted"]
            ) {

                $documentPending++;

            } else {

                $documentMissing++;

            }

        }


        /* =================================================
           DETERMINE OVERALL DOCUMENT COMPLETION
        ================================================= */

        $documentsComplete = false;


        /*
         * If required requirements exist:
         *
         * ALL required documents must:
         * - exist
         * - be submitted
         * - be approved
         */

        if (
            count(
                $requiredRequirements
            ) > 0
        ) {

            $allRequiredApproved = true;


            foreach (
                $requiredRequirements
                as $required
            ) {

                $requirementFound = false;


                foreach (
                    $normalizedDocuments
                    as $document
                ) {

                    $sameRequirementId =
                        $document["requirement_id"] !== "" &&
                        strtolower($document["requirement_id"]) === strtolower($required["id"]);
                    $sameRequirementName =
                        $document["requirement_id"] === "" &&
                        sameRequirementName($document["name"], $required["name"]);

                    if ($sameRequirementId || $sameRequirementName) {

                        $requirementFound = true;


                        if (
                            !$document["approved"]
                        ) {

                            $allRequiredApproved = false;

                        }


                        break;

                    }

                }


                if (
                    !$requirementFound
                ) {

                    $allRequiredApproved = false;

                }

            }


            $documentsComplete =
                $allRequiredApproved;

        } else {

            /*
             * No dynamic requirement list.
             *
             * Use actual documents collection.
             *
             * At least one document must exist
             * and every submitted document must
             * be approved.
             */

            $documentsComplete =
                (
                    $documentTotal > 0 &&
                    $documentSubmitted > 0 &&
                    $documentApproved ===
                        $documentSubmitted &&
                    $documentPending === 0 &&
                    $documentRejected === 0 &&
                    $documentMissing === 0
                );

        }


        /* =================================================
           STUDENT INFORMATION
        ================================================= */

        $status =
            getOjtStatus(
                $student
            );


        $department =
            getDepartment(
                $student
            );


        /* =================================================
           COMPANY INFORMATION
        ================================================= */

        $companyAddress =
            getField(
                $company ?? [],
                [
                    "address",
                    "company_address",
                    "location"
                ],
                ""
            );


        $companyContact =
            getField(
                $company ?? [],
                [
                    "contact_number",
                    "phone",
                    "company_contact"
                ],
                ""
            );


        $companyEmail =
            getField(
                $company ?? [],
                [
                    "email",
                    "email_address",
                    "company_email"
                ],
                ""
            );


        $latitude =
            getField(
                $deployment ?? [],
                [
                    "latitude",
                    "company_latitude"
                ],
                getField(
                    $company ?? [],
                    [
                        "latitude",
                        "company_latitude"
                    ],
                    ""
                )
            );


        $longitude =
            getField(
                $deployment ?? [],
                [
                    "longitude",
                    "company_longitude"
                ],
                getField(
                    $company ?? [],
                    [
                        "longitude",
                        "company_longitude"
                    ],
                    ""
                )
            );


        /* =================================================
           ADD STUDENT
        ================================================= */

        $students[] = [

            "id" =>
                $studentId,

            "name" =>
                getStudentName(
                    $student
                ),

            "first_name" =>
                getField(
                    $student,
                    [
                        "first_name",
                        "firstname",
                        "firstName"
                    ]
                ),

            "middle_name" =>
                getField(
                    $student,
                    [
                        "middle_name",
                        "middlename",
                        "middleName"
                    ]
                ),

            "last_name" =>
                getField(
                    $student,
                    [
                        "last_name",
                        "lastname",
                        "lastName"
                    ]
                ),

            "department" =>
                $department,

            "program" =>
                getField(
                    $student,
                    [
                        "academic_program",
                        "program",
                        "course"
                    ]
                ),

            "major" =>
                getField(
                    $student,
                    [
                        "major",
                        "specialization",
                        "concentration"
                    ]
                ),

            "section" =>
                getField(
                    $student,
                    [
                        "section",
                        "section_name",
                        "class_section"
                    ]
                ),

            "year_level" =>
                getField(
                    $student,
                    [
                        "year_level",
                        "year",
                        "yearLevel"
                    ]
                ),

            "email" =>
                getField(
                    $student,
                    [
                        "email_address",
                        "email"
                    ]
                ),

            "contact" =>
                getField(
                    $student,
                    [
                        "contact_number",
                        "phone",
                        "phone_number"
                    ]
                ),

            "address" =>
                getField(
                    $student,
                    [
                        "address",
                        "home_address"
                    ]
                ),

            "gender" =>
                getField(
                    $student,
                    [
                        "gender"
                    ]
                ),

            "birthdate" =>
                getField(
                    $student,
                    [
                        "birthdate",
                        "birth_date",
                        "date_of_birth"
                    ]
                ),

            "company" =>
                $companyName,

            "company_address" =>
                $companyAddress,

            "company_contact" =>
                $companyContact,

            "company_email" =>
                $companyEmail,

            "latitude" =>
                $latitude,

            "longitude" =>
                $longitude,

            "status" =>
                $status,

            "documents_complete" =>
                $documentsComplete,

            "documents_approval_status" =>
                $studentReviewStatus,

            "approval_status" =>
                $documentsComplete ? "Approved" : "Pending",

            "documents_review_note" =>
                $studentReviewNote,

            "document_total" =>
                $documentTotal,

            "document_submitted" =>
                $documentSubmitted,

            "document_approved" =>
                $documentApproved,

            "document_pending" =>
                $documentPending,

            "document_rejected" =>
                $documentRejected,

            "document_missing" =>
                $documentMissing,

            "documents" =>
                $normalizedDocuments

        ];

    }


} catch (Throwable $e) {

    error_log(
        "Department student loading error: " .
        $e->getMessage()
    );

}


/* =========================================================
   STATUS COUNTS

   These are calculated from the actual students array
   instead of relying only on MongoDB countDocuments.
========================================================= */

$totalStudents =
    count($students);

$deployedStudents = 0;
foreach ($students as $student) {

    $studentStatus =
        strtolower(
            trim(
                (string)$student["status"]
            )
        );

    if ($studentStatus === "deployed") {
        $deployedStudents++;
    }

}


/* =========================================================
   DOCUMENT COMPLETION COUNT
========================================================= */

$completedDocumentsStudents = 0;

foreach ($students as $student) {

    if (
        $student["documents_complete"]
    ) {

        $completedDocumentsStudents++;

    }

}


/* =========================================================
   JSON
========================================================= */

$bulkDownloadUrl =
    (string)($_SERVER["PHP_SELF"] ?? "manage_departments.php") .
    "?" .
    http_build_query([
        "download_documents" => "zip",
        "department" => $selectedDepartment
    ]);

function sendManageDepartmentZipError(
    int $status,
    string $message
): void {
    http_response_code($status);
    header("Content-Type: application/json; charset=UTF-8");
    echo json_encode(
        ["success" => false, "message" => $message],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function safeManageDepartmentZipEntryBase(
    string $label
): string {
    $safe = preg_replace('/[^\pL\pN_-]+/u', "_", trim($label));
    $safe = trim((string)$safe, "_-");

    return $safe !== "" ? $safe : "Document";
}

function resolveManageDepartmentZipFile(
    string $storedPath,
    string $projectRoot
): ?string {
    $storedPath = trim(str_replace("\\", "/", $storedPath));
    while (str_starts_with($storedPath, "./")) {
        $storedPath = substr($storedPath, 2);
    }

    if (
        $storedPath === "" ||
        str_contains($storedPath, "\0") ||
        str_starts_with($storedPath, "/") ||
        preg_match('/^[a-z]:\//i', $storedPath) ||
        preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $storedPath) ||
        in_array("..", explode("/", $storedPath), true)
    ) {
        return null;
    }

    $lowerPath = strtolower($storedPath);
    $storageRoots = [];
    if (str_starts_with($lowerPath, "students/uploads/")) {
        $storageRoots[] = [
            $projectRoot . DIRECTORY_SEPARATOR . "students" . DIRECTORY_SEPARATOR . "uploads",
            substr($storedPath, strlen("students/uploads/"))
        ];
    } elseif (str_starts_with($lowerPath, "uploads/")) {
        $relativeFile = substr($storedPath, strlen("uploads/"));
        $storageRoots[] = [
            $projectRoot . DIRECTORY_SEPARATOR . "uploads",
            $relativeFile
        ];
        $storageRoots[] = [
            $projectRoot . DIRECTORY_SEPARATOR . "students" . DIRECTORY_SEPARATOR . "uploads",
            $relativeFile
        ];
    } elseif (str_starts_with($lowerPath, "students_documents/")) {
        $storageRoots[] = [
            $projectRoot . DIRECTORY_SEPARATOR . "students_documents",
            substr($storedPath, strlen("students_documents/"))
        ];
    }

    foreach ($storageRoots as [$root, $relativeFile]) {
        $resolvedRoot = realpath($root);
        if ($resolvedRoot === false) {
            continue;
        }

        $resolvedFile = realpath(
            $resolvedRoot . DIRECTORY_SEPARATOR .
            str_replace("/", DIRECTORY_SEPARATOR, $relativeFile)
        );
        if (
            $resolvedFile === false ||
            !is_file($resolvedFile) ||
            !is_readable($resolvedFile)
        ) {
            continue;
        }

        $rootPrefix = rtrim($resolvedRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $isInsideRoot = DIRECTORY_SEPARATOR === "\\"
            ? strncasecmp($resolvedFile, $rootPrefix, strlen($rootPrefix)) === 0
            : str_starts_with($resolvedFile, $rootPrefix);
        if ($isInsideRoot) {
            return $resolvedFile;
        }
    }

    return null;
}

if (($_GET["download_documents"] ?? "") === "zip") {
    if (!class_exists(ZipArchive::class)) {
        sendManageDepartmentZipError(
            500,
            "ZIP downloads are unavailable because the server ZIP extension is not enabled."
        );
    }
    if ($students === []) {
        sendManageDepartmentZipError(
            404,
            "No students were found in this records view."
        );
    }

    $tempZipPath = tempnam(sys_get_temp_dir(), "ojtrack-department-docs-");
    if ($tempZipPath === false) {
        sendManageDepartmentZipError(
            500,
            "The ZIP file could not be prepared on the server."
        );
    }

    $zip = new ZipArchive();
    try {
        if ($zip->open($tempZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("The ZIP file could not be created.");
        }

        $projectRoot = __DIR__;
        $usedStudentFolders = [];
        $emptyStudentFolders = [];
        $documentCount = 0;

        foreach ($students as $student) {
            $studentName = trim((string)($student["name"] ?? "Student"));
            $studentId = trim((string)($student["id"] ?? ""));
            $folderBase = safeManageDepartmentZipEntryBase($studentName) .
                "_" .
                safeManageDepartmentZipEntryBase(
                    $studentId !== "" ? $studentId : "student"
                );
            $studentFolder = $folderBase;
            $folderSuffix = 2;
            while (isset($usedStudentFolders[strtolower($studentFolder)])) {
                $studentFolder = $folderBase . "_" . $folderSuffix;
                $folderSuffix++;
            }
            $usedStudentFolders[strtolower($studentFolder)] = true;

            $studentUsedNames = [];
            $studentSeenFiles = [];
            foreach (($student["documents"] ?? []) as $document) {
                $storedPath = trim((string)($document["file"] ?? ""));
                if ($storedPath === "") {
                    continue;
                }

                $resolvedPath = resolveManageDepartmentZipFile(
                    $storedPath,
                    $projectRoot
                );
                if ($resolvedPath === null) {
                    throw new RuntimeException(
                        "An uploaded document is unavailable. No ZIP was created."
                    );
                }

                $fileKey = DIRECTORY_SEPARATOR === "\\"
                    ? strtolower($resolvedPath)
                    : $resolvedPath;
                if (isset($studentSeenFiles[$fileKey])) {
                    continue;
                }
                $studentSeenFiles[$fileKey] = true;

                $entryBase = safeManageDepartmentZipEntryBase(
                    (string)($document["name"] ?? "Document")
                );
                $extension = strtolower(pathinfo($resolvedPath, PATHINFO_EXTENSION));
                if (!preg_match('/^[a-z0-9]{1,10}$/', $extension)) {
                    $extension = "";
                }

                $entryName = $entryBase .
                    ($extension !== "" ? "." . $extension : "");
                $duplicateIndex = 2;
                while (isset($studentUsedNames[strtolower($entryName)])) {
                    $entryName = $entryBase .
                        "_" .
                        $duplicateIndex .
                        ($extension !== "" ? "." . $extension : "");
                    $duplicateIndex++;
                }
                $studentUsedNames[strtolower($entryName)] = true;

                if (!$zip->addFile($resolvedPath, $studentFolder . "/" . $entryName)) {
                    throw new RuntimeException(
                        "A document could not be added to the ZIP file."
                    );
                }
                $documentCount++;
            }

            if ($studentSeenFiles === []) {
                $emptyStudentFolders[] = $studentFolder;
            }
        }

        if ($documentCount === 0) {
            throw new RuntimeException(
                "No uploaded documents were found for students in this records view."
            );
        }

        foreach ($emptyStudentFolders as $studentFolder) {
            if (!$zip->addEmptyDir($studentFolder)) {
                throw new RuntimeException(
                    "A student folder could not be added to the ZIP file."
                );
            }
        }
        if (!$zip->close()) {
            throw new RuntimeException("The ZIP file could not be completed.");
        }

        session_write_close();
        header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
        header("X-Content-Type-Options: nosniff");
        header("Content-Type: application/zip");
        header(
            'Content-Disposition: attachment; filename="Student_OJT_Document_Records.zip"'
        );
        header("Content-Length: " . filesize($tempZipPath));
        header("X-Document-Count: " . $documentCount);
        header("X-Student-Count: " . count($students));
        readfile($tempZipPath);
        unlink($tempZipPath);
        exit;
    } catch (Throwable $error) {
        $zip->close();
        if (is_file($tempZipPath)) {
            unlink($tempZipPath);
        }

        error_log(
            "Department student document ZIP failed: " .
            $error->getMessage()
        );
        sendManageDepartmentZipError(
            500,
            $error instanceof RuntimeException
                ? $error->getMessage()
                : "The student document ZIP could not be created."
        );
    }
}

$studentsJson =
    json_encode(
        $students,
        JSON_HEX_TAG |
        JSON_HEX_APOS |
        JSON_HEX_AMP |
        JSON_HEX_QUOT |
        JSON_UNESCAPED_UNICODE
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
    OJTRACK - Department Management
</title>

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"
>

<style>

/* =========================================================
   GLOBAL
========================================================= */

*{
    margin:0;
    padding:0;
    box-sizing:border-box;
    font-family:
        Inter,
        system-ui,
        -apple-system,
        "Segoe UI",
        Roboto,
        Arial,
        sans-serif;
}

body{
    background:#eef2f7;
    min-height:100vh;
    color:#0f172a;
}


/* =========================================================
   MAIN
========================================================= */

.main{
    margin-left:260px;
    padding:25px;
    width:calc(100% - 260px);
}


/* =========================================================
   HEADER
========================================================= */

.header{
    background:white;
    padding:20px 22px;
    border-radius:15px;
    margin-bottom:20px;
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:15px;
    box-shadow:
        0 8px 25px rgba(16,24,40,.05);
}

.header h1{
    color:#145214;
    font-size:24px;
    margin-bottom:5px;
}

.header p{
    color:#64748b;
    font-size:13px;
}

.header-badge{
    background:#e8f5e8;
    color:#145214;
    padding:10px 15px;
    border-radius:20px;
    font-weight:800;
    font-size:13px;
    white-space:nowrap;
}


/* =========================================================
   SUMMARY
========================================================= */

.summary-cards{
    display:grid;
    grid-template-columns:
        repeat(3,minmax(180px,1fr));
    gap:18px;
    margin-bottom:20px;
}

.summary-card{
    position:relative;
    background:white;
    padding:20px;
    border-radius:15px;
    box-shadow:
        0 8px 25px rgba(16,24,40,.05);
    overflow:hidden;
    transition:.25s;
}

.summary-card:hover{
    transform:translateY(-4px);
    box-shadow:
        0 15px 35px rgba(16,24,40,.1);
}

.summary-card::before{
    content:"";
    position:absolute;
    left:0;
    top:0;
    width:100%;
    height:5px;
    background:
        linear-gradient(
            90deg,
            #145214,
            #39b54a
        );
}

.summary-icon{
    width:45px;
    height:45px;
    border-radius:12px;
    display:flex;
    align-items:center;
    justify-content:center;
    background:#eaf6ea;
    color:#145214;
    font-size:20px;
    margin-bottom:12px;
}

.summary-card.pending .summary-icon{
    background:#fff4e5;
    color:#f97316;
}

.summary-card.approved .summary-icon{
    background:#e8f8f0;
    color:#10b981;
}

.summary-card.rejected .summary-icon{
    background:#feecec;
    color:#ef4444;
}

.summary-card.documents .summary-icon{
    background:#e8f0ff;
    color:#2563eb;
}

.summary-card h3{
    font-size:13px;
    color:#64748b;
    margin-bottom:5px;
}

.summary-card .number{
    font-size:30px;
    font-weight:900;
}


.controls{
    display:flex;
    align-items:center;
    gap:14px;
    margin-bottom:20px;
}

/* =========================================================
   CONTROLS
========================================================= */

.controls{
    background:white;
    padding:15px;
    border-radius:13px;
    box-shadow:
        0 6px 20px rgba(16,24,40,.04);
}

.student-search-tools{
    display:flex;
    align-items:center;
    flex-wrap:nowrap;
    gap:7px;
    flex:1 1 auto;
    min-width:0;
    width:100%;
    max-width:none;
}

.search-wrapper{
    position:relative;
    flex:1 1 155px;
    width:155px;
    max-width:210px;
    min-width:0;
}

.search-wrapper input{
    width:100%;
    min-height:44px;
    padding:12px 15px;
    border:1px solid #e2e8f0;
    border-radius:10px;
    outline:none;
    font-size:14px;
    transition:.2s;
}

.search-wrapper input:focus{
    border-color:#39b54a;
    box-shadow:
        0 0 0 3px rgba(57,181,74,.1);
}

.student-search-button,
.student-sort-button,
.student-filter-toggle{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:7px;
    min-width:44px;
    min-height:44px;
    padding:0 13px;
    border:0;
    border-radius:10px;
    background:linear-gradient(135deg,#145214,#1f7a1f);
    color:#fff;
    font-size:13px;
    font-weight:800;
    cursor:pointer;
    transition:transform .2s ease,box-shadow .2s ease,background .2s ease;
}

.student-search-button,
.student-sort-button,
.student-filter-toggle{
    border:1px solid #d5e4d5;
    background:#fff;
    color:#145214;
    box-shadow:none;
}

.student-search-button:hover,
.student-search-button:active,
.student-sort-button:hover,
.student-sort-button:active,
.student-sort-button[aria-pressed="true"],
.student-filter-toggle:hover,
.student-filter-toggle[aria-expanded="true"]{
    border-color:#1f7a1f;
    background:#1f7a1f;
    color:#fff;
    transform:translateY(-1px);
    box-shadow:0 5px 12px rgba(20,82,20,.16);
}

.student-search-button:focus-visible,
.student-sort-button:focus-visible,
.student-filter-toggle:focus-visible,
.student-filter-option:focus-visible{
    outline:3px solid rgba(57,181,74,.35);
    outline-offset:2px;
}

.student-filter-dropdown{
    position:relative;
    flex:1 1 105px;
    min-width:0;
}

.student-filter-toggle{
    width:100%;
    min-width:0;
    max-width:none;
    padding:0 7px;
    font-size:12px;
    white-space:nowrap;
}

.student-filter-toggle > span{
    min-width:0;
    max-width:110px;
    overflow:hidden;
    text-overflow:ellipsis;
    white-space:nowrap;
}

.student-filter-menu{
    position:absolute;
    top:calc(100% + 6px);
    left:0;
    z-index:20;
    display:grid;
    gap:4px;
    min-width:100%;
    max-height:min(60vh,320px);
    padding:6px;
    overflow-y:auto;
    border:1px solid #dce8dc;
    border-radius:10px;
    background:#fff;
    box-shadow:0 10px 24px rgba(16,24,40,.14);
}

.student-filter-menu[hidden]{
    display:none;
}

.student-filter-option{
    display:flex;
    align-items:center;
    width:100%;
    min-height:36px;
    padding:8px 10px;
    border:0;
    border-radius:7px;
    color:#145214;
    background:transparent;
    font:inherit;
    font-size:12px;
    font-weight:700;
    text-align:left;
    cursor:pointer;
}

.student-filter-option:hover,
.student-filter-option[aria-checked="true"]{
    color:#fff;
    background:linear-gradient(135deg,#145214,#1f7a1f);
}

.student-search-button{
    width:44px;
    flex:0 0 44px;
    padding:0;
}

.student-sort-button{
    flex:0 0 auto;
    padding:0 10px;
}

#sectionFilterMenu{
    right:0;
    left:auto;
}

@media(max-width:1100px){
    .controls{
        flex-direction:column;
        align-items:flex-start;
    }

    .student-search-tools{
        width:100%;
        flex:1 1 auto;
        max-width:100%;
        flex-wrap:wrap;
        justify-content:flex-start;
    }
}

@media(max-width:650px){
    .student-search-tools{
        min-width:0;
        flex-wrap:wrap;
    }

    .student-search-tools .search-wrapper{
        flex:1 1 190px;
        width:auto;
    }
}

/* =========================================================
   BULK DOCUMENT DOWNLOAD
========================================================= */

.bulk-document-download{
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:20px;
    margin-bottom:20px;
    padding:17px 19px;
    background:white;
    border:1px solid #dce9dc;
    border-radius:13px;
    box-shadow:0 6px 20px rgba(16,24,40,.04);
}

.bulk-document-download-copy{
    min-width:0;
}

.bulk-document-download-copy strong{
    display:block;
    margin-bottom:5px;
    color:#145214;
    font-size:15px;
}

.bulk-document-download-hint{
    color:#64748b;
    font-size:13px;
    line-height:1.5;
}

.bulk-document-download-feedback{
    min-height:1.25em;
    margin-top:5px;
    color:#166534;
    font-size:12px;
}

.bulk-document-download-feedback.error{
    color:#b91c1c;
}

.bulk-document-download-button{
    display:inline-flex;
    flex:0 0 auto;
    align-items:center;
    justify-content:center;
    gap:9px;
    min-height:44px;
    padding:0 17px;
    border:0;
    border-radius:10px;
    background:linear-gradient(135deg,#145214,#1f7a1f);
    color:white;
    font-size:13px;
    font-weight:800;
    cursor:pointer;
    box-shadow:0 5px 12px rgba(20,82,20,.18);
    transition:transform .2s ease,box-shadow .2s ease,opacity .2s ease;
}

.bulk-document-download-button:hover:not(:disabled){
    transform:translateY(-2px);
    box-shadow:0 8px 17px rgba(20,82,20,.25);
}

.bulk-document-download-button:focus-visible{
    outline:3px solid rgba(57,181,74,.4);
    outline-offset:3px;
}

.bulk-document-download-button:disabled{
    opacity:.55;
    cursor:not-allowed;
    box-shadow:none;
}

/* =========================================================
   TABLE
========================================================= */

.table-container{
    background:white;
    padding:15px;
    border-radius:15px;
    border:1px solid #e3ece3;
    box-shadow:
        0 8px 25px rgba(16,24,40,.05);
    overflow:auto;
    transition:box-shadow .25s ease,border-color .25s ease;
}

.table-container:hover{
    border-color:#cfe3cf;
    box-shadow:0 14px 32px rgba(20,82,20,.1);
}

.table-header{
    display:flex;
    justify-content:space-between;
    align-items:center;
    margin-bottom:15px;
}

.table-header h2{
    font-size:18px;
    color:#145214;
}

.student-count{
    color:#64748b;
    font-size:13px;
}

table{
    width:100%;
    border-collapse:separate;
    border-spacing:0;
    min-width:1300px;
    overflow:hidden;
    border-radius:12px;
}

th{
    background:linear-gradient(135deg,#145214,#1f7a1f);
    color:white;
    padding:14px 12px;
    font-size:13px;
    text-align:center;
    border-bottom:3px solid #39b54a;
    white-space:nowrap;
}

th:first-child{
    border-top-left-radius:12px;
}

th:last-child{
    border-top-right-radius:12px;
}

td{
    padding:13px 11px;
    border-bottom:1px solid #edf1f5;
    text-align:center;
    font-size:13px;
    vertical-align:middle;
    transition:background-color .18s ease,color .18s ease;
}

tbody tr{
    background:#fff;
    cursor:pointer;
    transition:background-color .18s ease,box-shadow .18s ease;
}

tbody tr:nth-child(even){
    background:#f8fbf8;
}

tbody tr:hover,
tbody tr:focus-within{
    background:#eef8ee;
    box-shadow:inset 4px 0 #39b54a;
}

tbody tr:active{
    background:#e4f3e4;
}

tbody tr:hover td,
tbody tr:focus-within td{
    background:transparent;
}

tbody tr:last-child td{
    border-bottom:0;
}

.student-name{
    font-weight:800;
    color:#145214;
    transition:color .18s ease;
}

tbody tr:hover .student-name,
tbody tr:focus-within .student-name{
    color:#1f7a1f;
}

.student-email{
    overflow-wrap:anywhere;
    color:#475569;
    font-size:12px;
}

.student-id{
    font-weight:700;
    color:#475569;
}


/* =========================================================
   STATUS
========================================================= */

.status{
    display:inline-flex;
    align-items:center;
    gap:5px;
    padding:6px 11px;
    border-radius:20px;
    font-size:11px;
    font-weight:800;
}

.status.deployed,
.status.approved,
.doc-status.complete{
    background:#dcfce7;
    color:#15803d;
}

.status.pending,
.doc-status.pending{
    background:#fff7ed;
    color:#c2410c;
}

.status.rejected,
.doc-status.rejected{
    background:#fee2e2;
    color:#b91c1c;
}

.doc-status.incomplete,
.doc-status.missing{
    background:#f1f5f9;
    color:#64748b;
}

.doc-status-action{
    display:inline-flex;
    align-items:center;
    gap:6px;
    padding:7px 12px;
    border:1px solid transparent;
    border-radius:20px;
    font-family:inherit;
    font-size:11px;
    font-weight:800;
    cursor:pointer;
    transition:transform .2s ease,box-shadow .2s ease;
}

.doc-status-action:hover{
    transform:translateY(-2px) scale(1.03);
    box-shadow:0 5px 12px rgba(16,24,40,.12);
}

.doc-status-action:focus-visible{
    outline:3px solid rgba(57,181,74,.35);
    outline-offset:2px;
}

/* =========================================================
   VIEW BUTTON
========================================================= */

.view-btn{
    border:none;
    background:#e8f5e8;
    color:#145214;
    padding:8px 12px;
    border-radius:8px;
    cursor:pointer;
    font-weight:800;
    font-size:12px;
    transition:transform .2s ease,box-shadow .2s ease,background .2s ease,color .2s ease;
}

.view-btn:hover{
    transform:translateY(-2px);
    background:#145214;
    color:white;
    box-shadow:0 6px 14px rgba(20,82,20,.2);
}

.view-btn:focus-visible{
    outline:3px solid rgba(57,181,74,.4);
    outline-offset:2px;
}

@media(prefers-reduced-motion:reduce){
    .table-container,
    tbody tr,
    td,
    .student-name,
    .doc-status-action,
    .view-btn{
        transition:none;
    }

    .bulk-document-download-button{
        transition:none;
    }
}


/* =========================================================
   EMPTY
========================================================= */

.empty{
    text-align:center;
    padding:55px 20px;
    color:#94a3b8;
}

.empty i{
    font-size:45px;
    margin-bottom:15px;
}

.empty h3{
    color:#64748b;
    margin-bottom:5px;
}


/* =========================================================
   MODAL
========================================================= */

.modal{
    position:fixed;
    inset:0;
    background:rgba(15,23,42,.65);
    backdrop-filter:blur(5px);
    display:none;
    align-items:center;
    justify-content:center;
    padding:20px;
    z-index:5000;
}

.modal.show{
    display:flex;
}

.modal-content{
    width:min(900px,100%);
    max-height:90vh;
    overflow:hidden;
    background:white;
    border-radius:20px;
    box-shadow:
        0 25px 70px rgba(0,0,0,.25);
    animation:modalIn .2s ease;
}

@keyframes modalIn{

    from{
        opacity:0;
        transform:translateY(15px) scale(.98);
    }

    to{
        opacity:1;
        transform:translateY(0) scale(1);
    }

}


/* =========================================================
   MODAL HEADER
========================================================= */

.modal-header{
    padding:20px 24px;
    color:white;
    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );
    display:flex;
    justify-content:space-between;
    align-items:center;
}

.modal-header h2{
    font-size:20px;
    margin-bottom:3px;
}

.modal-header p{
    font-size:12px;
    opacity:.8;
}

.close-btn{
    border:none;
    background:rgba(255,255,255,.15);
    color:white;
    width:38px;
    height:38px;
    border-radius:10px;
    cursor:pointer;
    font-size:18px;
}

.close-btn:hover{
    background:rgba(255,255,255,.25);
}


/* =========================================================
   MODAL BODY
========================================================= */

.modal-body{
    padding:22px;
    max-height:calc(90vh - 90px);
    overflow-y:auto;
}

.info-grid{
    display:grid;
    grid-template-columns:
        repeat(2,minmax(0,1fr));
    gap:12px;
    margin-bottom:20px;
}

.info-box{
    background:#f8fafc;
    border:1px solid #e2e8f0;
    padding:13px;
    border-radius:11px;
}

.info-box label{
    display:block;
    color:#94a3b8;
    font-size:10px;
    text-transform:uppercase;
    font-weight:800;
    margin-bottom:4px;
}

.info-box strong{
    color:#334155;
    font-size:13px;
    word-break:break-word;
}


/* =========================================================
   DOCUMENT SUMMARY
========================================================= */

.document-summary{
    display:grid;
    grid-template-columns:
        repeat(4,1fr);
    gap:10px;
    margin-bottom:18px;
}

.document-summary-card{
    background:#f8fafc;
    border:1px solid #e2e8f0;
    border-radius:11px;
    padding:12px;
    text-align:center;
}

.document-summary-card strong{
    display:block;
    font-size:20px;
    color:#145214;
}

.document-summary-card span{
    display:block;
    font-size:10px;
    color:#64748b;
    margin-top:3px;
    font-weight:700;
}


/* =========================================================
   DOCUMENT LIST
========================================================= */

.documents-title{
    color:#145214;
    font-size:17px;
    font-weight:900;
    margin-bottom:12px;
}

.documents-grid{
    display:grid;
    grid-template-columns:
        repeat(2,minmax(0,1fr));
    gap:12px;
}

.document-card{
    border:1px solid #e2e8f0;
    border-radius:13px;
    padding:14px;
    background:white;
}

.document-card-top{
    display:flex;
    justify-content:space-between;
    gap:10px;
    align-items:flex-start;
}

.document-name{
    display:flex;
    gap:10px;
    align-items:flex-start;
}

.document-icon{
    width:38px;
    height:38px;
    border-radius:9px;
    background:#eaf6ea;
    color:#145214;
    display:flex;
    align-items:center;
    justify-content:center;
    flex-shrink:0;
}

.document-name strong{
    display:block;
    color:#334155;
    font-size:13px;
    line-height:1.4;
}

.document-file{
    margin-top:10px;
    color:#64748b;
    font-size:11px;
    word-break:break-all;
}

.document-file a{
    color:#145214;
    font-weight:800;
    text-decoration:none;
}

.document-file a:hover{
    text-decoration:underline;
}

.document-meta{
    display:flex;
    flex-direction:column;
    gap:5px;
    margin-top:10px;
    color:#64748b;
    font-size:11px;
    line-height:1.45
}

.document-meta span{
    display:flex;
    align-items:flex-start;
    gap:7px
}

.document-meta i{
    width:13px;
    margin-top:2px;
    color:#6b8f6c
}

.document-review-note{
    padding:9px 10px;
    border-radius:9px;
    background:#fff7ed;
    color:#9a3412
}


/* =========================================================
   APPROVAL BOX
========================================================= */

.approval-box{
    display:flex;
    align-items:center;
    gap:12px;
    padding:15px;
    border-radius:12px;
    margin-top:18px;
}

.approval-box.approved{
    background:#ecfdf5;
    border:1px solid #a7f3d0;
    color:#047857;
}

.approval-box.pending{
    background:#fff7ed;
    border:1px solid #fed7aa;
    color:#c2410c;
}

.approval-box.rejected{
    background:#fef2f2;
    border:1px solid #fecaca;
    color:#b91c1c;
}

.approval-box i{
    font-size:25px;
}

.approval-box strong{
    display:block;
    margin-bottom:3px;
}

.approval-box span{
    font-size:12px;
}


/* =========================================================
   FOOTER
========================================================= */

.footer{
    text-align:center;
    color:#94a3b8;
    font-size:11px;
    padding:20px 0 5px;
}


/* =========================================================
   RESPONSIVE
========================================================= */

@media(max-width:1200px){

    .summary-cards{
        grid-template-columns:
            repeat(2,1fr);
    }

}

@media(max-width:850px){

    .main{
        margin-left:220px;
        width:calc(100% - 220px);
    }

    .summary-cards{
        grid-template-columns:1fr 1fr;
    }

    .info-grid,
    .documents-grid{
        grid-template-columns:1fr;
    }

}

@media(max-width:650px){

    .main{
        margin-left:0;
        width:100%;
        padding:15px;
    }

    .header{
        flex-direction:column;
        align-items:flex-start;
    }

    .student-search-tools{
        flex-wrap:wrap;
    }

    .student-search-tools .search-wrapper{
        flex:1 1 100%;
    }

    .bulk-document-download{
        align-items:stretch;
        flex-direction:column;
        gap:12px;
        padding:15px;
    }

    .bulk-document-download-button{
        width:100%;
    }

    .summary-cards{
        grid-template-columns:1fr;
    }

    .document-summary{
        grid-template-columns:
            repeat(2,1fr);
    }

    .modal-body{
        padding:15px;
    }

}

</style>

</head>

<body>


<?php

if (
    isset($_SESSION['superadmin'])
) {

    include __DIR__ .
        "/superadmin_sidebar.php";

} elseif (
    isset($_SESSION['admin'])
) {

    include __DIR__ .
        "/admin/admin_sidebar.php";

} elseif (
    isset($_SESSION['adviser'])
) {

    include __DIR__ .
        "/adviser/adviser_sidebar.php";

} else {

    include __DIR__ .
        "/superadmin_sidebar.php";

}

?>


<div class="main">


    <!-- =====================================================
         HEADER
    ====================================================== -->

    <div class="header">

        <div>

            <h1>

                <i
                    class="fa-solid fa-building-columns"
                ></i>

                Department Management

            </h1>

            <p>

                View students, OJT information,
                uploaded documents, and approval status.

            </p>

        </div>


    </div>


    <!-- =====================================================
         SUMMARY CARDS
    ====================================================== -->

    <div class="summary-cards">


        <div class="summary-card">

            <div class="summary-icon">

                <i
                    class="fa-solid fa-user-graduate"
                ></i>

            </div>

            <h3>
                Total Student
            </h3>

            <div class="number">
                <?= $totalStudents ?>
            </div>

        </div>


        <div class="summary-card approved">

            <div class="summary-icon">

                <i
                    class="fa-solid fa-briefcase"
                ></i>

            </div>

            <h3>
                Deployed Student
            </h3>

            <div class="number">
                <?= $deployedStudents ?>
            </div>

        </div>


        <div class="summary-card documents">

            <div class="summary-icon">

                <i
                    class="fa-solid fa-folder-open"
                ></i>

            </div>

            <h3>
                Complete Documents
            </h3>

            <div class="number">
                <?= $completedDocumentsStudents ?>
            </div>

        </div>


    </div>


    <div class="controls">
        <div class="student-search-tools">
            <div class="search-wrapper">
                <input
                    type="search"
                    id="studentSearch"
                    placeholder="Search students..."
                    aria-label="Search students by ID, name, program, or company"
                    autocomplete="off"
                >
            </div>
            <button
                type="button"
                class="student-search-button"
                id="studentSearchButton"
                aria-label="Search students"
                title="Search students"
            >
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
            </button>
            <div class="student-filter-dropdown">
                <button type="button" class="student-filter-toggle" id="programFilter" aria-haspopup="menu" aria-expanded="false" aria-controls="programFilterMenu" title="Filter by program">
                    <i class="fa-solid fa-graduation-cap" aria-hidden="true"></i>
                    <span>Program: All</span>
                    <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                </button>
                <div class="student-filter-menu" id="programFilterMenu" role="menu" aria-label="Program filter" hidden></div>
            </div>
            <div class="student-filter-dropdown">
                <button type="button" class="student-filter-toggle" id="majorFilter" aria-haspopup="menu" aria-expanded="false" aria-controls="majorFilterMenu" title="Filter by major">
                    <i class="fa-solid fa-bookmark" aria-hidden="true"></i>
                    <span>Major: All</span>
                    <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                </button>
                <div class="student-filter-menu" id="majorFilterMenu" role="menu" aria-label="Major filter" hidden></div>
            </div>
            <div class="student-filter-dropdown">
                <button type="button" class="student-filter-toggle" id="sectionFilter" aria-haspopup="menu" aria-expanded="false" aria-controls="sectionFilterMenu" title="Filter by section">
                    <i class="fa-solid fa-list-ol" aria-hidden="true"></i>
                    <span>Section: All</span>
                    <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                </button>
                <div class="student-filter-menu" id="sectionFilterMenu" role="menu" aria-label="Section filter" hidden></div>
            </div>
            <button
                type="button"
                class="student-sort-button"
                id="studentSortButton"
                aria-label="Sort students by name"
                aria-pressed="false"
                title="Sort students by name"
            >
                <i class="fa-solid fa-arrow-down-a-z" aria-hidden="true"></i>
                Sort
            </button>
            <div class="student-filter-dropdown">
                <button
                    type="button"
                    class="student-filter-toggle"
                    id="documentStatusFilter"
                    data-filter-value="all"
                    aria-label="Filter by document completeness. Current: all"
                    aria-haspopup="menu"
                    aria-expanded="false"
                    aria-controls="documentStatusMenu"
                    title="Filter by document completeness"
                >
                    <i class="fa-solid fa-folder-open" aria-hidden="true"></i>
                    <span>Documents: All</span>
                    <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                </button>
                <div class="student-filter-menu" id="documentStatusMenu" role="menu" aria-label="Document completeness" hidden>
                    <button type="button" class="student-filter-option" role="menuitemradio" data-filter-option="all" aria-checked="true">All documents</button>
                    <button type="button" class="student-filter-option" role="menuitemradio" data-filter-option="incomplete" aria-checked="false">Incomplete</button>
                    <button type="button" class="student-filter-option" role="menuitemradio" data-filter-option="complete" aria-checked="false">Complete</button>
                </div>
            </div>
            <div class="student-filter-dropdown">
                <button
                    type="button"
                    class="student-filter-toggle"
                    id="deploymentStatusFilter"
                    data-filter-value="all"
                    aria-label="Filter by deployment status. Current: all"
                    aria-haspopup="menu"
                    aria-expanded="false"
                    aria-controls="deploymentStatusMenu"
                    title="Filter by deployment status"
                >
                    <i class="fa-solid fa-briefcase" aria-hidden="true"></i>
                    <span>Deployment: All</span>
                    <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                </button>
                <div class="student-filter-menu" id="deploymentStatusMenu" role="menu" aria-label="Deployment status" hidden>
                    <button type="button" class="student-filter-option" role="menuitemradio" data-filter-option="all" aria-checked="true">All statuses</button>
                    <button type="button" class="student-filter-option" role="menuitemradio" data-filter-option="deployed" aria-checked="false">Deployed</button>
                    <button type="button" class="student-filter-option" role="menuitemradio" data-filter-option="pending" aria-checked="false">Pending</button>
                </div>
            </div>
            <div class="student-filter-dropdown">
                <button
                    type="button"
                    class="student-filter-toggle"
                    id="approvalStatusFilter"
                    data-filter-value="all"
                    aria-label="Filter by approval status. Current: all"
                    aria-haspopup="menu"
                    aria-expanded="false"
                    aria-controls="approvalStatusMenu"
                    title="Filter by approval status"
                >
                    <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                    <span>Approval: All</span>
                    <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                </button>
                <div class="student-filter-menu" id="approvalStatusMenu" role="menu" aria-label="Approval status" hidden>
                    <button type="button" class="student-filter-option" role="menuitemradio" data-filter-option="all" aria-checked="true">All statuses</button>
                    <button type="button" class="student-filter-option" role="menuitemradio" data-filter-option="pending" aria-checked="false">Pending</button>
                    <button type="button" class="student-filter-option" role="menuitemradio" data-filter-option="approved" aria-checked="false">Approved</button>
                </div>
            </div>
        </div>
    </div>

    <div
        class="bulk-document-download"
        role="group"
        aria-label="Download student documents"
    >
        <div class="bulk-document-download-copy">
            <strong>Download all student documents</strong>
            <p class="bulk-document-download-hint">
                Downloads uploaded documents for all students in this records view, grouped into folders by student name. Search and table filters do not limit the ZIP.
            </p>
            <p
                class="bulk-document-download-feedback"
                id="bulkDocumentDownloadFeedback"
                role="status"
                aria-live="polite"
            ></p>
        </div>
        <button
            type="button"
            class="bulk-document-download-button"
            id="bulkDocumentDownloadButton"
            data-download-url="<?= e($bulkDownloadUrl) ?>"
            <?= $students !== [] ? "" : "disabled" ?>
        >
            <i class="fa-solid fa-file-zipper" aria-hidden="true"></i>
            <span>Download All Documents (ZIP)</span>
        </button>
    </div>


    <!-- =====================================================
         TABLE
    ====================================================== -->

    <div class="table-container">


        <div class="table-header">

            <h2>

                <i
                    class="fa-solid fa-users"
                ></i>

                Students

            </h2>


            <div
                class="student-count"
                id="visibleStudentCount"
            >

                <?= count($students) ?>
                student(s)

            </div>

        </div>


        <?php if (
            count($students) > 0
        ): ?>


            <table>

                <thead>

                    <tr>

                        <th>
                            Student Number
                        </th>

                        <th>
                            Name
                        </th>

                        <th>
                            Email Address
                        </th>

                        <th>
                            Academic Program
                        </th>

                        <th>
                            Major
                        </th>

                        <th>
                            Section
                        </th>

                        <th>
                            Documents
                        </th>

                        <th>
                            Approval Status
                        </th>

                        <th>
                            Deployment
                        </th>

                        <th>
                            Action
                        </th>

                    </tr>

                </thead>


                <tbody id="studentTableBody">


                <?php foreach (
                    $students
                    as $index => $student
                ): ?>


                    <?php

                    $statusClass =
                        strtolower(
                            trim(
                                $student["status"]
                            )
                        );

                    ?>


                    <tr
                        class="student-row"
                        data-index="<?= $index ?>"
                        data-program="<?= e($student["program"]) ?>"
                        data-major="<?= e($student["major"]) ?>"
                        data-section="<?= e($student["section"]) ?>"
                        data-documents="<?= $student["documents_complete"] ? "complete" : "incomplete" ?>"
                        data-deployment="<?= $statusClass === "deployed" ? "deployed" : "pending" ?>"
                        data-approval="<?= $student["documents_complete"] ? "approved" : "pending" ?>"
                        data-search="
                            <?= e(
                                strtolower(
                                    $student["id"] .
                                    " " .
                                    $student["name"] .
                                    " " .
                                    $student["email"] .
                                    " " .
                                    $student["program"] .
                                    " " .
                                    $student["major"] .
                                    " " .
                                    $student["section"] .
                                    " " .
                                    $student["approval_status"] .
                                    " " .
                                    ($statusClass === "deployed" ? "deployed" : "pending")
                                )
                            ) ?>
                        "
                        onclick="
                            openStudentModal(
                                <?= $index ?>
                            )
                        "
                    >


                        <td>

                            <span
                                class="student-id"
                            >
                                <?= e(
                                    $student["id"]
                                ) ?>
                            </span>

                        </td>


                        <td>

                            <span
                                class="student-name"
                            >
                                <?= e(
                                    $student["name"]
                                ) ?>
                            </span>

                        </td>


                        <td>

                            <span class="student-email">
                                <?= e($student["email"]) ?: "N/A" ?>
                            </span>

                        </td>


                        <td>

                            <?= e($student["program"]) ?: "N/A" ?>

                        </td>


                        <td>
                            <?= e($student["major"]) ?: "N/A" ?>

                        </td>

                        <td>
                            <?= e($student["section"]) ?: "N/A" ?>
                        </td>

                        <td>

                            <button
                                type="button"
                                class="doc-status-action doc-status <?= $student["documents_complete"] ? "complete" : "incomplete" ?>"
                                data-document-filter="<?= $student["documents_complete"] ? "complete" : "incomplete" ?>"
                                aria-label="Filter by <?= $student["documents_complete"] ? "complete" : "incomplete" ?> documents"
                                title="Click to show students with <?= $student["documents_complete"] ? "complete" : "incomplete" ?> documents"
                            >
                                <i class="fa-solid <?= $student["documents_complete"] ? "fa-circle-check" : "fa-circle-minus" ?>" aria-hidden="true"></i>
                                <?= $student["documents_complete"] ? "Complete" : "Incomplete" ?>
                            </button>

                        </td>


                        <td>

                            <span class="status <?= $student["documents_complete"] ? "approved" : "pending" ?>">
                                <i class="fa-solid <?= $student["documents_complete"] ? "fa-circle-check" : "fa-clock" ?>" aria-hidden="true"></i>
                                <?= e($student["approval_status"]) ?>
                            </span>

                        </td>


                        <td>

                            <span class="status <?= $statusClass === "deployed" ? "deployed" : "pending" ?>">
                                <i class="fa-solid <?= $statusClass === "deployed" ? "fa-circle-check" : "fa-clock" ?>" aria-hidden="true"></i>
                                <?= $statusClass === "deployed" ? "Deployed" : "Pending" ?>
                            </span>

                        </td>


                        <td>

                            <button
                                type="button"
                                class="view-btn"
                                onclick="
                                    event.stopPropagation();
                                    openStudentModal(
                                        <?= $index ?>
                                    );
                                "
                            >

                                <i
                                    class="
                                        fa-solid
                                        fa-eye
                                    "
                                ></i>

                                View

                            </button>

                        </td>


                    </tr>


                <?php endforeach; ?>


                </tbody>

            </table>


            <div
                class="empty"
                id="searchEmpty"
                style="display:none;"
            >

                <i
                    class="
                        fa-solid
                        fa-magnifying-glass
                    "
                ></i>

                <h3>
                    No students found
                </h3>

                <p>
                    Try another search term.
                </p>

            </div>


        <?php else: ?>


            <div class="empty">

                <i
                    class="
                        fa-solid
                        fa-users-slash
                    "
                ></i>

                <h3>
                    No Students Found
                </h3>

                <p>
                    There are no students in this
                    department yet.
                </p>

            </div>


        <?php endif; ?>


    </div>


    <div class="footer">

        OJTRACK • OJT Monitoring and Deployment System

    </div>


</div>


<!-- =========================================================
     STUDENT MODAL
========================================================= -->

<div
    class="modal"
    id="studentModal"
    onclick="closeModalOutside(event)"
>

    <div class="modal-content">

        <div class="modal-header">

            <div>

                <h2 id="modalStudentName">
                    Student
                </h2>

                <p id="modalStudentId">
                    Student ID
                </p>

            </div>


            <button
                type="button"
                class="close-btn"
                onclick="closeStudent()"
            >

                <i
                    class="fa-solid fa-xmark"
                ></i>

            </button>

        </div>


        <div class="modal-body">

            <div
                class="info-grid"
                id="studentInfo"
            ></div>


            <div
                class="document-summary"
                id="documentSummary"
            ></div>


            <div class="documents-title">

                <i
                    class="
                        fa-solid
                        fa-folder-open
                    "
                ></i>

                OJT Documents

            </div>


            <div
                class="documents-grid"
                id="documentsList"
            ></div>


            <div
                id="approvalBox"
            ></div>

        </div>

    </div>

</div>


<script>

/* =========================================================
   STUDENT DATA
========================================================= */

const students =
    <?= $studentsJson ?: "[]" ?>;

const bulkDocumentDownloadButton =
    document.getElementById("bulkDocumentDownloadButton");
const bulkDocumentDownloadFeedback =
    document.getElementById("bulkDocumentDownloadFeedback");

if (bulkDocumentDownloadButton && bulkDocumentDownloadFeedback) {
    bulkDocumentDownloadButton.addEventListener("click", async function () {
        const downloadButton = bulkDocumentDownloadButton;
        const originalContent = downloadButton.innerHTML;
        const wasDisabled = downloadButton.disabled;

        downloadButton.disabled = true;
        downloadButton.innerHTML =
            '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i><span>Preparing ZIP...</span>';
        bulkDocumentDownloadFeedback.classList.remove("error");
        bulkDocumentDownloadFeedback.textContent =
            "Preparing documents for all students in this records view...";

        try {
            const response = await fetch(downloadButton.dataset.downloadUrl, {
                credentials: "same-origin",
                cache: "no-store",
                headers: { Accept: "application/zip, application/json" }
            });
            const contentType = (response.headers.get("content-type") || "").toLowerCase();
            if (!response.ok || !contentType.includes("application/zip")) {
                let message = "The student document ZIP could not be created.";
                if (contentType.includes("application/json")) {
                    const result = await response.json();
                    if (result && result.message) {
                        message = result.message;
                    }
                }
                throw new Error(message);
            }

            const archive = await response.blob();
            if (archive.size === 0) {
                throw new Error("The downloaded archive is empty.");
            }

            const disposition = response.headers.get("content-disposition") || "";
            const plainName = /filename="([^"]+)"/i.exec(disposition);
            const downloadName = plainName
                ? plainName[1]
                : "Student_OJT_Document_Records.zip";
            const objectUrl = URL.createObjectURL(archive);
            const downloadLink = document.createElement("a");
            downloadLink.href = objectUrl;
            downloadLink.download = downloadName;
            document.body.appendChild(downloadLink);
            downloadLink.click();
            downloadLink.remove();
            window.setTimeout(() => URL.revokeObjectURL(objectUrl), 60000);

            const documentCount = Number(response.headers.get("X-Document-Count"));
            const studentCount = Number(response.headers.get("X-Student-Count"));
            bulkDocumentDownloadFeedback.textContent =
                "Downloaded " + downloadName +
                (Number.isInteger(documentCount) && documentCount > 0
                    ? " with " + documentCount + " document(s)"
                    : "") +
                (Number.isInteger(studentCount) && studentCount > 0
                    ? " for " + studentCount + " student(s)."
                    : ".");
        } catch (error) {
            console.error("Unable to download department student documents:", error);
            bulkDocumentDownloadFeedback.classList.add("error");
            bulkDocumentDownloadFeedback.textContent = error instanceof Error
                ? error.message
                : "Unable to download the student documents.";
        } finally {
            downloadButton.disabled = wasDisabled;
            downloadButton.innerHTML = originalContent;
        }
    });
}


/* =========================================================
   SEARCH
========================================================= */

const searchInput =
    document.getElementById(
        "studentSearch"
    );

const studentRows =
    document.querySelectorAll(
        ".student-row"
    );

const visibleCount =
    document.getElementById(
        "visibleStudentCount"
    );

const searchEmpty =
    document.getElementById(
        "searchEmpty"
    );

const academicFilterState = {
    program: "",
    major: "",
    section: ""
};

function filterStudentRows(){
    const search =
        (searchInput ? searchInput.value : "")
            .toLowerCase()
            .trim();
    const documentStatus = documentStatusFilter
        ? documentStatusFilter.dataset.filterValue
        : "all";
    const deploymentStatus = deploymentStatusFilter
        ? deploymentStatusFilter.dataset.filterValue
        : "all";
    const approvalStatus = approvalStatusFilter
        ? approvalStatusFilter.dataset.filterValue
        : "all";
    const selectedProgram = academicFilterState.program;
    const selectedMajor = academicFilterState.major;
    const selectedSection = academicFilterState.section;

    let visible = 0;

    studentRows.forEach(function(row){
        const text = row.dataset.search || "";
        const matchesSearch = text.includes(search);
        const matchesDocuments = documentStatus === "all"
            || row.dataset.documents === documentStatus;
        const matchesDeployment = deploymentStatus === "all"
            || row.dataset.deployment === deploymentStatus;
        const matchesApproval = approvalStatus === "all"
            || row.dataset.approval === approvalStatus;
        const matchesProgram = !selectedProgram
            || row.dataset.program === selectedProgram;
        const matchesMajor = !selectedMajor
            || row.dataset.major === selectedMajor;
        const matchesSection = !selectedSection
            || row.dataset.section === selectedSection;
        const match = matchesSearch && matchesDocuments && matchesDeployment
            && matchesApproval && matchesProgram && matchesMajor && matchesSection;

        row.style.display = match ? "" : "none";
        if(match) visible++;
    });

    if(visibleCount){
        visibleCount.textContent = visible + " student(s)";
    }

    if(searchEmpty){
        searchEmpty.style.display = visible === 0 ? "block" : "none";
    }
}

const documentStatusFilter =
    document.getElementById("documentStatusFilter");
const deploymentStatusFilter =
    document.getElementById("deploymentStatusFilter");
const approvalStatusFilter =
    document.getElementById("approvalStatusFilter");
const statusDropdowns = [
    {
        toggle: documentStatusFilter,
        menu: document.getElementById("documentStatusMenu"),
        category: "document completeness",
        label: "Documents",
        options: {
            all: "All",
            incomplete: "Incomplete",
            complete: "Complete"
        }
    },
    {
        toggle: deploymentStatusFilter,
        menu: document.getElementById("deploymentStatusMenu"),
        category: "deployment status",
        label: "Deployment",
        options: {
            all: "All",
            pending: "Pending",
            deployed: "Deployed"
        }
    },
    {
        toggle: approvalStatusFilter,
        menu: document.getElementById("approvalStatusMenu"),
        category: "approval status",
        label: "Approval",
        options: {
            all: "All",
            pending: "Pending",
            approved: "Approved"
        }
    }
].filter(function(dropdown){
    return dropdown.toggle && dropdown.menu;
});

const academicFilterDropdowns = [
    {
        key: "program",
        toggle: document.getElementById("programFilter"),
        menu: document.getElementById("programFilterMenu"),
        label: "Program",
        allLabel: "All programs"
    },
    {
        key: "major",
        toggle: document.getElementById("majorFilter"),
        menu: document.getElementById("majorFilterMenu"),
        label: "Major",
        allLabel: "All majors"
    },
    {
        key: "section",
        toggle: document.getElementById("sectionFilter"),
        menu: document.getElementById("sectionFilterMenu"),
        label: "Section",
        allLabel: "All sections"
    }
].filter(function(dropdown){
    return dropdown.toggle && dropdown.menu;
});

function closeStatusDropdown(dropdown, restoreFocus){
    dropdown.menu.hidden = true;
    dropdown.toggle.setAttribute("aria-expanded", "false");
    if(restoreFocus){
        dropdown.toggle.focus();
    }
}

function closeAllFilterDropdowns(exceptDropdown){
    statusDropdowns.forEach(function(dropdown){
        if(dropdown !== exceptDropdown){
            closeStatusDropdown(dropdown, false);
        }
    });
    academicFilterDropdowns.forEach(function(dropdown){
        if(dropdown !== exceptDropdown){
            closeStatusDropdown(dropdown, false);
        }
    });
}

function setStudentStatusFilter(dropdown, value, restoreFocus){
    dropdown.toggle.dataset.filterValue = value;
    dropdown.toggle.querySelector("span").textContent =
        dropdown.label + ": " + dropdown.options[value];
    dropdown.toggle.setAttribute(
        "aria-label",
        "Filter by " + dropdown.category + ". Current: " + dropdown.options[value]
    );
    dropdown.menu.querySelectorAll("[data-filter-option]").forEach(function(option){
        option.setAttribute(
            "aria-checked",
            String(option.dataset.filterOption === value)
        );
    });
    closeStatusDropdown(dropdown, restoreFocus);
    filterStudentRows();
}

statusDropdowns.forEach(function(dropdown){
    const wrapper = dropdown.toggle.closest(".student-filter-dropdown");

    dropdown.toggle.addEventListener("click", function(){
        const shouldOpen = dropdown.menu.hidden;
        closeAllFilterDropdowns(dropdown);
        dropdown.menu.hidden = !shouldOpen;
        dropdown.toggle.setAttribute("aria-expanded", String(shouldOpen));
    });

    dropdown.menu.querySelectorAll("[data-filter-option]").forEach(function(option){
        option.addEventListener("click", function(){
            setStudentStatusFilter(dropdown, option.dataset.filterOption, true);
        });
    });

    wrapper.addEventListener("keydown", function(event){
        if(event.key === "Escape" && !dropdown.menu.hidden){
            closeStatusDropdown(dropdown, true);
        }
    });
});

function getAcademicFilterValues(filterKey){
    const values = new Set();
    studentRows.forEach(function(row){
        if(filterKey !== "program" && academicFilterState.program
            && row.dataset.program !== academicFilterState.program){
            return;
        }
        if(filterKey === "section" && academicFilterState.major
            && row.dataset.major !== academicFilterState.major){
            return;
        }

        const value = (row.dataset[filterKey] || "").trim();
        if(value) values.add(value);
    });

    return Array.from(values).sort(function(first, second){
        return first.localeCompare(second, undefined, {sensitivity: "base"});
    });
}

function refreshAcademicFilterMenus(){
    academicFilterDropdowns.forEach(function(dropdown){
        const selectedValue = academicFilterState[dropdown.key];
        dropdown.toggle.dataset.filterValue = selectedValue;
        dropdown.toggle.querySelector("span").textContent =
            dropdown.label + ": " + (selectedValue || "All");
        dropdown.toggle.setAttribute(
            "aria-label",
            "Filter by " + dropdown.label.toLowerCase() +
                ". Current: " + (selectedValue || "All")
        );
        dropdown.menu.replaceChildren();

        const values = getAcademicFilterValues(dropdown.key);
        const options = [["", dropdown.allLabel]].concat(
            values.map(function(value){ return [value, value]; })
        );
        options.forEach(function(optionData){
            const option = document.createElement("button");
            option.type = "button";
            option.className = "student-filter-option";
            option.setAttribute("role", "menuitemradio");
            option.dataset.filterOption = optionData[0];
            option.setAttribute("aria-checked", String(optionData[0] === selectedValue));
            option.textContent = optionData[1];
            option.addEventListener("click", function(){
                setAcademicFilter(dropdown, optionData[0]);
            });
            dropdown.menu.appendChild(option);
        });
    });
}

function setAcademicFilter(dropdown, value){
    academicFilterState[dropdown.key] = value;
    if(dropdown.key === "program"){
        academicFilterState.major = "";
        academicFilterState.section = "";
    }else if(dropdown.key === "major"){
        academicFilterState.section = "";
    }

    closeStatusDropdown(dropdown, true);
    refreshAcademicFilterMenus();
    filterStudentRows();
}

academicFilterDropdowns.forEach(function(dropdown){
    const wrapper = dropdown.toggle.closest(".student-filter-dropdown");

    dropdown.toggle.addEventListener("click", function(){
        const shouldOpen = dropdown.menu.hidden;
        closeAllFilterDropdowns(dropdown);
        dropdown.menu.hidden = !shouldOpen;
        dropdown.toggle.setAttribute("aria-expanded", String(shouldOpen));
    });

    wrapper.addEventListener("keydown", function(event){
        if(event.key === "Escape" && !dropdown.menu.hidden){
            closeStatusDropdown(dropdown, true);
        }
    });
});

refreshAcademicFilterMenus();

const documentStatusDropdown = statusDropdowns.find(function(dropdown){
    return dropdown.toggle === documentStatusFilter;
});

document.querySelectorAll(".doc-status-action").forEach(function(button){
    button.addEventListener("click", function(event){
        event.stopPropagation();
        if(!documentStatusDropdown) return;

        const selectedStatus = button.dataset.documentFilter;
        const nextStatus = documentStatusDropdown.toggle.dataset.filterValue === selectedStatus
            ? "all"
            : selectedStatus;
        setStudentStatusFilter(documentStatusDropdown, nextStatus, false);
    });
});

document.addEventListener("click", function(event){
    statusDropdowns.concat(academicFilterDropdowns).forEach(function(dropdown){
        if(!dropdown.toggle.closest(".student-filter-dropdown").contains(event.target)){
            closeStatusDropdown(dropdown, false);
        }
    });
});

if(searchInput){
    searchInput.addEventListener("input", filterStudentRows);
    searchInput.addEventListener("keydown", function(event){
        if(event.key === "Enter"){
            event.preventDefault();
            filterStudentRows();
        }
    });
}

const studentSearchButton =
    document.getElementById("studentSearchButton");

if(studentSearchButton){
    studentSearchButton.addEventListener("click", filterStudentRows);
}

const studentSortButton =
    document.getElementById("studentSortButton");

let studentsSortedAscending = false;

if(studentSortButton){
    studentSortButton.addEventListener("click", function(){
        const tableBody = document.getElementById("studentTableBody");
        if(!tableBody) return;

        studentsSortedAscending = !studentsSortedAscending;
        const rows = Array.from(tableBody.querySelectorAll(".student-row"));
        rows.sort(function(firstRow, secondRow){
            const firstName = firstRow.cells[1]?.textContent.trim() || "";
            const secondName = secondRow.cells[1]?.textContent.trim() || "";
            const comparison = firstName.localeCompare(secondName, undefined, {
                sensitivity: "base"
            });

            return studentsSortedAscending ? comparison : -comparison;
        });

        rows.forEach(function(row){
            tableBody.appendChild(row);
        });

        const icon = studentSortButton.querySelector("i");
        if(icon){
            icon.className = studentsSortedAscending
                ? "fa-solid fa-arrow-down-a-z"
                : "fa-solid fa-arrow-down-z-a";
        }
        studentSortButton.setAttribute("aria-pressed", String(studentsSortedAscending));
        studentSortButton.title = studentsSortedAscending
            ? "Sorted A to Z; click to sort Z to A"
            : "Sorted Z to A; click to sort A to Z";
    });
}


/* =========================================================
   OPEN MODAL
========================================================= */

function openStudentModal(
    index
){

    const student =
        students[index];

    if(!student){

        return;

    }


    const modal =
        document.getElementById(
            "studentModal"
        );


    document.getElementById(
        "modalStudentName"
    ).textContent =
        student.name ||
        "Unknown Student";


    document.getElementById(
        "modalStudentId"
    ).textContent =
        "Student ID: " +
        (
            student.id ||
            "N/A"
        );


    /* =====================================================
       STUDENT INFO
    ===================================================== */

    const info =
        document.getElementById(
            "studentInfo"
        );


    info.innerHTML = `

        ${infoBox(
            "Department",
            student.department
        )}

        ${infoBox(
            "Academic Program",
            student.program
        )}

        ${infoBox(
            "Year Level",
            student.year_level
        )}

        ${infoBox(
            "Email",
            student.email
        )}

        ${infoBox(
            "Contact Number",
            student.contact
        )}

        ${infoBox(
            "OJT Company",
            student.company
        )}

        ${infoBox(
            "Company Address",
            student.company_address
        )}

        ${infoBox(
            "OJT Status",
            student.status
        )}

    `;


    /* =====================================================
       DOCUMENT SUMMARY
    ===================================================== */

    const summary =
        document.getElementById(
            "documentSummary"
        );


    summary.innerHTML = `

        ${summaryCard(
            student.document_total,
        "Required Documents"
        )}

        ${summaryCard(
            student.document_submitted,
            "Submitted"
        )}

        ${summaryCard(
            student.document_approved,
            "Approved"
        )}

        ${summaryCard(
            student.document_missing,
            "Missing"
        )}

    `;


    /* =====================================================
       DOCUMENTS
    ===================================================== */

    renderDocuments(
        student.documents || []
    );


    /* =====================================================
       APPROVAL BOX
    ===================================================== */

    const approval =
        document.getElementById(
            "approvalBox"
        );


    if(
        student.documents_complete
    ){

        approval.innerHTML = `

            <div
                class="
                    approval-box
                    approved
                "
            >

                <i
                    class="
                        fa-solid
                        fa-circle-check
                    "
                ></i>

                <div>

                    <strong>
                        Documents Complete
                    </strong>

                    <span>
                        Every required OJT document has been submitted and approved.
                    </span>

                </div>

            </div>

        `;

    } else if(
        Number(
            student.document_rejected
        ) > 0
    ){

        approval.innerHTML = `

            <div
                class="
                    approval-box
                    rejected
                "
            >

                <i
                    class="
                        fa-solid
                        fa-circle-xmark
                    "
                ></i>

                <div>

                    <strong>
                        Documents Need Attention
                    </strong>

                    <span>
                        ${escapeHtml(student.documents_review_note || 'One or more required OJT documents were rejected and need to be re-uploaded.')}
                    </span>

                </div>

            </div>

        `;

    } else if(Number(student.document_pending) > 0) {

        approval.innerHTML = `

            <div class="approval-box pending">
                <i class="fa-solid fa-clock"></i>
                <div>
                    <strong>Documents Awaiting Review</strong>
                    <span>${Number(student.document_pending)} submitted document(s) are waiting for administrator review.</span>
                </div>
            </div>

        `;

    } else {

        approval.innerHTML = `

            <div
                class="
                    approval-box
                    pending
                "
            >

                <i
                    class="
                        fa-solid
                        fa-triangle-exclamation
                    "
                ></i>

                <div>

                    <strong>
                        Documents Incomplete
                    </strong>

                    <span>
                        Some required documents
                        are missing or still
                        waiting for approval.
                    </span>

                </div>

            </div>

        `;

    }


    modal.classList.add(
        "show"
    );


    document.body.style.overflow =
        "hidden";

}


/* =========================================================
   INFO BOX
========================================================= */

function infoBox(
    label,
    value
){

    return `

        <div class="info-box">

            <label>
                ${escapeHtml(
                    label
                )}
            </label>

            <strong>
                ${escapeHtml(
                    value ||
                    "N/A"
                )}
            </strong>

        </div>

    `;

}


/* =========================================================
   SUMMARY CARD
========================================================= */

function summaryCard(
    number,
    label
){

    return `

        <div
            class="
                document-summary-card
            "
        >

            <strong>
                ${Number(
                    number || 0
                )}
            </strong>

            <span>
                ${escapeHtml(
                    label
                )}
            </span>

        </div>

    `;

}


/* =========================================================
   RENDER DOCUMENTS
========================================================= */

function renderDocuments(
    documents
){

    const container =
        document.getElementById(
            "documentsList"
        );


    if(
        !Array.isArray(
            documents
        ) ||
        documents.length === 0
    ){

        container.innerHTML = `

            <div
                class="empty"
                style="
                    grid-column:1/-1;
                    padding:35px 10px;
                "
            >

                <i
                    class="
                        fa-solid
                        fa-folder-open
                    "
                ></i>

                <h3>
                    No document records found
                </h3>

                <p>
                    No matching records were found
                    in the documents collection.
                </p>

            </div>

        `;

        return;

    }


    container.innerHTML =
        documents.map(
            function(document){

                return renderDocument(
                    document
                );

            }
        ).join("");

}


/* =========================================================
   RENDER SINGLE DOCUMENT
========================================================= */

function renderDocument(
    document
){

    const status =
        (
            document.status ||
            "Missing"
        ).toLowerCase();


    let statusClass =
        "missing";

    let statusIcon =
        "fa-file";


    if(
        status ===
            "approved" ||
        status ===
            "complete" ||
        status ===
            "completed" ||
        status ===
            "verified"
    ){

        statusClass =
            "complete";

        statusIcon =
            "fa-circle-check";

    } else if(
        status ===
            "pending"
    ){

        statusClass =
            "pending";

        statusIcon =
            "fa-clock";

    } else if(
        status ===
            "rejected"
    ){

        statusClass =
            "rejected";

        statusIcon =
            "fa-circle-xmark";

    }


    const name =
        document.name ||
        "Document";


    const file =
        document.file ||
        "";


    const meta = [];
    if (document.deadline) {
        meta.push(`<span><i class="fa-regular fa-calendar"></i> Deadline: ${escapeHtml(document.deadline)}</span>`);
    }
    if (document.uploaded_at) {
        meta.push(`<span><i class="fa-regular fa-clock"></i> Uploaded: ${escapeHtml(document.uploaded_at)}</span>`);
    }
    if (document.review_note) {
        meta.push(`<span class="document-review-note"><i class="fa-solid fa-comment-dots"></i> Review note: ${escapeHtml(document.review_note)}</span>`);
    }
    const metaHtml = meta.length
        ? `<div class="document-meta">${meta.join('')}</div>`
        : '';

    let fileHtml =
        `
            <div
                class="document-file"
            >
                <i
                    class="
                        fa-solid
                        fa-paperclip
                    "
                ></i>

                No file submitted
            </div>
        `;


    if(file){

        let fileUrl =
            file;


        /*
         * Fix paths such as:
         *
         * uploads/file.pdf
         *
         * so they open relative to this
         * page correctly.
         */

        if(
            fileUrl.startsWith(
                "uploads/"
            )
        ){

            fileUrl =
                "../" +
                fileUrl;

        }


        fileHtml = `

            <div
                class="document-file"
            >

                <i
                    class="
                        fa-solid
                        fa-paperclip
                    "
                ></i>

                <a
                    href="${escapeAttribute(
                        fileUrl
                    )}"
                    target="_blank"
                    rel="noopener"
                    onclick="
                        event.stopPropagation();
                    "
                >
                    View / Open File
                </a>

            </div>

        `;

    }


    return `

        <div
            class="document-card"
        >

            <div
                class="document-card-top"
            >

                <div
                    class="document-name"
                >

                    <div
                        class="document-icon"
                    >

                        <i
                            class="
                                fa-solid
                                ${statusIcon}
                            "
                        ></i>

                    </div>

                    <div>

                        <strong>
                            ${escapeHtml(
                                name
                            )}
                        </strong>

                    </div>

                </div>


                <span
                    class="
                        status
                        doc-status
                        ${statusClass}
                    "
                >

                    ${
                        statusClass ===
                        "complete"
                            ? `
                                <i
                                    class="
                                        fa-solid
                                        fa-check
                                    "
                                ></i>
                            `
                            : statusClass ===
                              "pending"
                                ? `
                                    <i
                                        class="
                                            fa-solid
                                            fa-clock
                                        "
                                    ></i>
                                `
                                : statusClass ===
                                  "rejected"
                                    ? `
                                        <i
                                            class="
                                                fa-solid
                                                fa-xmark
                                            "
                                        ></i>
                                    `
                                    : `
                                        <i
                                            class="
                                                fa-solid
                                                fa-minus
                                            "
                                        ></i>
                                    `
                    }

                    ${escapeHtml(
                        document.status ||
                        "Missing"
                    )}

                </span>

            </div>


            ${fileHtml}
            ${metaHtml}

        </div>

    `;

}


/* =========================================================
   CLOSE MODAL
========================================================= */

function closeStudent(){

    const modal =
        document.getElementById(
            "studentModal"
        );


    modal.classList.remove(
        "show"
    );


    document.body.style.overflow =
        "";

}


/* =========================================================
   CLOSE OUTSIDE MODAL
========================================================= */

function closeModalOutside(
    event
){

    if(
        event.target.id ===
        "studentModal"
    ){

        closeStudent();

    }

}


/* =========================================================
   ESC KEY
========================================================= */

document.addEventListener(
    "keydown",
    function(event){

        if(
            event.key ===
            "Escape"
        ){

            closeStudent();

        }

    }
);


/* =========================================================
   ESCAPE HTML
========================================================= */

function escapeHtml(
    value
){

    return String(
        value ??
        ""
    )
    .replace(
        /&/g,
        "&amp;"
    )
    .replace(
        /</g,
        "&lt;"
    )
    .replace(
        />/g,
        "&gt;"
    )
    .replace(
        /"/g,
        "&quot;"
    )
    .replace(
        /'/g,
        "&#039;"
    );

}


/* =========================================================
   ESCAPE ATTRIBUTE
========================================================= */

function escapeAttribute(
    value
){

    return escapeHtml(
        value
    );

}

</script>


</body>

</html>