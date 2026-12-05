<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db_connect.php';

$departmentAliases = [
    'COA' => ['COA'],
    'COE' => ['COE', 'CCSE'],
    'CCST' => ['CCST'],
    'CAS' => ['CAS'],
    'CTED' => ['CTED'],
    'CTHM' => ['CTHM', 'HM'],
    'CBAM' => ['CBAM', 'BA']
];
$fixedPrograms = [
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
$validSections = array_map(
    static fn(string $letter): string => '4' . $letter,
    range('A', 'G')
);

$sessionStudentId = (string)($_SESSION['student_id'] ?? '');
if ($sessionStudentId === '') {
    header('Location: main_login.php');
    exit();
}

$students = getStudentsCollection();
$studentObjectId = null;
if (preg_match('/^[a-f0-9]{24}$/i', $sessionStudentId)) {
    $studentObjectId = new MongoDB\BSON\ObjectId($sessionStudentId);
    $student = $students->findOne(['_id' => $studentObjectId]);
} else {
    $student = $students->findOne([
        '$or' => [
            ['student_number' => $sessionStudentId],
            ['student_id' => $sessionStudentId],
            ['studentId' => $sessionStudentId],
            ['studentID' => $sessionStudentId]
        ]
    ]);
    $studentObjectId = $student['_id'] ?? null;
}
if (!$student) {
    session_unset();
    session_destroy();
    header('Location: main_login.php');
    exit();
}

if (!isset($student['profile_completed']) || $student['profile_completed'] !== false) {
    $studentNumber = trim((string)($student['student_number'] ?? ''));
    if ($studentNumber !== '') {
        $_SESSION['student_id'] = $studentNumber;
    }
    header('Location: students/Homepage.php');
    exit();
}

$programBelongsToDepartment = static function (
    string $department,
    string $program
) use ($departmentAliases, $fixedPrograms, $students, $conn): bool {
    if (!isset($departmentAliases[$department])) {
        return false;
    }

    $normalize = static function (string $value): string {
        return strtolower(trim((string)preg_replace('/\s+/', ' ', $value)));
    };
    $wantedProgram = $normalize($program);
    if (isset($fixedPrograms[$department])) {
        foreach ($fixedPrograms[$department] as $allowedProgram) {
            if ($normalize($allowedProgram) === $wantedProgram) {
                return true;
            }
        }
        return false;
    }

    foreach (['program', 'academic_program', 'course'] as $field) {
        foreach ($students->distinct($field, [
            $field => ['$type' => 'string'],
            'department' => ['$in' => $departmentAliases[$department]]
        ]) as $availableProgram) {
            if ($normalize((string)$availableProgram) === $wantedProgram) {
                return true;
            }
        }
    }

    $programCatalog = $conn->selectCollection('programs');
    $catalogFilter = [
        '$or' => [
            ['department' => ['$in' => $departmentAliases[$department]]],
            ['department' => ['$exists' => false]],
            ['department' => '']
        ]
    ];
    foreach ($programCatalog->find(
        $catalogFilter,
        ['projection' => ['name' => 1, 'program_name' => 1]]
    ) as $record) {
        $availableProgram = trim((string)($record['name'] ?? $record['program_name'] ?? ''));
        if ($availableProgram !== '' && $normalize($availableProgram) === $wantedProgram) {
            return true;
        }
    }

    return false;
};

if (empty($_SESSION['profile_completion_csrf'])) {
    $_SESSION['profile_completion_csrf'] = bin2hex(random_bytes(32));
}

$form = [
    'first_name' => '',
    'last_name' => '',
    'student_number' => '',
    'contact_number' => '',
    'department' => '',
    'program' => '',
    'section' => ''
];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($form as $field => $default) {
        $form[$field] = is_string($_POST[$field] ?? null)
            ? trim($_POST[$field])
            : $default;
    }

    $submittedToken = is_string($_POST['csrf_token'] ?? null)
        ? $_POST['csrf_token']
        : '';
    if (!hash_equals($_SESSION['profile_completion_csrf'], $submittedToken)) {
        $error = 'Your session expired. Refresh the page and try again.';
    } elseif (
        $form['first_name'] === '' ||
        $form['last_name'] === '' ||
        $form['student_number'] === '' ||
        $form['contact_number'] === '' ||
        $form['department'] === '' ||
        $form['program'] === '' ||
        $form['section'] === ''
    ) {
        $error = 'Complete all student profile fields to continue.';
    } elseif (
        strlen($form['first_name']) > 100 ||
        strlen($form['last_name']) > 100 ||
        strlen($form['student_number']) > 8 ||
        strlen($form['contact_number']) > 11 ||
        strlen($form['department']) > 100 ||
        strlen($form['program']) > 150 ||
        strlen($form['section']) > 100
    ) {
        $error = 'One or more fields exceed the allowed length.';
    } elseif (preg_match('/^[0-9]{2}-[0-9]{5}$/', $form['student_number']) !== 1) {
        $error = 'Student number must follow the format 00-00000.';
    } elseif (preg_match('/^[0-9]{11}$/', $form['contact_number']) !== 1) {
        $error = 'Contact number must contain exactly 11 digits.';
    } elseif (!isset($departmentAliases[$form['department']])) {
        $error = 'Select a valid department.';
    } elseif (!in_array($form['section'], $validSections, true)) {
        $error = 'Select a valid section from 4A to 4G.';
    } else {
        try {
            if (!$programBelongsToDepartment($form['department'], $form['program'])) {
                throw new DomainException('Select a program offered by the chosen department.');
            }

            $studentNumberConditions = [];
            foreach (['student_number', 'student_id', 'studentId', 'studentID'] as $field) {
                $studentNumberConditions[] = [$field => $form['student_number']];
            }
            $studentNumberOwner = $students->findOne(
                ['$or' => $studentNumberConditions],
                ['projection' => ['_id' => 1]]
            );
            if (
                $studentNumberOwner &&
                $studentObjectId &&
                (string)$studentNumberOwner['_id'] !== (string)$studentObjectId
            ) {
                throw new DomainException('That student number is already registered.');
            }

            $updateResult = $students->updateOne(
                ['_id' => $studentObjectId, 'profile_completed' => false],
                [
                    '$set' => array_merge($form, [
                        'profile_completed' => true,
                        'profile_updated_at' => new MongoDB\BSON\UTCDateTime()
                    ])
                ]
            );
            if ($updateResult->getMatchedCount() !== 1) {
                throw new RuntimeException('Student profile could not be updated.');
            }

            $_SESSION['student_id'] = $form['student_number'];
            unset($_SESSION['profile_completion_csrf']);
            header('Location: students/Homepage.php');
            exit();
        } catch (DomainException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log('Student profile completion failed: ' . $e->getMessage());
            $error = 'Unable to save your profile right now. Please try again.';
        }
    }
}

$emailAddress = (string)($student['email_address'] ?? $student['email'] ?? '');
$escape = static function (string $value): string {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Complete Student Profile | OJTRACK</title>
    <style>
        * { box-sizing: border-box; }
        body {
            min-height: 100vh;
            margin: 0;
            padding: 28px 16px;
            display: grid;
            place-items: center;
            position: relative;
            overflow-x: hidden;
            background: #f7fbf7;
            color: #253525;
            font-family: Inter, "Segoe UI", Arial, sans-serif;
        }
        body::before,
        body::after {
            content: "";
            position: fixed;
            z-index: 0;
            width: 360px;
            height: 360px;
            border-radius: 50%;
            filter: blur(2px);
            pointer-events: none;
            animation: floatGlow 9s ease-in-out infinite alternate;
        }
        body::before {
            top: -150px;
            left: -120px;
            background: radial-gradient(circle, rgba(31, 122, 31, .18), transparent 70%);
        }
        body::after {
            right: -120px;
            bottom: -160px;
            background: radial-gradient(circle, rgba(20, 82, 20, .14), transparent 70%);
            animation-delay: -4s;
        }
        .card {
            position: relative;
            z-index: 1;
            width: min(100%, 620px);
            padding: clamp(24px, 5vw, 42px);
            border: 1px solid rgba(20, 82, 20, .10);
            border-radius: 24px;
            background: rgba(255, 255, 255, .94);
            box-shadow: 0 20px 50px rgba(20, 82, 20, .10);
            animation: arrive .45s ease-out both;
            transition: transform .25s ease, box-shadow .25s ease;
        }
        .card:hover { transform: translateY(-3px); box-shadow: 0 26px 58px rgba(20, 82, 20, .14); }
        h1 { margin: 0 0 10px; color: #145214; font-size: clamp(25px, 5vw, 32px); }
        .intro { margin: 0 0 24px; color: #6d7c6d; line-height: 1.55; }
        .email {
            margin-bottom: 20px;
            padding: 13px 15px;
            border-radius: 10px;
            background: #eaf7ea;
            color: #145214;
            overflow-wrap: anywhere;
        }
        .grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        label { display: block; margin-bottom: 7px; color: #253525; font-size: 14px; font-weight: 700; }
        input, select {
            width: 100%;
            min-height: 46px;
            padding: 11px 12px;
            border: 1px solid rgba(20, 82, 20, .2);
            border-radius: 9px;
            background: #fff;
            color: #253525;
            font: inherit;
            transition: border-color .2s, box-shadow .2s, background .2s;
        }
        input:focus, select:focus { outline: none; border-color: #1f7a1f; box-shadow: 0 0 0 3px rgba(31, 122, 31, .14); }
        input[aria-invalid="true"], select[aria-invalid="true"] { border-color: #c43b32; box-shadow: 0 0 0 3px rgba(196, 59, 50, .12); }
        select:disabled { background: #f2f6f2; color: #879287; cursor: wait; }
        .field-status { min-height: 16px; margin: 6px 0 0; color: #6d7c6d; font-size: 12px; }
        .field-status.error { color: #a3261e; }
        .field-status.success { color: #145214; }
        .wide { grid-column: 1 / -1; }
        .form-error {
            margin: 0 0 18px;
            padding: 12px 14px;
            border-radius: 9px;
            background: #fff0ef;
            color: #a3261e;
            animation: arrive .2s ease-out both;
        }
        button {
            width: 100%;
            min-height: 48px;
            margin-top: 22px;
            border: 0;
            border-radius: 10px;
            background: #145214;
            color: #fff;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 8px 18px rgba(20, 82, 20, .18);
            transition: background .2s, transform .2s, box-shadow .2s;
        }
        button:hover { transform: translateY(-2px); background: #1f7a1f; box-shadow: 0 12px 24px rgba(20, 82, 20, .22); }
        button:active { transform: translateY(0); }
        button:focus-visible { outline: 3px solid #9bd49b; outline-offset: 3px; }
        @keyframes arrive { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
        @keyframes floatGlow { from { transform: translate3d(0, 0, 0) scale(.96); } to { transform: translate3d(24px, -18px, 0) scale(1.06); } }
        @media (max-width: 520px) { .grid { grid-template-columns: 1fr; } .wide { grid-column: auto; } }
        @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation-duration: .01ms !important; transition-duration: .01ms !important; } }
    </style>
</head>
<body>
    <main class="card">
        <h1>Complete your student profile</h1>
        <p class="intro">Your account is ready. Add your student details before continuing to OJTRACK.</p>
        <div class="email"><strong>Registered email:</strong> <?= $escape($emailAddress) ?></div>

        <?php if ($error !== ''): ?>
            <p class="form-error" role="alert"><?= $escape($error) ?></p>
        <?php endif; ?>

        <form method="post" autocomplete="on">
            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['profile_completion_csrf']) ?>">
            <div class="grid">
                <div>
                    <label for="first_name">First name</label>
                    <input id="first_name" name="first_name" maxlength="100" autocomplete="given-name" required value="<?= $escape($form['first_name']) ?>">
                </div>
                <div>
                    <label for="last_name">Last name</label>
                    <input id="last_name" name="last_name" maxlength="100" autocomplete="family-name" required value="<?= $escape($form['last_name']) ?>">
                </div>
                <div>
                    <label for="student_number">Student number</label>
                    <input id="student_number" name="student_number" type="text" inputmode="numeric" pattern="[0-9]{2}-[0-9]{5}" minlength="8" maxlength="8" autocomplete="off" required value="<?= $escape($form['student_number']) ?>">
                </div>
                <div>
                    <label for="contact_number">Contact number</label>
                    <input id="contact_number" name="contact_number" type="tel" inputmode="numeric" pattern="[0-9]{11}" minlength="11" maxlength="11" autocomplete="tel" required value="<?= $escape($form['contact_number']) ?>">
                </div>
                <div>
                    <label for="department">Department</label>
                    <select id="department" name="department" required>
                        <option value="">Select department</option>
                        <?php foreach (array_keys($departmentAliases) as $departmentOption): ?>
                            <option value="<?= $escape($departmentOption) ?>" <?= $form['department'] === $departmentOption ? 'selected' : '' ?>><?= $escape($departmentOption) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="program">Program</label>
                    <select id="program" name="program" data-selected-program="<?= $escape($form['program']) ?>" required disabled>
                        <option value="">Select a department first</option>
                    </select>
                    <p class="field-status" id="programStatus" aria-live="polite"></p>
                </div>
                <div>
                    <label for="section">Section</label>
                    <select id="section" name="section" required>
                        <option value="">Select section</option>
                        <?php foreach ($validSections as $sectionOption): ?>
                            <option value="<?= $escape($sectionOption) ?>" <?= $form['section'] === $sectionOption ? 'selected' : '' ?>><?= $escape($sectionOption) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <button type="submit">Save profile and continue</button>
        </form>
    </main>
    <script>
        const contactNumberInput = document.getElementById('contact_number');
        const studentNumberInput = document.getElementById('student_number');
        const departmentSelect = document.getElementById('department');
        const programSelect = document.getElementById('program');
        const programStatus = document.getElementById('programStatus');
        const profileForm = document.querySelector('form');
        let programRequestId = 0;

        function validateContactNumber() {
            const digits = contactNumberInput.value.replace(/\D/g, '').slice(0, 11);
            if (contactNumberInput.value !== digits) contactNumberInput.value = digits;

            const valid = /^[0-9]{11}$/.test(digits);
            contactNumberInput.setCustomValidity(valid ? '' : 'Contact number must contain exactly 11 digits.');
            contactNumberInput.setAttribute('aria-invalid', String(digits.length > 0 && !valid));
            return valid;
        }

        function formatStudentNumber() {
            const digits = studentNumberInput.value.replace(/\D/g, '').slice(0, 7);
            const formatted = digits.length > 2
                ? digits.slice(0, 2) + '-' + digits.slice(2)
                : digits;
            if (studentNumberInput.value !== formatted) studentNumberInput.value = formatted;

            const valid = /^[0-9]{2}-[0-9]{5}$/.test(formatted);
            studentNumberInput.setCustomValidity(
                formatted === '' || valid ? '' : 'Student number must follow the format 00-00000.'
            );
            studentNumberInput.setAttribute('aria-invalid', String(formatted !== '' && !valid));
        }

        async function loadPrograms(department, selectedProgram = '') {
            const requestId = ++programRequestId;
            programSelect.disabled = true;
            programSelect.replaceChildren(new Option('Loading programs...', ''));
            programStatus.textContent = department ? 'Loading programs…' : '';
            programStatus.classList.remove('error', 'success');

            if (!department) {
                programSelect.replaceChildren(new Option('Select a department first', ''));
                return;
            }

            try {
                const response = await fetch(
                    'registration_options.php?level=programs&department=' + encodeURIComponent(department),
                    {headers: {Accept: 'application/json'}, cache: 'no-store'}
                );
                if (!response.ok) throw new Error('Program options request failed.');
                const result = await response.json();
                if (!result.success || !Array.isArray(result.options)) {
                    throw new Error('Program options could not be loaded.');
                }
                if (requestId !== programRequestId) return;

                programSelect.replaceChildren(new Option('Select program', ''));
                result.options.forEach(function (program) {
                    programSelect.add(new Option(program, program, false, program === selectedProgram));
                });
                programSelect.disabled = result.options.length === 0;
                programStatus.textContent = result.options.length
                    ? (selectedProgram && !result.options.includes(selectedProgram)
                        ? 'The saved program is no longer available. Choose another program.'
                        : '')
                    : 'No programs are currently available for this department.';
                programStatus.classList.toggle('error', result.options.length === 0);
            } catch (error) {
                if (requestId !== programRequestId) return;
                programSelect.replaceChildren(new Option('Programs unavailable', ''));
                programStatus.textContent = 'Could not load programs. Change the department to try again.';
                programStatus.classList.add('error');
            }
        }

        contactNumberInput.addEventListener('input', validateContactNumber);
        studentNumberInput.addEventListener('input', formatStudentNumber);
        departmentSelect.addEventListener('change', function () {
            departmentSelect.setAttribute('aria-invalid', 'false');
            loadPrograms(departmentSelect.value);
        });
        profileForm.addEventListener('submit', function (event) {
            const contactIsValid = validateContactNumber();
            const departmentIsValid = departmentSelect.value !== '';
            const programIsValid = !programSelect.disabled && programSelect.value !== '';
            const sectionIsValid = document.getElementById('section').value !== '';

            departmentSelect.setAttribute('aria-invalid', String(!departmentIsValid));
            programSelect.setAttribute('aria-invalid', String(!programIsValid));
            document.getElementById('section').setAttribute('aria-invalid', String(!sectionIsValid));

            if (!contactIsValid || !departmentIsValid || !programIsValid || !sectionIsValid) {
                event.preventDefault();
                if (!contactIsValid) contactNumberInput.focus();
                else if (!departmentIsValid) departmentSelect.focus();
                else if (!programIsValid) departmentSelect.focus();
                else document.getElementById('section').focus();
                profileForm.reportValidity();
            }
        });

        validateContactNumber();
        formatStudentNumber();
        loadPrograms(departmentSelect.value, programSelect.dataset.selectedProgram || '');
    </script>
</body>
</html>
