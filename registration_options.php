<?php
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/registration_program_options.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function sendRegistrationOptions(bool $success, array $options = [], int $status = 200): never
{
    http_response_code($status);
    echo json_encode(
        ['success' => $success, 'options' => $options],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function normalizeOptionValue($value): string
{
    return strtolower(trim((string)preg_replace('/\s+/', ' ', (string)$value)));
}

$level = (string)($_GET['level'] ?? '');
$department = strtoupper(trim((string)($_GET['department'] ?? '')));
$program = trim((string)($_GET['program'] ?? ''));
$major = trim((string)($_GET['major'] ?? ''));
$departmentAliases = registrationDepartmentAliases();
$fixedPrograms = registrationFixedPrograms();
$fixedMajors = [
    'Bachelor of Science in Information Technology' => [
        'Web and Game Development',
        'Software Development'
    ],
    'Bachelor of Science in Information System' => [
        'System Network and Security',
        'Business Analytics'
    ],
    'Bachelor of Secondary Education' => [
        'English',
        'Filipino',
        'Science',
        'Math',
        'Social Studies'
    ]
];

if (strlen($program) > 120 || strlen($major) > 120
    || ($department !== '' && !isset($departmentAliases[$department]))) {
    sendRegistrationOptions(false, [], 400);
}

try {
    $students = getStudentsCollection();
    $options = [];

    if ($level === 'programs') {
        if ($department === '') {
            sendRegistrationOptions(true, []);
        }

        $programCatalog = $conn->selectCollection('programs');
        foreach (registrationProgramOptions($students, $programCatalog, $department) as $name) {
            $options[normalizeOptionValue($name)] = $name;
        }
    } elseif (in_array($level, ['majors', 'sections'], true)) {
        if ($department === '' || $program === '') {
            sendRegistrationOptions(true, []);
        }

        if ($level === 'majors'
            && ($department === 'CCST'
                || ($department === 'CTED' && $program === 'Bachelor of Secondary Education'))) {
            foreach ($fixedMajors[$program] ?? [] as $name) {
                $options[normalizeOptionValue($name)] = $name;
            }
        } else {
            if ($level === 'sections') {
                foreach (range('A', 'G') as $letter) {
                    $section = '4' . $letter;
                    $options[normalizeOptionValue($section)] = $section;
                }
            }

            $filters = [
                ['department' => ['$in' => $departmentAliases[$department]]],
                [
                    '$or' => [
                        ['program' => $program],
                        ['academic_program' => $program],
                        ['course' => $program]
                    ]
                ]
            ];

            if ($level === 'sections' && $major !== '') {
                $filters[] = [
                    '$or' => [
                        ['major' => $major],
                        ['specialization' => $major],
                        ['concentration' => $major]
                    ]
                ];
            }

            $query = count($filters) === 1 ? $filters[0] : ['$and' => $filters];
            $cursor = $students->find(
                $query,
                ['projection' => [
                    'major' => 1,
                    'specialization' => 1,
                    'concentration' => 1,
                    'section' => 1
                ]]
            );

            foreach ($cursor as $record) {
                if ($level === 'majors') {
                    $name = trim((string)($record['major'] ?? $record['specialization'] ?? $record['concentration'] ?? ''));
                } else {
                    $name = trim((string)($record['section'] ?? ''));
                }

                if ($name !== '') {
                    $options[normalizeOptionValue($name)] = $name;
                }
            }
        }
    } else {
        sendRegistrationOptions(false, [], 400);
    }

    $options = array_values($options);
    natcasesort($options);
    sendRegistrationOptions(true, array_values($options));
} catch (Throwable $e) {
    error_log('Registration options error: ' . $e->getMessage());
    sendRegistrationOptions(false, [], 500);
}
