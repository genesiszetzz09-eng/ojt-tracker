<?php

function getDocumentArchivesCollection($database)
{
    $collectionName = 'document_archives';
    foreach ($database->listCollections(['filter' => ['name' => $collectionName]]) as $collectionInfo) {
        return $database->selectCollection($collectionInfo->getName());
    }

    try {
        $database->createCollection($collectionName);
    } catch (Throwable $e) {
        if ((int)$e->getCode() !== 48) {
            throw $e;
        }
    }

    return $database->selectCollection($collectionName);
}

function copyDocumentToArchive(string $filePath, string $archiveKey): ?string
{
    $filePath = trim(str_replace('\\', '/', $filePath), '/');
    if (
        $filePath === '' ||
        str_contains($filePath, '..') ||
        preg_match('#^[a-z]:/#i', $filePath) ||
        preg_match('#^https?://#i', $filePath)
    ) {
        return null;
    }

    $allowedSourcePrefixes = [
        'uploads/',
        'students/uploads/',
        'students_documents/'
    ];
    $sourcePath = null;
    foreach ($allowedSourcePrefixes as $prefix) {
        if (!str_starts_with($filePath, $prefix)) {
            continue;
        }

        $candidate = realpath(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $filePath));
        $sourceRoot = realpath(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, rtrim($prefix, '/')));
        if (
            $candidate !== false &&
            $sourceRoot !== false &&
            is_file($candidate) &&
            is_readable($candidate) &&
            str_starts_with(
                strtolower($candidate),
                strtolower(rtrim($sourceRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
            )
        ) {
            $sourcePath = $candidate;
            break;
        }
    }

    if ($sourcePath === null) {
        return null;
    }

    $extension = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION));
    $extensionSuffix = preg_match('/^[a-z0-9]{1,10}$/', $extension) ? '.' . $extension : '';
    $archiveRelativePath = 'students_documents/_archive/' . $archiveKey . $extensionSuffix;
    $archiveDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'students_documents' . DIRECTORY_SEPARATOR . '_archive';
    if (!is_dir($archiveDirectory) && !mkdir($archiveDirectory, 0755, true) && !is_dir($archiveDirectory)) {
        throw new RuntimeException('Unable to create the archived document storage directory.');
    }

    $archivePath = $archiveDirectory . DIRECTORY_SEPARATOR . $archiveKey . $extensionSuffix;
    if (!copy($sourcePath, $archivePath)) {
        throw new RuntimeException('Unable to preserve the disapproved document file.');
    }

    return $archiveRelativePath;
}

function archiveDisapprovedDocumentVersion(
    $archiveCollection,
    array $student,
    string $studentId,
    string $title,
    string $filePath,
    $uploadedAt,
    string $sourceRecordId,
    string $requirementId,
    string $reviewedBy,
    $archivedAt,
    $session = null
): void {
    $filePath = trim(str_replace('\\', '/', $filePath));
    if ($filePath === '') {
        return;
    }

    if ($uploadedAt instanceof MongoDB\BSON\UTCDateTime) {
        $uploadedAtKey = $uploadedAt->toDateTime()->format('U.u');
    } elseif ($uploadedAt instanceof DateTimeInterface) {
        $uploadedAtKey = $uploadedAt->format('U.u');
    } else {
        $uploadedAtKey = trim((string)$uploadedAt);
    }

    $sourceRecordId = $sourceRecordId !== '' ? $sourceRecordId : $filePath;
    $archiveKey = hash('sha256', implode("\0", [
        (string)($student['_id'] ?? $studentId),
        $sourceRecordId,
        $requirementId,
        $filePath,
        $uploadedAtKey
    ]));
    $archiveFilePath = copyDocumentToArchive($filePath, $archiveKey);
    $archive = [
        'archive_key' => $archiveKey,
        'student_id' => $studentId,
        'student_mongo_id' => $student['_id'] ?? null,
        'requirement_id' => $requirementId,
        'requirement_name' => $title,
        'file_path' => $filePath,
        'original_file_name' => basename($filePath),
        'source_record_id' => $sourceRecordId,
        'approval_status' => 'disapproved',
        'uploaded_at' => $uploadedAt,
        'archived_at' => $archivedAt,
        'reviewed_by' => $reviewedBy
    ];

    if ($archiveFilePath !== null) {
        $archive['archive_file_path'] = $archiveFilePath;
    }

    $options = ['upsert' => true];
    if ($session !== null) {
        $options['session'] = $session;
    }

    $insertArchive = $archive;
    unset($insertArchive['archive_file_path']);
    $update = ['$setOnInsert' => $insertArchive];
    if ($archiveFilePath !== null) {
        $update['$set'] = ['archive_file_path' => $archiveFilePath];
    }

    $archiveCollection->updateOne(
        ['archive_key' => $archiveKey],
        $update,
        $options
    );
}
