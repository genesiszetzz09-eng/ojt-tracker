<?php

session_start();
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../admin_access.php';

$isSuperadmin = isset($_SESSION['superadmin']);
if (!$isSuperadmin && !isset($_SESSION['admin'])) {
    header('Location: ../main_login.php');
    exit();
}
if (!$isSuperadmin) {
    enforceSippCoordinatorPageAccess();
}

if (empty($_SESSION['document_template_csrf_token'])) {
    $_SESSION['document_template_csrf_token'] = bin2hex(random_bytes(32));
}

function documentTemplateEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function documentTemplateActorName(): string
{
    $account = $_SESSION['superadmin'] ?? $_SESSION['admin'] ?? 'Account';
    if (is_array($account)) {
        $account = $account['username'] ?? $account['name'] ?? $account['full_name'] ?? 'Account';
    }

    return is_scalar($account) ? trim((string)$account) : 'Account';
}

function documentTemplateManagedPath(string $storedPath, string $uploadDirectory): ?string
{
    $storedPath = str_replace('\\', '/', trim($storedPath));
    $prefix = 'uploads/document_templates/';
    if (!str_starts_with($storedPath, $prefix)) {
        return null;
    }

    $filename = substr($storedPath, strlen($prefix));
    $directory = realpath($uploadDirectory);
    if ($filename === '' || basename($filename) !== $filename || $directory === false) {
        return null;
    }

    $filePath = realpath($directory . DIRECTORY_SEPARATOR . $filename);
    if ($filePath === false || dirname($filePath) !== $directory || !is_file($filePath)) {
        return null;
    }

    return $filePath;
}

function documentTemplateRedirect(string $type, string $message): void
{
    header('Location: document_templates.php?' . http_build_query([
        'message_type' => $type,
        'message' => $message
    ]));
    exit();
}

$uploadDirectory = __DIR__ . '/uploads/document_templates/';
try {
    $requirements = $conn->selectCollection('document_requirements');
} catch (Throwable $e) {
    error_log('Document template collection error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to access document templates.');
}
$messageType = (string)($_GET['message_type'] ?? '');
$message = (string)($_GET['message'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['document_template_csrf_token'], (string)$_POST['csrf_token'])
    ) {
        http_response_code(403);
        exit('The template request could not be verified. Refresh the page and try again.');
    }

    $action = (string)($_POST['action'] ?? '');
    if ($action === 'remove_template') {
        $requirementId = trim((string)($_POST['requirement_id'] ?? ''));
        if (!preg_match('/^[a-fA-F0-9]{24}$/', $requirementId)) {
            documentTemplateRedirect('error', 'Select a valid document requirement.');
        }

        try {
            $requirement = $requirements->findOne([
                '_id' => new MongoDB\BSON\ObjectId($requirementId)
            ]);
            if (!$requirement) {
                throw new RuntimeException('The selected document requirement no longer exists.');
            }

            $oldFilePath = documentTemplateManagedPath(
                (string)($requirement['template_file'] ?? ''),
                $uploadDirectory
            );
            $requirementName = trim((string)($requirement['requirement_name'] ?? 'Document'));
            $session = $client->startSession();
            $session->startTransaction();
            try {
                $result = $requirements->updateOne(
                    ['_id' => $requirement['_id']],
                    ['$set' => [
                        'template_file' => '',
                        'template_original_name' => '',
                        'updated_at' => new MongoDB\BSON\UTCDateTime()
                    ]],
                    ['session' => $session]
                );
                if ($result->getMatchedCount() !== 1) {
                    throw new RuntimeException('The document requirement could not be updated.');
                }

                $actorRole = $isSuperadmin ? 'superadmin' : 'admin';
                if (!logAccountActivity(
                    $actorRole,
                    documentTemplateActorName(),
                    'Document Template Removed',
                    'Document Template Removed for ' . $requirementName . '.',
                    $requirementName,
                    ['session' => $session]
                )) {
                    throw new RuntimeException('The template change could not be recorded.');
                }
                $session->commitTransaction();
            } catch (Throwable $writeError) {
                $session->abortTransaction();
                throw $writeError;
            }

            if ($oldFilePath !== null && !@unlink($oldFilePath)) {
                error_log('Unable to remove the document template file: ' . $oldFilePath);
            }
            documentTemplateRedirect('success', 'Document template removed.');
        } catch (Throwable $e) {
            error_log('Document template removal error: ' . $e->getMessage());
            documentTemplateRedirect('error', $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The document template could not be removed.');
        }
    }

    if ($action !== 'upload_templates') {
        documentTemplateRedirect('error', 'Choose a valid template action.');
    }

    $stagedTemplates = [];
    try {
        $files = $_FILES['template_files'] ?? null;
        if (
            !is_array($files) ||
            !isset($files['name'], $files['tmp_name'], $files['error']) ||
            !is_array($files['name']) ||
            !is_array($files['tmp_name']) ||
            !is_array($files['error'])
        ) {
            throw new RuntimeException('Choose at least one template file to upload.');
        }

        foreach ($files['name'] as $requirementId => $originalName) {
            $uploadError = (int)($files['error'][$requirementId] ?? UPLOAD_ERR_NO_FILE);
            if ($uploadError === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($uploadError !== UPLOAD_ERR_OK) {
                throw new RuntimeException('A selected template could not be uploaded. Choose the files again and retry.');
            }
            if (!preg_match('/^[a-fA-F0-9]{24}$/', (string)$requirementId)) {
                throw new RuntimeException('A selected document requirement is invalid.');
            }

            $extension = strtolower(pathinfo((string)$originalName, PATHINFO_EXTENSION));
            $allowedExtensions = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];
            if (!in_array($extension, $allowedExtensions, true)) {
                throw new RuntimeException('Use PDF, DOC, DOCX, JPG, JPEG, or PNG files.');
            }

            $requirement = $requirements->findOne([
                '_id' => new MongoDB\BSON\ObjectId((string)$requirementId)
            ]);
            if (!$requirement) {
                throw new RuntimeException('A selected document requirement no longer exists.');
            }

            if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0750, true) && !is_dir($uploadDirectory)) {
                throw new RuntimeException('The template storage folder could not be created.');
            }

            $filename = 'template_' . bin2hex(random_bytes(16)) . '.' . $extension;
            $newFilePath = $uploadDirectory . $filename;
            if (!move_uploaded_file((string)$files['tmp_name'][$requirementId], $newFilePath)) {
                throw new RuntimeException('A template file could not be saved.');
            }
            $originalFilename = trim(basename(str_replace('\\', '/', (string)$originalName)));
            if ($originalFilename === '') {
                $originalFilename = 'template.' . $extension;
            }

            $stagedTemplates[] = [
                'requirement' => $requirement,
                'new_file_path' => $newFilePath,
                'new_template_path' => 'uploads/document_templates/' . $filename,
                'original_name' => $originalFilename,
                'old_file_path' => documentTemplateManagedPath(
                    (string)($requirement['template_file'] ?? ''),
                    $uploadDirectory
                )
            ];
        }

        if ($stagedTemplates === []) {
            throw new RuntimeException('Choose at least one template file to upload.');
        }

        $session = $client->startSession();
        $session->startTransaction();
        try {
            foreach ($stagedTemplates as $stagedTemplate) {
                $requirement = $stagedTemplate['requirement'];
                $requirementName = trim((string)($requirement['requirement_name'] ?? 'Document'));
                $result = $requirements->updateOne(
                    ['_id' => $requirement['_id']],
                    ['$set' => [
                        'template_file' => $stagedTemplate['new_template_path'],
                        'template_original_name' => $stagedTemplate['original_name'],
                        'updated_at' => new MongoDB\BSON\UTCDateTime()
                    ]],
                    ['session' => $session]
                );
                if ($result->getMatchedCount() !== 1) {
                    throw new RuntimeException('A document requirement could not be updated.');
                }

                $actorRole = $isSuperadmin ? 'superadmin' : 'admin';
                if (!logAccountActivity(
                    $actorRole,
                    documentTemplateActorName(),
                    'Document Template Uploaded',
                    'Document Template Uploaded for ' . $requirementName . '.',
                    $requirementName,
                    ['session' => $session]
                )) {
                    throw new RuntimeException('A template change could not be recorded.');
                }
            }
            $session->commitTransaction();
        } catch (Throwable $writeError) {
            $session->abortTransaction();
            throw $writeError;
        }

        foreach ($stagedTemplates as $stagedTemplate) {
            $oldFilePath = $stagedTemplate['old_file_path'];
            if (
                $oldFilePath !== null &&
                $oldFilePath !== $stagedTemplate['new_file_path'] &&
                !@unlink($oldFilePath)
            ) {
                error_log('Unable to remove the replaced document template file: ' . $oldFilePath);
            }
        }
        documentTemplateRedirect(
            'success',
            count($stagedTemplates) . ' document template(s) uploaded and available on the student homepage.'
        );
    } catch (Throwable $e) {
        foreach ($stagedTemplates as $stagedTemplate) {
            if (is_file($stagedTemplate['new_file_path']) && !@unlink($stagedTemplate['new_file_path'])) {
                error_log('Unable to remove an uncommitted document template file: ' . $stagedTemplate['new_file_path']);
            }
        }
        error_log('Document template upload error: ' . $e->getMessage());
        documentTemplateRedirect('error', $e instanceof RuntimeException
            ? $e->getMessage()
            : 'The document templates could not be uploaded.');
    }
}

try {
    $requirementsList = iterator_to_array($requirements->find(
        [],
        ['sort' => ['requirement_name' => 1]]
    ), false);
} catch (Throwable $e) {
    error_log('Document template list load error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load document templates.');
}

$sidebarInclude = $isSuperadmin
    ? __DIR__ . '/../superadmin_sidebar.php'
    : __DIR__ . '/admin_sidebar.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Document Templates | OJTRACK</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; color: #173117; background: #f3f8f3; font-family: Inter, system-ui, -apple-system, "Segoe UI", Arial, sans-serif; }
        .main { width: calc(100% - 260px); min-height: 100vh; margin-left: 260px; padding: 28px; }
        .page-heading { margin-bottom: 20px; }
        .intro-panel { display: flex; align-items: center; gap: 16px; padding: 20px 22px; border: 1px solid #d5e8d5; border-radius: 16px; background: linear-gradient(120deg,#fff 0%,#f1faf1 100%); box-shadow: 0 8px 24px rgba(20,82,20,.06); transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease; }
        .intro-panel:hover { border-color: #9ac99a; box-shadow: 0 12px 28px rgba(20,82,20,.1); transform: translateY(-2px); }
        .intro-icon { display: grid; flex: 0 0 48px; width: 48px; height: 48px; place-items: center; border-radius: 14px; color: #fff; background: linear-gradient(135deg,#145214,#2d922d); font-size: 20px; }
        .page-heading h1 { margin: 0; color: #145214; font-size: 25px; }
        .page-heading p { margin: 6px 0 0; color: #64748b; font-size: 13px; }
        .notice { margin-bottom: 16px; padding: 12px 15px; border: 1px solid; border-radius: 10px; font-size: 13px; font-weight: 700; }
        .notice.success { border-color: #bbf7d0; color: #166534; background: #f0fdf4; }
        .notice.error { border-color: #fecaca; color: #991b1b; background: #fef2f2; }
        .table-panel { overflow: hidden; border: 1px solid #e1ebe1; border-radius: 15px; background: #fff; box-shadow: 0 8px 24px rgba(20,82,20,.06); }
        .table-tools { display: flex; align-items: center; justify-content: flex-end; gap: 10px; padding: 16px; border-bottom: 1px solid #e8f0e8; }
        .search-box { display: flex; align-items: center; width: min(100%, 430px); min-height: 42px; overflow: hidden; border: 1px solid #d5e4d5; border-radius: 9px; background: #fbfdfb; transition: border-color .2s ease, box-shadow .2s ease; }
        .search-box:focus-within { border-color: #1f7a1f; box-shadow: 0 0 0 3px rgba(31,122,31,.12); }
        .search-box input { flex: 1; width: 100%; min-width: 0; min-height: 40px; padding: 9px 13px; border: 0; color: #173117; background: transparent; font: inherit; outline: none; }
        .search-button { display: grid; flex: 0 0 42px; width: 42px; height: 40px; place-items: center; border: 0; border-left: 1px solid #d5e4d5; color: #145214; background: #eaf7ea; font-size: 15px; cursor: pointer; transition: color .2s ease, background .2s ease; }
        .search-button:hover, .search-button:focus-visible { color: #fff; background: #1f7a1f; outline: none; }
        .template-table-wrap { overflow-x: auto; }
        .template-table { width: 100%; border-collapse: separate; border-spacing: 0; min-width: 900px; }
        .template-table th { position: sticky; top: 0; z-index: 1; padding: 13px 16px; color: #fff; background: linear-gradient(135deg,#145214,#1f7a1f); font-size: 11px; text-align: left; text-transform: uppercase; letter-spacing: .04em; }
        .template-table td { padding: 14px 16px; border-bottom: 1px solid #e8f0e8; vertical-align: middle; font-size: 13px; }
        .template-table tbody tr:last-child td { border-bottom: 0; }
        .template-row { transition: background .18s ease, box-shadow .18s ease; }
        .template-row:hover { background: #f1faf1; box-shadow: inset 3px 0 #2d922d; }
        .document-name { display: flex; align-items: center; gap: 10px; color: #173117; font-weight: 800; }
        .document-name i { color: #1f7a1f; }
        .document-state { display: block; margin-top: 5px; color: #64748b; font-size: 11px; font-weight: 600; }
        .template-display { display: flex; align-items: flex-start; flex-direction: column; gap: 7px; }
        .template-link { display: inline-flex; align-items: center; gap: 7px; color: #166534; font-weight: 800; text-decoration: none; }
        .template-link:hover { color: #145214; text-decoration: underline; }
        .template-missing { color: #94a3b8; font-size: 12px; }
        .template-missing[hidden] { display: none; }
        .pending-template { display: inline-flex; align-items: center; max-width: 300px; padding: 7px 9px; border: 1px solid #bbf7d0; border-radius: 8px; color: #166534; background: #f0fdf4; font-size: 11px; font-weight: 700; overflow-wrap: anywhere; box-shadow: 0 2px 6px rgba(22,101,52,.06); transition: background .2s ease, border-color .2s ease, box-shadow .2s ease, transform .2s ease; }
        .pending-template:hover { border-color: #22c55e; background: #dcfce7; box-shadow: 0 5px 12px rgba(22,101,52,.13); transform: translateY(-1px); }
        .pending-template[hidden] { display: none; }
        .template-file-input { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0,0,0,0); clip-path: inset(50%); white-space: nowrap; }
        .action-cell { min-width: 190px; }
        .template-action-group { display: flex; align-items: center; gap: 8px; }
        .file-select-group { display: flex; align-items: center; flex-wrap: wrap; gap: 9px; }
        .file-upload-button, .re-upload-button, .remove-button { display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-height: 38px; padding: 8px 11px; border: 1px solid #cfe2cf; border-radius: 10px; color: #145214; background: #eaf7ea; font: inherit; font-size: 12px; font-weight: 800; cursor: pointer; text-decoration: none; transition: background .2s ease, color .2s ease, transform .2s ease, box-shadow .2s ease; }
        .file-upload-button:hover:not(:disabled), .file-upload-button:focus-visible, .re-upload-button:hover, .re-upload-button:focus-visible { border-color: #1f7a1f; color: #fff; background: #1f7a1f; box-shadow: 0 4px 10px rgba(20,82,20,.14); transform: translateY(-1px); }
        .file-upload-button:disabled { opacity: .65; cursor: not-allowed; }
        .remove-button:hover { border-color: #b91c1c; color: #fff; background: #b91c1c; box-shadow: 0 4px 10px rgba(185,28,28,.14); transform: translateY(-1px); }
        .remove-button { border-color: #fecaca; color: #991b1b; background: #fff7f7; }
        .upload-footer { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 16px; border-top: 1px solid #e8f0e8; background: #fbfdfb; }
        .upload-hint { display: flex; align-items: center; gap: 8px; color: #64748b; font-size: 12px; }
        .upload-hint i { color: #1f7a1f; }
        .upload-button { display: inline-flex; align-items: center; justify-content: center; gap: 9px; min-height: 42px; padding: 10px 17px; border: 1px solid #145214; border-radius: 10px; color: #fff; background: linear-gradient(135deg,#145214,#258225); font: inherit; font-size: 13px; font-weight: 800; cursor: pointer; box-shadow: 0 5px 12px rgba(20,82,20,.16); transition: box-shadow .2s ease, transform .2s ease, filter .2s ease; }
        .upload-button:not(:disabled):hover { filter: brightness(1.08); box-shadow: 0 8px 16px rgba(20,82,20,.22); transform: translateY(-1px); }
        .upload-button:disabled { opacity: .48; cursor: not-allowed; box-shadow: none; }
        .empty-row { padding: 30px !important; color: #64748b; text-align: center; }
        @media (max-width: 850px) { .main { width: 100%; margin-left: 0; padding: 18px; } }
        @media (max-width: 600px) { .intro-panel { align-items: flex-start; padding: 16px; } .intro-icon { flex-basis: 40px; width: 40px; height: 40px; } .page-heading h1 { font-size: 21px; } .search-box { width: 100%; } .table-tools { align-items: stretch; flex-direction: column; } .upload-footer { align-items: stretch; flex-direction: column; } .upload-button { width: 100%; } }
        @media (prefers-reduced-motion: reduce) { *, *::before, *::after { scroll-behavior: auto !important; transition-duration: .01ms !important; animation-duration: .01ms !important; } }
    </style>
</head>
<body>
<?php include $sidebarInclude; ?>
<main class="main">
    <header class="page-heading">
        <div class="intro-panel">
            <span class="intro-icon" aria-hidden="true"><i class="fa-solid fa-file-arrow-down"></i></span>
            <div>
                <h1>Document Template</h1>
                <p>Upload and manage the templates students can download from their homepage.</p>
            </div>
        </div>
    </header>

    <?php if ($message !== ''): ?>
        <div class="notice <?= $messageType === 'success' ? 'success' : 'error' ?>" role="status">
            <?= documentTemplateEscape($message) ?>
        </div>
    <?php endif; ?>

    <form id="templateUploadForm" method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= documentTemplateEscape($_SESSION['document_template_csrf_token']) ?>">
        <input type="hidden" name="action" value="upload_templates">
    </form>

    <section class="table-panel" aria-label="Document templates">
        <div class="table-tools">
            <div class="search-box">
                <input id="templateSearch" type="search" placeholder="Search documents..." aria-label="Search documents">
                <button class="search-button" id="templateSearchButton" type="button" aria-label="Search documents" title="Search">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                </button>
            </div>
        </div>
        <div class="template-table-wrap">
            <table class="template-table">
                <thead>
                    <tr>
                        <th scope="col">Document</th>
                        <th scope="col">Template</th>
                        <th scope="col">Choose File</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody id="templateTableBody">
                    <?php foreach ($requirementsList as $requirement): ?>
                        <?php
                        $requirementId = (string)($requirement['_id'] ?? '');
                        $requirementName = trim((string)($requirement['requirement_name'] ?? 'Document'));
                        $requirementStatus = strtolower(trim((string)($requirement['status'] ?? 'active')));
                        $storedTemplate = trim((string)($requirement['template_file'] ?? ''));
                        $existingFile = documentTemplateManagedPath($storedTemplate, $uploadDirectory);
                        $storedFilename = basename(str_replace('\\', '/', $storedTemplate));
                        $displayTemplateName = trim((string)($requirement['template_original_name'] ?? ''));
                        if ($displayTemplateName === '') {
                            $displayTemplateName = $storedFilename;
                        }
                        $templateUrl = 'uploads/document_templates/' . rawurlencode($storedFilename);
                        ?>
                        <tr class="template-row" data-search="<?= documentTemplateEscape(strtolower($requirementName . ' ' . $displayTemplateName)) ?>">
                            <td>
                                <div class="document-name">
                                    <i class="fa-solid fa-file-lines" aria-hidden="true"></i>
                                    <span><?= documentTemplateEscape($requirementName) ?></span>
                                </div>
                                <?php if ($requirementStatus !== 'active'): ?>
                                    <span class="document-state">Inactive requirement — hidden from students</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="template-display">
                                <?php if ($existingFile !== null): ?>
                                    <a class="template-link" href="<?= documentTemplateEscape($templateUrl) ?>" download>
                                        <i class="fa-solid fa-download" aria-hidden="true"></i>
                                        <?= documentTemplateEscape($displayTemplateName) ?>
                                    </a>
                                <?php elseif ($storedTemplate !== ''): ?>
                                    <span class="template-missing" data-template-empty-state>Template file is missing</span>
                                <?php else: ?>
                                    <span class="template-missing" data-template-empty-state>No template uploaded</span>
                                <?php endif; ?>
                                    <span class="pending-template" data-pending-template hidden></span>
                                </div>
                            </td>
                            <td>
                                <div class="file-select-group">
                                    <input
                                        class="template-file-input"
                                        id="template-file-<?= documentTemplateEscape($requirementId) ?>"
                                        type="file"
                                        name="template_files[<?= documentTemplateEscape($requirementId) ?>]"
                                        form="templateUploadForm"
                                        accept=".pdf,.doc,.docx,.jpg,.jpeg,.png"
                                        aria-label="Choose template for <?= documentTemplateEscape($requirementName) ?>"
                                    >
                                    <button
                                        class="file-upload-button"
                                        type="button"
                                        data-file-input="template-file-<?= documentTemplateEscape($requirementId) ?>"
                                        aria-label="Choose a template file to upload for <?= documentTemplateEscape($requirementName) ?>"
                                    >
                                        <i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>
                                        Upload
                                    </button>
                                </div>
                            </td>
                            <td class="action-cell">
                                <div class="template-action-group">
                                    <button
                                        class="re-upload-button"
                                        type="button"
                                        data-file-input="template-file-<?= documentTemplateEscape($requirementId) ?>"
                                        aria-label="Re-upload a template for <?= documentTemplateEscape($requirementName) ?>"
                                        title="Re-upload template"
                                    >
                                        <i class="fa-solid fa-arrow-rotate-right" aria-hidden="true"></i>
                                        Re-upload
                                    </button>
                                    <?php if ($existingFile !== null): ?>
                                        <form method="post" onsubmit="return confirm('Remove the template for this document?');">
                                            <input type="hidden" name="csrf_token" value="<?= documentTemplateEscape($_SESSION['document_template_csrf_token']) ?>">
                                            <input type="hidden" name="requirement_id" value="<?= documentTemplateEscape($requirementId) ?>">
                                            <input type="hidden" name="action" value="remove_template">
                                            <button class="remove-button" type="submit" aria-label="Remove template for <?= documentTemplateEscape($requirementName) ?>" title="Remove template">
                                                <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <tr id="noTemplateResults" hidden>
                        <td class="empty-row" colspan="4">No matching documents.</td>
                    </tr>
                    <?php if ($requirementsList === []): ?>
                        <tr>
                            <td class="empty-row" colspan="4">No document requirements have been created yet.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="upload-footer">
            <span class="upload-hint" id="uploadHint" role="status">
                <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                Choose one or more files; uploaded templates become available on the student homepage.
            </span>
            <button class="upload-button" id="uploadTemplatesButton" type="submit" form="templateUploadForm" disabled>
                <i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i>
                Upload selected templates
            </button>
        </div>
    </section>
</main>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const search = document.getElementById('templateSearch');
    const searchButton = document.getElementById('templateSearchButton');
    const rows = [...document.querySelectorAll('.template-row')];
    const noResults = document.getElementById('noTemplateResults');

    function filterRows() {
        const query = search.value.trim().toLowerCase();
        let visible = 0;
        rows.forEach(function (row) {
            const matches = (row.dataset.search || '').includes(query);
            row.hidden = !matches;
            if (matches) visible++;
        });
        noResults.hidden = visible !== 0 || rows.length === 0;
    }

    search.addEventListener('input', filterRows);
    searchButton.addEventListener('click', filterRows);
    search.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            filterRows();
        }
    });

    let selectedCount = 0;
    const uploadButton = document.getElementById('uploadTemplatesButton');
    const uploadHint = document.getElementById('uploadHint');

    function restoreUploadButton() {
        uploadButton.dataset.submitting = 'false';
        uploadButton.disabled = selectedCount === 0;
        uploadButton.innerHTML = '<i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i> Upload selected templates';
    }

    document.querySelectorAll('.file-upload-button, .re-upload-button').forEach(function (button) {
        button.addEventListener('click', function () {
            const input = document.getElementById(button.dataset.fileInput);
            const row = input && input.closest('.template-row');
            if (button.classList.contains('re-upload-button') && input && row) {
                if (input.dataset.selected === 'true') {
                    selectedCount--;
                    input.value = '';
                    input.dataset.selected = 'false';
                    const pendingTemplate = row.querySelector('[data-pending-template]');
                    pendingTemplate.hidden = true;
                    pendingTemplate.textContent = '';
                    const emptyTemplateState = row.querySelector('[data-template-empty-state]');
                    if (emptyTemplateState) emptyTemplateState.hidden = false;
                }
                const rowUploadButton = row.querySelector('.file-upload-button');
                rowUploadButton.disabled = false;
                rowUploadButton.innerHTML = '<i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i> Upload';
                restoreUploadButton();
                uploadHint.innerHTML = selectedCount
                    ? '<i class="fa-solid fa-circle-check" aria-hidden="true"></i>' + selectedCount + ' template' + (selectedCount === 1 ? '' : 's') + ' ready to upload to the student homepage.'
                    : '<i class="fa-solid fa-circle-info" aria-hidden="true"></i>Choose one or more files; uploaded templates become available on the student homepage.';
            }
            if (input) input.click();
        });
    });

    document.querySelectorAll('.template-file-input').forEach(function (input) {
        const row = input.closest('.template-row');
        const pendingTemplate = row.querySelector('[data-pending-template]');
        const emptyTemplateState = row.querySelector('[data-template-empty-state]');
        input.addEventListener('change', function () {
            const file = input.files[0];
            const hadFile = input.dataset.selected === 'true';
            if (file && !hadFile) selectedCount++;
            if (!file && hadFile) selectedCount--;
            input.dataset.selected = file ? 'true' : 'false';
            const rowUploadButton = row.querySelector('.file-upload-button');
            rowUploadButton.disabled = Boolean(file);
            rowUploadButton.innerHTML = file
                ? '<i class="fa-solid fa-circle-check" aria-hidden="true"></i> File selected'
                : '<i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i> Upload';
            pendingTemplate.hidden = !file;
            pendingTemplate.textContent = file ? 'Ready to upload: ' + file.name : '';
            if (emptyTemplateState) emptyTemplateState.hidden = Boolean(file);
            uploadButton.disabled = selectedCount === 0;
            uploadHint.innerHTML = selectedCount
                ? '<i class="fa-solid fa-circle-check" aria-hidden="true"></i>' + selectedCount + ' template' + (selectedCount === 1 ? '' : 's') + ' ready to upload to the student homepage.'
                : '<i class="fa-solid fa-circle-info" aria-hidden="true"></i>Choose one or more files; uploaded templates become available on the student homepage.';
            if (uploadButton.dataset.submitting === 'true') restoreUploadButton();
        });
    });

    document.getElementById('templateUploadForm').addEventListener('submit', function (event) {
        if (selectedCount === 0) {
            event.preventDefault();
            return;
        }
        uploadButton.dataset.submitting = 'true';
        uploadButton.disabled = true;
        uploadButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Uploading templates...';
    });
});
</script>
</body>
</html>
