<?php

session_start();
require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../document_archive_helpers.php';

if (empty($_SESSION['student_id'])) {
    header('Location: ../index.php');
    exit();
}

$studentId = trim((string)$_SESSION['student_id']);
$studentRecord = null;
$archiveRows = [];
$archiveError = '';
$studentName = 'Student';

function archivePageEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function archivePageDate($value): string
{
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

    return 'Not recorded';
}

function archivePageTimestamp($value): int
{
    if ($value instanceof MongoDB\BSON\UTCDateTime) {
        return $value->toDateTime()->getTimestamp();
    }

    if ($value instanceof DateTimeInterface) {
        return $value->getTimestamp();
    }

    return is_string($value) ? (strtotime($value) ?: 0) : 0;
}

function archivePageFileUrl(string $path, bool $download = false): ?string
{
    $path = ltrim(str_replace('\\', '/', trim($path)), '/');
    if (
        $path === '' ||
        str_contains($path, '..') ||
        preg_match('#^https?://#i', $path)
    ) {
        return null;
    }

    $allowedPrefixes = [
        'uploads/',
        'students/uploads/',
        'students_documents/',
        'students/'
    ];
    $allowed = false;
    foreach ($allowedPrefixes as $prefix) {
        if (str_starts_with($path, $prefix)) {
            $allowed = true;
            break;
        }
    }
    if (!$allowed) {
        return null;
    }

    $query = http_build_query([
        'file' => $path,
        'download' => $download ? '1' : null
    ]);

    return 'view_document.php?' . $query;
}

function archivePageArchiveCopyExists(string $path): bool
{
    $path = trim(str_replace('\\', '/', $path), '/');
    if (!preg_match('#^students_documents/_archive/[a-f0-9]{64}(?:\.[a-z0-9]{1,10})?$#i', $path)) {
        return false;
    }

    $archiveRoot = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'students_documents' . DIRECTORY_SEPARATOR . '_archive');
    $filePath = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path));
    return $archiveRoot !== false &&
        $filePath !== false &&
        is_file($filePath) &&
        is_readable($filePath) &&
        str_starts_with(
            strtolower($filePath),
            strtolower(rtrim($archiveRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
        );
}

try {
    $studentsCollection = getStudentsCollection();
    $identifierFields = [
        'student_id',
        'student_number',
        'studentId',
        'studentID',
        'id',
        'id_number',
        'school_id'
    ];
    $studentClauses = [];
    foreach ($identifierFields as $field) {
        $studentClauses[] = [$field => $studentId];
    }
    $studentRecord = $studentsCollection->findOne(['$or' => $studentClauses]);
    if (!$studentRecord && ctype_digit($studentId)) {
        $numericClauses = [];
        foreach ($identifierFields as $field) {
            $numericClauses[] = [$field => (int)$studentId];
        }
        $studentRecord = $studentsCollection->findOne(['$or' => $numericClauses]);
    }
    if (!$studentRecord) {
        throw new RuntimeException('Student account was not found.');
    }

    $studentName = trim((string)(
        ($studentRecord['first_name'] ?? $studentRecord['firstname'] ?? $studentRecord['firstName'] ?? '') . ' ' .
        ($studentRecord['last_name'] ?? $studentRecord['lastname'] ?? $studentRecord['lastName'] ?? '')
    ));
    if ($studentName === '') {
        $studentName = trim((string)($studentRecord['full_name'] ?? $studentRecord['fullname'] ?? $studentRecord['name'] ?? 'Student'));
    }

    $archivesCollection = $conn->selectCollection('document_archives');
    $archiveQuery = isset($studentRecord['_id'])
        ? ['student_mongo_id' => $studentRecord['_id']]
        : ['student_id' => $studentId];
    $archivedSourceIds = [];
    $archivedPaths = [];
    foreach ($archivesCollection->find($archiveQuery, ['sort' => ['archived_at' => -1]]) as $archive) {
        $sourcePath = trim((string)($archive['file_path'] ?? ''));
        if ($sourcePath === '') {
            continue;
        }

        $path = trim((string)($archive['archive_file_path'] ?? ''));
        $archiveKey = trim((string)($archive['archive_key'] ?? ''));
        if ($path !== '' && !archivePageArchiveCopyExists($path)) {
            $path = '';
        }
        if ($path === '' && $archiveKey !== '') {
            $path = copyDocumentToArchive($sourcePath, $archiveKey) ?? '';
            if ($path !== '') {
                $archivesCollection->updateOne(
                    ['archive_key' => $archiveKey],
                    ['$set' => ['archive_file_path' => $path]]
                );
            }
        }
        if ($path === '') {
            $path = $sourcePath;
        }

        $sourceRecordId = (string)($archive['source_record_id'] ?? '');
        if ($sourceRecordId !== '') {
            $archivedSourceIds[$sourceRecordId] = true;
        }
        $archivedPaths[strtolower($sourcePath)] = true;
        $archiveRows[] = [
            'title' => (string)($archive['requirement_name'] ?? 'Document Requirement'),
            'requirement_id' => (string)($archive['requirement_id'] ?? ''),
            'path' => $path,
            'file_name' => (string)($archive['original_file_name'] ?? basename($sourcePath)),
            'status' => 'Disapproved',
            'uploaded_at' => $archive['uploaded_at'] ?? null,
            'archived_at' => $archive['archived_at'] ?? null,
            'reviewed_by' => (string)($archive['reviewed_by'] ?? 'Administrator')
        ];
    }

    $documentIdentifierClauses = [];
    $identifiers = [$studentId];
    foreach ($identifierFields as $field) {
        $identifier = trim((string)($studentRecord[$field] ?? ''));
        if ($identifier !== '') {
            $identifiers[] = $identifier;
        }
    }
    foreach (array_unique($identifiers) as $identifier) {
        foreach ($identifierFields as $field) {
            $documentIdentifierClauses[] = [$field => $identifier];
            if (ctype_digit($identifier)) {
                $documentIdentifierClauses[] = [$field => (int)$identifier];
            }
        }
    }

    foreach ($conn->selectCollection('documents')->find([
        '$and' => [
            ['$or' => $documentIdentifierClauses],
            ['record_type' => 'requirement_submission'],
            ['approval_status' => ['$in' => ['disapproved', 'rejected']]],
            ['file_path' => ['$exists' => true, '$ne' => '']]
        ]
    ], ['sort' => ['date_uploaded' => -1]]) as $submission) {
        $sourceRecordId = (string)($submission['_id'] ?? '');
        $path = trim((string)($submission['file_path'] ?? ''));
        if (
            ($sourceRecordId !== '' && isset($archivedSourceIds[$sourceRecordId])) ||
            isset($archivedPaths[strtolower($path)])
        ) {
            continue;
        }

        $archivedPaths[strtolower($path)] = true;
        $archiveRows[] = [
            'title' => (string)(
                $submission['requirement_name']
                ?? $submission['requirement']
                ?? $submission['requirements']
                ?? 'Document Requirement'
            ),
            'requirement_id' => (string)($submission['requirement_id'] ?? ''),
            'path' => (string)$submission['file_path'],
            'status' => 'Disapproved',
            'uploaded_at' => $submission['date_uploaded'] ?? null,
            'archived_at' => $submission['reviewed_at'] ?? $submission['date_uploaded'] ?? null,
            'reviewed_by' => (string)($submission['reviewed_by'] ?? 'Administrator')
        ];
    }

    $legacyDocument = $conn->selectCollection('documents')->findOne([
        '$and' => [
            ['$or' => $documentIdentifierClauses],
            ['record_type' => ['$ne' => 'requirement_submission']]
        ]
    ]);
    $rejectedUploads = (array)($legacyDocument['rejected_uploads'] ?? []);
    $legacyRejectedAt = $legacyDocument['rejected_at'] ?? null;
    $legacyCustomUploads = (array)($rejectedUploads['custom_requirements'] ?? []);
    $legacyCustomDates = (array)($rejectedUploads['custom_requirements_uploaded_at'] ?? []);
    $legacyCustomNames = (array)($legacyDocument['custom_requirements_names'] ?? []);
    foreach ($legacyCustomUploads as $requirementId => $path) {
        $path = trim((string)$path);
        if ($path === '' || isset($archivedPaths[strtolower($path)])) {
            continue;
        }
        $archivedPaths[strtolower($path)] = true;
        $archiveRows[] = [
            'title' => (string)($legacyCustomNames[$requirementId] ?? 'Document Requirement'),
            'requirement_id' => (string)$requirementId,
            'path' => $path,
            'status' => 'Disapproved',
            'uploaded_at' => $legacyCustomDates[$requirementId] ?? null,
            'archived_at' => $legacyRejectedAt,
            'reviewed_by' => 'Administrator'
        ];
    }

    $legacyFileTitles = [
        'reg_form' => ['Registration Form', ['reg_form', 'registration_form']],
        'cv' => ['CV / Resume', ['cv', 'resume']],
        'mou' => ['Memorandum of Understanding', ['mou', 'memorandum_of_understanding']],
        'endorsement' => ['Endorsement Letter', ['endorsement', 'endorsement_letter']],
        'other' => ['Other Document', ['other', 'other_document']]
    ];
    foreach ($legacyFileTitles as $key => [$title, $aliases]) {
        $path = '';
        foreach ($aliases as $alias) {
            $path = trim((string)($rejectedUploads[$alias] ?? ''));
            if ($path !== '') {
                break;
            }
        }
        if ($path === '' || isset($archivedPaths[strtolower($path)])) {
            continue;
        }
        $archivedPaths[strtolower($path)] = true;
        $archiveRows[] = [
            'title' => $title,
            'requirement_id' => $key,
            'path' => $path,
            'status' => 'Disapproved',
            'uploaded_at' => null,
            'archived_at' => $legacyRejectedAt,
            'reviewed_by' => 'Administrator'
        ];
    }

    usort($archiveRows, static function (array $left, array $right): int {
        $leftTime = archivePageTimestamp($left['archived_at']);
        $rightTime = archivePageTimestamp($right['archived_at']);
        return $rightTime <=> $leftTime;
    });
} catch (Throwable $e) {
    error_log('Student archived documents load error: ' . $e->getMessage());
    $archiveRows = [];
    $archiveError = 'Archived documents could not be loaded. Please refresh the page.';
}

$requestedRequirementId = trim((string)($_GET['requirement_id'] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Archived Documents | OJTRACK</title>
    <style>
        *{margin:0;padding:0;box-sizing:border-box;font-family:Arial,Helvetica,sans-serif}
        html{scroll-behavior:smooth}
        body{
            min-height:100vh;
            background:
                radial-gradient(circle at 10% 10%,rgba(255,255,255,.18),transparent 25%),
                radial-gradient(circle at 90% 90%,rgba(0,0,0,.15),transparent 30%),
                linear-gradient(135deg,#0b4510 0%,#145214 30%,#1f7a1f 60%,#5aae5a 82%,#f4fff4 100%);
            background-size:200% 200%;
            animation:backgroundMove 12s ease infinite;
            display:flex;
            justify-content:center;
            overflow-x:hidden;
        }
        @keyframes backgroundMove{0%,100%{background-position:0% 50%}50%{background-position:100% 50%}}
        .container{width:100%;min-height:100vh;display:flex;flex-direction:column;position:relative}
        .header{
            position:relative;width:100%;height:76px;flex:0 0 76px;padding:10px 24px;
            display:flex;justify-content:space-between;align-items:center;overflow:hidden;z-index:10;
            color:#fff;background:linear-gradient(135deg,#0b3f0f,#145214,#1f7a1f,#2b8c2b);
            box-shadow:0 8px 25px rgba(0,0,0,.25);transition:box-shadow .25s ease
        }
        .header:hover{box-shadow:0 10px 28px rgba(0,0,0,.28)}
        .header::before,.header::after{content:"";position:absolute;border-radius:50%;pointer-events:none}
        .header::before{width:220px;height:220px;right:-100px;top:-130px;background:rgba(255,255,255,.08)}
        .header::after{width:100px;height:100px;left:40%;bottom:-80px;background:rgba(255,255,255,.05)}
        .header h1{
            position:relative;z-index:2;display:flex;align-items:center;gap:12px;
            font-size:23px;font-weight:800;letter-spacing:.5px;text-shadow:0 2px 5px rgba(0,0,0,.25)
        }
        .page-title-icon{
            display:grid;place-items:center;flex:0 0 42px;width:42px;height:42px;
            border:1px solid rgba(255,255,255,.24);border-radius:14px;color:#fff;background:rgba(255,255,255,.12)
        }
        .page-title-icon svg{width:22px;height:22px}
        .header-copy{position:relative;z-index:2;min-width:0}
        .back-btn{
            position:relative;z-index:3;width:42px;height:42px;display:grid;place-items:center;
            border:1px solid rgba(255,255,255,.25);border-radius:14px;color:#fff;
            background:linear-gradient(135deg,rgba(255,255,255,.2),rgba(255,255,255,.08));
            box-shadow:0 5px 14px rgba(0,0,0,.18);transition:transform .22s ease,background .22s ease;
            text-decoration:none
        }
        .back-btn:hover{color:#145214;background:linear-gradient(135deg,#fff,#e7f7e9);transform:translateY(-2px)}
        .back-btn svg{width:20px;height:20px}
        .back-btn:focus-visible,.card-actions a:focus-visible{outline:3px solid #fff;outline-offset:3px}
        .content{flex:1;position:relative;display:flex;justify-content:center;align-items:flex-start;padding:45px 20px}
        .content::before,.content::after{content:"";position:absolute;border-radius:50%;pointer-events:none}
        .content::before{width:300px;height:300px;left:-130px;top:70px;background:rgba(255,255,255,.07)}
        .content::after{width:250px;height:250px;right:-110px;bottom:30px;background:rgba(0,50,0,.1)}
        .box{
            position:relative;z-index:2;width:min(1040px,100%);max-width:100%;
            padding:clamp(24px,3.5vw,36px);border:1px solid rgba(255,255,255,.8);border-radius:28px;
            background:rgba(255,255,255,.97);box-shadow:0 25px 60px rgba(0,0,0,.28),0 5px 15px rgba(0,0,0,.08);
            backdrop-filter:blur(10px);animation:cardAppear .7s ease
        }
        @keyframes cardAppear{from{opacity:0;transform:translateY(30px) scale(.96)}to{opacity:1;transform:translateY(0) scale(1)}}
        .box h2{
            display:flex;align-items:center;gap:14px;margin-bottom:22px;color:#145214;
            font-size:25px;font-weight:800;letter-spacing:.3px
        }
        .box h2::before{
            content:"";flex:0 0 48px;width:48px;height:48px;border-radius:14px;
            background:#e9f8e9 url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%231f7a1f' stroke-width='1.8' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M3 4h18v5H3zM5 9v11h14V9M9 13h6'/%3E%3C/svg%3E") center/25px no-repeat
        }
        .student-identity{
            position:relative;display:flex;align-items:center;gap:14px;overflow:hidden;
            margin:-5px 0 20px;padding:14px 17px;border:1px solid #cfe5cf;border-radius:16px;
            background:linear-gradient(115deg,#eef9ef,#fff 72%);box-shadow:0 6px 16px rgba(20,82,20,.08);
            transition:transform .22s ease,border-color .22s ease,box-shadow .22s ease
        }
        .student-identity:hover{
            transform:translateY(-2px);border-color:#59a85e;box-shadow:0 10px 22px rgba(20,82,20,.14)
        }
        .student-avatar{
            display:grid;place-items:center;flex:0 0 46px;width:46px;height:46px;
            border:1px solid rgba(255,255,255,.7);border-radius:15px;color:#fff;
            background:linear-gradient(145deg,#145214,#38a438);box-shadow:0 5px 12px rgba(20,82,20,.2)
        }
        .student-avatar svg{width:23px;height:23px}
        .student-details{min-width:0}
        .student-label{display:block;margin-bottom:3px;color:#688068;font-size:10px;font-weight:800;letter-spacing:.09em;text-transform:uppercase}
        .student-name{display:block;color:#145214;font-size:16px;font-weight:800;line-height:1.35;overflow-wrap:anywhere}
        .intro{margin:-7px 0 20px;color:#647264;font-size:13px;line-height:1.6}
        .toolbar{
            display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:16px;padding:14px;
            border:1px solid #dce9dc;border-radius:16px;
            background:radial-gradient(circle at 8% 0%,rgba(31,122,31,.08),transparent 42%),linear-gradient(135deg,#fbfffb,#f2f8f2)
        }
        .archive-search-control{display:flex;flex:1;min-width:0;gap:8px}
        .toolbar input{
            flex:1;min-width:0;min-height:42px;padding:0 13px;border:1px solid #d5dfd6;
            border-radius:10px;background:#fff;color:#1f3b1f;font-size:13px
        }
        .toolbar input:focus{border-color:#39a34a;outline:3px solid rgba(57,163,74,.14)}
        .toolbar-button{
            min-height:42px;display:inline-flex;align-items:center;justify-content:center;gap:8px;
            padding:0 12px;border:1px solid #1f7a1f;border-radius:10px;color:#1f7a1f;
            background:#fff;font-size:12px;font-weight:800;cursor:pointer;
            transition:transform .2s ease,background .2s ease,color .2s ease,box-shadow .2s ease
        }
        .toolbar-button:hover{transform:translateY(-1px);color:#fff;background:#1f7a1f;box-shadow:0 5px 12px rgba(20,82,20,.14)}
        .toolbar-button:focus-visible{outline:3px solid rgba(57,163,74,.3);outline-offset:2px}
        .toolbar-button svg{width:18px;height:18px;flex:0 0 auto}
        .toolbar-search-button{width:42px;flex:0 0 42px;padding:0}
        .toolbar-sort-button{min-width:78px}
        .count{color:#647264;font-size:12px;font-weight:700;white-space:nowrap}
        .archive-list{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(280px,100%),1fr));gap:14px}
        .archive-card{
            min-width:0;padding:18px;border:1px solid rgba(56,164,56,.22);border-radius:18px;
            background:linear-gradient(135deg,rgba(247,255,247,.96),rgba(232,250,232,.82));
            box-shadow:0 8px 18px rgba(20,82,20,.08);transition:transform .25s ease,box-shadow .25s ease,border-color .25s ease
        }
        .archive-card:hover{transform:translateY(-3px);border-color:#38a438;box-shadow:0 12px 24px rgba(20,82,20,.13)}
        .card-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px}
        .archive-card h3{min-width:0;color:#145214;font-size:15px;line-height:1.4;overflow-wrap:anywhere}
        .badge{display:inline-flex;flex:0 0 auto;padding:5px 9px;border:1px solid #f3caca;border-radius:20px;color:#9e2929;background:#fff0f0;font-size:10px;font-weight:800}
        .file-name{margin:12px 0;color:#556257;font-size:12px;overflow-wrap:anywhere}
        .meta{display:grid;gap:6px;margin:13px 0;color:#647166;font-size:11px}
        .card-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px}
        .card-actions a{
            display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:37px;padding:0 12px;
            border:1px solid #1f7a1f;border-radius:9px;color:#1f7a1f;background:#fff;
            font-size:11px;font-weight:800;text-decoration:none;transition:transform .2s ease,background .2s ease,color .2s ease
        }
        .card-actions a:hover{color:#fff;background:#1f7a1f;transform:translateY(-2px)}
        .empty,.error{
            padding:28px;border:1px solid #dce9dc;border-radius:18px;color:#647166;
            background:rgba(255,255,255,.9);text-align:center;line-height:1.6
        }
        .error{border-color:#f1c7c7;color:#9b2525;background:#fff3f3}
        .archive-card[hidden]{display:none}
        @media(max-width:600px){
            .header{height:64px;flex-basis:64px;padding:8px 14px}
            .header h1{font-size:16px}
            .page-title-icon{flex-basis:36px;width:36px;height:36px;border-radius:12px}
            .page-title-icon svg{width:19px;height:19px}
            .back-btn{width:38px;height:38px;border-radius:12px}
            .content{padding:25px 14px}
            .box{width:100%;padding:26px 17px;margin-top:10px;border-radius:22px}
            .box h2{font-size:21px}
            .student-identity{gap:11px;padding:12px}
            .student-avatar{flex-basis:42px;width:42px;height:42px}
            .student-name{font-size:15px}
            .toolbar{align-items:stretch;flex-direction:column}
            .archive-search-control{width:100%}
            .toolbar-sort-button{align-self:flex-start}
            .count{white-space:normal}
            .archive-list{grid-template-columns:1fr}
        }
        @media(prefers-reduced-motion:reduce){
            *,*::before,*::after{animation-duration:.01ms!important;animation-iteration-count:1!important;transition-duration:.01ms!important;scroll-behavior:auto!important}
        }
    </style>
</head>
<body>
    <main class="container">
        <header class="header">
            <div class="header-copy">
                <h1>
                    <span class="page-title-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none">
                            <path d="M3 4h18v5H3zM5 9v11h14V9M9 13h6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </span>
                    <span>Archived Documents</span>
                </h1>
            </div>
            <a class="back-btn" href="documents.php" aria-label="Back to requirements" title="Back to Requirements">
                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <path d="M15 18l-6-6 6-6M9 12h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </a>
        </header>

        <section class="content">
            <div class="box">
                <h2>Archived Uploads</h2>
                <section class="student-identity" aria-label="Student account">
                    <span class="student-avatar" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none">
                            <path d="M20 20a8 8 0 0 0-16 0M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </span>
                    <span class="student-details">
                        <span class="student-label">Student</span>
                        <span class="student-name"><?= archivePageEscape($studentName) ?></span>
                    </span>
                </section>
                <p class="intro">Disapproved uploads remain available here after you submit a replacement.</p>
                <?php if ($archiveError !== ''): ?>
                    <div class="error" role="alert"><?= archivePageEscape($archiveError) ?></div>
                <?php else: ?>
                    <section class="toolbar" aria-label="Search archived documents">
                        <div class="archive-search-control">
                            <input id="archiveSearch" type="search" placeholder="Search requirement or file name" aria-label="Search archived documents">
                            <button class="toolbar-button toolbar-search-button" id="archiveSearchButton" type="button" aria-label="Search archived uploads" title="Search">
                                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                    <circle cx="10.8" cy="10.8" r="6.8" stroke="currentColor" stroke-width="2"/>
                                    <path d="m16 16 4.5 4.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                                </svg>
                            </button>
                        </div>
                        <button class="toolbar-button toolbar-sort-button" id="archiveSortButton" type="button" aria-label="Sort filenames A to Z" title="Sort by file name A to Z">
                            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                <path d="M3 5h8M3 9h6M3 13h4M17 3v18m-4-4 4 4 4-4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                            <span id="archiveSortLabel">A–Z</span>
                        </button>
                        <span class="count" id="archiveCount" role="status" aria-live="polite"></span>
                    </section>
                    <section class="archive-list" id="archiveList" aria-label="Archived document versions">
                        <?php foreach ($archiveRows as $row): ?>
                            <?php
                            if (
                                $requestedRequirementId !== '' &&
                                $requestedRequirementId !== $row['requirement_id']
                            ) {
                                continue;
                            }
                            $fileName = (string)($row['file_name'] ?? basename($row['path']));
                            $viewUrl = archivePageFileUrl($row['path']);
                            $downloadUrl = archivePageFileUrl($row['path'], true);
                            ?>
                            <article
                                class="archive-card"
                                data-archive-card
                                data-file-name="<?= archivePageEscape($fileName) ?>"
                                data-search="<?= archivePageEscape(strtolower($row['title'] . ' ' . $fileName)) ?>"
                            >
                                <div class="card-head">
                                    <h3><?= archivePageEscape($row['title']) ?></h3>
                                    <span class="badge"><?= archivePageEscape($row['status']) ?></span>
                                </div>
                                <p class="file-name"><?= archivePageEscape($fileName) ?></p>
                                <div class="meta">
                                    <span>Uploaded: <?= archivePageEscape(archivePageDate($row['uploaded_at'])) ?></span>
                                    <span>Archived: <?= archivePageEscape(archivePageDate($row['archived_at'])) ?></span>
                                    <span>Reviewed by: <?= archivePageEscape($row['reviewed_by']) ?></span>
                                </div>
                                <div class="card-actions">
                                    <?php if ($viewUrl !== null): ?>
                                        <a href="<?= archivePageEscape($viewUrl) ?>" target="_blank" rel="noopener">View file</a>
                                    <?php endif; ?>
                                    <?php if ($downloadUrl !== null): ?>
                                        <a href="<?= archivePageEscape($downloadUrl) ?>">Download</a>
                                    <?php endif; ?>
                                    <?php if ($viewUrl === null && $downloadUrl === null): ?>
                                        <span class="file-name">This file path cannot be opened.</span>
                                    <?php endif; ?>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </section>
                    <p class="empty" id="archiveEmpty" <?= $archiveRows !== [] && $requestedRequirementId === '' ? 'hidden' : '' ?>>
                        <?= $requestedRequirementId !== '' ? 'No archived upload was found for this requirement.' : 'No disapproved files have been archived yet.' ?>
                    </p>
                    <p class="empty" id="archiveNoMatches" hidden>No archived files match your search.</p>
                <?php endif; ?>
            </div>
        </section>
    </main>
    <?php if ($archiveError === ''): ?>
        <script>
        const archiveCards = Array.from(document.querySelectorAll('[data-archive-card]'));
        const archiveList = document.getElementById('archiveList');
        const archiveSearch = document.getElementById('archiveSearch');
        const archiveSearchButton = document.getElementById('archiveSearchButton');
        const archiveSortButton = document.getElementById('archiveSortButton');
        const archiveSortLabel = document.getElementById('archiveSortLabel');
        const archiveEmpty = document.getElementById('archiveEmpty');
        const archiveNoMatches = document.getElementById('archiveNoMatches');
        const archiveCount = document.getElementById('archiveCount');
        let archiveSortDirection = 'asc';
        function filterArchive(){
            const query = archiveSearch.value.trim().toLocaleLowerCase();
            let visible = 0;
            archiveCards.forEach(function(card){
                const matches = !query || card.dataset.search.includes(query);
                card.hidden = !matches;
                if(matches) visible++;
            });
            archiveCount.textContent = 'Showing ' + visible + ' of ' + archiveCards.length + ' archived versions';
            archiveEmpty.hidden = archiveCards.length > 0;
            archiveNoMatches.hidden = archiveCards.length === 0 || visible > 0;
        }
        function sortArchive(){
            const direction = archiveSortDirection === 'asc' ? 1 : -1;
            archiveCards.sort(function(left, right){
                return left.dataset.fileName.localeCompare(
                    right.dataset.fileName,
                    undefined,
                    {sensitivity:'base',numeric:true}
                ) * direction;
            });
            archiveCards.forEach(function(card){
                archiveList.appendChild(card);
            });
            const sortLabel = archiveSortDirection === 'asc' ? 'A–Z' : 'Z–A';
            archiveSortLabel.textContent = sortLabel;
            archiveSortButton.setAttribute(
                'aria-label',
                'Sort filenames ' + (archiveSortDirection === 'asc' ? 'A to Z' : 'Z to A')
            );
            archiveSortButton.title = 'Sort by file name ' +
                (archiveSortDirection === 'asc' ? 'A to Z' : 'Z to A');
            filterArchive();
        }
        archiveSearchButton.addEventListener('click', function(){
            filterArchive();
            archiveSearch.focus();
        });
        archiveSearch.addEventListener('input', filterArchive);
        archiveSearch.addEventListener('keydown', function(event){
            if(event.key === 'Enter'){
                event.preventDefault();
                filterArchive();
            }
        });
        archiveSortButton.addEventListener('click', function(){
            archiveSortDirection = archiveSortDirection === 'asc' ? 'desc' : 'asc';
            sortArchive();
        });
        sortArchive();
        </script>
    <?php endif; ?>
</body>
</html>
