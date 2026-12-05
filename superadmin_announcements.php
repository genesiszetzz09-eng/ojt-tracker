<?php

session_start();
require_once __DIR__ . '/db_connect.php';

if (!isset($_SESSION['superadmin'])) {
    header('Location: superadminlogin.php');
    exit();
}

if (empty($_SESSION['announcement_csrf'])) {
    $_SESSION['announcement_csrf'] = bin2hex(random_bytes(32));
}

$announcementsCollection = $conn->selectCollection('announcements');

$escape = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
};

$characterCount = static function (string $value): int {
    $count = preg_match_all('/./us', $value);
    return $count === false ? strlen($value) : $count;
};

$redirectWithMessage = static function (string $type, string $message): void {
    $_SESSION['announcement_flash'] = ['type' => $type, 'message' => $message];
    header('Location: superadmin_announcements.php');
    exit();
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals((string)$_SESSION['announcement_csrf'], $postedToken)) {
        $redirectWithMessage('error', 'Your form expired. Refresh the page and try again.');
    }

    $action = trim((string)($_POST['action'] ?? ''));
    if ($action === 'create') {
        $type = trim((string)($_POST['announcement_type'] ?? ''));
        $title = trim((string)($_POST['title'] ?? ''));
        $message = trim((string)($_POST['message'] ?? ''));
        $eventPreset = trim((string)($_POST['event_preset'] ?? ''));
        $eventDate = trim((string)($_POST['event_date'] ?? ''));
        $eventStartTime = trim((string)($_POST['event_start'] ?? ''));
        $eventEndTime = trim((string)($_POST['event_end'] ?? ''));
        $eventTitles = [
            'ojt_orientation' => 'OJT Orientation',
            'career_orientation_job_fair' => 'Career Orientation/Job Fair'
        ];

        if (!in_array($type, ['announcement', 'event'], true)) {
            $redirectWithMessage('error', 'Choose whether this is an announcement or an event.');
        }
        if ($type === 'event') {
            if (!isset($eventTitles[$eventPreset])) {
                $redirectWithMessage('error', 'Choose OJT Orientation or Career Orientation/Job Fair.');
            }
            $title = $eventTitles[$eventPreset];
        } else {
            $eventPreset = '';
        }
        if ($title === '' || $characterCount($title) > 200) {
            $redirectWithMessage('error', 'Enter a title no longer than 200 characters.');
        }
        if ($message === '' || $characterCount($message) > 5000) {
            $redirectWithMessage('error', 'Enter announcement details no longer than 5,000 characters.');
        }

        $normalizedEventDate = null;
        $normalizedEventStart = null;
        $normalizedEventEnd = null;
        if ($type === 'event') {
            $timezone = new DateTimeZone('Asia/Manila');
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $eventDate, $timezone);
            $dateErrors = DateTimeImmutable::getLastErrors();
            $start = DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i',
                $eventDate . ' ' . $eventStartTime,
                $timezone
            );
            $startErrors = DateTimeImmutable::getLastErrors();
            $end = DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i',
                $eventDate . ' ' . $eventEndTime,
                $timezone
            );
            $endErrors = DateTimeImmutable::getLastErrors();
            if (
                !$date ||
                ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) ||
                $date->format('Y-m-d') !== $eventDate ||
                !$start ||
                ($startErrors !== false && ($startErrors['warning_count'] > 0 || $startErrors['error_count'] > 0)) ||
                $start->format('Y-m-d H:i') !== $eventDate . ' ' . $eventStartTime ||
                !$end ||
                ($endErrors !== false && ($endErrors['warning_count'] > 0 || $endErrors['error_count'] > 0)) ||
                $end->format('Y-m-d H:i') !== $eventDate . ' ' . $eventEndTime
            ) {
                $redirectWithMessage('error', 'Choose a valid event date, start time, and end time.');
            }
            if ($end <= $start) {
                $redirectWithMessage('error', 'The event end time must be after its start time.');
            }
            $normalizedEventDate = $date->format('Y-m-d');
            $normalizedEventStart = $start->format('Y-m-d\TH:i:sP');
            $normalizedEventEnd = $end->format('Y-m-d\TH:i:sP');
        }

        try {
            $now = new MongoDB\BSON\UTCDateTime();
            $announcementsCollection->insertOne([
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'event_date' => $normalizedEventDate,
                'event_preset' => $type === 'event' ? $eventPreset : null,
                'event_start' => $normalizedEventStart,
                'event_end' => $normalizedEventEnd,
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
                'created_by' => 'superadmin'
            ]);
        } catch (Throwable $e) {
            error_log('Super Admin announcement create failed: ' . $e->getMessage());
            $redirectWithMessage('error', 'The announcement could not be published. Please try again.');
        }

        $redirectWithMessage('success', $type === 'event'
            ? 'Event announcement published with its schedule.'
            : 'Announcement published.');
    }

    if ($action === 'archive') {
        $announcementId = trim((string)($_POST['announcement_id'] ?? ''));
        if (!preg_match('/^[a-f0-9]{24}$/i', $announcementId)) {
            $redirectWithMessage('error', 'The selected announcement is invalid.');
        }

        try {
            $result = $announcementsCollection->updateOne(
                ['_id' => new MongoDB\BSON\ObjectId($announcementId), 'active' => true],
                ['$set' => [
                    'active' => false,
                    'updated_at' => new MongoDB\BSON\UTCDateTime(),
                    'archived_at' => new MongoDB\BSON\UTCDateTime()
                ]]
            );
            if ($result->getMatchedCount() !== 1) {
                $redirectWithMessage('error', 'That announcement is already archived or no longer exists.');
            }
        } catch (Throwable $e) {
            error_log('Super Admin announcement archive failed: ' . $e->getMessage());
            $redirectWithMessage('error', 'The announcement could not be archived. Please try again.');
        }

        $redirectWithMessage('success', 'Announcement archived.');
    }

    $redirectWithMessage('error', 'Unknown announcement action.');
}

$flash = $_SESSION['announcement_flash'] ?? null;
unset($_SESSION['announcement_flash']);
$announcementRows = [];
$loadError = '';

try {
    $announcementRows = iterator_to_array(
        $announcementsCollection->find([], ['sort' => ['created_at' => -1], 'limit' => 100]),
        false
    );
} catch (Throwable $e) {
    error_log('Super Admin announcement list load failed: ' . $e->getMessage());
    $loadError = 'Announcements could not be loaded. Refresh the page to try again.';
}

$formatDate = static function ($value, string $format = 'M j, Y g:i A'): string {
    try {
        if ($value instanceof MongoDB\BSON\UTCDateTime) {
            $date = DateTimeImmutable::createFromMutable($value->toDateTime());
        } elseif ($value instanceof DateTimeInterface) {
            $date = DateTimeImmutable::createFromInterface($value);
        } elseif (is_string($value) && trim($value) !== '') {
            $date = new DateTimeImmutable($value, new DateTimeZone('Asia/Manila'));
        } else {
            return '';
        }
        return $date->setTimezone(new DateTimeZone('Asia/Manila'))->format($format);
    } catch (Throwable $e) {
        return '';
    }
};

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Announcements | OJTRACK Super Admin</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#f3f7f3;color:#193719;font-family:Arial,sans-serif}
        .announcements-main{min-height:100vh;margin-left:260px;padding:28px}
        .announcement-header{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:22px;padding:22px 24px;border:1px solid #e1ece1;border-radius:16px;background:#fff;box-shadow:0 10px 24px rgba(20,82,20,.07)}
        .announcement-header h1{margin:0;font-size:25px}
        .announcement-header p{margin:7px 0 0;color:#637263;font-size:14px}
        .announcement-header a{padding:10px 14px;border-radius:9px;color:#fff;background:#1f7a1f;font-weight:700;text-decoration:none}
        .announcement-header a:hover{background:#145214}
        .announcement-grid{display:grid;grid-template-columns:minmax(280px,.8fr) minmax(0,1.2fr);gap:20px;align-items:start}
        .announcement-panel{padding:22px;border:1px solid #e1ece1;border-radius:16px;background:#fff;box-shadow:0 10px 24px rgba(20,82,20,.06)}
        .announcement-panel h2{margin:0 0 16px;font-size:18px}
        .announcement-form{display:grid;gap:13px}
        .announcement-form label{display:grid;gap:6px;color:#304630;font-size:13px;font-weight:700}
        .announcement-form input,.announcement-form select,.announcement-form textarea{width:100%;padding:11px 12px;border:1px solid #cad8ca;border-radius:9px;background:#fff;color:#203b20;font:inherit;font-size:14px}
        .announcement-form textarea{min-height:135px;resize:vertical;line-height:1.5}
        .announcement-form input:focus,.announcement-form select:focus,.announcement-form textarea:focus{border-color:#287528;outline:3px solid rgba(40,117,40,.14)}
        .announcement-form small,.announcement-help{color:#697969;font-size:12px;line-height:1.5}
        .announcement-type-options{display:grid;grid-template-columns:minmax(0,1fr);gap:8px}
        .announcement-type-button{display:flex;align-items:center;justify-content:space-between;gap:8px;width:100%;min-width:0;min-height:52px;padding:10px 12px;border:1px solid #d5e4d5;border-radius:11px;color:#315531;background:#fff;font:inherit;font-size:12px;font-weight:800;line-height:1.3;text-align:left;cursor:pointer;transition:background .18s ease,border-color .18s ease,color .18s ease,transform .18s ease,box-shadow .18s ease}
        .announcement-type-button:hover{border-color:#77b877;color:#145214;background:#f3fbf3;box-shadow:0 6px 14px rgba(20,82,20,.1);transform:translateY(-2px)}
        .announcement-type-button[aria-pressed="true"]{border-color:#2f8b34;color:#145214;background:linear-gradient(135deg,#eaf7ea,#dff2df);box-shadow:0 6px 16px rgba(20,82,20,.14);transform:translateY(-1px)}
        .announcement-type-button:active{transform:scale(.98)}
        .announcement-type-button:focus-visible{outline:3px solid rgba(47,139,52,.25);outline-offset:2px}
        .announcement-choice-label{display:flex;align-items:center;gap:8px;flex:1;min-width:0;white-space:normal}
        .announcement-choice-label i{flex:0 0 auto}
        .announcement-choice-label span{min-width:0;overflow-wrap:anywhere}
        .announcement-choice-check{flex:0 0 auto;color:#1f7a1f;opacity:0;transform:scale(.7);transition:opacity .18s ease,transform .18s ease}
        .announcement-type-button[aria-pressed="true"] .announcement-choice-check{opacity:1;transform:scale(1)}
        .announcement-kind-status{margin:0;color:#526752;font-size:12px;line-height:1.45}
        .event-schedule-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
        .event-schedule-fields[hidden]{display:none}
        .event-schedule-fields label:first-child{grid-column:1/-1}
        .event-schedule-fields small{grid-column:1/-1}
        .announcement-form input[readonly]{background:#f4f8f4}
        .primary-button{display:inline-flex;justify-content:center;align-items:center;gap:8px;min-height:44px;padding:11px 16px;border:0;border-radius:9px;color:#fff;background:#1f7a1f;font:inherit;font-weight:800;cursor:pointer;transition:background .18s ease,transform .18s ease,box-shadow .18s ease}
        .primary-button:hover{background:#145214;box-shadow:0 7px 14px rgba(20,82,20,.2);transform:translateY(-1px)}
        .primary-button:active{transform:scale(.98)}
        .primary-button:focus-visible,.archive-button:focus-visible{outline:3px solid rgba(47,139,52,.3);outline-offset:3px}
        .primary-button:disabled{cursor:wait;opacity:.75;transform:none}
        .flash-message,.load-error{margin-bottom:18px;padding:12px 15px;border-radius:10px;font-size:14px;line-height:1.5}
        .flash-message.success{border:1px solid #b7dfb7;color:#145214;background:#effbef}
        .flash-message.error,.load-error{border:1px solid #f1b6b6;color:#8a2020;background:#fff2f2}
        .announcement-list{display:grid;gap:12px}
        .announcement-row{padding:15px;border:1px solid #e3ece3;border-radius:12px;background:#fbfdfb}
        .announcement-row-top{display:flex;justify-content:space-between;align-items:flex-start;gap:12px}
        .announcement-row h3{margin:0;font-size:15px;line-height:1.4}
        .announcement-row p{margin:9px 0;color:#526252;font-size:13px;line-height:1.55;white-space:pre-wrap;overflow-wrap:anywhere}
        .announcement-meta{display:flex;flex-wrap:wrap;gap:7px;margin-top:8px}
        .announcement-tag{display:inline-flex;align-items:center;gap:5px;padding:5px 8px;border-radius:20px;color:#275027;background:#e8f5e8;font-size:11px;font-weight:800}
        .announcement-tag.event{color:#77470b;background:#fff2d6}
        .announcement-tag.archived{color:#596359;background:#edf0ed}
        .archive-form{margin:0}
        .archive-button{padding:7px 10px;border:1px solid #f0caca;border-radius:8px;color:#9a2c2c;background:#fff;font:inherit;font-size:12px;font-weight:700;cursor:pointer}
        .archive-button:hover{color:#fff;background:#a83232;box-shadow:0 5px 12px rgba(168,50,50,.18);transform:translateY(-1px)}
        .archive-button:active{transform:scale(.97)}
        .empty-state{padding:20px;border:1px dashed #cbd9cb;border-radius:12px;color:#697969;text-align:center;font-size:13px}
        @media(max-width:1100px){.announcement-grid{grid-template-columns:1fr}}
        @media(max-width:900px){.announcements-main{margin-left:230px;padding:20px}}
        @media(max-width:600px){.announcements-main{margin-left:0;padding:14px}.announcement-header{align-items:flex-start;flex-direction:column;padding:18px}.announcement-header h1{font-size:21px}.announcement-panel{padding:16px}.event-schedule-fields{grid-template-columns:1fr}}
        @media(prefers-reduced-motion:reduce){.announcement-type-button,.announcement-choice-check,.primary-button,.archive-button{transition:none}}
    </style>
</head>
<body>
<?php include __DIR__ . '/superadmin_sidebar.php'; ?>
<main class="announcements-main">
    <header class="announcement-header">
        <div>
            <h1><i class="fa-solid fa-bullhorn" aria-hidden="true"></i> Announcements & Events</h1>
            <p>Publish student announcements and scheduled OJT or career events.</p>
        </div>
    </header>

    <?php if (is_array($flash)): ?>
        <div class="flash-message <?= $escape($flash['type'] ?? 'error') ?>" role="<?= ($flash['type'] ?? '') === 'error' ? 'alert' : 'status' ?>">
            <?= $escape($flash['message'] ?? '') ?>
        </div>
    <?php endif; ?>
    <?php if ($loadError !== ''): ?>
        <div class="load-error" role="alert"><?= $escape($loadError) ?></div>
    <?php endif; ?>

    <div class="announcement-grid">
        <section class="announcement-panel" aria-labelledby="createAnnouncementTitle">
            <h2 id="createAnnouncementTitle">Publish an announcement</h2>
            <form class="announcement-form" method="post">
                <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['announcement_csrf']) ?>">
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="announcement_type" id="announcementType" value="announcement">
                <input type="hidden" name="event_preset" id="eventPreset" value="">
                <div class="announcement-type-options" role="group" aria-label="Choose announcement or event" aria-describedby="announcementKindStatus">
                    <button class="announcement-type-button" type="button" data-announcement-kind="announcement" aria-pressed="true">
                        <span class="announcement-choice-label"><i class="fa-solid fa-bullhorn" aria-hidden="true"></i><span>Announcement</span></span>
                        <i class="fa-solid fa-circle-check announcement-choice-check" aria-hidden="true"></i>
                    </button>
                    <button class="announcement-type-button" type="button" data-event-preset="ojt_orientation" data-event-title="OJT Orientation" aria-pressed="false">
                        <span class="announcement-choice-label"><i class="fa-solid fa-user-graduate" aria-hidden="true"></i><span>OJT Orientation</span></span>
                        <i class="fa-solid fa-circle-check announcement-choice-check" aria-hidden="true"></i>
                    </button>
                    <button class="announcement-type-button" type="button" data-event-preset="career_orientation_job_fair" data-event-title="Career Orientation/Job Fair" aria-pressed="false">
                        <span class="announcement-choice-label"><i class="fa-solid fa-briefcase" aria-hidden="true"></i><span>Career Orientation/Job Fair</span></span>
                        <i class="fa-solid fa-circle-check announcement-choice-check" aria-hidden="true"></i>
                    </button>
                </div>
                <p class="announcement-kind-status" id="announcementKindStatus" role="status" aria-live="polite">
                    General announcement selected. Add a title and details.
                </p>
                <label for="announcementTitle">
                    Title
                    <input id="announcementTitle" name="title" type="text" maxlength="200" required>
                </label>
                <label for="announcementMessage">
                    Announcement details
                    <textarea id="announcementMessage" name="message" maxlength="5000" required></textarea>
                </label>
                <div class="event-schedule-fields" id="eventScheduleFields" hidden>
                    <label for="eventDate">
                        Event date
                        <input id="eventDate" name="event_date" type="date" disabled>
                    </label>
                    <label for="eventStart">
                        Start time
                        <input id="eventStart" name="event_start" type="time" disabled>
                    </label>
                    <label for="eventEnd">
                        End time
                        <input id="eventEnd" name="event_end" type="time" disabled>
                    </label>
                    <small>Event times use Philippine local time and will be shown to students.</small>
                </div>
                <p class="announcement-help">Choose one of the event buttons to fill in the event title, then add its schedule and details.</p>
                <button class="primary-button" id="publishAnnouncementButton" type="submit">
                    <i class="fa-solid fa-paper-plane" id="publishAnnouncementIcon" aria-hidden="true"></i>
                    <span id="publishAnnouncementLabel">Publish announcement</span>
                </button>
            </form>
        </section>

        <section class="announcement-panel" aria-labelledby="publishedAnnouncementsTitle">
            <h2 id="publishedAnnouncementsTitle">Published announcements</h2>
            <?php if ($announcementRows === []): ?>
                <div class="empty-state">No announcements have been published yet.</div>
            <?php else: ?>
                <div class="announcement-list">
                    <?php foreach ($announcementRows as $announcement): ?>
                        <?php
                        $announcementId = (string)($announcement['_id'] ?? '');
                        $isEvent = ($announcement['type'] ?? '') === 'event';
                        $isActive = (bool)($announcement['active'] ?? true);
                        $createdLabel = $formatDate($announcement['created_at'] ?? null);
                        $eventDateLabel = $formatDate(
                            $announcement['event_start'] ?? ($announcement['event_date'] ?? null),
                            'M j, Y'
                        );
                        $eventStartLabel = $formatDate($announcement['event_start'] ?? null, 'g:i A');
                        $eventEndLabel = $formatDate($announcement['event_end'] ?? null, 'g:i A');
                        ?>
                        <article class="announcement-row">
                            <div class="announcement-row-top">
                                <div>
                                    <h3><?= $escape($announcement['title'] ?? 'Untitled announcement') ?></h3>
                                    <div class="announcement-meta">
                                        <span class="announcement-tag <?= $isEvent ? 'event' : '' ?>">
                                            <?= $isEvent ? 'Event' : 'Announcement' ?>
                                        </span>
                                        <?php if ($isEvent && $eventDateLabel !== ''): ?>
                                            <span class="announcement-tag"><i class="fa-regular fa-calendar" aria-hidden="true"></i> Date: <?= $escape($eventDateLabel) ?></span>
                                        <?php endif; ?>
                                        <?php if ($isEvent && $eventStartLabel !== ''): ?>
                                            <span class="announcement-tag"><i class="fa-regular fa-clock" aria-hidden="true"></i> Starts: <?= $escape($eventStartLabel) ?> PHT</span>
                                        <?php endif; ?>
                                        <?php if ($isEvent && $eventEndLabel !== ''): ?>
                                            <span class="announcement-tag"><i class="fa-solid fa-flag-checkered" aria-hidden="true"></i> Ends: <?= $escape($eventEndLabel) ?> PHT</span>
                                        <?php endif; ?>
                                        <?php if (!$isActive): ?>
                                            <span class="announcement-tag archived">Archived</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <?php if ($isActive && $announcementId !== ''): ?>
                                    <form class="archive-form" method="post" onsubmit="return confirm('Archive this announcement? Students will no longer see it.');">
                                        <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['announcement_csrf']) ?>">
                                        <input type="hidden" name="action" value="archive">
                                        <input type="hidden" name="announcement_id" value="<?= $escape($announcementId) ?>">
                                        <button class="archive-button" type="submit">Archive</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <p><?= $escape($announcement['message'] ?? '') ?></p>
                            <?php if ($createdLabel !== ''): ?>
                                <small class="announcement-help">Published <?= $escape($createdLabel) ?></small>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>

</main>
<script>
const announcementType = document.getElementById('announcementType');
const eventPreset = document.getElementById('eventPreset');
const announcementTitle = document.getElementById('announcementTitle');
const eventScheduleFields = document.getElementById('eventScheduleFields');
const eventDate = document.getElementById('eventDate');
const eventStart = document.getElementById('eventStart');
const eventEnd = document.getElementById('eventEnd');
const announcementTypeButtons = document.querySelectorAll('.announcement-type-button');
const announcementKindStatus = document.getElementById('announcementKindStatus');
const publishAnnouncementButton = document.getElementById('publishAnnouncementButton');
const publishAnnouncementIcon = document.getElementById('publishAnnouncementIcon');
const publishAnnouncementLabel = document.getElementById('publishAnnouncementLabel');
const announcementForm = document.querySelector('.announcement-form');
let selectedEventTitle = '';

function selectAnnouncementKind(button) {
    const isEvent = Boolean(button.dataset.eventPreset);
    const nextEventTitle = isEvent ? button.dataset.eventTitle : '';

    announcementType.value = isEvent ? 'event' : 'announcement';
    eventPreset.value = isEvent ? button.dataset.eventPreset : '';
    announcementTypeButtons.forEach(option => {
        option.setAttribute('aria-pressed', option === button ? 'true' : 'false');
    });

    if (isEvent) {
        announcementTitle.value = nextEventTitle;
        announcementTitle.readOnly = true;
        announcementKindStatus.textContent = nextEventTitle + ' selected. Set the start and end times, then add event details.';
        publishAnnouncementLabel.textContent = 'Publish event';
    } else {
        if (announcementTitle.value === selectedEventTitle) {
            announcementTitle.value = '';
        }
        announcementTitle.readOnly = false;
        announcementKindStatus.textContent = 'General announcement selected. Add a title and details.';
        publishAnnouncementLabel.textContent = 'Publish announcement';
    }

    selectedEventTitle = nextEventTitle;
    eventScheduleFields.hidden = !isEvent;
    eventDate.disabled = !isEvent;
    eventStart.disabled = !isEvent;
    eventEnd.disabled = !isEvent;
    eventDate.required = isEvent;
    eventStart.required = isEvent;
    eventEnd.required = isEvent;
}

announcementTypeButtons.forEach(button => {
    button.addEventListener('click', () => selectAnnouncementKind(button));
});

announcementForm.addEventListener('submit', () => {
    publishAnnouncementButton.disabled = true;
    publishAnnouncementButton.setAttribute('aria-busy', 'true');
    publishAnnouncementIcon.className = 'fa-solid fa-spinner fa-spin';
    publishAnnouncementLabel.textContent = announcementType.value === 'event'
        ? 'Publishing event...'
        : 'Publishing announcement...';
});
</script>
</body>
</html>
