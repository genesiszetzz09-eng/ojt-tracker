<?php
session_start();
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../admin_access.php';
require_once __DIR__ . '/../adviser/adviser_assignment.php';

if (!isset($_SESSION['admin'])) {
    header('Location: ../main_login.php');
    exit();
}
enforceSippCoordinatorPageAccess();

if (empty($_SESSION['adviser_section_requests_csrf'])) {
    $_SESSION['adviser_section_requests_csrf'] = bin2hex(random_bytes(32));
}

$escape = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
$redirectWithMessage = static function (string $type, string $message): void {
    $_SESSION['adviser_section_requests_flash'] = [
        'type' => $type,
        'message' => $message
    ];
    header('Location: admin_section_requests.php');
    exit();
};
$requestsCollection = $conn->selectCollection('adviser_section_requests');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $postedToken = is_string($_POST['csrf_token'] ?? null)
        ? $_POST['csrf_token']
        : '';
    if (!hash_equals((string)$_SESSION['adviser_section_requests_csrf'], $postedToken)) {
        $redirectWithMessage('error', 'Your form expired. Refresh the page and try again.');
    }

    $action = is_string($_POST['action'] ?? null)
        ? trim($_POST['action'])
        : '';
    $requestId = is_string($_POST['request_id'] ?? null)
        ? trim($_POST['request_id'])
        : '';
    if (!in_array($action, ['approve', 'reject'], true) || !preg_match('/^[a-f0-9]{24}$/i', $requestId)) {
        $redirectWithMessage('error', 'The section request could not be identified.');
    }

    try {
        $requestObjectId = new MongoDB\BSON\ObjectId($requestId);
        $request = $requestsCollection->findOne([
            '_id' => $requestObjectId,
            'status' => 'pending'
        ]);
        if ($request === null) {
            $redirectWithMessage('error', 'That request is no longer pending.');
        }

        if (isCurrentSippCoordinator()) {
            $departmentAliases = sippCoordinatorDepartmentAliases(
                currentSippCoordinatorDepartment()
            );
            if (!in_array(strtoupper(trim((string)($request['department'] ?? ''))), $departmentAliases, true)) {
                http_response_code(403);
                exit('You cannot review section requests from another department.');
            }
        }

        $reviewedAt = new MongoDB\BSON\UTCDateTime();
        if ($action === 'approve') {
            $requestedProgram = trim((string)($request['program'] ?? ''));
            $requestedSection = trim((string)($request['section'] ?? ''));
            $adviserId = trim((string)($request['adviser_id'] ?? ''));
            $adviserCollectionName = trim((string)($request['adviser_collection'] ?? ''));
            $configuredCollection = is_string($advisersCollection ?? null)
                ? trim($advisersCollection)
                : '';
            $allowedCollections = array_values(array_unique(array_filter([
                $configuredCollection,
                'advisers',
                'adviser'
            ])));

            if (
                $requestedProgram === '' ||
                $requestedSection === '' ||
                !preg_match('/^[a-f0-9]{24}$/i', $adviserId) ||
                !in_array($adviserCollectionName, $allowedCollections, true)
            ) {
                $redirectWithMessage('error', 'The adviser assignment request contains invalid data.');
            }

            $adviserCollection = $conn->selectCollection($adviserCollectionName);
            $adviser = $adviserCollection->findOne([
                '_id' => new MongoDB\BSON\ObjectId($adviserId)
            ]);
            if ($adviser === null) {
                $redirectWithMessage('error', 'The adviser account for this request could not be found.');
            }

            $adviserDepartment = strtoupper(trim((string)($adviser['department'] ?? $adviser['dept'] ?? '')));
            $requestDepartment = strtoupper(trim((string)($request['department'] ?? '')));
            $sameDepartment = $adviserDepartment !== ''
                && $requestDepartment !== ''
                && (
                    $adviserDepartment === $requestDepartment
                    || array_intersect(
                        sippCoordinatorDepartmentAliases($adviserDepartment),
                        sippCoordinatorDepartmentAliases($requestDepartment)
                    ) !== []
                );
            if (!$sameDepartment) {
                $redirectWithMessage('error', 'The adviser department no longer matches this request.');
            }

            $existingAssignments = adviserAssignedProgramSections((array)$adviser);
            $assignmentAlreadyExists = false;
            foreach ($existingAssignments as $assignment) {
                if (
                    adviserNormalizeAssignmentValue($assignment['program']) === adviserNormalizeAssignmentValue($requestedProgram) &&
                    adviserNormalizeAssignmentValue($assignment['section']) === adviserNormalizeAssignmentValue($requestedSection)
                ) {
                    $assignmentAlreadyExists = true;
                    break;
                }
            }

            if (!$assignmentAlreadyExists) {
                $assignmentUpdate = $adviserCollection->updateOne(
                    ['_id' => new MongoDB\BSON\ObjectId($adviserId)],
                    [
                        '$addToSet' => [
                            'assigned_program_sections' => [
                                'program' => $requestedProgram,
                                'section' => $requestedSection
                            ]
                        ],
                        '$set' => [
                            'assignment_updated_at' => $reviewedAt
                        ]
                    ]
                );
                if ($assignmentUpdate->getMatchedCount() !== 1) {
                    $redirectWithMessage('error', 'The adviser account changed before the request could be approved.');
                }
            }
        }

        $requestUpdate = $requestsCollection->updateOne(
            ['_id' => $requestObjectId, 'status' => 'pending'],
            [
                '$set' => [
                    'status' => $action === 'approve' ? 'approved' : 'rejected',
                    'reviewed_at' => $reviewedAt,
                    'reviewed_by' => (string)$_SESSION['admin']
                ]
            ]
        );
        if ($requestUpdate->getMatchedCount() !== 1) {
            $redirectWithMessage('error', 'This request was already reviewed by another administrator.');
        }

        $redirectWithMessage(
            'success',
            $action === 'approve'
                ? 'The program and section are now assigned to the adviser.'
                : 'The section request was rejected.'
        );
    } catch (Throwable $e) {
        error_log('Adviser section request review failed: ' . $e->getMessage());
        $redirectWithMessage('error', 'The section request could not be updated. Please try again.');
    }
}

$flash = $_SESSION['adviser_section_requests_flash'] ?? null;
unset($_SESSION['adviser_section_requests_flash']);
$loadError = '';
$requests = [];

try {
    $requestFilter = [];
    if (isCurrentSippCoordinator()) {
        $departmentAliases = sippCoordinatorDepartmentAliases(
            currentSippCoordinatorDepartment()
        );
        $requestFilter['department'] = ['$in' => $departmentAliases];
    }

    $requests = iterator_to_array(
        $requestsCollection->find(
            $requestFilter,
            ['sort' => ['created_at' => -1, '_id' => -1], 'limit' => 200]
        ),
        false
    );
} catch (Throwable $e) {
    error_log('Adviser section request list load failed: ' . $e->getMessage());
    $loadError = 'Section requests could not be loaded. Refresh the page to try again.';
}

$formatRequestDate = static function ($value): string {
    try {
        if ($value instanceof MongoDB\BSON\UTCDateTime) {
            return DateTimeImmutable::createFromMutable($value->toDateTime())
                ->setTimezone(new DateTimeZone('Asia/Manila'))
                ->format('M j, Y g:i A');
        }
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('Asia/Manila'))
                ->format('M j, Y g:i A');
        }
    } catch (Throwable $e) {
        return '';
    }
    return '';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Adviser Section Requests | OJTRACK Admin</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#f3f7f3;color:#193719;font-family:Arial,sans-serif}
        .section-requests-main{min-height:100vh;margin-left:260px;padding:26px}
        .section-requests-header,.section-requests-panel{padding:22px;border:1px solid #e1ece1;border-radius:16px;background:#fff;box-shadow:0 10px 24px rgba(20,82,20,.06)}
        .section-requests-header{margin-bottom:20px}
        .section-requests-header h1{margin:0;font-size:24px}
        .section-requests-header p{margin:7px 0 0;color:#637263;font-size:13px;line-height:1.55}
        .section-requests-panel h2{margin:0 0 14px;font-size:18px}
        .section-request-list{display:grid;gap:12px}
        .section-request-card{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:16px;align-items:center;padding:16px;border:1px solid #e3ece3;border-radius:12px;background:#fbfdfb}
        .section-request-card h3{margin:0;font-size:15px;line-height:1.4}
        .section-request-meta{display:flex;flex-wrap:wrap;gap:7px;margin-top:8px}
        .section-request-tag{display:inline-flex;align-items:center;gap:5px;padding:5px 8px;border-radius:20px;color:#275027;background:#e8f5e8;font-size:11px;font-weight:800}
        .section-request-tag.pending{color:#77470b;background:#fff2d6}
        .section-request-tag.approved{color:#145214;background:#e4f5e4}
        .section-request-tag.rejected{color:#8a2020;background:#fff0f0}
        .section-request-date{display:block;margin-top:7px;color:#697969;font-size:11px}
        .section-request-actions{display:flex;flex-wrap:wrap;gap:8px}
        .section-request-actions form{margin:0}
        .section-review-button{min-height:38px;padding:9px 12px;border:0;border-radius:8px;color:#fff;font:inherit;font-size:12px;font-weight:800;cursor:pointer}
        .section-review-button.approve{background:#1f7a1f}
        .section-review-button.approve:hover{background:#145214}
        .section-review-button.reject{background:#a83232}
        .section-review-button.reject:hover{background:#7f1d1d}
        .section-request-flash{margin-bottom:16px;padding:12px 14px;border-radius:10px;font-size:13px;line-height:1.5}
        .section-request-flash.success{border:1px solid #b7dfb7;color:#145214;background:#effbef}
        .section-request-flash.error,.section-request-load-error{border:1px solid #f1b6b6;color:#8a2020;background:#fff2f2}
        .section-request-empty{padding:24px;border:1px dashed #cbd9cb;border-radius:12px;color:#697969;text-align:center;font-size:13px}
        @media(max-width:900px){.section-requests-main{margin-left:230px;padding:20px}}
        @media(max-width:650px){.section-requests-main{margin-left:0;padding:14px}.section-requests-header,.section-requests-panel{padding:17px}.section-requests-header h1{font-size:21px}.section-request-card{grid-template-columns:1fr}.section-request-actions{justify-content:flex-start}}
    </style>
</head>
<body>
<?php include __DIR__ . '/admin_sidebar.php'; ?>
<main class="section-requests-main">
    <header class="section-requests-header">
        <h1><i class="fa-solid fa-layer-group" aria-hidden="true"></i> Adviser Section Requests</h1>
        <p>Review section access requests. Approved program and section assignments determine which student records an adviser can view.</p>
    </header>

    <?php if (is_array($flash)): ?>
        <?php $flashType = ($flash['type'] ?? '') === 'error' ? 'error' : 'success'; ?>
        <div class="section-request-flash <?= $flashType ?>" role="<?= $flashType === 'error' ? 'alert' : 'status' ?>">
            <?= $escape($flash['message'] ?? '') ?>
        </div>
    <?php endif; ?>
    <?php if ($loadError !== ''): ?>
        <div class="section-request-flash section-request-load-error" role="alert"><?= $escape($loadError) ?></div>
    <?php endif; ?>

    <section class="section-requests-panel" aria-labelledby="sectionRequestsTitle">
        <h2 id="sectionRequestsTitle">Requests</h2>
        <?php if ($requests === []): ?>
            <div class="section-request-empty">There are no section requests to review.</div>
        <?php else: ?>
            <div class="section-request-list">
                <?php foreach ($requests as $request): ?>
                    <?php
                    $status = strtolower(trim((string)($request['status'] ?? 'pending')));
                    $statusClass = in_array($status, ['pending', 'approved', 'rejected'], true)
                        ? $status
                        : 'pending';
                    $requestId = (string)($request['_id'] ?? '');
                    ?>
                    <article class="section-request-card">
                        <div>
                            <h3><?= $escape($request['program'] ?? 'Program not specified') ?> — <?= $escape($request['section'] ?? 'Section not specified') ?></h3>
                            <div class="section-request-meta">
                                <span class="section-request-tag"><?= $escape($request['adviser_name'] ?? 'Adviser') ?></span>
                                <span class="section-request-tag"><?= $escape($request['department'] ?? 'Department not recorded') ?></span>
                                <span class="section-request-tag <?= $statusClass ?>"><?= ucfirst($statusClass) ?></span>
                            </div>
                            <time class="section-request-date"><?= $escape($formatRequestDate($request['created_at'] ?? null)) ?></time>
                        </div>
                        <?php if ($status === 'pending' && preg_match('/^[a-f0-9]{24}$/i', $requestId)): ?>
                            <div class="section-request-actions">
                                <form method="post">
                                    <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['adviser_section_requests_csrf']) ?>">
                                    <input type="hidden" name="request_id" value="<?= $escape($requestId) ?>">
                                    <button class="section-review-button approve" type="submit" name="action" value="approve">
                                        <i class="fa-solid fa-check" aria-hidden="true"></i> Approve
                                    </button>
                                </form>
                                <form method="post" onsubmit="return confirm('Reject this section request?');">
                                    <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['adviser_section_requests_csrf']) ?>">
                                    <input type="hidden" name="request_id" value="<?= $escape($requestId) ?>">
                                    <button class="section-review-button reject" type="submit" name="action" value="reject">
                                        <i class="fa-solid fa-xmark" aria-hidden="true"></i> Reject
                                    </button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
