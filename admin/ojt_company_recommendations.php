<?php

session_start();
require_once __DIR__ . '/../db_connect.php';

if (!isset($_SESSION['superadmin'])) {
    header('Location: ../superadminlogin.php');
    exit();
}

function recommendationEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function recommendationProgramKey(string $value): string
{
    return strtolower(trim((string)preg_replace('/\s+/', ' ', $value)));
}

function recommendationRedirect(string $type, string $message): void
{
    header('Location: ojt_company_recommendations.php?' . http_build_query([
        'message_type' => $type,
        'message' => $message
    ]));
    exit();
}

if (empty($_SESSION['ojt_company_recommendation_csrf'])) {
    $_SESSION['ojt_company_recommendation_csrf'] = bin2hex(random_bytes(32));
}

try {
    $studentsCollection = $conn->selectCollection('students');
    $companiesCollection = $conn->selectCollection('company');
    $recommendationsCollection = $conn->selectCollection('ojt_company_recommendations');

    $programOptions = [];
    foreach ($studentsCollection->find(
        [],
        [
            'projection' => [
                'academic_program' => 1,
                'program' => 1,
                'course' => 1
            ]
        ]
    ) as $student) {
        $programName = '';
        foreach (['academic_program', 'program', 'course'] as $field) {
            $programName = trim((string)($student[$field] ?? ''));
            if ($programName !== '') {
                break;
            }
        }
        $programKey = recommendationProgramKey($programName);
        if ($programKey !== '' && !isset($programOptions[$programKey])) {
            $programOptions[$programKey] = $programName;
        }
    }
    uasort($programOptions, 'strnatcasecmp');

    $companies = iterator_to_array($companiesCollection->find(
        [],
        ['sort' => ['name' => 1, 'company_name' => 1]]
    ), false);
} catch (Throwable $e) {
    error_log('OJT company recommendation data load error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load company recommendation data.');
}

$messageType = (string)($_GET['message_type'] ?? '');
$message = (string)($_GET['message'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['ojt_company_recommendation_csrf'], (string)$_POST['csrf_token'])
    ) {
        http_response_code(403);
        exit('The recommendation request could not be verified. Refresh the page and try again.');
    }

    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'add') {
            $companyName = trim((string)($_POST['company_name'] ?? ''));
            $companyAddress = trim((string)($_POST['company_address'] ?? ''));
            $companyContact = trim((string)($_POST['company_contact'] ?? ''));
            $programKey = recommendationProgramKey((string)($_POST['program_key'] ?? ''));
            if ($companyName === '' || strlen($companyName) > 150) {
                throw new RuntimeException('Enter a company name up to 150 characters.');
            }
            if ($companyAddress === '' || strlen($companyAddress) > 300) {
                throw new RuntimeException('Enter a company address up to 300 characters.');
            }
            if ($companyContact === '' || strlen($companyContact) > 150) {
                throw new RuntimeException('Enter a company contact up to 150 characters.');
            }
            if (!isset($programOptions[$programKey])) {
                throw new RuntimeException('Choose a valid student program.');
            }

            $companyKey = recommendationProgramKey($companyName);
            foreach ($recommendationsCollection->find(
                ['program_key' => $programKey],
                ['projection' => ['company_name' => 1, 'company_key' => 1]]
            ) as $existingRecommendation) {
                $existingCompanyKey = recommendationProgramKey((string)(
                    $existingRecommendation['company_key']
                    ?? $existingRecommendation['company_name']
                    ?? ''
                ));
                if ($existingCompanyKey === $companyKey) {
                    throw new RuntimeException('This company is already recommended for that program.');
                }
            }

            $recommendationsCollection->insertOne([
                'company_name' => $companyName,
                'company_key' => $companyKey,
                'company_address' => $companyAddress,
                'company_contact' => $companyContact,
                'program' => $programOptions[$programKey],
                'program_key' => $programKey,
                'created_at' => new MongoDB\BSON\UTCDateTime()
            ]);
            recommendationRedirect('success', 'Company recommendation added for ' . $programOptions[$programKey] . '.');
        }

        if ($action === 'delete') {
            $recommendationId = trim((string)($_POST['recommendation_id'] ?? ''));
            if (!preg_match('/^[a-fA-F0-9]{24}$/', $recommendationId)) {
                throw new RuntimeException('Choose a valid recommendation to remove.');
            }
            $result = $recommendationsCollection->deleteOne([
                '_id' => new MongoDB\BSON\ObjectId($recommendationId)
            ]);
            if ($result->getDeletedCount() !== 1) {
                throw new RuntimeException('The recommendation was not found or has already been removed.');
            }
            recommendationRedirect('success', 'Company recommendation removed.');
        }

        throw new RuntimeException('Choose a valid recommendation action.');
    } catch (Throwable $e) {
        error_log('OJT company recommendation update error: ' . $e->getMessage());
        recommendationRedirect('error', $e instanceof RuntimeException
            ? $e->getMessage()
            : 'The company recommendation could not be saved.');
    }
}

try {
    $recommendationRows = iterator_to_array($recommendationsCollection->find(
        [],
        ['sort' => ['program' => 1, 'company_name' => 1]]
    ), false);

    $companiesById = [];
    foreach ($companies as $company) {
        if (isset($company['_id'])) {
            $companiesById[(string)$company['_id']] = $company;
        }
    }
} catch (Throwable $e) {
    error_log('OJT company recommendation list error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load company recommendations.');
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OJT Company Recommendations | OJTRACK</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; color: #173117; background: #f3f8f3; font-family: Inter, system-ui, -apple-system, "Segoe UI", Arial, sans-serif; }
        .main { width: calc(100% - 260px); min-height: 100vh; margin-left: 260px; padding: 28px; }
        .intro { display: flex; align-items: center; gap: 15px; margin-bottom: 20px; padding: 20px 22px; border: 1px solid #d5e8d5; border-radius: 16px; background: linear-gradient(120deg,#fff,#f1faf1); box-shadow: 0 8px 24px rgba(20,82,20,.06); transition: transform .2s ease, box-shadow .2s ease; }
        .intro:hover { transform: translateY(-2px); box-shadow: 0 12px 28px rgba(20,82,20,.1); }
        .intro-icon { display: grid; flex: 0 0 48px; width: 48px; height: 48px; place-items: center; border-radius: 14px; color: #fff; background: linear-gradient(135deg,#145214,#2d922d); font-size: 19px; }
        h1 { margin: 0; color: #145214; font-size: 24px; }
        .intro p { margin: 6px 0 0; color: #64748b; font-size: 13px; line-height: 1.5; }
        .notice { margin-bottom: 16px; padding: 12px 15px; border: 1px solid; border-radius: 10px; font-size: 13px; font-weight: 700; }
        .notice.success { border-color: #bbf7d0; color: #166534; background: #f0fdf4; }
        .notice.error { border-color: #fecaca; color: #991b1b; background: #fef2f2; }
        .panel { margin-bottom: 18px; overflow: hidden; border: 1px solid #e1ebe1; border-radius: 15px; background: #fff; box-shadow: 0 8px 24px rgba(20,82,20,.06); }
        .panel-heading { display: flex; align-items: center; gap: 9px; margin: 0; padding: 17px 19px; border-bottom: 1px solid #e8f0e8; color: #145214; font-size: 15px; }
        .form-grid { display: grid; grid-template-columns: minmax(0,1.2fr) minmax(0,1.4fr) minmax(0,1fr) minmax(0,1fr) auto; align-items: end; gap: 13px; padding: 18px; }
        .field { display: grid; gap: 7px; }
        .field label { color: #334b33; font-size: 12px; font-weight: 800; }
        .field input, .field select, .search-input { width: 100%; min-height: 42px; padding: 9px 12px; border: 1px solid #d5e4d5; border-radius: 9px; color: #173117; background: #fbfdfb; font: inherit; font-size: 13px; outline: none; transition: border-color .2s ease, box-shadow .2s ease, background .2s ease; }
        .field input:focus, .field select:focus, .search-input:focus { border-color: #1f7a1f; background: #fff; box-shadow: 0 0 0 3px rgba(31,122,31,.12); }
        .primary-button, .delete-button { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 42px; padding: 10px 15px; border: 1px solid #145214; border-radius: 9px; color: #fff; background: linear-gradient(135deg,#145214,#258225); font: inherit; font-size: 12px; font-weight: 800; cursor: pointer; transition: transform .2s ease, box-shadow .2s ease, filter .2s ease; }
        .primary-button:hover, .delete-button:hover { filter: brightness(1.08); box-shadow: 0 5px 12px rgba(20,82,20,.16); transform: translateY(-1px); }
        .helper { padding: 0 18px 17px; color: #64748b; font-size: 12px; }
        .table-tools { display: flex; justify-content: flex-end; padding: 14px 16px; border-bottom: 1px solid #e8f0e8; }
        .search-input { width: min(100%, 350px); }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; min-width: 900px; border-collapse: collapse; }
        th { padding: 13px 16px; color: #fff; background: linear-gradient(135deg,#145214,#1f7a1f); font-size: 11px; text-align: left; text-transform: uppercase; letter-spacing: .04em; }
        td { padding: 14px 16px; border-bottom: 1px solid #e8f0e8; vertical-align: middle; font-size: 13px; }
        tbody tr { transition: background .18s ease; }
        tbody tr:hover { background: #f1faf1; }
        .program-badge { display: inline-flex; padding: 6px 9px; border: 1px solid #cfe2cf; border-radius: 999px; color: #145214; background: #f0f8f0; font-size: 11px; font-weight: 800; }
        .company-name { color: #183c18; font-weight: 800; }
        .detail-cell { max-width: 280px; color: #475569; font-size: 12px; line-height: 1.5; overflow-wrap: anywhere; }
        .delete-button { min-height: 34px; padding: 7px 10px; border-color: #fecaca; color: #991b1b; background: #fff7f7; }
        .delete-button:hover { border-color: #b91c1c; color: #fff; background: #b91c1c; box-shadow: 0 4px 10px rgba(185,28,28,.14); }
        .empty { padding: 28px !important; color: #64748b; text-align: center; }
        @media (max-width: 850px) { .main { width: 100%; margin-left: 0; padding: 18px; } }
        @media (max-width: 1100px) { .form-grid { grid-template-columns: repeat(2,minmax(0,1fr)); } .form-grid .primary-button { width: 100%; } }
        @media (max-width: 650px) { .form-grid { grid-template-columns: 1fr; } .primary-button { width: 100%; } .table-tools { justify-content: stretch; } .search-input { width: 100%; } .intro { align-items: flex-start; padding: 16px; } h1 { font-size: 20px; } }
        @media (prefers-reduced-motion: reduce) { *, *::before, *::after { transition-duration: .01ms !important; animation-duration: .01ms !important; } }
    </style>
</head>
<body>
<?php include __DIR__ . '/../superadmin_sidebar.php'; ?>
<main class="main">
    <header class="intro">
        <span class="intro-icon" aria-hidden="true"><i class="fa-solid fa-building-circle-check"></i></span>
        <div>
            <h1>OJT Company Recommendation</h1>
            <p>Enter company details and match each recommendation to a student program. Recommendations appear on matching students' homepages.</p>
        </div>
    </header>

    <?php if ($message !== ''): ?>
        <div class="notice <?= $messageType === 'success' ? 'success' : 'error' ?>" role="status"><?= recommendationEscape($message) ?></div>
    <?php endif; ?>

    <section class="panel" aria-labelledby="addRecommendationTitle">
        <h2 class="panel-heading" id="addRecommendationTitle"><i class="fa-solid fa-plus-circle" aria-hidden="true"></i> Add a recommendation</h2>
        <?php if ($programOptions === []): ?>
            <p class="helper">
                No student programs are available yet; program options come from student profiles.
            </p>
        <?php else: ?>
            <form method="post" class="form-grid">
                <input type="hidden" name="csrf_token" value="<?= recommendationEscape($_SESSION['ojt_company_recommendation_csrf']) ?>">
                <input type="hidden" name="action" value="add">
                <div class="field">
                    <label for="companyName">OJT Company</label>
                    <input id="companyName" name="company_name" type="text" maxlength="150" autocomplete="organization" placeholder="Type company name" required>
                </div>
                <div class="field">
                    <label for="companyAddress">Address</label>
                    <input id="companyAddress" name="company_address" type="text" maxlength="300" autocomplete="street-address" placeholder="Company address" required>
                </div>
                <div class="field">
                    <label for="companyContact">Contact</label>
                    <input id="companyContact" name="company_contact" type="text" maxlength="150" autocomplete="tel" placeholder="Phone, email, or contact person" required>
                </div>
                <div class="field">
                    <label for="programKey">Student Program</label>
                    <select id="programKey" name="program_key" required>
                        <option value="">Choose a program</option>
                        <?php foreach ($programOptions as $programKey => $programName): ?>
                            <option value="<?= recommendationEscape($programKey) ?>"><?= recommendationEscape($programName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button class="primary-button" type="submit"><i class="fa-solid fa-link" aria-hidden="true"></i> Recommend</button>
            </form>
        <?php endif; ?>
    </section>

    <section class="panel" aria-label="Company recommendations">
        <h2 class="panel-heading"><i class="fa-solid fa-list-check" aria-hidden="true"></i> Recommendations</h2>
        <div class="table-tools">
            <input id="recommendationSearch" class="search-input" type="search" placeholder="Search program or company..." aria-label="Search company recommendations">
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Program</th>
                        <th scope="col">OJT Company</th>
                        <th scope="col">Address</th>
                        <th scope="col">Contact</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody id="recommendationRows">
                    <?php foreach ($recommendationRows as $recommendation): ?>
                        <?php
                        $recommendationId = isset($recommendation['_id']) ? (string)$recommendation['_id'] : '';
                        $companyId = (string)($recommendation['company_id'] ?? '');
                        $company = $companiesById[$companyId] ?? [];
                        $companyName = trim((string)($company['name'] ?? $company['company_name'] ?? $recommendation['company_name'] ?? 'Company unavailable'));
                        $companyAddress = trim((string)(
                            $recommendation['company_address']
                            ?? $company['address']
                            ?? $company['company_address']
                            ?? $company['location']
                            ?? $company['full_address']
                            ?? ''
                        ));
                        $companyContact = trim((string)(
                            $recommendation['company_contact']
                            ?? $company['contact']
                            ?? $company['contact_number']
                            ?? $company['phone']
                            ?? $company['email']
                            ?? $company['contact_person']
                            ?? ''
                        ));
                        $programName = trim((string)($recommendation['program'] ?? ''));
                        ?>
                        <tr class="recommendation-row" data-search="<?= recommendationEscape(strtolower($programName . ' ' . $companyName . ' ' . $companyAddress . ' ' . $companyContact)) ?>">
                            <td><span class="program-badge"><?= recommendationEscape($programName) ?></span></td>
                            <td><span class="company-name"><?= recommendationEscape($companyName) ?></span></td>
                            <td class="detail-cell"><?= recommendationEscape($companyAddress !== '' ? $companyAddress : 'Not provided') ?></td>
                            <td class="detail-cell"><?= recommendationEscape($companyContact !== '' ? $companyContact : 'Not provided') ?></td>
                            <td>
                                <?php if ($recommendationId !== ''): ?>
                                    <form method="post" onsubmit="return confirm('Remove this company recommendation?');">
                                        <input type="hidden" name="csrf_token" value="<?= recommendationEscape($_SESSION['ojt_company_recommendation_csrf']) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="recommendation_id" value="<?= recommendationEscape($recommendationId) ?>">
                                        <button class="delete-button" type="submit"><i class="fa-solid fa-trash" aria-hidden="true"></i> Remove</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <tr id="recommendationNoResults" hidden><td class="empty" colspan="5">No matching recommendations.</td></tr>
                    <?php if ($recommendationRows === []): ?>
                        <tr><td class="empty" colspan="5">No company recommendations have been added yet.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const search = document.getElementById('recommendationSearch');
    const rows = [...document.querySelectorAll('.recommendation-row')];
    const noResults = document.getElementById('recommendationNoResults');

    search.addEventListener('input', function () {
        const query = search.value.trim().toLowerCase();
        let visibleCount = 0;
        rows.forEach(function (row) {
            const matches = (row.dataset.search || '').includes(query);
            row.hidden = !matches;
            if (matches) visibleCount++;
        });
        noResults.hidden = visibleCount > 0 || rows.length === 0;
    });
});
</script>
</body>
</html>
