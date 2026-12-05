<?php

function registrationDepartmentAliases(): array
{
    return [
        'COA' => ['COA'],
        'COE' => ['COE', 'CCSE'],
        'CCSE' => ['COE', 'CCSE'],
        'CCST' => ['CCST'],
        'CAS' => ['CAS'],
        'CTED' => ['CTED'],
        'CTHM' => ['CTHM', 'HM'],
        'HM' => ['CTHM', 'HM'],
        'CBAM' => ['CBAM', 'BA'],
        'BA' => ['CBAM', 'BA']
    ];
}

function registrationFixedPrograms(): array
{
    return [
        'COE' => ['Computer Engineering', 'Industrial Engineering'],
        'CCST' => [
            'Bachelor of Science in Information Technology',
            'Bachelor of Science in Information System'
        ],
        'CAS' => [
            'Bachelor of Arts in Economics',
            'Bachelor of Arts in Communication',
            'Bachelor of Arts in Political Science',
            'Bachelor of Science in Psychology'
        ],
        'CTED' => [
            'Bachelor of Secondary Education',
            'Bachelor in Special Needs Education',
            'Bachelor in Technical Vocational Teacher Education',
            'Bachelor in Elementary Education'
        ],
        'CBAM' => [
            'Bachelor of Science in Business Administration',
            'Bachelor of Science in Office Administration',
            'Bachelor of Science in Entrepreneurship',
            'Bachelor of Science in Public Administration'
        ]
    ];
}

function registrationProgramOptions($students, $programCatalog, string $department): array
{
    $department = strtoupper(trim($department));
    $departmentAliases = registrationDepartmentAliases();
    if (!isset($departmentAliases[$department])) {
        return [];
    }

    $canonicalDepartments = [
        'CCSE' => 'COE',
        'HM' => 'CTHM',
        'BA' => 'CBAM'
    ];
    $canonicalDepartment = $canonicalDepartments[$department] ?? $department;
    $options = [];
    $fixedPrograms = registrationFixedPrograms();
    if (isset($fixedPrograms[$canonicalDepartment])) {
        foreach ($fixedPrograms[$canonicalDepartment] as $name) {
            $options[registrationProgramOptionKey($name)] = $name;
        }
    } else {
        $departmentValues = $departmentAliases[$department];
        foreach (['program', 'academic_program', 'course'] as $field) {
            foreach ($students->distinct($field, [
                $field => ['$type' => 'string'],
                'department' => ['$in' => $departmentValues]
            ]) as $value) {
                $name = trim((string)$value);
                if ($name !== '') {
                    $options[registrationProgramOptionKey($name)] = $name;
                }
            }
        }

        $catalogFilter = [
            '$or' => [
                ['department' => ['$in' => $departmentValues]],
                ['department' => ['$exists' => false]],
                ['department' => '']
            ]
        ];
        foreach ($programCatalog->find(
            $catalogFilter,
            ['projection' => ['name' => 1, 'program_name' => 1]]
        ) as $record) {
            $name = trim((string)($record['name'] ?? $record['program_name'] ?? ''));
            if ($name !== '') {
                $options[registrationProgramOptionKey($name)] = $name;
            }
        }
    }

    $options = array_values($options);
    natcasesort($options);
    return array_values($options);
}

function registrationProgramOptionKey(string $value): string
{
    $normalized = preg_replace('/\s+/', ' ', trim($value));
    return strtolower($normalized === null ? trim($value) : $normalized);
}
