<?php

if (empty($_SESSION['adviser_notification_csrf_token'])) {
    $_SESSION['adviser_notification_csrf_token'] = bin2hex(random_bytes(32));
}
$adviserNotificationCsrfToken = (string)$_SESSION['adviser_notification_csrf_token'];
$currentPage = basename($_SERVER['PHP_SELF']);
$dashboardPage = (string)($_SESSION['adviser_dashboard'] ?? 'adviserpage.php');
$dashboardPageName = basename($dashboardPage);
$dashboardHref = basename(dirname((string)($_SERVER['PHP_SELF'] ?? ''))) === 'adviser'
    ? $dashboardPageName
    : $dashboardPage;
$adviserPathPrefix = basename(dirname((string)($_SERVER['PHP_SELF'] ?? ''))) === 'adviser'
    ? '../'
    : '';
$adviserPagePrefix = basename(dirname((string)($_SERVER['PHP_SELF'] ?? ''))) === 'adviser'
    ? ''
    : 'adviser/';
$adviserNotificationsUrl = $adviserPagePrefix . 'adviser_notifications.php';
$adviserLogoPath = $adviserPathPrefix . 'OJTRACK%20Student%20Tracking%20Logo.png';
$settingsPages = ['adviser_user_profile.php', 'adviser_activity_log.php'];
$settingsOpen = in_array($currentPage, $settingsPages, true);

?>

<style>
#adviser-sidebar{
    width:260px!important;height:100vh!important;position:fixed!important;inset:0 auto 0 0!important;z-index:2000!important;
    padding:22px 18px!important;overflow-y:auto!important;color:#fff!important;
    background:linear-gradient(180deg,#145214 0%,#1f7a1f 100%)!important;
    box-shadow:5px 0 22px rgba(0,0,0,.14)!important;
}
#adviser-sidebar::-webkit-scrollbar{width:7px}
#adviser-sidebar::-webkit-scrollbar-thumb{background:rgba(255,255,255,.28);border-radius:10px}
#adviser-sidebar .adviser-logo{display:flex;align-items:center;gap:12px;padding:4px 8px 24px;margin:0 0 18px;border-bottom:1px solid rgba(255,255,255,.18);border-radius:12px;color:#fff;text-decoration:none}
#adviser-sidebar .adviser-logo:focus-visible{outline:2px solid #d9fdd9;outline-offset:3px}
#adviser-sidebar .adviser-logo-image{width:54px;height:54px;flex:0 0 54px;object-fit:contain;padding:4px;border:1px solid rgba(255,255,255,.75);border-radius:13px;background:#fff;box-shadow:0 3px 10px rgba(0,0,0,.16);transition:transform .2s ease,box-shadow .2s ease}
#adviser-sidebar .adviser-logo:hover .adviser-logo-image{transform:scale(1.08);box-shadow:0 6px 16px rgba(0,0,0,.28)}
#adviser-sidebar .adviser-logo-text{font-size:18px;font-weight:800;letter-spacing:.8px}
#adviser-sidebar .adviser-logo-sub{margin-top:3px;color:rgba(255,255,255,.72);font-size:10px;font-weight:700;letter-spacing:.6px}
#adviser-sidebar .adviser-brand-row{display:flex;align-items:center;gap:8px;margin:0 0 18px;padding:4px 0 18px;border-bottom:1px solid rgba(255,255,255,.18)}
#adviser-sidebar .adviser-brand-row .adviser-logo{flex:1;min-width:0;margin:0;padding:0 4px;gap:8px;border:0}
#adviser-sidebar .adviser-brand-row .adviser-logo-image{width:48px;height:48px;flex-basis:48px}
#adviser-sidebar .adviser-brand-row .adviser-logo-text{font-size:16px}
#adviser-sidebar .adviser-brand-row .adviser-logo-sub{font-size:8px;letter-spacing:.35px}
#adviser-sidebar .adviser-notification-button{
    position:relative;display:grid;place-items:center;flex:0 0 36px;width:36px;height:40px;
    border:1px solid rgba(255,255,255,.34);border-radius:10px;color:#fff;background:rgba(255,255,255,.1);
    font:inherit;font-size:17px;cursor:pointer;transition:background .2s ease,transform .2s ease
}
#adviser-sidebar .adviser-notification-button:hover,
#adviser-sidebar .adviser-notification-button:focus-visible{background:rgba(255,255,255,.22);transform:translateY(-1px);outline:2px solid #d9fdd9;outline-offset:2px}
#adviser-sidebar .adviser-notification-badge{
    position:absolute;top:-7px;right:-7px;min-width:18px;height:18px;padding:0 4px;border:2px solid #145214;border-radius:20px;
    color:#fff;background:#dc2626;font-size:10px;font-weight:800;line-height:14px;text-align:center
}
#adviser-sidebar .adviser-notification-panel{
    position:fixed;z-index:3000;width:min(360px,calc(100vw - 24px));max-height:min(72vh,540px);overflow-y:auto;
    padding:14px;border:1px solid #d8e6d8;border-radius:14px;color:#1f2937;background:#fff;
    box-shadow:0 14px 40px rgba(0,0,0,.24)
}
#adviser-sidebar .adviser-notification-panel[hidden]{display:none}
#adviser-sidebar .adviser-notification-header{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:8px}
#adviser-sidebar .adviser-notification-header h2{color:#145214;font-size:15px}
#adviser-sidebar .adviser-notification-status{margin:0 0 8px;color:#64748b;font-size:12px;line-height:1.45}
#adviser-sidebar .adviser-notification-status.error{color:#b42318}
#adviser-sidebar .adviser-notification-list{display:flex;flex-direction:column;gap:7px;margin:0;padding:0;list-style:none}
#adviser-sidebar .adviser-notification-list a{display:block;padding:10px;border:1px solid #e5eee5;border-radius:9px;color:#334155;background:#f8fbf8;text-decoration:none}
#adviser-sidebar .adviser-notification-list a:hover,#adviser-sidebar .adviser-notification-list a:focus-visible{border-color:#86c98c;background:#eef8ef;outline:none}
#adviser-sidebar .adviser-notification-list a.is-read{border-color:#edf2ed;background:#fff}
#adviser-sidebar .adviser-notification-list a.is-read .adviser-notification-title{color:#64748b}
#adviser-sidebar .adviser-notification-title{display:flex;align-items:center;gap:7px;color:#145214;font-size:12px;font-weight:800}
#adviser-sidebar .adviser-notification-message{display:block;margin-top:4px;font-size:12px;line-height:1.45}
#adviser-sidebar .adviser-notification-time{display:block;margin-top:4px;color:#64748b;font-size:10px}
#adviser-sidebar .adviser-notification-footer{display:block;margin-top:10px;color:#17631c;font-size:12px;font-weight:800;text-align:center;text-decoration:none}
#adviser-sidebar .adviser-notification-footer:hover{text-decoration:underline}
#adviser-sidebar .adviser-nav{display:flex;flex-direction:column;gap:6px}
#adviser-sidebar .adviser-nav>a,#adviser-sidebar .adviser-settings-toggle{
    display:flex;align-items:center;gap:12px;width:100%;min-height:44px;padding:11px 14px;border:0;border-left:3px solid transparent;border-radius:10px;
    color:#fff;background:transparent;font:inherit;font-size:14px;font-weight:700;text-align:left;text-decoration:none;cursor:pointer;
    transition:background .2s ease,transform .2s ease,border-color .2s ease,box-shadow .2s ease
}
#adviser-sidebar .adviser-nav>a:hover,#adviser-sidebar .adviser-nav>a.active,#adviser-sidebar .adviser-settings-toggle:hover,#adviser-sidebar .adviser-settings.open>.adviser-settings-toggle{
    background:rgba(144,238,144,.16);border-left-color:#d9fdd9;transform:translateX(4px);box-shadow:0 5px 14px rgba(0,0,0,.1)
}
#adviser-sidebar .adviser-nav i,#adviser-sidebar .adviser-settings-toggle i{width:18px;text-align:center;font-size:15px}
#adviser-sidebar .adviser-settings{position:relative}
#adviser-sidebar .adviser-settings-arrow{margin-left:auto;font-size:16px;line-height:1;transition:transform .25s ease}
#adviser-sidebar .adviser-settings.open .adviser-settings-arrow{transform:rotate(180deg)}
#adviser-sidebar .adviser-settings-menu{display:flex;flex-direction:column;gap:4px;max-height:0;margin-left:16px;padding:0 0 0 14px;overflow:hidden;border-left:1px solid rgba(220,255,220,.4);opacity:0;transform:translateY(-5px);transition:max-height .28s ease,opacity .2s ease,transform .28s ease,padding .28s ease}
#adviser-sidebar .adviser-settings.open .adviser-settings-menu{max-height:120px;padding-top:6px;padding-bottom:6px;opacity:1;transform:translateY(0)}
#adviser-sidebar .adviser-settings-menu a{display:flex;align-items:center;gap:12px;min-height:38px;padding:9px 12px;border:1px solid transparent;border-radius:8px;color:rgba(255,255,255,.84);font-size:13px;font-weight:700;text-decoration:none;transition:background .2s ease,color .2s ease,transform .2s ease}
#adviser-sidebar .adviser-settings-menu a:hover{color:#fff;background:rgba(255,255,255,.13);transform:translateX(3px)}
#adviser-sidebar .adviser-settings-menu a.active{color:#145214;background:#d9fdd9;box-shadow:0 4px 12px rgba(0,0,0,.12)}
@media(max-width:900px){#adviser-sidebar{width:230px!important;padding:18px 14px!important}}
body:has(#adviser-sidebar) > .sidebar:not(#adviser-sidebar),body:has(#adviser-sidebar) > aside.sidebar:not(#adviser-sidebar){display:none!important}
<?php readfile(__DIR__ . '/../responsive.css'); ?>
</style>

<aside id="adviser-sidebar" aria-label="Adviser navigation">
    <div class="adviser-brand-row">
        <a class="adviser-logo" href="<?= htmlspecialchars($dashboardHref, ENT_QUOTES, 'UTF-8') ?>" aria-label="OJTRACK Adviser Dashboard">
            <img class="adviser-logo-image" src="<?= htmlspecialchars($adviserLogoPath, ENT_QUOTES, 'UTF-8') ?>" alt="OJTRACK Student Tracking Logo">
            <div><div class="adviser-logo-text">OJTRACK</div><div class="adviser-logo-sub">ADVISER MANAGEMENT</div></div>
        </a>
        <button
            type="button"
            class="adviser-notification-button"
            id="adviserNotificationButton"
            aria-label="Notifications"
            aria-expanded="false"
            aria-controls="adviserNotificationPanel"
            title="Notifications"
        >
            <i class="fa-solid fa-bell" aria-hidden="true"></i>
            <span class="adviser-notification-badge" id="adviserNotificationBadge" aria-live="polite" hidden>0</span>
        </button>
    </div>
    <section
        class="adviser-notification-panel"
        id="adviserNotificationPanel"
        aria-label="Adviser notifications"
        hidden
    >
        <div class="adviser-notification-header">
            <h2>Notifications</h2>
        </div>
        <p class="adviser-notification-status" id="adviserNotificationStatus" role="status" aria-live="polite">Loading notifications...</p>
        <ul class="adviser-notification-list" id="adviserNotificationList"></ul>
        <a class="adviser-notification-footer" href="<?= htmlspecialchars($adviserPagePrefix . 'adviser_documents.php', ENT_QUOTES, 'UTF-8') ?>">Open Student Documents</a>
    </section>

    <nav class="adviser-nav">
        <a href="<?= htmlspecialchars($dashboardHref, ENT_QUOTES, 'UTF-8') ?>" class="<?= $currentPage === $dashboardPageName ? 'active' : '' ?>"><i class="fa-solid fa-chart-line"></i><span>Dashboard</span></a>
        <a href="adviser_documents.php" class="<?= $currentPage === 'adviser_documents.php' ? 'active' : '' ?>"><i class="fa-solid fa-file-lines"></i><span>Student Documents</span></a>
        <a href="adviser_reports.php" class="<?= $currentPage === 'adviser_reports.php' ? 'active' : '' ?>"><i class="fa-solid fa-chart-pie" aria-hidden="true"></i><span>Reports</span></a>
        <div class="adviser-settings <?= $settingsOpen ? 'open' : '' ?>">
            <button class="adviser-settings-toggle" type="button" aria-expanded="<?= $settingsOpen ? 'true' : 'false' ?>">
                <i class="fa-solid fa-gear"></i><span>Settings</span><span class="adviser-settings-arrow">▾</span>
            </button>
            <div class="adviser-settings-menu">
                <a href="adviser_user_profile.php" class="<?= $currentPage === 'adviser_user_profile.php' ? 'active' : '' ?>"><i class="fa-solid fa-user"></i><span>Profile</span></a>
                <a href="adviser_activity_log.php" class="<?= $currentPage === 'adviser_activity_log.php' ? 'active' : '' ?>"><i class="fa-solid fa-clock-rotate-left"></i><span>Activity Log</span></a>
            </div>
        </div>

        <a href="adviserlogout.php"><i class="fa-solid fa-right-from-bracket"></i><span>Logout</span></a>
    </nav>
</aside>

<script>
(function(){
    const sidebar=document.getElementById('adviser-sidebar');
    if(!sidebar)return;
    const toggle=sidebar.querySelector('.adviser-settings-toggle');
    const settings=sidebar.querySelector('.adviser-settings');
    if(!toggle||!settings)return;
    toggle.addEventListener('click',function(){const open=settings.classList.toggle('open');toggle.setAttribute('aria-expanded',open?'true':'false')});
    document.addEventListener('click',function(event){if(!settings.contains(event.target)){settings.classList.remove('open');toggle.setAttribute('aria-expanded','false')}});
    toggle.addEventListener('keydown',function(event){if(event.key==='Enter'||event.key===' '){event.preventDefault();toggle.click()}if(event.key==='Escape'){settings.classList.remove('open');toggle.setAttribute('aria-expanded','false');toggle.focus()}});
})();
</script>
<script>
<?php readfile(__DIR__ . '/../responsive.js'); ?>
</script>
<script>
(function(){
    const sidebar=document.getElementById('adviser-sidebar');
    const button=document.getElementById('adviserNotificationButton');
    const badge=document.getElementById('adviserNotificationBadge');
    const panel=document.getElementById('adviserNotificationPanel');
    const status=document.getElementById('adviserNotificationStatus');
    const list=document.getElementById('adviserNotificationList');
    if(!sidebar||!button||!badge||!panel||!status||!list)return;

    const endpoint=<?= json_encode($adviserNotificationsUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const pagePrefix=<?= json_encode($adviserPagePrefix, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const csrfToken=<?= json_encode($adviserNotificationCsrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let isLoading=false;
    let isMarkingRead=false;
    let hasLoaded=false;
    let currentCount=0;

    function updateBadge(count){
        badge.textContent=count>99?'99+':String(count);
        badge.hidden=count===0;
        button.setAttribute('aria-label',count
            ?'Notifications, '+count+' updates'
            :'Notifications');
    }

    function formatNotificationDate(value){
        const date=new Date(value);
        if(Number.isNaN(date.getTime()))return 'Date and time unavailable';
        return new Intl.DateTimeFormat('en-PH',{
            year:'numeric',
            month:'short',
            day:'numeric',
            hour:'numeric',
            minute:'2-digit',
            hour12:true,
            timeZone:'Asia/Manila'
        }).format(date);
    }

    function renderNotifications(notifications){
        list.replaceChildren();
        if(notifications.length===0){
            const empty=document.createElement('li');
            empty.className='adviser-notification-status';
            empty.textContent='No notifications yet.';
            list.appendChild(empty);
            return;
        }

        notifications.forEach(function(notification){
            const item=document.createElement('li');
            const link=document.createElement('a');
            link.href=pagePrefix+(notification.href||'adviser_documents.php');
            if(notification.is_read)link.classList.add('is-read');
            const title=document.createElement('span');
            title.className='adviser-notification-title';
            const icon=document.createElement('i');
            const iconByType={
                company:'fa-solid fa-building-circle-check',
                documents_complete:'fa-solid fa-file-arrow-up',
                documents_approved:'fa-solid fa-file-circle-check',
                section_approved:'fa-solid fa-user-check',
                live_tracking:'fa-solid fa-location-dot',
                password_due:'fa-solid fa-lock',
                password_changed:'fa-solid fa-lock'
            };
            icon.className=iconByType[notification.type]||'fa-solid fa-bell';
            icon.setAttribute('aria-hidden','true');
            title.appendChild(icon);
            title.appendChild(document.createTextNode(notification.title||'Notification'));
            const message=document.createElement('span');
            message.className='adviser-notification-message';
            message.textContent=notification.message||'There is an item waiting for review.';
            link.appendChild(title);
            link.appendChild(message);

            const time=document.createElement('span');
            time.className='adviser-notification-time';
            time.textContent=formatNotificationDate(notification.created_at);
            link.appendChild(time);
            link.addEventListener('click',function(event){
                event.preventDefault();
                markNotificationRead(notification.id,link.href);
            });
            item.appendChild(link);
            list.appendChild(item);
        });
    }

    async function markNotificationRead(notificationId,destination){
        if(isMarkingRead)return;
        isMarkingRead=true;
        status.classList.remove('error');
        status.textContent='Marking notification as read...';
        try{
            const response=await fetch(endpoint,{
                method:'POST',
                credentials:'same-origin',
                cache:'no-store',
                headers:{
                    Accept:'application/json',
                    'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'
                },
                body:new URLSearchParams({
                    action:'mark_read',
                    notification_id:String(notificationId||''),
                    csrf_token:csrfToken
                })
            });
            let result;
            try{
                result=await response.json();
            }catch(parseError){
                throw new Error('The notification service returned an invalid response.');
            }
            if(!response.ok||!result.success||!Number.isFinite(Number(result.count))){
                throw new Error(result.message||'Unable to mark the notification as read.');
            }

            currentCount=Math.max(0,Number(result.count));
            updateBadge(currentCount);
            closePanel();
            window.location.assign(destination);
        }catch(error){
            status.classList.add('error');
            status.textContent=error.message||'Unable to mark the notification as read. Please try again.';
            console.error('Unable to mark adviser notification as read:',error);
        }finally{
            isMarkingRead=false;
        }
    }

    async function refreshNotifications(){
        if(isLoading||isMarkingRead)return;
        isLoading=true;
        try{
            const response=await fetch(endpoint+'?_='+Date.now(),{
                credentials:'same-origin',
                cache:'no-store',
                headers:{Accept:'application/json'}
            });
            let result;
            try{
                result=await response.json();
            }catch(parseError){
                throw new Error('The notification service returned an invalid response.');
            }
            if(!response.ok||!result.success||!Array.isArray(result.notifications)){
                throw new Error(result.message||'Unable to load adviser notifications.');
            }

            currentCount=Number(result.count)||0;
            updateBadge(currentCount);
            renderNotifications(result.notifications);
            status.classList.remove('error');
            status.textContent=!hasLoaded&&currentCount>0
                ?currentCount+' unread update'+(currentCount===1?'':'s')+' available.'
                :currentCount>0
                    ?currentCount+' unread notification'+(currentCount===1?'':'s')+'.'
                    :'You are all caught up.';
            hasLoaded=true;
        }catch(error){
            status.classList.add('error');
            status.textContent=error.message||'Unable to load notifications. Click the bell to retry.';
            console.error('Unable to load adviser notifications:',error);
        }finally{
            isLoading=false;
        }
    }

    function positionPanel(){
        const buttonRect=button.getBoundingClientRect();
        panel.style.left='12px';
        panel.style.top='12px';
        const panelWidth=panel.getBoundingClientRect().width;
        const panelHeight=panel.getBoundingClientRect().height;
        const left=Math.max(12,Math.min(buttonRect.left,window.innerWidth-panelWidth-12));
        const top=Math.max(12,Math.min(buttonRect.bottom+8,window.innerHeight-panelHeight-12));
        panel.style.left=left+'px';
        panel.style.top=top+'px';
    }

    function openPanel(){
        panel.hidden=false;
        button.setAttribute('aria-expanded','true');
        positionPanel();
        refreshNotifications();
    }

    function closePanel(){
        panel.hidden=true;
        button.setAttribute('aria-expanded','false');
    }

    button.addEventListener('click',function(){
        if(panel.hidden)openPanel();
        else closePanel();
    });
    document.addEventListener('click',function(event){
        if(!panel.hidden&&!panel.contains(event.target)&&!button.contains(event.target)){
            closePanel();
        }
    });
    document.addEventListener('keydown',function(event){
        if(event.key==='Escape'&&!panel.hidden){
            closePanel();
            button.focus();
        }
    });
    window.addEventListener('resize',function(){
        if(!panel.hidden)positionPanel();
    });

    refreshNotifications();
    window.setInterval(refreshNotifications,30000);
})();
</script>
