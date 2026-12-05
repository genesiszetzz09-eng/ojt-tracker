<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/privacy_notice_helpers.php';

if (!isset($_SESSION['superadmin']) && !isset($_SESSION['superadmin_id'])) {
    header('Location: superadminlogin.php');
    exit();
}

if (empty($_SESSION['privacy_notice_csrf'])) {
    $_SESSION['privacy_notice_csrf'] = bin2hex(random_bytes(32));
}

$escape = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
$characterCount = static function (string $value): int {
    $count = preg_match_all('/./us', $value);
    return $count === false ? strlen($value) : $count;
};
$limits = [
    'title' => 200,
    'intro' => 1500,
    'information_collected' => 1200,
    'collection_timing' => 1200,
    'who_access' => 1200,
    'student_choice' => 1200,
    'retention' => 1200,
    'rights' => 2500
];
$labels = [
    'title' => 'Notice title',
    'intro' => 'Introduction',
    'information_collected' => 'Information collected',
    'collection_timing' => 'When it is collected',
    'who_access' => 'Who may access it',
    'student_choice' => 'Student choice',
    'retention' => 'Retention',
    'rights' => 'Privacy rights and contact information'
];
$storageDirectory = __DIR__ . '/uploads/site_content';
$storagePath = $storageDirectory . '/privacy_notice.json';
$requestMethod = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$notice = ojtrackDefaultPrivacyNotice();
$errors = [];
$flash = $_SESSION['privacy_notice_flash'] ?? null;
unset($_SESSION['privacy_notice_flash']);

if ($requestMethod === 'POST') {
    $postedToken = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    foreach ($notice as $field => $defaultValue) {
        $postedValue = $_POST[$field] ?? null;
        $notice[$field] = is_string($postedValue) ? trim($postedValue) : '';
    }

    if (!hash_equals((string)$_SESSION['privacy_notice_csrf'], $postedToken)) {
        $errors[] = 'Your form expired. Refresh the page and try again.';
    } else {
        foreach ($notice as $field => $value) {
            $count = $characterCount($value);
            if ($value === '') {
                $errors[] = $labels[$field] . ' is required.';
            } elseif ($count > $limits[$field]) {
                $errors[] = $labels[$field] . ' must be no longer than ' . $limits[$field] . ' characters.';
            }
        }
    }

    if ($errors === []) {
        if (!is_dir($storageDirectory) && !mkdir($storageDirectory, 0750, true) && !is_dir($storageDirectory)) {
            $errors[] = 'The privacy notice storage folder could not be created. Check the server folder permissions.';
        } else {
            $encodedNotice = json_encode(
                $notice,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if ($encodedNotice === false) {
                $errors[] = 'The privacy notice could not be encoded for saving.';
            } else {
                $bytesWritten = file_put_contents($storagePath, $encodedNotice, LOCK_EX);
                if ($bytesWritten === false || $bytesWritten !== strlen($encodedNotice)) {
                    $errors[] = 'The privacy notice could not be saved. Check that the server can write to the uploads/site_content folder.';
                } else {
                    $_SESSION['privacy_notice_flash'] = [
                        'type' => 'success',
                        'message' => 'The public privacy notice has been updated.'
                    ];
                    header('Location: superadmin_privacy_notice.php');
                    exit();
                }
            }
        }
    }
}

if ($requestMethod !== 'POST') {
    try {
        $notice = ojtrackLoadPrivacyNotice($storagePath);
    } catch (Throwable $e) {
        error_log('Super Admin privacy notice load failed: ' . $e->getMessage());
        $flash = [
            'type' => 'error',
            'message' => 'The saved notice could not be read. The default text is shown; saving will replace the unreadable file.'
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Privacy Notice | OJTRACK Super Admin</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#f3f7f3;color:#193719;font-family:Arial,sans-serif}
        .privacy-admin-main{min-height:100vh;margin-left:260px;padding:28px}
        .privacy-admin-header{margin-bottom:20px;padding:22px 24px;border:1px solid #e1ece1;border-radius:16px;background:#fff;box-shadow:0 10px 24px rgba(20,82,20,.07)}
        .privacy-admin-header h1{margin:0;font-size:25px}
        .privacy-admin-header p{margin:8px 0 0;color:#637263;font-size:14px;line-height:1.55}
        .privacy-admin-panel{padding:22px;border:1px solid #e1ece1;border-radius:16px;background:#fff;box-shadow:0 10px 24px rgba(20,82,20,.06)}
        .privacy-admin-panel h2{margin:0 0 8px;font-size:18px}
        .privacy-admin-help{margin:0 0 18px;color:#697969;font-size:13px;line-height:1.55}
        .privacy-admin-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
        .privacy-field{display:grid;align-content:start;gap:7px}
        .privacy-field.full-width{grid-column:1/-1}
        .privacy-field label{color:#304630;font-size:13px;font-weight:800}
        .privacy-field input,.privacy-field textarea{width:100%;padding:11px 12px;border:1px solid #cad8ca;border-radius:9px;background:#fff;color:#203b20;font:inherit;font-size:14px;line-height:1.5}
        .privacy-field textarea{min-height:90px;resize:vertical}
        .privacy-field textarea[name="rights"]{min-height:120px}
        .privacy-field input:focus,.privacy-field textarea:focus{border-color:#287528;outline:3px solid rgba(40,117,40,.14)}
        .privacy-field small{color:#697969;font-size:11px}
        .privacy-counter{justify-self:end}
        .privacy-errors,.privacy-flash{margin-bottom:16px;padding:12px 15px;border-radius:10px;font-size:13px;line-height:1.55}
        .privacy-errors,.privacy-flash.error{border:1px solid #f1b6b6;color:#8a2020;background:#fff2f2}
        .privacy-flash.success{border:1px solid #b7dfb7;color:#145214;background:#effbef}
        .privacy-errors ul{margin:7px 0 0;padding-left:20px}
        .privacy-admin-actions{display:flex;justify-content:flex-end;grid-column:1/-1;padding-top:4px}
        .privacy-save-button{display:inline-flex;justify-content:center;align-items:center;gap:8px;min-height:44px;padding:11px 17px;border:0;border-radius:9px;color:#fff;background:#1f7a1f;font:inherit;font-weight:800;cursor:pointer;transition:background .18s ease,transform .18s ease,box-shadow .18s ease}
        .privacy-save-button:hover{background:#145214;box-shadow:0 7px 14px rgba(20,82,20,.2);transform:translateY(-1px)}
        @media(max-width:900px){.privacy-admin-main{margin-left:230px;padding:20px}}
        @media(max-width:650px){.privacy-admin-main{margin-left:0;padding:14px}.privacy-admin-header,.privacy-admin-panel{padding:17px}.privacy-admin-header h1{font-size:21px}.privacy-admin-form{grid-template-columns:1fr}.privacy-field.full-width,.privacy-admin-actions{grid-column:auto}.privacy-admin-actions .privacy-save-button{width:100%}}
        @media(prefers-reduced-motion:reduce){.privacy-save-button{transition:none}}
    </style>
</head>
<body>
<?php include __DIR__ . '/superadmin_sidebar.php'; ?>
<main class="privacy-admin-main">
    <header class="privacy-admin-header">
        <h1><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Public Privacy Notice</h1>
        <p>Edit the Data Privacy notice shown on the public landing page. It stays fully visible to visitors and is saved as plain text, so markup cannot be inserted.</p>
    </header>

    <?php if (is_array($flash)): ?>
        <div class="privacy-flash <?= $escape($flash['type'] ?? 'error') ?>" role="<?= ($flash['type'] ?? '') === 'error' ? 'alert' : 'status' ?>">
            <?= $escape($flash['message'] ?? '') ?>
        </div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="privacy-errors" role="alert">
            <strong>Please correct the following:</strong>
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= $escape($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <section class="privacy-admin-panel" aria-labelledby="editPrivacyNoticeTitle">
        <h2 id="editPrivacyNoticeTitle">Edit notice content</h2>
        <p class="privacy-admin-help">All fields are required. Changes appear on the landing page after saving. Keep the notice accurate and coordinate legal wording with your Data Protection Officer.</p>
        <form class="privacy-admin-form" method="post">
            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['privacy_notice_csrf']) ?>">
            <?php foreach ($labels as $field => $label): ?>
                <?php
                $fullWidth = in_array($field, ['title', 'intro', 'rights'], true);
                $isTitle = $field === 'title';
                $maxLength = $limits[$field];
                ?>
                <div class="privacy-field <?= $fullWidth ? 'full-width' : '' ?>">
                    <label for="privacy-<?= $escape($field) ?>"><?= $escape($label) ?></label>
                    <?php if ($isTitle): ?>
                        <input
                            id="privacy-<?= $escape($field) ?>"
                            name="<?= $escape($field) ?>"
                            type="text"
                            maxlength="<?= $maxLength ?>"
                            value="<?= $escape($notice[$field]) ?>"
                            required
                            data-count-limit="<?= $maxLength ?>"
                        >
                    <?php else: ?>
                        <textarea
                            id="privacy-<?= $escape($field) ?>"
                            name="<?= $escape($field) ?>"
                            maxlength="<?= $maxLength ?>"
                            required
                            data-count-limit="<?= $maxLength ?>"
                        ><?= $escape($notice[$field]) ?></textarea>
                    <?php endif; ?>
                    <small class="privacy-counter" aria-live="polite"><span>0</span>/<?= $maxLength ?> characters</small>
                </div>
            <?php endforeach; ?>
            <div class="privacy-admin-actions">
                <button class="privacy-save-button" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Save privacy notice</button>
            </div>
        </form>
    </section>
</main>
<script>
document.querySelectorAll('[data-count-limit]').forEach(function(field) {
    const counter = field.parentElement.querySelector('.privacy-counter span');
    const updateCount = function() {
        counter.textContent = Array.from(field.value).length;
    };
    field.addEventListener('input', updateCount);
    updateCount();
});
</script>
</body>
</html>
