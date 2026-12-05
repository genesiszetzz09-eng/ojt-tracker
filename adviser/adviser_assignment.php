<?php
declare(strict_types=1);

function adviserNormalizeAssignmentValue($value): string
{
    $normalized = preg_replace('/\s+/', ' ', trim((string)$value));
    return strtolower($normalized === null ? trim((string)$value) : $normalized);
}

function adviserAssignmentFieldValue($record, array $fields): string
{
    foreach ($fields as $field) {
        if (is_array($record) && isset($record[$field])) {
            if (!is_scalar($record[$field])) {
                continue;
            }
            $value = trim((string)$record[$field]);
            if ($value !== '') {
                return $value;
            }
        } elseif (is_object($record) && isset($record->$field)) {
            if (!is_scalar($record->$field)) {
                continue;
            }
            $value = trim((string)$record->$field);
            if ($value !== '') {
                return $value;
            }
        }
    }

    return '';
}

function adviserFindCurrentAssignmentAccount($connection): ?array
{
    global $advisersCollection;

    $configuredCollection = is_string($advisersCollection ?? null)
        ? $advisersCollection
        : '';
    $collectionNames = array_values(array_unique(array_filter([
        trim((string)($_SESSION['adviser_collection'] ?? '')),
        trim($configuredCollection),
        'advisers',
        'adviser'
    ])));

    $sessionAdviser = $_SESSION['adviser'] ?? '';
    $sessionName = is_array($sessionAdviser)
        ? trim((string)($sessionAdviser['adviser_name'] ?? $sessionAdviser['full_name'] ?? $sessionAdviser['name'] ?? ''))
        : trim((string)$sessionAdviser);
    $sessionUsername = is_array($sessionAdviser)
        ? trim((string)($sessionAdviser['username'] ?? $sessionAdviser['user_name'] ?? ''))
        : '';
    $sessionEmail = is_array($sessionAdviser)
        ? trim((string)($sessionAdviser['email'] ?? $sessionAdviser['email_address'] ?? ''))
        : '';
    $sessionId = trim((string)($_SESSION['adviser_id'] ?? ''));
    if ($sessionId === '' && is_array($sessionAdviser)) {
        $sessionId = trim((string)(
            $sessionAdviser['_id']['$oid']
            ?? $sessionAdviser['_id']
            ?? $sessionAdviser['id']['$oid']
            ?? $sessionAdviser['id']
            ?? ''
        ));
    }

    foreach ($collectionNames as $collectionName) {
        $collection = $connection->selectCollection($collectionName);
        $account = null;

        if (preg_match('/^[a-f0-9]{24}$/i', $sessionId)) {
            $account = $collection->findOne([
                '_id' => new MongoDB\BSON\ObjectId($sessionId)
            ]);
        }

        if ($account === null) {
            $identifiers = array_values(array_unique(array_filter([
                $sessionUsername,
                $sessionEmail,
                $sessionName
            ], static fn(string $value): bool => $value !== '')));

            foreach ($identifiers as $identifier) {
                $identityPattern = new MongoDB\BSON\Regex(
                    '^' . preg_quote($identifier, '/') . '$',
                    'i'
                );
                $account = $collection->findOne([
                    '$or' => [
                        ['username' => $identityPattern],
                        ['user_name' => $identityPattern],
                        ['email' => $identityPattern],
                        ['email_address' => $identityPattern],
                        ['adviser_name' => $identityPattern],
                        ['name' => $identityPattern],
                        ['full_name' => $identityPattern]
                    ]
                ]);
                if ($account !== null) {
                    break;
                }
            }
        }

        if ($account !== null) {
            $accountStatuses = [
                strtolower(trim((string)($account['status'] ?? ''))),
                strtolower(trim((string)($account['account_status'] ?? '')))
            ];
            if (array_intersect($accountStatuses, ['inactive', 'revoked', 'disabled', 'deactivated']) !== []) {
                unset(
                    $_SESSION['adviser'],
                    $_SESSION['adviser_id'],
                    $_SESSION['adviser_collection'],
                    $_SESSION['department'],
                    $_SESSION['adviser_dashboard']
                );
                header('Location: ../main_login.php?account=inactive');
                exit();
            }

            $_SESSION['adviser_collection'] = $collectionName;
            if (isset($account['_id'])) {
                $_SESSION['adviser_id'] = (string)$account['_id'];
            }

            return [
                'document' => (array)$account,
                'collection_name' => $collectionName
            ];
        }
    }

    return null;
}

function adviserAssignmentAccountId(array $adviser): string
{
    $value = $adviser['_id'] ?? '';
    if (is_array($value)) {
        $value = $value['$oid'] ?? '';
    }

    return is_scalar($value) || (is_object($value) && method_exists($value, '__toString'))
        ? trim((string)$value)
        : '';
}

function adviserAssignedProgramSections(array $adviser): array
{
    $pairs = [];
    $legacyProgram = adviserAssignmentFieldValue(
        $adviser,
        ['program', 'academic_program', 'academicProgram', 'program_name', 'course']
    );
    $legacySection = adviserAssignmentFieldValue(
        $adviser,
        ['section', 'section_name', 'adviser_section', 'adviserSection', 'class_section', 'class']
    );

    if ($legacyProgram !== '' && $legacySection !== '') {
        $pairs[] = ['program' => $legacyProgram, 'section' => $legacySection];
    }

    $storedPairs = $adviser['assigned_program_sections'] ?? [];
    if ($storedPairs instanceof Traversable) {
        $storedPairs = iterator_to_array($storedPairs);
    } elseif (is_object($storedPairs)) {
        $storedPairs = json_decode(json_encode($storedPairs), true) ?: [];
    }
    if (!is_array($storedPairs)) {
        return $pairs;
    }

    foreach ($storedPairs as $storedPair) {
        if (is_object($storedPair)) {
            $storedPair = (array)$storedPair;
        }
        if (!is_array($storedPair)) {
            continue;
        }

        $program = adviserAssignmentFieldValue(
            $storedPair,
            ['program', 'academic_program', 'program_name', 'course']
        );
        $section = adviserAssignmentFieldValue(
            $storedPair,
            ['section', 'section_name', 'class_section', 'year_section']
        );
        if ($program !== '' && $section !== '') {
            $pairs[] = ['program' => $program, 'section' => $section];
        }
    }

    $uniquePairs = [];
    $seen = [];
    foreach ($pairs as $pair) {
        $key = adviserNormalizeAssignmentValue($pair['program'])
            . "\0"
            . adviserNormalizeAssignmentValue($pair['section']);
        if (!isset($seen[$key])) {
            $seen[$key] = true;
            $uniquePairs[] = $pair;
        }
    }

    return $uniquePairs;
}

function adviserProgramSectionKey(array $pair): string
{
    return hash(
        'sha256',
        adviserNormalizeAssignmentValue($pair['program'] ?? '')
            . "\0"
            . adviserNormalizeAssignmentValue($pair['section'] ?? '')
    );
}

function adviserStudentProgramSectionQuery(array $pairs): array
{
    if ($pairs === []) {
        return ['_id' => ['$exists' => false]];
    }

    $programFields = ['program', 'academic_program', 'academicProgram', 'course'];
    $sectionFields = ['section', 'section_name', 'class_section', 'year_section'];
    $pairQueries = [];

    foreach ($pairs as $pair) {
        $program = trim((string)($pair['program'] ?? ''));
        $section = trim((string)($pair['section'] ?? ''));
        if ($program === '' || $section === '') {
            continue;
        }

        $programPattern = new MongoDB\BSON\Regex(
            '^' . preg_quote($program, '/') . '$',
            'i'
        );
        $sectionPattern = new MongoDB\BSON\Regex(
            '^' . preg_quote($section, '/') . '$',
            'i'
        );
        $programClauses = [];
        $sectionClauses = [];
        foreach ($programFields as $field) {
            $programClauses[] = [$field => $programPattern];
        }
        foreach ($sectionFields as $field) {
            $sectionClauses[] = [$field => $sectionPattern];
        }

        $pairQueries[] = [
            '$and' => [
                ['$or' => $programClauses],
                ['$or' => $sectionClauses]
            ]
        ];
    }

    return $pairQueries === []
        ? ['_id' => ['$exists' => false]]
        : ['$or' => $pairQueries];
}

function adviserStudentMatchesProgramSection(array $student, array $pairs): bool
{
    $studentProgram = adviserNormalizeAssignmentValue(
        adviserAssignmentFieldValue(
            $student,
            ['program', 'academic_program', 'academicProgram', 'course']
        )
    );
    $studentSection = adviserNormalizeAssignmentValue(
        adviserAssignmentFieldValue(
            $student,
            ['section', 'section_name', 'class_section', 'year_section']
        )
    );

    if ($studentProgram === '' || $studentSection === '') {
        return false;
    }

    foreach ($pairs as $pair) {
        if (
            $studentProgram === adviserNormalizeAssignmentValue($pair['program'] ?? '') &&
            $studentSection === adviserNormalizeAssignmentValue($pair['section'] ?? '')
        ) {
            return true;
        }
    }

    return false;
}
