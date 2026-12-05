<?php
session_start();
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../admin_access.php';

if (!isset($_SESSION['admin'])) {
    header('Location: ../main_login.php');
    exit();
}
enforceSippCoordinatorPageAccess();

$isDepartmentScopedAdmin = isCurrentSippCoordinator();
$catalogOwnerId = currentAdminCatalogOwnerId();
$programsCollection = $conn->selectCollection('programs');
$studentsCollection = getStudentsCollection();

if (empty($_SESSION['program_csrf_token'])) {
    $_SESSION['program_csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string)($_POST['action'] ?? 'add_program'));
    $token = (string)($_POST['csrf_token'] ?? '');
    $programName = trim((string)($_POST['program_name'] ?? ''));
    $majorName = trim((string)($_POST['major_name'] ?? ''));
    $sectionName = trim((string)($_POST['section_name'] ?? ''));
    $normalizedProgram = strtolower(preg_replace('/\s+/', ' ', $programName));
    $returnUrl = 'admin_programs.php';

    if (in_array($action, ['add_major', 'add_section'], true)) {
        $returnParams = ['program' => $programName];
        if ($action === 'add_section') {
            $returnParams['major'] = $majorName;
        }
        $returnUrl = 'adminpage.php?' . http_build_query($returnParams);
    }

    if (!hash_equals($_SESSION['program_csrf_token'], $token)) {
        $_SESSION['program_flash'] = ['type' => 'error', 'message' => 'Your session expired. Please try again.'];
    } elseif (!in_array($action, ['add_program', 'add_major', 'add_section'], true)) {
        $_SESSION['program_flash'] = ['type' => 'error', 'message' => 'Invalid program action.'];
    } elseif ($programName === '' || strlen($programName) > 120) {
        $_SESSION['program_flash'] = ['type' => 'error', 'message' => 'Enter a program name up to 120 characters.'];
    } elseif (
        $action === 'add_program' &&
        strtolower(trim((string)preg_replace('/\s+/', ' ', $programName))) === 'engineering'
    ) {
        $_SESSION['program_flash'] = ['type' => 'error', 'message' => 'Engineering is not available in the Program menu.'];
    } elseif ($action === 'add_program') {
        $existingProgram = $programsCollection->findOne([
            'owner_id' => $catalogOwnerId,
            'normalized_name' => $normalizedProgram
        ]);

        if ($existingProgram) {
            $_SESSION['program_flash'] = ['type' => 'error', 'message' => 'That program is already in the catalog.'];
        } else {
            $programsCollection->insertOne([
                'name' => $programName,
                'normalized_name' => $normalizedProgram,
                'owner_id' => $catalogOwnerId,
                'created_at' => new MongoDB\BSON\UTCDateTime()
            ]);
            $_SESSION['program_flash'] = ['type' => 'success', 'message' => 'Program added to the catalog.'];
        }
    } elseif (
        ($action === 'add_major' && ($majorName === '' || strlen($majorName) > 120)) ||
        ($action === 'add_section' && (
            $majorName === '' ||
            strlen($majorName) > 120 ||
            $sectionName === '' ||
            strlen($sectionName) > 120
        ))
    ) {
        $_SESSION['program_flash'] = ['type' => 'error', 'message' => 'Enter a valid major or section name up to 120 characters.'];
    } else {
        $programExists = $programsCollection->findOne([
            'owner_id' => $catalogOwnerId,
            '$or' => [
                ['normalized_name' => $normalizedProgram],
                ['name' => $programName],
                ['program_name' => $programName]
            ]
        ]) !== null;
        if (!$programExists) {
            $programExists = $studentsCollection->findOne(combineAdminStudentFilter([
                '$or' => [
                    ['program' => $programName],
                    ['academic_program' => $programName],
                    ['course' => $programName]
                ]
            ])) !== null;
        }

        if (!$programExists) {
            $_SESSION['program_flash'] = ['type' => 'error', 'message' => 'The selected program is not in your account catalog or department.'];
        } else {
            $normalizedMajor = strtolower(preg_replace('/\s+/', ' ', $majorName));
            $programMajorsCollection = $conn->selectCollection('program_majors');
            $programSectionsCollection = $conn->selectCollection('program_sections');
            $majorId = hash('sha256', $catalogOwnerId . "\0" . $normalizedProgram . "\0" . $normalizedMajor);
            $ownedMajor = $programMajorsCollection->findOne([
                'owner_id' => $catalogOwnerId,
                'normalized_program_name' => $normalizedProgram,
                'normalized_name' => $normalizedMajor
            ]);
            $departmentMajorExists = false;
            if ($action === 'add_section' && $ownedMajor === null) {
                $departmentMajorExists = $studentsCollection->findOne(combineAdminStudentFilter([
                    '$and' => [
                        [
                            '$or' => [
                                ['program' => $programName],
                                ['academic_program' => $programName],
                                ['course' => $programName]
                            ]
                        ],
                        [
                            '$or' => [
                                ['major' => $majorName],
                                ['specialization' => $majorName],
                                ['concentration' => $majorName]
                            ]
                        ]
                    ]
                ])) !== null;
            }

            if ($action === 'add_section' && $ownedMajor === null && !$departmentMajorExists) {
                $_SESSION['program_flash'] = ['type' => 'error', 'message' => 'The selected major is not in your account catalog or department.'];
            } else {
                try {
                    $majorResult = $programMajorsCollection->updateOne(
                        ['_id' => $majorId],
                        [
                            '$setOnInsert' => [
                                'program_name' => $programName,
                                'normalized_program_name' => $normalizedProgram,
                                'name' => $majorName,
                                'normalized_name' => $normalizedMajor,
                                'owner_id' => $catalogOwnerId,
                                'created_at' => new MongoDB\BSON\UTCDateTime()
                            ]
                        ],
                        ['upsert' => true]
                    );

                    if ($action === 'add_major') {
                        $_SESSION['program_flash'] = $majorResult->getUpsertedCount() > 0
                            ? ['type' => 'success', 'message' => 'Major added to the Program menu.']
                            : ['type' => 'error', 'message' => 'That major is already in this program.'];
                    } else {
                        $normalizedSection = strtolower(preg_replace('/\s+/', ' ', $sectionName));
                        $sectionId = hash(
                            'sha256',
                            $catalogOwnerId . "\0" . $normalizedProgram . "\0" . $normalizedMajor . "\0" . $normalizedSection
                        );
                        $sectionResult = $programSectionsCollection->updateOne(
                            ['_id' => $sectionId],
                            [
                                '$setOnInsert' => [
                                    'program_name' => $programName,
                                    'normalized_program_name' => $normalizedProgram,
                                    'major_name' => $majorName,
                                    'normalized_major_name' => $normalizedMajor,
                                    'name' => $sectionName,
                                    'normalized_name' => $normalizedSection,
                                    'owner_id' => $catalogOwnerId,
                                    'created_at' => new MongoDB\BSON\UTCDateTime()
                                ]
                            ],
                            ['upsert' => true]
                        );
                        $_SESSION['program_flash'] = $sectionResult->getUpsertedCount() > 0
                            ? ['type' => 'success', 'message' => 'Section added to the Major menu.']
                            : ['type' => 'error', 'message' => 'That section is already in this major.'];
                    }
                } catch (Throwable $e) {
                    error_log('Program menu option save error: ' . $e->getMessage());
                    $_SESSION['program_flash'] = ['type' => 'error', 'message' => 'Unable to save the Program menu option.'];
                }
            }
        }
    }

    header('Location: ' . $returnUrl);
    exit();
}

$flash = $_SESSION['program_flash'] ?? null;
unset($_SESSION['program_flash']);
$programNames = [];

foreach ($programsCollection->find(
    ['owner_id' => $catalogOwnerId],
    ['projection' => ['name' => 1, 'program_name' => 1]]
) as $program) {
    $name = trim((string)($program['name'] ?? $program['program_name'] ?? ''));
    $normalizedName = strtolower(trim((string)preg_replace('/\s+/', ' ', $name)));
    if ($name !== '' && $normalizedName !== 'engineering') {
        $programNames[strtolower($name)] = $name;
    }
}

$programList = [];
foreach ($programNames as $name) {
    $programList[] = [
        'name' => $name,
        'students' => (int)$studentsCollection->countDocuments(combineAdminStudentFilter([
            '$or' => [
                ['program' => $name],
                ['academic_program' => $name],
                ['course' => $name]
            ]
        ]))
    ];
}

usort($programList, static function ($left, $right) {
    return strnatcasecmp($left['name'], $right['name']);
});

function programPageEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Program Management | OJTRACK</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#f4f8f4;color:#173117;font-family:Inter,system-ui,-apple-system,"Segoe UI",sans-serif}
        .main{width:calc(100% - 260px);margin-left:260px;padding:30px}
        .page-header,.program-form,.program-list{padding:24px;background:#fff;border:1px solid #e3eee3;border-radius:14px;box-shadow:0 8px 25px rgba(20,82,20,.06)}
        .page-header{margin-bottom:20px}
        .page-header h1{margin:0 0 6px;color:#145214;font-size:24px}
        .page-header p,.program-row span{margin:0;color:#64748b;font-size:13px;line-height:1.6}
        .program-form{display:grid;grid-template-columns:1fr auto;align-items:end;gap:12px;margin-bottom:20px}
        .field{display:grid;gap:7px}
        .field label{font-size:13px;font-weight:700}
        .field input{width:100%;min-height:44px;padding:10px 12px;border:1px solid #cbd9cb;border-radius:8px;color:#173117;font:inherit}
        .field input:focus{outline:2px solid #5da65d;outline-offset:2px}
        .add-button{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:44px;padding:0 16px;border:0;border-radius:8px;color:#fff;background:#17631c;font:inherit;font-size:13px;font-weight:800;cursor:pointer;transition:background .2s ease,transform .2s ease}
        .add-button:hover{background:#104b15;transform:translateY(-1px)}
        .flash{margin-bottom:16px;padding:12px 14px;border-radius:8px;font-size:13px;font-weight:700}
        .flash.success{color:#17631c;background:#e8f6e8}
        .flash.error{color:#9e2929;background:#fff0f0}
        .list-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px}
        .list-heading h2{margin:0;font-size:17px}
        .program-list{display:grid;gap:0}
        .program-row{display:flex;justify-content:space-between;align-items:center;gap:16px;padding:13px 2px;border-bottom:1px solid #edf2ed}
        .program-row:last-child{border-bottom:0}
        .program-row a{color:#17631c;font-size:13px;font-weight:800;text-decoration:none}
        .program-row a:hover{text-decoration:underline;text-underline-offset:3px}
        .student-count{flex:0 0 auto;padding:5px 9px;border-radius:20px;color:#17631c;background:#eaf7ea;font-size:11px;font-weight:800}
        .empty-state{padding:18px 0;color:#64748b;font-size:13px}
        @media(max-width:900px){.main{width:calc(100% - 230px);margin-left:230px;padding:20px}}
        @media(max-width:700px){.main{width:100%;margin-left:0;padding:16px}.program-form{grid-template-columns:1fr}.add-button{width:100%}}
    </style>
</head>
<body>
    <?php include __DIR__ . '/admin_sidebar.php'; ?>
    <main class="main">
        <header class="page-header">
            <h1><i class="fa-solid fa-graduation-cap" aria-hidden="true"></i> Program Management</h1>
            <p>Add academic programs and view the number of students currently associated with each one.</p>
        </header>

        <?php if (is_array($flash)): ?>
            <div class="flash <?= programPageEscape($flash['type'] ?? 'success') ?>" role="status">
                <?= programPageEscape($flash['message'] ?? '') ?>
            </div>
        <?php endif; ?>

        <form class="program-form" method="post">
            <div class="field">
                <label for="programName">Program name</label>
                <input id="programName" name="program_name" type="text" maxlength="120" required placeholder="e.g. Bachelor of Science in Information Technology">
                <input type="hidden" name="csrf_token" value="<?= programPageEscape($_SESSION['program_csrf_token']) ?>">
            </div>
            <button class="add-button" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add Program</button>
        </form>

        <section class="program-list" aria-labelledby="programListTitle">
            <div class="list-heading">
                <h2 id="programListTitle">Programs</h2>
            </div>
            <?php if ($programList === []): ?>
                <div class="empty-state">No programs in your account catalog. Add one above or use the Program menu to add options for your department.</div>
            <?php else: ?>
                <?php foreach ($programList as $program): ?>
                    <div class="program-row">
                        <a href="<?= $isDepartmentScopedAdmin ? 'studentlistpage.php' : 'admin_department.php' ?>?program=<?= rawurlencode($program['name']) ?>">
                            <?= programPageEscape($program['name']) ?>
                        </a>
                        <span class="student-count"><?= (int)$program['students'] ?> students</span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>