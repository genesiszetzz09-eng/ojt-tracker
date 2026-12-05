<?php

session_start();

require_once __DIR__ . '/../db_connect.php';

/* =========================================================
   CHECK STUDENT SESSION
========================================================= */

$student_id = $_SESSION['student_id'] ?? null;

if (!$student_id) {
    header("Location: Landingpage.html");
    exit();
}

$student_id = (string)$student_id;
$studentRecordFilter = [
    '$or' => [
        ['student_id' => $student_id],
        ['student_number' => $student_id],
        ['studentId' => $student_id],
        ['studentID' => $student_id]
    ]
];


/* =========================================================
   HELPER FUNCTION
========================================================= */

function getStudentValue($document, $fields)
{
    foreach ($fields as $field) {

        if (
            isset($document[$field]) &&
            trim((string)$document[$field]) !== ''
        ) {
            return trim((string)$document[$field]);
        }

    }

    return '';
}


/* =========================================================
   GET STUDENT DATA
========================================================= */

$studentsCollectionName = isset($studentsCollection)
    ? $studentsCollection
    : 'students';

$studentsCollection = $conn->selectCollection(
    $studentsCollectionName
);

$user = $studentsCollection->findOne($studentRecordFilter);

if (!$user) {

    $user = [];
    $studentMongoId = null;

} else {

    $studentMongoId = $user['_id'] ?? null;
    $user = json_decode(
        json_encode($user),
        true
    );

}


/* =========================================================
   DEFAULT STUDENT VALUES
========================================================= */

$user = array_merge(
    [
        'tracking_request' => 0,
        'location_permission' => 0,
        'department' => '',
        'academic_program' => '',
        'program' => '',
        'section' => '',
        'company' => '',
        'student_number' => $student_id,
        'status' => '',
        'date_created' => '',
        'contact_number' => '',
        'email_address' => '',
        'first_name' => '',
        'middle_name' => '',
        'last_name' => '',
        'student_id' => $student_id,
        'address' => '',
        'gender' => '',
        'birthdate' => '',
        'avatar' => '',
        'profile' => '',
        'profile_picture' => '',
        'password' => '',
        'mfa_enabled' => 0,
        'two_factor_enabled' => 0
    ],
    $user
);

$profilePictureMessage = '';
$profilePictureMessageType = '';
$studentInfoMessage = '';
$studentInfoMessageType = '';
$studentInfoFormValues = [];
if (empty($_SESSION['profile_picture_csrf'])) {
    $_SESSION['profile_picture_csrf'] = bin2hex(random_bytes(32));
}
if (empty($_SESSION['student_info_csrf'])) {
    $_SESSION['student_info_csrf'] = bin2hex(random_bytes(32));
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['update_student_information'])
) {
    $studentInfoFormValues = [
        'first_name' => trim((string)($_POST['first_name'] ?? '')),
        'last_name' => trim((string)($_POST['last_name'] ?? '')),
        'student_number' => trim((string)($_POST['student_number'] ?? '')),
        'email_address' => trim((string)($_POST['email_address'] ?? '')),
        'contact_number' => trim((string)($_POST['contact_number'] ?? '')),
        'section' => trim((string)($_POST['section'] ?? '')),
        'program' => trim((string)($_POST['program'] ?? '')),
        'department' => trim((string)($_POST['department'] ?? ''))
    ];

    $submittedToken = (string)($_POST['student_info_csrf'] ?? '');
    if (!hash_equals($_SESSION['student_info_csrf'], $submittedToken)) {
        $studentInfoMessage = 'Your session expired. Refresh the page and try again.';
        $studentInfoMessageType = 'error';
    } elseif (
        $studentInfoFormValues['first_name'] === ''
        || $studentInfoFormValues['last_name'] === ''
        || $studentInfoFormValues['student_number'] === ''
    ) {
        $studentInfoMessage = 'First name, last name, and student number are required.';
        $studentInfoMessageType = 'error';
    } elseif (
        $studentInfoFormValues['email_address'] === ''
        || !filter_var($studentInfoFormValues['email_address'], FILTER_VALIDATE_EMAIL)
    ) {
        $studentInfoMessage = 'Enter a valid email address.';
        $studentInfoMessageType = 'error';
    } elseif (
        strlen($studentInfoFormValues['first_name']) > 100
        || strlen($studentInfoFormValues['last_name']) > 100
        || strlen($studentInfoFormValues['student_number']) > 100
        || strlen($studentInfoFormValues['email_address']) > 254
        || strlen($studentInfoFormValues['contact_number']) > 40
        || strlen($studentInfoFormValues['section']) > 100
        || strlen($studentInfoFormValues['program']) > 150
        || strlen($studentInfoFormValues['department']) > 100
    ) {
        $studentInfoMessage = 'One or more fields exceed the allowed length.';
        $studentInfoMessageType = 'error';
    } else {
        try {
            $emailPattern = new MongoDB\BSON\Regex(
                '^' . preg_quote(strtolower($studentInfoFormValues['email_address']), '/') . '$',
                'i'
            );
            $emailConditions = [];
            foreach (['email', 'email_address', 'emailAddress'] as $field) {
                $emailConditions[] = [$field => $emailPattern];
            }
            $emailOwner = $studentsCollection->findOne(
                ['$or' => $emailConditions],
                ['projection' => ['_id' => 1]]
            );
            if (
                $emailOwner &&
                (string)($emailOwner['_id'] ?? '') !== (string)$studentMongoId
            ) {
                throw new DomainException('That email address is already registered to another student.');
            }

            $studentNumberConditions = [];
            foreach (['student_number', 'student_id', 'studentId', 'studentID'] as $field) {
                $studentNumberConditions[] = [$field => $studentInfoFormValues['student_number']];
            }
            $studentNumberOwner = $studentsCollection->findOne(
                ['$or' => $studentNumberConditions],
                ['projection' => ['_id' => 1]]
            );
            if (
                $studentNumberOwner &&
                (string)($studentNumberOwner['_id'] ?? '') !== (string)$studentMongoId
            ) {
                throw new DomainException('That student number is already registered to another student.');
            }

            $referenceCollections = [
                getDocumentsCollection(),
                $conn->selectCollection(
                    isset($deploymentsCollection) ? $deploymentsCollection : 'deployments'
                ),
                $conn->selectCollection('student_documents'),
                $conn->selectCollection('ojt_tracking')
            ];
            $referenceFields = [
                'student_id',
                'student_number',
                'studentId',
                'studentID',
                'id_number',
                'school_id',
                'id'
            ];
            $migratedReferences = [];
            try {
                if ($studentInfoFormValues['student_number'] !== $student_id) {
                    foreach ($referenceCollections as $referenceCollection) {
                        foreach ($referenceFields as $field) {
                            $oldIdentifierFilter = [$field => $student_id];
                            if (ctype_digit($student_id)) {
                                $oldIdentifierFilter = [
                                    '$or' => [
                                        [$field => $student_id],
                                        [$field => (int)$student_id]
                                    ]
                                ];
                            }
                            $migratedReferences[] = [
                                'collection' => $referenceCollection,
                                'field' => $field
                            ];
                            $referenceUpdate = $referenceCollection->updateMany(
                                $oldIdentifierFilter,
                                ['$set' => [$field => $studentInfoFormValues['student_number']]]
                            );
                            if ($referenceUpdate->getMatchedCount() === 0) {
                                array_pop($migratedReferences);
                            }
                        }
                    }
                }

                $updateResult = $studentsCollection->updateOne(
                    $studentRecordFilter,
                    [
                        '$set' => [
                            'first_name' => $studentInfoFormValues['first_name'],
                            'last_name' => $studentInfoFormValues['last_name'],
                            'student_number' => $studentInfoFormValues['student_number'],
                            'email_address' => strtolower($studentInfoFormValues['email_address']),
                            'contact_number' => $studentInfoFormValues['contact_number'],
                            'section' => $studentInfoFormValues['section'],
                            'program' => $studentInfoFormValues['program'],
                            'department' => $studentInfoFormValues['department'],
                            'profile_updated_at' => new MongoDB\BSON\UTCDateTime()
                        ]
                    ]
                );

                if ($updateResult->getMatchedCount() !== 1) {
                    throw new RuntimeException('Student record was not found for profile information update.');
                }
            } catch (Throwable $updateError) {
                foreach (array_reverse($migratedReferences) as $migratedReference) {
                    try {
                        $migratedReference['collection']->updateMany(
                            [$migratedReference['field'] => $studentInfoFormValues['student_number']],
                            ['$set' => [$migratedReference['field'] => $student_id]]
                        );
                    } catch (Throwable $rollbackError) {
                        error_log('Student number reference rollback failed: ' . $rollbackError->getMessage());
                    }
                }
                throw $updateError;
            }

            $user = array_merge($user, $studentInfoFormValues);
            $_SESSION['student_id'] = $studentInfoFormValues['student_number'];
            $student_id = $studentInfoFormValues['student_number'];
            $studentRecordFilter = [
                '$or' => [
                    ['student_number' => $student_id],
                    ['student_id' => $student_id],
                    ['studentId' => $student_id],
                    ['studentID' => $student_id]
                ]
            ];
            $_SESSION['student_info_csrf'] = bin2hex(random_bytes(32));
            $studentInfoFormValues = [];
            $studentInfoMessage = 'Student information updated successfully.';
            $studentInfoMessageType = 'success';
        } catch (Throwable $e) {
            error_log('Student profile information update failed: ' . $e->getMessage());
            $studentInfoMessage = $e instanceof DomainException
                ? $e->getMessage()
                : 'Unable to save your student information. Please try again.';
            $studentInfoMessageType = 'error';
        }
    }
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['update_profile_picture'])
) {
    $submittedToken = (string)($_POST['profile_picture_csrf'] ?? '');
    if (!hash_equals($_SESSION['profile_picture_csrf'], $submittedToken)) {
        $profilePictureMessage = 'Your session expired. Refresh the page and try again.';
        $profilePictureMessageType = 'error';
    } else {
        $upload = $_FILES['profile_picture'] ?? null;
        if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
            $profilePictureMessage = 'Choose a profile picture to upload.';
            $profilePictureMessageType = 'error';
        } elseif ($upload['size'] > 5 * 1024 * 1024) {
            $profilePictureMessage = 'Profile pictures must be no larger than 5 MB.';
            $profilePictureMessageType = 'error';
        } else {
            $imageInfo = @getimagesize($upload['tmp_name']);
            $mimeType = is_array($imageInfo) ? ($imageInfo['mime'] ?? '') : '';
            $allowedImageTypes = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/gif' => 'gif',
                'image/webp' => 'webp'
            ];

            if (!isset($allowedImageTypes[$mimeType])) {
                $profilePictureMessage = 'Upload a valid JPEG, PNG, GIF, or WebP image.';
                $profilePictureMessageType = 'error';
            } else {
                $uploadDirectory = dirname(__DIR__) . '/uploads/profile_pictures';
                if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                    $profilePictureMessage = 'Profile picture storage is unavailable. Please try again later.';
                    $profilePictureMessageType = 'error';
                } else {
                    $filename = bin2hex(random_bytes(16)) . '.' . $allowedImageTypes[$mimeType];
                    $newProfilePicture = 'uploads/profile_pictures/' . $filename;
                    $destination = $uploadDirectory . '/' . $filename;

                    if (!move_uploaded_file($upload['tmp_name'], $destination)) {
                        $profilePictureMessage = 'The profile picture could not be saved. Please try again.';
                        $profilePictureMessageType = 'error';
                    } else {
                        try {
                            $updateResult = $studentsCollection->updateOne(
                                $studentRecordFilter,
                                ['$set' => [
                                    'profile' => $newProfilePicture,
                                    'profile_picture_updated_at' => new MongoDB\BSON\UTCDateTime()
                                ]]
                            );
                            if ($updateResult->getMatchedCount() !== 1) {
                                throw new RuntimeException('Student record was not found for profile picture update.');
                            }

                            $oldProfilePicture = (string)($user['profile'] ?? $user['profile_picture'] ?? '');
                            $user['profile'] = $newProfilePicture;
                            $user['profile_picture'] = $newProfilePicture;
                            $_SESSION['profile_picture_csrf'] = bin2hex(random_bytes(32));
                            $profilePictureMessage = 'Profile picture updated successfully.';
                            $profilePictureMessageType = 'success';

                            if (
                                str_starts_with($oldProfilePicture, 'uploads/profile_pictures/')
                                && basename($oldProfilePicture) !== ''
                            ) {
                                $oldFile = dirname(__DIR__) . '/uploads/profile_pictures/' . basename($oldProfilePicture);
                                if (is_file($oldFile) && !unlink($oldFile)) {
                                    error_log('Unable to remove replaced profile picture: ' . $oldFile);
                                }
                            }
                        } catch (Throwable $e) {
                            error_log('Student profile picture update failed: ' . $e->getMessage());
                            if (is_file($destination) && !unlink($destination)) {
                                error_log('Unable to remove profile picture after failed update: ' . $destination);
                            }
                            $profilePictureMessage = 'Unable to update your profile picture. Please try again.';
                            $profilePictureMessageType = 'error';
                        }
                    }
                }
            }
        }
    }
}


/* =========================================================
   GET FULL NAME
========================================================= */

$firstName = getStudentValue(
    $user,
    [
        'first_name',
        'firstname',
        'firstName'
    ]
);

$middleName = getStudentValue(
    $user,
    [
        'middle_name',
        'middlename',
        'middleName'
    ]
);

$lastName = getStudentValue(
    $user,
    [
        'last_name',
        'lastname',
        'lastName'
    ]
);

$fullName = trim(
    $firstName . ' ' .
    $middleName . ' ' .
    $lastName
);

if ($fullName === '') {

    $fullName = getStudentValue(
        $user,
        [
            'full_name',
            'fullname',
            'name'
        ]
    );

}

if ($fullName === '') {
    $fullName = 'Student';
}


/* =========================================================
   GET DEPLOYMENT DATA
========================================================= */

$deploymentsCollectionName = isset($deploymentsCollection)
    ? $deploymentsCollection
    : 'deployments';

$deploymentsCollection = $conn->selectCollection(
    $deploymentsCollectionName
);


/* =========================================================
   GET LATEST DEPLOYMENT
========================================================= */

$deploy = $deploymentsCollection->findOne(
    [
        'student_id' => $student_id
    ],
    [
        'sort' => [
            '_id' => -1
        ]
    ]
);


/* =========================================================
   GET OJT COMPANY
========================================================= */

$companyName = '';

if ($deploy) {

    $companyName = getStudentValue(
        $deploy,
        [
            'company_name',
            'company',
            'companyName',
            'assigned_company',
            'deployment_company',
            'ojt_company'
        ]
    );

}


/* =========================================================
   FALLBACK COMPANY SEARCH
========================================================= */

if ($companyName === '') {

    try {

        $recentDeployments =
            $deploymentsCollection->find(
                [
                    'student_id' => $student_id
                ],
                [
                    'sort' => [
                        '_id' => -1
                    ],
                    'limit' => 10
                ]
            );

        foreach ($recentDeployments as $recentDeployment) {

            $recentDeploymentArray =
                json_decode(
                    json_encode($recentDeployment),
                    true
                );

            $possibleCompany =
                getStudentValue(
                    $recentDeploymentArray,
                    [
                        'company_name',
                        'company',
                        'companyName',
                        'assigned_company',
                        'deployment_company',
                        'ojt_company'
                    ]
                );

            if ($possibleCompany !== '') {

                $companyName =
                    $possibleCompany;

                break;
            }

        }

    } catch (Throwable $e) {

        error_log(
            "Profile deployment company search error: " .
            $e->getMessage()
        );

    }

}


/* =========================================================
   FALLBACK TO STUDENT DATA
========================================================= */

if ($companyName === '') {

    $companyName = getStudentValue(
        $user,
        [
            'ojt_company',
            'company_name',
            'company',
            'companyName',
            'assigned_company',
            'deployment_company'
        ]
    );

}

if ($companyName === '') {
    $companyName = 'Company name unavailable';
}


/* =========================================================
   DEPLOYMENT STATUS
========================================================= */

$deploymentStatus = '';

if ($deploy) {

    $deploymentStatus = trim(
        (string)(
            $deploy['status']
            ?? $deploy['deployment_status']
            ?? ''
        )
    );

}


/* =========================================================
   GET AVATAR
========================================================= */

$avatar = '';
$hasProfilePicture = false;

$profilePicture = trim(
    (string)($user['profile'] ?? $user['profile_picture'] ?? $user['profile_image'] ?? '')
);

if ($profilePicture !== '') {
    $profileFilename = basename(
        str_replace('\\', '/', $profilePicture)
    );
    $profilePictureDiskPath =
        dirname(__DIR__) . '/uploads/profile_pictures/' . $profileFilename;

    if (is_file($profilePictureDiskPath)) {
        $avatar = '../uploads/profile_pictures/' . rawurlencode($profileFilename);
        $hasProfilePicture = true;
    }
}

if ($avatar === '' && !empty($user['avatar'])) {

    $file = basename(
        $user['avatar']
    );

    $avatarPath =
        "uploads/avatars/" . $file;

    if (
        file_exists(
            __DIR__ .
            "/uploads/avatars/" .
            $file
        )
    ) {

        $avatar = $avatarPath;
        $hasProfilePicture = true;

    } elseif (
        file_exists(
            __DIR__ .
            "/" .
            $file
        )
    ) {

        $avatar = $file;
        $hasProfilePicture = true;

    }

}


/* =========================================================
   MFA STATUS
========================================================= */

$mfaEnabled =
    !empty($user['mfa_enabled'])
    ||
    !empty($user['two_factor_enabled']);


/* =========================================================
   PASSWORD CHANGE
========================================================= */

$passwordMessage = '';
$passwordMessageType = '';

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    &&
    isset($_POST['change_password'])
) {

    $currentPassword =
        $_POST['current_password'] ?? '';

    $newPassword =
        $_POST['new_password'] ?? '';

    $confirmPassword =
        $_POST['confirm_password'] ?? '';


    if (
        $currentPassword === ''
        ||
        $newPassword === ''
        ||
        $confirmPassword === ''
    ) {

        $passwordMessage =
            "Please complete all password fields.";

        $passwordMessageType =
            "error";

    }

    elseif (
        strlen($newPassword) < 8
    ) {

        $passwordMessage =
            "New password must be at least 8 characters.";

        $passwordMessageType =
            "error";

    }

    elseif (
        $newPassword !== $confirmPassword
    ) {

        $passwordMessage =
            "New password and confirmation password do not match.";

        $passwordMessageType =
            "error";

    }

    else {

        $storedPassword =
            (string)(
                $user['password']
                ?? ''
            );


        if (
            $storedPassword === ''
            ||
            !password_verify(
                $currentPassword,
                $storedPassword
            )
        ) {

            $passwordMessage =
                "Current password is incorrect.";

            $passwordMessageType =
                "error";

        }

        else {

            $hashedPassword =
                password_hash(
                    $newPassword,
                    PASSWORD_DEFAULT
                );

            try {

                $studentsCollection->updateOne(
                    $studentRecordFilter,
                    [
                        '$set' => [
                            'password' =>
                                $hashedPassword,

                            'password_updated_at' =>
                                new MongoDB\BSON\UTCDateTime()
                        ]
                    ]
                );

                $passwordMessage =
                    "Password changed successfully.";

                $passwordMessageType =
                    "success";

                $user['password'] =
                    $hashedPassword;

            } catch (Throwable $e) {

                error_log(
                    "Password update error: " .
                    $e->getMessage()
                );

                $passwordMessage =
                    "Unable to change password. Please try again.";

                $passwordMessageType =
                    "error";
            }

        }

    }

}


/* =========================================================
   MFA UPDATE
========================================================= */

$mfaMessage = '';
$mfaMessageType = '';

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    &&
    isset($_POST['mfa_action'])
) {

    $mfaAction =
        $_POST['mfa_action'];


    if ($mfaAction === 'enable') {

        try {

            $studentsCollection->updateOne(
                $studentRecordFilter,
                [
                    '$set' => [
                        'mfa_enabled' => true,
                        'mfa_updated_at' =>
                            date('Y-m-d H:i:s')
                    ]
                ]
            );

            $mfaEnabled = true;

            $mfaMessage =
                "Multi-Factor Authentication has been enabled.";

            $mfaMessageType =
                "success";

        } catch (Throwable $e) {

            error_log(
                "MFA enable error: " .
                $e->getMessage()
            );

            $mfaMessage =
                "Unable to enable MFA.";

            $mfaMessageType =
                "error";
        }

    }

    elseif ($mfaAction === 'disable') {

        try {

            $studentsCollection->updateOne(
                $studentRecordFilter,
                [
                    '$set' => [
                        'mfa_enabled' => false,
                        'mfa_updated_at' =>
                            date('Y-m-d H:i:s')
                    ]
                ]
            );

            $mfaEnabled = false;

            $mfaMessage =
                "Multi-Factor Authentication has been disabled.";

            $mfaMessageType =
                "success";

        } catch (Throwable $e) {

            error_log(
                "MFA disable error: " .
                $e->getMessage()
            );

            $mfaMessage =
                "Unable to disable MFA.";

            $mfaMessageType =
                "error";
        }

    }

}


/* =========================================================
   DISPLAY VALUES
========================================================= */

$studentID =
    getStudentValue(
        $user,
        ['student_number', 'student_id']
    );

$editStudentNumber = $studentInfoFormValues['student_number'] ?? $studentID;

$department =
    getStudentValue(
        $user,
        ['department']
    );

$academicProgram =
    getStudentValue(
        $user,
        [
            'program',
            'academic_program',
            'course'
        ]
    );

$section = getStudentValue($user, ['section']);
$studentStatus = getStudentValue($user, ['status']);
if ($studentStatus === '') {
    $studentStatus = 'Active';
}

$emailAddress =
    getStudentValue(
        $user,
        [
            'email_address',
            'email'
        ]
    );

$contactNumber =
    getStudentValue(
        $user,
        [
            'contact_number',
            'contact',
            'phone',
            'phone_number'
        ]
    );

$editFirstName = $studentInfoFormValues['first_name'] ?? $firstName;
$editLastName = $studentInfoFormValues['last_name'] ?? $lastName;
$editEmailAddress = $studentInfoFormValues['email_address'] ?? $emailAddress;
$editContactNumber = $studentInfoFormValues['contact_number'] ?? $contactNumber;
$editSection = $studentInfoFormValues['section'] ?? $section;
$editProgram = $studentInfoFormValues['program'] ?? $academicProgram;
$editDepartment = $studentInfoFormValues['department'] ?? $department;

?>
<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0"
>

<title>OJTRACK Student Profile</title>


<style>

/* =========================================================
   ROOT
========================================================= */

:root {

    --primary: #145214;
    --primary-light: #1f7a1f;
    --primary-dark: #0d3b0d;
    --primary-soft: #eaf7ea;

    --green-dark: var(--primary-dark);
    --green: var(--primary);
    --green-main: var(--primary-light);
    --green-light: #2f9630;
    --green-soft: var(--primary-soft);

    --white: #ffffff;

    --text-dark: #253525;
    --text-gray: #6d7c6d;

    --bg: #f7fbf7;

    --header-height: 92px;

}


/* =========================================================
   RESET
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


html {

    scroll-behavior: smooth;

}


body {

    min-height: 100vh;

    display: flex;
    flex-direction: column;

    overflow-x: hidden;

    background:

        radial-gradient(
            circle at 10% 10%,
            rgba(31,122,31,0.09),
            transparent 25%
        ),

        radial-gradient(
            circle at 90% 90%,
            rgba(20,82,20,0.06),
            transparent 30%
        ),

        linear-gradient(
            135deg,
            #f7fbf7 0%,
            #eaf7ea 38%,
            #ffffff 70%,
            #f2faf2 100%
        );

    background-size:
        200% 200%;

    animation:
        backgroundMove
        12s ease infinite;

}


/* =========================================================
   BACKGROUND ANIMATION
========================================================= */

@keyframes backgroundMove {

    0% {
        background-position: 0% 50%;
    }

    50% {
        background-position: 100% 50%;
    }

    100% {
        background-position: 0% 50%;
    }

}


/* =========================================================
   HEADER
   SAME HEADER AS HOMEPAGE.PHP
========================================================= */

.header {

    position: fixed;

    top: 0;
    left: 0;

    width: 100%;

    height:
        var(--header-height);

    z-index: 900;

    display: flex;

    align-items: center;

    justify-content: flex-start;

    padding:
        18px 40px;

    color: #ffffff;

    background:
        linear-gradient(
            135deg,
            #0d3b0d,
            #145214,
            #1f7a1f,
            #2f9630
        );

    background-size: 200% 200%;

    box-shadow:
        0 8px 25px
        rgba(20,82,20,0.20);

    overflow: hidden;

    animation: backgroundMove 12s ease infinite;
    transition: box-shadow 0.25s ease;

}

.header:hover {
    box-shadow: 0 12px 32px rgba(20,82,20,0.30);

}


.header::before {

    content: "";

    position: absolute;

    width: 250px;
    height: 250px;

    right: -120px;
    top: -160px;

    border-radius: 50%;

    background:
        rgba(255,255,255,0.10);

    transition: transform 0.5s ease;

}


.header::after {

    content: "";

    position: absolute;

    width: 120px;
    height: 120px;

    left: 42%;
    bottom: -90px;

    border-radius: 50%;

    background:
        rgba(255,255,255,0.07);

    transition: transform 0.5s ease;

}

.header:hover::before {
    transform: translate(-12px, 12px);
}

.header:hover::after {
    transform: translate(10px, -10px);

}


/* =========================================================
   MAIN CONTENT
========================================================= */

.main-content {

    position: relative;

    flex: 1 0 auto;
    width: 100%;

    min-height:
        calc(
            100vh -
            var(--header-height)
        );

    padding:
        135px 35px 40px;

    overflow: hidden;

}


.main-content::before {

    content: "";

    position: absolute;

    width: 330px;
    height: 330px;

    left: -150px;
    top: 120px;

    border-radius: 50%;

    background:
        rgba(31,122,31,0.07);

    animation:
        floatingCircle
        9s
        ease-in-out infinite;

}


.main-content::after {

    content: "";

    position: absolute;

    width: 280px;
    height: 280px;

    right: -120px;
    bottom: 30px;

    border-radius: 50%;

    background:
        rgba(20,82,20,0.06);

    animation:
        floatingCircle
        11s
        ease-in-out infinite
        reverse;

}


@keyframes floatingCircle {

    0%,
    100% {

        transform:
            translateY(0);

    }

    50% {

        transform:
            translateY(-25px);

    }

}


/* =========================================================
   CONTENT WRAPPER
========================================================= */

.profile-wrapper {

    position: relative;

    z-index: 5;

    width: 100%;

    max-width: 1440px;

    margin: 0 auto;

}


.profile-layout {

    display: grid;

    grid-template-columns:
        repeat(
            2,
            minmax(0, 1fr)
        );

    align-items: start;

    gap: 30px;

}


.profile-column {

    min-width: 0;

}


/* =========================================================
   BACK BUTTON
========================================================= */

.back-button {

    position: relative;

    z-index: 3;

    display: inline-flex;

    align-items: center;

    justify-content: center;

    min-width: 88px;

    min-height: 46px;

    padding: 0 16px;

    gap: 8px;

    font-size: 15px;

    font-weight: 700;

    border:
        1px solid
        rgba(255,255,255,0.80);

    border-radius: 8px;

    background:
        rgba(255,255,255,0.95);

    color:
        #145214;

    text-decoration: none;

    box-shadow:
        0 10px 25px
        rgba(0,0,0,0.15);

    transition:
        transform 0.25s ease,
        box-shadow 0.25s ease,
        background 0.25s ease,
        color 0.25s ease;

}


.back-button:focus-visible {

    outline: 3px solid rgba(31,122,31,0.45);

    outline-offset: 4px;

}


.back-button:hover {

    background:
        linear-gradient(
            135deg,
            #145214,
            #1f7a1f
        );

    color: white;

    transform:
        translateX(4px)
        translateY(-2px);

    box-shadow:
        0 14px 30px
        rgba(0,0,0,0.25);

}


.back-button:active {

    transform:
        scale(0.96);

}


.back-arrow {

    width: 22px;

    height: 22px;

    fill: none;

    stroke: currentColor;

    stroke-width: 2.2;

    stroke-linecap: round;

    stroke-linejoin: round;

    transition: transform 0.25s ease;

}


.back-button:hover .back-arrow {

    transform: translateX(-2px);


}


/* =========================================================
   PROFILE HERO
========================================================= */

.profile-hero {

    position: relative;

    width: 100%;

    padding:
        32px 30px;

    margin-bottom: 25px;

    border-radius: 25px;

    background:
        rgba(255,255,255,0.96);

    border:
        1px solid
        rgba(255,255,255,0.85);

    box-shadow:
        0 20px 50px
        rgba(20,82,20,0.10);

    transition:
        box-shadow 0.25s ease,
        border-color 0.25s ease;

    overflow: hidden;

    display: flex;

    align-items: center;

    gap: 25px;

    animation:
        cardAppear
        0.7s ease;

}

.profile-hero:hover {
    border-color: rgba(31,122,31,0.22);
    box-shadow: 0 24px 55px rgba(20,82,20,0.15);
}


.profile-hero::before {

    content: "";

    position: absolute;

    width: 150px;
    height: 150px;

    right: -70px;
    top: -70px;

    border-radius: 50%;

    background:
        rgba(31,122,31,0.08);

}


.profile-avatar-wrapper {

    position: relative;

    z-index: 2;

    width: 105px;
    height: 105px;

    flex-shrink: 0;

    padding: 5px;

    border-radius: 50%;

    background:

        linear-gradient(
            135deg,
            #145214,
            #4caf50,
            #ffffff
        );

    box-shadow:
        0 10px 25px
        rgba(31,122,31,0.20);

    transition:
        transform 0.25s ease,
        box-shadow 0.25s ease;

}

.profile-avatar-wrapper:hover {

    transform:
        translateY(-3px)
        scale(1.04);

    box-shadow:
        0 0 0 5px rgba(76,175,80,0.16),
        0 14px 30px rgba(20,82,20,0.3);

}

.profile-picture-form {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: flex-end;
    justify-content: center;
    border-radius: 50%;
}

.profile-picture-input {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
}

.profile-picture-change {
    position: absolute;
    right: 0;
    bottom: 0;
    z-index: 3;
    width: 40px;
    height: 40px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 0;
    border: 3px solid #fff;
    border-radius: 50%;
    background: #145214;
    color: #fff;
    cursor: pointer;
    box-shadow: 0 5px 14px rgba(20,82,20,0.35);
    transform: translate(20%, 20%);
    transition: background 0.2s ease, transform 0.2s ease, box-shadow 0.2s ease;
}

.profile-picture-change:hover,
.profile-picture-change:focus-visible {
    background: #1f7a1f;
    transform: translate(20%, 20%) scale(1.1);
    box-shadow: 0 7px 18px rgba(20,82,20,0.42);
}

.profile-picture-form:focus-within .profile-picture-change {
    outline: 3px solid rgba(76,175,80,0.35);
    outline-offset: 3px;
}

.profile-picture-change svg {
    width: 18px;
    height: 18px;
    fill: currentColor;
}

.profile-picture-save {
    display: none;
    position: absolute;
    top: calc(100% + 12px);
    z-index: 4;
    padding: 7px 12px;
    border: 0;
    border-radius: 999px;
    background: #1f7a1f;
    color: #fff;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
    box-shadow: 0 5px 14px rgba(20,82,20,0.24);
}

.profile-picture-form.has-selection .profile-picture-save {
    display: block;
}

.profile-picture-save:hover {
    background: #145214;
}

.profile-picture-message {
    position: relative;
    z-index: 2;
    width: 100%;
    margin: -10px 0 20px;
    padding: 11px 14px;
    border-radius: 10px;
    font-size: 14px;
}

.profile-picture-message.success {
    background: #e8f5e9;
    color: #145214;
}

.profile-picture-message.error {
    background: #fdecea;
    color: #b3261e;
}


.profile-avatar {

    width: 100%;
    height: 100%;

    object-fit: cover;

    border-radius: 50%;

    border:
        3px solid
        white;

    background:
        #ffffff;

}

.profile-avatar[hidden],
.profile-avatar-placeholder[hidden] {
    display: none;
}

.profile-avatar-placeholder {
    position: absolute;
    inset: 5px;
    z-index: 1;
    display: grid;
    place-items: center;
    overflow: hidden;
    border: 3px solid #fff;
    border-radius: 50%;
    background: linear-gradient(145deg, #fff, #eaf7ea 65%, #d7efd7);
    color: #145214;
    transition: background 0.25s ease, box-shadow 0.25s ease;
}

.profile-avatar-placeholder svg {
    width: 52px;
    height: 52px;
    transition: transform 0.25s ease;
}

.profile-avatar-wrapper:hover .profile-avatar-placeholder {
    background: linear-gradient(145deg, #fff, #d7efd7 60%, #b8e4b8);
    box-shadow: inset 0 0 0 2px rgba(31,122,31,0.12);
}

.profile-avatar-wrapper:hover .profile-avatar-placeholder svg {
    transform: translateY(-3px) scale(1.08);
}

.profile-avatar-wrapper:hover .profile-avatar {
    transform: scale(1.025);
}

.profile-avatar {
    position: relative;
    z-index: 2;
    transition: transform 0.25s ease;
}

.profile-picture-form {
    z-index: 3;
}

.profile-avatar-wrapper:focus-within {
    outline: 3px solid rgba(76,175,80,0.35);
    outline-offset: 5px;
}


.profile-hero-text {

    position: relative;

    z-index: 2;

}


.profile-hero-text h2 {

    color:
        #145214;

    font-size:
        clamp(
            25px,
            4vw,
            34px
        );

    font-weight: 800;

    margin-bottom: 7px;

}


.profile-role {

    color:
        #666;

    font-size: 14px;

    margin-bottom: 10px;

}


.profile-id {

    display: inline-block;

    padding:
        7px 13px;

    border-radius: 20px;

    background:
        #eaffea;

    color:
        #145214;

    border:
        1px solid
        #cceccc;

    font-size: 12px;

    font-weight: 800;

}


/* =========================================================
   CARD
========================================================= */

.profile-card {

    position: relative;

    width: 100%;

    margin-bottom: 25px;

    border-radius: 22px;

    background:
        rgba(255,255,255,0.96);

    border:
        1px solid
        rgba(255,255,255,0.85);

    box-shadow:
        0 15px 35px
        rgba(20,82,20,0.09);

    overflow: hidden;

    animation:
        cardAppear
        0.8s ease;

    transition:
        box-shadow 0.25s ease,
        border-color 0.25s ease;

}

.profile-card:hover {
    border-color: rgba(31,122,31,0.22);
    box-shadow: 0 22px 48px rgba(20,82,20,0.14);
}


@keyframes cardAppear {

    from {

        opacity: 0;

        transform:
            translateY(25px)
            scale(0.98);

    }

    to {

        opacity: 1;

        transform:
            translateY(0)
            scale(1);

    }

}


/* =========================================================
   STUDENT INFORMATION HEADER
========================================================= */

.student-info-header {

    width: 100%;

    min-height: 78px;

    padding:
        18px 25px;

    color:
        #145214;

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 15px;

    text-align: left;

    font-family: inherit;
}


.student-info-left {

    display: flex;

    align-items: center;

    gap: 15px;

}


.student-info-icon {

    width: 48px;
    height: 48px;

    flex-shrink: 0;

    display: flex;

    align-items: center;

    justify-content: center;

    border-radius: 14px;

    background:

        linear-gradient(
            135deg,
            #eaffea,
            #ffffff
        );

    border:
        1px solid
        #d5efd5;

    font-size: 23px;

    box-shadow:
        0 5px 15px
        rgba(31,122,31,0.10);

}


.student-info-title {

    font-size: 21px;

    font-weight: 800;

    color:
        #145214;

}


.student-info-subtitle {

    display: block;

    margin-top: 4px;

    font-size: 12px;

    color:
        #777;

    font-weight: 500;

}


.student-info-edit {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    width: 44px;

    height: 44px;

    flex: 0 0 44px;

    border: 1px solid #cce8cc;

    border-radius: 13px;

    background: #f2fbf2;

    color: #145214;

    cursor: pointer;

    transition: background .2s ease, color .2s ease, transform .2s ease, box-shadow .2s ease;

}


.student-info-edit svg {

    width: 19px;

    height: 19px;

    transition: transform .2s ease;

}


.student-info-edit:hover {

    transform: translateY(-2px) scale(1.04);

    background: #145214;

    color: #fff;

    box-shadow: 0 7px 16px rgba(20,82,20,.18);

}


.student-info-edit:hover svg {

    transform: rotate(-10deg);

}


.student-info-edit:active {

    transform: scale(.94);

}


.student-info-edit:focus-visible,
.student-info-actions button:focus-visible,
.profile-edit-input:focus-visible {

    outline: 3px solid rgba(31,122,31,.28);

    outline-offset: 2px;

}


.profile-edit-input {

    display: none;

    width: 100%;

    min-height: 42px;

    padding: 10px 12px;

    border: 1px solid #cfe2cf;

    border-radius: 10px;

    background: #fff;

    color: #222;

    font: inherit;

    font-size: 14px;

}


textarea.profile-edit-input {

    min-height: 88px;

    resize: vertical;

}


.profile-card.is-editing .info-value.editable-info-value {

    display: none;

}


.profile-card.is-editing .profile-edit-input {

    display: block;

}


.profile-card.is-editing .student-info-edit {

    display: none;

}


.student-info-actions {

    display: none;

    justify-content: flex-end;

    gap: 10px;

    padding: 0 25px 25px;

}


.profile-card.is-editing .student-info-actions {

    display: flex;

}


.student-info-actions button {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 8px;

    min-height: 42px;

    padding: 0 16px;

    border: 1px solid transparent;

    border-radius: 10px;

    font: inherit;

    font-size: 13px;

    font-weight: 800;

    cursor: pointer;

    transition: background .2s ease, transform .2s ease, box-shadow .2s ease;

}


.student-info-save {

    background: linear-gradient(135deg, #1f7a1f, #145214);

    color: #fff;

    box-shadow: 0 6px 15px rgba(31,122,31,.18);

}


.student-info-save:hover {

    transform: translateY(-2px);

    box-shadow: 0 9px 20px rgba(31,122,31,.25);

}


.student-info-cancel {

    border-color: #d9dfd9 !important;

    background: #fff;

    color: #535d53;

}


.student-info-cancel:hover {

    background: #f1f4f1;

}


.student-info-message {

    margin: 18px 25px 0;

}


.student-info-content {

    display: block;

}


.student-info-inner {

    overflow: visible;

}


.information-grid {

    padding:
        0 25px 28px;

    display: grid;

    grid-template-columns:
        repeat(
            2,
            minmax(0, 1fr)
        );

    gap: 17px;

}


.info-item {

    padding:
        17px;

    border-radius: 15px;

    background:
        #f7fff7;

    border:
        1px solid
        #e0f0e0;

    transition:
        transform 0.25s ease,
        box-shadow 0.25s ease,
        border-color 0.25s ease;

}


.info-item:hover {

    transform:
        translateY(-3px);

    border-color:
        rgba(31,122,31,0.35);

    box-shadow:
        0 8px 20px
        rgba(31,122,31,0.10);

}


.info-label {

    display: block;

    margin-bottom: 6px;

    color:
        #777;

    font-size: 10px;

    font-weight: 800;

    text-transform:
        uppercase;

    letter-spacing:
        0.7px;

}


.info-value {

    display: block;

    color:
        #222;

    font-size: 14px;

    font-weight: 700;

    line-height: 1.5;

    overflow-wrap:
        anywhere;

    word-break:
        break-word;

}


.info-item.full-width {

    grid-column:
        1 / -1;

}


/* =========================================================
   SECURITY GRID
========================================================= */

.security-grid {

    display: grid;

    grid-template-columns:
        minmax(0, 1fr);

    gap: 20px;

    margin-top: 0;

}


/* =========================================================
   SECURITY CARD
========================================================= */

.security-card {

    position: relative;

    padding:
        28px 25px;

    border-radius: 22px;

    background:
        rgba(255,255,255,0.96);

    border:
        1px solid
        rgba(255,255,255,0.85);

    box-shadow:
        0 15px 35px
        rgba(20,82,20,0.09);

    overflow: hidden;

    animation:
        cardAppear
        0.9s ease;

    transition:
        box-shadow 0.25s ease,
        border-color 0.25s ease;

}

.security-card:hover {
    border-color: rgba(31,122,31,0.22);
    box-shadow: 0 22px 48px rgba(20,82,20,0.14);
}


.security-card::before {

    content: "";

    position: absolute;

    width: 130px;
    height: 130px;

    right: -60px;
    top: -60px;

    border-radius: 50%;

    background:
        rgba(31,122,31,0.06);

}


.security-header {

    position: relative;

    z-index: 2;

    display: flex;

    align-items: center;

    gap: 14px;

    margin-bottom: 22px;

}


.security-icon {

    width: 54px;
    height: 54px;

    flex-shrink: 0;

    display: flex;

    align-items: center;

    justify-content: center;

    border-radius: 15px;

    background:

        linear-gradient(
            135deg,
            #eaffea,
            #ffffff
        );

    border:
        1px solid
        #d8efd8;

    font-size: 25px;

}


.security-header h3 {

    color:
        #145214;

    font-size: 20px;

    font-weight: 800;

}


.security-header p {

    margin-top: 4px;

    color:
        #777;

    font-size: 12px;

    line-height: 1.4;

}


/* =========================================================
   FORM
========================================================= */

.password-form {

    position: relative;

    z-index: 2;

}


.form-group {

    margin-bottom: 15px;

}


.form-group label {

    display: block;

    margin-bottom: 7px;

    color:
        #444;

    font-size: 12px;

    font-weight: 700;

}


.form-group input {

    width: 100%;

    height: 46px;

    padding:
        0 13px;

    border:
        1px solid
        #d6e6d6;

    border-radius: 11px;

    background:
        #fafffa;

    color:
        #222;

    outline: none;

    font-size: 13px;

    transition:
        border-color 0.25s ease,
        box-shadow 0.25s ease,
        background 0.25s ease;

}


.form-group input:focus {

    border-color:
        #1f7a1f;

    background:
        #ffffff;

    box-shadow:
        0 0 0 4px
        rgba(31,122,31,0.10);

}


.password-btn {

    width: 100%;

    min-height: 48px;

    margin-top: 5px;

    padding:
        12px 18px;

    border: none;

    border-radius: 12px;

    background:

        linear-gradient(
            135deg,
            #1f7a1f,
            #2f9630
        );

    color:
        white;

    font-size: 13px;

    font-weight: 800;

    cursor: pointer;

    box-shadow:
        0 7px 18px
        rgba(31,122,31,0.20);

    transition:
        transform 0.25s ease,
        box-shadow 0.25s ease,
        background 0.25s ease;

}


.password-btn:hover {

    background:

        linear-gradient(
            135deg,
            #145214,
            #238423
        );

    transform:
        translateY(-3px);

    box-shadow:
        0 12px 25px
        rgba(31,122,31,0.30);

}


.password-btn:active {

    transform:
        scale(0.97);

}


/* =========================================================
   MFA
========================================================= */

.mfa-content {

    position: relative;

    z-index: 2;

}


.mfa-status {

    display: flex;

    align-items: center;

    gap: 10px;

    padding:
        14px;

    margin-bottom: 18px;

    border-radius: 13px;

    font-size: 13px;

    font-weight: 700;

}


.mfa-status.enabled {

    background:
        #eaffea;

    color:
        #146b1a;

    border:
        1px solid
        #c7ebc7;

}


.mfa-status.disabled {

    background:
        #fff7e8;

    color:
        #9a6700;

    border:
        1px solid
        #f1dfb8;

}


.mfa-dot {

    width: 11px;
    height: 11px;

    flex-shrink: 0;

    border-radius: 50%;

    background:
        currentColor;

    box-shadow:
        0 0 0 5px
        rgba(31,122,31,0.08);

}


.mfa-description {

    color:
        #666;

    font-size: 13px;

    line-height: 1.65;

    margin-bottom: 20px;

}


.mfa-btn {

    width: 100%;

    min-height: 48px;

    border: none;

    border-radius: 12px;

    color: white;

    font-size: 13px;

    font-weight: 800;

    cursor: pointer;

    transition:
        transform 0.25s ease,
        box-shadow 0.25s ease,
        background 0.25s ease;

}


.mfa-btn.enable {

    background:

        linear-gradient(
            135deg,
            #1f7a1f,
            #2f9630
        );

    box-shadow:
        0 7px 18px
        rgba(31,122,31,0.20);

}


.mfa-btn.disable {

    background:

        linear-gradient(
            135deg,
            #555555,
            #777777
        );

    box-shadow:
        0 7px 18px
        rgba(0,0,0,0.15);

}


.mfa-btn:hover {

    transform:
        translateY(-3px);

    box-shadow:
        0 12px 25px
        rgba(0,0,0,0.20);

}


.mfa-btn:active {

    transform:
        scale(0.97);

}


/* =========================================================
   ALERTS
========================================================= */

.alert {

    position: relative;

    z-index: 10;

    width: 100%;

    margin-bottom: 20px;

    padding:
        14px 17px;

    border-radius: 13px;

    font-size: 13px;

    font-weight: 700;

    animation:
        alertAppear
        0.4s ease;

}


.alert.success {

    background:
        #eaffea;

    color:
        #146b1a;

    border:
        1px solid
        #bfe5bf;

}


.alert.error {

    background:
        #ffecec;

    color:
        #a51d1d;

    border:
        1px solid
        #efc3c3;

}


@keyframes alertAppear {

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


/* =========================================================
   FOOTER - FIXED AND CENTERED
========================================================= */

.footer {

    position: relative;
    z-index: 5;

    flex-shrink: 0;

    width: 100%;

    display: flex;
    align-items: center;
    justify-content: center;

    margin: 0;

    padding: 20px 20px 25px;

    box-sizing: border-box;

    text-align: center;

    color: rgba(255,255,255,0.90);

    font-size: 12px;
    line-height: 1.5;
}

.footer span {
    display: block;
    width: 100%;
    text-align: center;
}


/* =========================================================
   FOCUS ACCESSIBILITY
========================================================= */

button:focus-visible,
a:focus-visible,
input:focus-visible {

    outline:
        3px solid
        #baffba;

    outline-offset:
        3px;

}


/* =========================================================
   MOBILE
========================================================= */

@media(max-width: 768px) {

    :root {

        --header-height:
            86px;

    }


    .header {

        height:
            var(--header-height);

        padding:
            15px 20px;

        justify-content:
            flex-end;

        text-align:
            right;

    }


    .main-content {

        padding:
            120px 15px 45px;

    }


    .profile-layout {

        grid-template-columns:
            1fr;

        gap:
            18px;

    }


    .profile-hero {

        padding:
            25px 20px;

        flex-direction:
            column;

        text-align:
            center;

        gap:
            15px;

    }


    .profile-avatar-wrapper {

        width:
            95px;

        height:
            95px;

    }


    .information-grid {

        grid-template-columns:
            1fr;

        padding:
            0 18px 22px;

        gap:
            13px;

    }


    .info-item.full-width {

        grid-column:
            auto;

    }


    .security-grid {

        grid-template-columns:
            1fr;

        gap:
            18px;

    }


    .student-info-header {

        padding:
            17px 18px;

    }


    .student-info-title {

        font-size:
            18px;

    }


    .student-info-icon {

        width:
            44px;

        height:
            44px;

    }


    .security-card {

        padding:
            23px 19px;

    }

}


/* =========================================================
   SMALL MOBILE
========================================================= */

@media(max-width: 420px) {

    .main-content {

        padding:
            112px 12px 40px;

    }


    .profile-hero {

        border-radius:
            20px;

    }


    .profile-hero-text h2 {

        font-size:
            24px;

    }


    .student-info-left {

        gap:
            10px;

    }


    .student-info-icon {

        width:
            40px;

        height:
            40px;

        font-size:
            19px;

    }


    .student-info-title {

        font-size:
            16px;

    }


    .info-item {

        padding:
            14px;

    }


    .security-header h3 {

        font-size:
            18px;

    }

}


/* =========================================================
   REDUCED MOTION
========================================================= */

@media(prefers-reduced-motion: reduce) {

    *,
    *::before,
    *::after {

        animation-duration:
            0.01ms !important;

        animation-iteration-count:
            1 !important;

        transition-duration:
            0.01ms !important;

    }

}

</style>

</head>


<body>


<!-- =========================================================
     HEADER
     SAME AS HOMEPAGE.PHP
========================================================= -->

<header class="header">
    <a
        href="Homepage.php"
        class="back-button"
        aria-label="Back to Homepage"
        title="Back to Homepage"
    >
        <svg
            class="back-arrow"
            viewBox="0 0 24 24"
            aria-hidden="true"
            focusable="false"
        >
            <path d="M19 12H5M12 19l-7-7 7-7"/>
        </svg>
        <span>Back</span>
    </a>
</header>


<!-- =========================================================
     MAIN CONTENT
========================================================= -->

<main class="main-content">

    <div class="profile-wrapper">


        <?php if ($passwordMessage !== ''): ?>
            <div class="alert <?= htmlspecialchars($passwordMessageType) ?>">
                <?= htmlspecialchars($passwordMessage) ?>
            </div>
        <?php endif; ?>

        <?php if ($mfaMessage !== ''): ?>
            <div class="alert <?= htmlspecialchars($mfaMessageType) ?>">
                <?= htmlspecialchars($mfaMessage) ?>
            </div>
        <?php endif; ?>

        <div class="profile-layout">

            <div class="profile-column">

                <!-- =================================================
                     PROFILE HEADER
                ================================================== -->

                <section class="profile-hero">

            <div class="profile-avatar-wrapper">

                <span class="profile-avatar-placeholder" aria-hidden="true" <?= $hasProfilePicture ? 'hidden' : '' ?>>
                    <svg viewBox="0 0 24 24" fill="none" focusable="false">
                        <circle cx="12" cy="8" r="3.5" fill="currentColor"></circle>
                        <path d="M5 20c.7-3.4 3.3-5.2 7-5.2s6.3 1.8 7 5.2" stroke="currentColor" stroke-width="2" stroke-linecap="round"></path>
                    </svg>
                </span>
                <img
                    <?php if ($hasProfilePicture): ?>
                        src="<?= htmlspecialchars($avatar, ENT_QUOTES) ?>"
                    <?php endif; ?>
                    class="profile-avatar"
                    alt="Student Profile Picture"
                    <?= $hasProfilePicture ? '' : 'hidden' ?>
                    onerror="this.hidden=true;this.previousElementSibling.hidden=false"
                >

                <form class="profile-picture-form" method="POST" enctype="multipart/form-data">
                    <input
                        type="hidden"
                        name="update_profile_picture"
                        value="1"
                    >
                    <input
                        type="hidden"
                        name="profile_picture_csrf"
                        value="<?= htmlspecialchars($_SESSION['profile_picture_csrf'], ENT_QUOTES) ?>"
                    >
                    <input
                        class="profile-picture-input"
                        type="file"
                        id="profilePictureInput"
                        name="profile_picture"
                        accept="image/jpeg,image/png,image/gif,image/webp"
                        required
                    >
                    <label class="profile-picture-change" for="profilePictureInput">
                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                            <path d="M9 3 7.2 5H4a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-3.2L15 3H9Zm3 14a4 4 0 1 1 0-8 4 4 0 0 1 0 8Zm0-2a2 2 0 1 0 0-4 2 2 0 0 0 0 4Z"/>
                        </svg>
                    </label>
                    <button class="profile-picture-save" type="submit">Save photo</button>
                </form>

            </div>


            <div class="profile-hero-text">

                <h2>
                    <?= htmlspecialchars($fullName) ?>
                </h2>

                <p class="profile-role">
                    STUDENT PROFILE
                </p>

                <span class="profile-id">

                    ID:
                    <?= htmlspecialchars($studentID) ?>

                </span>

            </div>

                </section>

                <?php if ($profilePictureMessage !== ''): ?>
                    <div class="profile-picture-message <?= htmlspecialchars($profilePictureMessageType, ENT_QUOTES) ?>" role="status">
                        <?= htmlspecialchars($profilePictureMessage, ENT_QUOTES) ?>
                    </div>
                <?php endif; ?>


                <!-- =================================================
                     STUDENT INFORMATION
                ================================================== -->

                <section class="profile-card<?= $studentInfoFormValues !== [] ? ' is-editing' : '' ?>" id="studentInformationCard">

            <div class="student-info-header">

                <span class="student-info-left">

                    <span class="student-info-icon">
                        🎓
                    </span>

                    <span>

                        <span class="student-info-title">
                            Student Information
                        </span>

                        <span class="student-info-subtitle">
                            Your personal and academic details
                        </span>

                    </span>

                </span>

                <button
                    type="button"
                    class="student-info-edit"
                    id="editStudentInformation"
                    aria-label="Edit student information"
                    title="Edit student information"
                    aria-pressed="<?= $studentInfoFormValues !== [] ? 'true' : 'false' ?>"
                >
                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false">
                        <path d="M12 20h9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                        <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L8 18l-4 1 1-4 11.5-11.5Z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>

            </div>

            <?php if ($studentInfoMessage !== ''): ?>
                <div class="alert <?= htmlspecialchars($studentInfoMessageType) ?> student-info-message" role="status">
                    <?= htmlspecialchars($studentInfoMessage) ?>
                </div>
            <?php endif; ?>

            <form method="POST" id="studentInformationForm" autocomplete="on">
                <input type="hidden" name="update_student_information" value="1">
                <input type="hidden" name="student_info_csrf" value="<?= htmlspecialchars($_SESSION['student_info_csrf'], ENT_QUOTES, 'UTF-8') ?>">
            <div class="student-info-content">

                <div class="student-info-inner">

                    <div class="information-grid">


                        <!-- STUDENT NUMBER -->

                        <div class="info-item">

                            <span class="info-label">
                                Student Number
                            </span>

                            <span class="info-value editable-info-value">
                                <?= htmlspecialchars($studentID) ?>
                            </span>
                            <input class="profile-edit-input" type="text" name="student_number" aria-label="Student number" maxlength="100" required value="<?= htmlspecialchars($editStudentNumber, ENT_QUOTES, 'UTF-8') ?>">

                        </div>

                        <div class="info-item">
                            <span class="info-label">Status</span>
                            <span class="info-value"><?= htmlspecialchars($studentStatus, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>

                        <!-- FIRST NAME -->

                        <div class="info-item">

                            <span class="info-label">
                                First Name
                            </span>

                            <span class="info-value editable-info-value"><?= htmlspecialchars($firstName) ?></span>
                            <input class="profile-edit-input" type="text" name="first_name" aria-label="First name" maxlength="100" required value="<?= htmlspecialchars($editFirstName, ENT_QUOTES, 'UTF-8') ?>">

                        </div>


                        <!-- LAST NAME -->

                        <div class="info-item">

                            <span class="info-label">
                                Last Name
                            </span>

                            <span class="info-value editable-info-value"><?= htmlspecialchars($lastName) ?></span>
                            <input class="profile-edit-input" type="text" name="last_name" aria-label="Last name" maxlength="100" required value="<?= htmlspecialchars($editLastName, ENT_QUOTES, 'UTF-8') ?>">

                        </div>


                        <!-- SECTION -->

                        <div class="info-item">
                            <span class="info-label">Section</span>
                            <span class="info-value editable-info-value"><?= $section !== '' ? htmlspecialchars($section) : 'Not provided' ?></span>
                            <input class="profile-edit-input" type="text" name="section" aria-label="Section" maxlength="100" value="<?= htmlspecialchars($editSection, ENT_QUOTES, 'UTF-8') ?>">
                        </div>


                        <!-- DEPARTMENT -->

                        <div class="info-item">

                            <span class="info-label">
                                Department
                            </span>

                            <span class="info-value editable-info-value">

                                <?= $department !== ''
                                    ? htmlspecialchars($department)
                                    : 'Not provided'
                                ?>

                            </span>
                            <input class="profile-edit-input" type="text" name="department" aria-label="Department" maxlength="100" value="<?= htmlspecialchars($editDepartment, ENT_QUOTES, 'UTF-8') ?>">

                        </div>


                        <!-- ACADEMIC PROGRAM -->

                        <div class="info-item">

                            <span class="info-label">
                                Academic Program
                            </span>

                            <span class="info-value editable-info-value">

                                <?= $academicProgram !== ''
                                    ? htmlspecialchars($academicProgram)
                                    : 'Not provided'
                                ?>

                            </span>
                            <input class="profile-edit-input" type="text" name="program" aria-label="Program" maxlength="150" value="<?= htmlspecialchars($editProgram, ENT_QUOTES, 'UTF-8') ?>">

                        </div>


                        <!-- EMAIL -->

                        <div class="info-item">

                            <span class="info-label">
                                Email Address
                            </span>

                            <span class="info-value editable-info-value">

                                <?= $emailAddress !== ''
                                    ? htmlspecialchars($emailAddress)
                                    : 'Not provided'
                                ?>

                            </span>
                            <input class="profile-edit-input" type="email" name="email_address" aria-label="Email address" maxlength="254" required value="<?= htmlspecialchars($editEmailAddress, ENT_QUOTES, 'UTF-8') ?>">

                        </div>


                        <!-- CONTACT -->

                        <div class="info-item">

                            <span class="info-label">
                                Contact Number
                            </span>

                            <span class="info-value editable-info-value">

                                <?= $contactNumber !== ''
                                    ? htmlspecialchars($contactNumber)
                                    : 'Not provided'
                                ?>

                            </span>
                            <input class="profile-edit-input" type="tel" name="contact_number" aria-label="Contact number" maxlength="40" value="<?= htmlspecialchars($editContactNumber, ENT_QUOTES, 'UTF-8') ?>">

                        </div>


                    </div>

                </div>

            </div>
                <div class="student-info-actions">
                    <button type="button" class="student-info-cancel" id="cancelStudentInformation">
                        Cancel
                    </button>
                    <button type="submit" class="student-info-save">
                        <i class="fas fa-floppy-disk" aria-hidden="true"></i>
                        Save Changes
                    </button>
                </div>
            </form>

                </section>

            </div>


            <!-- =================================================
                 SECURITY
            ================================================== -->

            <div class="security-grid">


            <!-- =============================================
                 CHANGE PASSWORD
            ============================================== -->

            <section class="security-card">

                <div class="security-header">

                    <div class="security-icon">
                        🔐
                    </div>

                    <div>

                        <h3>
                            Change Password
                        </h3>

                        <p>
                            Update your account password securely.
                        </p>

                    </div>

                </div>


                <form
                    method="POST"
                    class="password-form"
                    autocomplete="off"
                >

                    <input
                        type="hidden"
                        name="change_password"
                        value="1"
                    >


                    <div class="form-group">

                        <label for="current_password">
                            Current Password
                        </label>

                        <input
                            type="password"
                            id="current_password"
                            name="current_password"
                            required
                            autocomplete="current-password"
                        >

                    </div>


                    <div class="form-group">

                        <label for="new_password">
                            New Password
                        </label>

                        <input
                            type="password"
                            id="new_password"
                            name="new_password"
                            minlength="8"
                            required
                            autocomplete="new-password"
                        >

                    </div>


                    <div class="form-group">

                        <label for="confirm_password">
                            Confirm New Password
                        </label>

                        <input
                            type="password"
                            id="confirm_password"
                            name="confirm_password"
                            minlength="8"
                            required
                            autocomplete="new-password"
                        >

                    </div>


                    <button
                        type="submit"
                        class="password-btn"
                        id="changePasswordBtn"
                    >

                        🔒 Change Password

                    </button>

                </form>

            </section>


            <!-- =============================================
                 MFA SECURITY
            ============================================== -->

            <section class="security-card">

                <div class="security-header">

                    <div>

                        <h3>
                            MFA Security
                        </h3>

                        <p>
                            Protect your OJTRACK account.
                        </p>

                    </div>

                </div>


                <div class="mfa-content">


                    <?php if ($mfaEnabled): ?>

                        <div class="mfa-status enabled">

                            <span class="mfa-dot"></span>

                            <span>
                                MFA is currently enabled
                            </span>

                        </div>

                    <?php else: ?>

                        <div class="mfa-status disabled">

                            <span class="mfa-dot"></span>

                            <span>
                                MFA is currently disabled
                            </span>

                        </div>

                    <?php endif; ?>


                    <p class="mfa-description">

                        Multi-Factor Authentication adds an
                        additional layer of security to your
                        OJTRACK student account.

                    </p>


                    <?php if ($mfaEnabled): ?>

                        <form
                            method="POST"
                            onsubmit="
                                return confirm(
                                    'Are you sure you want to disable MFA?'
                                );
                            "
                        >

                            <input
                                type="hidden"
                                name="mfa_action"
                                value="disable"
                            >

                            <button
                                type="submit"
                                class="mfa-btn disable"
                            >

                                🔓 Disable MFA

                            </button>

                        </form>

                    <?php else: ?>

                        <form
                            method="POST"
                        >

                            <input
                                type="hidden"
                                name="mfa_action"
                                value="enable"
                            >

                            <button
                                type="submit"
                                class="mfa-btn enable"
                            >

                                Enable MFA

                            </button>

                        </form>

                    <?php endif; ?>


                </div>

            </section>


        </div>


    </div>

</main>


<!-- =========================================================
     FOOTER
========================================================= -->

<footer class="footer">
    <span>OJTRACK • OJT Monitoring and Deployment System</span>
</footer>


<!-- =========================================================
     PASSWORD MATCH CHECK
========================================================= -->

<script>

(function () {

    const newPassword =
        document.getElementById(
            "new_password"
        );

    const confirmPassword =
        document.getElementById(
            "confirm_password"
        );

    if (
        !newPassword ||
        !confirmPassword
    ) {
        return;
    }


    function checkPasswordMatch() {

        if (
            confirmPassword.value === ""
        ) {

            confirmPassword.style.borderColor =
                "";

            confirmPassword.style.boxShadow =
                "";

            return;

        }


        if (
            newPassword.value ===
            confirmPassword.value
        ) {

            confirmPassword.style.borderColor =
                "#1f7a1f";

            confirmPassword.style.boxShadow =
                "0 0 0 4px rgba(31,122,31,0.10)";

        } else {

            confirmPassword.style.borderColor =
                "#d11a2a";

            confirmPassword.style.boxShadow =
                "0 0 0 4px rgba(209,26,42,0.08)";

        }

    }


    newPassword.addEventListener(
        "input",
        checkPasswordMatch
    );

    confirmPassword.addEventListener(
        "input",
        checkPasswordMatch
    );


})();

</script>


<!-- =========================================================
     PASSWORD SUBMIT VALIDATION
========================================================= -->

<script>

(function () {

    const form =
        document.querySelector(
            ".password-form"
        );

    const newPassword =
        document.getElementById(
            "new_password"
        );

    const confirmPassword =
        document.getElementById(
            "confirm_password"
        );

    if (
        !form ||
        !newPassword ||
        !confirmPassword
    ) {
        return;
    }


    form.addEventListener(
        "submit",
        function (event) {

            if (
                newPassword.value.length < 8
            ) {

                event.preventDefault();

                alert(
                    "New password must be at least 8 characters."
                );

                newPassword.focus();

                return;

            }


            if (
                newPassword.value !==
                confirmPassword.value
            ) {

                event.preventDefault();

                alert(
                    "New password and confirmation password do not match."
                );

                confirmPassword.focus();

                return;

            }

        }
    );


})();

</script>


<!-- =========================================================
     HEADER HEIGHT
========================================================= -->

<script>

(function () {

    function updateHeaderHeight() {

        const header =
            document.querySelector(
                ".header"
            );

        if (!header) {
            return;
        }


        const height =
            header.offsetHeight;


        document.documentElement
            .style
            .setProperty(
                "--header-height",
                height + "px"
            );

    }


    window.addEventListener(
        "load",
        updateHeaderHeight
    );


    window.addEventListener(
        "resize",
        function () {

            clearTimeout(
                window.__profileHeaderTimer
            );

            window.__profileHeaderTimer =
                setTimeout(
                    updateHeaderHeight,
                    100
                );

        }
    );


})();

</script>


<script>
    (function () {
        const card = document.getElementById('studentInformationCard');
        const form = document.getElementById('studentInformationForm');
        const editButton = document.getElementById('editStudentInformation');
        const cancelButton = document.getElementById('cancelStudentInformation');

        if (!card || !form || !editButton || !cancelButton) {
            return;
        }

        editButton.addEventListener('click', function () {
            card.classList.add('is-editing');
            editButton.setAttribute('aria-pressed', 'true');
            const firstNameInput = form.querySelector('[name="first_name"]');
            if (firstNameInput) {
                firstNameInput.focus();
            }
        });

        cancelButton.addEventListener('click', function () {
            form.reset();
            card.classList.remove('is-editing');
            editButton.setAttribute('aria-pressed', 'false');
        });
    })();
</script>

<script>
    const profilePictureInput = document.getElementById('profilePictureInput');
    const profilePictureForm = document.querySelector('.profile-picture-form');
    const profileAvatar = document.querySelector('.profile-avatar');
    const profileAvatarPlaceholder = document.querySelector('.profile-avatar-placeholder');

    profilePictureInput.addEventListener('change', function () {
        const file = this.files && this.files[0];
        if (!file) {
            profilePictureForm.classList.remove('has-selection');
            return;
        }

        if (!file.type.startsWith('image/')) {
            this.value = '';
            profilePictureForm.classList.remove('has-selection');
            return;
        }

        const reader = new FileReader();
        reader.onload = function (event) {
            profileAvatar.src = event.target.result;
            profileAvatar.hidden = false;
            profileAvatarPlaceholder.hidden = true;
        };
        reader.readAsDataURL(file);
        profilePictureForm.classList.add('has-selection');
    });
</script>

</body>
</html>