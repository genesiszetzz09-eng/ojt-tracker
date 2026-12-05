
<?php
session_start();
require_once __DIR__ . '/privacy_notice_helpers.php';

/*
|--------------------------------------------------------------------------
| OJTRACK LANDING PAGE
|--------------------------------------------------------------------------
| Student Internship Program Management System
| Based on the supplied CHED Memorandum Order No. 104, Series of 2017
|--------------------------------------------------------------------------
*/

$appName = "OJTRACK";
$appSubtitle = "Student Internship Program Management System";
$privacyNoticePath = __DIR__ . '/uploads/site_content/privacy_notice.json';
$privacyNotice = ojtrackDefaultPrivacyNotice();
try {
    $privacyNotice = ojtrackLoadPrivacyNotice($privacyNoticePath);
} catch (Throwable $e) {
    error_log('Unable to load the saved privacy notice: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= htmlspecialchars($appName) ?> | Student Internship Program</title>

    <meta name="description"
          content="OJTRACK - Web-Based Student Internship Program Management and Monitoring System">

    <style>
        :root {
            --primary: #145214;
            --primary-light: #1f7a1f;
            --primary-dark: #0d3b0d;
            --primary-soft: #eaf7ea;

            --dark: #102510;
            --text: #253525;
            --muted: #6d7c6d;

            --white: #ffffff;
            --bg: #f7fbf7;

            --border: rgba(20, 82, 20, 0.10);

            --shadow:
                0 20px 50px rgba(20, 82, 20, 0.10);

            --radius: 24px;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            scroll-behavior: smooth;
        }

        html {
            scroll-behavior: smooth;
        }

        body {
            font-family:
                Inter,
                "Segoe UI",
                Arial,
                sans-serif;

            background: var(--bg);
            color: var(--text);

            overflow-x: hidden;
        }

        body.menu-open {
            overflow: hidden;
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        button {
            font-family: inherit;
        }

        /* =========================================================
           NAVIGATION
        ========================================================= */

        .navbar {
            position: fixed;

            top: 18px;
            left: 50%;

            transform: translateX(-50%);

            width: min(
                1180px,
                calc(100% - 32px)
            );

            height: 72px;

            padding: 0 22px;

            display: flex;
            align-items: center;
            justify-content: space-between;

            background: rgba(
                255,
                255,
                255,
                0.88
            );

            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);

            border: 1px solid
                rgba(255, 255, 255, 0.8);

            box-shadow:
                0 15px 45px
                rgba(20, 82, 20, 0.10);

            border-radius: 22px;

            z-index: 1000;

            transition:
                top .3s ease,
                box-shadow .3s ease;
        }

        .navbar.scrolled {
            top: 10px;

            box-shadow:
                0 15px 40px
                rgba(20, 82, 20, 0.15);
        }

        /* =========================================================
           BRAND
        ========================================================= */

        .brand {
            display: flex;
            align-items: center;

            gap: 12px;

            font-weight: 800;

            color: var(--primary);

            letter-spacing: -.5px;
        }

        /*
        ---------------------------------------------------------
        TRACKING LOGO
        ---------------------------------------------------------
        */

        .brand-logo {
            width: 44px;
            height: 44px;

            display: grid;
            place-items: center;

            border-radius: 14px;

            background: #ffffff;

            box-shadow:
                0 6px 16px rgba(31, 122, 31, .16),
                inset 0 0 0 1px rgba(20, 82, 20, .08);

            position: relative;

            overflow: visible;
            flex: 0 0 auto;
            transition:
                transform .25s ease,
                box-shadow .25s ease;
        }

        .brand-logo::before {
            content: "";

            position: absolute;

            inset: -4px;

            border: 1px solid
                rgba(31, 122, 31, .18);

            border-radius: 17px;

            transition:
                inset .25s ease,
                border-color .25s ease;
        }

        .brand-logo img {
            width: 100%;
            height: 100%;
            display: block;
            object-fit: contain;
            border-radius: inherit;
            transition: transform .25s ease;
        }

        .brand:hover .brand-logo {
            transform: translateY(-2px) scale(1.04);
            box-shadow: 0 9px 20px rgba(31, 122, 31, .22);
        }

        .brand:hover .brand-logo::before {
            inset: -6px;
            border-color: rgba(31, 122, 31, .34);
        }

        .brand:hover .brand-logo img {
            transform: scale(1.04);
        }

        .brand-text {
            display: flex;

            flex-direction: column;

            line-height: 1.05;
        }

        .brand-name {
            font-size: 18px;

            font-weight: 850;
        }

        .brand-sub {
            font-size: 9px;

            color: var(--muted);

            letter-spacing: 1px;

            text-transform: uppercase;

            margin-top: 4px;
        }

        /* =========================================================
           NAV LINKS
        ========================================================= */

        .nav-links {
            display: flex;

            align-items: center;

            gap: 6px;
        }

        .nav-links a {
            position: relative;

            padding: 11px 15px;

            font-size: 13px;

            font-weight: 600;

            color: #506050;

            border-radius: 12px;

            transition: .25s ease;
        }

        .nav-links a:hover {
            color: var(--primary);

            background:
                var(--primary-soft);
        }

        .nav-links a.active-link {
            color: var(--primary);

            background:
                var(--primary-soft);
        }

        .nav-login {
            padding:
                11px 18px !important;

            background:
                var(--primary) !important;

            color:
                white !important;

            box-shadow:
                0 8px 18px
                rgba(20,82,20,.18);
        }

        .nav-login:hover {
            background:
                var(--primary-light) !important;

            transform:
                translateY(-2px);
        }

        /* =========================================================
           MOBILE MENU BUTTON
        ========================================================= */

        .menu-btn {
            display: none;

            width: 42px;
            height: 42px;

            border: none;

            background:
                var(--primary-soft);

            color:
                var(--primary);

            border-radius: 12px;

            font-size: 20px;

            cursor: pointer;

            transition: .25s ease;
        }

        .menu-btn:hover {
            transform: scale(1.05);
        }

        /* =========================================================
           HERO
        ========================================================= */

        .hero {
            min-height: 100vh;

            position: relative;

            display: flex;

            align-items: center;

            justify-content: center;

            padding:
                150px 25px
                100px;

            overflow: hidden;
        }

        .hero::before {
            content: "";

            position: absolute;

            width: 650px;
            height: 650px;

            border-radius: 50%;

            background:
                rgba(31,122,31,.08);

            filter: blur(2px);

            top: -280px;
            right: -180px;
        }

        .hero::after {
            content: "";

            position: absolute;

            width: 500px;
            height: 500px;

            border-radius: 50%;

            background:
                rgba(20,82,20,.05);

            bottom: -280px;
            left: -160px;
        }

        /* Decorative grid */

        .hero-grid {
            position: absolute;

            inset: 0;

            background-image:
                linear-gradient(
                    rgba(20,82,20,.025) 1px,
                    transparent 1px
                ),
                linear-gradient(
                    90deg,
                    rgba(20,82,20,.025) 1px,
                    transparent 1px
                );

            background-size:
                45px 45px;

            mask-image:
                linear-gradient(
                    to bottom,
                    black,
                    transparent
                );

            pointer-events: none;
        }

        .hero-content {
            position: relative;

            z-index: 5;

            max-width: 1000px;

            text-align: center;
        }

        .eyebrow {
            display: inline-flex;

            align-items: center;

            gap: 8px;

            padding:
                9px 15px;

            background:
                var(--primary-soft);

            border:
                1px solid
                rgba(20,82,20,.08);

            color:
                var(--primary);

            border-radius: 50px;

            font-size: 12px;

            font-weight: 700;

            margin-bottom: 25px;
        }

        .pulse {
            width: 7px;
            height: 7px;

            border-radius: 50%;

            background:
                #38a838;

            box-shadow:
                0 0 0 5px
                rgba(56,168,56,.12);

            animation:
                statusPulse 2s infinite;
        }

        @keyframes statusPulse {

            0% {
                box-shadow:
                    0 0 0 0
                    rgba(56,168,56,.25);
            }

            70% {
                box-shadow:
                    0 0 0 7px
                    rgba(56,168,56,0);
            }

            100% {
                box-shadow:
                    0 0 0 0
                    rgba(56,168,56,0);
            }
        }

        .hero h1 {
            font-size:
                clamp(
                    55px,
                    9vw,
                    110px
                );

            line-height: .9;

            letter-spacing: -7px;

            font-weight: 900;

            color:
                var(--dark);

            margin-bottom: 28px;
        }

        .hero h1 span {
            color:
                var(--primary);
        }

        .hero-description {
            max-width: 700px;

            margin: 0 auto;

            color:
                var(--muted);

            font-size: 17px;

            line-height: 1.8;
        }

        /* =========================================================
           GET STARTED BUTTON
        ========================================================= */

        .get-started-wrapper {
            display: flex;

            justify-content: center;

            margin-top: 42px;
        }

        .get-started {
            position: relative;

            min-width: 190px;

            padding:
                17px 30px;

            display: inline-flex;

            justify-content: center;

            align-items: center;

            gap: 12px;

            border: none;

            border-radius: 16px;

            background:
                var(--primary);

            color:
                white;

            font-size: 15px;

            font-weight: 800;

            cursor: pointer;

            box-shadow:
                0 15px 35px
                rgba(20,82,20,.25),

                0 0 0 8px
                rgba(20,82,20,.05);

            transition: .3s ease;

            overflow: hidden;
        }

        .get-started::before {
            content: "";

            position: absolute;

            top: 0;
            left: -100%;

            width: 100%;
            height: 100%;

            background:
                linear-gradient(
                    90deg,
                    transparent,
                    rgba(255,255,255,.20),
                    transparent
                );

            transition: .5s ease;
        }

        .get-started:hover::before {
            left: 100%;
        }

        .get-started:hover {
            transform:
                translateY(-5px);

            background:
                var(--primary-light);

            box-shadow:
                0 22px 45px
                rgba(20,82,20,.28),

                0 0 0 10px
                rgba(20,82,20,.06);
        }

        .arrow {
            font-size: 19px;

            transition:
                transform .3s ease;
        }

        .get-started:hover .arrow {
            transform:
                translateX(5px);
        }

        .hero-note {
            margin-top: 20px;

            color:
                #8b998b;

            font-size: 11px;
        }

        /* =========================================================
           FLOATING CARDS
        ========================================================= */

        .floating-card {
            position: absolute;

            background:
                rgba(
                    255,
                    255,
                    255,
                    .86
                );

            backdrop-filter:
                blur(14px);

            -webkit-backdrop-filter:
                blur(14px);

            border:
                1px solid
                rgba(20,82,20,.08);

            box-shadow:
                var(--shadow);

            border-radius:
                18px;

            padding:
                16px;

            z-index: 3;

            animation:
                floating 5s
                ease-in-out
                infinite;
        }

        .floating-card.one {
            top: 30%;
            left: 5%;
        }

        .floating-card.two {
            top: 55%;
            right: 5%;

            animation-delay:
                1.4s;
        }

        .floating-card.three {
            bottom: 10%;
            left: 13%;

            animation-delay:
                2.3s;
        }

        .floating-icon {
            width: 38px;
            height: 38px;

            display: grid;
            place-items: center;

            background:
                var(--primary-soft);

            color:
                var(--primary);

            border-radius: 11px;

            font-size: 17px;
        }

        .floating-card strong {
            display: block;

            margin-top: 9px;

            color:
                var(--dark);

            font-size: 12px;
        }

        .floating-card small {
            color:
                var(--muted);

            font-size: 10px;
        }

        @keyframes floating {

            0%,100% {
                transform:
                    translateY(0);
            }

            50% {
                transform:
                    translateY(-12px);
            }
        }

        /* =========================================================
           GENERAL SECTION
        ========================================================= */

        section {
            position: relative;

            padding:
                110px 25px;
        }

        .container {
            width:
                min(1120px, 100%);

            margin:
                auto;
        }

        .section-label {
            color:
                var(--primary);

            text-transform:
                uppercase;

            font-size: 11px;

            font-weight: 800;

            letter-spacing: 2px;

            margin-bottom: 13px;
        }

        .section-title {
            max-width: 700px;

            font-size:
                clamp(
                    34px,
                    5vw,
                    58px
                );

            line-height:
                1.05;

            letter-spacing:
                -2.5px;

            color:
                var(--dark);

            margin-bottom:
                18px;
        }

        .section-description {
            max-width: 700px;

            color:
                var(--muted);

            line-height:
                1.8;

            font-size: 15px;
        }

        /* =========================================================
           ABOUT
        ========================================================= */

        .overview {
            background:
                white;
        }

        .overview-grid {
            margin-top: 60px;

            display: grid;

            grid-template-columns:
                1.2fr .8fr;

            gap: 25px;
        }

        .main-card {
            min-height:
                360px;

            padding:
                38px;

            border-radius:
                var(--radius);

            background:
                linear-gradient(
                    145deg,
                    #123f12,
                    #1f7a1f
                );

            color:
                white;

            position:
                relative;

            overflow:
                hidden;
        }

        .main-card::after {
            content:
                "OJTRACK";

            position:
                absolute;

            right:
                -30px;

            bottom:
                -35px;

            font-size:
                90px;

            font-weight:
                900;

            opacity:
                .06;

            transform:
                rotate(-10deg);
        }

        .main-card .big-icon {
            width: 60px;
            height: 60px;

            display: grid;

            place-items: center;

            border-radius: 17px;

            background:
                rgba(255,255,255,.14);

            font-size: 27px;

            margin-bottom: 35px;
        }

        .main-card h3 {
            font-size:
                31px;

            letter-spacing:
                -1px;

            margin-bottom:
                15px;
        }

        .main-card p {
            max-width:
                620px;

            color:
                rgba(255,255,255,.76);

            line-height:
                1.8;

            font-size:
                14px;
        }

        .mini-grid {
            display:
                grid;

            grid-template-columns:
                1fr 1fr;

            gap:
                18px;
        }

        .mini-card {
            padding:
                25px;

            background:
                var(--bg);

            border:
                1px solid
                var(--border);

            border-radius:
                20px;

            transition:
                .3s ease;
        }

        .mini-card:hover {
            transform:
                translateY(-7px);

            box-shadow:
                var(--shadow);

            background:
                white;
        }

        .mini-card .icon {
            width:
                44px;

            height:
                44px;

            display:
                grid;

            place-items:
                center;

            border-radius:
                13px;

            background:
                white;

            color:
                var(--primary);

            font-size:
                18px;

            margin-bottom:
                25px;

            box-shadow:
                0 7px 20px
                rgba(20,82,20,.07);
        }

        .mini-card h4 {
            color:
                var(--dark);

            margin-bottom:
                8px;

            font-size:
                15px;
        }

        .mini-card p {
            color:
                var(--muted);

            font-size:
                12px;

            line-height:
                1.65;
        }

        /* =========================================================
           OBJECTIVES
        ========================================================= */

        .objectives {
            background:
                var(--bg);
        }

        .objective-grid {
            margin-top:
                55px;

            display:
                grid;

            grid-template-columns:
                repeat(3, 1fr);

            gap:
                20px;
        }

        .objective-card {
            background:
                white;

            border:
                1px solid
                var(--border);

            border-radius:
                22px;

            padding:
                30px;

            transition:
                .3s ease;
        }

        .objective-card:hover {
            transform:
                translateY(-8px);

            box-shadow:
                var(--shadow);
        }

        .number {
            font-size:
                12px;

            color:
                var(--primary);

            font-weight:
                900;

            margin-bottom:
                35px;
        }

        .objective-card h3 {
            color:
                var(--dark);

            font-size:
                19px;

            margin-bottom:
                12px;
        }

        .objective-card p {
            color:
                var(--muted);

            font-size:
                13px;

            line-height:
                1.75;
        }

        /* =========================================================
           PARTICIPANTS
        ========================================================= */

        .participants {
            background:
                white;
        }

        .people-grid {
            margin-top:
                55px;

            display:
                grid;

            grid-template-columns:
                repeat(4, 1fr);

            gap:
                18px;
        }

        .person-card {
            padding:
                28px 22px;

            border-radius:
                21px;

            border:
                1px solid
                var(--border);

            background:
                var(--bg);

            transition:
                .3s ease;
        }

        .person-card:hover {
            transform:
                translateY(-7px);

            background:
                white;

            box-shadow:
                var(--shadow);
        }

        .person-number {
            width:
                40px;

            height:
                40px;

            display:
                grid;

            place-items:
                center;

            background:
                var(--primary);

            color:
                white;

            border-radius:
                12px;

            font-weight:
                800;

            font-size:
                13px;

            margin-bottom:
                25px;
        }

        .person-card h3 {
            font-size:
                17px;

            color:
                var(--dark);

            margin-bottom:
                10px;
        }

        .person-card p {
            color:
                var(--muted);

            font-size:
                12px;

            line-height:
                1.7;
        }

        /* =========================================================
           PROCESS
        ========================================================= */

        .process {
            background:
                var(--dark);

            color:
                white;
        }

        .process .section-title {
            color:
                white;
        }

        .process .section-label {
            color:
                #9bd49b;
        }

        .process .section-description {
            color:
                rgba(255,255,255,.62);
        }

        .process-line {
            margin-top:
                65px;

            display:
                grid;

            grid-template-columns:
                repeat(5, 1fr);

            gap:
                10px;
        }

        .step {
            position:
                relative;

            padding:
                28px 20px;

            border:
                1px solid
                rgba(255,255,255,.10);

            background:
                rgba(255,255,255,.04);

            border-radius:
                19px;

            transition:
                .3s ease;
        }

        .step:hover {
            background:
                rgba(255,255,255,.08);

            transform:
                translateY(-7px);
        }

        .step-number {
            color:
                #9bd49b;

            font-size:
                11px;

            font-weight:
                900;

            letter-spacing:
                1px;

            margin-bottom:
                35px;
        }

        .step h3 {
            font-size:
                16px;

            margin-bottom:
                9px;
        }

        .step p {
            color:
                rgba(255,255,255,.57);

            font-size:
                11px;

            line-height:
                1.7;
        }

        /* =========================================================
           RESPONSIBILITIES
        ========================================================= */

        .responsibilities {
            background:
                var(--bg);
        }

        .responsibility-layout {
            margin-top:
                55px;

            display:
                grid;

            grid-template-columns:
                .8fr 1.2fr;

            gap:
                25px;
        }

        .side-panel {
            padding:
                35px;

            background:
                var(--primary);

            color:
                white;

            border-radius:
                var(--radius);
        }

        .side-panel h3 {
            font-size:
                28px;

            letter-spacing:
                -1px;

            margin-bottom:
                15px;
        }

        .side-panel p {
            color:
                rgba(255,255,255,.70);

            font-size:
                13px;

            line-height:
                1.8;
        }

        .responsibility-list {
            display:
                flex;

            flex-direction:
                column;

            gap:
                12px;
        }

        .responsibility-item {
            display:
                flex;

            align-items:
                flex-start;

            gap:
                17px;

            padding:
                19px;

            background:
                white;

            border:
                1px solid
                var(--border);

            border-radius:
                17px;

            transition:
                .25s ease;
        }

        .responsibility-item:hover {
            transform:
                translateX(6px);

            box-shadow:
                0 10px 25px
                rgba(20,82,20,.07);
        }

        .check {
            flex-shrink:
                0;

            width:
                28px;

            height:
                28px;

            display:
                grid;

            place-items:
                center;

            background:
                var(--primary-soft);

            color:
                var(--primary);

            border-radius:
                9px;

            font-weight:
                900;
        }

        .responsibility-item h4 {
            font-size:
                13px;

            color:
                var(--dark);

            margin-bottom:
                4px;
        }

        .responsibility-item p {
            font-size:
                11px;

            color:
                var(--muted);

            line-height:
                1.6;
        }

        /* =========================================================
           MONITORING
        ========================================================= */

        .monitoring {
            background:
                white;
        }

        .monitoring-box {
            margin-top:
                55px;

            padding:
                50px;

            border-radius:
                30px;

            background:
                radial-gradient(
                    circle at 90% 10%,
                    rgba(31,122,31,.12),
                    transparent 30%
                ),

                var(--bg);

            border:
                1px solid
                var(--border);
        }

        .monitoring-box h3 {
            font-size:
                24px;

            color:
                var(--dark);
        }

        .monitoring-grid {
            display:
                grid;

            grid-template-columns:
                repeat(3,1fr);

            gap:
                18px;

            margin-top:
                35px;
        }

        .privacy-notice {
            margin-top: 18px;
            padding: 25px;
            background: white;
            border-radius: 18px;
            border: 1px solid var(--border);
            transition: .25s ease;
            scroll-margin-top: 100px;
        }

        .privacy-notice:hover {
            transform: translateY(-5px);
            box-shadow: 0 12px 30px rgba(20,82,20,.08);
        }

        .privacy-notice:focus {
            outline: 3px solid var(--primary-light);
            outline-offset: 4px;
        }

        .privacy-notice-header {
            display: flex;
            align-items: flex-start;
            gap: 14px;
        }

        .privacy-notice-icon {
            position: relative;
            display: grid;
            flex: 0 0 44px;
            width: 44px;
            height: 44px;
            place-items: center;
            border-radius: 14px;
            color: var(--primary);
            background: var(--primary-soft);
            font-size: 19px;
            text-decoration: none;
            cursor: pointer;
            transition: color .2s ease, background .2s ease, transform .2s ease, box-shadow .2s ease;
        }

        .privacy-notice .privacy-notice-icon:hover {
            color: white;
            background: var(--primary);
            transform: translateY(-3px) rotate(-5deg);
            box-shadow: 0 8px 18px rgba(20,82,20,.2);
        }

        .privacy-notice .privacy-notice-icon:active {
            transform: scale(.94);
        }

        .privacy-notice .privacy-notice-icon:focus-visible {
            outline: 3px solid var(--primary-light);
            outline-offset: 3px;
        }

        .privacy-notice-icon svg {
            width: 23px;
            height: 23px;
            transition: transform .2s ease;
        }

        .privacy-notice .privacy-notice-icon:hover svg {
            transform: scale(1.12) rotate(10deg);
        }

        .privacy-notice-heading {
            flex: 1;
            min-width: 0;
        }

        .privacy-notice h2 {
            margin: 0;
            color: var(--primary);
            font-size: clamp(17px, 2vw, 21px);
            line-height: 1.4;
        }

        .privacy-notice-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin-top: 8px;
            padding: 5px 9px;
            border-radius: 20px;
            color: var(--primary-dark);
            background: var(--primary-soft);
            font-size: 11px;
            font-weight: 800;
        }

        .privacy-notice-content {
            padding-top: 13px;
        }

        .privacy-notice p,
        .privacy-notice li {
            color: var(--muted);
            font-size: 13px;
            line-height: 1.75;
        }

        .privacy-notice p {
            margin: 0 0 12px;
        }

        .privacy-notice .privacy-notice-lead {
            color: var(--text);
            font-size: 14px;
        }

        .privacy-notice ul {
            display: grid;
            gap: 8px;
            margin: 14px 0;
            padding-left: 20px;
        }

        .privacy-notice strong {
            color: var(--text);
        }

        .privacy-notice a {
            color: var(--primary);
            font-weight: 700;
            text-decoration: underline;
            text-underline-offset: 3px;
        }

        .privacy-rights-label {
            display: inline-block;
            margin-top: 2px;
            color: var(--primary);
            font-size: 12px;
            font-weight: 700;
        }

        .privacy-notice a:focus-visible {
            outline: 2px solid var(--primary-light);
            outline-offset: 3px;
        }

        .monitor-item {
            padding:
                25px;

            background:
                white;

            border-radius:
                18px;

            border:
                1px solid
                var(--border);

            transition:
                .25s ease;
        }

        .monitor-item:hover {
            transform:
                translateY(-5px);

            box-shadow:
                0 12px 30px
                rgba(20,82,20,.08);
        }

        .monitor-item strong {
            display:
                block;

            color:
                var(--dark);

            font-size:
                14px;

            margin-bottom:
                8px;
        }

        .monitor-item span {
            font-size:
                12px;

            color:
                var(--muted);

            line-height:
                1.6;
        }

        /* =========================================================
           CTA
        ========================================================= */

        .cta {
            background:
                var(--bg);

            padding-top:
                70px;

            padding-bottom:
                110px;
        }

        .cta-box {
            text-align:
                center;

            padding:
                80px 30px;

            border-radius:
                32px;

            background:
                linear-gradient(
                    135deg,
                    #123f12,
                    #1f7a1f
                );

            color:
                white;

            position:
                relative;

            overflow:
                hidden;
        }

        .cta-box::before,
        .cta-box::after {
            content:
                "";

            position:
                absolute;

            border:
                1px solid
                rgba(255,255,255,.12);

            border-radius:
                50%;
        }

        .cta-box::before {
            width:
                350px;

            height:
                350px;

            top:
                -200px;

            left:
                -100px;
        }

        .cta-box::after {
            width:
                450px;

            height:
                450px;

            right:
                -180px;

            bottom:
                -280px;
        }

        .cta-box > * {
            position:
                relative;

            z-index:
                2;
        }

        .cta-box h2 {
            font-size:
                clamp(
                    35px,
                    5vw,
                    60px
                );

            line-height:
                1;

            letter-spacing:
                -3px;

            margin-bottom:
                18px;
        }

        .cta-box p {
            max-width:
                620px;

            margin:
                auto;

            color:
                rgba(255,255,255,.70);

            font-size:
                14px;

            line-height:
                1.8;
        }

        .cta-button {
            margin-top:
                30px;

            display:
                inline-flex;

            align-items:
                center;

            gap:
                10px;

            padding:
                15px 25px;

            border-radius:
                14px;

            background:
                white;

            color:
                var(--primary);

            font-size:
                13px;

            font-weight:
                800;

            transition:
                .3s ease;
        }

        .cta-button:hover {
            transform:
                translateY(-4px);

            box-shadow:
                0 15px 35px
                rgba(0,0,0,.18);
        }

        /* =========================================================
           FOOTER
        ========================================================= */

        footer {
            background:
                #0d220d;

            color:
                white;

            padding:
                35px 25px;
        }

        .footer-inner {
            width:
                min(1120px,100%);

            margin:
                auto;

            display:
                flex;

            align-items:
                center;

            justify-content:
                space-between;

            gap:
                20px;
        }

        .footer-brand {
            font-weight:
                800;

            color:
                white;
        }

        .footer-text {
            font-size:
                11px;

            color:
                rgba(255,255,255,.45);

            margin-top:
                5px;
        }

        .footer-link {
            font-size:
                11px;

            color:
                rgba(255,255,255,.45);

            text-align:
                right;
        }

        /* =========================================================
           SCROLL REVEAL
        ========================================================= */

        .reveal {
            opacity:
                0;

            transform:
                translateY(35px);

            transition:
                opacity .7s ease,
                transform .7s ease;
        }

        .reveal.show {
            opacity:
                1;

            transform:
                translateY(0);
        }

        /* =========================================================
           SCROLL TO TOP
        ========================================================= */

        .scroll-top {
            position:
                fixed;

            right:
                25px;

            bottom:
                25px;

            width:
                45px;

            height:
                45px;

            display:
                grid;

            place-items:
                center;

            border:
                none;

            border-radius:
                14px;

            background:
                var(--primary);

            color:
                white;

            font-size:
                18px;

            cursor:
                pointer;

            opacity:
                0;

            visibility:
                hidden;

            transform:
                translateY(10px);

            transition:
                .3s ease;

            box-shadow:
                0 10px 25px
                rgba(20,82,20,.20);

            z-index:
                900;
        }

        .scroll-top.visible {
            opacity:
                1;

            visibility:
                visible;

            transform:
                translateY(0);
        }

        .scroll-top:hover {
            background:
                var(--primary-light);

            transform:
                translateY(-4px);
        }

        /* =========================================================
           RESPONSIVE
        ========================================================= */

        @media(max-width: 1000px) {

            .people-grid {
                grid-template-columns:
                    1fr 1fr;
            }

            .process-line {
                grid-template-columns:
                    1fr 1fr;
            }
        }

        @media(max-width: 900px) {

            .nav-links {
                display:
                    none;

                position:
                    absolute;

                top:
                    82px;

                left:
                    0;

                right:
                    0;

                padding:
                    15px;

                flex-direction:
                    column;

                background:
                    white;

                border-radius:
                    18px;

                box-shadow:
                    var(--shadow);
            }

            .nav-links.active {
                display:
                    flex;
            }

            .nav-links a {
                width:
                    100%;

                text-align:
                    center;
            }

            .menu-btn {
                display:
                    block;
            }

            .floating-card {
                display:
                    none;
            }

            .overview-grid,
            .responsibility-layout {
                grid-template-columns:
                    1fr;
            }

            .objective-grid {
                grid-template-columns:
                    1fr 1fr;
            }

            .monitoring-grid {
                grid-template-columns:
                    1fr 1fr;
            }
        }

        @media(max-width: 600px) {

            .navbar {
                top:
                    10px;

                width:
                    calc(100% - 20px);
            }

            .navbar.scrolled {
                top:
                    7px;
            }

            .brand-logo {
                width: 38px;
                height: 38px;
            }

            .hero {
                padding-top:
                    130px;
            }

            .hero h1 {
                font-size:
                    64px;

                letter-spacing:
                    -4px;
            }

            .hero-description {
                font-size:
                    14px;
            }

            section {
                padding:
                    80px 18px;
            }

            .objective-grid,
            .people-grid,
            .monitoring-grid,
            .process-line,
            .mini-grid {
                grid-template-columns:
                    1fr;
            }

            .main-card {
                padding:
                    28px;
            }

            .monitoring-box {
                padding:
                    28px;
            }

            .cta-box {
                padding:
                    65px 22px;
            }

            .footer-inner {
                flex-direction:
                    column;

                align-items:
                    flex-start;
            }

            .footer-link {
                text-align:
                    left;
            }

            .scroll-top {
                right:
                    18px;

                bottom:
                    18px;
            }
        }

        /* =========================================================
           REDUCED MOTION
        ========================================================= */

        @media(prefers-reduced-motion: reduce) {

            *,
            *::before,
            *::after {
                scroll-behavior:
                    auto !important;

                animation:
                    none !important;

                transition:
                    none !important;
            }

            .reveal {
                opacity:
                    1;

                transform:
                    none;
            }
        }
    </style>
</head>

<body>

<!-- =========================================================
     NAVIGATION
========================================================= -->

<nav class="navbar" id="navbar">

    <a href="#home" class="brand">

        <!-- OJTRACK STUDENT TRACKING LOGO -->
        <div class="brand-logo">
            <img
                src="OJTRACK Student Tracking Logo.png"
                alt="OJTRACK Student Tracking"
            >
        </div>

        <div class="brand-text">

            <span class="brand-name">
                OJTRACK
            </span>

            <span class="brand-sub">
                Internship Management
            </span>

        </div>

    </a>


    <div class="nav-links" id="navLinks">

        <a href="#about">
            About
        </a>

        <a href="#objectives">
            Objectives
        </a>

        <a href="#participants">
            Participants
        </a>

        <a href="#process">
            Process
        </a>

        <a href="#monitoring">
            Monitoring
        </a>

        <!-- CHANGE THIS IF YOUR LOGIN FILE HAS A DIFFERENT NAME -->
        <a
            href="main_login.php"
            class="nav-login"
        >
            Login
        </a>

    </div>


    <button
        class="menu-btn"
        id="menuBtn"
        type="button"
        aria-label="Open navigation"
    >
        ☰
    </button>

</nav>


<!-- =========================================================
     HERO
========================================================= -->

<section
    class="hero"
    id="home"
>

    <div class="hero-grid"></div>


    <!-- Floating Card 1 -->

    <div class="floating-card one">

        <div class="floating-icon">
            ✓
        </div>

        <strong>
            Internship Ready
        </strong>

        <small>
            Requirements & preparation
        </small>

    </div>


    <!-- Floating Card 2 -->

    <div class="floating-card two">

        <div class="floating-icon">
            ⌖
        </div>

        <strong>
            Location Monitoring
        </strong>

        <small>
            Internship progress
        </small>

    </div>


    <!-- Floating Card 3 -->

    <div class="floating-card three">

        <div class="floating-icon">
            ↗
        </div>

        <strong>
            Industry Linkage
        </strong>

        <small>
            HEI + HTE collaboration
        </small>

    </div>


    <div class="hero-content reveal">

        <div class="eyebrow">

            <span class="pulse"></span>

            CHED SIPP GUIDELINES

        </div>


        <h1>

            Your OJT<br>

            <span>
                Tracker
            </span>

        </h1>


        <p class="hero-description">

            OJTRACK is a modern web-based student internship
            management platform designed to organize internship
            requirements, preparation, deployment, monitoring,
            and evaluation.

        </p>


        <!-- CENTER GET STARTED BUTTON -->

        <div class="get-started-wrapper">

            <a
                href="#about"
                class="get-started"
            >

                Get Started

                <span class="arrow">
                    →
                </span>

            </a>

        </div>


        <p class="hero-note">

            Revised Guidelines for Student Internship Program
            in the Philippines

        </p>

    </div>

</section>


<!-- =========================================================
     ABOUT
========================================================= -->

<section
    class="overview"
    id="about"
>

    <div class="container">

        <div class="reveal">

            <div class="section-label">
                01 / Overview
            </div>

            <h2 class="section-title">

                Internship should connect
                learning with actual work.

            </h2>

            <p class="section-description">

                The Student Internship Program provides students
                with opportunities to complement formal learning
                with practical knowledge, skills, desirable
                attitudes, and hands-on experience in a workplace
                setting.

            </p>

        </div>


        <div class="overview-grid reveal">

            <div class="main-card">

                <div class="big-icon">
                    ✦
                </div>

                <h3>
                    Student Internship Program
                </h3>

                <p>

                    OJTRACK provides a centralized digital
                    environment for organizing internship
                    preparation, requirements, deployment,
                    monitoring, and evaluation.

                    The system is designed around the internship
                    workflow and the coordination between students,
                    higher education institutions, and Host Training
                    Establishments.

                </p>

            </div>


            <div class="mini-grid">

                <div class="mini-card">

                    <div class="icon">
                        ◎
                    </div>

                    <h4>
                        Practical Learning
                    </h4>

                    <p>

                        Apply knowledge and skills acquired through
                        formal education to an actual workplace
                        environment.

                    </p>

                </div>


                <div class="mini-card">

                    <div class="icon">
                        ⇄
                    </div>

                    <h4>
                        Industry Linkage
                    </h4>

                    <p>

                        Support collaboration between the higher
                        education institution and Host Training
                        Establishments.

                    </p>

                </div>


                <div class="mini-card">

                    <div class="icon">
                        ↗
                    </div>

                    <h4>
                        Career Development
                    </h4>

                    <p>

                        Provide students with practical exposure
                        and opportunities to develop professional
                        work-related skills.

                    </p>

                </div>


                <div class="mini-card">

                    <div class="icon">
                        ♢
                    </div>

                    <h4>
                        Student Welfare
                    </h4>

                    <p>

                        Support a quality internship experience
                        while considering student safety and
                        well-being.

                    </p>

                </div>

            </div>

        </div>

    </div>

</section>


<!-- =========================================================
     OBJECTIVES
========================================================= -->

<section
    class="objectives"
    id="objectives"
>

    <div class="container">

        <div class="reveal">

            <div class="section-label">
                02 / Objectives
            </div>

            <h2 class="section-title">

                What the internship
                program aims to achieve.

            </h2>

            <p class="section-description">

                The internship program provides opportunities for
                students to gain practical experience and supports
                coordination between academic institutions and
                industry partners.

            </p>

        </div>


        <div class="objective-grid">

            <div class="objective-card reveal">

                <div class="number">
                    01 — LINKAGE
                </div>

                <h3>
                    Strengthen Academe-Industry Linkage
                </h3>

                <p>

                    Promote collaboration between higher education
                    institutions and Host Training Establishments
                    in implementing student internship activities.

                </p>

            </div>


            <div class="objective-card reveal">

                <div class="number">
                    02 — LEARNING
                </div>

                <h3>
                    Apply Classroom Learning
                </h3>

                <p>

                    Provide student interns with opportunities to
                    apply relevant knowledge and skills in actual
                    workplace situations.

                </p>

            </div>


            <div class="objective-card reveal">

                <div class="number">
                    03 — SKILLS
                </div>

                <h3>
                    Develop Professional Skills
                </h3>

                <p>

                    Help develop communication, interpersonal,
                    professional, and work-related skills through
                    practical experience.

                </p>

            </div>

        </div>

    </div>

</section>


<!-- =========================================================
     PARTICIPANTS
========================================================= -->

<section
    class="participants"
    id="participants"
>

    <div class="container">

        <div class="reveal">

            <div class="section-label">
                03 / Participants
            </div>

            <h2 class="section-title">

                An internship ecosystem
                built around collaboration.

            </h2>

            <p class="section-description">

                Successful internship implementation requires
                coordination between the higher education institution,
                student intern, Host Training Establishment, and
                designated internship personnel.

            </p>

        </div>


        <div class="people-grid">

            <div class="person-card reveal">

                <div class="person-number">
                    01
                </div>

                <h3>
                    Higher Education Institution
                </h3>

                <p>

                    Responsible for coordinating and implementing
                    the internship program, including student
                    preparation, placement, monitoring, and
                    evaluation.

                </p>

            </div>


            <div class="person-card reveal">

                <div class="person-number">
                    02
                </div>

                <h3>
                    SIPP Coordinator
                </h3>

                <p>

                    Coordinates internship implementation,
                    monitoring, evaluation, student concerns,
                    and communication with participating
                    establishments.

                </p>

            </div>


            <div class="person-card reveal">

                <div class="person-number">
                    03
                </div>

                <h3>
                    Student Intern
                </h3>

                <p>

                    Completes internship requirements, follows
                    applicable policies and agreements, performs
                    assigned activities, and completes the required
                    internship period.

                </p>

            </div>


            <div class="person-card reveal">

                <div class="person-number">
                    04
                </div>

                <h3>
                    Host Training Establishment
                </h3>

                <p>

                    Provides the workplace environment, supervision,
                    mentoring, practical training, and evaluation
                    required for the student's internship.

                </p>

            </div>

        </div>

    </div>

</section>


<!-- =========================================================
     PROCESS
========================================================= -->

<section
    class="process"
    id="process"
>

    <div class="container">

        <div class="reveal">

            <div class="section-label">
                04 / Internship Flow
            </div>

            <h2 class="section-title">

                From preparation
                to completion.

            </h2>

            <p class="section-description">

                OJTRACK organizes the internship workflow into
                a centralized digital process supporting preparation,
                review, deployment, monitoring, and evaluation.

            </p>

        </div>


        <div class="process-line">

            <div class="step reveal">

                <div class="step-number">
                    STEP 01
                </div>

                <h3>
                    Prepare
                </h3>

                <p>

                    Student prepares and submits the necessary
                    internship requirements.

                </p>

            </div>


            <div class="step reveal">

                <div class="step-number">
                    STEP 02
                </div>

                <h3>
                    Review
                </h3>

                <p>

                    Authorized personnel review student
                    requirements and internship readiness.

                </p>

            </div>


            <div class="step reveal">

                <div class="step-number">
                    STEP 03
                </div>

                <h3>
                    Deploy
                </h3>

                <p>

                    The student proceeds to the approved Host
                    Training Establishment.

                </p>

            </div>


            <div class="step reveal">

                <div class="step-number">
                    STEP 04
                </div>

                <h3>
                    Monitor
                </h3>

                <p>

                    Internship progress and student concerns
                    can be monitored by authorized personnel.

                </p>

            </div>


            <div class="step reveal">

                <div class="step-number">
                    STEP 05
                </div>

                <h3>
                    Evaluate
                </h3>

                <p>

                    Internship performance and implementation
                    are evaluated after the internship.

                </p>

            </div>

        </div>

    </div>

</section>


<!-- =========================================================
     RESPONSIBILITIES
========================================================= -->

<section class="responsibilities">

    <div class="container">

        <div class="reveal">

            <div class="section-label">
                05 / Responsibilities
            </div>

            <h2 class="section-title">

                Clear responsibilities
                create better coordination.

            </h2>

        </div>


        <div class="responsibility-layout">

            <div class="side-panel reveal">

                <h3>
                    Student Intern
                </h3>

                <p>

                    Student interns participate in the internship
                    program and are expected to comply with
                    applicable requirements, agreements, workplace
                    rules, and assigned activities.

                </p>

            </div>


            <div class="responsibility-list">

                <div class="responsibility-item reveal">

                    <div class="check">
                        ✓
                    </div>

                    <div>

                        <h4>
                            Complete required documents
                        </h4>

                        <p>

                            Submit the documents required for
                            participation in the internship program.

                        </p>

                    </div>

                </div>


                <div class="responsibility-item reveal">

                    <div class="check">
                        ✓
                    </div>

                    <div>

                        <h4>
                            Follow the internship agreement
                        </h4>

                        <p>

                            Observe the provisions of the agreement,
                            institutional policies, HTE rules,
                            and applicable guidelines.

                        </p>

                    </div>

                </div>


                <div class="responsibility-item reveal">

                    <div class="check">
                        ✓
                    </div>

                    <div>

                        <h4>
                            Follow the internship plan
                        </h4>

                        <p>

                            Perform the activities and tasks
                            identified in the approved internship
                            plan.

                        </p>

                    </div>

                </div>


                <div class="responsibility-item reveal">

                    <div class="check">
                        ✓
                    </div>

                    <div>

                        <h4>
                            Maintain confidentiality
                        </h4>

                        <p>

                            Protect confidential information and
                            business information when required
                            by the internship setting.

                        </p>

                    </div>

                </div>


                <div class="responsibility-item reveal">

                    <div class="check">
                        ✓
                    </div>

                    <div>

                        <h4>
                            Complete the internship
                        </h4>

                        <p>

                            Complete the prescribed internship
                            duration and participate in required
                            evaluation activities.

                        </p>

                    </div>

                </div>

            </div>

        </div>

    </div>

</section>


<!-- =========================================================
     MONITORING
========================================================= -->

<section
    class="monitoring"
    id="monitoring"
>

    <div class="container">

        <div class="reveal">

            <div class="section-label">
                06 / Monitoring & Evaluation
            </div>

            <h2 class="section-title">

                Visibility from deployment
                to completion.

            </h2>

            <p class="section-description">

                Monitoring and evaluation help support the
                implementation of the internship program,
                coordination between participants, and
                assessment of student performance.

            </p>

        </div>


        <div class="monitoring-box reveal">

            <h3>
                OJTRACK Monitoring Concept
            </h3>


            <div class="monitoring-grid">

                <div class="monitor-item">

                    <strong>
                        Student Monitoring
                    </strong>

                    <span>

                        Authorized personnel can monitor internship
                        progress and attend to student concerns.

                    </span>

                </div>


                <div class="monitor-item">

                    <strong>
                        HTE Coordination
                    </strong>

                    <span>

                        Supports communication and coordination
                        between the institution and Host Training
                        Establishment.

                    </span>

                </div>


                <div class="monitor-item">

                    <strong>
                        Performance Evaluation
                    </strong>

                    <span>

                        Internship performance can be evaluated
                        according to the internship plan and
                        applicable evaluation procedures.

                    </span>

                </div>


                <div class="monitor-item">

                    <strong>
                        Reports
                    </strong>

                    <span>

                        Helps organize internship information
                        and monitoring records for authorized
                        users.

                    </span>

                </div>


                <div class="monitor-item">

                    <strong>
                        Student Welfare
                    </strong>

                    <span>

                        Supports consideration of student safety,
                        welfare, and concerns throughout the
                        internship.

                    </span>

                </div>


                <div class="monitor-item">

                    <strong>
                        Feedback
                    </strong>

                    <span>

                        Provides a structured way to support
                        feedback and post-internship evaluation.

                    </span>

                </div>

            </div>

            <section class="privacy-notice" id="privacy" tabindex="-1" aria-labelledby="privacyNoticeTitle">
                <header class="privacy-notice-header">
                    <a class="privacy-notice-icon" href="#privacy-rights" aria-label="Jump to your privacy rights" title="Jump to your privacy rights">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                            <path d="M12 3 19 6v5.5c0 4.4-2.7 7.6-7 9.5-4.3-1.9-7-5.1-7-9.5V6l7-3Z"></path>
                            <rect x="9" y="10.5" width="6" height="5" rx="1"></rect>
                            <path d="M10.5 10.5V9a1.5 1.5 0 0 1 3 0v1.5"></path>
                        </svg>
                    </a>
                    <div class="privacy-notice-heading">
                        <h2 id="privacyNoticeTitle"><?= htmlspecialchars($privacyNotice['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h2>
                        <span class="privacy-notice-badge"><i class="fa-solid fa-eye" aria-hidden="true"></i> Privacy notice · Always visible</span>
                    </div>
                </header>
                <div class="privacy-notice-content">
                    <p class="privacy-notice-lead"><?= nl2br(htmlspecialchars($privacyNotice['intro'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></p>
                    <ul>
                        <li><strong>Information collected:</strong> <?= nl2br(htmlspecialchars($privacyNotice['information_collected'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></li>
                        <li><strong>When it is collected:</strong> <?= nl2br(htmlspecialchars($privacyNotice['collection_timing'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></li>
                        <li><strong>Who may access it:</strong> <?= nl2br(htmlspecialchars($privacyNotice['who_access'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></li>
                        <li><strong>Student choice:</strong> <?= nl2br(htmlspecialchars($privacyNotice['student_choice'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></li>
                        <li><strong>Retention:</strong> <?= nl2br(htmlspecialchars($privacyNotice['retention'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></li>
                    </ul>
                    <p id="privacy-rights"><?= nl2br(htmlspecialchars($privacyNotice['rights'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></p>
                    <span class="privacy-rights-label">Read your privacy rights</span>
                </div>
            </section>

        </div>

    </div>

</section>


<!-- =========================================================
     FINAL CTA
========================================================= -->

<section class="cta">

    <div class="container">

        <div class="cta-box reveal">

            <h2>

                Ready to begin<br>
                your OJT journey?

            </h2>

            <p>

                Start your internship journey through OJTRACK
                and manage your requirements, deployment,
                monitoring, and internship information through
                one centralized platform.

            </p>


            <a
                href="main_login.php"
                class="cta-button"
            >

                Enter OJTRACK

                <span>
                    →
                </span>

            </a>

        </div>

    </div>

</section>


<!-- =========================================================
     FOOTER
========================================================= -->

<footer>

    <div class="footer-inner">

        <div>

            <div class="footer-brand">
                OJTRACK
            </div>

            <div class="footer-text">
                Student Internship Program Management System
            </div>

        </div>


        <div class="footer-link">

            Based on CHED Memorandum Order
            No. 104, Series of 2017
            <br>
            <a href="#privacy">Data Privacy Notice</a>

        </div>

    </div>

</footer>


<!-- =========================================================
     SCROLL TO TOP
========================================================= -->

<button
    class="scroll-top"
    id="scrollTop"
    type="button"
    aria-label="Scroll to top"
>
    ↑
</button>


<!-- =========================================================
     JAVASCRIPT
========================================================= -->

<script>

    /* =========================================================
       ELEMENTS
    ========================================================= */

    const navbar =
        document.getElementById("navbar");

    const menuBtn =
        document.getElementById("menuBtn");

    const navLinks =
        document.getElementById("navLinks");

    const scrollTop =
        document.getElementById("scrollTop");

    const privacyNotice =
        document.getElementById("privacy");

    const privacyNoticeLink =
        document.querySelector('.footer-link a[href="#privacy"]');

    if (privacyNoticeLink && privacyNotice) {
        privacyNoticeLink.addEventListener(
            "click",
            function(event) {
                event.preventDefault();
                const reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
                privacyNotice.scrollIntoView({
                    behavior: reduceMotion ? "auto" : "smooth",
                    block: "start"
                });
                privacyNotice.focus({ preventScroll: true });
            }
        );
    }


    /* =========================================================
       MOBILE MENU
    ========================================================= */

    menuBtn.addEventListener(
        "click",
        function () {

            navLinks.classList.toggle("active");

            document.body.classList.toggle(
                "menu-open"
            );

            if (
                navLinks.classList.contains("active")
            ) {

                menuBtn.innerHTML = "×";

                menuBtn.setAttribute(
                    "aria-label",
                    "Close navigation"
                );

            } else {

                menuBtn.innerHTML = "☰";

                menuBtn.setAttribute(
                    "aria-label",
                    "Open navigation"
                );

            }

        }
    );


    /* =========================================================
       CLOSE MOBILE MENU
    ========================================================= */

    document
        .querySelectorAll(".nav-links a")
        .forEach(function(link) {

            link.addEventListener(
                "click",
                function() {

                    navLinks.classList.remove(
                        "active"
                    );

                    document.body.classList.remove(
                        "menu-open"
                    );

                    menuBtn.innerHTML = "☰";

                }
            );

        });


    /* =========================================================
       SCROLL REVEAL
    ========================================================= */

    const revealObserver =
        new IntersectionObserver(
            function(entries) {

                entries.forEach(
                    function(entry) {

                        if (
                            entry.isIntersecting
                        ) {

                            entry.target.classList.add(
                                "show"
                            );

                            revealObserver.unobserve(
                                entry.target
                            );

                        }

                    }
                );

            },
            {
                threshold: 0.12
            }
        );


    document
        .querySelectorAll(".reveal")
        .forEach(function(element) {

            revealObserver.observe(
                element
            );

        });


    /* =========================================================
       NAVBAR + SCROLL TOP
    ========================================================= */

    function handleScroll() {

        if (
            window.scrollY > 80
        ) {

            navbar.classList.add(
                "scrolled"
            );

            scrollTop.classList.add(
                "visible"
            );

        } else {

            navbar.classList.remove(
                "scrolled"
            );

            scrollTop.classList.remove(
                "visible"
            );

        }

    }

    window.addEventListener(
        "scroll",
        handleScroll,
        {
            passive: true
        }
    );


    handleScroll();


    /* =========================================================
       ACTIVE NAVIGATION
    ========================================================= */

    const sections =
        document.querySelectorAll(
            "section[id]"
        );

    const navigationLinks =
        document.querySelectorAll(
            ".nav-links a:not(.nav-login)"
        );


    function updateActiveNavigation() {

        let currentSection = "";

        sections.forEach(
            function(section) {

                const sectionTop =
                    section.offsetTop - 220;

                if (
                    window.scrollY >=
                    sectionTop
                ) {

                    currentSection =
                        section.getAttribute(
                            "id"
                        );

                }

            }
        );


        navigationLinks.forEach(
            function(link) {

                link.classList.remove(
                    "active-link"
                );

                const target =
                    link.getAttribute(
                        "href"
                    );

                if (
                    target ===
                    "#" + currentSection
                ) {

                    link.classList.add(
                        "active-link"
                    );

                }

            }
        );

    }


    window.addEventListener(
        "scroll",
        updateActiveNavigation,
        {
            passive: true
        }
    );


    updateActiveNavigation();


    /* =========================================================
       SCROLL TO TOP
    ========================================================= */

    scrollTop.addEventListener(
        "click",
        function() {

            window.scrollTo({
                top: 0,
                behavior: "smooth"
            });

        }
    );


    /* =========================================================
       RIPPLE EFFECT
    ========================================================= */

    document
        .querySelectorAll(
            ".get-started, .cta-button"
        )
        .forEach(function(button) {

            button.addEventListener(
                "click",
                function(event) {

                    const ripple =
                        document.createElement(
                            "span"
                        );

                    const rect =
                        this.getBoundingClientRect();

                    const size =
                        Math.max(
                            rect.width,
                            rect.height
                        );

                    ripple.style.position =
                        "absolute";

                    ripple.style.width =
                        size + "px";

                    ripple.style.height =
                        size + "px";

                    ripple.style.borderRadius =
                        "50%";

                    ripple.style.background =
                        "rgba(255,255,255,.30)";

                    ripple.style.transform =
                        "scale(0)";

                    ripple.style.animation =
                        "rippleEffect .6s linear";

                    ripple.style.pointerEvents =
                        "none";

                    ripple.style.left =
                        (
                            event.clientX -
                            rect.left -
                            size / 2
                        ) + "px";

                    ripple.style.top =
                        (
                            event.clientY -
                            rect.top -
                            size / 2
                        ) + "px";

                    this.style.position =
                        "relative";

                    this.style.overflow =
                        "hidden";

                    this.appendChild(
                        ripple
                    );


                    setTimeout(
                        function() {

                            ripple.remove();

                        },
                        600
                    );

                }
            );

        });


    /* =========================================================
       RIPPLE ANIMATION
    ========================================================= */

    const rippleStyle =
        document.createElement(
            "style"
        );

    rippleStyle.innerHTML = `

        @keyframes rippleEffect {

            to {
                transform: scale(2.5);
                opacity: 0;
            }

        }

    `;

    document.head.appendChild(
        rippleStyle
    );


    /* =========================================================
       SMOOTH ANCHOR NAVIGATION
    ========================================================= */

    document
        .querySelectorAll(
            'a[href^="#"]'
        )
        .forEach(function(link) {

            link.addEventListener(
                "click",
                function(event) {

                    const targetId =
                        this.getAttribute(
                            "href"
                        );

                    if (
                        targetId === "#"
                    ) {
                        return;
                    }

                    const target =
                        document.querySelector(
                            targetId
                        );

                    if (!target) {
                        return;
                    }

                    event.preventDefault();

                    const navbarHeight =
                        navbar.offsetHeight;

                    const targetPosition =
                        target.offsetTop -
                        navbarHeight -
                        25;

                    window.scrollTo({

                        top:
                            targetPosition,

                        behavior:
                            "smooth"

                    });

                }
            );

        });

</script>

</body>
</html>
