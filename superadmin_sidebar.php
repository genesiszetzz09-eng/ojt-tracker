<?php

$scriptPath = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
$isAdminFolder = str_contains($scriptPath, '/admin/');
$rootPrefix = $isAdminFolder ? '../' : '';
$adminPrefix = $isAdminFolder ? '' : 'admin/';
$currentPage = basename($_SERVER['PHP_SELF']);
$settingsPages = ['superadmin_profile.php', 'superadmin_user_management.php', 'superadmin_activity_log.php', 'superadmin_privacy_notice.php'];
$settingsOpen = in_array($currentPage, $settingsPages, true);
$sidebarDepartments = ['COA', 'COE', 'CCST', 'CAS', 'CTED', 'CTHM', 'CBAM'];
$sidebarPendingNotifications = [];
$sidebarPendingCount = 0;
$sidebarNewUserNotifications = [];
$sidebarNotificationCount = 0;
$sidebarPasswordDueAt = null;
$sidebarPasswordChangedAt = null;
$sidebarDateTime = static function ($value): ?DateTimeImmutable {
    try {
        if ($value instanceof MongoDB\BSON\UTCDateTime) {
            $date = DateTimeImmutable::createFromMutable($value->toDateTime());
        } elseif ($value instanceof DateTimeInterface) {
            $date = DateTimeImmutable::createFromInterface($value);
        } elseif (is_string($value) && trim($value) !== '') {
            $date = new DateTimeImmutable($value);
        } else {
            return null;
        }

        return $date->setTimezone(new DateTimeZone('Asia/Manila'));
    } catch (Throwable $e) {
        return null;
    }
};

if (isset($conn)) {
    try {
        try {
            $superadminSessionValue = $_SESSION['superadmin_id']
                ?? $_SESSION['superadmin']
                ?? null;
            $superadminSessionId = '';
            $superadminSessionUsername = trim((string)($_SESSION['superadmin_name'] ?? ''));
            if (is_array($superadminSessionValue)) {
                $superadminSessionId = (string)(
                    $superadminSessionValue['_id']['$oid']
                    ?? $superadminSessionValue['_id']
                    ?? $superadminSessionValue['id']['$oid']
                    ?? $superadminSessionValue['id']
                    ?? $superadminSessionValue['superadmin_id']
                    ?? ''
                );
                $superadminSessionUsername = trim((string)(
                    $superadminSessionValue['username']
                    ?? $superadminSessionValue['user_name']
                    ?? $superadminSessionValue['name']
                    ?? $superadminSessionUsername
                ));
            } elseif ($superadminSessionValue instanceof MongoDB\BSON\ObjectId) {
                $superadminSessionId = (string)$superadminSessionValue;
            } elseif (is_scalar($superadminSessionValue)) {
                $sessionIdentity = trim((string)$superadminSessionValue);
                if (preg_match('/^[a-f0-9]{24}$/i', $sessionIdentity)) {
                    $superadminSessionId = $sessionIdentity;
                } elseif ($superadminSessionUsername === '') {
                    $superadminSessionUsername = $sessionIdentity;
                }
            }

            $directorAccountCollection = getSuperadminCollection();
            $directorAccount = null;
            if (preg_match('/^[a-f0-9]{24}$/i', $superadminSessionId)) {
                $directorAccount = $directorAccountCollection->findOne([
                    '_id' => new MongoDB\BSON\ObjectId($superadminSessionId)
                ]);
            }
            if (!$directorAccount && $superadminSessionUsername !== '') {
                $identityQueries = [];
                foreach (['username', 'user_name', 'admin_id', 'id'] as $field) {
                    $identityQueries[] = [$field => $superadminSessionUsername];
                }
                $directorAccount = $directorAccountCollection->findOne([
                    '$or' => $identityQueries
                ]);
            }
            if (
                !$directorAccount &&
                $directorAccountCollection->getCollectionName() !== 'superadmin'
            ) {
                $legacyDirectorCollection = $conn->selectCollection('superadmin');
                $legacyIdentityQueries = [];
                if (preg_match('/^[a-f0-9]{24}$/i', $superadminSessionId)) {
                    $legacyIdentityQueries[] = [
                        '_id' => new MongoDB\BSON\ObjectId($superadminSessionId)
                    ];
                }
                if ($superadminSessionUsername !== '') {
                    foreach (['username', 'user_name', 'admin_id', 'id'] as $field) {
                        $legacyIdentityQueries[] = [$field => $superadminSessionUsername];
                    }
                }
                if ($legacyIdentityQueries !== []) {
                    $directorAccount = $legacyDirectorCollection->findOne([
                        '$or' => $legacyIdentityQueries
                    ]);
                }
            }

            if ($directorAccount) {
                $sidebarPasswordChangedAt = $sidebarDateTime(
                    $directorAccount['password_updated_at'] ?? null
                );
                $passwordUpdatedAt = null;
                foreach (['password_updated_at', 'created_at', 'date_created'] as $dateField) {
                    $passwordUpdatedAt = $sidebarDateTime($directorAccount[$dateField] ?? null);
                    if ($passwordUpdatedAt !== null) {
                        break;
                    }
                }
                if ($passwordUpdatedAt !== null) {
                    $passwordChangeDueAt = $passwordUpdatedAt->modify('+30 days');
                    if (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')) >= $passwordChangeDueAt) {
                        $sidebarPasswordDueAt = $passwordChangeDueAt;
                    }
                }
            }
        } catch (Throwable $passwordReminderError) {
            error_log('Director/OJT Head password reminder load error: ' . $passwordReminderError->getMessage());
        }

        $sidebarStudents = $conn->selectCollection('students');
        $sidebarPendingCount = (int)$sidebarStudents->countDocuments([
            'ojt_status' => ['$ne' => 'Deployed']
        ]);
        foreach ($sidebarStudents->find(
            ['ojt_status' => ['$ne' => 'Deployed']],
            [
                'projection' => [
                    'first_name' => 1,
                    'last_name' => 1,
                    'full_name' => 1,
                    'name' => 1,
                    'student_id' => 1,
                    'student_number' => 1
                ],
                'limit' => 5
            ]
        ) as $pendingStudent) {
            $name = trim(
                (string)($pendingStudent['first_name'] ?? '') . ' ' .
                (string)($pendingStudent['last_name'] ?? '')
            );
            if ($name === '') {
                $name = trim((string)($pendingStudent['full_name'] ?? $pendingStudent['name'] ?? ''));
            }
            if ($name === '') {
                $name = trim((string)($pendingStudent['student_number'] ?? $pendingStudent['student_id'] ?? 'Student'));
            }
            $sidebarPendingNotifications[] = $name;
        }

        $recentUserCutoff = new DateTimeImmutable('-7 days', new DateTimeZone('Asia/Manila'));
        $sidebarAccounts = [
            ['collection' => 'students', 'role' => 'Student'],
            ['collection' => 'advisers', 'role' => 'Adviser'],
            ['collection' => 'admins', 'role' => 'Admin']
        ];
        $recentUsersById = [];
        foreach ($sidebarAccounts as $accountType) {
            $accountCollection = $conn->selectCollection($accountType['collection']);
            foreach (['created_at', 'date_created'] as $dateField) {
                foreach ($accountCollection->find(
                    [],
                    [
                        'projection' => [
                            'first_name' => 1,
                            'last_name' => 1,
                            'full_name' => 1,
                            'fullname' => 1,
                            'name' => 1,
                            'username' => 1,
                            'email' => 1,
                            'email_address' => 1,
                            'student_number' => 1,
                            'student_id' => 1,
                            'created_at' => 1,
                            'date_created' => 1
                        ],
                        'sort' => [$dateField => -1],
                        'limit' => 10
                    ]
                ) as $account) {
                    $createdAt = $sidebarDateTime($account[$dateField] ?? null);
                    if ($createdAt === null || $createdAt < $recentUserCutoff) {
                        continue;
                    }

                    $name = trim(
                        (string)($account['first_name'] ?? '') . ' ' .
                        (string)($account['last_name'] ?? '')
                    );
                    if ($name === '') {
                        $name = trim((string)(
                            $account['full_name']
                            ?? $account['fullname']
                            ?? $account['name']
                            ?? $account['username']
                            ?? $account['email']
                            ?? $account['email_address']
                            ?? $account['student_number']
                            ?? $account['student_id']
                            ?? 'New user'
                        ));
                    }

                    $accountId = isset($account['_id']) ? (string)$account['_id'] : '';
                    $key = $accountId !== ''
                        ? $accountType['collection'] . ':' . $accountId
                        : $accountType['collection'] . ':' . $name . ':' . $createdAt->format('U');
                    if (!isset($recentUsersById[$key]) || $createdAt > $recentUsersById[$key]['created_at']) {
                        $recentUsersById[$key] = [
                            'name' => $name,
                            'role' => $accountType['role'],
                            'created_at' => $createdAt
                        ];
                    }
                }
            }
        }
        $sidebarNewUserNotifications = array_values($recentUsersById);
        usort($sidebarNewUserNotifications, static function ($left, $right) {
            return $right['created_at'] <=> $left['created_at'];
        });
        $sidebarNewUserNotifications = array_slice($sidebarNewUserNotifications, 0, 5);
        $sidebarNotificationCount = $sidebarPendingCount
            + count($sidebarNewUserNotifications)
            + ($sidebarPasswordDueAt !== null ? 1 : 0)
            + ($sidebarPasswordChangedAt !== null ? 1 : 0);

    } catch (Throwable $e) {
        error_log('Superadmin sidebar data load error: ' . $e->getMessage());
    }
}

?>

<style>
#superadmin-sidebar{width:260px!important;height:100vh!important;position:fixed!important;inset:0 auto 0 0!important;z-index:2000!important;padding:22px 18px!important;overflow-y:auto!important;color:#fff!important;background:linear-gradient(180deg,#145214 0%,#1f7a1f 100%)!important;box-shadow:5px 0 22px rgba(0,0,0,.14)!important}
#superadmin-sidebar::-webkit-scrollbar{width:7px}
#superadmin-sidebar::-webkit-scrollbar-thumb{background:rgba(255,255,255,.28);border-radius:10px}
#superadmin-sidebar .superadmin-brand{display:grid;grid-template-columns:48px minmax(0,1fr) 38px;align-items:center;column-gap:8px;padding:4px 8px 24px;margin:0 0 18px;border-bottom:1px solid rgba(255,255,255,.18)}
#superadmin-sidebar .superadmin-brand-icon{width:48px;height:48px;flex:0 0 48px;object-fit:contain;padding:3px;border:1px solid rgba(255,255,255,.75);border-radius:12px;background:#fff;box-shadow:0 3px 10px rgba(0,0,0,.16)}
#superadmin-sidebar .superadmin-brand h2{margin:0;color:#fff;font-size:18px;font-weight:800;letter-spacing:.8px}
#superadmin-sidebar .superadmin-brand small{display:block;margin-top:3px;color:rgba(255,255,255,.72);font-size:10px;font-weight:700;letter-spacing:.6px}
#superadmin-sidebar .superadmin-brand-copy{min-width:0}
#superadmin-sidebar .superadmin-notifications{position:relative;justify-self:end;align-self:center}
#superadmin-sidebar .superadmin-notification-toggle{position:relative;display:grid;place-items:center;width:38px;height:38px;border:1px solid rgba(255,255,255,.25);border-radius:10px;color:#fff;background:rgba(255,255,255,.1);font:inherit;cursor:pointer;transition:background .2s ease,transform .2s ease}
#superadmin-sidebar .superadmin-notification-toggle:hover,#superadmin-sidebar .superadmin-notification-toggle[aria-expanded="true"]{background:rgba(255,255,255,.22);transform:translateY(-1px)}
#superadmin-sidebar .superadmin-notification-toggle:focus-visible{outline:2px solid #d9fdd9;outline-offset:3px}
#superadmin-sidebar .superadmin-notification-badge{position:absolute;top:-5px;right:-5px;display:grid;place-items:center;min-width:18px;height:18px;padding:0 4px;border:2px solid #145214;border-radius:20px;color:#fff;background:#d64242;font-size:10px;font-weight:800;line-height:1}
#superadmin-sidebar .superadmin-notification-badge[hidden]{display:none!important}
#superadminNotificationPanel{position:fixed;top:24px;left:280px;z-index:2200;width:300px;max-width:calc(100vw - 24px);max-height:calc(100vh - 24px);box-sizing:border-box;padding:12px;overflow-y:auto;border:1px solid rgba(20,82,20,.14);border-radius:12px;color:#173117;background:#fff;box-shadow:0 14px 35px rgba(0,0,0,.2)}
#superadminNotificationPanel[hidden]{display:none!important}
#superadminNotificationPanel .superadmin-notification-heading{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:2px 2px 10px;border-bottom:1px solid #e8f0e8;font-size:13px;font-weight:800}
#superadminNotificationPanel .superadmin-notification-count{color:#64748b;font-size:10px;font-weight:700}
#superadminNotificationPanel .superadmin-notification-list{display:grid;gap:6px;max-height:320px;margin-top:8px;overflow-y:auto}
#superadminNotificationPanel .superadmin-notification-section-title{padding:7px 3px 2px;color:#64748b;font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.06em}
#superadminNotificationPanel .superadmin-notification-item{display:flex;align-items:flex-start;gap:9px;padding:9px;border-radius:8px;color:#254225;background:#f4f9f4;text-decoration:none;transition:background .2s ease,transform .2s ease}
#superadminNotificationPanel .superadmin-notification-item:hover{background:#e8f5e8;transform:translateX(2px)}
#superadminNotificationPanel .superadmin-notification-item i{margin-top:2px;color:#1f7a1f;font-size:12px}
#superadminNotificationPanel .superadmin-notification-item span{font-size:11px;font-weight:700;line-height:1.45}
#superadminNotificationPanel .superadmin-notification-item time,#superadminNotificationPanel .superadmin-notification-item small{display:block;margin-top:3px;color:#64748b;font-size:10px;font-weight:500;line-height:1.35}
#superadminNotificationPanel .superadmin-notification-empty{padding:10px 4px;color:#64748b;font-size:11px;font-weight:400;line-height:1.45}
#superadmin-sidebar .superadmin-nav{display:flex;flex-direction:column;gap:6px}
#superadmin-sidebar .superadmin-nav>a,#superadmin-sidebar .superadmin-settings-toggle{position:relative;display:flex;align-items:center;gap:12px;width:100%;min-height:44px;padding:11px 14px;border:0;border-left:3px solid transparent;border-radius:12px;color:#fff;background:rgba(255,255,255,.02);font:inherit;font-size:14px;font-weight:700;text-align:left;text-decoration:none;cursor:pointer;overflow:hidden;transition:all .25s ease;box-shadow:inset 0 0 0 1px rgba(255,255,255,.02)}
#superadmin-sidebar .superadmin-nav>a::before,#superadmin-sidebar .superadmin-settings-toggle::before{content:"";position:absolute;inset:0 auto 0 0;width:0;background:linear-gradient(90deg,rgba(217,253,217,.28),rgba(217,253,217,0));transition:width .25s ease}
#superadmin-sidebar .superadmin-nav>a:hover,#superadmin-sidebar .superadmin-nav>a.active,#superadmin-sidebar .superadmin-settings-toggle:hover,#superadmin-sidebar .superadmin-settings.open>.superadmin-settings-toggle{background:linear-gradient(90deg,rgba(144,238,144,.18),rgba(255,255,255,.06));border-left-color:#d9fdd9;transform:translateX(5px) scale(1.01);box-shadow:0 8px 18px rgba(0,0,0,.14),inset 0 0 0 1px rgba(255,255,255,.08)}
#superadmin-sidebar .superadmin-nav>a:hover::before,#superadmin-sidebar .superadmin-nav>a.active::before,#superadmin-sidebar .superadmin-settings-toggle:hover::before{width:100%}
#superadmin-sidebar .superadmin-nav i,#superadmin-sidebar .superadmin-settings-toggle i{position:relative;z-index:1;width:18px;text-align:center;font-size:15px;transition:transform .25s ease}
#superadmin-sidebar .superadmin-nav>a:hover i,#superadmin-sidebar .superadmin-nav>a.active i,#superadmin-sidebar .superadmin-settings-toggle:hover i{transform:scale(1.1)}
#superadmin-sidebar .superadmin-nav>a span,#superadmin-sidebar .superadmin-settings-toggle span{position:relative;z-index:1;transition:letter-spacing .2s ease}
#superadmin-sidebar .superadmin-nav>a:hover span,#superadmin-sidebar .superadmin-nav>a.active span{letter-spacing:.2px}
#superadmin-sidebar .superadmin-settings{position:relative}
#superadmin-sidebar .superadmin-settings-arrow{margin-left:auto;font-size:16px;line-height:1;transition:transform .25s ease}
#superadmin-sidebar .superadmin-settings.open .superadmin-settings-arrow{transform:rotate(180deg)}
#superadmin-sidebar .superadmin-settings-menu{display:flex;flex-direction:column;gap:4px;max-height:0;margin-left:16px;padding:0 0 0 14px;overflow:hidden;border-left:1px solid rgba(220,255,220,.4);opacity:0;transform:translateY(-5px);transition:max-height .28s ease,opacity .2s ease,transform .28s ease,padding .28s ease}
#superadmin-sidebar .superadmin-settings.open .superadmin-settings-menu{max-height:230px;padding-top:6px;padding-bottom:6px;opacity:1;transform:translateY(0)}
#superadmin-sidebar .superadmin-settings-menu a{display:flex;align-items:center;gap:12px;min-height:38px;padding:9px 12px;border:1px solid transparent;border-radius:8px;color:rgba(255,255,255,.84);font-size:13px;font-weight:700;text-decoration:none;transition:background .2s ease,color .2s ease,transform .2s ease}
#superadmin-sidebar .superadmin-settings-menu a:hover{color:#fff;background:rgba(255,255,255,.13);transform:translateX(3px)}
#superadmin-sidebar .superadmin-settings-menu a.active{color:#145214;background:#d9fdd9;box-shadow:0 4px 12px rgba(0,0,0,.12)}
#superadmin-sidebar .superadmin-departments{position:relative}
#superadmin-sidebar .superadmin-department-toggle{position:relative;display:flex;align-items:center;gap:12px;width:100%;min-height:44px;padding:11px 14px;border:0;border-left:3px solid transparent;border-radius:12px;color:#fff;background:rgba(255,255,255,.02);font:inherit;font-size:14px;font-weight:700;text-align:left;cursor:pointer;transition:all .25s ease}
#superadmin-sidebar .superadmin-department-toggle:hover,#superadmin-sidebar .superadmin-departments.open>.superadmin-department-toggle{background:linear-gradient(90deg,rgba(144,238,144,.18),rgba(255,255,255,.06));border-left-color:#d9fdd9;transform:translateX(5px)}
#superadmin-sidebar .superadmin-department-toggle:focus-visible,#superadmin-sidebar .superadmin-department-entry-toggle:focus-visible{outline:2px solid #d9fdd9;outline-offset:2px}
#superadmin-sidebar .superadmin-department-toggle i{width:18px;text-align:center}
#superadmin-sidebar .superadmin-menu-arrow{margin-left:auto;transition:transform .2s ease}
#superadmin-sidebar .superadmin-departments.open>.superadmin-department-toggle .superadmin-menu-arrow{transform:rotate(180deg)}
#superadmin-sidebar .superadmin-department-menu{display:grid;gap:4px;max-height:0;margin-left:16px;padding:0 0 0 10px;overflow:hidden;border-left:1px solid rgba(220,255,220,.35);opacity:0;transform:translateY(-5px);transition:max-height .28s ease,opacity .2s ease,transform .28s ease,padding .28s ease}
#superadmin-sidebar .superadmin-departments.open .superadmin-department-menu,#superadmin-sidebar .superadmin-departments:hover .superadmin-department-menu,#superadmin-sidebar .superadmin-departments:focus-within .superadmin-department-menu{max-height:68vh;padding-top:6px;padding-bottom:6px;overflow-y:auto;opacity:1;transform:translateY(0)}
#superadmin-sidebar .superadmin-department-entry{display:grid;gap:3px}
#superadmin-sidebar .superadmin-department-entry-toggle{display:flex;align-items:center;gap:8px;width:100%;min-height:34px;padding:7px 8px;border:1px solid transparent;border-radius:8px;color:rgba(255,255,255,.86);background:transparent;font:inherit;font-size:12px;font-weight:700;text-align:left;text-decoration:none}
#superadmin-sidebar .superadmin-department-entry-toggle:hover,#superadmin-sidebar .superadmin-department-entry-toggle.active{color:#fff;background:rgba(255,255,255,.13)}
body:has(#superadmin-sidebar) > .sidebar:not(#superadmin-sidebar),body:has(#superadmin-sidebar) > aside.sidebar:not(#superadmin-sidebar){display:none!important}
@media(max-width:900px){#superadmin-sidebar{width:230px!important;padding:18px 14px!important}}
<?php readfile(__DIR__ . '/responsive.css'); ?>
</style>

<aside id="superadmin-sidebar" aria-label="Director/OJT Head navigation">
    <div class="superadmin-brand">
        <img class="superadmin-brand-icon" src="<?= htmlspecialchars($rootPrefix . 'OJTRACK%20Student%20Tracking%20Logo.png', ENT_QUOTES, 'UTF-8') ?>" alt="OJTRACK Student Tracking Logo">
        <div class="superadmin-brand-copy"><h2>OJTRACK</h2><small>Director/OJT Head Panel</small></div>
        <div class="superadmin-notifications">
            <button
                class="superadmin-notification-toggle"
                id="superadminNotificationToggle"
                type="button"
                aria-label="Notifications: <?= (int)$sidebarNotificationCount ?>"
                data-notification-count="<?= (int)$sidebarNotificationCount ?>"
                data-notification-version="<?= htmlspecialchars(
                    $sidebarPasswordChangedAt !== null
                        ? hash('sha256', $sidebarPasswordChangedAt->format('U.u'))
                        : 'none',
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>"
                aria-expanded="false"
                aria-controls="superadminNotificationPanel"
                title="Notifications"
            >
                <i class="fa-regular fa-bell" aria-hidden="true"></i>
                <?php if ($sidebarNotificationCount > 0): ?>
                    <span class="superadmin-notification-badge" aria-hidden="true"><?= $sidebarNotificationCount > 9 ? '9+' : (int)$sidebarNotificationCount ?></span>
                <?php endif; ?>
            </button>
            <div class="superadmin-notification-panel" id="superadminNotificationPanel" hidden>
                <div class="superadmin-notification-heading">
                    <span>Notifications</span>
                    <span class="superadmin-notification-count" id="superadminNotificationCount"><?= (int)$sidebarNotificationCount ?> alerts</span>
                </div>
                <div class="superadmin-notification-list">
                    <?php if ($sidebarPasswordDueAt !== null || $sidebarPasswordChangedAt !== null): ?>
                        <div class="superadmin-notification-section-title">Account security</div>
                        <?php if ($sidebarPasswordChangedAt !== null): ?>
                            <a class="superadmin-notification-item" href="<?= htmlspecialchars($rootPrefix . 'superadmin_profile.php', ENT_QUOTES, 'UTF-8') ?>">
                                <i class="fa-solid fa-lock" aria-hidden="true"></i>
                                <span>
                                    Your Director/OJT Head account password was changed successfully.
                                    <time datetime="<?= htmlspecialchars($sidebarPasswordChangedAt->format(DateTimeInterface::ATOM), ENT_QUOTES, 'UTF-8') ?>">
                                        Password changed <?= htmlspecialchars($sidebarPasswordChangedAt->format('M j, Y g:i A'), ENT_QUOTES, 'UTF-8') ?>
                                    </time>
                                </span>
                            </a>
                        <?php endif; ?>
                        <?php if ($sidebarPasswordDueAt !== null): ?>
                            <a class="superadmin-notification-item" href="<?= htmlspecialchars($rootPrefix . 'superadmin_profile.php', ENT_QUOTES, 'UTF-8') ?>">
                                <i class="fa-solid fa-lock" aria-hidden="true"></i>
                                <span>
                                    Your password is at least 30 days old. Change it to help secure your account.
                                    <time datetime="<?= htmlspecialchars($sidebarPasswordDueAt->format(DateTimeInterface::ATOM), ENT_QUOTES, 'UTF-8') ?>">
                                        Password change due <?= htmlspecialchars($sidebarPasswordDueAt->format('M j, Y g:i A'), ENT_QUOTES, 'UTF-8') ?>
                                    </time>
                                </span>
                            </a>
                        <?php endif; ?>
                    <?php endif; ?>
                    <div class="superadmin-notification-section-title">Student geolocation</div>
                    <div id="superadminGeolocationNotifications" aria-live="polite">
                        <div class="superadmin-notification-empty">Checking active student locations...</div>
                    </div>
                    <?php if ($sidebarNewUserNotifications): ?>
                        <div class="superadmin-notification-section-title">New users · last 7 days</div>
                        <?php foreach ($sidebarNewUserNotifications as $notification): ?>
                            <a class="superadmin-notification-item" href="<?= htmlspecialchars($rootPrefix . 'superadmin_user_management.php', ENT_QUOTES, 'UTF-8') ?>">
                                <i class="fa-solid fa-user-plus" aria-hidden="true"></i>
                                <span>
                                    <?= htmlspecialchars($notification['role'] . ': ' . $notification['name'], ENT_QUOTES, 'UTF-8') ?>
                                    <time datetime="<?= htmlspecialchars($notification['created_at']->format(DateTimeInterface::ATOM), ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($notification['created_at']->format('M j, Y g:i A'), ENT_QUOTES, 'UTF-8') ?>
                                    </time>
                                </span>
                            </a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <?php if ($sidebarPendingCount > 0): ?>
                        <div class="superadmin-notification-section-title">Deployment</div>
                    <?php endif; ?>
                    <?php if ($sidebarPendingCount > 0): ?>
                        <?php foreach ($sidebarPendingNotifications as $notificationName): ?>
                            <a class="superadmin-notification-item" href="<?= $rootPrefix ?>manage_departments.php">
                                <i class="fa-solid fa-user-clock" aria-hidden="true"></i>
                                <span><?= htmlspecialchars($notificationName, ENT_QUOTES, 'UTF-8') ?> is not yet deployed</span>
                            </a>
                        <?php endforeach; ?>
                        <?php if ($sidebarPendingCount > count($sidebarPendingNotifications)): ?>
                            <a class="superadmin-notification-item" href="<?= $rootPrefix ?>manage_departments.php">
                                <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                                <span>View all <?= (int)$sidebarPendingCount ?> pending students</span>
                            </a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <nav class="superadmin-nav">
        <a href="<?= $rootPrefix ?>superadmin.php" class="<?= $currentPage === 'superadmin.php' ? 'active' : '' ?>"><i class="fa-solid fa-chart-line"></i><span>Dashboard</span></a>
        <div class="superadmin-departments <?= $currentPage === 'manage_departments.php' ? 'open' : '' ?>">
            <button
                class="superadmin-department-toggle"
                type="button"
                aria-expanded="<?= $currentPage === 'manage_departments.php' ? 'true' : 'false' ?>"
                aria-controls="superadminDepartmentMenu"
            >
                <i class="fa-solid fa-school" aria-hidden="true"></i>
                <span>Department</span>
                <span class="superadmin-menu-arrow" aria-hidden="true">▾</span>
            </button>
            <div class="superadmin-department-menu" id="superadminDepartmentMenu">
                <?php foreach ($sidebarDepartments as $departmentCode): ?>
                    <?php
                    $departmentFilters = ['department' => $departmentCode];
                    $departmentUrl = $rootPrefix . 'manage_departments.php?' . http_build_query($departmentFilters);
                    $departmentActive = $currentPage === 'manage_departments.php'
                        && strtoupper(trim((string)($_GET['department'] ?? ''))) === $departmentCode;
                    ?>
                    <div class="superadmin-department-entry">
                        <a class="superadmin-department-entry-toggle <?= $departmentActive ? 'active' : '' ?>" href="<?= htmlspecialchars($departmentUrl, ENT_QUOTES, 'UTF-8') ?>">
                            <span><?= htmlspecialchars($departmentCode, ENT_QUOTES, 'UTF-8') ?></span>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <a href="<?= $adminPrefix ?>document_templates.php" class="<?= $currentPage === 'document_templates.php' ? 'active' : '' ?>"><i class="fa-solid fa-file-arrow-down"></i><span>Document Template</span></a>
        <a href="<?= $adminPrefix ?>admin_documents.php" class="<?= $currentPage === 'admin_documents.php' ? 'active' : '' ?>"><i class="fa-solid fa-file-circle-check" aria-hidden="true"></i><span>Assigned Documents</span></a>
        <a href="<?= $rootPrefix ?>reports.php" class="<?= $currentPage === 'reports.php' ? 'active' : '' ?>"><i class="fa-solid fa-chart-pie" aria-hidden="true"></i><span>Reports</span></a>
        <a href="<?= $adminPrefix ?>ojt_company_recommendations.php" class="<?= $currentPage === 'ojt_company_recommendations.php' ? 'active' : '' ?>"><i class="fa-solid fa-building-circle-check"></i><span>OJT Company Recommendation</span></a>

        <a href="<?= $rootPrefix ?>superadmin_announcements.php" class="<?= $currentPage === 'superadmin_announcements.php' ? 'active' : '' ?>"><i class="fa-solid fa-bullhorn" aria-hidden="true"></i><span>Announcements</span></a>
        <div class="superadmin-settings <?= $settingsOpen ? 'open' : '' ?>">
            <button class="superadmin-settings-toggle" type="button" aria-expanded="<?= $settingsOpen ? 'true' : 'false' ?>"><i class="fa-solid fa-gear"></i><span>Settings</span><span class="superadmin-settings-arrow">▾</span></button>
            <div class="superadmin-settings-menu">
                <a href="<?= $rootPrefix ?>superadmin_profile.php" class="<?= $currentPage === 'superadmin_profile.php' ? 'active' : '' ?>"><i class="fa-solid fa-user"></i><span>Profile</span></a>
                <a href="<?= $adminPrefix ?>superadmin_user_management.php" class="<?= $currentPage === 'superadmin_user_management.php' ? 'active' : '' ?>"><i class="fa-solid fa-users-gear"></i><span>User Management</span></a>
                <a href="<?= $adminPrefix ?>superadmin_activity_log.php" class="<?= $currentPage === 'superadmin_activity_log.php' ? 'active' : '' ?>"><i class="fa-solid fa-clock-rotate-left"></i><span>Activity Log</span></a>
                <a href="<?= $rootPrefix ?>superadmin_privacy_notice.php" class="<?= $currentPage === 'superadmin_privacy_notice.php' ? 'active' : '' ?>"><i class="fa-solid fa-shield-halved"></i><span>Privacy Notice</span></a>
            </div>
        </div>

        <a href="<?= $rootPrefix ?>logout.php"><i class="fa-solid fa-right-from-bracket"></i><span>Logout</span></a>
    </nav>
</aside>

<script>
(function(){
    const sidebar=document.getElementById('superadmin-sidebar');
    if(!sidebar)return;
    const toggle=sidebar.querySelector('.superadmin-settings-toggle');
    const settings=sidebar.querySelector('.superadmin-settings');
    if(toggle&&settings){
        toggle.addEventListener('click',function(){const open=settings.classList.toggle('open');toggle.setAttribute('aria-expanded',open?'true':'false')});
        document.addEventListener('click',function(event){if(!settings.contains(event.target)){settings.classList.remove('open');toggle.setAttribute('aria-expanded','false')}});
        toggle.addEventListener('keydown',function(event){if(event.key==='Escape'){settings.classList.remove('open');toggle.setAttribute('aria-expanded','false');toggle.focus()}});
    }
    const departmentToggle=sidebar.querySelector('.superadmin-department-toggle');
    const departments=sidebar.querySelector('.superadmin-departments');
    if(departmentToggle&&departments){
        departmentToggle.addEventListener('click',function(){const open=departments.classList.toggle('open');departmentToggle.setAttribute('aria-expanded',open?'true':'false')});
        document.addEventListener('click',function(event){if(!departments.contains(event.target)){departments.classList.remove('open');departmentToggle.setAttribute('aria-expanded','false')}});
        departmentToggle.addEventListener('keydown',function(event){if(event.key==='Escape'){departments.classList.remove('open');departmentToggle.setAttribute('aria-expanded','false');departmentToggle.focus()}});
    }
    const notificationToggle=sidebar.querySelector('#superadminNotificationToggle');
    const notificationPanel=sidebar.querySelector('#superadminNotificationPanel');
    if(notificationToggle&&notificationPanel){
        document.body.appendChild(notificationPanel);
        const notificationBadge=notificationToggle.querySelector('.superadmin-notification-badge');
        const notificationCount=notificationPanel.querySelector('#superadminNotificationCount');
        const geolocationNotifications=notificationPanel.querySelector('#superadminGeolocationNotifications');
        const notificationVersion=notificationToggle.dataset.notificationVersion||'none';
        const notificationStorageKey='ojtrack-superadmin-notifications-seen-count'+
            (notificationVersion==='none'?'':':'+notificationVersion);
        const baseNotificationCount=Number(notificationToggle.dataset.notificationCount||0);
        let currentNotificationCount=baseNotificationCount;
        let geolocationRefreshTimer=null;
        const positionNotificationPanel=function(){
            if(notificationPanel.hidden)return;
            const toggleRect=notificationToggle.getBoundingClientRect();
            const panelWidth=notificationPanel.offsetWidth;
            const panelHeight=notificationPanel.offsetHeight;
            const maxLeft=window.innerWidth-panelWidth-12;
            const left=Math.max(12,Math.min(toggleRect.left,maxLeft));
            const top=Math.max(12,Math.min(toggleRect.bottom+8,window.innerHeight-panelHeight-12));
            notificationPanel.style.left=left+'px';
            notificationPanel.style.top=top+'px';
        };
        sidebar.addEventListener('scroll',positionNotificationPanel);
        window.addEventListener('resize',positionNotificationPanel);
        const updateNotificationCount=function(activeCount){
            currentNotificationCount=baseNotificationCount+activeCount;
            notificationToggle.dataset.notificationCount=String(currentNotificationCount);
            notificationToggle.setAttribute('aria-label','Notifications: '+currentNotificationCount);
            if(notificationCount)notificationCount.textContent=currentNotificationCount+' alerts';
            if(notificationBadge){
                notificationBadge.textContent=currentNotificationCount>9?'9+':String(currentNotificationCount);
                notificationBadge.hidden=currentNotificationCount===0;
            }
            try{
                if(currentNotificationCount===0){
                    sessionStorage.removeItem(notificationStorageKey);
                }else if(sessionStorage.getItem(notificationStorageKey)===String(currentNotificationCount)&&notificationBadge){
                    notificationBadge.hidden=true;
                }
            }catch(error){
                console.warn('Unable to check viewed superadmin notifications:',error);
            }
        };
        const dismissNotificationBadge=function(){
            if(notificationBadge)notificationBadge.hidden=true;
            if(currentNotificationCount<=0)return;
            try{
                sessionStorage.setItem(notificationStorageKey,String(currentNotificationCount));
            }catch(error){
                console.warn('Unable to remember viewed superadmin notifications:',error);
            }
        };
        const loadGeolocationNotifications=async function(){
            if(!geolocationNotifications)return;
            try{
                const response=await fetch(
                    <?= json_encode($rootPrefix . 'admin/admin_intern_monitoring.php?api=dashboard_students') ?>+'&_='+Date.now(),
                    {cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json'}}
                );
                if(!response.ok)throw new Error('Location service returned HTTP '+response.status+'.');
                const payload=await response.json();
                if(!payload||payload.success!==true||!Array.isArray(payload.students))
                    throw new Error(payload&&payload.message?payload.message:'Unexpected location service response.');
                const activeStudents=payload.students.filter(function(student){
                    return student&&student.location_permission===true&&student.tracking_active===true;
                });
                updateNotificationCount(activeStudents.length);
                geolocationNotifications.replaceChildren();
                if(activeStudents.length===0){
                    const empty=document.createElement('div');
                    empty.className='superadmin-notification-empty';
                    empty.textContent='No students are actively sharing a location right now.';
                    geolocationNotifications.appendChild(empty);
                    return;
                }
                activeStudents.slice(0,5).forEach(function(student){
                    const item=document.createElement('a');
                    item.className='superadmin-notification-item';
                    item.href=<?= json_encode($rootPrefix . 'superadmin.php#studentTrackingMap') ?>;
                    const icon=document.createElement('i');
                    icon.className='fa-solid fa-location-dot';
                    icon.setAttribute('aria-hidden','true');
                    const copy=document.createElement('span');
                    copy.appendChild(document.createTextNode((student.name||'Student')+' is sharing a live location'));
                    const updated=document.createElement('small');
                    updated.textContent=student.last_location_update
                        ? 'Location updated '+student.last_location_update
                        : 'Location update time unavailable';
                    copy.appendChild(updated);
                    item.append(icon,copy);
                    geolocationNotifications.appendChild(item);
                });
                if(activeStudents.length>5){
                    const more=document.createElement('a');
                    more.className='superadmin-notification-item';
                    more.href=<?= json_encode($rootPrefix . 'superadmin.php#studentTrackingMap') ?>;
                    more.textContent='View all '+activeStudents.length+' active students';
                    geolocationNotifications.appendChild(more);
                }
            }catch(error){
                console.error('Unable to load geolocation notifications:',error);
                geolocationNotifications.innerHTML='<div class="superadmin-notification-empty">Unable to load active locations. Open Student Geolocation to retry.</div>';
            }
            positionNotificationPanel();
        };
        const stopGeolocationRefresh=function(){
            if(geolocationRefreshTimer!==null){
                window.clearInterval(geolocationRefreshTimer);
                geolocationRefreshTimer=null;
            }
        };
        notificationToggle.addEventListener('click',function(){
            const open=notificationToggle.getAttribute('aria-expanded')==='true';
            notificationToggle.setAttribute('aria-expanded',open?'false':'true');
            notificationPanel.hidden=open;
            if(open){
                stopGeolocationRefresh();
            }else{
                positionNotificationPanel();
                dismissNotificationBadge();
                loadGeolocationNotifications();
                geolocationRefreshTimer=window.setInterval(loadGeolocationNotifications,30000);
            }
        });
        notificationPanel.addEventListener('click',function(event){
            if(event.target.closest('.superadmin-notification-item'))
                dismissNotificationBadge();
        });
        document.addEventListener('click',function(event){if(!notificationToggle.contains(event.target)&&!notificationPanel.contains(event.target)){notificationToggle.setAttribute('aria-expanded','false');notificationPanel.hidden=true;stopGeolocationRefresh()}});
        notificationToggle.addEventListener('keydown',function(event){if(event.key==='Escape'){notificationToggle.setAttribute('aria-expanded','false');notificationPanel.hidden=true;stopGeolocationRefresh();notificationToggle.focus()}});
        notificationPanel.addEventListener('keydown',function(event){if(event.key==='Escape'){notificationToggle.setAttribute('aria-expanded','false');notificationPanel.hidden=true;stopGeolocationRefresh();notificationToggle.focus()}});
        loadGeolocationNotifications();
    }
})();
</script>
<script>
<?php readfile(__DIR__ . '/responsive.js'); ?>
</script>
